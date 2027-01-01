<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use PHPUnit\Framework\Attributes\TestWith;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\Topic\FreezeApplied;
use Hilos\Cluster\Peer\Topic\FreezeChange;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Cluster\Peer\Topic\FreezeIntentPosition;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Cluster\Peer\Topic\FreezePicture;
use Hilos\Cluster\Peer\Topic\FreezeTarget;
use Hilos\Cluster\Peer\Topic\FreezeWindow;
use Hilos\Cluster\Peer\Topic\FreezeWindowInput;
use Hilos\Cluster\Peer\Topic\FreezeWindowAdmission;
use Hilos\Cluster\Peer\Topic\FreezeTopic;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Socket\DeliveryOutcome;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Closure;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\ProtectedMode\ClusterProtectedMode;
use Hilos\ProtectedMode\ProtectedModeExecutor;
use ReflectionMethod;
use ReflectionProperty;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\LeadershipObserver;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ConsensusInspection;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicResyncDTO;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PlacementViewPicture;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerVoterRecordDTO;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;
use Hilos\Cluster\Peer\Topic\MembershipChange;
use Hilos\Cluster\Peer\Topic\MembershipPicture;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsChange;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsPicture;
use Hilos\Cluster\Peer\Topic\RtClaimsPicture;
use Hilos\Cluster\Peer\Topic\RtClaimsChange;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Cluster\RtClaimSink;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementMesh;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamStatus;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\NullLeadershipObserver;
use Hilos\Cluster\Peer\DTO\PeerDbReHydrateDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeDisableDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeEnableDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeReadyDTO;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\Runtime\View\Context\RtContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Placement\NodeCapacities;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementExecutor;
use Hilos\Cluster\RtSyncSink;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\TruthSource\RtReplicaOriginMap;
use Hilos\TruthSource\RtNodeSourceMap;
use Socket;

require_once dirname(__DIR__) . '/Placement/ClusterPlacementTest.php';

/**
 * Tests the protected-mode peer transport frames (HIL-267 slices 3 and 4).
 *
 * The initiator↔leader hand-off cannot use the agent-signal fabric — a worker-sent signal never
 * reaches the leader daemon — so enable/ready/disable ride the peer channel instead, and their
 * cluster-wide mirror (quiesce/quiesced/settled/lift) rides it too as the leader freezes its followers.
 * These frames are thin envelopes over the domain payload DTOs; here we lock the wire shape and the
 * transport error on a malformed payload. Leader-side handling lands with the orchestration slices.
 */
