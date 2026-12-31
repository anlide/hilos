<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\NullLeadershipObserver;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\Peer\PeerDial;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\RtSyncSink;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\ContainedFailureSink;
use Hilos\Core\Daemon\Master\MasterFailureUnit;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Hilos;
use Hilos\Utils\Logger;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use RuntimeException;
use Socket;
use Throwable;

/**
 * A node is judged by its session, not by one connection: the session waits while any link of the node's start is
 * heard - a replaced one only by what it heard before it was replaced - and the side that dialed a fallen working
 * link calls again inside that wait. Only the end of the session
 * departs the node - once, whatever the reason - and a master preparing to stop departs nobody by its own closes.
 * The departure is the session owner's: a timer or a sender that ended the session carries on past a failed departure
 * observer, which is reported, and only an entropy refusal reaches it.
 */
final class PeerSessionDepartureTest extends TestCase
{
    private ScriptedPeerNetwork $network;

    /** @var list<Socket> Bound, non-listening ports that refuse a dial */
    private array $sockets = [];
    /** @var list<string> Nodes whose RT copies node 'a' was told went stale, in order */
    private array $unreachable = [];
    /** @var list<ContainedFailure> Failures node 'a' contained and reported, in order */
    private array $reports = [];
    private ?string $log = null;
    private ?EventLoop $loop = null;

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        $this->network->addNode('a');
        $this->network->addNode('b');
    }

    protected function tearDown(): void
    {
        if ($this->loop !== null) {
            $server = $this->network->server('a');
            $this->network->within('a', static fn () => $server->detachEventLoop());
            $this->loop->close();
        }
        $this->network->close();
        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }
        $this->sockets = [];
        if ($this->log !== null) {
            Logger::resetLogFile();
            unlink($this->log);
        }
    }

    public function testALinkCutAndResumedInsideTheWindowIsNoDeparture(): void
    {
        $pipe = $this->network->link('b', 'a');
        $this->network->run();
        $held = $this->session('a', 'b');
        $coordinator = $this->followLeader('b');
        $this->watchDeparture();

        $pipe->cut();
        $this->network->run();
        self::assertNull($held->link());
        $this->network->link('b', 'a');
        $this->network->run();

        self::assertSame($held, $this->session('a', 'b'), 'The node came back on its session');
        self::assertNotNull($held->link());
        self::assertSame([], $this->network->membership('a')->left, 'No departure observer ran: placement neither moved nor fenced');
        self::assertSame(['b'], $this->network->membership('a')->joined);
        self::assertStringNotContainsString('Peer left', $this->logged());
        self::assertStringNotContainsString('Peer joined', $this->logged());
        self::assertSame([], $this->unreachable, 'The RT copies of its rows stayed current');
        self::assertNull($coordinator->leaderId(), 'The resumed writer still owes a new heartbeat');
        self::assertSame(1, $coordinator->term(), 'No fast path of the election');
        self::assertSame([$held->remoteStart, null], $this->starts('b'), 'The same run of the node');
    }

    public function testASessionThatRunsOutDepartsTheNodeOnceAsSilence(): void
    {
        $pipe = $this->network->link('b', 'a');
        $this->network->run();
        $held = $this->session('a', 'b');
        $coordinator = $this->followLeader('b');
        $this->watchDeparture();

        $pipe->cut();
        $this->network->run();
        $deadline = $held->disconnectDeadline;
        $check = $this->disconnectCheck($held);
        $check($deadline - 0.001);
        self::assertSame([], $this->network->membership('a')->left);
        $check($deadline);

        self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason());
        self::assertSame(['b'], $this->network->membership('a')->left);
        self::assertSame(1, substr_count($this->logged(), 'Peer left: b'));
        self::assertStringContainsString('Peer left: b (silence)', $this->logged());
        self::assertSame(['b'], $this->unreachable);
        self::assertNull($coordinator->leaderId(), 'The end of the leader\'s session takes the fast path of the election');
    }

    public function testAFollowersCutFromTheLeaderWaitsForTheHeartbeatTimerAndTheLeadersSessionEndTakesTheFastPath(): void
    {
        $pipe = $this->network->link('b', 'a');
        $this->network->run();
        $held = $this->session('a', 'b');
        $coordinator = $this->followLeader('b');
        $term = $coordinator->term();

        $pipe->cut();
        $this->network->run();
        self::assertNull($coordinator->leaderId(), 'A cut revokes the live authority immediately');
        self::assertSame($term, $coordinator->term());

        $this->disconnectCheck($held)($held->disconnectDeadline);
        self::assertNull($coordinator->leaderId());
    }

    public function testANewStartInsideTheWindowDepartsTheOldSessionAtOnceAndThenJoins(): void
    {
        $pipe = $this->network->link('b', 'a');
        $this->network->run();
        $held = $this->session('a', 'b');
        $pipe->cut();
        $this->network->run();
        self::assertNull($held->session->endReason());
        self::assertSame([], $this->network->membership('a')->left);
        $this->watchDeparture();

        $this->network->restart('b');
        $this->network->link('b', 'a');
        $this->network->run();

        self::assertSame(PeerSessionEndReason::NewStart, $held->session->endReason());
        self::assertNotSame($held, $this->session('a', 'b'));
        self::assertSame(['b'], $this->network->membership('a')->left);
        self::assertSame(['b', 'b'], $this->network->membership('a')->joined);
        preg_match_all('/Peer (?:restarted: b|left: b \(\w+\)|joined: b role=master)/', $this->logged(), $matches);
        self::assertSame(['Peer restarted: b', 'Peer left: b (new_start)', 'Peer joined: b role=master'], $matches[0]);
        self::assertSame([$this->network->server('b')->localStart(), $held->remoteStart], $this->starts('b'));
    }

    public function testALeavingChangeThenTheCloseEndsTheSessionAtOnceAndTellsTheObserversOnce(): void
    {
        $pipe = $this->network->link('b', 'a');
        $this->network->run();
        $held = $this->session('a', 'b');
        $this->watchDeparture();

        $server = $this->network->server('b');
        $this->network->within('b', static fn () => $server->prepareShutdown());
        $this->network->run();
        self::assertSame(['b'], $this->network->membership('a')->left, 'The leaving change departs the node');
        self::assertNull($held->session->endReason(), 'Its session lives on, and the frames behind the leave are read');
        self::assertStringNotContainsString('Peer left', $this->logged());

        $pipe->cut();
        $this->network->run();
        self::assertSame(PeerSessionEndReason::Left, $held->session->endReason(), 'No wait for a node that left');
        self::assertSame(['b'], $this->network->membership('a')->left, 'The observers heard the leave once');
        self::assertStringContainsString('Peer left: b (left)', $this->logged());
        self::assertSame(['b'], $this->unreachable);
    }

    public function testACutWhileThisMasterPreparesToStopDepartsNobody(): void
    {
        $pipe = $this->network->link('b', 'a');
        $this->network->run();
        $held = $this->session('a', 'b');
        $this->watchDeparture();
        $server = $this->network->server('a');
        $this->network->within('a', static fn () => $server->prepareShutdown());

        $pipe->cut();
        $this->network->run();

        self::assertTrue($server->isReadyToShutdown(), 'A cut writer cannot delay the local stop');
        self::assertNull($held->disconnectDeadline, 'The stop waits for no session');
        self::assertNull($held->session->endReason());
        self::assertSame([], $this->network->membership('a')->left);
        self::assertStringNotContainsString('Peer left', $this->logged());
        self::assertSame([], $this->unreachable);
    }

    public function testInputOnAReplacedLinkAfterTheWriterClosedMovesNoDeadline(): void
    {
        $first = $this->network->link('b', 'a');
        $this->network->run();
        $held = $this->session('a', 'b');
        $replaced = $held->link();
        $second = $this->network->link('b', 'a');
        $this->network->settleResumeBeforeOldClose($second, 'b', 'a');
        $writer = $held->link();
        self::assertTrue($replaced->isReplaced());
        self::assertSame($held->remoteStart, $replaced->remoteStart());
        $this->network->within('a', static fn () => $writer->close());
        $deadline = $held->disconnectDeadline;
        self::assertSame($writer->silenceDeadline(), $deadline);

        // A blank line is input, yet the replaced link parses nothing more: it renews no liveness.
        $heard = $replaced->lastHeardAt();
        $first->dialerEnd()->write("\n");
        $this->network->run();
        self::assertSame($heard, $replaced->lastHeardAt());
        $check = $this->disconnectCheck($held);
        $check($deadline);

        self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason(), 'The replaced link kept nothing alive');
    }

    public function testWriterSilenceWhileAReplacedLinkOfTheSameStartWasHeardWaitsUntilItsLastInputRunsOut(): void
    {
        $this->network->link('b', 'a');
        $this->network->run();
        $held = $this->session('a', 'b');
        $this->watchDeparture();
        $replaced = $held->link();
        $second = $this->network->link('b', 'a');
        $this->network->settleResumeBeforeOldClose($second, 'b', 'a');
        $writer = $held->link();
        self::assertTrue($replaced->isReplaced());
        self::assertSame($held->remoteStart, $replaced->remoteStart());

        $this->network->within('a', Closure::bind(function (): void {
            $this->lastHeardAt -= $this->linkTimeoutSec;
            $this->onTick();
        }, $writer, PeerLink::class));
        $this->network->run();

        self::assertTrue($writer->closedBySilence());
        self::assertNull($held->link());
        self::assertNull($held->session->endReason(), 'The replaced link of the same start was heard within the timeout');
        $deadline = $replaced->lastHeardAt() + Hilos::$env[EnvConstants::CLUSTER_LINK_TIMEOUT_MS]->int() / TimeConstants::MS_PER_SECOND;
        self::assertSame($deadline, $held->disconnectDeadline, 'It counts with what it heard before it was replaced');

        $check = $this->disconnectCheck($held);
        $check($deadline - 0.001);
        self::assertNull($held->session->endReason());
        self::assertSame([], $this->network->membership('a')->left, 'No departure while the session lives');
        self::assertStringNotContainsString('Peer left', $this->logged());
        $check($deadline);
        self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason());
        self::assertSame(['b'], $this->network->membership('a')->left);
    }

    public function testAFailedDepartureObserverOnTheTimersEndOfTheSessionIsReportedAndTheRestOfTheDepartureRuns(): void
    {
        $pipe = $this->network->link('b', 'a');
        $this->network->run();
        $held = $this->session('a', 'b');
        $failure = new RuntimeException('The RT copies could not be marked stale');
        $this->watchDeparture($failure);
        $this->collectReports();

        $pipe->cut();
        $this->network->run();
        $this->disconnectCheck($held)($held->disconnectDeadline);

        self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason());
        self::assertSame(['b'], $this->unreachable);
        self::assertSame(['b'], $this->network->membership('a')->left, 'The observers behind the one that failed heard the departure');
        self::assertCount(1, $this->reports, 'The timer carries on: the departure is the owner\'s, and its failure is reported');
        self::assertSame($failure, $this->reports[0]->failure);
        self::assertSame(MasterFailureUnit::CONNECTION, $this->reports[0]->unit);
    }

    public function testAFailedDepartureObserverOnTheStackOfAFanOutLeavesTheFanOutWhole(): void
    {
        $this->network->addNode('c');
        $local = new ClusterClientLocation('a');
        $other = new ClusterClientLocation('c');
        $this->network->within('a', static fn () => Hilos::$cluster->registerClientConnections($local));
        $this->network->within('c', static fn () => Hilos::$cluster->registerClientConnections($other));
        // The session to b is taken first, so the fan-out visits b before c.
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $this->network->link('a', 'c');
        $this->network->run();
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $failure = new RuntimeException('The RT copies could not be marked stale');
        $this->watchDeparture($failure);
        $this->collectReports();
        Closure::bind(function (): void {
            $this->lastHeardAt -= $this->linkTimeoutSec;
        }, $held->link(), PeerLink::class)();

        $pipe->cut();
        $this->network->run();
        self::assertNotNull($held->disconnectDeadline, 'The window of the cut session ran out, and its timer has not run');
        self::assertNull($held->session->endReason());

        $this->network->within('a', static function () use ($server, $local): void {
            $delta = $local->diffLocal(['tab']);
            $server->broadcastConnectionsDelta($delta['opened'], $delta['closed']);
        });

        self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason(), 'The fan-out found the window run out');
        self::assertSame(['b'], $this->network->membership('a')->left);
        self::assertCount(1, $this->reports, 'Nothing the departure raised left through the fan-out');
        self::assertSame($failure, $this->reports[0]->failure);
        $this->network->run();
        self::assertSame('a', $other->nodeFor('tab'), 'The node after b got the change');
    }

    public function testAnEntropyRefusalOfADepartureObserverReachesWhoeverEndedTheSession(): void
    {
        $pipe = $this->network->link('b', 'a');
        $this->network->run();
        $held = $this->session('a', 'b');
        $this->watchDeparture(new RandomException('No entropy'));
        $this->collectReports();
        $pipe->cut();
        $this->network->run();

        $this->expectException(RandomException::class);
        $this->disconnectCheck($held)($held->disconnectDeadline);
    }

    public function testFirstRedialAfterTheWorkingLinkFallsGoesInTheSamePassAndAfterAFailedAttemptInFiveSeconds(): void
    {
        $pipe = $this->network->link('a', 'b');
        $server = $this->network->server('a');
        $dialed = array_values($server->getClients())[0];
        self::assertInstanceOf(PeerLink::class, $dialed);
        $dial = new PeerDial($this->refusedAddress());
        $dial->remoteNodeId = 'b';
        $dial->link = $dialed;
        Closure::bind(function () use ($dial): void {
            $this->peerDials['b'] = $dial;
        }, $server, PeerServer::class)();
        $this->network->run();
        self::assertTrue($server->hasActiveLinkToNode('b'));

        $pipe->cut();
        $this->network->run();
        self::assertFalse($server->hasActiveLinkToNode('b'));

        $drive = Closure::bind(fn (float $now) => $this->driveDial($dial, $now), $server, PeerServer::class);
        // Whole monotonic seconds keep the sums below exact.
        $fellAt = (float)hrtime()[0];
        $this->network->within('a', fn () => $drive($fellAt));
        self::assertNull($dial->link);
        self::assertTrue($dial->connecting, 'The first redial after a working link fell goes out in the pass that saw it');
        self::assertSame($fellAt, $dial->connectStartedAt);

        $failedAt = $fellAt + Closure::bind(static fn (): float => self::CONNECT_TIMEOUT_SEC, null, PeerServer::class)();
        $this->network->within('a', fn () => $drive($failedAt));
        self::assertFalse($dial->connecting);
        self::assertSame($failedAt + 5.0, $dial->nextAttemptAt);

        $this->network->within('a', fn () => $drive($failedAt + 5.0 - 0.001));
        self::assertFalse($dial->connecting, 'A failed attempt waits the retry interval');
        $this->network->within('a', fn () => $drive($failedAt + 5.0));
        self::assertTrue($dial->connecting);
    }

    /**
     * @param string $node Node holding the session
     * @param string $peer Node the session is with
     * @return PeerNodeSession Session the node holds with its peer
     */
    private function session(string $node, string $peer): PeerNodeSession
    {
        return Closure::bind(fn (): PeerNodeSession => $this->sessions[$peer], $this->network->server($node), PeerServer::class)();
    }

    /**
     * @param PeerNodeSession $held Session whose current cut to capture
     * @return Closure(float): void Same deadline check used by the native timer, at the supplied monotonic instant
     */
    private function disconnectCheck(PeerNodeSession $held): Closure
    {
        $generation = $held->disconnectGeneration;
        $check = Closure::bind(fn (float $now) => $this->expireSession($held, $generation, $now), $this->network->server('a'), PeerServer::class);
        return fn (float $now) => $this->network->within('a', fn () => $check($now));
    }

    /**
     * Node 'a' runs the consensus as a follower that heard the given node lead.
     *
     * @param string $leader Node whose heartbeat 'a' follows
     * @return ClusterCoordinator Coordinator of node 'a'
     */
    private function followLeader(string $leader): ClusterCoordinator
    {
        $server = $this->network->server('a');
        $coordinator = PeerTestVoting::coordinator(
            new ClusterConsensusConfig('a', ['a', 'b', 'c'], 2, 1500, 3000, 500), $server, new NullLeadershipObserver(),
        );
        $this->loop = new EventLoop();
        $loop = $this->loop;
        $this->network->within('a', static function () use ($server, $coordinator, $loop, $leader): void {
            Closure::bind(static function () use ($server, $coordinator): void {
                $server->coordinator = $coordinator;
            }, null, PeerServer::class)();
            Hilos::$cluster->registerLeadership($coordinator);
            $server->attachEventLoop($loop);
            $coordinator->dispatchReady();
            $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, $leader, false));
        });
        self::assertSame($leader, $coordinator->leaderId());
        return $coordinator;
    }

    /**
     * Records what node 'a' says of a departure: its journal, and which nodes' RT copies it marks stale.
     *
     * @param ?Throwable $failure What marking the copies stale raises once recorded, the first departure observer failing
     */
    private function watchDeparture(?Throwable $failure = null): void
    {
        $sink = $this->createStub(RtSyncSink::class);
        $sink->method('noteNodeUnreachable')->willReturnCallback(function (string $nodeId) use ($failure): void {
            $this->unreachable[] = $nodeId;
            if ($failure !== null) {
                throw $failure;
            }
        });
        $this->network->within('a', static fn () => Hilos::$cluster->registerRtSyncSink($sink));
        $log = tempnam(sys_get_temp_dir(), 'hilos-peer-departure');
        self::assertIsString($log);
        $this->log = $log;
        Logger::setLogFile($log);
    }

    /** Collects the failures node 'a' contains and reports, instead of a master that would hear them. */
    private function collectReports(): void
    {
        $sink = $this->createStub(ContainedFailureSink::class);
        $sink->method('reportContainedFailure')->willReturnCallback(function (ContainedFailure $report): void {
            $this->reports[] = $report;
        });
        $this->network->server('a')->setContainedFailureSink($sink);
    }

    /**
     * @param string $peer Node whose record in the registry of node 'a' to read
     * @return array{?string, ?string} Its current start and the one before it
     */
    private function starts(string $peer): array
    {
        $record = $this->network->within('a', static fn () => Hilos::$cluster->registry()->node($peer));
        self::assertNotNull($record);
        return [$record->start, $record->previousStart];
    }

    /** @return string Journal written since {@see self::watchDeparture()} */
    private function logged(): string
    {
        $messages = file_get_contents($this->log);
        self::assertIsString($messages);
        return $messages;
    }

    /** @return PeerAddress Loopback endpoint bound without a listener, so a connect to it never lands */
    private function refusedAddress(): PeerAddress
    {
        $reserved = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        $this->sockets[] = $reserved;
        self::assertTrue(socket_bind($reserved, '127.0.0.1', 0));
        self::assertTrue(socket_getsockname($reserved, $host, $port));
        return new PeerAddress($host, $port);
    }
}
