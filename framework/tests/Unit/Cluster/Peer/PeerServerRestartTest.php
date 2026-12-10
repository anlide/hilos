<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\MembershipObserver;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeEntry;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PlacementViewPicture;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\RtSyncSink;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\ContainedFailureSink;
use Hilos\Core\Daemon\Master\MasterFailureUnit;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Hilos;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Utils\ClientReadFailureLog;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use RuntimeException;

/** Meets the new master's hello or welcome while its previous process still has a working route here. */
final class PeerServerRestartTest extends TestCase
{
    private ScriptedPeerNetwork $network;

    /** @var list<array> Ordered recovery and interest calls received by a */
    private array $calls = [];

    /** @var list<ContainedFailure> Failures reported by a's connection guards */
    private array $reports = [];

    /** Give a the placement leader and the RT observer that follow b across its restart. */
    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        $this->network->addNode('a');
        $this->network->addNode('b');
        $this->network->within('a', function (): void {
            $server = $this->network->server('a');
            $reports = $this->createStub(ContainedFailureSink::class);
            $reports->method('reportContainedFailure')->willReturnCallback(function (ContainedFailure $report): void {
                $this->reports[] = $report;
            });
            $server->setContainedFailureSink($reports);
            $placement = new ClusterPlacement('a', $server, $this->createStub(PlacementExecutor::class));
            Closure::bind(static function () use ($server, $placement): void {
                $server->placement = $placement;
            }, null, PeerServer::class)();
            $server->registerHostedAgentsTopic($placement, rejoinStops: true);
            $server->registerPlacementViewTopic($placement);
            $placement->onBecameLeader(1000.0, term: 8);

            $sink = $this->createStub(RtSyncSink::class);
            foreach (['noteNodeUnreachable', 'noteNodeReachable'] as $method) {
                $sink->method($method)->willReturnCallback(function (string $nodeId) use ($method): void {
                    $this->calls[] = [$method, $nodeId];
                });
            }
            $sink->method('askRtSnapshotsFromNode')->willReturnCallback(function (PeerNodeSession $session): void {
                $this->calls[] = ['askRtSnapshotsFromNode', $session->nodeId];
            });
            $sink->method('answerSourceInterest')->willReturnCallback(function (PeerNodeSession $session, array $keys, int $number): void {
                $this->calls[] = ['answerSourceInterest', $session->nodeId, $keys, $number];
            });
            Hilos::$cluster->registerRtSyncSink($sink);
        });
    }

    /** Close all scripted links and restore the process environment. */
    protected function tearDown(): void
    {
        $this->network->close();
    }

    /** @return array<string, array{string, string}> Both directions of the old link before b calls back */
    public static function oldDialers(): array
    {
        return ['old b to a' => ['b', 'a'], 'old a to b' => ['a', 'b']];
    }

    /**
     * @param string $dialer Opener of the old route
     * @param string $acceptor Acceptor of the old route
     */
    #[DataProvider('oldDialers')]
    public function testNewStartDepartsBeforeClosingTheOldLinkAndJoining(string $dialer, string $acceptor): void
    {
        $old = $this->network->link($dialer, $acceptor);
        $this->network->run();
        $this->network->restart('b', silently: true);
        self::assertSame([], $this->network->membership('a')->left);
        self::assertSame(['b'], $this->network->server('a')->linkedNodeIds());
        $this->network->within('b', fn () => PeerSourceInterestFrames::publish($this->network->server('b'), ['orders'], []));
        $atClose = [];
        $membership = $this->network->membership('a');
        $old->afterCut(static function () use ($membership, &$atClose): void {
            $atClose = [$membership->left, $membership->joined];
        });
        $this->calls = [];
        $log = tempnam(sys_get_temp_dir(), 'hilos-peer-restart');
        self::assertIsString($log);
        Logger::setLogFile($log);
        try {
            $pipe = $this->network->link('b', 'a');
            $this->network->run();
            $messages = file_get_contents($log);
        } finally {
            Logger::resetLogFile();
            unlink($log);
        }

        self::assertSame(['b'], $membership->left);
        self::assertSame(['b', 'b'], $membership->joined);
        self::assertSame([['b'], ['b']], $atClose);
        self::assertSame(['b'], $this->network->server('a')->linkedNodeIds());
        self::assertContains('a closed p1', $this->network->journal());
        self::assertContains('p2 a>b peer_topic_snapshot', $this->network->journal());
        $this->assertPlacementSnapshots($pipe);
        self::assertSame([
            ['noteNodeUnreachable', 'b'], ['noteNodeReachable', 'b'], ['askRtSnapshotsFromNode', 'b'],
            ['answerSourceInterest', 'b', ['orders'], 2],
        ], $this->calls);
        self::assertIsString($messages);
        preg_match_all('/Peer (?:restarted: b|left: b \(\w+\)|joined: b role=master)/', $messages, $matches);
        self::assertSame(['Peer restarted: b', 'Peer left: b (new_start)', 'Peer joined: b role=master'], $matches[0]);
    }

    /** A losing dial and a winning replacement both keep a's existing membership and placement. */
    public function testSameStartKeepsMembershipAndSkipsBootstrapForBothDuplicateVerdicts(): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $this->assertPlacementSnapshots($first);
        $this->calls = [];

        $loser = $this->network->link('b', 'a');
        $this->network->run();
        self::assertTrue($loser->isCut());
        self::assertFalse($first->isCut());
        self::assertSame([], $this->calls);
        $winner = $this->network->link('a', 'b');
        $this->network->run();
        self::assertTrue($first->isCut());
        self::assertFalse($winner->isCut());
        self::assertSame(['b'], $this->network->server('a')->linkedNodeIds());
        self::assertSame(['a'], $this->network->server('b')->linkedNodeIds());
        self::assertSame([], $this->network->membership('a')->left);
        self::assertSame(['b'], $this->network->membership('a')->joined);
        self::assertSame([], $this->calls);
        foreach (['p2', 'p3'] as $pipe) {
            self::assertNotContains("{$pipe} a>b peer_topic_snapshot", $this->network->journal());
        }
    }

    /**
     * A real announcement by the new b reaches a without a read, write or drain on the old pipe.
     *
     * @param string $dialer Node opening the new pipe
     * @param string $acceptor Node accepting the new pipe
     */
    #[TestWith(['a', 'b'])]
    #[TestWith(['b', 'a'])]
    public function testNewInterestIsReadWithoutServicingTheOldLink(string $dialer, string $acceptor): void
    {
        $oldPipe = $this->network->link('a', 'b');
        $this->network->run();
        $this->network->restart('b', silently: true);
        $oldBytes = [$oldPipe->endFor('a')->movedBytes, $oldPipe->endFor('b')->movedBytes];
        $this->network->within('b', fn () => PeerSourceInterestFrames::publish($this->network->server('b'), ['orders'], []));
        $pipe = $this->network->link($dialer, $acceptor);
        $this->relay($pipe, $dialer, $acceptor); // hello
        $this->relay($pipe, $acceptor, $dialer); // welcome and the acceptor's bootstrap in one read
        $this->finishBufferedInput($pipe, $dialer);
        $this->relay($pipe, $dialer, $acceptor); // the dialer's bootstrap follows the welcome
        $this->finishBufferedInput($pipe, $acceptor);
        self::assertContains(['answerSourceInterest', 'b', ['orders'], 2], $this->calls);
        self::assertSame($oldBytes, [$oldPipe->endFor('a')->movedBytes, $oldPipe->endFor('b')->movedBytes]);
    }

    /** The acceptor, switched to the restarted dialer on its hello, dispatches an interest read together with its bootstrap. */
    public function testInterestBehindTheRestartedDialersBootstrapIsReadInTheSameRead(): void
    {
        $this->network->link('a', 'b');
        $this->network->run();
        $this->network->restart('b', silently: true);
        $pipe = $this->network->link('b', 'a');
        $this->relay($pipe, 'b', 'a'); // hello
        $this->relay($pipe, 'a', 'b'); // welcome
        $this->finishBufferedInput($pipe, 'b');
        $this->network->within('b', function () use ($pipe): void {
            PeerSourceInterestFrames::publish($this->network->server('b'), ['prior'], []);
            $writer = $this->endpoint($pipe, 'b');
            for ($turn = 0; $turn < 64 && $writer->hasPendingWrite(); ++$turn) {
                $writer->write();
            }
            self::assertFalse($writer->hasPendingWrite());
        });
        $this->network->within('a', fn () => $this->endpoint($pipe, 'a')->read());
        $received = $pipe->endFor('a')->movedBytes;
        $this->finishBufferedInput($pipe, 'a');
        self::assertSame($received, $pipe->endFor('a')->movedBytes, 'Bootstrap and interest share one transport read');
        self::assertContains(['answerSourceInterest', 'b', ['prior'], 2], $this->calls);
        self::assertSame(5, $this->network->server('a')->sessionClaimFor('b')->receivedThrough,
            'Membership snapshot, freeze snapshot, node change and interest');
    }

    /**
     * A pending socket write, an unsent RT change and its dependent frame belong to the first b.
     * The old answer wait ends with the old session, and a tells it on its next pass: not inside the read of
     * the new b's welcome that retired that session, so behind the departure observers and the new
     * link's takeover. The observer and the wait can both raise, and each failure is reported on its own.
     *
     * @param bool $departRaises Whether the membership observer raises on the departure
     * @param bool $closeRaises Whether the old answer wait raises when it is told
     */
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testOldWorkEndsAtCloseBeforeTheNewLinkTakesOver(bool $departRaises, bool $closeRaises): void
    {
        $first = $this->network->link('a', 'b', capacityBytes: 4096);
        $this->network->run();
        $old = $this->endpoint($first, 'a');
        $a = $this->network->server('a');
        $ended = 0;
        $closeFailure = new RuntimeException('old answer wait');
        $departureFailure = new RuntimeException('old membership observer');
        $this->network->within('a', static function () use ($a, $old, &$ended, &$closeRaises, $closeFailure): void {
            $a->setRtSyncStreamWake(static function (): void {
            });
            $old->sendFrame(new PeerPingDTO(str_repeat('x', 8192)));
            $old->write();
            self::assertTrue($old->hasPendingWrite());
            $old->rtSyncStream()->send(new RtSyncCreatedSignalData('orders', 'old-order', []), 'a');
            $old->sendFrame(new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: PeerAgentStatusDTO::stopped('old-agent', null)));
            $old->nodeSession()->afterRtWritesAnswered(static function () use (&$ended, &$closeRaises, $closeFailure): void {
                ++$ended;
                if ($closeRaises) {
                    throw $closeFailure;
                }
            });
        });
        self::assertSame(0, $ended);
        $pendingAtClose = null;
        $first->afterCut(static function () use ($old, &$pendingAtClose): void {
            $pendingAtClose = $old->hasPendingWrite();
        });
        $this->network->restart('b', silently: true);
        $pipe = $this->network->link('a', 'b');
        $this->relay($pipe, 'a', 'b');
        if ($departRaises) {
            $observer = $this->createStub(MembershipObserver::class);
            $observer->method('onNodeLeft')->willThrowException($departureFailure);
            $this->network->within('a', static fn () => Hilos::$cluster->registerMembershipObserver($observer));
        }
        $departureFailures = $departRaises ? [$departureFailure] : [];
        try {
            try {
                $this->relay($pipe, 'b', 'a');
            } finally {
                $this->network->within('a', fn () => Hilos::$cluster->registerMembershipObserver($this->network->membership('a')));
            }

            self::assertSame($departureFailures, array_column($this->reports, 'failure'));
            self::assertSame(0, $ended, 'The read that retired the old session tells none of its waits');
            self::assertTrue($pendingAtClose, 'The old socket closed with its unflushed bytes');
            self::assertFalse($old->hasPendingWrite());
            self::assertNull($old->getSocket());
            $new = $this->endpoint($pipe, 'a');
            self::assertSame([$new], array_values($a->getClients()));
            self::assertTrue($new->rtSyncStream()->isIdle());
            $this->network->run();
            self::assertSame(1, $ended, 'The wait is told on the pass behind that read');
            self::assertSame([...$departureFailures, ...($closeRaises ? [$closeFailure] : [])], array_column($this->reports, 'failure'));
        } finally {
            // A wait this case did not get to is told as the network closes, and must not raise there.
            $closeRaises = false;
        }
        $this->assertPlacementSnapshots($pipe);
        self::assertNotContains('p2 a>b peer_rt_sync_stream', $this->network->journal());
        self::assertNotContains('p2 a>b ' . PeerRequestOutcomeDTO::MESSAGE_TYPE, $this->network->journal());
    }

    /**
     * @param string $dialer Node opening the new pipe
     * @param string $acceptor Node accepting the new pipe
     * @param bool $departRaises Whether the departure observer fails too, ahead of the answer wait told on the next pass
     */
    #[TestWith(['a', 'b', false])]
    #[TestWith(['b', 'a', true])]
    public function testOldCleanupFailureLeavesWelcomeAndBootstrapWritable(string $dialer, string $acceptor, bool $departRaises): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $old = $this->endpoint($first, 'a');
        $closeFailure = new RuntimeException('old answer wait');
        $departureFailure = new RuntimeException('old membership observer');
        $ended = 0;
        $this->network->within('a', static function () use ($old, &$ended, $closeFailure): void {
            $old->rtSyncStream()->send(new RtSyncCreatedSignalData('orders', 'old-order', []), 'a');
            $old->nodeSession()->afterRtWritesAnswered(static function () use (&$ended, $closeFailure): void {
                ++$ended;
                throw $closeFailure;
            });
        });
        self::assertSame(0, $ended);
        $this->network->restart('b', silently: true);
        $membership = $this->network->membership('a');
        if ($departRaises) {
            $observer = $this->createStub(MembershipObserver::class);
            $observer->method('onNodeJoined')->willReturnCallback($membership->onNodeJoined(...));
            $observer->method('onNodeLeft')->willReturnCallback(static function ($node) use ($membership, $departureFailure): void {
                $membership->onNodeLeft($node);
                throw $departureFailure;
            });
            $this->network->within('a', static fn () => Hilos::$cluster->registerMembershipObserver($observer));
        }
        try {
            $pipe = $this->network->link($dialer, $acceptor);
            $this->network->run();
        } finally {
            $this->network->within('a', static fn () => Hilos::$cluster->registerMembershipObserver($membership));
        }

        self::assertSame(1, $ended);
        self::assertNull($old->getSocket());
        self::assertFalse($pipe->isCut(), 'The read guard must still write the new route');
        self::assertSame(['b'], $membership->left);
        self::assertSame(['b', 'b'], $membership->joined);
        self::assertContains("p2 {$acceptor}>{$dialer} peer_welcome", $this->network->journal());
        self::assertContains('p2 a>b peer_topic_snapshot', $this->network->journal());
        $this->assertPlacementSnapshots($pipe);
        self::assertSame(
            $departRaises ? [$departureFailure, $closeFailure] : [$closeFailure],
            array_column($this->reports, 'failure'),
            'The wait is told on the pass behind the read that retired its session, and each failure is reported on its own',
        );
        $waitReport = $this->reports[array_key_last($this->reports)];
        self::assertSame(MasterFailureUnit::CONNECTION, $waitReport->unit);
        self::assertSame('Peer Server', $waitReport->address);
    }

    /**
     * @param string $dialer Node opening the new pipe
     * @param string $acceptor Node accepting the new pipe
     * @param bool $fatalDeparture Whether the departure already encountered an entropy refusal
     */
    #[TestWith(['b', 'a', false])]
    #[TestWith(['a', 'b', false])]
    #[TestWith(['b', 'a', true])]
    public function testSummaryWakeFailurePreservesTheRestartOutcome(string $dialer, string $acceptor, bool $fatalDeparture): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $old = $this->endpoint($first, 'a');
        $closeFailure = new InvalidFormatException('old answer wait');
        $this->network->within('a', static function () use ($old, $closeFailure): void {
            $old->rtSyncStream()->send(new RtSyncCreatedSignalData('orders', 'old-order', []), 'a');
            $old->nodeSession()->afterRtWritesAnswered(static fn () => throw $closeFailure);
        });
        $this->network->restart('b', silently: true);
        $pipe = $this->network->link($dialer, $acceptor);
        $membership = $this->network->membership('a');
        $fatal = $fatalDeparture ? new RandomException('old departure entropy refusal') : null;
        if ($fatal !== null) {
            $observer = $this->createStub(MembershipObserver::class);
            $observer->method('onNodeLeft')->willThrowException($fatal);
            $this->network->within('a', static fn () => Hilos::$cluster->registerMembershipObserver($observer));
        }

        $wakeCalls = 0;
        $wake = static function () use (&$wakeCalls): void {
            ++$wakeCalls;
            throw new EventLoopException('summary timer could not be armed');
        };
        $log = tempnam(sys_get_temp_dir(), 'hilos-peer-restart');
        self::assertIsString($log);
        Logger::setLogFile($log);
        ClientReadFailureLog::reset();
        ClientReadFailureLog::setSummaryWake($wake);
        $caught = null;
        try {
            try {
                $this->network->run();
            } catch (RandomException $raised) {
                $caught = $raised;
                // The refusal left through the read that retired the old session; that session's wait is told on the next pass.
                $this->network->run();
            }
        } finally {
            ClientReadFailureLog::removeSummaryWake($wake);
            ClientReadFailureLog::reset();
            $this->network->within('a', static fn () => Hilos::$cluster->registerMembershipObserver($membership));
            Logger::resetLogFile();
            $messages = file_get_contents($log);
            unlink($log);
        }

        self::assertSame($fatal, $caught);
        self::assertSame([$closeFailure], array_column($this->reports, 'failure'));
        self::assertSame(1, $wakeCalls);
        self::assertIsString($messages);
        self::assertStringContainsString('summary timer could not be armed', $messages);
        self::assertTrue($first->isCut());
        if ($fatal === null) {
            self::assertFalse($pipe->isCut());
            self::assertSame(['b'], $membership->left);
            self::assertSame(['b', 'b'], $membership->joined);
            self::assertContains("p2 {$acceptor}>{$dialer} peer_welcome", $this->network->journal());
            self::assertContains('p2 a>b peer_topic_snapshot', $this->network->journal());
            $this->assertPlacementSnapshots($pipe);
        }
    }

    /** An RT recovery refusal still takes the unchanged peer identity offline before its new join. */
    public function testFailedRtDepartureStillPublishesTheMembershipTransition(): void
    {
        $this->network->within('b', fn () => PeerSourceInterestFrames::publish($this->network->server('b'), ['orders'], []));
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $a = $this->network->server('a');
        $pingReaders = static fn () => $a->broadcastToNodesHolding(new PeerPingDTO(), SourceChange::KIND_RT, 'orders');
        $this->network->within('a', $pingReaders);
        $this->network->run();
        self::assertContains('p1 a>b peer_ping', $this->network->journal());
        $membership = $this->network->membership('a');
        $atClose = [];
        $first->afterCut(static function () use ($membership, &$atClose): void {
            $atClose = [Hilos::$cluster->registry()->isOnline('b'), $membership->left, $membership->joined];
        });
        $unreachable = 0;
        $failure = new InvalidFormatException('old RT recovery address');
        $sink = $this->createStub(RtSyncSink::class);
        $sink->method('noteNodeUnreachable')->willReturnCallback(static function () use (&$unreachable, $failure): void {
            if (++$unreachable === 1) {
                throw $failure;
            }
        });
        $this->network->within('a', static fn () => Hilos::$cluster->registerRtSyncSink($sink));
        $this->network->restart('b', silently: true);
        $pipe = $this->network->link('b', 'a');
        $this->network->run();

        self::assertSame([false, ['b'], ['b']], $atClose);
        self::assertSame(1, $unreachable);
        self::assertSame([$failure], array_column($this->reports, 'failure'));
        self::assertSame(['b'], $membership->left);
        self::assertSame(['b', 'b'], $membership->joined);
        $this->assertPlacementSnapshots($pipe);
        $this->network->within('a', $pingReaders);
        $this->network->run();
        self::assertNotContains('p2 a>b peer_ping', $this->network->journal());
    }

    /** A failure on the departed route cannot replace the node-wide refusal from the new handshake. */
    public function testNewBootstrapEntropyFailureReachesTheServerOwnerAfterAnOldRecoveryFailure(): void
    {
        $this->network->link('a', 'b');
        $this->network->run();
        $fatal = new RandomException('new bootstrap entropy refusal');
        $sink = $this->createStub(RtSyncSink::class);
        $sink->method('noteNodeReachable')->willThrowException($fatal);
        $raised = false;
        $sink->method('noteNodeUnreachable')->willReturnCallback(static function () use (&$raised): void {
            if (!$raised) {
                $raised = true;
                throw new InvalidFormatException('old RT recovery address');
            }
        });
        $this->network->within('a', static fn () => Hilos::$cluster->registerRtSyncSink($sink));
        $this->network->restart('b', silently: true);
        $this->network->link('a', 'b');

        $this->expectExceptionObject($fatal);
        $this->network->run();
    }

    /**
     * An announcement written to the link that gets replaced reaches the peer once, through the replacement that its
     * session repeats it on; the replaced link, closed by this side and not yet off the loop, is retired with the old
     * session before the restarted peer joins.
     *
     * @param bool $workingClosed Whether the working route already closed, leaving the session to wait for the node
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testRestartRetiresTheReplacedLinkWhoseAnnouncementTheSessionRepeated(bool $workingClosed): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $this->network->within('b', function () use ($first): void {
            $sender = $this->endpoint($first, 'b');
            $sender->sendFrame(PeerTestMembership::change(3, new PeerNodeEntry('b', 'Previous name', NodeRole::Master, [], null)));
            $sender->write();
        });
        $second = $this->network->link('a', 'b');
        $this->relay($second, 'a', 'b');
        $this->relay($second, 'b', 'a');
        $this->relay($second, 'a', 'b');
        $this->relay($second, 'b', 'a');
        self::assertTrue($this->endpoint($first, 'a')->isReplaced());
        self::assertFalse($first->isCut());
        $names = $this->network->within('a', static fn () => array_column(Hilos::$cluster->registry()->snapshot(), 'name', 'nodeId'));
        self::assertSame('Previous name', $names['b']);
        self::assertSame($this->endpoint($second, 'a'), $this->network->server('a')->uploadSessionToNode('b')?->writer());

        $this->network->restart('b', silently: true);
        $membership = $this->network->membership('a');
        if ($workingClosed) {
            $this->network->within('a', fn () => $this->network->server('a')->dropClient($this->endpoint($second, 'a')));
            self::assertSame([], $membership->left, 'The session waits for the node: its new start is what ends it');
            self::assertTrue($second->isCut());
            self::assertFalse($first->isCut());
            self::assertNull($this->network->server('a')->uploadSessionToNode('b')?->writer());
        }
        $atDonorClose = [];
        $first->afterCut(static function () use ($membership, &$atDonorClose): void {
            $atDonorClose = [$membership->left, $membership->joined];
        });
        $third = $this->network->link('b', 'a');
        $this->relay($third, 'b', 'a');
        $this->relay($third, 'a', 'b');
        $this->relay($third, 'b', 'a');
        self::assertTrue($first->isCut());
        self::assertTrue($second->isCut());
        self::assertSame([['b'], ['b', 'b']], $atDonorClose, 'The renamed entry is the second join; the restarted peer has not joined yet');
        $this->network->run();

        $names = $this->network->within('a', static fn () => array_column(Hilos::$cluster->registry()->snapshot(), 'name', 'nodeId'));
        self::assertSame('Node b', $names['b']);
        self::assertSame(['b'], $this->network->membership('a')->left);
        self::assertSame(['b', 'b', 'b'], $this->network->membership('a')->joined);
        $this->assertPlacementSnapshots($third);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testKnownEntropyFailureLeavesFreshReadBeforeDeferredCloses(bool $replace): void
    {
        $old = $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $failure = new RandomException('departure entropy unavailable');
        $observer = $this->createStub(MembershipObserver::class);
        $observer->method('onNodeLeft')->willThrowException($failure);
        $this->network->within('a', static fn () => Hilos::$cluster->registerMembershipObserver($observer));
        $this->network->restart('b', silently: true);
        $fresh = $this->network->link('b', 'a');
        $remaining = PeerCleanup::STEPS_PER_TURN;
        $server->startPeerCleanup(static function () use (&$remaining): bool { return --$remaining > 0; });
        try {
            $this->relay($fresh, 'b', 'a');
            self::fail('Expected the departure error during the hello');
        } catch (RandomException $raised) {
            self::assertSame($failure, $raised);
        } finally {
            $this->network->within('a', fn () => Hilos::$cluster->registerMembershipObserver($this->network->membership('a')));
        }
        self::assertFalse($old->isCut());
        self::assertNull($server->uploadSessionToNode('b')?->writer());
        if ($replace) {
            $preferred = $this->network->link('a', 'b');
            foreach ([['a', 'b'], ['b', 'a'], ['a', 'b'], ['b', 'a']] as [$from, $to]) {
                $this->relay($preferred, $from, $to);
            }
            self::assertNull($server->uploadSessionToNode('b')?->writer());
        }
        $this->network->within('a', $server->onTick(...));
        self::assertTrue($old->isCut());
        if ($replace) {
            $this->network->run();
            self::assertSame($this->endpoint($preferred, 'a'), $server->uploadSessionToNode('b')?->writer());
            self::assertTrue($fresh->isCut());
        } else {
            self::assertNull($server->sessionClaimFor('b'));
            self::assertSame(['b'], $this->network->membership('a')->joined);
        }
    }

    public function testDeferredFreshCloseReportsEntropyFailureInItsOwnDispatch(): void
    {
        $pipes = [$this->network->link('a', 'b')];
        $this->network->run();
        for ($i = 0; $i <= PeerCleanup::STEPS_PER_TURN; ++$i) {
            $pipe = $this->network->link('a', 'b');
            $pipes[] = $pipe;
            foreach ([['a', 'b'], ['b', 'a'], ['a', 'b'], ['b', 'a']] as [$sender, $receiver]) {
                $this->relay($pipe, $sender, $receiver);
            }
        }
        $server = $this->network->server('a');
        $this->network->restart('b', silently: true);
        $fresh = $this->network->link('b', 'a');
        $loop = new EventLoop();
        try {
            $this->network->within('a', fn () => $server->attachEventLoop($loop));
            $remaining = PeerCleanup::STEPS_PER_TURN;
            $server->startPeerCleanup(static function () use (&$remaining): bool { return --$remaining > 0; });
            $this->relay($fresh, 'b', 'a');
            $failure = new RandomException('deferred close entropy unavailable');
            $pipes[0]->afterCut(static fn () => throw $failure);
            self::assertFalse($pipes[0]->isCut());
            try {
                $this->network->within('a', $loop->tick(...));
                self::fail('Expected the first deferred close to report its failure');
            } catch (RandomException $raised) {
                self::assertSame($failure, $raised);
            }
            self::assertTrue($pipes[0]->isCut());
            self::assertFalse($pipes[1]->isCut());
            self::assertTrue($this->endpoint($fresh, 'a')->shouldClose());
            for ($turn = 0; $turn < count($pipes) && $loop->hasReadyWork(); ++$turn) {
                $this->network->within('a', $loop->tick(...));
            }
            self::assertTrue(array_all($pipes, static fn (ScriptedPeerPipe $old) => $old->isCut()));
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    /**
     * A fresh handshake retires every link of the previous session before bootstrap - the links it replaced, their
     * closes still deferred, and the working one - across bounded close portions. An already ready old reader leaves
     * its frame unread, and the working link's queue is removed before the fresh link joins.
     */
    public function testFreshActivationWaitsForEveryOldCloseAcrossPortions(): void
    {
        $pipes = [$this->network->link('a', 'b')];
        $this->network->run();
        for ($i = 0; $i <= PeerCleanup::STEPS_PER_TURN; ++$i) {
            $pipe = $this->network->link('a', 'b');
            $pipes[] = $pipe;
            foreach ([['a', 'b'], ['b', 'a'], ['a', 'b'], ['b', 'a']] as [$sender, $receiver]) {
                $this->relay($pipe, $sender, $receiver);
            }
        }
        $server = $this->network->server('a');
        $workingPipe = $pipes[array_key_last($pipes)];
        $working = $this->endpoint($workingPipe, 'a');
        self::assertSame($working, $server->uploadSessionToNode('b')?->writer());
        foreach (array_slice($pipes, 0, -1) as $old) {
            self::assertTrue($this->endpoint($old, 'a')->isReplaced());
        }
        $ping = new PeerPingDTO('before-close')->toJson();
        for ($frame = 0; $frame < PeerCleanup::STEPS_PER_TURN; ++$frame) {
            $working->sendEncodedFrame($ping, PeerPingDTO::delivery()->writeLane());
        }
        $end = $working->uploadOutboundPosition();
        $id = $server->sessionClaimFor('b')->id;
        $workingPipe->endFor('b')->write(new PeerPingDTO('old reader')->toJson() . "\n");
        $loop = new EventLoop();
        $this->network->within('a', fn () => $server->attachEventLoop($loop));
        $working->attachEventLoop($loop, $working->read(...));
        $this->network->restart('b', silently: true);
        $fresh = $this->network->link('b', 'a');
        $this->relay($fresh, 'b', 'a');
        $this->relay($fresh, 'a', 'b');
        $this->relay($fresh, 'b', 'a');
        self::assertNull($server->sessionClaimFor('b'));
        self::assertNull($server->uploadSessionToNode('b')?->writer());
        self::assertCount(PeerCleanup::STEPS_PER_TURN, array_filter($pipes, static fn (ScriptedPeerPipe $old) => $old->isCut()));
        self::assertSame(['b'], $this->network->membership('a')->left);
        self::assertSame(['b'], $this->network->membership('a')->joined);
        $seen = false;
        $loop->createReadyWork(static function () use ($working, $end, &$seen): void {
            self::assertFalse($working->hasRemovedUploadThrough($end));
            $seen = true;
        })->markReady();
        $beforeRead = $workingPipe->movedBytes();
        try {
            $this->network->within('a', $loop->tick(...));
            self::assertTrue($seen);
            self::assertSame($beforeRead, $workingPipe->movedBytes(), 'An already ready old reader leaves its frame unread');
            for ($turn = 0; $turn < count($pipes) * PeerCleanup::STEPS_PER_TURN && $loop->hasReadyWork(); ++$turn) {
                $this->network->within('a', $loop->tick(...));
            }
            self::assertTrue($working->hasRemovedUploadThrough($end));
        } finally {
            $server->detachEventLoop();
            $working->detachEventLoop();
            $loop->close();
        }
        $this->network->run();
        self::assertTrue(array_all($pipes, static fn (ScriptedPeerPipe $old) => $old->isCut()));
        self::assertNotSame($id, $server->sessionClaimFor('b')->id);
        self::assertSame($this->endpoint($fresh, 'a'), $server->uploadSessionToNode('b')?->writer());
        self::assertSame(['b', 'b'], $this->network->membership('a')->joined);
    }

    /** @param ScriptedPeerPipe $pipe Link selected for a newly opened session */
    private function assertPlacementSnapshots(ScriptedPeerPipe $pipe): void
    {
        $pictures = [];
        foreach ($pipe->deliveredFrames('a') as $line) {
            if (ScriptedPeerTransport::frameType($line) !== PeerTopicSnapshotDTO::MESSAGE_TYPE) {
                continue;
            }
            $frame = PeerDTO::fromWire($line);
            self::assertInstanceOf(PeerTopicSnapshotDTO::class, $frame);
            if (in_array($frame->topic, [PeerTopicName::HostedAgents, PeerTopicName::PlacementView], true)) {
                self::assertArrayNotHasKey($frame->topic->value, $pictures);
                $pictures[$frame->topic->value] = $frame->picture;
            }
        }
        self::assertInstanceOf(HostedAgentsPicture::class, $pictures[PeerTopicName::HostedAgents->value] ?? null);
        self::assertInstanceOf(PlacementViewPicture::class, $pictures[PeerTopicName::PlacementView->value] ?? null);
    }

    /**
     * @param ScriptedPeerPipe $pipe Connection to inspect
     * @param string $node Local node
     * @return PeerLink Local peer client attached to the given pipe
     */
    private function endpoint(ScriptedPeerPipe $pipe, string $node): PeerLink
    {
        foreach ($this->network->server($node)->getClients() as $client) {
            if ($client->getSocket() === $pipe->endFor($node)) {
                return $client;
            }
        }
        self::fail("No link on the scripted pipe at {$node}");
    }

    /**
     * Move one direction of this pipe only, under each endpoint's own cluster context.
     *
     * @param ScriptedPeerPipe $pipe Connection to drive
     * @param string $from Writing node
     * @param string $to Reading node
     */
    private function relay(ScriptedPeerPipe $pipe, string $from, string $to): void
    {
        $this->network->within($from, fn () => $this->endpoint($pipe, $from)->write());
        $this->network->within($to, fn () => $this->endpoint($pipe, $to)->read());
    }

    /**
     * Advances only parser turns from the bytes already read on the new pipe.
     *
     * @param ScriptedPeerPipe $pipe Connection that just read its handshake and bootstrap
     * @param string $node Endpoint with a possible parser continuation
     */
    private function finishBufferedInput(ScriptedPeerPipe $pipe, string $node): void
    {
        $this->network->within($node, function () use ($pipe, $node): void {
            $link = $this->endpoint($pipe, $node);
            $ready = Closure::bind(static fn (): bool => $link->readBufferReady, null, AbstractClient::class);
            for ($turn = 0; $turn < 64 && $ready(); ++$turn) {
                $link->read();
            }
            self::assertFalse($ready());
        });
    }
}