final class ProtectedModePeerFrameTest extends TestCase
{
    use ProtectedModePeerFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mountProtectedModePeers();
    }

    protected function tearDown(): void
    {
        $this->restoreProtectedModePeers();
        parent::tearDown();
    }



    /** Shutdown drains the numbered leaving change while the RT stream still awaits credit. */
    public function testShutdownDrainsTheLeavingChangeWhileAnRtWriteWaitsForCredit(): void
    {
        $server = $this->protectedModePeerServer();
        $peer = $this->protectedModePeerLink($server, 'follower', NodeRole::Slave);
        $this->protectedModePeerFrames($peer);
        $stream = $peer[0]->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('test_collection', 'row',
            ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-a');
        $this->protectedModePeerFrames($peer);
        $server->prepareShutdown();
        self::assertTrue($peer[0]->hasPendingWrite());
        self::assertFalse($server->isReadyToShutdown());
        self::assertEquals([PeerTestMembership::change(3, new MembershipLeaving(null))], $this->protectedModePeerFrames($peer));
        self::assertTrue($stream->isWriting());
        self::assertTrue($server->isReadyToShutdown());
        $stream->receive(RtSyncStreamFrame::ack($stream->streamId, 1, 0, RtSyncStreamStatus::Next));
        self::assertFalse($server->isReadyToShutdown());
        $frames = $this->protectedModePeerFrames($peer);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, $frames[0]);
        self::assertCount(1, $frames);
        self::assertTrue($server->isReadyToShutdown());
    }


    /** @param bool $replaceLink Whether another writer takes the numbered topic frames */
    #[TestWith([false], 'same writer')]
    #[TestWith([true], 'replacement writer')]
    public function testFreezeVersionsFollowMembershipThroughTheSessionWriter(bool $replaceLink): void
    {
        $server = $this->protectedModePeerServer();
        $peer = $this->protectedModePeerLink($server, 'follower', NodeRole::Slave);
        $this->protectedModePeerFrames($peer);
        $session = $server->freezeSession('follower');
        self::assertNotNull($session);
        $stream = $peer[0]->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('test_collection', 'row',
            ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-a');
        $firstPosition = $session->session->nextPosition();
        $membership = PeerTestMembership::snapshot(leadership: new MembershipLeadershipClaim(1, true), master: 'leader');
        $server->sendToNode('follower', $membership);
        $first = new FreezeIntent(1, null, [], []);
        $next = $first->withRelease('released', null);
        $server->publishFreezeIntent($first);
        $server->publishFreezeIntent($next);
        $descriptor = new ProtectedModeQuiesceData('restore', 'backup', null, 'node-a', null, 'verification');
        $window = new FreezeIntent(1, new FreezeTarget(
            ProtectedModeRuntime::PHASE_VERIFYING,
            ProtectedModeRuntime::ENTRY_MODE_FREEZE,
            true,
            ['node-a', 'follower'],
            $descriptor,
            new FreezeWindow([], [], null),
        ), $next->releases);
        $server->publishFreezeIntent($window);
        $input = new FreezeWindowInput('verification', null, [new FreezeWindowAdmission('pass-hash', 'session-hash')]);
        $server->retainLocalFreezeWindowInput($input);

        $frames = $this->protectedModePeerFrames($peer);
        self::assertCount(2, $frames);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, $frames[0]);
        self::assertEquals($membership, $frames[1]);
        self::assertSame($firstPosition + 1, $session->session->nextPosition());
        if ($replaceLink) {
            $peer = $this->protectedModePeerLink($server, 'follower', NodeRole::Slave);
            self::assertSame($session, $server->freezeSession('follower'));
            $replay = $this->protectedModePeerFrames($peer);
            self::assertEquals([$frames[0]], $replay);
        }
        $stream->receive(RtSyncStreamFrame::ack($stream->streamId, 1, 0, RtSyncStreamStatus::Next));
        $frames = $this->protectedModePeerFrames($peer);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, array_shift($frames));
        self::assertSame($firstPosition + 5, $session->session->nextPosition());
        $pass = array_pop($frames);
        $change = self::freezeChange($pass);
        self::assertSame(FreezeChange::KIND_WINDOW_INPUT, $change->kind);
        self::assertEquals($input, $change->value);
        self::assertSame(5, $pass->version);
        self::assertSame([2, 3, 4], array_column($frames, 'version'));
        self::assertEquals(
            [$first, $next, $window],
            array_map(static fn (PeerDTO $frame): FreezeIntent => self::freezeChange($frame)->value, $frames),
        );
    }

    /** @param bool $direct Whether closing moves to verifying or active */
    #[TestWith([false], 'full stop')]
    #[TestWith([true], 'direct window')]
    public function testReadyWaitsForTheClosedTargetsPositionBehindRtWrites(bool $direct): void
    {
        $server = $this->protectedModePeerServer();
        $peer = $this->protectedModePeerLink($server, 'follower', NodeRole::Slave);
        $this->protectedModePeerFrames($peer);
        $held = $server->freezeSession('follower');
        self::assertNotNull($held);
        $stream = $peer[0]->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('test_collection', 'row',
            ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-a');
        $freeze = new ProtectedModeQuiesceData('restore', 'backup', null, 'follower', null, 'generation');
        $target = new FreezeTarget($direct ? ProtectedModeRuntime::PHASE_VERIFYING : ProtectedModeRuntime::PHASE_ACTIVE,
            $direct ? ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW : ProtectedModeRuntime::ENTRY_MODE_FREEZE,
            true, $direct ? ['follower'] : ['node-a', 'follower'], $freeze, $direct ? new FreezeWindow([], [], null) : null);
        $intent = new FreezeIntent(1, $target, [], []);
        $server->publishFreezeIntent($intent);
        self::assertFalse($server->hasPositionedFreezeIntent($held, $intent));
        $frames = $this->protectedModePeerFrames($peer);
        self::assertCount(1, $frames);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, $frames[0]);

        $stream->receive(RtSyncStreamFrame::ack($stream->streamId, 1, 0, RtSyncStreamStatus::Next));
        self::assertTrue($server->hasPositionedFreezeIntent($held, $intent));
        $reply = $server->newRequestReply($held, new PeerRequestWire(1, 2000));
        $reply->handle(static fn (PeerRequestReply $answer) =>
            $answer->done(new PeerProtectedModeReadyDTO($freeze->freezeId), static fn (): bool => true));
        $frames = $this->protectedModePeerFrames($peer);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, array_shift($frames));
        self::assertCount(2, $frames);
        self::assertEquals($intent, self::freezeChange($frames[0])->value);
        self::assertInstanceOf(PeerRequestOutcomeDTO::class, $frames[1]);
        self::assertEquals(new PeerProtectedModeReadyDTO($freeze->freezeId), $frames[1]->reply);
    }


    public function testTheSuccessorCarriesTheSameNumberedStopAfterTheDonorEof(): void
    {
        $server = $this->protectedModePeerServer();
        $placement = new ClusterPlacement('node-a', $server, $this->createStub(PlacementExecutor::class));
        $server->registerHostedAgentsTopic($placement, rejoinStops: true);
        $server->registerPlacementViewTopic($placement);
        $placement->onBecameLeader(1000.0, 8);
        $old = $this->protectedModePeerLink($server, 'follower', NodeRole::Slave);
        $this->protectedModePeerFrames($old);
        $held = $old[0]->nodeSession();
        $empty = new PeerTopicSnapshotDTO(PeerTopicName::HostedAgents, 1, new HostedAgentsPicture([], null));
        socket_write($old[1], $this->peerSession->lines($old[0], $empty));
        $old[0]->read();
        $placement->tick(1000.0);
        $this->protectedModePeerFrames($old);

        $id = new PlacementId('node-a', 8, 1);
        $placement->registry()->put(new PlacementRecord('per_node', null, 'follower', PlacementState::Started, placementId: $id));
        $position = $held->session->nextPosition();
        $placement->stopAgentOnNode('per_node', null, 'follower');
        self::assertSame($position + 1, $held->session->nextPosition());
        self::assertLessThan($position, $held->session->counters()->acknowledged);

        $successor = $this->protectedModePeerLink($server, 'follower', NodeRole::Slave);
        self::assertSame($held, $successor[0]->nodeSession());
        self::assertTrue(socket_shutdown($old[1], STREAM_SHUT_WR));
        $old[0]->read();
        $this->dropProtectedModePeer($server, $old[0]);

        $frames = array_values(array_filter($this->protectedModePeerFrames($successor),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerStopAgentDTO));
        self::assertCount(1, $frames);
        self::assertEquals($id, $frames[0]->placementId);
        self::assertSame($position + 1, $held->session->nextPosition());
        self::assertSame('follower', $placement->registry()->get('per_node')?->nodeId);
    }

    /**
     * @param bool $snapshot Whether the release is carried by a snapshot or a change
     * @param bool $stopFirst Whether the Stop was issued before the topic frame
     */
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testMembershipWithdrawalPassesTheHeldPlacementGroup(bool $snapshot, bool $stopFirst): void
    {
        $network = new ScriptedPeerNetwork();
        $executor = new FakePlacementExecutor(workerId: 5);
        try {
            [$pipe, $write] = $this->placementWireWithOpenRt($network, $executor);
            $server = $network->server('node-a');
            $host = $network->server('follower');
            $sender = $server->activeLinkSnapshot()['follower']->nodeSession();
            $reader = $host->activeLinkSnapshot()['node-a']->nodeSession();
            $copy = new ReflectionProperty(PeerServer::class, 'membershipTopic')->getValue($host)->copyFor($reader);
            self::assertTrue($copy->isFreshFor($reader));
            self::assertEquals(new MembershipLeadershipClaim(8, true), $copy->picture->leadership);
            self::assertSame('node-a', $network->within('follower', $host->leaderNodeId(...)));
            $version = $copy->version + 1;
            $claim = new MembershipLeadershipClaim(8, false);
            $release = $snapshot
                ? new PeerTopicSnapshotDTO(PeerTopicName::Membership, $version, $copy->picture->withChange(new MembershipChange($claim)))
                : PeerTestMembership::change($version, $claim);
            $place = new PeerPlaceAgentDTO('render', '9', new PlacementId('node-a', 8, 1));
            $stop = new PeerStopAgentDTO('per_node', null, 8, 'stop');
            $ordered = $stopFirst ? [$place, $stop, $release] : [$place, $release, $stop];
            $placePosition = $sender->session->nextPosition();
            $from = count($pipe->deliveredFrames('node-a'));
            $replyFrom = count($pipe->deliveredFrames('follower'));
            $network->within('node-a', static function () use ($server, $ordered): void {
                foreach ($ordered as $frame) {
                    if ($frame instanceof PeerPlaceAgentDTO || $frame instanceof PeerStopAgentDTO) {
                        $server->request('follower', $frame, static function (): void {});
                    } else {
                        self::assertTrue($server->sendToNode('follower', $frame));
                    }
                }
            });
            $network->run();
            $this->assertPlacementWire(array_slice($pipe->deliveredFrames('node-a'), $from), $placePosition, ...$ordered);
            self::assertFalse($sender->rtSyncStream()->isIdle());
            self::assertSame(0, $reader->rtSyncStream()->incomingCompletedThrough());
            self::assertTrue($sender->session->hasReceipt($placePosition + 2));
            self::assertTrue($copy->isFreshFor($reader));
            self::assertSame($version, $copy->version);
            self::assertEquals($claim, $copy->picture->leadership);
            self::assertNull($network->within('follower', $host->leaderNodeId(...)));
            self::assertSame([], $this->placementReplies($pipe, $replyFrom));
            self::assertSame([], $executor->executed);
            self::assertSame([], $executor->revoked);

            $network->within('follower', static fn () => RtSyncStreamSettle::settle($write->data, true));
            $network->run();
            self::assertSame(1, $reader->rtSyncStream()->incomingCompletedThrough());
            self::assertSame([], $executor->executed);
            self::assertSame([], $executor->revoked);
            self::assertEquals([
                new PeerRequestOutcomeDTO(1, DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader),
                new PeerRequestOutcomeDTO(2, DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader),
            ], $this->placementReplies($pipe, $replyFrom));
        } finally {
            $network->close();
        }
    }

    /**
     * @param ScriptedPeerNetwork $network Owner of the two test nodes
     * @param FakePlacementExecutor $executor Receives local placement effects on the follower
     * @return array{ScriptedPeerPipe, SignalDTO} Live link and the RT write awaiting local settlement
     */
    private function placementWireWithOpenRt(ScriptedPeerNetwork $network, FakePlacementExecutor $executor): array
    {
        $network->addNode('node-a');
        $network->addNode('follower', NodeRole::Slave, [ResourceProfile::RESOURCE_SLOTS . NodeCapacities::CAPACITY_SEPARATOR . '2']);
        $host = $network->server('follower');
        $write = null;
        $sink = $this->createStub(RtSyncSink::class);
        $sink->method('captureRtSyncReceipt')->willReturnCallback(static fn (string $nodeId) =>
            new RtReplicaOriginMap()->captureConfirmation($nodeId, new RtNodeSourceMap()));
        $sink->method('applyRemoteRtSync')->willReturnCallback(static function (string $nodeId, string $type, SignalDTO $signal) use (&$write): void {
            $write = $signal;
        });
        $network->within('follower', static function () use ($host, $executor, $sink): void {
            Hilos::$cluster->registerPlacementExecutor($executor);
            new ReflectionMethod($host, 'onStart')->invoke($host);
            Hilos::$cluster->registerRtSyncSink($sink);
        });
        $pipe = $network->link('node-a', 'follower');
        $network->run();
        $server = $network->server('node-a');
        $network->within('node-a', static fn () => $server->publishLeadership(8, true));
        $network->run();
        $stream = $server->activeLinkSnapshot()['follower']->nodeSession()->rtSyncStream();
        $from = count($pipe->deliveredFrames('node-a'));
        $network->within('node-a', static fn () =>
            $stream->send(new RtSyncCreatedSignalData('test_collection', 'row', ['id' => 'row']), 'node-a'));
        $network->run();
        $lines = array_slice($pipe->deliveredFrames('node-a'), $from);
        self::assertCount(1, $lines);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, PeerDTO::fromWire($lines[0]));
        self::assertFalse($stream->isIdle());
        self::assertInstanceOf(SignalDTO::class, $write);

        return [$pipe, $write];
    }

    /**
     * @param list<string> $lines Outbound wire since the RT part or writer attach
     * @param int $position First command position on the session
     * @param PeerDTO ...$expected Exact payloads in their numbered order
     */
    private function assertPlacementWire(array $lines, int $position, PeerDTO ...$expected): void
    {
        self::assertCount(count($expected), $lines);
        foreach ($expected as $index => $frame) {
            $line = $lines[$index];
            self::assertEquals($frame, PeerDTO::fromWire($line));
            $wire = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($position + $index, $wire[PeerSessionWire::FIELD_SEQUENCE]);
            if ($frame instanceof PeerPlaceAgentDTO) {
                self::assertSame(1, $wire[PeerSessionWire::FIELD_AFTER]);
            }
        }
    }

    /**
     * @param ScriptedPeerPipe $pipe Active writer pair
     * @param int $from Offset of the first frame from the follower in this phase
     * @return list<PeerRequestOutcomeDTO> Correlated placement replies in wire order
     */
    private function placementReplies(ScriptedPeerPipe $pipe, int $from): array
    {
        return array_values(array_filter(
            array_map(PeerDTO::fromWire(...), array_slice($pipe->deliveredFrames('follower'), $from)),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerRequestOutcomeDTO,
        ));
    }

    /** @param bool $replaceDuringFreeze Whether to cut the first writer before the final freeze part */
    #[TestWith([false], 'replace after the freeze snapshot')]
    #[TestWith([true], 'also replace during the freeze snapshot')]
    public function testADeferredHostedSnapshotSurvivesAWriterReplacement(bool $replaceDuringFreeze): void
    {
        $server = $this->protectedModePeerServer(NodeRole::Slave);
        $server->retainLocalFreezeWindowInput(new FreezeWindowInput('generation', null, array_map(
            static fn (int $number): FreezeWindowAdmission => new FreezeWindowAdmission(
                hash('sha256', "pass-{$number}"), hash('sha256', "session-{$number}"),
            ),
            range(1, 48),
        )));
        $hosted = new HostedAgentsPicture([], null);
        $view = new PlacementViewPicture(null);
        $waiting = false;
        $publish = null;
        $server->registerPlacementTopic(
            PeerTopicName::HostedAgents,
            $hosted,
            static function (): void {},
            snapshotBarrier: static function (PeerNodeSession $held, Closure $send) use (&$waiting, &$publish): void {
                if ($waiting) {
                    self::assertNull($publish);
                    $publish = $send;
                } else {
                    $send();
                }
            },
        );
        $server->registerPlacementTopic(PeerTopicName::PlacementView, $view, static function (): void {});
        $placementSnapshots = static fn (array $frames): array => array_filter($frames,
            static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicSnapshotDTO
                && in_array($frame->topic, [PeerTopicName::HostedAgents, PeerTopicName::PlacementView], true));
        $loop = new EventLoop();
        $server->attachEventLoop($loop);
        try {
            $old = $this->protectedModePeerLink($server, 'leader', NodeRole::Master);
            $held = $old[0]->nodeSession();
            self::assertNotNull($held);
            $frames = $this->protectedModePeerFrames($old);
            $firstPart = null;
            for ($turn = 0; $turn < 64 && $firstPart === null; ++$turn) {
                $loop->tick();
                $portion = $this->protectedModePeerFrames($old);
                $firstPart = array_find($portion, static fn (PeerDTO $frame): bool => $frame instanceof PeerFreezePartDTO);
                array_push($frames, ...$portion);
            }
            self::assertInstanceOf(PeerFreezePartDTO::class, $firstPart);
            self::assertSame(0, $firstPart->part);
            self::assertFalse($firstPart->last);
            self::assertNull($server->workingFreezeSession('leader'));
            self::assertSame([], $placementSnapshots($frames));

            if ($replaceDuringFreeze) {
                self::assertTrue(socket_shutdown($old[1], STREAM_SHUT_WR));
                $old[0]->read();
                $this->dropProtectedModePeer($server, $old[0]);
                $loop->tick();
                self::assertNull($held->writer());
                $old = $this->protectedModePeerLink($server, 'leader', NodeRole::Master);
                self::assertSame($held, $old[0]->nodeSession());
                self::assertSame($old[0], $held->writer());
                self::assertNull($server->workingFreezeSession('leader'));
            }

            for ($turn = 0; $turn < 64 && $server->workingFreezeSession('leader') === null; ++$turn) {
                $loop->tick();
                array_push($frames, ...$this->protectedModePeerFrames($old));
            }
            self::assertSame($held, $server->workingFreezeSession('leader'));
            self::assertSame($old[0], $held->writer());
            $parts = array_filter($frames, static fn (PeerDTO $frame): bool => $frame instanceof PeerFreezePartDTO);
            self::assertSame(range(0, count($parts) - 1), array_column($parts, 'part'));
            self::assertTrue(end($parts)->last);
            $initial = $placementSnapshots($frames);
            $initialHosted = new PeerTopicSnapshotDTO(PeerTopicName::HostedAgents, 1, $hosted);
            self::assertEquals([
                $initialHosted,
                new PeerTopicSnapshotDTO(PeerTopicName::PlacementView, 1, $view),
            ], array_values($initial));
            self::assertGreaterThan(array_key_last($parts), array_key_first($initial));

            $waiting = true;
            $request = new PeerTopicResyncDTO(PeerTopicName::HostedAgents);
            socket_write($old[1], $this->peerSession->lines($old[0], $request, $request));
            $old[0]->read();
            $loop->tick();
            self::assertNotNull($publish);

            $successor = $this->protectedModePeerLink($server, 'leader', NodeRole::Master);
            self::assertSame($held, $successor[0]->nodeSession());
            self::assertSame($successor[0], $held->writer());
            self::assertTrue($old[0]->isReplaced());
            self::assertSame([], $placementSnapshots($this->protectedModePeerFrames($successor)));
            $waiting = false;
            $publish();
            $loop->tick();
            self::assertEquals([$initialHosted], $this->protectedModePeerFrames($successor));
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }


    public function testClaimsWaitingForAnEffectLoseTheirSourceWhenTheNodeRejoins(): void
    {
        $server = $this->protectedModePeerServer();
        $sink = $this->createMock(RtClaimSink::class);
        $reports = [];
        $sink->expects(self::exactly(3))->method('applyRemoteRtClaims')->willReturnCallback(
            static function (string $nodeId, array $claims, ?SignalDispatch $origin, ?Closure $current) use (&$reports): void {
                self::assertSame('source', $nodeId);
                self::assertNotNull($current);
                $reports[] = $current;
            },
        );
        Hilos::$cluster->registerRtClaimSink($sink);
        $first = $this->protectedModePeerLink($server, 'source', NodeRole::Slave);
        $report = new PeerTopicSnapshotDTO(PeerTopicName::RtClaims, 1, new RtClaimsPicture([]));
        socket_write($first[1], $this->peerSession->lines($first[0], $report));
        $first[0]->read();
        self::assertTrue($reports[0]());

        $this->dropProtectedModePeer($server, $first[0]);
        self::assertTrue($reports[0](), 'The copy stays fresh through a writer cut');
        PeerTestSession::outlast($server, 'source');
        $rejoined = $this->protectedModePeerLink($server, 'source', NodeRole::Slave);
        socket_write($rejoined[1], $this->peerSession->lines($rejoined[0], $report));
        $rejoined[0]->read();
        self::assertFalse($reports[0]());
        self::assertTrue($reports[1]());

        $replacement = $this->protectedModePeerLink($server, 'source', NodeRole::Slave);
        $change = new PeerTopicChangeDTO(PeerTopicName::RtClaims, 2, new RtClaimsChange([]));
        socket_write($replacement[1], $this->peerSession->lines($replacement[0], $change));
        $replacement[0]->read();
        self::assertTrue($reports[1](), 'The admitted snapshot remains valid across writer and version changes');
        self::assertTrue($reports[2]());
    }

    public function testQueuedStopAndRtRefusalFromThePreviousLeaderLeaveTheNewLocalOrderAlone(): void
    {
        $server = $this->protectedModePeerServer(NodeRole::Slave);
        $executor = $this->createMock(PlacementExecutor::class);
        $executor->expects(self::exactly(2))->method('revokePlacement');
        $executor->method('placementProfile')->willReturn(ResourceProfile::none());
        $placement = new ClusterPlacement('node-a', new FakePlacementMesh(['node-a' => ['slots=10']]), $executor);
        Closure::bind(static function () use ($server, $placement): void {
            $server->placement = $placement;
        }, null, PeerServer::class)();
        $refused = new RtClaimRefusal('test_collection', [], 'render', '9', 'render:9', 'node-a', 'holder', 2);
        $sink = $this->createMock(RtClaimSink::class);
        $sink->expects(self::once())->method('applyRtClaimRefusal')->with($refused);
        Hilos::$cluster->registerRtClaimSink($sink);
        $old = $this->protectedModePeerLink($server, 'previous', NodeRole::Master);
        $new = $this->protectedModePeerLink($server, 'successor', NodeRole::Master);
        $first = new PlacementId('previous', 1, 1);
        $second = new PlacementId('successor', 2, 1);
        $firstRequest = new PeerRequestWire(1, PHP_INT_MAX);
        $secondRequest = new PeerRequestWire(2, PHP_INT_MAX);
        socket_write($old[1], $this->peerSession->requestLine($old[0], new PeerPlaceAgentDTO('render', '9', $first), $firstRequest));
        $old[0]->read();
        self::assertTrue($first->equals($placement->localPlacementId('render:9')));
        $oldStop = new PeerStopAgentDTO('render', '9', 1, 'old-stop', $first);
        socket_write($old[1], $this->peerSession->requestLine($old[0], $oldStop, $secondRequest));
        $old[0]->read();

        socket_write($new[1], $this->peerSession->requestLine($new[0], new PeerPlaceAgentDTO('render', '9', $second), $firstRequest));
        $new[0]->read();
        $placement->beginLocalPlacementRecovery('render:9', $second);
        $recovery = $placement->placementRecovery('render:9');
        self::assertNotNull($recovery);
        $stop = new PeerStopAgentDTO('render', '9', 2, 'new-stop', $second);
        $oldPicture = new PeerTopicSnapshotDTO(PeerTopicName::RtClaimRefusals, 1, new RtClaimRefusalsPicture([$refused]));
        $nextRequest = new PeerRequestWire(3, PHP_INT_MAX);
        socket_write($old[1], $this->peerSession->lines($old[0], $oldPicture)
            . $this->peerSession->requestLine($old[0], $stop, $nextRequest));
        $old[0]->read();
        self::assertTrue($second->equals($placement->localPlacementId('render:9')));
        self::assertFalse($recovery->canceled);

        $membership = new PeerTopicSnapshotDTO(PeerTopicName::Membership, 1,
            new MembershipPicture(
                [], new MembershipLeadershipClaim(2, true), null, PeerTestMembership::open(), PeerTestVoting::forRole('successor'),
            ),
        );
        socket_write($new[1], $this->peerSession->lines($new[0], $membership, $oldPicture)
            . $this->peerSession->requestLine($new[0], $stop, $secondRequest));
        $new[0]->read();
        self::assertNull($placement->localPlacementId('render:9'));
        self::assertTrue($recovery->canceled);
    }

    /** @param bool $replaceLink Whether a new link replaces the working one before it read the stale commands */
    #[DataProvider('authorityLinks')]
    public function testQueuedCommandsFromTheSameLeaderInAnEarlierTermAreIgnored(bool $replaceLink): void
    {
        $server = $this->protectedModePeerServer(NodeRole::Slave);
        $executor = $this->createMock(PlacementExecutor::class);
        $executor->expects(self::exactly(2))->method('revokePlacement');
        $executor->method('placementProfile')->willReturn(ResourceProfile::none());
        Hilos::$cluster->registry()->seedLocal(
            NodeIdentity::of('node-a', 'Local node', NodeRole::Slave, ['slots=10']),
            NodePlacementModeState::initial(),
            microtime(true),
        );
        $placement = new ClusterPlacement('node-a', $server, $executor);
        Closure::bind(static function () use ($server, $placement): void {
            $server->placement = $placement;
        }, null, PeerServer::class)();
        $term = 7;
        $leadership = $this->createMockForIntersectionOfInterfaces([Leadership::class, ConsensusInspection::class]);
        $leadership->method('leaderId')->willReturn('leader');
        $leadership->method('term')->willReturnCallback(static function () use (&$term): int {
            return $term;
        });
        Hilos::$cluster->registerLeadership($leadership);
        $sink = $this->createMock(RtClaimSink::class);
        $sink->expects(self::once())->method('applyRtClaimRefusal')->with(self::callback(
            static fn(RtClaimRefusal $frame): bool => $frame->authorityTerm === 8,
        ));
        Hilos::$cluster->registerRtClaimSink($sink);
        $peer = $this->protectedModePeerLink($server, 'leader', NodeRole::Master);
        $order = new PlacementId('leader', 7, 1);
        $other = new PlacementId('leader', 7, 2);
        socket_write($peer[1], $this->peerSession->requestLine($peer[0], new PeerPlaceAgentDTO('render', '9', $order),
            new PeerRequestWire(1, PHP_INT_MAX)) . $this->peerSession->requestLine($peer[0], new PeerPlaceAgentDTO('render', '10', $other),
            new PeerRequestWire(2, PHP_INT_MAX)));
        $peer[0]->read();
        $placement->requirePlacement('lookup', null);
        $oldVerdict = new PeerRequestOutcomeDTO(
            1, DeliveryOutcome::Done, reply: PeerPlacementVerdictDTO::placed('lookup', null, 'stale-host')->withAuthorityTerm(7),
        );

        $oldRefusal = new RtClaimRefusal('test_collection', [], 'render', '9', 'render:9', 'node-a', 'holder', 7);
        $oldStop = new PeerStopAgentDTO('render', '9', 7, 'old-stop', $order);
        $term = 8;
        $placement->requirePlacement('lookup', null);
        if ($replaceLink) {
            $oldLink = $peer;
            $peer = $this->protectedModePeerLink($server, 'leader', NodeRole::Master);
        }
        $source = $oldLink ?? $peer;
        $oldMembership = new PeerTopicSnapshotDTO(PeerTopicName::Membership, 1,
            new MembershipPicture([], new MembershipLeadershipClaim(7, true), null, PeerTestMembership::open(), PeerTestVoting::forRole('leader')));
        $oldPicture = new PeerTopicSnapshotDTO(PeerTopicName::RtClaimRefusals, 1, new RtClaimRefusalsPicture([$oldRefusal]));
        $stale = $this->peerSession->lines($source[0], $oldMembership, $oldPicture)
            . $this->peerSession->requestLine($source[0], $oldStop, new PeerRequestWire(3, PHP_INT_MAX))
            . $this->peerSession->lines($source[0], $oldVerdict);
        socket_write($source[1], $stale);
        $source[0]->read();
        if ($replaceLink) {
            // The replaced link parses nothing more; the leader's session sends the same frames again on the new one.
            socket_write($peer[1], $stale);
            $peer[0]->read();
        }
        $server->onTick();
        self::assertTrue($order->equals($placement->localPlacementId('render:9')));
        $address = new ReflectionMethod($placement, 'hostingNode');
        self::assertNull($address->invoke($placement, 'lookup'));

        $refusal = new RtClaimRefusal('test_collection', [], 'render', '9', 'render:9', 'node-a', 'holder', 8);
        $stop = new PeerStopAgentDTO('render', '9', 8, 'current-stop', $order);
        $verdict = new PeerRequestOutcomeDTO(
            2, DeliveryOutcome::Done, reply: PeerPlacementVerdictDTO::placed('lookup', null, 'current-host')->withAuthorityTerm(8),
        );
        $membership = new PeerTopicChangeDTO(PeerTopicName::Membership, 2, new MembershipChange(new MembershipLeadershipClaim(8, true)));
        $current = new PeerTopicChangeDTO(PeerTopicName::RtClaimRefusals, 2, new RtClaimRefusalsChange([$refusal]));
        socket_write($peer[1], $this->peerSession->lines($peer[0], $membership, $current)
            . $this->peerSession->requestLine($peer[0], $stop, new PeerRequestWire(4, PHP_INT_MAX))
            . $this->peerSession->lines($peer[0], $verdict));
        $peer[0]->read();
        $server->onTick();
        self::assertNull($placement->localPlacementId('render:9'));
        self::assertSame('current-host', $address->invoke($placement, 'lookup'));
        $term = 9;
        self::assertNull($address->invoke($placement, 'lookup'));
        $term = 8;

        $stop = new PeerStopAgentDTO('render', '10', 8, 'after-claims', $other);
        socket_write($peer[1], $this->peerSession->lines($peer[0], $current)
            . $this->peerSession->requestLine($peer[0], $stop, new PeerRequestWire(5, PHP_INT_MAX)));
        $peer[0]->read();
        self::assertNull($placement->localPlacementId('render:10'));
    }

    /** @return iterable<string, array{bool}> Both active route and transport replacement */
    public static function authorityLinks(): iterable
    {
        yield 'preserved' => [false];
        yield 'replaced' => [true];
    }

    /** @param NodeRole $role Both peer roles share the same master loop binding */
    #[DataProvider('nativeSyncRoles')]
    public function testLateNativeRegistrationReplacementAndSameLoopAttachKeepExactOwner(NodeRole $role): void
    {
        $loop = new EventLoop();
        $server = $this->protectedModePeerServer($role);
        $server->attachEventLoop($loop);
        $first = new ClusterProtectedMode('node-a', $server, $this->createStub(ProtectedModeExecutor::class));
        $second = new ClusterProtectedMode('node-a', $server, $this->createStub(ProtectedModeExecutor::class));
        try {
            $server->registerProtectedMode($first);
            self::assertTrue($server->hasProtectedModeSyncReadyWork());
            $work = new ReflectionProperty(ClusterProtectedMode::class, 'slaveSyncWork')->getValue($first);
            $escaped = new ReflectionProperty(ReadyWork::class, 'callback')->getValue($work);
            $first->dispatchSlaveSyncReady();
            self::assertFalse($server->hasProtectedModeSyncReadyWork());
            $server->attachEventLoop($loop);
            self::assertSame($work, new ReflectionProperty(ClusterProtectedMode::class, 'slaveSyncWork')->getValue($first));
            $server->registerProtectedMode($second);
            self::assertTrue($work->isClosed());
            $second->dispatchSlaveSyncReady();
            $escaped();
            $first->detachSlaveSyncEventLoop();
            self::assertFalse($first->hasSlaveSyncReadyWork());
            self::assertFalse($server->hasProtectedModeSyncReadyWork());
            $second->noteSlaveSyncChanged();
            self::assertTrue($server->hasProtectedModeSyncReadyWork());
            $server->detachEventLoop();
            self::assertNull(new ReflectionProperty(ClusterProtectedMode::class, 'slaveSyncLoop')->getValue($second));
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testReplacingALiveCoordinatorHandsOffAcceptedAndLaterReleases(): void
    {
        $loop = new EventLoop();
        $server = $this->protectedModePeerServer();
        $server->attachEventLoop($loop);
        $first = new ClusterProtectedMode('node-a', $server, $this->createStub(ProtectedModeExecutor::class));
        $second = new ClusterProtectedMode('node-a', $server, $this->createStub(ProtectedModeExecutor::class));
        $server->registerProtectedMode($first);
        $defer = new ReflectionProperty(ClusterProtectedMode::class, 'deferFreezeRelease')->getValue($first);
        $diagnostics = new ReflectionProperty(ClusterProtectedMode::class, 'diagnosticWork');
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        $releases = array_fill_keys(array_map(static fn (int $number): string => "issuer-{$number}", range(1, 100)), 1);
        try {
            $server->detachEventLoop();
            $alreadyAccepted = new FreezeIntent(5, null, $releases);
            FreezePayloadRetirement::bind($alreadyAccepted->releases, $defer);
            unset($alreadyAccepted);
            $previous = $diagnostics->getValue($first)->bottom();
            self::assertSame(0, $previous->key());

            $server->attachEventLoop($loop);
            $server->onTick();
            $position = $previous->key();
            self::assertGreaterThan(0, $position);
            self::assertTrue($previous->valid());

            $intent = new FreezeIntent(5, null, $releases);
            FreezePayloadRetirement::bind($intent->releases, $defer);
            $topic->publishIntent($intent);
            $serializable = $topic->publisher->snapshot();
            $topic->publishIntent(null);
            unset($intent);
            $server->registerProtectedMode($second);
            self::assertTrue($diagnostics->getValue($first)->isEmpty());
            self::assertSame($position, $previous->key());
            self::assertNotSame($defer, FreezePayloadRetirement::owner($serializable->picture->intent->releases));
            unset($serializable);
            $loop->tick();
            self::assertTrue($diagnostics->getValue($first)->isEmpty());
            $queued = new ReflectionProperty(FreezeTopic::class, 'retirements')->getValue($topic);
            self::assertCount(2, $queued);
            $later = $queued->top();

            self::assertGreaterThan($position, $previous->key());
            self::assertLessThanOrEqual(32, $previous->key() - $position);
            self::assertTrue($previous->valid());
            for ($turn = 0; $turn < 7; ++$turn) {
                $loop->tick();
            }
            self::assertFalse($previous->valid());
            self::assertFalse($later->valid());
            self::assertFalse($topic->hasDelivery());
        } finally {
            $server->closeListener();
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testGracefulShutdownDrainsAnAcceptedRetirementAcrossNativeTurns(): void
    {
        $loop = new EventLoop();
        $server = $this->protectedModePeerServer();
        $server->attachEventLoop($loop);
        $sync = new ClusterProtectedMode('node-a', $server, $this->createStub(ProtectedModeExecutor::class));
        $server->registerProtectedMode($sync);
        try {
            $intent = new FreezeIntent(5, null, array_fill_keys(
                array_map(static fn (int $number): string => "issuer-{$number}", range(1, 100)), 1,
            ));
            $defer = new ReflectionProperty(ClusterProtectedMode::class, 'deferFreezeRelease')->getValue($sync);
            FreezePayloadRetirement::bind($intent->releases, $defer);
            unset($intent);
            $queue = new ReflectionProperty(ClusterProtectedMode::class, 'diagnosticWork')->getValue($sync);
            $cursor = $queue->bottom();
            $server->onTick();
            self::assertSame(32, $cursor->key());
            $server->prepareShutdown();
            self::assertFalse($server->isReadyToShutdown());
            foreach ([64, 96] as $position) {
                $loop->tick();
                $server->onTick();
                self::assertSame($position, $cursor->key());
                self::assertFalse($server->isReadyToShutdown());
            }
            $loop->tick();
            $server->onTick();
            self::assertFalse($cursor->valid());
            self::assertTrue($server->isReadyToShutdown());
            $sync->noteSlaveSyncChanged();
            self::assertFalse($server->hasProtectedModeSyncReadyWork());
        } finally {
            $server->closeListener();
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testLeadershipLossWakesAnEmptyDiagnosticQueueDuringShutdown(): void
    {
        $loop = new EventLoop();
        $server = $this->protectedModePeerServer();
        $sync = new ClusterProtectedMode('node-a', $server, $this->createStub(ProtectedModeExecutor::class));
        try {
            [$term, $peer] = $this->leadProtectedModePeer($server, $sync, $loop);
            $held = $server->freezeSession('node-b');
            self::assertNotNull($held);
            $server->onTick();
            foreach (range(1, 100) as $generation) {
                $sync->onFreezeIntentPositioned($held, new FreezeIntentPosition($term, "generation-{$generation}", 'restore'));
            }
            $book = new ReflectionProperty(ClusterProtectedMode::class, 'catchUpPeers')->getValue($sync);
            $observed = $book->peer('node-b');
            $queue = new ReflectionProperty(ClusterProtectedMode::class, 'diagnosticWork')->getValue($sync);
            $work = new ReflectionProperty(ClusterProtectedMode::class, 'slaveSyncWork')->getValue($sync);
            $ticket = new ReflectionProperty(ReadyWork::class, 'ticket');

            $server->prepareShutdown();
            for ($turn = 0; $turn < 64 && !$server->isReadyToShutdown(); ++$turn) {
                $loop->tick();
                $server->onTick();
                $this->protectedModePeerFrames($peer);
            }
            self::assertTrue($queue->isEmpty());
            self::assertTrue($server->isReadyToShutdown());
            self::assertNull($ticket->getValue($work));

            [$link, $far] = $peer;
            socket_write($far, $this->peerSession->lines($link, new PeerHeartbeatDTO($term + 1, 'node-b', true)));
            $link->read();
            self::assertFalse(Hilos::$cluster->leadership()->amLeader());
            $cursor = $queue->bottom();
            self::assertIsInt($ticket->getValue($work));
            self::assertFalse($server->isReadyToShutdown());
            $this->protectedModePeerFrames($peer);
            // Opening the book and its peer costs two steps of the first portion.
            foreach ([30, 62, 94] as $lastRetired) {
                $loop->tick();
                $server->onTick();
                self::assertNull($observed->generation("generation-{$lastRetired}"));
                $next = $lastRetired + 1;
                self::assertNotNull($observed->generation("generation-{$next}"));
                self::assertFalse($server->isReadyToShutdown());
            }
            $loop->tick();
            $server->onTick();
            $this->protectedModePeerFrames($peer);
            self::assertFalse($cursor->valid());
            self::assertTrue($server->isReadyToShutdown());
        } finally {
            $server->closeListener();
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testEnableAlreadyOnTheWireGetsARefusalDuringShutdown(): void
    {
        $previousRt = Hilos::$rt;
        Hilos::$rt = new ProtectedModePeerFrameTestRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        $loop = new EventLoop();
        $server = $this->protectedModePeerServer();
        $executor = $this->createMock(ProtectedModeExecutor::class);
        $executor->expects(self::never())->method('enterVerificationWindow');
        $sync = new ClusterProtectedMode('node-a', $server, $executor);
        try {
            [$term, $peer] = $this->leadProtectedModePeer($server, $sync, $loop);
            [$link, $far] = $peer;
            $held = $server->freezeSession('node-b');
            $this->protectedModePeerFrames($peer);
            $enable = new PeerProtectedModeEnableDTO(new ProtectedModeEnableSignalData(
                'manual_maintenance', null, null, 'index', null, 'node-b',
                entryMode: ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
            ), $term);
            socket_write($far, $this->peerSession->requestLine($link, $enable, new PeerRequestWire(1, PHP_INT_MAX)));
            $server->prepareShutdown();
            $link->read();

            self::assertSame($held, $server->freezeSession('node-b'));
            $frames = $this->protectedModePeerFrames($peer);
            self::assertEquals([new PeerRequestOutcomeDTO(1, DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)], array_values(array_filter(
                $frames,
                static fn(PeerDTO $frame): bool => $frame instanceof PeerRequestOutcomeDTO,
            )));
            self::assertSame(ProtectedModeRuntime::PHASE_INACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
            self::assertNull($sync->quiesceRoster());
        } finally {
            $server->closeListener();
            $server->detachEventLoop();
            $loop->close();
            Hilos::$rt = $previousRt;
        }
    }

    public function testAppliedDuringShutdownKeepsItsTopicPositionWithoutStartingAnotherProof(): void
    {
        $loop = new EventLoop();
        $server = $this->protectedModePeerServer();
        $sync = new ClusterProtectedMode('node-a', $server, $this->createStub(ProtectedModeExecutor::class));
        try {
            [$term, $peer, $witness] = $this->leadProtectedModePeer($server, $sync, $loop);
            [$link, $far] = $peer;
            $held = $server->freezeSession('node-b');
            $descriptor = new ProtectedModeQuiesceData('restore', 'backup', null, 'node-a', null, 'successor');
            $target = new FreezeTarget(
                ProtectedModeRuntime::PHASE_ACTIVE, ProtectedModeRuntime::ENTRY_MODE_FREEZE, true, ['node-a', 'node-b'], $descriptor, null,
            );
            $intent = new FreezeIntent($term, $target, [])->withRelease('predecessor', $target);
            new ReflectionMethod(ClusterProtectedMode::class, 'publishIntent')->invoke($sync, $intent);
            $quiesced = new FreezeApplied('successor', ProtectedModeRuntime::PHASE_ACTIVATING, true);
            $this->acceptFreezePublication($server, $link, 1, new FreezePicture(null, $quiesced), $loop, $far);
            $proofs = new ReflectionProperty(ClusterProtectedMode::class, 'replacementProofs');
            self::assertCount(1, $proofs->getValue($sync));

            $server->prepareShutdown();
            $applied = new FreezeApplied('successor', ProtectedModeRuntime::PHASE_ACTIVE, true);
            $this->acceptFreezePublication($server, $link, 2, new FreezeChange(FreezeChange::KIND_APPLIED, $applied), $loop, $far);

            self::assertEquals($applied, $server->freezePicture($held)?->applied);
            self::assertCount(1, $proofs->getValue($sync));
            $loop->tick();
            $server->onTick();
            $wire = $this->protectedModePeerFrames($peer);
            $this->protectedModePeerFrames($witness);
            $freeze = array_values(array_filter($wire, static fn (PeerDTO $frame): bool => $frame instanceof PeerFreezePartDTO
                && $frame->kind === PeerFreezePartDTO::CHANGE));
            self::assertEquals([new FreezeChange(FreezeChange::KIND_INTENT, $intent)], array_map(self::freezeChange(...), $freeze));
            self::assertTrue($server->isReadyToShutdown());

            socket_write($far, $this->peerSession->lines($link, new PeerHeartbeatDTO($term + 1, 'node-b', true)));
            $link->read();
            self::assertCount(0, $proofs->getValue($sync));
            self::assertFalse($server->isReadyToShutdown());
            $loop->tick();
            $server->onTick();
            $this->protectedModePeerFrames($peer);
            $this->protectedModePeerFrames($witness);
            self::assertTrue($server->isReadyToShutdown());
        } finally {
            $server->closeListener();
            $server->detachEventLoop();
            $loop->close();
        }
    }

    /**
     * @param PeerServer $server Server with no listener
     * @param ClusterProtectedMode $sync Freeze owner under test
     * @param EventLoop $loop Shared native loop
     * @return array{int, array{PeerLink, Socket}, array{PeerLink, Socket}} Won term and working voter connections
     */
    private function leadProtectedModePeer(PeerServer $server, ClusterProtectedMode $sync, EventLoop $loop): array
    {
        Hilos::$cluster->registry()->seedLocal(
            NodeIdentity::of('node-a', 'Local node', NodeRole::Master, []),
            NodePlacementModeState::initial(),
            microtime(true),
        );
        $observer = $this->createStub(LeadershipObserver::class);
        $observer->method('onBecameLeader')->willReturnCallback($sync->onBecameLeader(...));
        $observer->method('onLostLeadership')->willReturnCallback($sync->onLostLeadership(...));
        $config = new ClusterConsensusConfig('node-a', ['node-a', 'node-b', 'witness'], 2, 1000, 1000, 100);
        $consensus = PeerTestVoting::coordinator($config, $server, $observer);
        new ReflectionProperty(PeerServer::class, 'coordinator')->setValue($server, $consensus);
        Hilos::$cluster->registerLeadership($consensus);
        $server->registerProtectedMode($sync);
        $witness = $this->protectedModePeerLink($server, 'witness', NodeRole::Master);
        $consensus->tick(0.0);
        $consensus->tick(2.0);
        PeerTestVoting::elect($consensus, 1, 'witness');
        self::assertTrue($consensus->amLeader());
        $server->attachEventLoop($loop);
        return [$consensus->term(), $this->protectedModePeerLink($server, 'node-b', NodeRole::Master), $witness];
    }

    /** @return iterable<string, array{NodeRole}> Every clustered process owns the native sync seam */
    public static function nativeSyncRoles(): iterable
    {
        yield 'master' => [NodeRole::Master];
        yield 'slave' => [NodeRole::Slave];
    }

    public function testAnAcceptedChangeDuringDetachKeepsTheSessionAndPaysForRetirementAfterRebind(): void
    {
        $server = $this->protectedModePeerServer();
        [$link] = $this->protectedModePeerLink($server, 'peer', NodeRole::Master);
        $session = $server->freezeSession('peer');
        self::assertNotNull($session);
        $oldLoop = new EventLoop();
        $newLoop = new EventLoop();
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        try {
            $server->attachEventLoop($oldLoop);
            $first = new FreezeIntent(5, null, array_fill_keys(
                array_map(static fn (int $number): string => "issuer-{$number}", range(1, 70)),
                1,
            ));
            $this->acceptFreezePublication($server, $link, 1, new FreezePicture($first, null), $oldLoop);
            self::assertEquals($first, $server->freezePicture($session)->intent);
            unset($first);
            for ($turn = 0; $turn < 64 && $topic->hasDelivery(); ++$turn) {
                $oldLoop->tick();
            }
            self::assertFalse($topic->hasDelivery());

            $server->detachEventLoop();
            $next = new FreezeIntent(5, null, ['issuer-70' => 2]);
            $this->acceptFreezePublication($server, $link, 2, new FreezeChange(FreezeChange::KIND_INTENT, $next));
            self::assertSame($session, $server->freezeSession('peer'));
            self::assertEquals($next, $server->freezePicture($session)->intent);
            self::assertFalse($topic->hasDelivery());

            $server->attachEventLoop($newLoop);
            $retirement = new ReflectionProperty(FreezeTopic::class, 'retirements')->getValue($topic)->bottom();
            $seen = null;
            $newLoop->createReadyWork(static function () use (&$seen, $retirement): void {
                $seen = $retirement->key();
            })->markReady();
            $newLoop->tick();
            self::assertSame(32, $seen);
            $newLoop->tick();
            self::assertSame(64, $retirement->key());
            $newLoop->tick();
            self::assertFalse($retirement->valid());
            self::assertSame($session, $server->freezeSession('peer'));
            self::assertEquals($next, $server->freezePicture($session)->intent);
        } finally {
            $server->detachEventLoop();
            $topic->retireDelivery();
            $oldLoop->close();
            $newLoop->close();
        }
    }

    /** On the way out the loop is released first; links closing after it must not keep the master polling. */
    public function testALinkClosingAfterTheLoopIsReleasedLeavesNoReadyWork(): void
    {
        $loop = new EventLoop();
        $server = $this->protectedModePeerServer();
        $server->attachEventLoop($loop);
        $sync = new ClusterProtectedMode('node-a', $server, $this->createStub(ProtectedModeExecutor::class));
        try {
            $server->registerProtectedMode($sync);
            [$link] = $this->protectedModePeerLink($server, 'peer', NodeRole::Master);
            self::assertTrue($server->hasProtectedModeSyncReadyWork());
            $server->prepareShutdown();
            $server->detachEventLoop();
            self::assertFalse($server->hasProtectedModeSyncReadyWork());
            $server->onLinkClosed($link);
            self::assertFalse($server->hasProtectedModeSyncReadyWork());
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    /** @return PeerServer Slave with the real membership and placement readers for freeze requests */
    private function startSlavePeer(): PeerServer
    {
        $server = $this->protectedModePeerServer(NodeRole::Slave);
        Hilos::$cluster->registerPlacementExecutor($this->createStub(PlacementExecutor::class));
        new ReflectionMethod($server, 'onStart')->invoke($server);
        return $server;
    }

    public function testBarrierSelectionUsesWorkingLinksOfBothRolesRatherThanRegistryFlags(): void
    {
        $server = $this->protectedModePeerServer();
        $this->protectedModePeerLink($server, 'master', NodeRole::Master);
        $slave = $this->protectedModePeerLink($server, 'slave', NodeRole::Slave);
        $this->protectedModePeerLink($server, 'candidate', NodeRole::Slave, hello: false);
        $this->protectedModeHeldCandidate($server, 'held', NodeRole::Slave);
        Hilos::$cluster->registry()->merge(NodeIdentity::of('offline', 'Offline', NodeRole::Slave, []), false, 0.0);
        Hilos::$cluster->registry()->merge(NodeIdentity::of('unlinked', 'Unlinked', NodeRole::Master, []), true, 0.0);

        $this->assertSame(['master', 'slave'], $server->followerNodeIds());
        $this->assertSame(PeerTestVoting::fileId('master'), $server->liveMasterFileId('master'));
        $this->assertNull($server->liveMasterFileId('unlinked'));
        $this->assertNull($server->liveMasterFileId('slave'));

        $slave[0]->markShouldClose();
        $this->assertSame(['master'], $server->followerNodeIds());
    }

    public function testProtectedModeAndDatabaseBroadcastsReachBothRolesInOrder(): void
    {
        $server = $this->protectedModePeerServer();
        $master = $this->protectedModePeerLink($server, 'master', NodeRole::Master);
        $slave = $this->protectedModePeerLink($server, 'slave', NodeRole::Slave);
        $this->protectedModePeerFrames($master);
        $this->protectedModePeerFrames($slave);
        $freeze = new ProtectedModeQuiesceData('restore', 'backup', null, 'slave', null, 'generation-a');
        $target = new FreezeTarget(
            ProtectedModeRuntime::PHASE_ACTIVATING, ProtectedModeRuntime::ENTRY_MODE_FREEZE,
            false, ['node-a', 'master', 'slave'], $freeze, null,
        );
        $intent = new FreezeIntent(1, $target, [], []);
        $server->publishFreezeIntent($intent);
        $server->publishFreezeApplied(new FreezeApplied('generation-a', ProtectedModeRuntime::PHASE_ACTIVATING, true));
        $server->broadcastDbReHydrate(5);
        $input = new FreezeWindowInput('generation-a', null, [new FreezeWindowAdmission('pass-hash', 'session-hash')]);
        $server->retainLocalFreezeWindowInput($input);
        $server->publishFreezeIntent($intent->withRelease('generation-a', null));

        $expected = [
            PeerFreezePartDTO::MESSAGE_TYPE,
            PeerFreezePartDTO::MESSAGE_TYPE,
            PeerDbReHydrateDTO::MESSAGE_TYPE,
            PeerFreezePartDTO::MESSAGE_TYPE,
            PeerFreezePartDTO::MESSAGE_TYPE,
        ];
        foreach ([$master, $slave] as $pair) {
            $frames = $this->protectedModePeerFrames($pair);
            $this->assertSame($expected, array_map(static fn(PeerDTO $frame): string => $frame->getType(), $frames));
            $this->assertEquals($intent, self::freezeChange($frames[0])->value);
            $this->assertTrue(self::freezeChange($frames[1])->value->barrierReady);
            $this->assertSame(5, $frames[2]->round);
            $this->assertEquals($input, self::freezeChange($frames[3])->value);
            $this->assertTrue(self::freezeChange($frames[4])->value->allowsRelease('generation-a'));
        }
    }

    /**
     * @param PeerDTO $frame Expected complete one-part change of this small scenario
     * @return FreezeChange Exact value carried by the active peer protocol
     */
    private static function freezeChange(PeerDTO $frame): FreezeChange
    {
        self::assertInstanceOf(PeerFreezePartDTO::class, $frame);
        self::assertSame(PeerFreezePartDTO::CHANGE, $frame->kind);
        self::assertSame(0, $frame->part);
        self::assertTrue($frame->last);
        return FreezeChange::fromJson(base64_decode($frame->data, true));
    }

    /**
     * @param PeerServer $server Server accepting the exact session's publication
     * @param PeerLink $link Exact incoming link
     * @param int $version Expected topic version
     * @param FreezePicture|FreezeChange $value Complete value to send through parts
     * @param ?EventLoop $loop Native loop, or synchronous while detached
     * @param ?Socket $far Far end when the test sends the real numbered peer frame
     */
    private function acceptFreezePublication(
        PeerServer $server, PeerLink $link, int $version, FreezePicture|FreezeChange $value, ?EventLoop $loop = null, ?Socket $far = null,
    ): void {
        $held = $link->nodeSession();
        self::assertNotNull($held);
        $chunks = str_split($value->toJson(), PeerFreezePartDTO::MAX_PART_BYTES);
        $kind = $value instanceof FreezePicture ? PeerFreezePartDTO::SNAPSHOT : PeerFreezePartDTO::CHANGE;
        foreach ($chunks as $index => $bytes) {
            $part = new PeerFreezePartDTO($version, $kind, $index, $index === array_key_last($chunks), base64_encode($bytes));
            if ($far === null) {
                $server->onFreezePartReceived($link, $part);
            } else {
                socket_write($far, $this->peerSession->lines($link, $part));
                $link->read();
            }
            for ($turn = 0; $turn < 64 && $loop !== null && $server->holdsFreezeRead($held); ++$turn) {
                $loop->tick();
            }
            self::assertFalse($server->holdsFreezeRead($held));
        }
    }

    public function testGuardedOutcomeAndRefusalAreAddressedToTheRequestingSlave(): void
    {
        $server = $this->protectedModePeerServer();
        $master = $this->protectedModePeerLink($server, 'master', NodeRole::Master);
        $slave = $this->protectedModePeerLink($server, 'slave', NodeRole::Slave);
        $this->protectedModePeerFrames($master);
        $this->protectedModePeerFrames($slave);

        $held = $server->freezeSession('slave');
        $server->receiveRequest($held, new PeerRequestWire(1, PHP_INT_MAX), static fn ($reply) =>
            $reply->done(new PeerProtectedModeReadyDTO('generation-a'), static fn (): bool => true));
        $server->receiveRequest($held, new PeerRequestWire(2, PHP_INT_MAX), static fn ($reply) =>
            $reply->refuse(DeliveryRefusalReason::FreezeConflict));
        $server->receiveRequest($held, new PeerRequestWire(3, PHP_INT_MAX), static fn ($reply) =>
            $reply->done(new PeerProtectedModeReadyDTO('generation-b'), static fn (): bool => false));

        self::assertSame([], $this->protectedModePeerFrames($master));
        self::assertEquals([
            new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: new PeerProtectedModeReadyDTO('generation-a')),
            new PeerRequestOutcomeDTO(2, DeliveryOutcome::Refused, DeliveryRefusalReason::FreezeConflict),
            new PeerRequestOutcomeDTO(3, DeliveryOutcome::Unknown),
        ], $this->protectedModePeerFrames($slave));
    }

    public function testConsensusBroadcastStillReachesOnlyMasters(): void
    {
        $server = $this->protectedModePeerServer();
        $master = $this->protectedModePeerLink($server, 'master', NodeRole::Master);
        $slave = $this->protectedModePeerLink($server, 'slave', NodeRole::Slave);
        $this->protectedModePeerFrames($master);
        $this->protectedModePeerFrames($slave);

        $coordinator = PeerTestVoting::coordinator(
            new ClusterConsensusConfig('node-a', ['master', 'node-a'], 2, 1000, 1000, 100),
            $server, new NullLeadershipObserver(), savedTerm: 6,
        );
        new ReflectionProperty(PeerServer::class, 'coordinator')->setValue($server, $coordinator);
        $coordinator->tick(0.0);
        $coordinator->tick(1.0);
        PeerTestVoting::elect($coordinator, 7, 'master');
        $this->protectedModePeerFrames($master);
        $this->protectedModePeerFrames($slave);
        $coordinator->tick(2.0);

        $frames = $this->protectedModePeerFrames($master);
        $this->assertEquals([new PeerHeartbeatDTO(7, 'node-a', false), new PeerVoterRecordDTO($coordinator->voterRecord())], $frames);
        $this->assertSame([], $this->protectedModePeerFrames($slave));
    }

    public function testDescriptorCopiesPreserveGenerationAndStandaloneAllowsNull(): void
    {
        $standalone = new ProtectedModeQuiesceData('restore', 'backup', null, null, null, freezeAttemptId: 'attempt-a');
        $this->assertNull(ProtectedModeQuiesceData::fromArray($standalone->toArray())->freezeId);
        $legacy = $standalone->toArray();
        unset($legacy[ProtectedModeQuiesceData::freezeAttemptId]);
        $this->assertNull(ProtectedModeQuiesceData::fromArray($legacy)->freezeAttemptId);

        $cluster = $standalone->withFreezeId('generation-a');
        $this->assertSame('generation-a', $cluster->withInitiatorSessionTokenHash('operator')->freezeId);
        $this->assertSame('generation-a', ProtectedModeQuiesceData::fromArray($cluster->toArray())->freezeId);
        $this->assertSame('generation-b', $cluster->withFreezeId('generation-b')->freezeId);
        $this->assertSame('generation-a', $cluster->freezeId);
        $this->assertSame('attempt-a', $cluster->freezeAttemptId);
        $this->assertSame('attempt-a', $cluster->withInitiatorSessionTokenHash('operator')->freezeAttemptId);
        $this->assertSame('attempt-a', ProtectedModeQuiesceData::fromArray($cluster->toArray())->freezeAttemptId);
    }

    public function testEnableFrameRoundTripsThroughTheWire(): void
    {
        $frame = new PeerProtectedModeEnableDTO(new ProtectedModeEnableSignalData(
            operation: 'restore',
            initiatorAcceptKey: 'accept-9',
            initiatorSessionTokenHash: null,
            initiatorAgentType: 'backup',
            initiatorAgentIndex: 0,
            initiatorNodeId: 'node-a',
            freezeAttemptId: 'attempt-a',
            expectedFreezeId: 'freeze-a',
        ), 7);

        $restored = PeerProtectedModeEnableDTO::fromJson($frame->toJson());

        $this->assertSame(PeerProtectedModeEnableDTO::MESSAGE_TYPE, $restored->getType());
        $this->assertSame('restore', $restored->data->operation);
        $this->assertSame('accept-9', $restored->data->initiatorAcceptKey);
        $this->assertSame('backup', $restored->data->initiatorAgentType);
        $this->assertSame(0, $restored->data->initiatorAgentIndex);
        $this->assertSame('node-a', $restored->data->initiatorNodeId);
        $this->assertSame('attempt-a', $restored->data->freezeAttemptId);
        $this->assertSame('freeze-a', $restored->data->expectedFreezeId);
    }

    public function testEnableFrameKeepsNullAgentIndex(): void
    {
        $frame = new PeerProtectedModeEnableDTO(new ProtectedModeEnableSignalData(
            operation: 'restore',
            initiatorAcceptKey: 'accept-9',
            initiatorSessionTokenHash: null,
            initiatorAgentType: 'backup',
            initiatorAgentIndex: null,
            initiatorNodeId: 'node-a',
        ), 7);

        $restored = PeerProtectedModeEnableDTO::fromArray($frame->toArray());

        $this->assertNull($restored->data->initiatorAgentIndex);
        $this->assertNull($restored->data->expectedFreezeId);
        $this->assertArrayNotHasKey(ProtectedModeEnableSignalData::expectedFreezeId, $frame->toArray()[PeerProtectedModeEnableDTO::FIELD_PAYLOAD]);
    }

    public function testEnableFrameRefusesABlankExpectedFreezeId(): void
    {
        $data = new ProtectedModeEnableSignalData('restore', null, null, 'backup', null, 'node-a', expectedFreezeId: '');
        $frame = new PeerProtectedModeEnableDTO($data, 7);

        $this->expectException(PeerTransportException::class);
        PeerProtectedModeEnableDTO::fromArray($frame->toArray());
    }

    public function testEnableFrameRejectsNonObjectPayload(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerProtectedModeEnableDTO::fromArray([
            PeerProtectedModeEnableDTO::FIELD_PAYLOAD => 'not-an-object',
        ]);
    }

    public function testReadyRoundTripsInsideTheNumberedOutcome(): void
    {
        $frame = new PeerRequestOutcomeDTO(4, DeliveryOutcome::Done, reply: new PeerProtectedModeReadyDTO('generation-a'));

        $restored = PeerDTO::fromWire($frame->toJson());

        self::assertInstanceOf(PeerRequestOutcomeDTO::class, $restored);
        self::assertEquals($frame, $restored);
        self::assertSame(['freezeId' => 'generation-a'], $restored->reply->toArray()['payload']);
    }

    public function testInitiatorFramesRoundTripWithIdentityAndNullableIndex(): void
    {
        foreach ([0, null] as $index) {
            $frames = [
                new PeerProtectedModeDisableDTO(new ProtectedModeDisableSignalData('backup', $index), 1),
            ];

            foreach ($frames as $frame) {
                $restored = PeerDTO::fromWire($frame->toJson());

                $this->assertSame($frame::class, $restored::class);
                $this->assertSame('backup', $restored->data->initiatorAgentType);
                $this->assertSame($index, $restored->data->initiatorAgentIndex);
                $this->assertArrayHasKey('initiatorAgentIndex', $restored->toArray());
            }
        }
    }

    public function testInitiatorFrameWithoutIdentityIsRejected(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerProtectedModeDisableDTO::fromArray([PeerDTO::TYPE => PeerProtectedModeDisableDTO::MESSAGE_TYPE]);
    }

    public function testEnableFrameDispatchesThroughTheSharedWireParser(): void
    {
        $frame = new PeerProtectedModeEnableDTO(new ProtectedModeEnableSignalData(
            operation: 'restore',
            initiatorAcceptKey: 'accept-9',
            initiatorSessionTokenHash: null,
            initiatorAgentType: 'backup',
            initiatorAgentIndex: 2,
            initiatorNodeId: 'node-a',
        ), 7);

        $wire = new PeerRequestWire(4, 1000);
        $line = $wire->line($frame);
        $parsed = PeerDTO::fromWire($line);

        self::assertEquals($wire, PeerRequestWire::envelopeOf(json_decode($line, true)));
        self::assertSame(7, $parsed->authorityTerm);
        $this->assertInstanceOf(PeerProtectedModeEnableDTO::class, $parsed);
        $this->assertSame('restore', $parsed->data->operation);
        $this->assertSame(2, $parsed->data->initiatorAgentIndex);
        $this->assertSame('node-a', $parsed->data->initiatorNodeId);
    }

    public function testReadyIsOnlyAcceptedInsideAnOutcome(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerDTO::fromWire(new PeerProtectedModeReadyDTO('generation-a')->toJson());
    }

    public function testDisableFrameDispatchesThroughTheSharedWireParser(): void
    {
        $wire = new PeerRequestWire(5, 1200);
        foreach ([0, null] as $index) {
            $data = new ProtectedModeDisableSignalData('backup', $index, 'attempt-a', 'generation-a', 'attempt');
            $line = $wire->line(new PeerProtectedModeDisableDTO($data, 7));
            $parsed = PeerDTO::fromWire($line);

            self::assertEquals($wire, PeerRequestWire::envelopeOf(json_decode($line, true)));
            self::assertInstanceOf(PeerProtectedModeDisableDTO::class, $parsed);
            self::assertSame(7, $parsed->authorityTerm);
            self::assertSame('backup', $parsed->data->initiatorAgentType);
            self::assertSame($index, $parsed->data->initiatorAgentIndex);
            self::assertArrayHasKey('initiatorAgentIndex', $parsed->toArray());
            self::assertSame('attempt', $parsed->data->releaseMode);
            self::assertSame('attempt-a', $parsed->data->expectedFreezeAttemptId);
            self::assertSame('generation-a', $parsed->data->expectedFreezeId);
        }
    }


}

/** No project state is needed to observe the framework freeze row at the wire boundary. */
final class ProtectedModePeerFrameTestRtContext extends RtContext
{
    /** This fixture mounts only the framework-owned feature rows. */
    public function configure(): void
    {
    }
}
