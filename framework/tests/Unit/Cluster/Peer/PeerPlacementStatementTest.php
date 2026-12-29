<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\ClusterRegistry;
use Hilos\Cluster\MembershipObserver;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Cluster\Peer\Topic\MembershipTopic;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * What node 'a' may say about the placement mode of node 'b' (HIL-2777) and about its browser entrance (HIL-2781),
 * across the life of their session.
 *
 * The mode is the node's own word, and it counts for the session that carried it. So a cut link takes
 * nothing away, the end of the session takes the confirmation and leaves the mode known, and a mode that
 * may have been missed is never answered as open. The state of the entrance goes wherever the confirmation goes,
 * and nothing of it stays known.
 */
final class PeerPlacementStatementTest extends TestCase
{
    private const int REVISION = 3;

    private ScriptedPeerNetwork $network;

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
    }

    public function testAModeChangedOnALiveSessionIsKnownAtOnceAndIsNoJoin(): void
    {
        $this->network->link('b', 'a');
        $this->network->run();
        self::assertSame(NodePlacementReading::Open, $this->reading());
        $observer = $this->network->membership('a');
        $observer->recordsChanged = [];

        $this->publish(NodePlacementMode::Blocked, self::REVISION);

        self::assertSame(NodePlacementReading::Blocked, $this->reading());
        self::assertSame([$this->record()], $observer->recordsChanged, 'The roster hears of a node that neither joined nor left');
        self::assertSame(['b'], $observer->joined);
        self::assertSame([], $observer->left);

        $this->publish(NodePlacementMode::Open, self::REVISION + 1);

        self::assertSame(NodePlacementReading::Open, $this->reading());
        self::assertSame(self::REVISION + 1, $this->record()->placementRevision);
    }

    /** @param bool $cut Whether the first link falls before its replacement comes */
    #[TestWith([true], 'the link is cut and the session resumes')]
    #[TestWith([false], 'a second link replaces a working one')]
    public function testAnotherLinkOfTheSameSessionTakesNothingAway(bool $cut): void
    {
        $pipe = $this->network->link('b', 'a');
        $this->network->run();
        $this->publish(NodePlacementMode::Blocked, self::REVISION);
        $held = $this->session();
        $record = $this->record();

        if ($cut) {
            $pipe->cut();
            $this->network->run();
            self::assertSame(NodePlacementReading::Blocked, $this->reading(), 'The session waits, and its word stands');
        }
        $this->network->link('b', 'a');
        $this->network->run();

        self::assertSame($held, $this->session());
        self::assertSame($record, $this->record());
        self::assertSame(NodePlacementReading::Blocked, $this->reading());
    }

    public function testANewSessionOfTheSameProcessIsBelievedOnItsOwnWord(): void
    {
        $this->network->link('b', 'a');
        $this->network->run();
        $this->publish(NodePlacementMode::Blocked, self::REVISION);
        $held = $this->session();

        $this->network->within('a', static fn () => $held->session->end(PeerSessionEndReason::PeerEnded));

        self::assertFalse($this->record()->online);
        self::assertSame(NodePlacementReading::Unknown, $this->reading());
        self::assertSame(NodePlacementMode::Blocked, $this->record()->placementMode, 'The last mode stays known');
        self::assertSame(self::REVISION, $this->record()->placementRevision);

        $this->network->run();
        $this->network->link('b', 'a');
        $this->network->run();

        self::assertNotSame($held, $this->session());
        self::assertSame($held->remoteStart, $this->session()->remoteStart);
        self::assertSame(NodePlacementReading::Blocked, $this->reading());
    }

    /** A process that came up without its file states an earlier mode than the one it once confirmed. */
    public function testARestartedNodeThatForgotItsModeIsNotTakenForAnOpenOne(): void
    {
        $this->network->link('b', 'a');
        $this->network->run();
        $this->publish(NodePlacementMode::Blocked, self::REVISION);

        $this->network->restart('b');
        $this->network->link('b', 'a');
        $this->network->run();

        self::assertTrue($this->record()->online);
        self::assertSame(NodePlacementMode::Blocked, $this->record()->placementMode);
        self::assertSame(self::REVISION, $this->record()->placementRevision);
        self::assertSame(0, $this->record()->placementStatedRevision);
        self::assertSame(NodePlacementReading::Unknown, $this->reading());
    }

    public function testANodeThatReturnsAfterItsLeaveOnTheSameSessionConfirmsItsModeAgain(): void
    {
        $this->network->link('b', 'a');
        $this->network->run();
        $this->publish(NodePlacementMode::Blocked, self::REVISION);
        $held = $this->session();
        $topic = $this->topic('b');

        $this->network->within('b', static fn () => $topic->publishLeaving(null));
        $this->network->run();
        self::assertTrue($held->announcedLeave);
        self::assertSame(NodePlacementReading::Unknown, $this->reading());

        $return = $this->network->link('b', 'a');
        $this->network->run();

        self::assertSame($held, $this->session());
        self::assertFalse($held->announcedLeave);
        self::assertSame([], $this->membershipSnapshots($return), 'The node sends no second picture on this session');
        self::assertTrue($this->record()->online);
        self::assertSame(NodePlacementReading::Blocked, $this->reading());
    }

    public function testAMissedVersionLeavesTheModeUnknownUntilTheNextSession(): void
    {
        $this->network->link('b', 'a');
        $this->network->run();
        $topic = $this->topic('b');
        $server = $this->network->server('b');
        $missed = PeerTestMembership::change(
            $topic->publisher->currentVersion() + 2,
            PeerNodeEntry::fromIdentity(NodeIdentity::of('b', 'Node b', NodeRole::Master, ['render'])),
        );

        $this->network->within('b', static fn () => $server->sendToNode('a', $missed));
        $this->network->run();

        self::assertTrue($this->record()->online);
        self::assertSame(NodePlacementReading::Unknown, $this->reading(), 'The lost change may have been the block');

        $this->publish(NodePlacementMode::Blocked, self::REVISION);
        self::assertSame(NodePlacementReading::Unknown, $this->reading());

        $held = $this->session();
        $this->network->within('a', static fn () => $held->session->end(PeerSessionEndReason::PeerEnded));
        $this->network->run();
        $this->network->link('b', 'a');
        $this->network->run();
        self::assertSame(NodePlacementReading::Blocked, $this->reading());
    }

    /** An observer of a node named in the picture ends the session, and the next one begins before the picture is read out. */
    public function testAPictureOutlivedByItsSessionSaysNothingAboutTheNextOne(): void
    {
        $this->network->addNode('c');
        $this->network->link('b', 'c');
        $this->network->run();
        $this->publish(NodePlacementMode::Blocked, self::REVISION);
        $sessions = [];
        $observer = $this->createStub(MembershipObserver::class);
        $observer->method('onNodeRecordChanged')->willReturnCallback(function (ClusterNode $node) use (&$sessions): void {
            if ($node->nodeId === 'c' && $sessions === []) {
                $sessions[] = $this->session();
                $sessions[0]->session->end(PeerSessionEndReason::PeerEnded);
                $this->network->run();
                $this->network->link('b', 'a');
                $this->network->run();
                $sessions[] = $this->session();
                self::assertSame(NodePlacementReading::Blocked, $this->reading());
            }
        });
        $this->network->within('a', static fn () => Hilos::$cluster->registerMembershipObserver($observer));

        $this->network->link('b', 'a');
        $this->network->run();

        self::assertCount(2, $sessions);
        self::assertNotSame($sessions[0], $sessions[1]);
        self::assertSame($sessions[1], $this->session());
        self::assertSame(NodePlacementReading::Blocked, $this->reading());
    }

    /** The loop of node 'a' still owes the peer a freeze picture, and that holds the handshake back. */
    public function testAPictureThatComesBeforeTheHandshakeCompletesOutlivesIt(): void
    {
        $this->receivePictureBeforeTheHandshakeCompletes();

        for ($turn = 0; $turn < 32 && !$this->record()->online; ++$turn) {
            $this->network->within('a', $this->loop->tick(...));
        }

        self::assertTrue($this->record()->online);
        self::assertSame(['b'], $this->network->membership('a')->joined);
        self::assertSame(NodePlacementReading::Blocked, $this->reading());
        self::assertSame(BrowserEntranceState::Open, $this->record()->browserEntrance);
    }

    /** @param bool $leaves Whether the node announces its leave, or its session just ends */
    #[TestWith([true], 'the node leaves')]
    #[TestWith([false], 'the session ends')]
    public function testANodeGoneBeforeItsHandshakeCompletedConfirmsNothing(bool $leaves): void
    {
        $this->receivePictureBeforeTheHandshakeCompletes();
        $observer = $this->network->membership('a');
        $observer->recordsChanged = [];
        $held = $this->session();

        if ($leaves) {
            // The reader of 'a' waits for its loop, so the change is handed over past the wire.
            $server = $this->network->server('a');
            $leave = PeerTestMembership::change($this->topic('a')->copyFor($held)->version + 1, new MembershipLeaving(null));
            $this->network->within('a', static fn () => $server->onTopicChangeReceived($held, $leave));
            self::assertTrue($held->announcedLeave);
            self::assertNull($held->session->endReason());
        } else {
            $this->network->within('a', static fn () => $held->session->end(PeerSessionEndReason::PeerEnded));
        }

        self::assertSame(NodePlacementReading::Unknown, $this->reading());
        self::assertNull($this->record()->browserEntrance);
        self::assertSame(NodePlacementMode::Blocked, $this->record()->placementMode);
        self::assertSame([$this->record()], $observer->recordsChanged);
        self::assertSame([], $observer->left, 'The node was never online here');
    }

    public function testABrowserEntranceIsKnownWhileTheSessionThatNamedItVouchesForIt(): void
    {
        // Node 'b' has not started its peer server yet, so the state waits for its first session.
        $this->nameEntrance(BrowserEntranceState::Starting);
        $this->network->link('b', 'a');
        $this->network->run();
        self::assertSame(BrowserEntranceState::Starting, $this->record()->browserEntrance);
        $server = $this->network->server('b');
        $this->network->within('b', static fn () => Hilos::$cluster->registerLocalAnnouncer($server));
        $observer = $this->network->membership('a');
        $observer->recordsChanged = [];
        $placementVersion = $this->registry()->placementVersion();

        $this->nameEntrance(BrowserEntranceState::Open);

        self::assertSame(BrowserEntranceState::Open, $this->record()->browserEntrance);
        self::assertSame([], $observer->recordsChanged, 'The roster shows no entrance');
        self::assertSame($placementVersion, $this->registry()->placementVersion());
        self::assertSame(NodePlacementReading::Open, $this->reading());

        $topic = $this->topic('b');
        $this->network->within('b', static fn () => $topic->publishLeaving(null));
        $this->network->run();
        self::assertNull($this->record()->browserEntrance);
        $this->network->link('b', 'a');
        $this->network->run();
        self::assertSame(BrowserEntranceState::Open, $this->record()->browserEntrance, 'The picture already held speaks for the return');

        $held = $this->session();
        $this->network->within('a', static fn () => $held->session->end(PeerSessionEndReason::PeerEnded));
        self::assertNull($this->record()->browserEntrance);
        $this->network->run();
        $this->network->link('b', 'a');
        $this->network->run();
        self::assertNotSame($held, $this->session());
        self::assertSame(BrowserEntranceState::Open, $this->record()->browserEntrance);

        $missed = PeerTestMembership::change(
            $topic->publisher->currentVersion() + 2,
            PeerNodeEntry::fromIdentity(NodeIdentity::of('b', 'Node b', NodeRole::Master, ['render'])),
        );
        $this->network->within('b', static fn () => $server->sendToNode('a', $missed));
        $this->network->run();
        self::assertTrue($this->record()->online);
        self::assertNull($this->record()->browserEntrance, 'The lost change may have been the withdrawal');
    }

    /** Leaves node 'b' offline in the registry of 'a', with its session open and its first picture read. */
    private function receivePictureBeforeTheHandshakeCompletes(): void
    {
        $this->loop = new EventLoop();
        $loop = $this->loop;
        $server = $this->network->server('a');
        $this->network->within('a', static fn () => $server->attachEventLoop($loop));
        $this->publish(NodePlacementMode::Blocked, self::REVISION);
        $this->nameEntrance(BrowserEntranceState::Open);
        $this->network->link('b', 'a');
        $this->network->run();

        self::assertFalse($this->record()->online);
        self::assertSame(BrowserEntranceState::Open, $this->record()->browserEntrance);
        self::assertSame([], $this->network->membership('a')->joined);
        self::assertSame(NodePlacementReading::Blocked, $this->reading());
    }

    /**
     * Changes the mode of node 'b' the way the node does after writing it down, and lets the change arrive.
     *
     * @param NodePlacementMode $mode Mode node 'b' is in from now on
     * @param int $revision Number of that change
     */
    private function publish(NodePlacementMode $mode, int $revision): void
    {
        $topic = $this->topic('b');
        $this->network->within('b', static fn () => $topic->publishPlacement($mode, $revision));
        $this->network->run();
    }

    /**
     * Names the state of the browser entrance on node 'b' the way its master does, and lets the change arrive.
     *
     * @param BrowserEntranceState $state State the entrance is in from now on
     */
    private function nameEntrance(BrowserEntranceState $state): void
    {
        $this->network->within('b', static fn () => Hilos::$cluster->noteBrowserEntrance($state));
        $this->network->run();
    }

    /** @return NodePlacementReading What node 'a' answers about node 'b' */
    private function reading(): NodePlacementReading
    {
        return $this->registry()->placementReading('b');
    }

    /** @return ClusterNode Record of node 'b' on node 'a' */
    private function record(): ClusterNode
    {
        $record = $this->registry()->node('b');
        self::assertNotNull($record);
        return $record;
    }

    /** @return ClusterRegistry Registry of node 'a' */
    private function registry(): ClusterRegistry
    {
        return $this->network->within('a', static fn (): ClusterRegistry => Hilos::$cluster->registry());
    }

    /** @return PeerNodeSession Session node 'a' holds with node 'b' */
    private function session(): PeerNodeSession
    {
        return Closure::bind(fn (): PeerNodeSession => $this->sessions['b'], $this->network->server('a'), PeerServer::class)();
    }

    /**
     * @param string $node Node whose publisher to reach
     * @return MembershipTopic Membership topic of that node
     */
    private function topic(string $node): MembershipTopic
    {
        return new ReflectionProperty(PeerServer::class, 'membershipTopic')->getValue($this->network->server($node));
    }

    /**
     * @param ScriptedPeerPipe $pipe Connection to look through
     * @return list<PeerTopicSnapshotDTO> Complete membership pictures node 'b' sent on it
     */
    private function membershipSnapshots(ScriptedPeerPipe $pipe): array
    {
        return array_values(array_filter(
            array_map(PeerFreezeWireFixture::frame(...), $pipe->deliveredFrames('b')),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicSnapshotDTO && $frame->topic === PeerTopicName::Membership,
        ));
    }
}
