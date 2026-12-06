<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use PHPUnit\Framework\Attributes\TestWith;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Closure;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\ProtectedMode\ClusterProtectedMode;
use Hilos\ProtectedMode\ProtectedModeExecutor;
use ReflectionMethod;
use ReflectionProperty;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\Consensus\ConsensusInspection;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeSyncedDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementReportDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;
use Hilos\Cluster\Peer\Topic\MembershipChange;
use Hilos\Cluster\Peer\Topic\MembershipPicture;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsChange;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsPicture;
use Hilos\Cluster\Peer\Topic\RtClaimsPicture;
use Hilos\Cluster\Peer\Topic\RtClaimsChange;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Cluster\RtClaimSink;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementExecutor;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementMesh;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamStatus;
use Hilos\ProtectedMode\ProtectedModeCoordinator;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerDbReHydrateDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeCircleDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeDisableDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeEnableDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeLiftDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModePassDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeAdmitDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeProgressDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeQuiesceDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeQuiescedDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeReadyDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeRefusedDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeRefreezeDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeSettledDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeVerifyDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeWindowDTO;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\VerifierCircleSnapshot;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Hilos\Tests\Unit\Cluster\Placement\PlaceRequestFixture;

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

    public function testPlacementQueryFollowsQueuedPlaceAndStopOnThePeerLink(): void
    {
        $server = $this->protectedModePeerServer();
        $peer = $this->protectedModePeerLink($server, 'follower', NodeRole::Slave);
        $server->publishLeadership(1, true);
        $this->protectedModePeerFrames($peer);

        $stream = $peer[0]->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('test_collection', 'row', ['id' => 'row']), 'node-a');
        $order = new PeerPlaceAgentDTO('render', '9', new PlacementId('node-a', 1, 1));
        $stop = new PeerStopAgentDTO('render', '9', 1, 'stop', $order->placementId);
        $refused = new RtClaimRefusal('test_collection', [], 'render', '9', 'render:9', 'node-a', 'holder', 1);
        $rejoin = new PeerPlacementQueryDTO('rejoin', 1);
        $server->request('follower', $order, static function (): void {});
        $server->publishRtClaimRefusals('follower', [$refused]);
        $server->request('follower', $stop, static function (): void {});
        self::assertTrue($server->sendToNode('follower', $rejoin));

        $frames = $this->protectedModePeerFrames($peer);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, array_shift($frames));
        $change = new PeerTopicChangeDTO(PeerTopicName::RtClaimRefusals, 2, new RtClaimRefusalsChange([$refused]));
        self::assertEquals([$order, $change, $stop, $rejoin], $frames);
    }

    /** @param bool $replaceLink Whether the queued authority announcement transfers to a successor */
    #[DataProvider('authorityLinks')]
    public function testAStopForAnUnrelatedAgentFollowsTheQueuedAuthorityQuery(bool $replaceLink): void
    {
        $server = $this->protectedModePeerServer();
        $peer = $this->protectedModePeerLink($server, 'follower', NodeRole::Slave);
        $this->protectedModePeerFrames($peer);
        $stream = $peer[0]->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('test_collection', 'row',
            ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-a');
        $query = new PeerPlacementQueryDTO('authority', 8);
        self::assertTrue($server->sendToNode('follower', $query));
        self::assertSame([PeerRtSyncStreamDTO::class], array_map(
            static fn(PeerDTO $frame): string => $frame::class,
            $this->protectedModePeerFrames($peer),
        ));

        if ($replaceLink) {
            $peer = $this->protectedModePeerLink($server, 'follower', NodeRole::Slave);
            $this->protectedModePeerFrames($peer);
        }
        $stop = new PeerStopAgentDTO('per_node', null, 8, 'stop');
        $server->request('follower', $stop, static function (): void {});
        self::assertSame([], $this->protectedModePeerFrames($peer));
        $stream = $peer[0]->rtSyncStream();
        $stream->receive(RtSyncStreamFrame::ack($stream->streamId, 1, 0, RtSyncStreamStatus::Next));
        $frames = $this->protectedModePeerFrames($peer);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, array_shift($frames));
        self::assertEquals([$query, $stop], $frames);
    }

    /** The pending RT turn keeps the server draining even while the socket has no bytes. */
    public function testShutdownWaitsForTheLeavingChangeBehindAnRtWrite(): void
    {
        $server = $this->protectedModePeerServer();
        $peer = $this->protectedModePeerLink($server, 'follower', NodeRole::Slave);
        $this->protectedModePeerFrames($peer);
        $stream = $peer[0]->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('test_collection', 'row',
            ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-a');
        $this->protectedModePeerFrames($peer);
        $server->prepareShutdown();
        self::assertFalse($peer[0]->hasPendingWrite());
        self::assertFalse($server->isReadyToShutdown());
        $stream->receive(RtSyncStreamFrame::ack($stream->streamId, 1, 0, RtSyncStreamStatus::Next));
        self::assertFalse($server->isReadyToShutdown());
        $frames = $this->protectedModePeerFrames($peer);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, $frames[0]);
        self::assertEquals(PeerTestMembership::change(3, new MembershipLeaving(null)), $frames[1]);
        self::assertTrue($server->isReadyToShutdown());
    }

    /**
     * @param bool $snapshot Whether a snapshot or a change waits behind the RT write
     * @param bool $stopFirst Whether the Stop was issued before the topic frame
     */
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testTopicFramesAndStopsKeepTheirOrderBehindRtWrites(bool $snapshot, bool $stopFirst): void
    {
        $server = $this->protectedModePeerServer();
        $peer = $this->protectedModePeerLink($server, 'follower', NodeRole::Slave);
        $this->protectedModePeerFrames($peer);
        $stream = $peer[0]->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('test_collection', 'row',
            ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-a');
        $query = new PeerPlacementQueryDTO('authority', 8);
        $stop = new PeerStopAgentDTO('per_node', null, 8, 'stop');
        $claim = new MembershipLeadershipClaim(8, false);
        $release = $snapshot ? PeerTestMembership::snapshot(leadership: $claim) : PeerTestMembership::change(2, $claim);
        $ordered = $stopFirst ? [$query, $stop, $release] : [$release, $stop, $query];
        foreach ($ordered as $frame) {
            if ($frame instanceof PeerStopAgentDTO) {
                $server->request('follower', $frame, static function (): void {});
            } else {
                $server->sendToNode('follower', $frame);
            }
        }
        $frames = $this->protectedModePeerFrames($peer);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, array_shift($frames));
        self::assertSame([], $frames);

        $stream->receive(RtSyncStreamFrame::ack($stream->streamId, 1, 0, RtSyncStreamStatus::Next));
        $frames = $this->protectedModePeerFrames($peer);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, array_shift($frames));
        self::assertEquals($ordered, $frames);
    }

    /** @param bool $replaceLink Whether the writer changes while the request waits for the snapshot */
    #[TestWith([false], 'superseding request')]
    #[TestWith([true], 'replacement writer')]
    public function testFreezeSyncBehindAMembershipSnapshotKeepsItsOriginalRequestAndWriter(bool $replaceLink): void
    {
        $leadership = $this->createStub(Leadership::class);
        $leadership->method('leaderId')->willReturn('node-a');
        Hilos::$cluster->registerLeadership($leadership);
        $server = $this->protectedModePeerServer();
        $peer = $this->protectedModePeerLink($server, 'follower', NodeRole::Slave);
        $this->protectedModePeerFrames($peer);
        $stream = $peer[0]->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('test_collection', 'row',
            ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-a');
        $direct = new PeerProtectedModeSyncDTO('direct', ProtectedModeRuntime::PHASE_INACTIVE, null, null, false, [], [], 0, []);
        $server->sendProtectedModeSync('follower', $direct);
        $frames = $this->protectedModePeerFrames($peer);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, array_shift($frames));
        self::assertEquals([$direct], $frames);

        $snapshot = PeerTestMembership::snapshot(leadership: new MembershipLeadershipClaim(1, true));
        $server->sendToNode('follower', $snapshot);
        $server->sendProtectedModeSync('follower',
            new PeerProtectedModeSyncDTO('pending', ProtectedModeRuntime::PHASE_INACTIVE, null, null, false, [], [], 0, []));
        self::assertSame([], $this->protectedModePeerFrames($peer));
        $expected = [$snapshot];
        if ($replaceLink) {
            $peer = $this->protectedModePeerLink($server, 'follower', NodeRole::Slave);
            $this->protectedModePeerFrames($peer);
        } else {
            $next = new PeerProtectedModeSyncDTO('current', ProtectedModeRuntime::PHASE_INACTIVE, null, null, false, [], [], 0, []);
            $server->sendProtectedModeSync('follower', $next);
            $expected[] = $next;
        }
        $stream->receive(RtSyncStreamFrame::ack($stream->streamId, 1, 0, RtSyncStreamStatus::Next));
        $frames = $this->protectedModePeerFrames($peer);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, array_shift($frames));
        self::assertEquals($expected, $frames);
    }

    /** @param string $change Which part of the leader's runtime target changes while its request waits */
    #[TestWith(['phase'])]
    #[TestWith(['generation'])]
    #[TestWith(['unchanged'])]
    public function testWaitingFreezeSyncUsesThePublishedPhaseAndGeneration(string $change): void
    {
        $leadership = $this->createStub(Leadership::class);
        $leadership->method('leaderId')->willReturn('node-a');
        Hilos::$cluster->registerLeadership($leadership);
        $server = $this->protectedModePeerServer();
        $peer = $this->protectedModePeerLink($server, 'follower', NodeRole::Slave);
        $this->protectedModePeerFrames($peer);
        $stream = $peer[0]->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('test_collection', 'row',
            ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-a');
        $claim = PeerTestMembership::snapshot(leadership: new MembershipLeadershipClaim(1, true));
        $server->sendToNode('follower', $claim);

        $previousRuntime = Hilos::$rt;
        Hilos::$rt = new ProtectedModePeerFrameTestRtContext();
        RtTruthSourceRegistry::registerDaemon(ProtectedModeRuntime::RT_ITEM);
        try {
            Hilos::$rt->mountFeatureRuntime([]);
            $actions = Hilos::$rt->hilosProtectedModeRuntime->actions;
            $freeze = new ProtectedModeQuiesceData('restore', 'backup', null, 'node-a', null, 'first');
            $actions->enterActivating($freeze, null);
            $actions->enterActive();
            $sync = new PeerProtectedModeSyncDTO('pending', ProtectedModeRuntime::PHASE_ACTIVE,
                ProtectedModeRuntime::ENTRY_MODE_FREEZE, $freeze, true, [], [], 0, []);
            $server->sendProtectedModeSync('follower', $sync);
            $frames = $this->protectedModePeerFrames($peer);
            self::assertCount(1, $frames);
            self::assertInstanceOf(PeerRtSyncStreamDTO::class, $frames[0]);
            if ($change === 'phase') {
                $actions->enterVerifying();
            } elseif ($change === 'generation') {
                $actions->enterInactive();
                $actions->enterActivating($freeze->withFreezeId('next'), null);
                $actions->enterActive();
            }
            $stream->receive(RtSyncStreamFrame::ack($stream->streamId, 1, 0, RtSyncStreamStatus::Next));
            $frames = $this->protectedModePeerFrames($peer);
            self::assertInstanceOf(PeerRtSyncStreamDTO::class, array_shift($frames));
            self::assertEquals($change === 'unchanged' ? [$claim, $sync] : [$claim], $frames);
        } finally {
            RtTruthSourceRegistry::unregisterDaemon(ProtectedModeRuntime::RT_ITEM);
            Hilos::$rt = $previousRuntime;
        }
    }

    public function testRejoinRepeatsTheStopOnTheSuccessorAfterDonorEof(): void
    {
        $server = $this->protectedModePeerServer();
        $placement = new ClusterPlacement('node-a', $server, $this->createMock(PlacementExecutor::class));
        $old = $this->protectedModePeerLink($server, 'follower', NodeRole::Slave);
        $this->protectedModePeerFrames($old);
        $placement->onBecameLeader(1000.0, 8);
        foreach ($this->protectedModePeerFrames($old) as $frame) {
            if ($frame instanceof PeerPlacementQueryDTO) {
                $placement->onPlacementReport('follower', new PeerPlacementReportDTO([], queryId: $frame->queryId));
            }
        }
        $placement->tick(1000.0);
        $id = new PlacementId('node-a', 8, 1);
        $placement->registry()->put(new PlacementRecord('per_node', null, 'follower', PlacementState::Started, placementId: $id));
        $placement->stopAgentOnNode('per_node', null, 'follower');
        $placement->tick(1001.0);

        $successor = $this->protectedModePeerLink($server, 'follower', NodeRole::Slave);
        $this->protectedModePeerFrames($successor);
        // The old socket never writes its Stop.
        self::assertTrue(socket_shutdown($old[1], STREAM_SHUT_WR));
        $old[0]->read();
        $this->dropProtectedModePeer($server, $old[0]);
        $placement->onPeerHandshaked('follower');
        $frames = array_values(array_filter(
            $this->protectedModePeerFrames($successor),
            static fn(PeerDTO $frame): bool => $frame instanceof PeerStopAgentDTO || $frame instanceof PeerPlacementQueryDTO,
        ));
        self::assertCount(3, $frames);
        [$authority, $stop, $query] = $frames;
        self::assertInstanceOf(PeerPlacementQueryDTO::class, $authority);
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        self::assertEquals($id, $stop->placementId);
        self::assertInstanceOf(PeerPlacementQueryDTO::class, $query);
        $hostMesh = new FakePlacementMesh(['follower' => ['slots=10']], linked: ['node-a']);
        $executor = new FakePlacementExecutor(workerId: 5);
        $host = new ClusterPlacement('follower', $hostMesh, $executor);
        PlaceRequestFixture::receive($host, 'node-a', new PeerPlaceAgentDTO('per_node', null, $id));
        $host->discardLocalStart('per_node', $id);
        $hostMesh->sent = [];
        $host->onPlacementQuery('node-a', $authority);
        $placement->onPlacementReport('follower', $hostMesh->sent[0][1]);
        self::assertSame('follower', $placement->registry()->get('per_node')?->nodeId);

        $executor->holdStopped = $hostMesh->holdRtWritesAnswered = true;
        $host->onStopAgent('node-a', $stop, null);
        $host->onPlacementQuery('node-a', $query);
        $executor->releaseStopped();
        self::assertCount(1, $hostMesh->sent);
        $hostMesh->releaseRtWritesAnswered();
        self::assertEquals($stop->stoppedStatus(), $hostMesh->sent[1][1]);
        $host->tick(1017.0);
        self::assertEquals(new PeerPlacementReportDTO([], queryId: $query->queryId), $hostMesh->sent[2][1]);
        $placement->onPlacementReport('follower', $hostMesh->sent[2][1]);
        self::assertNull($placement->registry()->get('per_node')?->nodeId);
    }

    public function testDeferredPlacementQueriesKeepTheirIdsAcrossPeerLinkReplacement(): void
    {
        $server = $this->protectedModePeerServer(NodeRole::Slave);
        $executor = $this->createMock(PlacementExecutor::class);
        $finish = null;
        $executor->expects(self::once())->method('revokePlacement')->willReturnCallback(
            static function (string $type, ?string $index, Closure $stopped) use (&$finish): void {
                $finish = $stopped;
            },
        );
        $placement = new ClusterPlacement('node-a', $server, $executor);
        new ReflectionProperty($server, 'placement')->setValue($server, $placement);
        $loop = new EventLoop();
        $placement->attachEventLoop($loop);
        try {
            $old = $this->protectedModePeerLink($server, 'leader', NodeRole::Master);
            $this->protectedModePeerFrames($old);
            $warm = new PeerPlacementQueryDTO('warm', 8);
            socket_write($old[1], $this->peerSession->lines($old[0], $warm));
            $old[0]->read();
            self::assertEquals([new PeerPlacementReportDTO([], queryId: $warm->queryId)], $this->protectedModePeerFrames($old));

            $stop = new PeerStopAgentDTO('per_node', null, 8, 'stop');
            $first = new PeerPlacementQueryDTO('first', 8);
            $second = new PeerPlacementQueryDTO('second', 8);
            socket_write($old[1], $this->peerSession->lines($old[0], $stop, $first, $second));
            $old[0]->read();
            self::assertNotNull($finish);
            self::assertEquals([new PeerSessionAckDTO(4)], $this->protectedModePeerFrames($old));

            $finish();
            self::assertEquals([$stop->stoppedStatus()], $this->protectedModePeerFrames($old));
            $loop->tick();
            $placement->dispatchReady();
            self::assertEquals([new PeerPlacementReportDTO([], queryId: $first->queryId)], $this->protectedModePeerFrames($old));

            $successor = $this->protectedModePeerLink($server, 'leader', NodeRole::Master);
            $this->protectedModePeerFrames($successor);
            $loop->tick();
            $placement->dispatchReady();
            self::assertEquals([new PeerPlacementReportDTO([], queryId: $second->queryId)], $this->protectedModePeerFrames($successor));
        } finally {
            $placement->detachEventLoop();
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
            new MembershipPicture([], new MembershipLeadershipClaim(2, true), null));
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
        Hilos::$cluster->registry()->seedLocal(NodeIdentity::of('node-a', 'Local node', NodeRole::Slave, ['slots=10']), microtime(true));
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
            new MembershipPicture([], new MembershipLeadershipClaim(7, true), null));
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

        $stop = new PeerStopAgentDTO('render', '10', 8, 'after-query', $other);
        socket_write($peer[1], $this->peerSession->lines($peer[0], new PeerPlacementQueryDTO('takeover', 8), $current)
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

    /** @return iterable<string, array{NodeRole}> Every clustered process owns the native sync seam */
    public static function nativeSyncRoles(): iterable
    {
        yield 'master' => [NodeRole::Master];
        yield 'slave' => [NodeRole::Slave];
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

    #[DataProvider('syncFrames')]
    public function testSlaveSyncFramesRoundTripExactly(PeerDTO $frame): void
    {
        $restored = PeerDTO::fromWire($frame->toJson());
        $this->assertSame($frame::class, $restored::class);
        $this->assertSame($frame->toArray(), $restored->toArray());
        $wire = $frame->toArray();
        $this->assertArrayNotHasKey('acceptKey', $wire);
        $this->assertArrayNotHasKey('startedAt', $wire);
        if ($restored instanceof PeerProtectedModeSyncDTO && $restored->payload !== null) {
            $this->assertSame('generation', $restored->payload->freezeId);
            $this->assertSame(['pass'], $restored->passHashes);
            $this->assertSame(['admitted'], $restored->admittedSessionTokenHashes);
            $this->assertSame(2, $restored->circleNamedCount);
            $this->assertSame(['circle'], $restored->circleSessionTokenHashes);
        }
    }

    public static function syncFrames(): array
    {
        $cases = [];
        foreach (PeerProtectedModeSyncedDTO::PHASES as $phase) {
            $cases[] = [new PeerProtectedModeSyncedDTO('sync', $phase)];
            $inactive = $phase === ProtectedModeRuntime::PHASE_INACTIVE;
            $cases[] = [new PeerProtectedModeSyncDTO('sync', $phase,
                $inactive ? null : ProtectedModeRuntime::ENTRY_MODE_FREEZE,
                $inactive ? null : new ProtectedModeQuiesceData('restore', 'backup', null, 'slave', 'operator', 'generation'),
                !$inactive && $phase !== ProtectedModeRuntime::PHASE_ACTIVATING,
                $inactive ? [] : ['pass'], $inactive ? [] : ['admitted'], $inactive ? 0 : 2, $inactive ? [] : ['circle'])];
        }
        return $cases;
    }

    /**
     * @param string $phase Impossible direct-window phase
     * @param bool $closed Claimed confirmation state
     * @param bool $fromWire Whether to exercise the wire reader or constructor
     */
    #[DataProvider('impossibleDirectWindowSnapshots')]
    public function testDirectWindowRejectsImpossiblePhasesBeforeDispatch(string $phase, bool $closed, bool $fromWire): void
    {
        $previousRuntime = Hilos::$rt;
        Hilos::$rt = new ProtectedModePeerFrameTestRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        $server = $this->startSlavePeer();
        $port = $this->createMock(ProtectedModeCoordinator::class);
        $port->expects($this->never())->method('onSync');
        $server->registerProtectedMode($port);
        $leader = $this->protectedModePeerLink($server, 'leader', NodeRole::Master);
        socket_write($leader[1], $this->peerSession->lines($leader[0],
            PeerTestMembership::snapshot(leadership: new MembershipLeadershipClaim(1, true))));
        $leader[0]->read();
        $this->protectedModePeerFrames($leader);
        $before = Hilos::$rt->hilosProtectedModeRuntime->toArray();
        $payload = new ProtectedModeQuiesceData('manual_maintenance', 'index', null, 'leader', null, 'generation');
        $wire = json_encode([
            'type' => PeerProtectedModeSyncDTO::MESSAGE_TYPE, 'syncId' => 'bad-direct',
            'phase' => $phase, 'entryMode' => ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
            'payload' => $payload->toArray(), 'barrierClosed' => $closed, 'passHashes' => [],
            'admittedSessionTokenHashes' => [], 'circleNamedCount' => 0, 'circleSessionTokenHashes' => [],
        ], JSON_THROW_ON_ERROR);

        try {
            if ($fromWire) {
                PeerDTO::fromWire($wire);
            } else {
                new PeerProtectedModeSyncDTO('bad-direct', $phase, ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
                    $payload, $closed, [], [], 0, []);
            }
            $this->fail('An impossible direct window must be refused at the DTO boundary');
        } catch (PeerTransportException) {
            $line = PeerSessionWire::line(PeerSessionEnvelope::numbered(2, 0, $wire));
            socket_write($leader[1], $line . "\n");
            $leader[0]->read();
            $this->assertTrue($leader[0]->shouldClose(), 'The authenticated transport refuses the malformed snapshot before dispatch');
            $this->assertSame($before, Hilos::$rt->hilosProtectedModeRuntime->toArray());
            $this->assertSame([], $this->protectedModePeerFrames($leader));
        } finally {
            Hilos::$rt = $previousRuntime;
        }
    }

    /** @return iterable<string, array{string, bool, bool}> Impossible phases through both entry paths */
    public static function impossibleDirectWindowSnapshots(): iterable
    {
        foreach ([ProtectedModeRuntime::PHASE_ACTIVATING, ProtectedModeRuntime::PHASE_ACTIVE, ProtectedModeRuntime::PHASE_DEACTIVATING] as $phase) {
            foreach ([false, true] as $closed) {
                foreach ([false, true] as $fromWire) {
                    yield $phase . '-' . (int)$closed . '-' . (int)$fromWire => [$phase, $closed, $fromWire];
                }
            }
        }
    }

    /** @param bool $closed Whether the direct window's peer confirmations finished */
    #[DataProvider('directWindowConfirmationStates')]
    public function testDirectWindowVerifyingRoundTripsBeforeAndAfterConfirmations(bool $closed): void
    {
        $frame = new PeerProtectedModeSyncDTO('direct', ProtectedModeRuntime::PHASE_VERIFYING,
            ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
            new ProtectedModeQuiesceData('manual_maintenance', 'index', null, 'leader', null, 'generation'),
            $closed, ['pass'], ['admitted'], 2, ['circle']);
        $this->assertSame($frame->toArray(), PeerDTO::fromWire($frame->toJson())->toArray());
    }

    /** @return iterable<string, array{bool}> Both valid confirmation states */
    public static function directWindowConfirmationStates(): iterable
    {
        yield 'confirmations pending' => [false];
        yield 'confirmations closed' => [true];
    }

    #[DataProvider('malformedSlaveSyncFrames')]
    public function testMalformedSlaveSynchronizationIsATransportError(array $frame): void
    {
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode($frame, JSON_THROW_ON_ERROR));
    }

    public static function malformedSlaveSyncFrames(): array
    {
        $active = new PeerProtectedModeSyncDTO('sync', ProtectedModeRuntime::PHASE_ACTIVE, ProtectedModeRuntime::ENTRY_MODE_FREEZE,
            new ProtectedModeQuiesceData('restore', 'backup', null, 'slave', null, 'generation'), true, [], [], 0, [])->toArray();
        $cases = [];
        foreach (['syncId' => '', 'phase' => 'unknown', 'entryMode' => 'unknown', 'payload' => null,
            'barrierClosed' => 'yes', 'passHashes' => [''], 'admittedSessionTokenHashes' => ['key' => 'hash'],
            'circleNamedCount' => -1, 'circleSessionTokenHashes' => [3]] as $key => $value) {
            $cases[] = [array_replace($active, [$key => $value])];
        }
        $cases[] = [array_replace($active, ['payload' => ['operation' => 'restore', 'initiatorAgentType' => 'backup', 'freezeId' => null]])];
        $cases[] = [array_replace($active, ['phase' => ProtectedModeRuntime::PHASE_INACTIVE])];
        $cases[] = [array_replace($active, ['phase' => ProtectedModeRuntime::PHASE_ACTIVATING])];
        $cases[] = [array_replace($active, ['barrierClosed' => false])];
        $cases[] = [array_replace($active, ['phase' => ProtectedModeRuntime::PHASE_VERIFYING, 'barrierClosed' => false])];
        $cases[] = [['type' => PeerProtectedModeSyncedDTO::MESSAGE_TYPE, 'syncId' => 'sync', 'phase' => 'unknown']];
        $cases[] = [['type' => PeerProtectedModeSyncedDTO::MESSAGE_TYPE, 'syncId' => '', 'phase' => ProtectedModeRuntime::PHASE_ACTIVE]];
        return $cases;
    }

    public function testSyncDispatchRequiresASlaveAndItsCurrentLeaderOnTheInstalledAuthenticatedLink(): void
    {
        $server = $this->startSlavePeer();
        $leader = $this->protectedModePeerLink($server, 'leader', NodeRole::Master);
        $old = $this->protectedModePeerLink($server, 'old', NodeRole::Master);
        $slave = $this->protectedModePeerLink($server, 'slave', NodeRole::Slave);
        $candidate = $this->protectedModePeerLink($server, 'candidate', NodeRole::Master, hello: false);
        $held = $this->protectedModeHeldCandidate($server, 'held', NodeRole::Master);
        socket_write($leader[1], $this->peerSession->lines($leader[0],
            PeerTestMembership::snapshot(leadership: new MembershipLeadershipClaim(1, true))));
        $leader[0]->read();
        $port = $this->createMock(ProtectedModeCoordinator::class);
        $port->expects($this->once())->method('onSync')->with('leader', $this->isInstanceOf(PeerProtectedModeSyncDTO::class));
        $server->registerProtectedMode($port);
        $frame = new PeerProtectedModeSyncDTO('sync', ProtectedModeRuntime::PHASE_INACTIVE, null, null, false, [], [], 0, []);
        foreach ([$old, $slave, $leader] as [$link, $far]) {
            socket_write($far, $this->peerSession->lines($link, $frame));
            $link->read();
        }
        $server->onProtectedModeSyncReceived($candidate[0], $frame);
        $server->onProtectedModeSyncReceived($held[0], $frame);
        $this->assertTrue($server->isProtectedModeSyncCurrent('leader', 'sync'));
        $leader[0]->markShouldClose();
        $this->assertFalse($server->isProtectedModeSyncCurrent('leader', 'sync'));
        $server->onProtectedModeSyncReceived($leader[0], $frame);

        $masterServer = $this->protectedModePeerServer(NodeRole::Master);
        $remote = $this->protectedModePeerLink($masterServer, 'leader', NodeRole::Master);
        $masterPort = $this->createMock(ProtectedModeCoordinator::class);
        $masterPort->expects($this->never())->method('onSync');
        $masterServer->registerProtectedMode($masterPort);
        $masterServer->onProtectedModeSyncReceived($remote[0], $frame);
    }

    /** @return PeerServer Slave with the real membership and placement readers for freeze requests */
    private function startSlavePeer(): PeerServer
    {
        $server = $this->protectedModePeerServer(NodeRole::Slave);
        Hilos::$cluster->registerPlacementExecutor($this->createStub(PlacementExecutor::class));
        new ReflectionMethod($server, 'onStart')->invoke($server);
        return $server;
    }

    public function testSyncedDispatchRequiresCurrentLeadershipSlaveRequestAndTheExactActiveConnection(): void
    {
        $leaderId = 'node-a';
        $leadership = $this->createStub(Leadership::class);
        // A mutable leader variable lets the same request outlive a leadership change.
        $leadership->method('leaderId')->willReturnCallback(static function () use (&$leaderId): string { return $leaderId; });
        Hilos::$cluster->registerLeadership($leadership);
        $server = $this->protectedModePeerServer();
        $slave = $this->protectedModePeerLink($server, 'slave', NodeRole::Slave);
        $master = $this->protectedModePeerLink($server, 'master', NodeRole::Master);
        $port = $this->createMock(ProtectedModeCoordinator::class);
        $port->expects($this->once())->method('onSynced')->with('slave', $this->isInstanceOf(PeerProtectedModeSyncedDTO::class));
        $server->registerProtectedMode($port);
        $frame = new PeerProtectedModeSyncDTO('sync', ProtectedModeRuntime::PHASE_INACTIVE, null, null, false, [], [], 0, []);
        $server->sendProtectedModeSync('slave', $frame);
        $server->sendProtectedModeSync('master', $frame);
        $this->assertCount(1, array_filter($this->protectedModePeerFrames($slave),
            static fn(PeerDTO $item): bool => $item instanceof PeerProtectedModeSyncDTO));
        $this->assertSame([], array_values(array_filter($this->protectedModePeerFrames($master),
            static fn(PeerDTO $item): bool => $item instanceof PeerProtectedModeSyncDTO)));
        $ack = new PeerProtectedModeSyncedDTO('sync', ProtectedModeRuntime::PHASE_INACTIVE);
        $server->onProtectedModeSyncedReceived($master[0], $ack);
        $server->onProtectedModeSyncedReceived($slave[0], new PeerProtectedModeSyncedDTO('old', $ack->phase));
        $leaderId = 'other';
        $server->onProtectedModeSyncedReceived($slave[0], $ack);
        $leaderId = 'node-a';
        // A new authenticated stream for the same node still does not inherit the old request.
        $slave[0]->markShouldClose();
        $replacement = $this->protectedModePeerLink($server, 'slave', NodeRole::Slave);
        $server->onProtectedModeSyncedReceived($slave[0], $ack);
        $server->onProtectedModeSyncedReceived($replacement[0], $ack);
        $nextFrame = new PeerProtectedModeSyncDTO('new-sync', ProtectedModeRuntime::PHASE_INACTIVE, null, null, false, [], [], 0, []);
        $server->sendProtectedModeSync('slave', $nextFrame);
        $server->onProtectedModeSyncedReceived($replacement[0], $ack);
        socket_write($replacement[1], $this->peerSession->lines($replacement[0], new PeerProtectedModeSyncedDTO('new-sync', $ack->phase)));
        $replacement[0]->read();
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
        $this->assertSame(['node-a', 'master', 'unlinked'], $server->onlineMasterIds());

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

        $server->broadcastQuiesce($freeze);
        $server->broadcastSettled();
        $server->broadcastDbReHydrate(5);
        $server->broadcastVerify('backup', null);
        $server->broadcastPass('backup', null, 'pass-hash');
        $server->broadcastAdmit('pass-hash', 'session-hash');
        $server->broadcastCircle('backup', null, new VerifierCircleSnapshot(1, ['session-hash']));
        $server->broadcastLift();
        $server->broadcastWindow($freeze->withFreezeId('generation-b'));

        $expected = [
            PeerProtectedModeQuiesceDTO::MESSAGE_TYPE,
            PeerProtectedModeSettledDTO::MESSAGE_TYPE,
            PeerDbReHydrateDTO::MESSAGE_TYPE,
            PeerProtectedModeVerifyDTO::MESSAGE_TYPE,
            PeerProtectedModePassDTO::MESSAGE_TYPE,
            PeerProtectedModeAdmitDTO::MESSAGE_TYPE,
            PeerProtectedModeCircleDTO::MESSAGE_TYPE,
            PeerProtectedModeLiftDTO::MESSAGE_TYPE,
            PeerProtectedModeWindowDTO::MESSAGE_TYPE,
        ];
        foreach ([$master, $slave] as $pair) {
            $frames = $this->protectedModePeerFrames($pair);
            $this->assertSame($expected, array_map(static fn(PeerDTO $frame): string => $frame->getType(), $frames));
            $this->assertSame('generation-a', $frames[0]->data->freezeId);
            $this->assertSame('generation-b', $frames[8]->data->freezeId);
            $this->assertSame(5, $frames[2]->round);
            $this->assertSame(['session-hash'], $frames[6]->snapshot->sessionTokenHashes);
        }
    }

    public function testReadyRefusedAndQuiescedAreAddressedToASlave(): void
    {
        $server = $this->protectedModePeerServer();
        $master = $this->protectedModePeerLink($server, 'master', NodeRole::Master);
        $slave = $this->protectedModePeerLink($server, 'slave', NodeRole::Slave);
        $this->protectedModePeerFrames($master);
        $this->protectedModePeerFrames($slave);

        $server->sendReady('slave');
        $server->sendRefused('slave', 'The freeze is occupied.');
        $server->sendQuiesced('slave');

        $this->assertSame([], $this->protectedModePeerFrames($master));
        $frames = $this->protectedModePeerFrames($slave);
        $this->assertSame([
            PeerProtectedModeReadyDTO::MESSAGE_TYPE,
            PeerProtectedModeRefusedDTO::MESSAGE_TYPE,
            PeerProtectedModeQuiescedDTO::MESSAGE_TYPE,
        ], array_map(static fn(PeerDTO $frame): string => $frame->getType(), $frames));
        $this->assertSame('The freeze is occupied.', $frames[1]->reason);
    }

    public function testConsensusBroadcastStillReachesOnlyMasters(): void
    {
        $server = $this->protectedModePeerServer();
        $master = $this->protectedModePeerLink($server, 'master', NodeRole::Master);
        $slave = $this->protectedModePeerLink($server, 'slave', NodeRole::Slave);
        $this->protectedModePeerFrames($master);
        $this->protectedModePeerFrames($slave);

        $server->broadcastToMasters(new PeerProtectedModeReadyDTO());

        $frames = $this->protectedModePeerFrames($master);
        $this->assertCount(1, $frames);
        $this->assertInstanceOf(PeerProtectedModeReadyDTO::class, $frames[0]);
        $this->assertSame([], $this->protectedModePeerFrames($slave));
    }

    public function testDescriptorCopiesPreserveGenerationAndStandaloneAllowsNull(): void
    {
        $standalone = new ProtectedModeQuiesceData('restore', 'backup', null, null, null);
        $this->assertNull(ProtectedModeQuiesceData::fromArray($standalone->toArray())->freezeId);
        $cluster = $standalone->withFreezeId('generation-a');
        $this->assertSame('generation-a', $cluster->withInitiatorSessionTokenHash('operator')->freezeId);
        $this->assertSame('generation-a', ProtectedModeQuiesceData::fromArray($cluster->toArray())->freezeId);
        $this->assertSame('generation-b', $cluster->withFreezeId('generation-b')->freezeId);
        $this->assertSame('generation-a', $cluster->freezeId);
    }

    /**
     * @param class-string<PeerDTO> $frameClass Cluster descriptor envelope
     * @param array<string, mixed> $generation Missing or malformed generation field
     */
    #[DataProvider('invalidGenerations')]
    public function testClusterDescriptorsRejectMissingEmptyAndMistypedGenerations(string $frameClass, array $generation): void
    {
        $this->expectException(PeerTransportException::class);
        $frameClass::fromArray([
            PeerProtectedModeQuiesceDTO::FIELD_PAYLOAD => [
                ProtectedModeQuiesceData::operation => 'restore',
                ProtectedModeQuiesceData::initiatorAgentType => 'backup',
                ...$generation,
            ],
        ]);
    }

    /** @return iterable<string, array{class-string<PeerDTO>, array<string, mixed>}> Invalid cluster generations */
    public static function invalidGenerations(): iterable
    {
        foreach ([PeerProtectedModeQuiesceDTO::class, PeerProtectedModeWindowDTO::class] as $frameClass) {
            foreach ([
                'missing' => [],
                'null' => [ProtectedModeQuiesceData::freezeId => null],
                'empty' => [ProtectedModeQuiesceData::freezeId => ''],
                'blank' => [ProtectedModeQuiesceData::freezeId => '   '],
                'number' => [ProtectedModeQuiesceData::freezeId => 7],
            ] as $case => $generation) {
                yield $frameClass . ':' . $case => [$frameClass, $generation];
            }
        }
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
        ));

        $restored = PeerProtectedModeEnableDTO::fromJson($frame->toJson());

        $this->assertSame(PeerProtectedModeEnableDTO::MESSAGE_TYPE, $restored->getType());
        $this->assertSame('restore', $restored->data->operation);
        $this->assertSame('accept-9', $restored->data->initiatorAcceptKey);
        $this->assertSame('backup', $restored->data->initiatorAgentType);
        $this->assertSame(0, $restored->data->initiatorAgentIndex);
        $this->assertSame('node-a', $restored->data->initiatorNodeId);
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
        ));

        $restored = PeerProtectedModeEnableDTO::fromArray($frame->toArray());

        $this->assertNull($restored->data->initiatorAgentIndex);
    }

    public function testEnableFrameRejectsNonObjectPayload(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerProtectedModeEnableDTO::fromArray([
            PeerProtectedModeEnableDTO::FIELD_PAYLOAD => 'not-an-object',
        ]);
    }

    public function testReadyFrameRoundTripsAsEmptyPayload(): void
    {
        $frame = new PeerProtectedModeReadyDTO();

        $restored = PeerProtectedModeReadyDTO::fromJson($frame->toJson());

        $this->assertSame(PeerProtectedModeReadyDTO::MESSAGE_TYPE, $restored->getType());
        $this->assertSame([], $restored->data->toArray());
    }

    public function testInitiatorFramesRoundTripWithIdentityAndNullableIndex(): void
    {
        foreach ([0, null] as $index) {
            $frames = [
                new PeerProtectedModeDisableDTO('backup', $index),
                new PeerProtectedModeVerifyDTO('backup', $index),
                new PeerProtectedModeProgressDTO('backup', $index),
                new PeerProtectedModeRefreezeDTO('backup', $index),
                new PeerProtectedModePassDTO('backup', $index, 'pass-hash'),
                new PeerProtectedModeCircleDTO('backup', $index, new VerifierCircleSnapshot(1, ['session-hash'])),
            ];

            foreach ($frames as $frame) {
                $restored = PeerDTO::fromWire($frame->toJson());

                $this->assertSame($frame::class, $restored::class);
                $this->assertSame('backup', $restored->initiatorAgentType);
                $this->assertSame($index, $restored->initiatorAgentIndex);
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
        ));

        $parsed = PeerDTO::fromWire($frame->toJson());

        $this->assertInstanceOf(PeerProtectedModeEnableDTO::class, $parsed);
        $this->assertSame('restore', $parsed->data->operation);
        $this->assertSame(2, $parsed->data->initiatorAgentIndex);
        $this->assertSame('node-a', $parsed->data->initiatorNodeId);
    }

    public function testReadyFrameDispatchesThroughTheSharedWireParser(): void
    {
        $parsed = PeerDTO::fromWire(new PeerProtectedModeReadyDTO()->toJson());

        $this->assertInstanceOf(PeerProtectedModeReadyDTO::class, $parsed);
    }

    public function testDisableFrameDispatchesThroughTheSharedWireParser(): void
    {
        $parsed = PeerDTO::fromWire(new PeerProtectedModeDisableDTO('backup', 0)->toJson());

        $this->assertInstanceOf(PeerProtectedModeDisableDTO::class, $parsed);
    }

    public function testQuiesceFrameRoundTripsThroughTheWire(): void
    {
        $frame = new PeerProtectedModeQuiesceDTO(new ProtectedModeQuiesceData(
            operation: 'restore',
            initiatorAgentType: 'backup',
            initiatorAgentIndex: 3,
            initiatorNodeId: 'node-a',
            initiatorSessionTokenHash: 'operator-hash',
            freezeId: 'freeze-fixture',
        ));

        $restored = PeerProtectedModeQuiesceDTO::fromJson($frame->toJson());

        $this->assertSame(PeerProtectedModeQuiesceDTO::MESSAGE_TYPE, $restored->getType());
        $this->assertSame('restore', $restored->data->operation);
        $this->assertSame('backup', $restored->data->initiatorAgentType);
        $this->assertSame(3, $restored->data->initiatorAgentIndex);
        $this->assertSame('node-a', $restored->data->initiatorNodeId);
        $this->assertSame('operator-hash', $restored->data->initiatorSessionTokenHash);
        $this->assertSame('freeze-fixture', $restored->data->freezeId);
    }

    public function testQuiesceFrameKeepsNullAgentIndex(): void
    {
        $frame = new PeerProtectedModeQuiesceDTO(new ProtectedModeQuiesceData(
            operation: 'restore',
            initiatorAgentType: 'backup',
            initiatorAgentIndex: null,
            initiatorNodeId: 'node-a',
            initiatorSessionTokenHash: null,
            freezeId: 'freeze-fixture',
        ));

        $restored = PeerProtectedModeQuiesceDTO::fromArray($frame->toArray());

        $this->assertNull($restored->data->initiatorAgentIndex);
        $this->assertNull($restored->data->initiatorSessionTokenHash);
    }

    public function testWindowFrameRoundTripsThroughTheWire(): void
    {
        foreach ([3, null] as $index) {
            $frame = new PeerProtectedModeWindowDTO(new ProtectedModeQuiesceData(
                operation: 'manual_maintenance',
                initiatorAgentType: 'index',
                initiatorAgentIndex: $index,
                initiatorNodeId: 'node-a',
                initiatorSessionTokenHash: 'operator-hash',
                freezeId: 'freeze-fixture',
            ));

            $restored = PeerProtectedModeWindowDTO::fromJson($frame->toJson());

            $this->assertSame('peer_protected_mode_window', $restored->getType());
            $this->assertSame([
                PeerDTO::TYPE => 'peer_protected_mode_window',
                PeerProtectedModeWindowDTO::FIELD_PAYLOAD => $frame->data->toArray(),
            ], $restored->toArray());
            $this->assertSame('manual_maintenance', $restored->data->operation);
            $this->assertSame('index', $restored->data->initiatorAgentType);
            $this->assertSame($index, $restored->data->initiatorAgentIndex);
            $this->assertSame('node-a', $restored->data->initiatorNodeId);
            $this->assertSame('operator-hash', $restored->data->initiatorSessionTokenHash);
            $this->assertSame('freeze-fixture', $restored->data->freezeId);
        }
    }

    public function testWindowFrameKeepsANullOperatorSessionHash(): void
    {
        $frame = new PeerProtectedModeWindowDTO(new ProtectedModeQuiesceData(
            'manual_maintenance', 'index', null, 'node-a', null,
            freezeId: 'freeze-fixture',
        ));

        $restored = PeerProtectedModeWindowDTO::fromArray($frame->toArray());

        $this->assertNull($restored->data->initiatorSessionTokenHash);
    }

    public function testWindowFrameRejectsNonObjectPayload(): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('non-object payload');

        PeerProtectedModeWindowDTO::fromArray([
            PeerProtectedModeWindowDTO::FIELD_PAYLOAD => 'not-an-object',
        ]);
    }

    public function testWindowFrameRejectsMissingPayload(): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('window frame is malformed');

        PeerProtectedModeWindowDTO::fromArray([]);
    }

    public function testWindowFrameRejectsIncompletePayload(): void
    {
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('window frame is malformed');

        PeerProtectedModeWindowDTO::fromArray([
            PeerProtectedModeWindowDTO::FIELD_PAYLOAD => [ProtectedModeQuiesceData::operation => 'manual_maintenance'],
        ]);
    }

    public function testWindowFrameDispatchesThroughTheSharedWireParser(): void
    {
        $frame = new PeerProtectedModeWindowDTO(new ProtectedModeQuiesceData(
            'manual_maintenance', 'index', 1, 'node-a', 'operator-hash',
            freezeId: 'freeze-fixture',
        ));

        $parsed = PeerDTO::fromWire($frame->toJson());

        $this->assertInstanceOf(PeerProtectedModeWindowDTO::class, $parsed);
        $this->assertSame('manual_maintenance', $parsed->data->operation);
        $this->assertSame('index', $parsed->data->initiatorAgentType);
        $this->assertSame(1, $parsed->data->initiatorAgentIndex);
        $this->assertSame('node-a', $parsed->data->initiatorNodeId);
        $this->assertSame('operator-hash', $parsed->data->initiatorSessionTokenHash);
    }

    public function testAdmissionFrameRoundTripsAndDispatchesThroughTheWireParser(): void
    {
        $frame = new PeerProtectedModeAdmitDTO('pass-hash', 'session-hash');

        $restored = PeerDTO::fromWire($frame->toJson());

        $this->assertInstanceOf(PeerProtectedModeAdmitDTO::class, $restored);
        $this->assertSame('pass-hash', $restored->passHash);
        $this->assertSame('session-hash', $restored->sessionTokenHash);
    }

    public function testAdmissionFrameRejectsMissingOrEmptyHashes(): void
    {
        foreach ([
            [PeerProtectedModeAdmitDTO::TYPE => PeerProtectedModeAdmitDTO::MESSAGE_TYPE,
                PeerProtectedModeAdmitDTO::FIELD_PASS_HASH => 'pass-hash'],
            [PeerProtectedModeAdmitDTO::TYPE => PeerProtectedModeAdmitDTO::MESSAGE_TYPE,
                PeerProtectedModeAdmitDTO::FIELD_PASS_HASH => 'pass-hash',
                PeerProtectedModeAdmitDTO::FIELD_SESSION_TOKEN_HASH => ''],
        ] as $frame) {
            try {
                PeerProtectedModeAdmitDTO::fromArray($frame);
                $this->fail('Malformed admission frame was accepted.');
            } catch (PeerTransportException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testQuiesceFrameRejectsNonObjectPayload(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerProtectedModeQuiesceDTO::fromArray([
            PeerProtectedModeQuiesceDTO::FIELD_PAYLOAD => 'not-an-object',
        ]);
    }

    public function testQuiescedFrameRoundTripsAsEmptyPayload(): void
    {
        $restored = PeerProtectedModeQuiescedDTO::fromJson(new PeerProtectedModeQuiescedDTO()->toJson());

        $this->assertSame(PeerProtectedModeQuiescedDTO::MESSAGE_TYPE, $restored->getType());
    }

    public function testSettledFrameRoundTripsAsEmptyPayload(): void
    {
        $restored = PeerProtectedModeSettledDTO::fromJson(new PeerProtectedModeSettledDTO()->toJson());

        $this->assertSame(PeerProtectedModeSettledDTO::MESSAGE_TYPE, $restored->getType());
    }

    public function testLiftFrameRoundTripsAsEmptyPayload(): void
    {
        $restored = PeerProtectedModeLiftDTO::fromJson(new PeerProtectedModeLiftDTO()->toJson());

        $this->assertSame(PeerProtectedModeLiftDTO::MESSAGE_TYPE, $restored->getType());
    }

    public function testQuiesceFrameDispatchesThroughTheSharedWireParser(): void
    {
        $frame = new PeerProtectedModeQuiesceDTO(new ProtectedModeQuiesceData(
            operation: 'restore',
            initiatorAgentType: 'backup',
            initiatorAgentIndex: 1,
            initiatorNodeId: 'node-a',
            initiatorSessionTokenHash: null,
            freezeId: 'freeze-fixture',
        ));

        $parsed = PeerDTO::fromWire($frame->toJson());

        $this->assertInstanceOf(PeerProtectedModeQuiesceDTO::class, $parsed);
        $this->assertSame('restore', $parsed->data->operation);
        $this->assertSame(1, $parsed->data->initiatorAgentIndex);
        $this->assertSame('node-a', $parsed->data->initiatorNodeId);
    }

    public function testQuiescedFrameDispatchesThroughTheSharedWireParser(): void
    {
        $parsed = PeerDTO::fromWire(new PeerProtectedModeQuiescedDTO()->toJson());

        $this->assertInstanceOf(PeerProtectedModeQuiescedDTO::class, $parsed);
    }

    public function testSettledFrameDispatchesThroughTheSharedWireParser(): void
    {
        $parsed = PeerDTO::fromWire(new PeerProtectedModeSettledDTO()->toJson());

        $this->assertInstanceOf(PeerProtectedModeSettledDTO::class, $parsed);
    }

    public function testLiftFrameDispatchesThroughTheSharedWireParser(): void
    {
        $parsed = PeerDTO::fromWire(new PeerProtectedModeLiftDTO()->toJson());

        $this->assertInstanceOf(PeerProtectedModeLiftDTO::class, $parsed);
    }

    public function testCircleFrameRoundTripsThroughTheWire(): void
    {
        $frame = new PeerProtectedModeCircleDTO('backup', 0, new VerifierCircleSnapshot(3, ['hash-a', 'hash-b']));

        $restored = PeerProtectedModeCircleDTO::fromJson($frame->toJson());

        $this->assertSame(PeerProtectedModeCircleDTO::MESSAGE_TYPE, $restored->getType());
        $this->assertSame(3, $restored->snapshot->namedCount);
        $this->assertSame(['hash-a', 'hash-b'], $restored->snapshot->sessionTokenHashes);
    }

    public function testCircleFrameDispatchesThroughTheSharedWireParser(): void
    {
        // Named but nobody online: the count alone still travels, so a node can tell "nobody was
        // named" from "nobody named was online".
        $frame = new PeerProtectedModeCircleDTO('backup', null, new VerifierCircleSnapshot(1, []));

        $parsed = PeerDTO::fromWire($frame->toJson());

        $this->assertInstanceOf(PeerProtectedModeCircleDTO::class, $parsed);
        $this->assertSame(1, $parsed->snapshot->namedCount);
        $this->assertSame([], $parsed->snapshot->sessionTokenHashes);
    }

    public function testCircleFrameRejectsANonIntegerCount(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerProtectedModeCircleDTO::fromArray([
            PeerProtectedModeCircleDTO::FIELD_INITIATOR_AGENT_TYPE => 'backup',
            PeerProtectedModeCircleDTO::FIELD_INITIATOR_AGENT_INDEX => null,
            PeerProtectedModeCircleDTO::FIELD_NAMED_COUNT => '1',
            PeerProtectedModeCircleDTO::FIELD_SESSION_TOKEN_HASHES => [],
        ]);
    }

    public function testCircleFrameRejectsAHashListThatIsNotAList(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerProtectedModeCircleDTO::fromArray([
            PeerProtectedModeCircleDTO::FIELD_INITIATOR_AGENT_TYPE => 'backup',
            PeerProtectedModeCircleDTO::FIELD_INITIATOR_AGENT_INDEX => null,
            PeerProtectedModeCircleDTO::FIELD_NAMED_COUNT => 1,
            PeerProtectedModeCircleDTO::FIELD_SESSION_TOKEN_HASHES => 'hash-a',
        ]);
    }

    public function testCircleFrameRefusesTheWholeListOverOneMalformedHash(): void
    {
        // Thinning the list would lock out a person the photograph named.
        $this->expectException(PeerTransportException::class);

        PeerProtectedModeCircleDTO::fromArray([
            PeerProtectedModeCircleDTO::FIELD_INITIATOR_AGENT_TYPE => 'backup',
            PeerProtectedModeCircleDTO::FIELD_INITIATOR_AGENT_INDEX => null,
            PeerProtectedModeCircleDTO::FIELD_NAMED_COUNT => 2,
            PeerProtectedModeCircleDTO::FIELD_SESSION_TOKEN_HASHES => ['hash-a', 7],
        ]);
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
