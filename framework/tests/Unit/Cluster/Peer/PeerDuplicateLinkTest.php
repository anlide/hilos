<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\DbSyncSink;
use Hilos\Cluster\Peer\DTO\PeerDbSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\RtSyncSink;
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

/**
 * Two links between the same pair of nodes, on real peer servers over scripted pipes. The accepting node decides on
 * the hello which link stays, and its welcome carries the verdict: the link dialed by the smaller node id wins, one
 * dialed by the larger holds only while no such link works, waits or is being dialed, and a new link of the same
 * dialer replaces its previous one only by resuming their session. The dialing node checks the verdict against its
 * own state. The link that loses closes without the node leaving: a switch is not a departure.
 *
 * A scripted dial knows its target only by the certificate it reads, as a seed dial does once TLS is done.
 */
final class PeerDuplicateLinkTest extends TestCase
{
    use PeerResendWindowScenario;

    private const string COLLECTION = 'orders';

    private ScriptedPeerNetwork $network;

    /** @var list<string> What b's sinks were handed, in order: an RT write as `rt <row>`, a DB fact as `db <row>` */
    private array $applied = [];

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
     * A new link of the same dialer replaces its previous one by resuming their session, whichever node dialed: the
     * accepting node switches on the hello, the node session stays, and neither node leaves.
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
        self::assertTrue($previous->isCut());
        self::assertFalse($new->isCut());
        $this->assertWorkingOn($new);
        self::assertSame($session, $this->session('a', 'b'), 'The replacement keeps the node session');
        $this->assertNoDeparture();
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
     * Numbered frames a writes while its link is replaced arrive once and in order, whichever node dialed the
     * replacement. The accepting node switches on the hello, the dialing one on the welcome. When a dials, b stops
     * reading the previous link on the hello, so what a wrote there afterwards, or before but still on its way, is
     * not taken from it: the welcome offers the position those frames had not reached, and a sends them again on the
     * new link. When b dials, a switches first and sends again on the new link what b's hello had not reached, while b
     * still reads the previous link until the welcome: what it read there comes once more and is dropped as a copy.
     *
     * @param string $dialer Node dialing both links
     * @param string $acceptor Node accepting both links
     * @param list<string> $beforeWelcome What b applied before the welcome on the new link reached the dialer
     * @param int $copies Frames b read on both links
     */
    #[TestWith(['a', 'b', ['db 1'], 0])]
    #[TestWith(['b', 'a', ['db 1', 'db 2'], 1])]
    public function testNumberedFramesAcrossTheSwitchArriveOnceAndInOrder(string $dialer, string $acceptor, array $beforeWelcome, int $copies): void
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
        $this->send($this->fact('3'));
        $this->network->run();
        self::assertSame($beforeWelcome, $this->applied);

        $new->release($acceptor);
        $this->network->run();
        $this->send($this->fact('4'));
        $this->network->run();
        self::assertSame(['db 1', 'db 2', 'db 3', 'db 4'], $this->applied);
        self::assertSame(['2', '3', '4'], $this->dbSyncIds($new));
        self::assertSame($duplicates + $copies, $receiver->session->counters()->duplicatesDropped);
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

    /** An RT write a sends while b has switched and a has not yet is applied once, and no node asks for a snapshot. */
    public function testAnRtWriteInTheMiddleOfTheSwitchIsAppliedOnceWithoutASnapshot(): void
    {
        $previous = $this->network->link('a', 'b');
        $this->network->run();
        $stream = $this->session('a', 'b')->rtSyncStream();
        $new = $this->network->link('a', 'b');
        $new->hold('b');
        $this->network->run();
        $this->network->within('a', static fn () => $stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row', ['n' => 1]), 'a'));
        $this->network->run();
        self::assertSame([], $this->applied);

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

    /** @param ScriptedPeerPipe $pipe Link both nodes must work on, and the only one they hold */
    private function assertWorkingOn(ScriptedPeerPipe $pipe): void
    {
        foreach (['a' => 'b', 'b' => 'a'] as $node => $peer) {
            $server = $this->network->server($node);
            self::assertSame($pipe->endFor($node), $server->uploadSessionToNode($peer)?->writer()?->getSocket(), "{$node} works on another link");
            self::assertCount(1, $server->getClients(), "{$node} still holds the link that lost");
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
     * @return list<string> Row ids of the DB facts b read from a on it, in order
     */
    private function dbSyncIds(ScriptedPeerPipe $pipe): array
    {
        $ids = [];
        foreach ($pipe->deliveredFrames('a') as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerDbSyncDTO) {
                $ids[] = $frame->signal->data->idString;
            }
        }
        return $ids;
    }

    /** @param PeerDTO $frame Frame a sends to b by the node's route */
    private function send(PeerDTO $frame): void
    {
        self::assertTrue($this->network->within('a', fn () => $this->network->server('a')->sendToNode('b', $frame)));
    }
}
