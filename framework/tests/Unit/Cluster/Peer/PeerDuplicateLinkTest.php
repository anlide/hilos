<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\DbSyncSink;
use Hilos\Cluster\Peer\DTO\PeerDbSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHelloDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeConfirmDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeDecisionDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerDial;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\RtSyncSink;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Hilos;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\TruthSource\RtNodeSourceMap;
use Hilos\TruthSource\RtReplicaConfirmation;
use Hilos\TruthSource\RtReplicaOriginMap;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Two links between the same pair of nodes, on real peer servers over scripted pipes. The accepting node decides on
 * the hello which link stays, and its welcome carries the verdict: the link dialed by the smaller node id wins, one
 * dialed by the larger holds only while no such link works, waits or is being dialed, and a new link of the same
 * dialer replaces its previous one only by resuming their session. The dialing node checks the verdict against its
 * own state. The link that loses closes without the node leaving: a switch is not a departure.
 *
 * A scripted seed learns its target from the certificate after TLS. A known dial registers its target before TLS.
 */
final class PeerDuplicateLinkTest extends TestCase
{
    use PeerResendWindowScenario;

    private const string COLLECTION = 'orders';

    private ScriptedPeerNetwork $network;

    /** @var list<string> What the sinks were handed, in order: an RT write as `rt <row>`, a DB fact as `db <row>` */
    private array $applied = [];

    /** @var list<?PeerLink> Current session writer observed by each instrumented DB callback */
    private array $dbWriters = [];

    /** @var string File the peer servers log to */
    private string $log;

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        $this->network->addNode('a');
        $this->network->addNode('b');
        $this->network->within('a', function (): void {
            Hilos::$cluster->registerRtSyncSink($this->createStub(RtSyncSink::class));
        });
        $this->network->within('b', function (): void {
            $rt = $this->createStub(RtSyncSink::class);
            $rt->method('applyRemoteRtSync')->willReturnCallback(function (string $nodeId, string $type, SignalDTO $signal): void {
                $write = $signal->data;
                self::assertInstanceOf(RtSyncCreatedSignalData::class, $write);
                $this->applied[] = 'rt ' . $write->stateId;
                // The daemon's dispatch settles a write once it applied it; without that the stream answers it refused.
                RtSyncStreamSettle::settle($write, true);
            });
            $rt->method('captureRtSyncReceipt')->willReturnCallback(
                static fn (string $nodeId): RtReplicaConfirmation => new RtReplicaOriginMap()->captureConfirmation($nodeId, new RtNodeSourceMap()),
            );
            Hilos::$cluster->registerRtSyncSink($rt);
            $db = $this->createStub(DbSyncSink::class);
            $db->method('applyRemoteDbSync')->willReturnCallback(function (string $nodeId, string $type, SignalDTO $signal): void {
                $this->applied[] = 'db ' . $signal->data->idString;
            });
            Hilos::$cluster->registerDbSyncSink($db);
            PeerSourceInterestFrames::publish($this->network->server('b'), [self::COLLECTION], []);
        });
        $log = tempnam(sys_get_temp_dir(), 'peer-duplicate-link');
        self::assertIsString($log);
        $this->log = $log;
        Logger::setLogFile($log);
    }

    protected function tearDown(): void
    {
        try {
            $this->network->close();
        } finally {
            Logger::resetLogFile();
            unlink($this->log);
        }
    }

    /**
     * Both nodes dial at once, and each hello reaches the other before any welcome. Whichever hello is read first,
     * the pair settles on the link a dialed: b keeps it on its hello, and a refuses b's while its own dial waits.
     *
     * @param string $firstReader Node that reads the other's hello first
     */
    #[TestWith(['a'])]
    #[TestWith(['b'])]
    public function testCrossedDialsSettleOnTheLinkTheSmallerIdDialed(string $firstReader): void
    {
        $byA = $this->network->link('a', 'b');
        $byB = $this->network->link('b', 'a');
        $this->network->within('a', $this->endpoint($byA, 'a')->write(...));
        $this->network->within('b', $this->endpoint($byB, 'b')->write(...));
        foreach ($firstReader === 'a' ? [[$byB, 'a'], [$byA, 'b']] : [[$byA, 'b'], [$byB, 'a']] as [$pipe, $reader]) {
            $this->network->within($reader, $this->endpoint($pipe, $reader)->read(...));
        }
        $this->network->run();

        self::assertTrue($this->welcome($byA, 'b')->keepNew);
        self::assertFalse($this->welcome($byB, 'a')->keepNew);
        self::assertTrue($byB->isCut());
        self::assertFalse($byA->isCut());
        $this->assertWorkingOn($byA);
        $this->assertNoDeparture();
    }

    /**
     * Both seed dials are certified and waiting for welcome when either hello is read.
     *
     * @param string $firstTls Dialer whose TLS completes first
     * @param string $firstReader Acceptor that reads the other's hello first
     */
    #[TestWith(['a', 'a'])]
    #[TestWith(['a', 'b'])]
    #[TestWith(['b', 'a'])]
    #[TestWith(['b', 'b'])]
    public function testCertifiedCrossedSeedDialsResumeTheLiveSession(string $firstTls, string $firstReader): void
    {
        $previous = $this->network->link('b', 'a');
        $this->network->run();
        $sessionId = $this->session('a', 'b')->id;

        $byA = $this->network->link('a', 'b', delayDialerTls: true, delayAcceptorTls: true);
        $byB = $this->network->link('b', 'a', delayDialerTls: true, delayAcceptorTls: true);
        foreach ($firstTls === 'a' ? ['a' => $byA, 'b' => $byB] : ['b' => $byB, 'a' => $byA] as $dialer => $pipe) {
            $this->writeHelloAfterTls($pipe, $dialer);
        }
        self::assertSame('b', $this->endpoint($byA, 'a')->certifiedPeerName());
        self::assertTrue($this->endpoint($byA, 'a')->awaitsWelcome());
        foreach ($firstReader === 'a' ? ['a' => $byB, 'b' => $byA] : ['b' => $byA, 'a' => $byB] as $reader => $pipe) {
            $pipe->acceptorEnd()->completeHandshake();
            $this->network->within($reader, $this->endpoint($pipe, $reader)->read(...));
        }
        // Let b read the refusal before a reads the winning welcome.
        $this->network->within('a', $this->endpoint($byB, 'a')->write(...));
        $this->network->within('b', $this->endpoint($byB, 'b')->read(...));
        $this->network->run();

        self::assertFalse($this->welcome($byB, 'a')->keepNew);
        self::assertTrue($byB->isCut());
        self::assertTrue($previous->isCut());
        $this->assertCrossedDialsResumed($sessionId, $byA, $byB);
        $this->assertWorkingOn($byA);
    }

    /**
     * a offers a resume to b's early hello while its own seed has no certified name. b can confirm
     * that offer or read a's hello first and give way on the welcome it reads afterwards.
     *
     * @param bool $largerWelcomeFirst Whether b reads its welcome before a's hello
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testCrossedSeedDialsResumeAfterAnEarlyHello(bool $largerWelcomeFirst): void
    {
        $previous = $this->network->link('b', 'a');
        $this->network->run();
        $sessionId = $this->session('a', 'b')->id;

        $byA = $this->network->link('a', 'b', delayDialerTls: true, delayAcceptorTls: true);
        $byB = $this->network->link('b', 'a', delayDialerTls: true, delayAcceptorTls: true);
        $dialerB = $this->endpoint($byB, 'b');
        $acceptorA = $this->endpoint($byB, 'a');
        $this->writeHelloAfterTls($byB, 'b');
        self::assertNull($this->network->server('a')->dialedNodeId($this->endpoint($byA, 'a')));
        $byB->acceptorEnd()->completeHandshake();
        $this->network->within('a', $acceptorA->read(...));
        $this->network->within('a', $acceptorA->write(...));
        $this->assertSessionWritersOn($previous);

        if ($largerWelcomeFirst) {
            $this->network->within('b', $dialerB->read(...));
            $this->network->within('b', $dialerB->write(...));
            $this->assertSessionWritersOn($previous);
        }
        $this->writeHelloAfterTls($byA, 'a');
        $byA->acceptorEnd()->completeHandshake();
        $winnerB = $this->endpoint($byA, 'b');
        $this->network->within('b', $winnerB->read(...));
        $this->network->within('b', $winnerB->write(...));
        if (!$largerWelcomeFirst) {
            $this->network->within('b', $dialerB->read(...));
            self::assertFalse($dialerB->awaitsWelcome());
            $this->assertSessionWritersOn($previous);
            self::assertFalse($dialerB->hasPendingWrite(), 'b gives way without sending a confirmation');
        }
        $this->network->run();

        $welcomeB = $this->welcome($byB, 'a');
        self::assertTrue($welcomeB->keepNew);
        self::assertSame($sessionId, $welcomeB->session?->id);
        self::assertTrue($byB->isCut());
        self::assertTrue($previous->isCut());
        $this->assertCrossedDialsResumed($sessionId, $byA, $byB);
        $this->assertWorkingOn($byA);
    }

    /** A known dial counts for the tie-break while its TLS is still pending. */
    public function testKnownCrossedDialRefusesTheEarlyHelloBeforeItsTlsCompletes(): void
    {
        $previous = $this->network->link('b', 'a');
        $this->network->run();
        $sessionId = $this->session('a', 'b')->id;

        $byA = $this->network->link('a', 'b', delayDialerTls: true, knownDialAddress: new PeerAddress('10.0.0.2', 8095));
        $byB = $this->network->link('b', 'a', delayDialerTls: true, delayAcceptorTls: true);
        $dialerA = $this->endpoint($byA, 'a');
        self::assertNull($dialerA->certifiedPeerName());
        self::assertSame('b', $this->network->server('a')->dialedNodeId($dialerA));
        $this->writeHelloAfterTls($byB, 'b');
        $byB->acceptorEnd()->completeHandshake();
        $this->network->run();

        self::assertTrue($byA->dialerEnd()->needsHandshake());
        self::assertFalse($this->welcome($byB, 'a')->keepNew);
        self::assertTrue($byB->isCut());
        $this->assertSessionWritersOn($previous);

        $this->writeHelloAfterTls($byA, 'a');
        $this->network->run();

        self::assertTrue($previous->isCut());
        $this->assertCrossedDialsResumed($sessionId, $byA, $byB);
        $this->assertWorkingOn($byA);
    }

    /**
     * A node dials the same peer twice at once - a seed and the node itself - and both hellos carry the claim taken
     * before either link settled a session: none, on a first contact. The accepting node keeps the hello it reads
     * first and refuses the other, which offers a fresh session in place of the one the kept link works for.
     * Whichever hello and whichever welcome comes first, the pair works on one link of one session and neither node
     * leaves. A later dial of the same node, which resumes that session, still replaces the link.
     *
     * @param string $dialer Node dialing both links
     * @param string $acceptor Node accepting both links
     * @param int $firstHello Dial whose hello the acceptor reads first
     * @param int $firstWelcome Dial whose welcome the dialer reads first
     */
    #[TestWith(['a', 'b', 0, 0])]
    #[TestWith(['a', 'b', 0, 1])]
    #[TestWith(['a', 'b', 1, 0])]
    #[TestWith(['a', 'b', 1, 1])]
    #[TestWith(['b', 'a', 0, 0])]
    #[TestWith(['b', 'a', 0, 1])]
    #[TestWith(['b', 'a', 1, 0])]
    #[TestWith(['b', 'a', 1, 1])]
    public function testTwoDialsOfOneNodeAtOnceSettleOnOneSession(string $dialer, string $acceptor, int $firstHello, int $firstWelcome): void
    {
        $dials = [$this->network->link($dialer, $acceptor), $this->network->link($dialer, $acceptor)];
        foreach ($dials as $pipe) {
            $this->network->within($dialer, $this->endpoint($pipe, $dialer)->write(...));
        }
        foreach ([$firstHello, 1 - $firstHello] as $index) {
            $this->network->within($acceptor, $this->endpoint($dials[$index], $acceptor)->read(...));
        }
        foreach ($dials as $pipe) {
            $this->network->within($acceptor, $this->endpoint($pipe, $acceptor)->write(...));
        }
        foreach ([$firstWelcome, 1 - $firstWelcome] as $index) {
            $this->network->within($dialer, $this->endpoint($dials[$index], $dialer)->read(...));
        }
        $this->network->run();

        $kept = $dials[$firstHello];
        $refused = $dials[1 - $firstHello];
        self::assertTrue($this->welcome($kept, $acceptor)->keepNew);
        self::assertFalse($this->welcome($refused, $acceptor)->keepNew);
        self::assertTrue($refused->isCut());
        self::assertFalse($kept->isCut());
        $this->assertWorkingOn($kept);
        $session = $this->session('a', 'b');
        self::assertSame($session->id, $this->session('b', 'a')->id, 'Both nodes work for the session of the kept link');
        $this->assertNoDeparture();

        $again = $this->network->link($dialer, $acceptor);
        $this->network->run();
        self::assertTrue($this->welcome($again, $acceptor)->keepNew);
        self::assertTrue($kept->isCut());
        $this->assertWorkingOn($again);
        self::assertSame($session, $this->session('a', 'b'), 'The resuming dial keeps the node session');
        $this->assertNoDeparture();
    }

    /** Two late seeds must preserve a common writer even when the dialer reads the second pipe first. */
    public function testTwoLateSeedDialsOfOneNodeKeepACommonWriter(): void
    {
        $previous = $this->network->link('a', 'b');
        $this->network->run();
        $sessionId = $this->session('a', 'b')->id;

        $first = $this->network->link('a', 'b', delayDialerTls: true, seedAddress: new PeerAddress('10.0.0.2', 8095));
        $second = $this->network->link('a', 'b', delayDialerTls: true, seedAddress: new PeerAddress('10.0.0.3', 8095));
        $firstDialer = $this->endpoint($first, 'a');
        $secondDialer = $this->endpoint($second, 'a');
        $server = $this->network->server('a');
        self::assertNull($server->dialedNodeId($firstDialer));
        self::assertNull($server->dialedNodeId($secondDialer));
        $this->writeHelloAfterTls($first, 'a');
        $this->writeHelloAfterTls($second, 'a');
        self::assertSame('b', $firstDialer->certifiedPeerName());
        self::assertSame('b', $secondDialer->certifiedPeerName());

        $firstAcceptor = $this->endpoint($first, 'b');
        $secondAcceptor = $this->endpoint($second, 'b');
        $this->network->within('b', $firstAcceptor->read(...));
        self::assertSame($sessionId, $this->singleHello($first, 'a')->session?->id);
        $beforeWelcome = $first->movedBytes();
        $this->network->within('b', $firstAcceptor->write(...));
        self::assertGreaterThan($beforeWelcome, $first->movedBytes(), 'The first welcome is already on the wire');
        $this->network->within('b', $secondAcceptor->read(...));
        $this->network->within('b', $secondAcceptor->write(...));
        $this->network->within('a', $secondDialer->read(...));
        $this->network->within('a', $firstDialer->read(...));

        self::assertTrue($this->welcome($first, 'b')->keepNew);
        $this->assertSessionWritersOn($previous);
        self::assertTrue($firstDialer->hasPendingWrite(), 'The first accepted offer awaits its decision');
        self::assertSame([], $second->deliveredFrames('b'));
        $this->network->run();

        self::assertSame($sessionId, $this->singleHello($second, 'a')->session?->id);
        self::assertTrue($this->welcome($second, 'b')->keepNew);
        self::assertSame($sessionId, $this->session('a', 'b')->id);
        self::assertSame($sessionId, $this->session('b', 'a')->id);
        $this->assertWorkingOn($second);
        $this->assertNoDeparture();
    }

    /** A TLS-ready seed is woken through the client's event-loop ticket when the preceding dial times out. */
    #[TestWith([true], 'the first hello is still held by the pipe')]
    #[TestWith([false], 'the first hello is already readable')]
    public function testLateSeedWakesWhenThePrecedingHelloTimesOut(bool $holdFirstHello): void
    {
        $previous = $this->network->link('a', 'b');
        $this->network->run();
        $sessionId = $this->session('a', 'b')->id;
        $first = $this->network->link('a', 'b', delayDialerTls: true, seedAddress: new PeerAddress('10.0.0.2', 8095));
        $second = $this->network->link('a', 'b', delayDialerTls: true, seedAddress: new PeerAddress('10.0.0.3', 8095));
        $firstDialer = $this->endpoint($first, 'a');
        $secondDialer = $this->endpoint($second, 'a');
        if ($holdFirstHello) {
            $first->hold('a');
        }
        $this->writeHelloAfterTls($first, 'a');
        self::assertGreaterThan(0, $first->movedBytes());
        self::assertSame([], $first->deliveredFrames('a'), 'The first acceptor has not run yet');

        $loop = new EventLoop();
        try {
            $secondDialer->attachEventLoop($loop, $secondDialer->write(...));
            $second->dialerEnd()->completeHandshake();
            $this->network->within('a', $loop->tick(...));
            self::assertSame(0, $second->movedBytes());
            self::assertFalse($loop->hasReadyWork(), 'The waiting hello leaves the client idle');

            $this->network->within('a', Closure::bind(function (): void {
                $this->lastHeardAt -= $this->linkTimeoutSec;
                $this->onTick();
            }, $firstDialer, PeerLink::class));
            self::assertTrue($firstDialer->closedBySilence());
            $this->network->within('a', fn () => $this->network->server('a')->dropClient($firstDialer));
            self::assertTrue($loop->hasReadyWork(), 'Closing the first dial wakes the ready second dial');
            $this->network->within('a', $loop->tick(...));
            self::assertGreaterThan(0, $second->movedBytes());
        } finally {
            $secondDialer->detachEventLoop();
            $loop->close();
        }

        $secondAcceptor = $this->endpoint($second, 'b');
        $this->network->within('b', $secondAcceptor->read(...));
        $this->network->within('b', $secondAcceptor->write(...));
        $this->network->within('a', $secondDialer->read(...));
        $this->network->within('a', $secondDialer->write(...));
        $this->network->within('b', $secondAcceptor->read(...));
        $this->network->within('b', $secondAcceptor->write(...));
        $this->network->within('a', $secondDialer->read(...));
        self::assertSame($secondDialer, $this->session('a', 'b')->writer());
        self::assertSame([], $first->deliveredFrames('a'));

        $firstAcceptor = $this->endpoint($first, 'b');
        $this->network->within('b', $firstAcceptor->read(...));
        self::assertTrue($firstAcceptor->shouldClose(), 'The accepting end reaches EOF');
        $this->network->within('b', fn () => $this->network->server('b')->dropClient($firstAcceptor));
        if (!$holdFirstHello) {
            self::assertSame($sessionId, $this->singleHello($first, 'a')->session?->id);
        }
        $this->network->run();
        self::assertSame($sessionId, $this->singleHello($second, 'a')->session?->id);
        self::assertSame($sessionId, $this->session('a', 'b')->id);
        self::assertSame($sessionId, $this->session('b', 'a')->id);
        $this->assertWorkingOn($second);
        $this->assertNoDeparture();
    }

    /** A certified refusal from a node at a reused address frees the dial waiting for the old target. */
    public function testLateSeedWakesWhenAWelcomeChangesTheKnownDialTarget(): void
    {
        $this->network->addNode('c');
        $old = $this->network->link('a', 'b');
        $this->network->link('a', 'c');
        $this->network->run();
        $sessionId = $this->session('a', 'b')->id;
        $old->cut();
        $this->network->run();

        $redirected = $this->network->link('a', 'c', delayDialerTls: true, knownDialAddress: new PeerAddress('10.0.0.2', 8095));
        $redirectedDialer = $this->endpoint($redirected, 'a');
        $server = $this->network->server('a');
        $dial = new ReflectionMethod(PeerServer::class, 'dialForLink')->invoke($server, $redirectedDialer);
        self::assertInstanceOf(PeerDial::class, $dial);
        $dial->remoteNodeId = 'b';
        $this->writeHelloAfterTls($redirected, 'a');
        self::assertSame('c', $redirectedDialer->certifiedPeerName());

        $seed = $this->network->link('a', 'b', delayDialerTls: true, seedAddress: new PeerAddress('10.0.0.3', 8095));
        $seedDialer = $this->endpoint($seed, 'a');
        $loop = new EventLoop();
        try {
            $seedDialer->attachEventLoop($loop, $seedDialer->write(...));
            $seed->dialerEnd()->completeHandshake();
            $this->network->within('a', $loop->tick(...));
            self::assertSame(0, $seed->movedBytes());
            self::assertFalse($loop->hasReadyWork());

            $redirectedAcceptor = $this->endpoint($redirected, 'c');
            $this->network->within('c', $redirectedAcceptor->read(...));
            self::assertSame($sessionId, $this->singleHello($redirected, 'a')->session?->id);
            $this->network->within('c', $redirectedAcceptor->write(...));
            $this->network->within('a', $redirectedDialer->read(...));
            $welcome = $this->welcome($redirected, 'c');
            self::assertFalse($welcome->keepNew);
            self::assertSame('c', $welcome->nodeId);
            self::assertSame('c', $dial->remoteNodeId);
            self::assertTrue($loop->hasReadyWork(), 'Welcoming the dial as c wakes the seed to b');
            $this->network->within('a', $loop->tick(...));
            self::assertGreaterThan(0, $seed->movedBytes());
        } finally {
            $seedDialer->detachEventLoop();
            $loop->close();
        }

        $this->network->run();
        self::assertSame($sessionId, $this->singleHello($seed, 'a')->session?->id);
        self::assertSame($sessionId, $this->session('a', 'b')->id);
        self::assertSame($sessionId, $this->session('b', 'a')->id);
        $this->assertSessionWritersOn($seed);
        self::assertSame([], $this->network->membership('a')->left);
        self::assertSame([], $this->network->membership('b')->left);
    }

    /** Expiry of a detached session wakes the waiting seed before its own socket expires. */
    public function testLateSeedWakesWhenTheDetachedSessionExpires(): void
    {
        $old = $this->network->link('a', 'b');
        $this->network->run();
        $sessionId = $this->session('a', 'b')->id;
        $old->cut();
        $this->network->run();
        self::assertNull($this->network->server('a')->uploadSessionToNode('b')?->writer());
        self::assertSame([], $this->network->membership('a')->left);

        $waiting = $this->network->link('a', 'b', delayDialerTls: true, seedAddress: new PeerAddress('10.0.0.2', 8095));
        $inFlight = $this->network->link('a', 'b', delayDialerTls: true, seedAddress: new PeerAddress('10.0.0.3', 8095));
        $waitingDialer = $this->endpoint($waiting, 'a');
        $inFlightDialer = $this->endpoint($inFlight, 'a');
        $this->writeHelloAfterTls($inFlight, 'a');
        self::assertTrue($inFlightDialer->hasHelloInFlight());
        self::assertSame($sessionId, $this->network->server('a')->sessionClaimFor('b')?->id);

        $loop = new EventLoop();
        try {
            $waitingDialer->attachEventLoop($loop, static function () use ($waitingDialer): void {
                $waitingDialer->onTick();
                $waitingDialer->write();
            });
            $waiting->dialerEnd()->completeHandshake();
            $this->network->within('a', $loop->tick(...));
            self::assertSame(0, $waiting->movedBytes());
            self::assertFalse($loop->hasReadyWork());

            $this->network->outlast('a', 'b');
            self::assertNull($this->network->server('a')->sessionClaimFor('b'));
            self::assertSame(['b'], $this->network->membership('a')->left);
            self::assertSame(['b'], $this->network->membership('a')->joined);
            self::assertFalse($inFlightDialer->shouldClose());
            self::assertTrue($loop->hasReadyWork(), 'Ending the detached session wakes the waiting hello');
            $this->network->within('a', $loop->tick(...));
            self::assertFalse($waitingDialer->shouldClose());
            $this->network->within('b', $this->endpoint($waiting, 'b')->read(...));
            self::assertNull($this->singleHello($waiting, 'a')->session);
        } finally {
            $waitingDialer->detachEventLoop();
            $loop->close();
        }
    }

    /**
     * The welcome on b's dial keeps it, yet b already works over the link a dialed after it: a judged b's hello
     * before its own dial existed. b, the larger id, gives way: it activates nothing on its dial and parses
     * nothing more there, and a closes that link once it switches to its own. The earlier cut is no departure: the
     * session waited for the node, and a's dial resumes it.
     */
    public function testADialerThatWorksOverTheSmallerIdsLinkGivesWayOnAKeptWelcome(): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $first->cut();
        $this->network->run();
        $session = $this->session('a', 'b');
        $byB = $this->network->link('b', 'a');
        $byB->hold('a');
        $this->network->run();
        $this->send($this->fact('1'));
        $this->network->run();
        $byA = $this->network->link('a', 'b');
        $byA->hold('b');
        $this->network->run();

        $byB->release('a');
        $this->network->run();
        self::assertTrue($this->welcome($byB, 'a')->keepNew);
        self::assertFalse($byB->isCut(), 'The giving way side leaves the close to the other side');
        self::assertSame([], $this->applied, 'b parses nothing behind the welcome it gave way on');
        $byA->release('b');
        $this->network->run();

        self::assertTrue($byB->isCut());
        $this->assertWorkingOn($byA);
        self::assertSame(['db 1'], $this->applied);
        self::assertSame(['1'], $this->dbSyncIds($byA));
        self::assertSame($session, $this->session('a', 'b'));
        self::assertSame($session->id, $this->session('b', 'a')->id);
        foreach (['a' => 'b', 'b' => 'a'] as $node => $peer) {
            self::assertSame([], $this->network->membership($node)->left, 'The cut is no departure: the session resumed');
            self::assertSame([$peer], $this->network->membership($node)->joined);
        }
    }

    /**
     * b loses the link a works over, and its session with a ends, while a has not heard of it. The next dial of a
     * carries the claim of that session; b offers a fresh one and keeps the link. The kept welcome tells a that b no
     * longer holds a's working link - b would have refused the new one otherwise - so a takes the verdict at once:
     * it ends the old session and works on the new link. Each node leaves the other once, for the session that
     * ended, and joins it again.
     */
    public function testADialerTakesAKeptFreshWelcomeOverItsWorkingLinkThePeerLost(): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $old = $this->session('a', 'b');
        $first->vanish('b');
        $ended = $this->session('b', 'a');
        $this->network->within('b', static fn () => $ended->session->end(PeerSessionEndReason::Silence));
        $this->network->run();
        self::assertFalse($first->isCut(), 'a still holds the link b lost');
        self::assertSame($old, $this->session('a', 'b'));
        $new = $this->network->link('a', 'b');
        $this->network->run();

        self::assertTrue($this->welcome($new, 'b')->keepNew);
        self::assertTrue($first->isCut());
        $this->assertWorkingOn($new);
        $fresh = $this->session('a', 'b');
        self::assertNotSame($old->id, $fresh->id);
        self::assertSame($fresh->id, $this->session('b', 'a')->id);
        foreach (['a' => 'b', 'b' => 'a'] as $node => $peer) {
            self::assertSame([$peer], $this->network->membership($node)->left, 'Each node leaves once, for the session that ended');
            self::assertSame([$peer, $peer], $this->network->membership($node)->joined);
        }
    }

    /**
     * A new link of the same dialer replaces its previous one after four handshake frames, whichever node dialed.
     * The node session stays and neither node leaves.
     *
     * @param string $dialer Node dialing both links
     * @param string $acceptor Node accepting both links
     */
    #[TestWith(['a', 'b'])]
    #[TestWith(['b', 'a'])]
    public function testANewLinkOfTheSameDialerReplacesItsPreviousOne(string $dialer, string $acceptor): void
    {
        $previous = $this->network->link($dialer, $acceptor);
        $this->network->run();
        $session = $this->session('a', 'b');
        $new = $this->network->link($dialer, $acceptor);
        $this->network->run();

        self::assertTrue($this->welcome($new, $acceptor)->keepNew);
        $frames = array_values(array_filter($this->network->journal(), static fn (string $event): bool => str_starts_with($event, 'p2 ')));
        self::assertSame([
            "p2 {$dialer}>{$acceptor} " . PeerHelloDTO::MESSAGE_TYPE,
            "p2 {$acceptor}>{$dialer} " . PeerWelcomeDTO::MESSAGE_TYPE,
            "p2 {$dialer}>{$acceptor} " . PeerResumeConfirmDTO::MESSAGE_TYPE,
            "p2 {$acceptor}>{$dialer} " . PeerResumeDecisionDTO::MESSAGE_TYPE,
        ], array_slice($frames, 1, 4));
        $confirm = PeerDTO::fromWire($new->deliveredFrames($dialer)[1]);
        $decision = PeerDTO::fromWire($new->deliveredFrames($acceptor)[1]);
        self::assertInstanceOf(PeerResumeConfirmDTO::class, $confirm);
        self::assertInstanceOf(PeerResumeDecisionDTO::class, $decision);
        self::assertTrue($decision->accepted);
        self::assertSame($session->id, $confirm->sessionId);
        self::assertSame($session->id, $decision->sessionId);
        self::assertTrue($previous->isCut());
        self::assertFalse($new->isCut());
        $this->assertWorkingOn($new);
        self::assertSame($session, $this->session('a', 'b'), 'The replacement keeps the node session');
        $this->assertNoDeparture();
    }

    /** A candidate that disappears before answering its welcome cannot take the session from the old pipe. */
    public function testCandidateLostBeforeConfirmKeepsBothOldWriters(): void
    {
        $previous = $this->network->link('a', 'b');
        $this->network->run();
        $sessionId = $this->session('a', 'b')->id;

        $candidate = $this->network->link('a', 'b');
        $candidate->hold('b');
        $this->network->run();
        self::assertSame($sessionId, $this->singleHello($candidate, 'a')->session?->id);
        self::assertSame([], $candidate->deliveredFrames('b'));

        $candidate->vanish('a');
        $this->network->run();
        self::assertFalse($candidate->acceptorEnd()->isEndOfStream());
        $this->assertSessionWritersOn($previous);

        $candidate->cut();
        $this->network->run();
        $this->assertWorkingOn($previous);
        $this->send($this->fact('1'));
        $this->network->run();
        self::assertSame(['1'], $this->dbSyncIds($previous));
        self::assertSame(['db 1'], $this->applied);
        self::assertSame($sessionId, $this->session('a', 'b')->id);
        self::assertSame($sessionId, $this->session('b', 'a')->id);
        $this->assertNoDeparture();
    }

    /** A cut after sending the held positive decision leaves both peers on their original writer. */
    public function testCandidateLostBeforeDecisionIsReadKeepsBothOldWriters(): void
    {
        $previous = $this->network->link('a', 'b');
        $this->network->run();
        $sessionId = $this->session('a', 'b')->id;

        $candidate = $this->network->link('a', 'b');
        $dialer = $this->endpoint($candidate, 'a');
        $acceptor = $this->endpoint($candidate, 'b');
        $this->network->within('a', $dialer->write(...));
        $this->network->within('b', $acceptor->read(...));
        $this->network->within('b', $acceptor->write(...));
        $this->network->within('a', $dialer->read(...));
        self::assertTrue($this->welcome($candidate, 'b')->keepNew);
        $this->assertSessionWritersOn($previous);

        $candidate->hold('b');
        $candidate->cutAfterFirst('b', PeerResumeDecisionDTO::MESSAGE_TYPE);
        $this->network->run();
        self::assertTrue($candidate->isCut(), 'The decision reached the fault before the dialer could read it');
        self::assertCount(1, $candidate->deliveredFrames('b'));
        $confirm = PeerDTO::fromWire($candidate->deliveredFrames('a')[1]);
        self::assertInstanceOf(PeerResumeConfirmDTO::class, $confirm);
        self::assertSame($sessionId, $confirm->sessionId);

        $this->assertWorkingOn($previous);
        $this->send($this->fact('1'));
        $this->network->run();
        self::assertSame(['1'], $this->dbSyncIds($previous));
        self::assertSame(['db 1'], $this->applied);
        self::assertSame($sessionId, $this->session('a', 'b')->id);
        self::assertSame($sessionId, $this->session('b', 'a')->id);
        $this->assertNoDeparture();
    }

    /** A preferred dial displaces a pending resume even when its genuine confirm was already in flight. */
    public function testSupersededResumeClosesBeforeReadingItsLateConfirm(): void
    {
        $previous = $this->network->link('b', 'a');
        $this->recordDbOn('a');
        $this->network->within('a', fn () => PeerSourceInterestFrames::publish($this->network->server('a'), [self::COLLECTION], []));
        $this->network->run();
        $atA = $this->session('a', 'b');
        $atB = $this->session('b', 'a');

        $pending = $this->network->link('b', 'a');
        [$pendingDialer, $pendingAcceptor] = $this->readResumeWelcome($pending, 'b', 'a');
        $pending->hold('b');
        $this->network->within('b', $pendingDialer->write(...));
        self::assertSame(new PeerResumeConfirmDTO($atA->id)->toJson() . "\n", $pending->acceptorEnd()->heldInput());
        $this->assertSessionWritersOn($previous);

        $winner = $this->network->link('a', 'b');
        $this->network->settleResumeBeforeOldClose($winner, 'a', 'b');
        $this->assertSessionWritersOn($winner);
        self::assertTrue($pendingAcceptor->shouldClose());
        self::assertFalse($pending->isCut(), 'The retired endpoint still has a physical pipe');

        $pending->release('b');
        $this->network->within('a', $pendingAcceptor->read(...));
        self::assertSame([PeerHelloDTO::MESSAGE_TYPE], array_map(ScriptedPeerTransport::frameType(...), $pending->deliveredFrames('b')));
        $this->network->run();
        self::assertTrue($pending->isCut());
        self::assertSame([PeerWelcomeDTO::MESSAGE_TYPE], array_map(ScriptedPeerTransport::frameType(...), $pending->deliveredFrames('a')));

        $this->send($this->fact('1'));
        $this->network->run();
        $this->send($this->fact('2', origin: 'b'), 'b');
        $this->network->run();
        self::assertSame(['1'], $this->dbSyncIds($winner));
        self::assertSame(['2'], $this->dbSyncIds($winner, 'b'));
        self::assertSame(['db 1', 'db 2'], $this->applied);
        self::assertSame([$this->endpoint($winner, 'a')], $this->dbWriters);
        self::assertSame($atA, $this->session('a', 'b'));
        self::assertSame($atB, $this->session('b', 'a'));
        $this->assertWorkingOn($winner);
        $this->assertNoDeparture();
    }

    /** A new start can take the incoming slot before the previous process's pending pipe reports EOF. */
    public function testRestartDisplacesAResumeWaitingForConfirm(): void
    {
        $previous = $this->network->link('a', 'b');
        $this->recordDbOn('b');
        $this->network->run();
        $oldSession = $this->session('b', 'a');

        $pending = $this->network->link('a', 'b');
        [$pendingDialer, $pendingAcceptor] = $this->readResumeWelcome($pending, 'a', 'b');
        $pending->hold('a');
        $this->network->within('a', $pendingDialer->write(...));
        self::assertSame(new PeerResumeConfirmDTO($oldSession->id)->toJson() . "\n", $pending->acceptorEnd()->heldInput());
        $pending->release('a');
        $this->assertSessionWritersOn($previous);

        // The dialer has given up locally, but the acceptor still holds its pending offer.
        $this->network->within('a', $pendingDialer->markShouldClose(...));
        $sameStart = $this->network->link('a', 'b');
        $sameDialer = $this->endpoint($sameStart, 'a');
        $sameAcceptor = $this->endpoint($sameStart, 'b');
        $this->network->within('a', $sameDialer->write(...));
        $this->network->within('b', $sameAcceptor->read(...));
        $this->network->within('b', $sameAcceptor->write(...));
        $this->network->within('a', $sameDialer->read(...));
        self::assertSame($oldSession->remoteStart, $this->singleHello($sameStart, 'a')->start);
        self::assertFalse($this->welcome($sameStart, 'b')->keepNew);
        self::assertFalse($pendingAcceptor->shouldClose());
        $this->assertSessionWritersOn($previous);
        $this->assertNoDeparture();

        $this->network->restart('a', silently: true);
        self::assertFalse($pending->acceptorEnd()->isEndOfStream());
        $fresh = $this->network->link('a', 'b');
        $freshDialer = $this->endpoint($fresh, 'a');
        $freshAcceptor = $this->endpoint($fresh, 'b');
        $this->network->within('a', $freshDialer->write(...));
        $this->network->within('b', $freshAcceptor->read(...));
        $this->network->within('b', $freshAcceptor->write(...));
        $this->network->within('a', $freshDialer->read(...));
        $hello = $this->singleHello($fresh, 'a');
        $welcome = $this->welcome($fresh, 'b');
        self::assertNull($hello->session);
        self::assertNotSame($oldSession->remoteStart, $hello->start);
        self::assertTrue($welcome->keepNew, 'The certified new start takes the incoming slot');
        self::assertNotSame($oldSession->id, $welcome->session->id);
        self::assertSame(PeerSessionEndReason::NewStart, $oldSession->session->endReason());
        self::assertTrue($pendingAcceptor->shouldClose());
        self::assertFalse($pending->isCut(), 'The retired candidate still has its physical pipe');

        $this->network->within('b', $pendingAcceptor->read(...));
        $this->network->run();
        self::assertSame([PeerHelloDTO::MESSAGE_TYPE], array_map(ScriptedPeerTransport::frameType(...), $pending->deliveredFrames('a')));
        self::assertSame([PeerWelcomeDTO::MESSAGE_TYPE], array_map(ScriptedPeerTransport::frameType(...), $pending->deliveredFrames('b')));
        self::assertTrue($pending->isCut());
        $this->assertWorkingOn($fresh);
        self::assertSame($hello->start, $this->session('b', 'a')->remoteStart);
        self::assertSame($welcome->session->id, $this->session('a', 'b')->id);
        self::assertSame($welcome->session->id, $this->session('b', 'a')->id);
        self::assertNull($this->session('b', 'a')->session->endReason());
        self::assertSame(['a'], $this->network->membership('b')->left);
        self::assertSame(['a', 'a'], $this->network->membership('b')->joined);
        self::assertSame([], $this->network->membership('a')->left);
        self::assertSame(['b'], $this->network->membership('a')->joined);

        $this->send($this->fact('1'));
        $this->network->run();
        self::assertSame(['1'], $this->dbSyncIds($fresh));
        self::assertSame(['db 1'], $this->applied);
        self::assertSame([$freshAcceptor], $this->dbWriters);
    }

    /**
     * The old process's hello was already readable before it disappeared. It arrives during the new handshake.
     *
     * @param bool $releaseReaders Whether old bindings finish closing before the delayed hello is read
     * @param bool $cutCandidate Whether the recognized new pipe breaks while cleanup still holds its activation
     */
    #[TestWith([false, false], 'during cleanup')]
    #[TestWith([true, false], 'after releasing the waiting reader')]
    #[TestWith([false, true], 'after the new candidate closes')]
    public function testDelayedHelloLeavesTheRecognizedRestartInControl(bool $releaseReaders, bool $cutCandidate): void
    {
        $previous = $this->network->link('a', 'b');
        $this->recordDbOn('b');
        $this->network->run();
        $old = $this->session('b', 'a');
        $late = $this->network->link('a', 'b');
        $this->writeHelloAfterTls($late, 'a');

        $this->network->restart('a', silently: true);
        $fresh = $this->network->link('a', 'b');
        $server = $this->network->server('b');
        $freshAcceptor = $this->endpoint($fresh, 'b');
        $lateAcceptor = $this->endpoint($late, 'b');
        $loop = new EventLoop();
        try {
            $this->network->within('b', fn () => $server->attachEventLoop($loop));
            $remaining = PeerCleanup::STEPS_PER_TURN;
            $server->startPeerCleanup(static function () use (&$remaining): bool { return --$remaining > 0; });
            $this->writeHelloAfterTls($fresh, 'a');
            $this->network->within('b', $freshAcceptor->read(...));
            $this->network->within('b', $freshAcceptor->write(...));
            $this->network->within('a', $this->endpoint($fresh, 'a')->read(...));
            self::assertTrue($this->welcome($fresh, 'b')->keepNew);
            self::assertSame(PeerSessionEndReason::NewStart, $old->session->endReason());
            self::assertNull($server->sessionClaimFor('a'));
            self::assertFalse($previous->isCut());
            self::assertSame(['a'], $this->network->membership('b')->left);
            self::assertSame(['a'], $this->network->membership('b')->joined);

            if ($releaseReaders) {
                $this->network->within('b', $loop->tick(...));
                self::assertTrue($previous->isCut());
                self::assertNull($server->sessionClaimFor('a'), 'The released candidate still has its own read ahead');
            }
            if ($cutCandidate) {
                $fresh->cut();
                $this->network->within('b', $freshAcceptor->read(...));
                self::assertTrue($freshAcceptor->shouldClose());
                $this->network->within('b', fn () => $server->dropClient($freshAcceptor));
            }
            self::assertFalse($late->acceptorEnd()->isEndOfStream());
            if ($releaseReaders) {
                $loop->createReadyWork($lateAcceptor->read(...))->markReady();
                $this->network->within('b', $loop->tick(...));
            } else {
                $this->network->within('b', $lateAcceptor->read(...));
                self::assertFalse($previous->isCut(), 'The delayed hello was read before the next cleanup portion');
            }

            self::assertSame($old->remoteStart, $this->singleHello($late, 'a')->start);
            self::assertNull($lateAcceptor->candidateIdentity());
            self::assertNull($lateAcceptor->remoteIdentity());
            if (!$cutCandidate) {
                self::assertFalse($freshAcceptor->shouldClose());
            }
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }

        $this->network->run();
        if ($cutCandidate) {
            self::assertNull($server->sessionClaimFor('a'));
            $retry = $this->network->link('a', 'b');
            $this->network->run();
            self::assertSame($this->singleHello($fresh, 'a')->start, $this->singleHello($retry, 'a')->start);
            $fresh = $retry;
            $freshAcceptor = $this->endpoint($retry, 'b');
        }
        $this->assertWorkingOn($fresh);
        $id = $this->welcome($fresh, 'b')->session->id;
        self::assertNotSame($old->id, $id);
        self::assertSame($id, $this->session('a', 'b')->id);
        self::assertSame($id, $this->session('b', 'a')->id);
        self::assertSame(['a'], $this->network->membership('b')->left);
        self::assertSame(['a', 'a'], $this->network->membership('b')->joined);
        $this->send($this->fact('1'));
        $this->network->run();
        self::assertSame(['1'], $this->dbSyncIds($fresh));
        self::assertSame(['db 1'], $this->applied);
        self::assertSame([$freshAcceptor], $this->dbWriters);
    }

    /** A hello that first reaches the reader after the new join leaves the new session and writer in place. */
    public function testDelayedHelloLeavesTheRestartedWriterInPlace(): void
    {
        $this->network->link('a', 'b');
        $this->recordDbOn('b');
        $this->network->run();
        $old = $this->session('b', 'a');
        $late = $this->network->link('a', 'b', delayAcceptorTls: true);
        $lateAcceptor = $this->endpoint($late, 'b');
        $this->writeHelloAfterTls($late, 'a');

        $this->network->restart('a', silently: true);
        $fresh = $this->network->link('a', 'b');
        $this->network->run();
        $current = $this->session('b', 'a');
        $writer = $this->endpoint($fresh, 'b');
        self::assertSame($writer, $current->writer());
        self::assertSame(PeerSessionEndReason::NewStart, $old->session->endReason());
        self::assertSame([], $late->deliveredFrames('a'));

        $late->acceptorEnd()->completeHandshake();
        $this->network->within('b', $lateAcceptor->read(...));
        self::assertSame($old->remoteStart, $this->singleHello($late, 'a')->start);
        self::assertSame($current, $this->session('b', 'a'));
        self::assertSame($writer, $current->writer());
        self::assertNull($lateAcceptor->candidateIdentity());
        self::assertNull($lateAcceptor->remoteIdentity());
        $this->network->run();
        $this->assertWorkingOn($fresh);
        self::assertSame(['a'], $this->network->membership('b')->left);
        self::assertSame(['a', 'a'], $this->network->membership('b')->joined);
        $this->send($this->fact('1'));
        $this->network->run();
        self::assertSame(['1'], $this->dbSyncIds($fresh));
        self::assertSame(['db 1'], $this->applied);
        self::assertSame([$writer], $this->dbWriters);

        $this->network->restart('a', silently: true);
        $next = $this->network->link('a', 'b');
        $this->network->run();
        $this->assertWorkingOn($next);
        self::assertSame(PeerSessionEndReason::NewStart, $current->session->endReason());
        self::assertNotSame($current->remoteStart, $this->session('b', 'a')->remoteStart);
        self::assertNotSame($current->id, $this->session('b', 'a')->id);
        self::assertSame($this->session('a', 'b')->id, $this->session('b', 'a')->id);
        self::assertSame(['a', 'a'], $this->network->membership('b')->left);
        self::assertSame(['a', 'a', 'a'], $this->network->membership('b')->joined);
    }

    /**
     * Both kinds of kept welcome can already be in flight when the accepting process disappears.
     *
     * @param bool $resume Whether the acceptor still holds the shared session when it handles the hello
     */
    #[TestWith([false], 'fresh welcome')]
    #[TestWith([true], 'resume welcome')]
    public function testDelayedWelcomeLeavesTheRestartedSessionInPlace(bool $resume): void
    {
        $previous = $this->network->link('b', 'a');
        $this->network->run();
        $old = $this->session('b', 'a');
        if (!$resume) {
            $previous->vanish('a');
            $ended = $this->session('a', 'b');
            $this->network->within('a', static fn () => $ended->session->end(PeerSessionEndReason::Silence));
        }
        $late = $this->network->link('b', 'a');
        $lateDialer = $this->endpoint($late, 'b');
        $lateAcceptor = $this->endpoint($late, 'a');
        $this->writeHelloAfterTls($late, 'b');
        $this->network->within('a', $lateAcceptor->read(...));
        $this->network->within('a', $lateAcceptor->write(...));

        $this->network->restart('a', silently: true);
        $fresh = $this->network->link('a', 'b');
        $writer = $this->endpoint($fresh, 'b');
        $this->writeHelloAfterTls($fresh, 'a');
        $this->network->within('b', $writer->read(...));
        $current = $this->session('b', 'a');
        self::assertSame($writer, $current->writer());
        self::assertSame(PeerSessionEndReason::NewStart, $old->session->endReason());
        self::assertSame([], $late->deliveredFrames('a'));

        $this->network->run();
        $welcome = $this->welcome($late, 'a');
        self::assertTrue($welcome->keepNew);
        self::assertSame($old->remoteStart, $welcome->start);
        self::assertSame($old->id, $this->singleHello($late, 'b')->session?->id);
        self::assertSame($resume, $welcome->session->id === $old->id);
        self::assertNull($lateDialer->candidateIdentity());
        self::assertNull($lateDialer->remoteIdentity());
        self::assertNull($this->network->server('b')->lastHandshakeRefusal('a'), 'A welcome of the run that is gone says nothing against the node');
        self::assertSame($current, $this->session('b', 'a'));
        self::assertSame($writer, $current->writer());
        $this->assertWorkingOn($fresh);
        self::assertSame(['a'], $this->network->membership('b')->left);
        self::assertSame(['a', 'a'], $this->network->membership('b')->joined);
    }

    /** The first numbered data on a live replacement proves the dialer read the decision. */
    public function testFirstNumberedFrameActivatesTheAcceptorBeforeItAppliesData(): void
    {
        $previous = $this->network->link('a', 'b');
        $this->network->run();
        $atA = $this->session('a', 'b');
        $atB = $this->session('b', 'a');
        $oldAcceptor = $this->endpoint($previous, 'b');
        $prefix = $atB->session->receivedThrough();
        $duplicates = $atB->session->counters()->duplicatesDropped;
        $previous->hold('a');
        $this->send($this->fact('1'));
        $this->network->run();
        self::assertSame([], $this->applied);

        $candidate = $this->network->link('a', 'b');
        [$dialer, $acceptor] = $this->readResumeWelcome($candidate, 'a', 'b');
        $this->recordDbOn('b');
        $this->network->within('a', $dialer->write(...));
        $this->network->within('b', $acceptor->read(...));
        self::assertSame(
            [PeerHelloDTO::MESSAGE_TYPE, PeerResumeConfirmDTO::MESSAGE_TYPE],
            array_map(ScriptedPeerTransport::frameType(...), $candidate->deliveredFrames('a')),
        );
        $this->assertSessionWritersOn($previous);

        $this->network->within('b', $acceptor->write(...));
        $this->network->within('a', $dialer->read(...));
        self::assertSame($dialer, $atA->writer());
        self::assertSame($oldAcceptor, $atB->writer());
        self::assertFalse($previous->isCut());

        $this->network->within('a', $dialer->write(...));
        $this->network->within('b', $acceptor->read(...));
        self::assertSame(PeerDbSyncDTO::MESSAGE_TYPE, ScriptedPeerTransport::frameType($candidate->deliveredFrames('a')[2]));
        self::assertSame(['db 1'], $this->applied);
        self::assertSame([$acceptor], $this->dbWriters);
        self::assertSame($prefix + 1, $atB->session->receivedThrough());
        self::assertFalse($previous->isCut(), 'The acceptor switched before the old socket delivered a close');
        self::assertSame($acceptor, $atB->writer());

        $this->network->run();
        self::assertSame(['1'], $this->dbSyncIds($candidate));
        self::assertSame(['db 1'], $this->applied);
        self::assertSame($duplicates, $atB->session->counters()->duplicatesDropped);
        $this->assertWorkingOn($candidate);
        $this->assertNoDeparture();
    }

    /** A timely hello extends the disconnect window while both real endpoints still owe the rest of the handshake. */
    #[TestWith([0.25])]
    #[TestWith([0.0])]
    public function testResumeCompletesAfterTheOriginalDisconnectDeadline(float $helloLeadSeconds): void
    {
        $previous = $this->network->link('a', 'b');
        $this->network->run();
        $atA = $this->session('a', 'b');
        $atB = $this->session('b', 'a');
        $previous->cut();
        $this->network->run();
        self::assertNotNull($atB->disconnectDeadline);

        $candidate = $this->network->link('a', 'b');
        $dialer = $this->endpoint($candidate, 'a');
        $acceptor = $this->endpoint($candidate, 'b');
        $this->network->within('a', $dialer->write(...));
        $this->network->within('b', $acceptor->read(...));
        self::assertSame($atB->id, $this->singleHello($candidate, 'a')->session?->id);
        self::assertSame([], $candidate->deliveredFrames('b'));
        self::assertNull($atB->writer());

        // Bring the outstanding timer to the deadline relative to the hello that was actually read.
        $atB->disconnectDeadline = $acceptor->lastHeardAt() + $helloLeadSeconds;
        $this->network->outlast('b', 'a');
        self::assertSame($acceptor->silenceDeadline(), $atB->disconnectDeadline);
        self::assertNull($atB->session->endReason());
        self::assertNull($atB->writer());

        $this->network->run();
        self::assertSame($atA, $this->session('a', 'b'));
        self::assertSame($atB, $this->session('b', 'a'));
        self::assertNull($atB->disconnectDeadline);
        self::assertSame($atB->id, $this->welcome($candidate, 'b')->session->id);
        self::assertSame(new PeerResumeDecisionDTO($atB->id, true)->toJson(), $candidate->deliveredFrames('b')[1]);
        $this->assertWorkingOn($candidate);
        $this->assertNoDeparture();
    }

    /** Confirm is the first admission check after the original disconnect deadline. */
    public function testConfirmCanReachAdmissionBeforeTheDisconnectTimer(): void
    {
        $previous = $this->network->link('a', 'b');
        $this->network->run();
        $atA = $this->session('a', 'b');
        $atB = $this->session('b', 'a');
        $previous->cut();
        $this->network->run();
        self::assertNotNull($atB->disconnectDeadline);

        $candidate = $this->network->link('a', 'b');
        [$dialer, $acceptor] = $this->readResumeWelcome($candidate, 'a', 'b');
        $helloAt = $acceptor->lastHeardAt();
        $deadline = $dialer->lastHeardAt();
        // Bring the deadline to the welcome's read, then deliver confirm without dispatching the timer.
        $atB->disconnectDeadline = $deadline;
        self::assertLessThanOrEqual($deadline, $helloAt);
        self::assertSame($atB->id, $this->welcome($candidate, 'b')->session->id);
        self::assertNull($atB->writer());

        $this->network->within('a', $dialer->write(...));
        $this->network->within('b', $acceptor->read(...));
        self::assertGreaterThan($deadline, $acceptor->lastHeardAt());
        self::assertLessThan($acceptor->silenceDeadline($helloAt), $acceptor->lastHeardAt());
        $this->network->within('b', $acceptor->write(...));
        $this->network->within('a', $dialer->read(...));

        self::assertSame(new PeerResumeDecisionDTO($atB->id, true)->toJson(), $candidate->deliveredFrames('b')[1]);
        self::assertSame($acceptor, $atB->writer());
        self::assertSame($dialer, $atA->writer());
        self::assertSame($atA, $this->session('a', 'b'));
        self::assertSame($atB, $this->session('b', 'a'));
        self::assertSame($atA->id, $atB->id);
        self::assertNull($atB->disconnectDeadline);
        $this->send($this->fact('1'));
        $this->network->run();
        self::assertSame(['1'], $this->dbSyncIds($candidate));
        self::assertSame(['db 1'], $this->applied);
        $this->assertWorkingOn($candidate);
        $this->assertNoDeparture();
    }

    /** A kept offer cannot resume the session after the hello's own window ends. */
    public function testPendingConfirmDoesNotKeepTheSessionPastTheHelloDeadline(): void
    {
        $previous = $this->network->link('a', 'b');
        $this->network->run();
        $atB = $this->session('b', 'a');
        $previous->cut();
        $this->network->run();

        $candidate = $this->network->link('a', 'b');
        [$dialer, $acceptor] = $this->readResumeWelcome($candidate, 'a', 'b');
        $atB->disconnectDeadline = $dialer->lastHeardAt();
        $this->network->outlast('b', 'a');
        self::assertSame($acceptor->silenceDeadline(), $atB->disconnectDeadline);
        self::assertNull($atB->session->endReason());

        $this->network->outlast('b', 'a');
        self::assertSame(PeerSessionEndReason::Silence, $atB->session->endReason());
        self::assertFalse($candidate->isCut());
        $this->network->within('a', $dialer->write(...));
        $this->network->within('b', $acceptor->read(...));
        $this->network->within('b', $acceptor->write(...));
        $this->network->within('a', $dialer->read(...));
        $this->network->run();

        self::assertSame(new PeerResumeDecisionDTO($atB->id, false)->toJson(), $candidate->deliveredFrames('b')[1]);
        self::assertTrue($candidate->isCut());
        self::assertNull($atB->writer());
        self::assertSame(['a'], $this->network->membership('b')->left);
        self::assertSame(['a'], $this->network->membership('b')->joined);
    }

    /** After a completed handover, a cut leaves one writerless session until the next dial resumes it. */
    public function testCutAfterHandoverReadsDecisionBeforeReplayInTheSameBatch(): void
    {
        $previous = $this->network->link('a', 'b');
        $this->recordDbOn('a');
        $this->network->within('a', fn () => PeerSourceInterestFrames::publish($this->network->server('a'), [self::COLLECTION], []));
        $this->network->run();
        $atA = $this->session('a', 'b');
        $atB = $this->session('b', 'a');
        $working = $this->network->link('a', 'b');
        $this->network->run();
        self::assertTrue($previous->isCut());
        $this->assertWorkingOn($working);
        $workingDialer = $this->endpoint($working, 'a');

        $working->hold('a');
        $this->send($this->fact('1', origin: 'b'), 'b');
        $this->network->run();
        $prefix = $atA->session->receivedThrough();
        $duplicates = $atA->session->counters()->duplicatesDropped;
        self::assertSame(['db 1'], $this->applied);
        self::assertLessThan($prefix, $atB->session->counters()->acknowledged);

        $working->hold('b');
        $this->send($this->fact('2', origin: 'b'), 'b');
        $this->network->run();
        self::assertSame($prefix + 1, $atB->session->writtenThrough());
        $working->cut();
        $this->network->run();
        foreach ([$atA, $atB] as $session) {
            self::assertNull($session->writer());
            self::assertNotNull($session->disconnectDeadline);
            self::assertNull($session->session->endReason());
        }
        self::assertSame(['db 1'], $this->applied);
        $this->assertNoDeparture();
        $this->send($this->fact('3', origin: 'b'), 'b');

        $recovered = $this->network->link('a', 'b');
        [$dialer, $acceptor] = $this->readResumeWelcome($recovered, 'a', 'b');
        self::assertSame($prefix, $this->singleHello($recovered, 'a')->session?->receivedThrough);
        $this->network->within('a', $dialer->write(...));
        $this->network->within('b', $acceptor->read(...));
        self::assertSame($acceptor, $atB->writer());
        self::assertNull($atA->writer());

        $batches = [];
        $recovered->dialerEnd()->onReadBatch = static function (string $bytes) use (&$batches): void {
            $batches[] = $bytes;
        };
        $this->network->within('b', $acceptor->write(...));
        $this->network->within('a', $dialer->read(...));
        $recovered->dialerEnd()->onReadBatch = null;

        self::assertCount(1, $batches);
        $lines = explode("\n", $batches[0]);
        self::assertSame(new PeerResumeDecisionDTO($atA->id, true)->toJson(), $lines[0]);
        foreach (['2', '3'] as $offset => $id) {
            $line = $lines[$offset + 1];
            $fact = PeerDTO::fromWire($line);
            self::assertInstanceOf(PeerDbSyncDTO::class, $fact);
            self::assertSame($id, $fact->signal->data->idString);
            self::assertSame($prefix + $offset + 1, json_decode($line, true)[PeerSessionWire::FIELD_SEQUENCE]);
        }
        self::assertSame(['db 1', 'db 2', 'db 3'], $this->applied);
        self::assertSame([$workingDialer, $dialer, $dialer], $this->dbWriters);
        self::assertSame($prefix + 2, $atA->session->receivedThrough());

        $this->network->run();
        self::assertSame(['2', '3'], $this->dbSyncIds($recovered, 'b'));
        self::assertSame(['db 1', 'db 2', 'db 3'], $this->applied);
        self::assertSame($duplicates, $atA->session->counters()->duplicatesDropped);
        self::assertSame($atA, $this->session('a', 'b'));
        self::assertSame($atB, $this->session('b', 'a'));
        self::assertNull($atA->disconnectDeadline);
        self::assertNull($atB->disconnectDeadline);
        $this->assertWorkingOn($recovered);
        $this->assertNoDeparture();
    }

    /** A late seed dial claims the session and receive position it has when TLS finishes. */
    public function testLateSeedDialResumesTheSessionAtTheCurrentReceivePosition(): void
    {
        $previous = $this->network->link('b', 'a');
        $this->network->run();
        $acceptorSessionId = $this->session('a', 'b')->id;
        $dialerSessionId = $this->session('b', 'a')->id;
        $beforeTls = $this->session('b', 'a')->session->receivedThrough();

        $new = $this->network->link('b', 'a', delayDialerTls: true);
        $this->send($this->fact('1'));
        $this->network->run();

        self::assertTrue($new->dialerEnd()->needsHandshake());
        self::assertSame(['1'], $this->dbSyncIds($previous));
        self::assertSame(['db 1'], $this->applied);
        $receivedThrough = $this->session('b', 'a')->session->receivedThrough();
        self::assertGreaterThan($beforeTls, $receivedThrough);

        $new->dialerEnd()->completeHandshake();
        $this->network->run();

        $hello = PeerDTO::fromWire($new->deliveredFrames('b')[0]);
        self::assertInstanceOf(PeerHelloDTO::class, $hello);
        self::assertNotNull($hello->session, 'The late seed hello must claim the live session');
        self::assertSame($dialerSessionId, $hello->session->id);
        self::assertSame($receivedThrough, $hello->session->receivedThrough);
        self::assertTrue($this->welcome($new, 'a')->keepNew);
        self::assertTrue($previous->isCut());
        self::assertFalse($new->isCut());
        self::assertSame($acceptorSessionId, $this->session('a', 'b')->id);
        self::assertSame($dialerSessionId, $this->session('b', 'a')->id);
        $this->assertWorkingOn($new);
        $this->assertNoDeparture();
    }

    /** The first hello proposes no session, and both peers install the one offered by the welcome. */
    public function testFirstContactOpensOneSessionAfterTls(): void
    {
        $pipe = $this->network->link('a', 'b', delayDialerTls: true, delayAcceptorTls: true);
        $dialer = $this->endpoint($pipe, 'a');
        $this->network->run();
        self::assertFalse($dialer->hasPendingWrite());
        self::assertSame([], $pipe->deliveredFrames('a'));
        self::assertSame([], $pipe->deliveredFrames('b'));

        $pipe->dialerEnd()->completeHandshake();
        $this->network->within('a', $dialer->read(...));
        self::assertTrue($dialer->hasPendingWrite(), 'A ready read queues hello without application input');
        $this->network->within('a', $dialer->write(...));
        $this->network->run();
        self::assertSame([], $pipe->deliveredFrames('a'));
        self::assertSame([], $pipe->deliveredFrames('b'));

        $pipe->acceptorEnd()->completeHandshake();
        $this->network->run();

        self::assertNull($this->singleHello($pipe, 'a')->session);
        $welcome = $this->welcome($pipe, 'b');
        self::assertTrue($welcome->keepNew);
        self::assertNotNull($welcome->session);
        self::assertSame($welcome->session->id, $this->session('a', 'b')->id);
        self::assertSame($welcome->session->id, $this->session('b', 'a')->id);
        foreach ([$pipe->deliveredFrames('a'), $pipe->deliveredFrames('b')] as $lines) {
            $types = array_map(ScriptedPeerTransport::frameType(...), $lines);
            self::assertNotContains(PeerResumeConfirmDTO::MESSAGE_TYPE, $types);
            self::assertNotContains(PeerResumeDecisionDTO::MESSAGE_TYPE, $types);
        }
        $this->assertWorkingOn($pipe);
        $this->assertNoDeparture();
    }

    /** A registered dial with a known target waits for TLS and emits one hello from an empty queue. */
    public function testKnownDialWritesOneHelloWhenTlsBecomesReady(): void
    {
        $this->network->link('b', 'a');
        $this->network->run();
        $sessionId = $this->session('b', 'a')->id;

        $address = new PeerAddress('10.0.0.2', 8095);
        $pipe = $this->network->link('b', 'a', delayDialerTls: true, knownDialAddress: $address);
        $dialer = $this->endpoint($pipe, 'b');
        $server = $this->network->server('b');
        $dial = new ReflectionMethod(PeerServer::class, 'dialForLink')->invoke($server, $dialer);
        self::assertInstanceOf(PeerDial::class, $dial);
        self::assertSame($dialer, $dial->link);
        self::assertSame($address, $dial->address);
        self::assertSame('a', $dial->remoteNodeId);
        self::assertSame('a', $server->dialedNodeId($dialer));

        $this->network->run();
        self::assertNull($dialer->certifiedPeerName());
        self::assertFalse($dialer->hasPendingWrite(), 'A known target does not stage hello before TLS');
        self::assertSame([], $pipe->deliveredFrames('b'));

        $pipe->dialerEnd()->completeHandshake();
        $this->network->within('b', $dialer->write(...));
        $this->network->within('a', $this->endpoint($pipe, 'a')->read(...));
        self::assertCount(1, $pipe->deliveredFrames('b'), 'A ready write sends hello without a read on the dialed end');
        $this->network->within('b', $dialer->read(...));
        $this->network->within('b', $dialer->write(...));
        $this->network->run();

        self::assertSame('a', $dialer->certifiedPeerName());
        self::assertSame($sessionId, $this->singleHello($pipe, 'b')->session?->id);
        self::assertTrue($this->welcome($pipe, 'a')->keepNew);
        $this->assertWorkingOn($pipe);
        $this->assertNoDeparture();
    }

    /** A connection closed during TLS never stages or delivers a hello. */
    public function testDialClosedBeforeTlsDoesNotQueueHello(): void
    {
        $pipe = $this->network->link('a', 'b', delayDialerTls: true);
        $dialer = $this->endpoint($pipe, 'a');
        $pipe->cut();
        $pipe->dialerEnd()->completeHandshake();
        $this->network->within('a', $dialer->write(...));

        self::assertTrue($dialer->shouldClose());
        self::assertFalse($dialer->hasPendingWrite());
        $this->network->run();
        self::assertSame([], $pipe->deliveredFrames('a'));
        self::assertSame([], $pipe->deliveredFrames('b'));
    }

    /** A link the larger id dials is refused while the link the smaller id dialed works, and that link goes on. */
    public function testALinkTheLargerIdDialsIsRefusedWhileTheSmallerOnesWorks(): void
    {
        $working = $this->network->link('a', 'b');
        $this->network->run();
        $refused = $this->network->link('b', 'a');
        $this->network->run();

        self::assertFalse($this->welcome($refused, 'a')->keepNew);
        self::assertTrue($refused->isCut());
        self::assertFalse($working->isCut());
        $this->assertWorkingOn($working);
        $this->assertNoDeparture();
    }

    /**
     * Numbered frames arrive once and in order across a confirmed switch. Both peers deliver on the existing
     * connection while the proposal is outstanding and replay the missing suffix after the switch.
     *
     * @param string $dialer Node dialing both links
     * @param string $acceptor Node accepting both links
     */
    #[TestWith(['a', 'b'])]
    #[TestWith(['b', 'a'])]
    public function testNumberedFramesAcrossTheSwitchArriveOnceAndInOrder(string $dialer, string $acceptor): void
    {
        $previous = $this->network->link($dialer, $acceptor);
        $this->network->run();
        $this->send($this->fact('1'));
        $this->network->run();
        $receiver = $this->session('b', 'a');
        $duplicates = $receiver->session->counters()->duplicatesDropped;
        $previous->hold('a');
        $this->send($this->fact('2'));
        $this->network->run();

        $new = $this->network->link($dialer, $acceptor);
        $new->hold($acceptor);
        $this->network->run();
        $previous->release('a');
        $this->network->run();
        self::assertSame(['db 1', 'db 2'], $this->applied);
        $this->assertSessionWritersOn($previous);

        $previous->hold('a');
        $this->send($this->fact('3'));
        $this->network->run();
        self::assertSame(['db 1', 'db 2'], $this->applied);

        $new->release($acceptor);
        $this->network->run();
        $this->send($this->fact('4'));
        $this->network->run();
        self::assertSame(['db 1', 'db 2', 'db 3', 'db 4'], $this->applied);
        self::assertSame(['3', '4'], $this->dbSyncIds($new));
        self::assertSame($duplicates, $receiver->session->counters()->duplicatesDropped);
        self::assertTrue($previous->isCut());
        $this->assertNoDeparture();
    }

    /**
     * A numbered frame sent through a replaced link while its session has no writer waits in the session's queue,
     * and the session's next link carries it.
     */
    public function testANumberedFrameThroughAReplacedLinkWaitsForTheSessionsNextWriter(): void
    {
        $previous = $this->network->link('a', 'b');
        $this->network->run();
        $replaced = $this->endpoint($previous, 'a');
        $replacement = $this->network->link('a', 'b');
        $this->network->run();
        $replacement->cut();
        $this->network->run();
        self::assertTrue($replaced->isReplaced());
        self::assertNull($this->session('a', 'b')->writer());

        $fact = $this->fact('1');
        $admission = $this->network->within('a', static fn (): PeerSendAdmission => $replaced->sendPackedFrame($fact, $fact->toJson()));
        self::assertSame(PeerSendAdmission::Accepted, $admission);
        $this->network->run();
        self::assertSame([], $this->applied);

        $next = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame(['db 1'], $this->applied);
        self::assertSame(['1'], $this->dbSyncIds($next));
    }

    /** An RT write stranded on the old connection during the resume offer is replayed once without a snapshot. */
    public function testAnRtWriteInTheMiddleOfTheSwitchIsAppliedOnceWithoutASnapshot(): void
    {
        $previous = $this->network->link('a', 'b');
        $this->network->run();
        $stream = $this->session('a', 'b')->rtSyncStream();
        $new = $this->network->link('a', 'b');
        $new->hold('b');
        $this->network->run();
        $previous->hold('a');
        $this->network->within('a', static fn () => $stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row', ['n' => 1]), 'a'));
        $this->network->run();
        self::assertSame([], $this->applied);
        $this->assertSessionWritersOn($previous);

        $new->release('b');
        $this->network->run();
        self::assertSame(['rt row'], $this->applied);
        self::assertSame($stream, $this->session('a', 'b')->rtSyncStream(), 'The stream is the session\'s: the switch opened no other');
        self::assertTrue($stream->isIdle());
        foreach ($this->network->journal() as $event) {
            self::assertStringNotContainsString(PeerRtSnapshotRequestDTO::MESSAGE_TYPE, $event);
        }
        self::assertTrue($previous->isCut());
        $this->assertNoDeparture();
    }

    /**
     * Complete the dialer's TLS and write hello without running the acceptor.
     *
     * @param ScriptedPeerPipe $pipe Connection whose dialer TLS can complete
     * @param string $dialer Node that writes the hello
     */
    private function writeHelloAfterTls(ScriptedPeerPipe $pipe, string $dialer): void
    {
        $pipe->dialerEnd()->completeHandshake();
        $this->network->within($dialer, $this->endpoint($pipe, $dialer)->write(...));
    }

    /**
     * @param string $sessionId Id of the session in place before the crossed dials
     * @param ScriptedPeerPipe $byA Dial from the smaller node id
     * @param ScriptedPeerPipe $byB Dial from the larger node id
     */
    private function assertCrossedDialsResumed(string $sessionId, ScriptedPeerPipe $byA, ScriptedPeerPipe $byB): void
    {
        $winnerWelcome = $this->welcome($byA, 'b');
        self::assertTrue($winnerWelcome->keepNew);
        self::assertSame($sessionId, $winnerWelcome->session?->id);
        self::assertSame($sessionId, $this->singleHello($byA, 'a')->session?->id);
        self::assertSame($sessionId, $this->singleHello($byB, 'b')->session?->id);
        self::assertSame($sessionId, $this->session('a', 'b')->id);
        self::assertSame($sessionId, $this->session('b', 'a')->id);
        $this->assertNoDeparture();
    }

    /** @param ScriptedPeerPipe $pipe Link both nodes must work on, and the only one they hold */
    private function assertWorkingOn(ScriptedPeerPipe $pipe): void
    {
        $this->assertSessionWritersOn($pipe);
        foreach (['a', 'b'] as $node) {
            self::assertCount(1, $this->network->server($node)->getClients(), "{$node} still holds the link that lost");
        }
    }

    /** @param ScriptedPeerPipe $pipe Link with the session's writer at each node */
    private function assertSessionWritersOn(ScriptedPeerPipe $pipe): void
    {
        foreach (['a' => 'b', 'b' => 'a'] as $node => $peer) {
            $writer = $this->network->server($node)->uploadSessionToNode($peer)?->writer();
            self::assertSame($pipe->endFor($node), $writer?->getSocket(), "{$node} works on another link");
        }
    }

    /** Neither node saw the other leave, and each saw it join once: a switch of links is not a departure. */
    private function assertNoDeparture(): void
    {
        self::assertSame([], $this->network->membership('a')->left);
        self::assertSame([], $this->network->membership('b')->left);
        self::assertSame(['b'], $this->network->membership('a')->joined);
        self::assertSame(['a'], $this->network->membership('b')->joined);
        self::assertStringNotContainsString('Peer left', (string) file_get_contents($this->log));
    }

    /**
     * @param ScriptedPeerPipe $pipe Link to inspect
     * @param string $node Local node
     * @return PeerLink Local peer link attached to the given pipe
     */
    private function endpoint(ScriptedPeerPipe $pipe, string $node): PeerLink
    {
        foreach ($this->network->server($node)->getClients() as $client) {
            if ($client instanceof PeerLink && $client->getSocket() === $pipe->endFor($node)) {
                return $client;
            }
        }
        self::fail("No link on the scripted pipe at {$node}");
    }

    /**
     * @param ScriptedPeerPipe $pipe Link to read
     * @param string $acceptor Node that accepted it
     * @return PeerWelcomeDTO Welcome the dialer read on it
     */
    private function welcome(ScriptedPeerPipe $pipe, string $acceptor): PeerWelcomeDTO
    {
        $welcome = PeerDTO::fromWire($pipe->deliveredFrames($acceptor)[0]);
        self::assertInstanceOf(PeerWelcomeDTO::class, $welcome);
        return $welcome;
    }

    /**
     * @param ScriptedPeerPipe $pipe Link to read
     * @param string $dialer Node that opened the link
     * @return PeerHelloDTO The only hello delivered by the dialer
     */
    private function singleHello(ScriptedPeerPipe $pipe, string $dialer): PeerHelloDTO
    {
        $hellos = [];
        foreach ($pipe->deliveredFrames($dialer) as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerHelloDTO) {
                $hellos[] = $frame;
            }
        }
        self::assertCount(1, $hellos);
        return $hellos[0];
    }

    /**
     * @param ScriptedPeerPipe $pipe Candidate connection to advance through welcome
     * @param string $dialerId Node dialing the candidate
     * @param string $acceptorId Node accepting the candidate
     * @return array{PeerLink, PeerLink} Dialer ready to write confirm and acceptor waiting for it
     */
    private function readResumeWelcome(ScriptedPeerPipe $pipe, string $dialerId, string $acceptorId): array
    {
        $dialer = $this->endpoint($pipe, $dialerId);
        $acceptor = $this->endpoint($pipe, $acceptorId);
        $this->network->within($dialerId, $dialer->write(...));
        $this->network->within($acceptorId, $acceptor->read(...));
        $this->network->within($acceptorId, $acceptor->write(...));
        $this->network->within($dialerId, $dialer->read(...));
        self::assertTrue($this->welcome($pipe, $acceptorId)->keepNew);
        return [$dialer, $acceptor];
    }

    /** @param string $node Receiver whose DB callbacks record the current session writer */
    private function recordDbOn(string $node): void
    {
        $db = $this->createStub(DbSyncSink::class);
        $db->method('applyRemoteDbSync')->willReturnCallback(function (string $peer, string $type, SignalDTO $signal) use ($node): void {
            $this->dbWriters[] = $this->session($node, $peer)->writer();
            $this->applied[] = 'db ' . $signal->data->idString;
        });
        $this->network->within($node, static fn () => Hilos::$cluster->registerDbSyncSink($db));
    }

    /**
     * @param ScriptedPeerPipe $pipe Link to read
     * @param string $from Sender of the DB facts
     * @return list<string> Row ids of the DB facts read on this pipe, in order
     */
    private function dbSyncIds(ScriptedPeerPipe $pipe, string $from = 'a'): array
    {
        $ids = [];
        foreach ($pipe->deliveredFrames($from) as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerDbSyncDTO) {
                $ids[] = $frame->signal->data->idString;
            }
        }
        return $ids;
    }

    /**
     * @param PeerDTO $frame Frame sent by the node's route
     * @param string $from Sender of the frame
     */
    private function send(PeerDTO $frame, string $from = 'a'): void
    {
        $peer = $from === 'a' ? 'b' : 'a';
        self::assertTrue($this->network->within($from, fn () => $this->network->server($from)->sendToNode($peer, $frame)));
    }
}
