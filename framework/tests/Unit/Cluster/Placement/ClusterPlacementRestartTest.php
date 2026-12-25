<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Cluster\Peer\Topic\HostedAgentFailure;
use Hilos\Cluster\Peer\Topic\HostedAgentFailureKey;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use Closure;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequests;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementDuty;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Cluster\Placement\PlacementObserver;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementRestartSink;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Cluster\PlacementVerdictSink;
use Hilos\Hilos;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Tests\Fixtures\TimerRegistrationFixture;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use Hilos\Core\EventLoop\EventLoop;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

/** POLICY restart placement waits for the old host's stop before launching elsewhere. */
final class ClusterPlacementRestartTest extends TestCase
{
    private const string HOST = 'z-host';
    private const string TARGET = 'a-target';
    private const string SLOTS = 'slots=10';

    public function testRestartKeepsOldRecordUntilStoppedThenReportsTheNewHost(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        self::assertSame(self::TARGET, $placement->bestNodeFor('chat', '7'));
        self::assertSame(self::HOST, $placement->registry()->get('chat:7')?->nodeId);

        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        self::assertSame(self::HOST, $placement->registry()->get('chat:7')?->nodeId);
        self::assertInstanceOf(PeerStopAgentDTO::class, $mesh->sent[0][1]);
        self::assertSame([], $sink->placed);

        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        self::assertSame(self::TARGET, $placement->registry()->get('chat:7')?->nodeId);
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $mesh->sent[1][1]);
        self::assertSame([], $sink->placed);

        $order = $mesh->sent[1][1]->placementId;
        $placement->onAgentStatus(self::TARGET, PeerAgentStatusDTO::started('chat', '7', 3, $order, $order->term));
        self::assertSame(PlacementState::Started, $placement->registry()->get('chat:7')?->state);
        self::assertSame([], $sink->placed);
        self::assertSame([], $sink->notPlaced);

        $oldOrder = new PlacementId($order->leaderNodeId, $order->term - 1, $order->sequence);
        $placement->onAgentStatus(self::TARGET, PeerAgentStatusDTO::started('chat', '7', 3, $oldOrder, $order->term, workerStarted: true));
        $ready = PeerAgentStatusDTO::started('chat', '7', 3, $order, $order->term, workerStarted: true);
        $placement->onAgentStatus(self::HOST, $ready);
        self::assertSame([], $sink->placed);

        $placement->onAgentStatus(self::TARGET, $ready);
        $placement->onAgentStatus(self::TARGET, $ready);
        self::assertSame([['chat', '7', self::TARGET]], $sink->placed);
        self::assertSame([], $sink->notPlaced);
    }

    public function testTargetThatLosesItsCapabilityFallsBackToTheBestRemainingNode(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        unset($mesh->capabilities[self::TARGET]);

        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));

        self::assertSame(self::HOST, $placement->registry()->get('chat:7')?->nodeId);
        self::assertSame(self::HOST, $mesh->sent[1][0]);
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $mesh->sent[1][1]);
        $order = $mesh->sent[1][1]->placementId;
        $placement->onAgentStatus(self::HOST, PeerAgentStatusDTO::started('chat', '7', 4, $order, $order->term, workerStarted: true));
        self::assertSame([['chat', '7', self::HOST]], $sink->placed);
    }

    public function testNoRemainingNodeReportsARefusalAfterStop(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        $mesh->capabilities = [];

        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));

        self::assertSame(PlacementState::Unplaced, $placement->registry()->get('chat:7')?->state);
        self::assertNull($placement->registry()->get('chat:7')?->nodeId);
        self::assertSame([['chat', '7', 'no capable node is available']], $sink->notPlaced);
    }

    public function testNewHostFailureReportsTheReason(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $mesh->sent[1][1]);
        $order = $mesh->sent[1][1]->placementId;
        $placement->onAgentStatus(self::TARGET, PeerAgentStatusDTO::started('chat', '7', 3, $order, $order->term));
        $failed = PeerAgentStatusDTO::failed('chat', '7', 'start refused', placementId: $order, authorityTerm: $order->term);
        $placement->onAgentStatus(self::TARGET, $failed);
        $placement->onAgentStatus(self::TARGET, $failed);

        self::assertSame([], $sink->placed);
        self::assertSame([['chat', '7', 'start refused']], $sink->notPlaced);
    }

    public function testLocalTargetWaitsForTheWorkerStartFact(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $mesh->capabilities['leader'] = [self::SLOTS];
        $placement->restartElsewhere('chat', '7', self::HOST, 'leader');

        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        self::assertSame([], $sink->placed);
        self::assertSame(PlacementState::Started, $placement->registry()->get('chat:7')?->state);

        $placement->noteAgentStarted('chat', '7', placementId: $placement->localPlacementId('chat:7'));
        self::assertSame([['chat', '7', 'leader']], $sink->placed);
    }

    public function testReplacementWorkerLossWaitsForTheLocalWrites(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $mesh->capabilities['leader'] = [self::SLOTS];
        $placement->restartElsewhere('chat', '7', self::HOST, 'leader');
        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        $order = $placement->localPlacementId('chat:7');
        self::assertNotNull($order);

        $afterWrites = null;
        $placement->noteAgentStopped('chat', '7', static function (Closure $settled) use (&$afterWrites): void {
            $afterWrites = $settled;
        });
        self::assertSame('leader', $placement->registry()->get('chat:7')?->nodeId);
        self::assertSame([], $sink->notPlaced);
        self::assertNotNull($afterWrites);
        $afterWrites();

        self::assertFalse($placement->registry()->get('chat:7')?->state->hostsAgent() ?? false);
        self::assertSame([['chat', '7', 'its worker was lost']], $sink->notPlaced);
        $placement->noteAgentStarted('chat', '7', placementId: $order);
        $afterWrites();
        self::assertSame([], $sink->placed);
        self::assertCount(1, $sink->notPlaced);
    }

    public function testReplacementStopIsDistinctFromTheOldStopAcknowledgement(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $oldOrder = new PlacementId('leader', 1, 1);
        $placement->registry()->put(new PlacementRecord('chat', '7', self::HOST, PlacementState::Started, placementId: $oldOrder));
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        $stop = $mesh->sent[0][1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        $oldStopped = PeerAgentStatusDTO::stopped('chat', '7', $oldOrder, $stop->authorityTerm, $stop->stopId);
        $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $oldStopped));
        $place = $mesh->sent[1][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $place);
        $order = $place->placementId;
        $targetLost = PeerAgentStatusDTO::stopped('chat', '7', $order, $order->term);
        $mesh->receivePlacementRequest($placement, 'reader', new PeerPlacementRequestDTO('chat', '7', $order->term));
        self::assertSame([], $mesh->outcomes);
        $placement->onAgentStatus(self::HOST, $targetLost);
        $placement->onAgentStatus(self::HOST, $oldStopped);
        $placement->onAgentStatus(self::TARGET, PeerAgentStatusDTO::stopped('chat', '7', $order, $order->term, $stop->stopId));
        self::assertSame([], $sink->notPlaced);

        $placement->onAgentStatus(self::TARGET, $targetLost);
        self::assertCount(1, $mesh->outcomes);
        self::assertSame(DeliveryOutcome::Done, $mesh->outcomes[0][1]->outcome);
        self::assertSame(PlacementState::Failed, $mesh->outcomes[0][1]->reply->state);
        self::assertSame('its worker was lost', $mesh->outcomes[0][1]->reply->reason);
        self::assertSame([['chat', '7', 'its worker was lost']], $sink->notPlaced);
        self::assertFalse($placement->registry()->get('chat:7')?->state->hostsAgent() ?? false);

        $placement->placeAgentOnNode('chat', '7', self::TARGET);
        $new = $placement->registry()->get('chat:7')?->placementId;
        self::assertNotNull($new);
        self::assertFalse($order->equals($new));
        $placement->onAgentStatus(self::TARGET, $targetLost);
        $placement->onAgentStatus(self::TARGET, PeerAgentStatusDTO::started('chat', '7', 3, $order, $order->term, workerStarted: true));
        $placement->onAgentStatus(self::TARGET, PeerAgentStatusDTO::failed('chat', '7', 'late', placementId: $order, authorityTerm: $order->term));
        self::assertSame($new, $placement->registry()->get('chat:7')?->placementId);
        self::assertSame([], $sink->placed);
        self::assertCount(1, $sink->notPlaced);
    }

    public function testRejoinWithPendingOrderKeepsTheRestartOpenUntilWorkerProof(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        $order = $placement->registry()->get('chat:7')?->placementId;
        self::assertNotNull($order);
        PlacementTopicsFixture::forPlacement($placement)->reconnect(self::TARGET);
        $proof = new PeerPlacedAgentEntry('chat', '7', $order, PlacementState::Started, workerStarted: true);
        FakePlacementMesh::hosted($placement, self::HOST, new HostedAgentsPicture([$proof], null));
        FakePlacementMesh::hosted($placement, self::TARGET, new HostedAgentsPicture([], null));
        $pending = new PeerPlacedAgentEntry('chat', '7', $order, PlacementState::Placing);
        FakePlacementMesh::hosted($placement, self::TARGET, new HostedAgentsPicture([$pending], null));
        $placement->tick(1001.0);
        self::assertSame([], $sink->placed);
        self::assertSame([], $sink->notPlaced);
        self::assertSame(PlacementState::Placing, $placement->registry()->get('chat:7')?->state);

        PlacementTopicsFixture::forPlacement($placement)->reconnect(self::TARGET);
        $withoutWorker = new PeerPlacedAgentEntry('chat', '7', $order, PlacementState::Started);
        FakePlacementMesh::hosted($placement, self::TARGET, new HostedAgentsPicture([$withoutWorker], null));
        $placement->tick(1002.0);
        self::assertSame(PlacementState::Started, $placement->registry()->get('chat:7')?->state);
        self::assertSame([], $sink->placed);
        self::assertSame([], $sink->notPlaced);

        PlacementTopicsFixture::forPlacement($placement)->reconnect(self::TARGET);
        $report = new HostedAgentsPicture([$proof], null);
        FakePlacementMesh::hosted($placement, self::TARGET, $report);
        FakePlacementMesh::hosted($placement, self::TARGET, $report);
        $placement->tick(1003.0);
        self::assertSame([['chat', '7', self::TARGET]], $sink->placed);
        self::assertSame([], $sink->notPlaced);
    }

    public function testExactWorkerProofOnRejoinFinishesTheRestart(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        $order = $placement->registry()->get('chat:7')?->placementId;
        self::assertNotNull($order);
        $this->endReplacementSession($placement, $mesh);
        $mesh->silent = [];
        $placement->noteNodeOnline(self::TARGET, 1000.1);
        PlacementTopicsFixture::forPlacement($placement)->reconnect(self::TARGET);
        $report = new HostedAgentsPicture([
            new PeerPlacedAgentEntry('chat', '7', $order, PlacementState::Started, workerStarted: true),
        ], null);

        FakePlacementMesh::hosted($placement, self::TARGET, $report);
        FakePlacementMesh::hosted($placement, self::TARGET, $report);
        self::assertSame([['chat', '7', self::TARGET]], $sink->placed);
        self::assertSame([], $sink->notPlaced);
    }

    #[TestWith(['status'])]
    #[TestWith(['reply'])]
    #[TestWith(['queued reply'])]
    #[TestWith(['before leave'])]
    public function testOnlyWorkerProofProcessedBeforeDepartureCanFinishWithoutRejoin(string $path): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        $place = $mesh->sent[1][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $place);
        $proof = PeerAgentStatusDTO::started('chat', '7', 3, $place->placementId, $place->placementId->term, workerStarted: true);
        $outcome = new PeerRequestOutcome(DeliveryOutcome::Done, reply: $proof);
        $requests = new PeerRequests();
        if ($path === 'queued reply') {
            $identity = NodeIdentity::of('leader', 'Leader', NodeRole::Master, []);
            $server = new PeerServer('127.0.0.1', 0, $identity, [], PeerTestTls::unread(), PeerTestMarkers::shared());
            $session = new PeerNodeSession($server, self::TARGET, 'current', 'start', static function (): void {});
            $pending = $requests->open($session, static fn (PeerRequestOutcome $reply) => $mesh->completeRequest($place, $reply));
            $requests->settle($session, $pending->id, $outcome);
        }
        if ($path === 'before leave') {
            $placement->onAgentStatus(self::TARGET, $proof);
        }
        $mesh->silent = [self::TARGET];
        $placement->noteNodeOffline(self::TARGET, 1000.0);
        match ($path) {
            'reply' => $mesh->completeRequest($place, $outcome),
            'queued reply' => $requests->advance(),
            default => $placement->onAgentStatus(self::TARGET, $proof),
        };
        $placed = $path === 'before leave' ? [['chat', '7', self::TARGET]] : [];
        self::assertSame($placed, $sink->placed);
        self::assertSame([], $sink->notPlaced);
        self::assertSame($placed !== [], $placement->registry()->get('chat:7')?->workerStarted);

        unset($mesh->capabilities[self::TARGET]);
        $placement->tick(1001.0);
        self::assertSame($placed, $sink->placed);
        self::assertSame($placed === [] ? [['chat', '7', 'node ' . self::TARGET . ' went silent during the restart']] : [], $sink->notPlaced);
    }

    #[TestWith([true, true])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function testRejoiningWorkerProofWaitsForTheReportOfItsExactOrder(bool $earlyProof, bool $reported): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        $place = $mesh->sent[1][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $place);
        $order = $place->placementId;
        $proof = PeerAgentStatusDTO::started('chat', '7', 3, $order, $order->term, workerStarted: true);
        $topics = PlacementTopicsFixture::forPlacement($placement);
        $previous = $topics->delivery(self::TARGET, PeerTopicName::HostedAgents);
        $placement->noteNodeOffline(self::TARGET, 1000.0);
        $placement->noteNodeOnline(self::TARGET, 1000.1);
        $topics->reconnect(self::TARGET);
        if ($earlyProof) {
            $placement->onAgentStatus(self::TARGET, $proof);
        }
        $liveOrder = new PeerPlacedAgentEntry('chat', '7', $order, PlacementState::Placing);
        $previous->receive(new PeerTopicSnapshotDTO(
            PeerTopicName::HostedAgents, $previous->copyVersion() + 1, new HostedAgentsPicture([$liveOrder], null),
        ));
        self::assertSame([], $sink->placed);
        self::assertSame([], $sink->notPlaced);

        $report = new HostedAgentsPicture($reported ? [$liveOrder] : [], null);
        FakePlacementMesh::hosted($placement, self::TARGET, $report);
        FakePlacementMesh::hosted($placement, self::TARGET, $report);
        // Even when the report left the exact Placing record intact, the old reply is retired.
        $mesh->completeRequest($place, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $proof));
        self::assertSame($earlyProof && $reported ? [['chat', '7', self::TARGET]] : [], $sink->placed);
        self::assertSame($reported ? [] : [['chat', '7', 'its worker was lost']], $sink->notPlaced);
        $placement->onAgentStatus(self::TARGET, $proof);
        $placement->onAgentStatus(self::TARGET, $proof);
        self::assertSame($reported ? [['chat', '7', self::TARGET]] : [], $sink->placed);
        self::assertSame($reported ? [] : [['chat', '7', 'its worker was lost']], $sink->notPlaced);
    }

    public function testLeadershipLossRetiresAParkedReplacementProof(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        $place = $mesh->sent[1][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $place);
        $order = $place->placementId;
        $proof = PeerAgentStatusDTO::started('chat', '7', 3, $order, $order->term, workerStarted: true);
        $placement->noteNodeOffline(self::TARGET, 1000.0);
        PlacementTopicsFixture::forPlacement($placement)->reconnect(self::TARGET);
        $placement->noteNodeOnline(self::TARGET, 1000.1);
        $placement->onAgentStatus(self::TARGET, $proof);
        self::assertSame([], $sink->placed);

        $placement->onLostLeadership();
        $placement->onBecameLeader(1001.0, term: 2);
        FakePlacementMesh::hosted($placement, self::TARGET, new HostedAgentsPicture([
            new PeerPlacedAgentEntry('chat', '7', $order, PlacementState::Started, workerStarted: true),
        ], null));
        $mesh->completeRequest($place, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $proof));
        self::assertSame([], $sink->placed);
        self::assertSame([], $sink->notPlaced);
    }

    public function testSynchronousSendExceptionUsesTheLatestRollbackFact(): void
    {
        [$placement, $mesh] = $this->fixture();
        $placement->placeAgentOnNode('chat', '8', self::TARGET);
        $first = $mesh->sent[0][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $first);
        $proof = PeerAgentStatusDTO::started('chat', '8', 3, $first->placementId, 1, workerStarted: true);
        $placement->onAgentStatus(self::TARGET, $proof);
        $sendFailure = new RuntimeException('Request could not be submitted');
        $mesh->onDelivered = static function (string $node, PeerDTO $frame) use ($placement, $first, $sendFailure): void {
            if ($frame instanceof PeerPlaceAgentDTO) {
                $placement->onAgentStatus($node, PeerAgentStatusDTO::stopped('chat', '8', $first->placementId, 1));
                self::assertSame($frame->placementId, $placement->registry()->get('chat:8')?->placementId);
                throw $sendFailure;
            }
        };
        $capacity = $placement->registry()->capacityReleaseRevision();
        try {
            $placement->placeAgentOnNode('chat', '8', self::TARGET);
            self::fail('The named placement must propagate the original port exception');
        } catch (RuntimeException $failure) {
            self::assertSame($sendFailure, $failure);
        }
        $second = $mesh->sent[1][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $second);
        $mesh->completeRequest($second, new PeerRequestOutcome(DeliveryOutcome::Expired));
        $failed = $placement->registry()->get('chat:8');
        self::assertSame(PlacementState::Failed, $failed?->state);
        self::assertSame($second->placementId, $failed->placementId);
        self::assertSame($sendFailure->getMessage(), $failed->reason);
        self::assertSame($capacity + 1, $placement->registry()->capacityReleaseRevision());
    }

    public function testOnlyARejoinQueryAfterTheReplacementOrderCanAttestItsAbsence(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $topics = PlacementTopicsFixture::forPlacement($placement);
        $topics->reconnect(self::TARGET);
        $topics->hosted(self::TARGET, new HostedAgentsPicture([], null));
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        $order = $placement->registry()->get('chat:7')?->placementId;
        self::assertNotNull($order);
        $placement->onAgentStatus(self::TARGET, PeerAgentStatusDTO::started('chat', '7', 3, $order, $order->term));

        FakePlacementMesh::hosted($placement, self::TARGET, new HostedAgentsPicture([], null));
        self::assertSame($order, $placement->registry()->get('chat:7')?->placementId);
        self::assertSame([], $sink->notPlaced);

        $placement->noteNodeOffline(self::TARGET, 1000.0);
        $placement->noteNodeOnline(self::TARGET, 1000.1);
        $topics->reconnect(self::TARGET);
        $report = new HostedAgentsPicture([], null);
        FakePlacementMesh::hosted($placement, self::TARGET, $report);
        FakePlacementMesh::hosted($placement, self::TARGET, $report);
        self::assertSame([['chat', '7', 'its worker was lost']], $sink->notPlaced);
        self::assertSame([], $sink->placed);
        self::assertNotSame($order, $placement->registry()->get('chat:7')?->placementId);
    }

    public function testExactAbsenceOnRejoinFinishesTheRestartBeforeOrdinaryReplacement(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        $order = $placement->registry()->get('chat:7')?->placementId;
        self::assertNotNull($order);
        $this->endReplacementSession($placement, $mesh);
        $mesh->silent = [];
        $placement->noteNodeOnline(self::TARGET, 1000.1);
        PlacementTopicsFixture::forPlacement($placement)->reconnect(self::TARGET);
        self::assertSame([], $sink->notPlaced);

        FakePlacementMesh::hosted($placement, self::TARGET, new HostedAgentsPicture([], null));
        self::assertSame([['chat', '7', 'its worker was lost']], $sink->notPlaced);
        $record = $placement->registry()->get('chat:7');
        self::assertNotNull($record?->placementId);
        self::assertFalse($order->equals($record->placementId));
        $placement->onAgentStatus($record->nodeId, PeerAgentStatusDTO::started(
            'chat', '7', 3, $record->placementId, $record->placementId->term, workerStarted: true,
        ));
        self::assertSame([], $sink->placed);
        self::assertCount(1, $sink->notPlaced);
    }

    public function testLostReplacementIsResolvedOnceWhenItsTargetDoesNotReturn(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        unset($mesh->capabilities[self::TARGET]);
        $this->endReplacementSession($placement, $mesh);
        $replacement = $placement->registry()->get('chat:7');

        $placement->tick(1000.9);
        self::assertSame($replacement, $placement->registry()->get('chat:7'));
        self::assertCount(2, $mesh->sent);
        self::assertSame([], $sink->notPlaced);

        $placement->tick(1001.0);
        [$nodeId, $place] = $mesh->sent[2];
        self::assertSame(self::HOST, $nodeId);
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $place);
        self::assertTrue($replacement->placementId->precedes($place->placementId));
        $proof = PeerAgentStatusDTO::started('chat', '7', 3, $place->placementId, 1, workerStarted: true);
        $mesh->completeRequest($place, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $proof));
        $placement->tick(1002.0);
        self::assertTrue($placement->registry()->get('chat:7')?->workerStarted);
        self::assertSame([], $sink->placed);
        self::assertSame([['chat', '7', 'node ' . self::TARGET . ' went silent during the restart']], $sink->notPlaced);
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function testAFreshDepartureOwnsItsOwnGrace(bool $sameTime, bool $hasCandidate): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        $stop = $mesh->sent[0][1];
        $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus()));
        $this->endReplacementSession($placement, $mesh);
        $lost = $placement->registry()->get('chat:7');
        unset($mesh->capabilities[self::TARGET]);
        if (!$hasCandidate) {
            unset($mesh->capabilities[self::HOST]);
        }
        $leftAt = $sameTime ? 1000.0 : 1001.0;
        $sink->afterRefusal = static function () use ($placement, $leftAt): void {
            $placement->noteNodeOnline(self::TARGET, $leftAt);
            $placement->noteNodeOffline(self::TARGET, $leftAt);
        };

        $loop = new EventLoop();
        try {
            $clock = new ReflectionProperty($placement, 'tickNow');
            $clock->setValue($placement, 1001.0);
            $placement->attachEventLoop($loop);
            $loop->tick();
            $placement->dispatchReady();
            self::assertSame($lost, $placement->registry()->get('chat:7'));
            self::assertCount(2, $mesh->sent);
            self::assertCount(1, $sink->notPlaced);
            if (!$sameTime) {
                $clock->setValue($placement, 1001.9);
                $loop->tick();
                $placement->dispatchReady();
                self::assertSame($lost, $placement->registry()->get('chat:7'));
            }

            $clock->setValue($placement, $leftAt + 1.0);
            $loop->tick();
            $placement->dispatchReady();
            $current = $placement->registry()->get('chat:7');
            self::assertSame($hasCandidate ? PlacementState::Placing : PlacementState::Unplaced, $current?->state);
            self::assertCount($hasCandidate ? 3 : 2, $mesh->sent);
            $placement->dispatchReady();
            self::assertSame($current, $placement->registry()->get('chat:7'));
            self::assertCount(1, $sink->notPlaced);
        } finally {
            $placement->detachEventLoop();
            $loop->close();
        }
    }

    #[TestWith(['release'])]
    #[TestWith(['started'])]
    #[TestWith(['wake'])]
    public function testTheLocalAdmissionAnswersOnTheNewBindingBeforeWorkerProof(string $port): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $mesh->capabilities['leader'] = [self::SLOTS];
        $placement->registry()->put(new PlacementRecord('chat', '7', self::HOST, PlacementState::Placing,
            placementId: new PlacementId('leader', 1, 1)));
        $placement->requirePlacement('chat', '7');
        $mesh->receivePlacementRequest($placement, 'observer', new PeerPlacementRequestDTO('chat', '7', 1));
        $placement->restartElsewhere('chat', '7', self::HOST, 'leader');
        $placement->noteNodeOffline(self::HOST, 1000.0);
        unset($mesh->capabilities[self::HOST]);
        $loop = new EventLoop();
        $next = new EventLoop();
        $starts = 0;
        $placement->setHoldWake(static function (?string $id) use ($placement, $next, $port, &$starts): void {
            if ($id !== 'chat:7') {
                return;
            }
            $record = $placement->registry()->get($id);
            if ($record?->state === PlacementState::Started) {
                ++$starts;
            }
            if (($port === 'release' && $record === null) || ($port === 'started' && $starts === 1) || ($port === 'wake' && $starts === 2)) {
                $placement->setHoldWake(null);
                $placement->attachEventLoop($next);
            }
        });
        try {
            new ReflectionProperty($placement, 'tickNow')->setValue($placement, 1001.0);
            $placement->attachEventLoop($loop);
            $loop->tick();
            $placement->dispatchReady();
            $record = $placement->registry()->get('chat:7');
            self::assertSame(PlacementState::Started, $record?->state);
            self::assertFalse($record->workerStarted);
            self::assertEquals([['observer', new PeerRequestOutcome(DeliveryOutcome::Done,
                reply: PeerPlacementVerdictDTO::placed('chat', '7', 'leader')->withAuthorityTerm(1))]], $mesh->outcomes);
            self::assertSame([], $sink->placed);
            $placement->noteAgentStarted('chat', '7', placementId: $record->placementId);
            $placement->noteAgentStarted('chat', '7', placementId: $record->placementId);
            self::assertSame([['chat', '7', 'leader']], $sink->placed);
            self::assertCount(1, $mesh->outcomes);
        } finally {
            $placement->detachEventLoop();
            $loop->close();
            $next->close();
        }
    }

    #[TestWith(['release', false, true])]
    #[TestWith(['release', true, false])]
    #[TestWith(['provisional', false, true])]
    #[TestWith(['provisional', true, false])]
    public function testTheRestartWaitsForANewDepartureDuringPlacement(string $port, bool $sameTime, bool $hasCandidate): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $mesh->capabilities['leader'] = [self::SLOTS];
        $old = new PlacementRecord('chat', '7', self::HOST, PlacementState::Started, placementId: new PlacementId('leader', 1, 1));
        $placement->registry()->put($old);
        $placement->restartElsewhere('chat', '7', self::HOST, 'leader');
        $placement->noteNodeOffline(self::HOST, 1000.0);
        unset($mesh->capabilities[self::HOST], $mesh->capabilities[self::TARGET]);
        $leftAt = $sameTime ? 1000.0 : 1001.0;
        $placement->setHoldWake(static function (?string $id) use ($placement, $port, $leftAt): void {
            if ($id !== 'chat:7') {
                return;
            }
            $record = $placement->registry()->get($id);
            if (($port === 'release' && $record === null) || ($port === 'provisional' && $record?->nodeId === 'leader')) {
                $placement->setHoldWake(null);
                $placement->noteNodeOnline(self::HOST, $leftAt);
                $placement->noteNodeOffline(self::HOST, $leftAt);
            }
        });
        $duties = new ReflectionProperty($placement, 'failoverDeadlines');
        $first = $duties->getValue($placement)['chat:7'];
        $placement->tick(1001.0);
        $second = $duties->getValue($placement)['chat:7'] ?? null;
        self::assertNotNull($second);
        self::assertNotSame($first->departure, $second->departure);
        self::assertSame($leftAt + 1.0, $second->deadline);
        self::assertNull($placement->localPlacementId('chat:7'));
        self::assertSame([], $sink->notPlaced);
        if (!$hasCandidate) {
            unset($mesh->capabilities['leader']);
        }
        $placement->tick($leftAt + 1.0);
        $result = $placement->registry()->get('chat:7');
        if ($hasCandidate) {
            self::assertSame(PlacementState::Started, $result?->state);
            $placement->noteAgentStarted('chat', '7', placementId: $result->placementId);
            self::assertSame([['chat', '7', 'leader']], $sink->placed);
        } else {
            self::assertSame(PlacementState::Unplaced, $result?->state);
            self::assertCount(1, $sink->notPlaced);
        }
    }

    #[TestWith([false, false, true])]
    #[TestWith([false, true, true])]
    #[TestWith([true, false, true])]
    #[TestWith([true, true, true])]
    #[TestWith([false, true, false])]
    #[TestWith([false, true, true, true])]
    #[TestWith([false, true, true, true, 'address'])]
    #[TestWith([true, false, false, false, 'capacity'])]
    #[TestWith([false, true, true, true, 'registration'])]
    public function testNoFitPublicationPassesTheLostOrderToANewGrace(
        bool $sameTime, bool $hasCandidate, bool $native, bool $proved = false, ?string $notification = null,
    ): void
    {
        [$placement, $mesh] = $this->fixture();
        $placement->registry()->forget('chat:7');
        $placement->placeAgentOnNode('chat', '7', self::HOST);
        $source = $placement->registry()->get('chat:7');
        if ($proved) {
            $placement->onAgentStatus(self::HOST, PeerAgentStatusDTO::started('chat', '7', 1, $source->placementId, 1, workerStarted: true));
            self::assertSame($source->placementId, $placement->confirmedWorkerOrder('chat:7', self::HOST));
        } else {
            $mesh->receivePlacementRequest($placement, 'observer', new PeerPlacementRequestDTO('chat', '7', 1));
        }
        $placement->noteNodeOffline(self::HOST, 1000.0);
        $mesh->capabilities = [];

        $duties = new ReflectionProperty($placement, 'failoverDeadlines');
        $timers = new ReflectionProperty($placement, 'timers');
        $first = $duties->getValue($placement)['chat:7'];
        $leftAt = $sameTime ? 1000.0 : 1001.0;
        $publication = new RuntimeException('Placement publication failed');
        $completeBefore = $placement->placementSnapshot();
        $arms = 0;
        $registration = TimerRegistrationFixture::loop(static function () use ($placement, $timers, &$arms): void {
            if (isset($timers->getValue($placement)[PlacementDuty::Failover->value]['chat:7'])) {
                ++$arms;
                throw new RuntimeException('The renewed Failover could not arm');
            }
        });
        $placement->setHoldWake(static function (?string $id) use (
            $placement, $mesh, $leftAt, $hasCandidate, $proved, $notification, $publication, $native, $registration, $completeBefore,
        ): void {
            $address = $notification === 'capacity' ? null : 'chat:7';
            if ($id !== $address || $placement->registry()->get('chat:7')?->state !== PlacementState::Unplaced) {
                return;
            }
            $placement->setHoldWake(null);
            if ($hasCandidate) {
                $mesh->capabilities[self::TARGET] = [self::SLOTS];
            }
            $placement->noteNodeOnline(self::HOST, $leftAt);
            if ($proved) {
                $mesh->receivePlacementRequest($placement, 'observer', new PeerPlacementRequestDTO('chat', '7', 1));
            }
            $placement->noteNodeOffline(self::HOST, $leftAt);
            if ($notification !== null) {
                if ($native) {
                    $placement->dispatchReady();
                } else {
                    $placement->tick(1001.0);
                }
                self::assertSame($completeBefore, $placement->placementSnapshot());
                if ($notification === 'registration') {
                    $placement->detachEventLoop();
                    new ReflectionProperty(ClusterPlacement::class, 'eventLoop')->setValue($placement, $registration);
                    $placement->setHoldWake(static function (?string $id) use ($placement): void {
                        if ($id === 'chat:7' && $placement->registry()->get($id)?->state === PlacementState::Placing) {
                            $placement->setHoldWake(null);
                            throw new RuntimeException('The restored order notification failed');
                        }
                    });
                }
                throw $publication;
            }
        });

        $loop = new EventLoop();
        $clock = new ReflectionProperty($placement, 'tickNow');
        $advance = static function (float $now) use ($placement, $loop, $clock, $native): void {
            if (!$native) {
                $placement->tick($now);
                return;
            }
            $clock->setValue($placement, $now);
            $loop->tick();
            $placement->dispatchReady();
        };
        try {
            if ($native) {
                $placement->attachEventLoop($loop);
            }
            try {
                $advance(1001.0);
                self::assertNull($notification);
            } catch (RuntimeException $failure) {
                self::assertSame($publication, $failure);
            }
            if ($notification === 'registration') {
                self::assertSame(1, $arms);
                $placement->attachEventLoop($loop);
            }
            $second = $duties->getValue($placement)['chat:7'] ?? null;
            self::assertNotNull($second);
            self::assertNotSame($first->departure, $second->departure);
            self::assertSame($leftAt + 1.0, $second->deadline);
            $reserved = $placement->registry()->get('chat:7');
            self::assertEquals($source, $reserved);
            if (!$proved) {
                self::assertSame($source, $reserved);
            }
            self::assertNull($placement->confirmedWorkerOrder('chat:7', self::HOST));
            self::assertArrayNotHasKey('chat:7', $timers->getValue($placement)[PlacementDuty::Retry->value] ?? []);
            self::assertSame([], $mesh->outcomes);
            self::assertCount(1, $mesh->sent);
            if ($proved && $notification !== null) {
                foreach ([false, true] as $workerStarted) {
                    FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::started(
                        'chat', '7', 1, $source->placementId, 1, workerStarted: $workerStarted,
                    ));
                    self::assertSame($reserved, $placement->registry()->get('chat:7'));
                }
                self::assertSame([], $mesh->outcomes);
                self::assertFalse($placement->registry()->get('chat:7')->workerStarted);
                self::assertNull($placement->confirmedWorkerOrder('chat:7', self::HOST));
            }
            if (!$sameTime) {
                $advance(1001.9);
                self::assertSame($reserved, $placement->registry()->get('chat:7'));
                self::assertSame([], $mesh->outcomes);
                self::assertCount(1, $mesh->sent);
            }

            $advance($leftAt + 1.0);
            $result = $placement->registry()->get('chat:7');
            self::assertArrayNotHasKey('chat:7', $duties->getValue($placement));
            if ($hasCandidate) {
                self::assertSame(self::TARGET, $result?->nodeId);
                self::assertSame(PlacementState::Placing, $result->state);
                self::assertTrue($source->placementId->precedes($result->placementId));
                self::assertSame([], $mesh->outcomes);
                self::assertCount(2, $mesh->sent);
                $status = PeerAgentStatusDTO::started('chat', '7', 1, $result->placementId, 1, workerStarted: true);
                $mesh->completeRequest($mesh->sent[1][1], new PeerRequestOutcome(DeliveryOutcome::Done, reply: $status));
                self::assertCount(1, $mesh->outcomes);
                self::assertSame(self::TARGET, $mesh->outcomes[0][1]->reply->nodeId);
            } else {
                self::assertSame(PlacementState::Unplaced, $result?->state);
                self::assertSame($source->placementId, $result->placementId);
                self::assertCount(1, $mesh->outcomes);
                self::assertSame(PlacementState::Unplaced, $mesh->outcomes[0][1]->reply->state);
            }
        } finally {
            $placement->detachEventLoop();
            $loop->close();
            $registration->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheRestoredOrderNeedsItsCorrelatedReportBeforeAdmittingTheWorkerAgain(bool $leavesDuringReport): void
    {
        [$placement, $mesh] = $this->fixture();
        $placement->registry()->forget('chat:7');
        $placement->placeAgentOnNode('chat', '7', self::HOST);
        $order = $placement->registry()->get('chat:7')->placementId;
        $placement->onAgentStatus(self::HOST, PeerAgentStatusDTO::started('chat', '7', 1, $order, 1, workerStarted: true));
        $placement->noteNodeOffline(self::HOST, 1000.0);
        self::assertTrue($placement->registry()->get('chat:7')->workerStarted);
        self::assertNull($placement->confirmedWorkerOrder('chat:7', self::HOST));
        $mesh->capabilities = [];
        $placement->setHoldWake(static function (?string $id) use ($placement, $mesh): void {
            if ($id === 'chat:7' && $placement->registry()->get($id)?->state === PlacementState::Unplaced) {
                $placement->setHoldWake(null);
                $placement->noteNodeOnline(self::HOST, 1001.0);
                $mesh->receivePlacementRequest($placement, 'observer', new PeerPlacementRequestDTO('chat', '7', 1));
                $placement->noteNodeOffline(self::HOST, 1001.0);
            }
        });
        $placement->tick(1001.0);
        $reserved = $placement->registry()->get('chat:7');
        foreach ([false, true] as $joined) {
            if ($joined) {
                PlacementTopicsFixture::forPlacement($placement)->reconnect(self::HOST);
                $placement->noteNodeOnline(self::HOST, 1001.1);
            }
            foreach ([false, true] as $workerStarted) {
                FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::started(
                    'chat', '7', 1, $order, 1, workerStarted: $workerStarted,
                ));
                self::assertSame($reserved, $placement->registry()->get('chat:7'));
                self::assertNull($placement->confirmedWorkerOrder('chat:7', self::HOST));
                self::assertSame([], $mesh->outcomes);
            }
        }
        $entries = [new PeerPlacedAgentEntry('chat', '7', $order, PlacementState::Started, workerStarted: true)];
        FakePlacementMesh::hosted($placement, self::HOST, new HostedAgentsPicture($entries, null));
        self::assertSame($reserved, $placement->registry()->get('chat:7'));
        if ($leavesDuringReport) {
            $placement->setHoldWake(static function (?string $id) use ($placement): void {
                if ($id === 'chat:7') {
                    $placement->setHoldWake(null);
                    $placement->noteNodeOffline(self::HOST, 1001.2);
                }
            });
        }
        FakePlacementMesh::hosted($placement, self::HOST, new HostedAgentsPicture($entries, null));
        $placement->tick(1001.1);
        if ($leavesDuringReport) {
            self::assertNull($placement->confirmedWorkerOrder('chat:7', self::HOST));
            self::assertSame([], $mesh->outcomes);
            $placement->noteNodeOnline(self::HOST, 1001.3);
            PlacementTopicsFixture::forPlacement($placement)->reconnect(self::HOST);
            FakePlacementMesh::hosted($placement, self::HOST, new HostedAgentsPicture($entries, null));
            $placement->tick(1001.3);
        }
        $placement->tick(1001.3);
        self::assertSame($order, $placement->confirmedWorkerOrder('chat:7', self::HOST));
        self::assertTrue($placement->placementSnapshot()?->records[0]->workerStarted);
        self::assertCount(1, $mesh->outcomes);
        self::assertSame(self::HOST, $mesh->outcomes[0][1]->reply->nodeId);

        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::started('chat', '7', 1, $order, 1, workerStarted: false));
        self::assertNull($placement->confirmedWorkerOrder('chat:7', self::HOST));
        self::assertSame(PlacementState::Started, $placement->registry()->get('chat:7')?->state);
        if ($leavesDuringReport) {
            FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::started('chat', '7', 1, $order, 1, workerStarted: true));
            self::assertNull($placement->confirmedWorkerOrder('chat:7', self::HOST));
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAcceptedNoFitCompletesItsEffectsAfterPublicationThrows(bool $capacityPort): void
    {
        $publication = new RuntimeException('The registry notification failed');
        $observer = $this->createMock(PlacementObserver::class);
        $observer->expects(self::once())->method('onPlacementDegraded')->with('chat', '7')
            ->willThrowException(new RuntimeException('The observer also failed'));
        [$placement, $mesh] = $this->fixture($observer);
        $placement->registry()->forget('chat:7');
        $placement->placeAgentOnNode('chat', '7', self::HOST);
        $mesh->receivePlacementRequest($placement, 'observer', new PeerPlacementRequestDTO('chat', '7', 1));
        $placement->noteNodeOffline(self::HOST, 1000.0);
        $mesh->capabilities = [];
        $placement->setHoldWake(static function (?string $id) use ($placement, $capacityPort, $publication): void {
            if ($id === ($capacityPort ? null : 'chat:7') && $placement->registry()->get('chat:7')?->state === PlacementState::Unplaced) {
                $placement->setHoldWake(null);
                throw $publication;
            }
        });

        try {
            $placement->tick(1001.0);
            self::fail('The registry failure must reach the caller');
        } catch (RuntimeException $failure) {
            self::assertSame($publication, $failure);
        }
        $record = $placement->registry()->get('chat:7');
        self::assertSame(PlacementState::Unplaced, $record?->state);
        $refusal = $placement->placementRefusals()[0] ?? null;
        self::assertSame($record->reason, $refusal?->reason);
        self::assertCount(1, $mesh->outcomes);
        self::assertSame($record->reason, $mesh->outcomes[0][1]->reply->reason);
        $timers = new ReflectionProperty($placement, 'timers');
        $retry = $timers->getValue($placement)[PlacementDuty::Retry->value]['chat:7'];
        new ReflectionMethod(ClusterPlacement::class, 'reconcileRegistry')->invoke($placement, 1001.1);
        self::assertSame($retry, $timers->getValue($placement)[PlacementDuty::Retry->value]['chat:7']);
        self::assertCount(1, $mesh->outcomes);
    }

    public function testNoFitPublicationLeavesTheReplacingOrdersRefusalAndRetry(): void
    {
        $observer = $this->createMock(PlacementObserver::class);
        $observer->expects(self::never())->method('onPlacementDegraded');
        [$placement, $mesh] = $this->fixture($observer);
        $placement->registry()->forget('chat:7');
        $placement->placeAgentOnNode('chat', '7', self::HOST);
        $mesh->receivePlacementRequest($placement, 'observer', new PeerPlacementRequestDTO('chat', '7', 1));
        $placement->noteNodeOffline(self::HOST, 1000.0);
        $mesh->capabilities = [];
        $publication = new RuntimeException('The old result could not notify its address');
        $timers = new ReflectionProperty($placement, 'timers');
        $retry = null;
        $placement->setHoldWake(static function (?string $id) use ($placement, $mesh, $publication, $timers, &$retry): void {
            if ($id !== 'chat:7' || $placement->registry()->get($id)?->state !== PlacementState::Unplaced) {
                return;
            }
            $placement->setHoldWake(null);
            $mesh->capabilities[self::TARGET] = [self::SLOTS];
            $placement->placeAgentOnNode('chat', '7', self::TARGET);
            $replacement = $placement->registry()->get($id);
            $placement->onAgentStatus(self::TARGET, PeerAgentStatusDTO::failed('chat', '7', 'No worker', [], $replacement->placementId, 1));
            $retry = $timers->getValue($placement)[PlacementDuty::Retry->value][$id] ?? null;
            throw $publication;
        });

        try {
            $placement->tick(1001.0);
            self::fail('The failed notification must reach its caller');
        } catch (RuntimeException $failure) {
            self::assertSame($publication, $failure);
        }
        self::assertSame(PlacementState::Failed, $placement->registry()->get('chat:7')?->state);
        self::assertSame('No worker', $placement->placementRefusals()[0]->reason);
        self::assertNotNull($retry);
        self::assertSame($retry, $timers->getValue($placement)[PlacementDuty::Retry->value]['chat:7']);
        self::assertCount(1, $mesh->outcomes);
        self::assertSame('No worker', $mesh->outcomes[0][1]->reply->reason);
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function testASecondSessionKeepsItsOwnProofAndMissingVerdict(bool $oldReportNamesSecond, bool $answered): void
    {
        [$placement, $mesh] = $this->fixture();
        $placement->registry()->forget('chat:7');
        $placement->placeAgentOnNode('chat', '7', self::HOST);
        $placement->placeAgentOnNode('chat', '8', self::HOST);
        $first = $placement->registry()->get('chat:7');
        $second = $placement->registry()->get('chat:8');
        $started = new PeerPlacedAgentEntry('chat', '7', $first->placementId, PlacementState::Started, workerStarted: true);
        $unproved = new PeerPlacedAgentEntry('chat', '8', $second->placementId, PlacementState::Placing);
        $placement->noteNodeOffline(self::HOST, 1000.0);
        $topics = PlacementTopicsFixture::forPlacement($placement);
        $oldSource = $topics->reconnect(self::HOST);
        $placement->noteNodeOnline(self::HOST, 1000.0);
        $placement->setHoldWake(static function (?string $id) use ($placement, $mesh, $started, $unproved, $oldSource, $topics, $answered): void {
            if ($id !== 'chat:7') {
                return;
            }
            $placement->setHoldWake(null);
            $placement->noteNodeOffline(self::HOST, 1000.0);
            self::assertNotSame($oldSource, $topics->reconnect(self::HOST));
            $placement->noteNodeOnline(self::HOST, 1000.0);
            if ($answered) {
                FakePlacementMesh::hosted($placement, self::HOST, new HostedAgentsPicture([$started, $unproved], null));
            }
        });
        $oldEntries = [$started];
        if ($oldReportNamesSecond) {
            $oldEntries[] = new PeerPlacedAgentEntry('chat', '8', $second->placementId, PlacementState::Started, workerStarted: true);
        }
        FakePlacementMesh::hosted($placement, self::HOST, new HostedAgentsPicture($oldEntries, null));
        $placement->tick(1000.0);
        $placement->tick(1000.0);

        self::assertSame($answered ? $first->placementId : null, $placement->confirmedWorkerOrder('chat:7', self::HOST));
        self::assertSame($second, $placement->registry()->get('chat:8'));
        self::assertNull($placement->confirmedWorkerOrder('chat:8', self::HOST));
        self::assertSame([$first->placementId, $second->placementId], array_column($placement->placementSnapshot()->records, 'placementId'));
        self::assertCount(2, array_filter($mesh->sent, static fn (array $sent): bool => $sent[1] instanceof PeerPlaceAgentDTO));
    }

    public function testAcceptedReportDoesNotClearTheRefusalAndRetryOfAReplacement(): void
    {
        [$placement, $mesh] = $this->fixture();
        $placement->registry()->forget('chat:7');
        $placement->placeAgentOnNode('chat', '7', self::HOST);
        $old = $placement->registry()->get('chat:7')->placementId;
        $topics = PlacementTopicsFixture::forPlacement($placement);
        $topics->reconnect(self::HOST);
        $retry = null;
        $timers = new ReflectionProperty($placement, 'timers');
        $placement->setHoldWake(static function (?string $id) use ($placement, $topics, $timers, $old, &$retry): void {
            if ($id !== 'chat:7') {
                return;
            }
            $placement->setHoldWake(null);
            $topics->change(self::HOST, new HostedAgentsChange(new HostedAgentFailure(
                new HostedAgentFailureKey('chat', '7', $old), 'Old worker exited', 1, true,
            )));
            $placement->placeAgentOnNode('chat', '7', self::TARGET);
            $new = $placement->registry()->get($id)->placementId;
            $placement->onAgentStatus(self::TARGET, PeerAgentStatusDTO::failed('chat', '7', 'Worker unavailable', [], $new, 1));
            $retry = $timers->getValue($placement)[PlacementDuty::Retry->value][$id] ?? null;
        });
        $started = new PeerPlacedAgentEntry('chat', '7', $old, PlacementState::Started, workerStarted: true);
        FakePlacementMesh::hosted($placement, self::HOST, new HostedAgentsPicture([$started], null));
        $placement->tick(1000.0);

        self::assertSame(PlacementState::Failed, $placement->registry()->get('chat:7')?->state);
        $refusal = $placement->placementRefusals()[0] ?? null;
        self::assertSame('Worker unavailable', $refusal?->reason);
        self::assertNotNull($retry);
        self::assertSame($retry, $timers->getValue($placement)[PlacementDuty::Retry->value]['chat:7']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheRestartReplyCanNameItsOwnTargetAfterGrace(bool $retarget): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $mesh->capabilities['new-target'] = [self::SLOTS];
        $mesh->capabilities['first-target'] = [self::SLOTS];
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        $stop = $mesh->sent[0][1];
        $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus()));
        unset($mesh->capabilities[self::TARGET]);
        $this->endReplacementSession($placement, $mesh);
        $lost = $placement->registry()->get('chat:7');
        self::assertSame('first-target', $placement->bestNodeFor('chat', '7'));

        $sink->afterRefusal = static function () use ($placement, $retarget, $lost): void {
            $placement->placeAgentOnNode('chat', '7', 'new-target');
            if ($retarget) {
                $placement->placeAgentOnNode('chat', '7', self::HOST);
            }
            self::assertSame($lost, $placement->registry()->get('chat:7'));
        };
        $placement->tick(1000.9);
        self::assertCount(2, $mesh->sent);
        self::assertSame([], $sink->notPlaced);

        $placement->tick(1001.0);
        self::assertSame($lost, $placement->registry()->get('chat:7'));
        self::assertCount(2, $mesh->sent);
        self::assertSame([['chat', '7', 'node ' . self::TARGET . ' went silent during the restart']], $sink->notPlaced);

        $placement->tick(1001.1);
        [$nodeId, $place] = $mesh->sent[2];
        self::assertSame($retarget ? self::HOST : 'new-target', $nodeId);
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $place);
        $mesh->completeRequest($place, new PeerRequestOutcome(DeliveryOutcome::Done, reply: PeerAgentStatusDTO::started(
            'chat', '7', 3, $place->placementId, 1, workerStarted: true,
        )));
        self::assertSame($nodeId, $placement->registry()->get('chat:7')?->nodeId);
        self::assertCount(1, $sink->notPlaced);
        self::assertSame([], $sink->placed);
    }

    public function testRejoinWithAnOlderOrderRefusesTheMoveAndFencesTheWriter(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        $order = $placement->registry()->get('chat:7')->placementId;
        $older = new PlacementId($order->leaderNodeId, $order->term, $order->sequence - 1);
        $entries = [new PeerPlacedAgentEntry('chat', '7', $older, PlacementState::Started, workerStarted: true)];
        FakePlacementMesh::hosted($placement, self::TARGET, new HostedAgentsPicture($entries, null));
        self::assertSame([], $sink->notPlaced);

        $mesh->sent = [];
        $placement->noteNodeOffline(self::TARGET, 1000.0);
        $placement->noteNodeOnline(self::TARGET, 1000.1);
        PlacementTopicsFixture::forPlacement($placement)->reconnect(self::TARGET);
        $report = new HostedAgentsPicture($entries, null);
        FakePlacementMesh::hosted($placement, self::TARGET, $report);
        self::assertSame([['chat', '7', 'its worker was lost']], $sink->notPlaced);
        self::assertSame(PlacementState::Stopped, $placement->registry()->get('chat:7')->state);
        self::assertSame($older, $placement->registry()->get('chat:7')->placementId);
        self::assertCount(1, $mesh->sent);
        [$node, $stop] = $mesh->sent[0];
        self::assertSame(self::TARGET, $node);
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        self::assertSame($older, $stop->placementId);
        FakePlacementMesh::hosted($placement, self::TARGET, $report);
        $placement->onAgentStatus(self::TARGET, PeerAgentStatusDTO::started('chat', '7', 3, $order, $order->term, workerStarted: true));
        self::assertNull($placement->placeAgentOnBestNode('chat', '7'));
        self::assertCount(1, $mesh->sent);

        $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus()));
        $placement->tick(1000.1);
        $new = $placement->registry()->get('chat:7')->placementId;
        self::assertGreaterThan($order->sequence, $new->sequence);
        self::assertSame([], $sink->placed);
        self::assertCount(1, $sink->notPlaced);
    }

    public function testReentrantRejoinProofFinishesTheRegisteredOrder(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $mesh->onDelivered = static function (string $node, PeerDTO $frame) use ($placement, $mesh, $sink): void {
            if (!$frame instanceof PeerPlaceAgentDTO) {
                return;
            }
            self::assertSame($frame->placementId, $placement->registry()->get('chat:7')?->placementId);
            self::assertSame(PlacementState::Placing, $placement->registry()->get('chat:7')?->state);
            PlacementTopicsFixture::forPlacement($placement)->reconnect($node);
            $proof = new PeerPlacedAgentEntry('chat', '7', $frame->placementId, PlacementState::Started, workerStarted: true);
            $report = new HostedAgentsPicture([$proof], null);
            FakePlacementMesh::hosted($placement, $node, $report);
            self::assertSame([['chat', '7', $node]], $sink->placed);
            FakePlacementMesh::hosted($placement, $node, $report);
        };
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        self::assertSame([['chat', '7', self::TARGET]], $sink->placed);
        self::assertSame([], $sink->notPlaced);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRestartPreflightLeavesTheSameMoveOnTheNewBinding(bool $fallback): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $loop = new EventLoop();
        $nextLoop = new EventLoop();
        try {
            $placement->attachEventLoop($loop);
            $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
            $stop = $mesh->sent[0][1];
            if ($fallback) {
                unset($mesh->capabilities[self::TARGET]);
            }
            $mesh->readingCapabilities = static function () use ($placement, $nextLoop, $mesh): void {
                $mesh->readingCapabilities = null;
                $placement->attachEventLoop($nextLoop);
            };
            $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus()));

            [$host, $order] = $mesh->sent[1];
            self::assertSame($fallback ? self::HOST : self::TARGET, $host);
            self::assertInstanceOf(PeerPlaceAgentDTO::class, $order);
            $mesh->completeRequest($order, new PeerRequestOutcome(DeliveryOutcome::Done, reply: PeerAgentStatusDTO::started(
                'chat', '7', 3, $order->placementId, 1, workerStarted: true,
            )));
            self::assertSame([['chat', '7', $host]], $sink->placed);
            self::assertSame([], $sink->notPlaced);
        } finally {
            $placement->detachEventLoop();
            $loop->close();
            $nextLoop->close();
        }
    }

    public function testSynchronousFallbackWorkerProofConsumesTheMove(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        unset($mesh->capabilities[self::TARGET]);
        $mesh->onDelivered = static function (string $nodeId, PeerDTO $frame) use ($placement): void {
            if ($frame instanceof PeerPlaceAgentDTO) {
                $placement->onAgentStatus($nodeId, PeerAgentStatusDTO::started(
                    'chat', '7', 3, $frame->placementId, $frame->placementId->term, workerStarted: true,
                ));
            }
        };

        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        self::assertSame([['chat', '7', self::HOST]], $sink->placed);
        self::assertSame([], $sink->notPlaced);
        $placement->noteNodeOffline(self::HOST, 1000.0);
        self::assertSame([], $sink->notPlaced);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDeclinedNamedRestartFallsBackAndWaitsForItsOwnOutcome(bool $workerStarts): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        $named = $mesh->sent[1][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $named);
        unset($mesh->capabilities[self::TARGET]);
        $mesh->completeRequest($named, new PeerRequestOutcome(DeliveryOutcome::Expired));

        [$nodeId, $fallback] = $mesh->sent[2];
        self::assertSame(self::HOST, $nodeId);
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $fallback);
        self::assertTrue($named->placementId->precedes($fallback->placementId));
        self::assertSame([], $sink->notPlaced);
        self::assertSame([], $sink->placed);
        if ($workerStarts) {
            $proof = PeerAgentStatusDTO::started('chat', '7', 1, $fallback->placementId, 1, workerStarted: true);
            $mesh->completeRequest($fallback, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $proof));
            self::assertSame([['chat', '7', self::HOST]], $sink->placed);
            self::assertSame([], $sink->notPlaced);
        } else {
            $mesh->completeRequest($fallback, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            self::assertSame([], $sink->placed);
            self::assertSame([['chat', '7', 'no capable node is available']], $sink->notPlaced);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheDeclinedAssignmentClosesItsOwnRunAfterPublication(bool $fallback): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $oldRun = [];
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET,
            reply: static function (?string $node, ?string $reason) use (&$oldRun): void {
                $oldRun[] = [$node, $reason];
            });
        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        $order = $mesh->sent[1][1];
        if ($fallback) {
            unset($mesh->capabilities[self::TARGET]);
            $mesh->completeRequest($order, new PeerRequestOutcome(DeliveryOutcome::Expired));
            $order = $mesh->sent[2][1];
        } else {
            $mesh->capabilities['successor'] = [self::SLOTS];
        }
        $loop = new EventLoop();
        try {
            $placement->setHoldWake(static function (?string $id) use ($placement, $fallback, $loop): void {
                if ($id !== 'chat:7' || $placement->registry()->get($id)?->state !== PlacementState::Failed) {
                    return;
                }
                $placement->setHoldWake(null);
                if ($fallback) {
                    $placement->attachEventLoop($loop);
                } else {
                    $placement->placeAgentOnNode('chat', '7', 'successor');
                }
            });
            $mesh->completeRequest($order, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            self::assertSame([[null, $fallback ? 'no capable node is available' : 'another placement superseded the restart']], $oldRun);
            self::assertSame([], $sink->notPlaced);
            self::assertCount(3, $mesh->sent);
            if (!$fallback) {
                $successor = $placement->registry()->get('chat:7');
                self::assertSame('successor', $successor?->nodeId);
                $placement->onAgentStatus('successor', PeerAgentStatusDTO::started('chat', '7', 1, $successor->placementId, 1, workerStarted: true));
                $placement->onAgentStatus('successor', PeerAgentStatusDTO::stopped(
                    'chat', '7', placementId: $successor->placementId, authorityTerm: 1,
                ));
                self::assertNull($placement->registry()->get('chat:7'));
                self::assertCount(1, $oldRun);
            }
        } finally {
            $placement->detachEventLoop();
            $loop->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testALateDeclineClosesItsRunWhenDeliveryAfterRetryRecoveryThrows(bool $fallback): void
    {
        [$placement, $mesh] = $this->fixture();
        $replies = [];
        $later = new RuntimeException('The operator reply failed');
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET,
            reply: static function (?string $node, ?string $reason) use (&$replies, $later): never {
                $replies[] = [$node, $reason];
                throw $later;
            });
        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        $order = $mesh->sent[1][1];
        if ($fallback) {
            unset($mesh->capabilities[self::TARGET]);
            $mesh->completeRequest($order, new PeerRequestOutcome(DeliveryOutcome::Expired));
            $order = $mesh->sent[2][1];
            $placement->tick(1000.0);
        }
        $placement->requirePlacement('chat', '7');
        $mesh->receivePlacementRequest($placement, 'observer', new PeerPlacementRequestDTO('chat', '7', 1));
        $first = new RuntimeException('The placement diagnosis sink failed');
        $sink = $this->createMock(PlacementVerdictSink::class);
        $sink->expects($this->once())->method('onAgentNotPlaced')->willReturnCallback(static fn () => throw $first);
        $cluster = Hilos::$cluster;
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerPlacementVerdictSink($sink);
        $registrations = 0;
        $loop = TimerRegistrationFixture::loop(static function () use (&$registrations): void {
            if (++$registrations === 1) {
                throw new RuntimeException('The first Retry arm failed');
            }
        });
        try {
            $placement->attachEventLoop($loop);
            new ReflectionProperty($placement, 'tickNow')->setValue($placement, 1000.0);
            $delivery = $fallback ? DeliveryOutcome::NotDelivered : DeliveryOutcome::Expired;
            try {
                $mesh->completeRequest($order, new PeerRequestOutcome($delivery));
                self::fail('The diagnosis error must leave the outcome callback');
            } catch (RuntimeException $error) {
                self::assertSame($first->getMessage(), $error->getMessage());
                self::assertSame($first, $error);
            }
            $failed = $placement->registry()->get('chat:7');
            self::assertSame(PlacementState::Failed, $failed?->state);
            self::assertSame($order->placementId, $failed->placementId);
            $reason = $fallback ? "peer send refused for node '" . self::HOST . "'" : $failed->reason;
            self::assertSame([[null, $reason]], $replies);
            self::assertSame(2, $registrations);
            $timers = new ReflectionProperty($placement, 'timers');
            $retry = $timers->getValue($placement)[PlacementDuty::Retry->value]['chat:7'];
            self::assertSame(1005.0, $retry->at);
            self::assertNotNull($retry->handle);
            self::assertSame([], $mesh->outcomes);
            $placement->dispatchReady();
            self::assertSame($retry, $timers->getValue($placement)[PlacementDuty::Retry->value]['chat:7']);
            self::assertCount(1, $mesh->outcomes);
            self::assertSame($failed->reason, $mesh->outcomes[0][1]->reply->reason);
            self::assertCount(1, $replies);
        } finally {
            Hilos::$cluster = $cluster;
            $placement->detachEventLoop();
            $loop->close();
        }
    }

    #[TestWith([null])]
    #[TestWith([PlacementState::Placing])]
    #[TestWith([PlacementState::Failed])]
    public function testAHandlerFailureClosesOnlyItsRunWhenRevokingTheOrderThrows(?PlacementState $successorState): void
    {
        [$placement, $mesh] = $this->fixture();
        $replies = [];
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET,
            reply: static function (?string $node, ?string $reason) use (&$replies): void {
                $replies[] = [$node, $reason];
            });
        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));
        $order = $mesh->sent[1][1];
        $mesh->receivePlacementRequest($placement, 'observer', new PeerPlacementRequestDTO('chat', '7', 1));
        $error = new RuntimeException('The exact revoke failed');
        $mesh->onDelivered = static function (string $node, PeerDTO $frame) use ($placement, $mesh, $order, $error, $successorState): void {
            if (!$frame instanceof PeerStopAgentDTO || $frame->placementId !== $order->placementId) {
                return;
            }
            $mesh->onDelivered = null;
            if ($successorState !== null) {
                $placement->placeAgentOnNode('chat', '7', self::HOST);
                if ($successorState === PlacementState::Failed) {
                    $successor = $placement->registry()->get('chat:7');
                    $placement->onAgentStatus(self::HOST, PeerAgentStatusDTO::failed(
                        'chat', '7', 'the replacement has no worker', placementId: $successor->placementId, authorityTerm: 1,
                    ));
                }
            }
            throw $error;
        };
        $loop = new EventLoop();
        try {
            $placement->attachEventLoop($loop);
            new ReflectionProperty($placement, 'tickNow')->setValue($placement, 1000.0);
            try {
                $mesh->completeRequest($order, new PeerRequestOutcome(DeliveryOutcome::Refused, reason: DeliveryRefusalReason::HandlerFailed));
                self::fail('The exact revoke error must leave the outcome callback');
            } catch (RuntimeException $raised) {
                self::assertSame($error, $raised);
            }
            self::assertSame([[null, "placement handler failed on node '" . self::TARGET . "'"]], $replies);
            self::assertInstanceOf(PeerStopAgentDTO::class, $mesh->sent[2][1]);
            self::assertSame($order->placementId, $mesh->sent[2][1]->placementId);
            $current = $placement->registry()->get('chat:7');
            self::assertSame($successorState ?? PlacementState::Failed, $current?->state);
            $selected = $successorState === null ? $order : $mesh->sent[3][1];
            self::assertSame($selected->placementId, $current->placementId);
            $timers = new ReflectionProperty($placement, 'timers');
            $retry = $timers->getValue($placement)[PlacementDuty::Retry->value]['chat:7'] ?? null;
            $placement->dispatchReady();
            self::assertSame($current, $placement->registry()->get('chat:7'));
            if ($current->state === PlacementState::Failed) {
                self::assertCount(1, $mesh->outcomes);
                self::assertSame($current->reason, $mesh->outcomes[0][1]->reply->reason);
                self::assertSame(1005.0, $retry?->at);
                self::assertSame($retry, $timers->getValue($placement)[PlacementDuty::Retry->value]['chat:7']);
            } else {
                self::assertSame([], $mesh->outcomes);
                self::assertArrayNotHasKey('chat:7', $timers->getValue($placement)[PlacementDuty::Retry->value] ?? []);
            }
        } finally {
            $placement->detachEventLoop();
            $loop->close();
        }
    }

    #[TestWith([DeliveryOutcome::NotDelivered])]
    #[TestWith([DeliveryOutcome::Unknown])]
    #[TestWith([DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader])]
    #[TestWith([DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed])]
    public function testAnUnconfirmedStopLeavesTheMoveWaitingForRejoin(DeliveryOutcome $delivery, ?DeliveryRefusalReason $reason = null): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $original = $placement->registry()->get('chat:7');
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        $stop = $mesh->sent[0][1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        $tracked = new ReflectionProperty(ClusterPlacement::class, 'peerStops')->getValue($placement)['chat:7'];
        if ($delivery === DeliveryOutcome::Unknown) {
            $placement->noteNodeOffline(self::HOST, 1000.0);
        }
        $mesh->completeRequest($stop, new PeerRequestOutcome($delivery, $reason));
        self::assertSame($delivery !== DeliveryOutcome::NotDelivered, $tracked->sent);
        self::assertSame($original, $placement->registry()->get('chat:7'));
        self::assertCount(1, $mesh->sent);
        self::assertSame([], $sink->notPlaced);
        self::assertSame([], $sink->placed);

        $placement->noteNodeOnline(self::HOST, 1000.1);
        PlacementTopicsFixture::forPlacement($placement)->reconnect(self::HOST);
        self::assertSame($original, $placement->registry()->get('chat:7'));
        FakePlacementMesh::hosted($placement, self::HOST, new HostedAgentsPicture([], null));
        self::assertSame(self::TARGET, $placement->registry()->get('chat:7')?->nodeId);
        self::assertSame([], $sink->notPlaced);

        $id = $placement->registry()->get('chat:7')->placementId;
        $placement->onAgentStatus(self::TARGET, PeerAgentStatusDTO::started('chat', '7', 3, $id, $id->term, workerStarted: true));
        self::assertSame([['chat', '7', self::TARGET]], $sink->placed);
    }

    public function testDepartedHostWithAnUnconfirmedStopCompletesTheMoveAfterFailoverGrace(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $original = new PlacementRecord('chat', '7', self::HOST, PlacementState::Started, placementId: new PlacementId('leader', 1, 1));
        $placement->registry()->put($original);
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        $stop = $mesh->sent[0][1];
        $placement->noteNodeOffline(self::HOST, 1000.0);
        unset($mesh->capabilities[self::HOST]);
        $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Unknown));

        $placement->tick(1000.9);
        self::assertSame($original, $placement->registry()->get('chat:7'));
        self::assertCount(1, $mesh->sent);
        self::assertSame([], $sink->notPlaced);
        $placement->tick(1001.0);
        self::assertSame(self::TARGET, $placement->registry()->get('chat:7')?->nodeId);
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $mesh->sent[1][1]);
        self::assertSame([], $sink->placed);

        $id = $mesh->sent[1][1]->placementId;
        $placement->onAgentStatus(self::TARGET, PeerAgentStatusDTO::started('chat', '7', 3, $id, $id->term, workerStarted: true));
        self::assertSame([['chat', '7', self::TARGET]], $sink->placed);
        self::assertSame([], $sink->notPlaced);
    }

    #[TestWith(['reply', 'failure'])]
    #[TestWith(['rejoin', 'failure'])]
    #[TestWith(['local', 'failure'])]
    #[TestWith(['grace', 'failure'])]
    #[TestWith(['reply', 'authority'])]
    #[TestWith(['rejoin', 'target'])]
    #[TestWith(['reply', 'rebind'])]
    #[TestWith(['rejoin', 'rebind'])]
    #[TestWith(['local', 'rebind'])]
    #[TestWith(['grace', 'rebind'])]
    #[TestWith(['grace', 'operator rebind'])]
    public function testExactStopLeavesThePlacementMadeByItsRegistryNotification(string $completion, string $nextFact): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $host = self::HOST;
        if ($completion === 'local') {
            $host = 'leader';
            $mesh->capabilities[$host] = [self::SLOTS];
            $placement->registry()->forget('chat:7');
            $placement->placeAgentOnNode('chat', '7', $host);
        } else {
            $placement->registry()->put(new PlacementRecord('chat', '7', $host, PlacementState::Started,
                placementId: new PlacementId('leader', 1, 1)));
        }
        $mesh->capabilities['successor'] = [self::SLOTS];
        $oldRelease = $placement->registry()->capacityReleaseRevision();
        $retryAt = new ReflectionProperty($placement, 'retryAt');
        $retry = null;
        $owner = $refusal = null;
        $called = false;
        $failure = new RuntimeException('Successor placement port unavailable');
        $loop = new EventLoop();
        $nextLoop = new EventLoop();
        $rebind = $nextFact === 'rebind' || $nextFact === 'operator rebind';
        if ($rebind) {
            $placement->attachEventLoop($loop);
        }
        if ($nextFact === 'operator rebind') {
            $mesh->onDelivered = static function (string $nodeId, PeerDTO $frame) use ($mesh): void {
                if ($frame instanceof PeerPlaceAgentDTO) {
                    $status = PeerAgentStatusDTO::started('chat', '7', 3, $frame->placementId, 1, workerStarted: true);
                    $mesh->completeRequest($frame, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $status));
                }
            };
        }
        $placement->setHoldWake(static function (?string $agentId) use (
            $placement, $mesh, $nextFact, $rebind, $nextLoop, $failure, $retryAt, &$called, &$owner, &$refusal, &$retry,
        ): void {
            if ($agentId !== 'chat:7' || $called || $placement->registry()->get($agentId) !== null) {
                return;
            }
            $called = true;
            if ($rebind) {
                $placement->attachEventLoop($nextLoop);
                return;
            }
            if ($nextFact === 'authority') {
                $placement->onLostLeadership();
                return;
            }
            if ($nextFact === 'failure') {
                $mesh->onDelivered = static fn () => throw $failure;
            }
            try {
                $placement->placeAgentOnNode('chat', '7', 'successor');
            } catch (RuntimeException $error) {
                self::assertSame($failure, $error);
            } finally {
                $mesh->onDelivered = null;
            }
            $owner = $placement->registry()->get($agentId);
            $refusal = $placement->placementRefusals()[0] ?? null;
            $retry = $retryAt->getValue($placement)[$agentId] ?? null;
        });

        $placement->restartElsewhere('chat', '7', $host, self::TARGET, direct: $completion !== 'local' && $nextFact !== 'operator rebind');
        if ($completion !== 'local') {
            $stop = $mesh->sent[0][1];
            if ($completion === 'rejoin') {
                PlacementTopicsFixture::forPlacement($placement)->reconnect($host);
                FakePlacementMesh::hosted($placement, $host, new HostedAgentsPicture([], null));
                if ($rebind) {
                    $loop->tick();
                    $placement->dispatchReady();
                }
            } elseif ($completion === 'grace') {
                $placement->noteNodeOffline($host, 1000.0);
                unset($mesh->capabilities[$host]);
                $placement->tick(1000.9);
                self::assertFalse($called);
                if ($rebind) {
                    new ReflectionProperty($placement, 'tickNow')->setValue($placement, 1001.0);
                    $loop->tick();
                    $placement->dispatchReady();
                } else {
                    $placement->tick(1001.0);
                }
            } else {
                $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus()));
            }
        }
        self::assertTrue($called);
        $placement->detachEventLoop();
        $loop->close();
        $nextLoop->close();
        if ($rebind) {
            $replacement = $placement->registry()->get('chat:7');
            self::assertSame(self::TARGET, $replacement?->nodeId);
            self::assertSame($oldRelease + 1, $placement->registry()->capacityReleaseRevision());
            $places = array_filter($mesh->sent, static fn (array $sent): bool => $sent[1] instanceof PeerPlaceAgentDTO);
            self::assertSame([self::TARGET], array_column($places, 0));
            self::assertSame([], $sink->notPlaced);
            self::assertSame($nextFact === 'operator rebind' ? [['chat', '7', self::TARGET]] : [], $sink->placed);
            return;
        }
        self::assertSame($owner, $placement->registry()->get('chat:7'));
        self::assertSame($refusal === null ? [] : [$refusal], $placement->placementRefusals());
        $places = array_values(array_filter($mesh->sent, static fn (array $sent): bool => $sent[1] instanceof PeerPlaceAgentDTO));
        if ($nextFact === 'authority') {
            self::assertSame([], $places);
        } else {
            self::assertSame($nextFact === 'failure' ? PlacementState::Failed : PlacementState::Placing, $owner?->state);
            self::assertSame(['successor'], array_column($places, 0));
            self::assertSame($oldRelease + 1, $placement->registry()->capacityReleaseRevision());
        }
        self::assertSame($nextFact === 'failure', $retry !== null);
        self::assertSame($retry, $retryAt->getValue($placement)['chat:7'] ?? null);
        self::assertSame($completion === 'local' ? [['chat', '7', 'another placement superseded the restart']] : [], $sink->notPlaced);
    }

    #[TestWith([false, false, false])]
    #[TestWith([true, false, false])]
    #[TestWith([false, true, false])]
    #[TestWith([true, true, false])]
    #[TestWith([false, true, true])]
    #[TestWith([true, false, true])]
    public function testTheSuccessorOfAnExactStopCanAnswerPlacementDemand(bool $rejoin, bool $fails, bool $operator): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $placement->registry()->put(new PlacementRecord('chat', '7', self::HOST, PlacementState::Started,
            placementId: new PlacementId('leader', 1, 1)));
        $mesh->capabilities['successor'] = [self::SLOTS];
        $release = $placement->registry()->capacityReleaseRevision();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET, direct: !$operator);
        $stop = $mesh->sent[0][1];
        if (!$operator) {
            $mesh->receivePlacementRequest($placement, 'old-ask', new PeerPlacementRequestDTO('chat', '7', 1));
            self::assertSame([], $mesh->outcomes);
        }
        $failure = new RuntimeException('Successor placement port unavailable');
        $placement->setHoldWake(static function (?string $agentId) use ($placement, $mesh, $fails, $failure): void {
            if ($agentId !== 'chat:7' || $placement->registry()->get($agentId) !== null) {
                return;
            }
            $placement->setHoldWake(null);
            if ($fails) {
                $mesh->onDelivered = static fn () => throw $failure;
            }
            try {
                $placement->placeAgentOnNode('chat', '7', 'successor');
            } catch (RuntimeException $error) {
                self::assertSame($failure, $error);
            } finally {
                $mesh->onDelivered = null;
            }
        });

        new ReflectionProperty($placement, 'tickNow')->setValue($placement, 1000.0);
        if ($rejoin) {
            PlacementTopicsFixture::forPlacement($placement)->reconnect(self::HOST);
            FakePlacementMesh::hosted($placement, self::HOST, new HostedAgentsPicture([], null));
        } else {
            $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus()));
        }

        self::assertSame($release + 1, $placement->registry()->capacityReleaseRevision());
        $next = $placement->registry()->get('chat:7');
        self::assertSame($fails ? PlacementState::Failed : PlacementState::Placing, $next?->state);
        $places = static fn (): array => array_values(array_filter(
            $mesh->sent,
            static fn (array $sent): bool => $sent[1] instanceof PeerPlaceAgentDTO,
        ));
        self::assertSame(['successor'], array_column($places(), 0));
        if ($operator) {
            self::assertSame([['chat', '7', 'another placement superseded the restart']], $sink->notPlaced);
        } else {
            self::assertSame([], $sink->notPlaced);
        }
        if ($fails) {
            unset($mesh->capabilities[self::TARGET], $mesh->capabilities[self::HOST]);
            $placement->tick(1004.9);
            self::assertSame($next, $placement->registry()->get('chat:7'));
            self::assertCount(1, $places());
            $placement->tick(1005.0);
            self::assertSame(['successor', 'successor'], array_column($places(), 0));
            $next = $placement->registry()->get('chat:7');
        }
        self::assertSame(PlacementState::Placing, $next?->state);
        $placement->onAgentStatus('successor', PeerAgentStatusDTO::started(
            'chat', '7', 3, $next->placementId, 1, workerStarted: true,
        ));
        $mesh->receivePlacementRequest($placement, 'new-ask', new PeerPlacementRequestDTO('chat', '7', 1));
        self::assertSame($operator ? ['new-ask'] : ['old-ask', 'new-ask'], array_column($mesh->outcomes, 0));
        foreach ($mesh->outcomes as [, $outcome]) {
            self::assertSame(DeliveryOutcome::Done, $outcome->outcome);
            self::assertInstanceOf(PeerPlacementVerdictDTO::class, $outcome->reply);
            self::assertSame('successor', $outcome->reply->nodeId);
        }
        self::assertCount($operator ? 1 : 0, $sink->notPlaced);
        self::assertSame([], $sink->placed);
    }

    public function testTheStoppedRestartLeavesTheSuccessorsNewStopPending(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $mesh->capabilities['successor'] = [self::SLOTS];
        $mesh->capabilities['new-target'] = [self::SLOTS];
        $topics = PlacementTopicsFixture::forPlacement($placement);
        $topics->hosted('successor', new HostedAgentsPicture([], null));
        $topics->hosted('new-target', new HostedAgentsPicture([], null));
        $placement->registry()->put(new PlacementRecord('chat', '7', self::HOST, PlacementState::Started,
            placementId: new PlacementId('leader', 1, 1)));
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        $oldStop = $mesh->sent[0][1];
        $placement->setHoldWake(static function (?string $agentId) use ($placement): void {
            if ($agentId === 'chat:7' && $placement->registry()->get($agentId) === null) {
                $placement->setHoldWake(null);
                $placement->placeAgentOnNode('chat', '7', 'successor');
                $placement->placeAgentOnNode('chat', '7', 'new-target');
            }
        });

        $mesh->completeRequest($oldStop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $oldStop->stoppedStatus()));
        self::assertSame([['chat', '7', 'another placement superseded the restart']], $sink->notPlaced);
        self::assertSame('successor', $placement->registry()->get('chat:7')?->nodeId);
        self::assertSame([self::HOST, 'successor', 'successor'], array_column($mesh->sent, 0));
        $newStop = $mesh->sent[2][1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $newStop);
        self::assertNotSame($oldStop->stopId, $newStop->stopId);
        $mesh->completeRequest($oldStop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $oldStop->stoppedStatus()));
        self::assertCount(3, $mesh->sent);
        $mesh->completeRequest($newStop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $newStop->stoppedStatus()));
        self::assertSame([self::HOST, 'successor', 'successor', 'new-target'], array_column($mesh->sent, 0));
        self::assertSame('new-target', $placement->registry()->get('chat:7')?->nodeId);
        self::assertCount(1, $sink->notPlaced);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testConfirmedCancellationLeavesANewTargetFromEitherRegistryNotification(bool $afterForget): void
    {
        [$placement, $mesh] = $this->fixture();
        $placement->registry()->put(new PlacementRecord('chat', '7', self::HOST, PlacementState::Started,
            placementId: new PlacementId('leader', 1, 1)));
        $mesh->capabilities['successor'] = [self::SLOTS];
        $placement->stopAgentOnNode('chat', '7', self::HOST);
        $placement->placeAgentOnNode('chat', '7', self::TARGET);
        $stop = $mesh->sent[0][1];
        $placement->setHoldWake(static function (?string $agentId) use ($placement, $afterForget): void {
            if ($agentId !== 'chat:7') {
                return;
            }
            $record = $placement->registry()->get($agentId);
            if ($afterForget ? $record === null : ($record?->state === PlacementState::Stopped && $record->nodeId === null)) {
                $placement->setHoldWake(null);
                $placement->placeAgentOnNode('chat', '7', 'successor');
            }
        });
        $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus()));
        self::assertSame('successor', $placement->registry()->get('chat:7')?->nodeId);
        $places = array_filter($mesh->sent, static fn (array $sent): bool => $sent[1] instanceof PeerPlaceAgentDTO);
        self::assertSame(['successor'], array_column($places, 0));
    }

    public function testExpiredStopRetriesTheExactOrderAndOnlyItsNewRequestCanSettleIt(): void
    {
        [$placement, $mesh] = $this->fixture();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        $stop = $mesh->sent[0][1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Expired));
        self::assertSame([[self::HOST, $stop], [self::HOST, $stop]], $mesh->sent);

        $accepted = new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus());
        $tracked = new ReflectionProperty(ClusterPlacement::class, 'peerStops')->getValue($placement)['chat:7'];
        $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        self::assertTrue($tracked->sent);
        $mesh->completeRequest($stop, $accepted);
        self::assertSame(self::HOST, $placement->registry()->get('chat:7')?->nodeId);

        $mesh->completeRequest($stop, $accepted, attempt: 1);
        self::assertSame(self::TARGET, $placement->registry()->get('chat:7')?->nodeId);
    }

    public function testStopRequestCannotSettleADifferentAddress(): void
    {
        [$placement, $mesh] = $this->fixture();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        $stop = $mesh->sent[0][1];
        $otherStop = new PeerStopAgentDTO('chat', 'other-index', $stop->authorityTerm, $stop->stopId, $stop->placementId);
        $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $otherStop->stoppedStatus()));
        self::assertSame(self::HOST, $placement->registry()->get('chat:7')?->nodeId);
        self::assertCount(1, $mesh->sent);
    }

    public function testTheRequestPortCanReturnAStopReplyImmediately(): void
    {
        [$placement, $mesh] = $this->fixture();
        $mesh->whenPositioned = static function (string $node, PeerDTO $frame) use ($mesh): void {
            if ($frame instanceof PeerStopAgentDTO) {
                $mesh->completeRequest($frame, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $frame->stoppedStatus()));
            }
        };
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        self::assertInstanceOf(PeerStopAgentDTO::class, $mesh->sent[0][1]);
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $mesh->sent[1][1]);
        self::assertSame(self::TARGET, $placement->registry()->get('chat:7')?->nodeId);
    }

    public function testLateNotDeliveredDoesNotClearTheSubmittedRejoinStop(): void
    {
        [$placement, $mesh] = $this->fixture(rejoinStops: true);
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        $stop = $mesh->sent[0][1];
        $tracked = new ReflectionProperty(ClusterPlacement::class, 'peerStops')->getValue($placement)['chat:7'];
        $joined = PlacementTopicsFixture::forPlacement($placement)->reconnect(self::HOST);
        $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        self::assertTrue($tracked->sent);
        self::assertSame($joined, $tracked->positionedSession->get());
        self::assertSame(self::HOST, $placement->registry()->get('chat:7')?->nodeId);
        $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus()), attempt: 1);
        FakePlacementMesh::hosted($placement, self::HOST, new HostedAgentsPicture([], null));
        $placement->tick(1001.0);
        self::assertSame(self::TARGET, $placement->registry()->get('chat:7')?->nodeId);
    }

    public function testLostLeadershipForgetsThePendingMove(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        $placement->onLostLeadership();
        $mesh->sent = [];

        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));

        self::assertSame([], $mesh->sent);
        self::assertSame([], $sink->placed);
    }

    public function testOldHostLeavingAfterStopDoesNotCancelTheNewPlacement(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));

        $placement->noteNodeOffline(self::HOST, 100.0);
        self::assertSame([], $sink->notPlaced);

        self::assertInstanceOf(PeerPlaceAgentDTO::class, $mesh->sent[1][1]);
        $order = $mesh->sent[1][1]->placementId;
        $placement->onAgentStatus(self::TARGET, PeerAgentStatusDTO::started('chat', '7', 3, $order, $order->term, workerStarted: true));
        self::assertSame([['chat', '7', self::TARGET]], $sink->placed);
    }

    public function testInPlaceRestartRetainsPlacementAcrossOldStopAndReportsFailure(): void
    {
        $mesh = new RestartTestMesh([self::HOST => [self::SLOTS]]);
        $placement = new ClusterPlacement(self::HOST, $mesh, new RestartTestExecutor());
        $mesh->receivePlaceRequest($placement, 'leader', new PeerPlaceAgentDTO('chat', '7', new PlacementId('leader', 0, 1)));
        $mesh->sent = [];

        $placement->beginInPlaceRestart('chat', '7');
        $placement->noteAgentStopped('chat', '7');
        self::assertSame([], $mesh->sent);
        $topics = PlacementTopicsFixture::forPlacement($placement);
        $frames = $topics->subscribe('leader');
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $frames[0]);
        self::assertInstanceOf(HostedAgentsPicture::class, $frames[0]->picture);
        self::assertSame('chat', $frames[0]->picture->agents[0]->agentType);
        $order = $placement->localPlacementId('chat:7');

        $placement->endInPlaceRestart('chat', '7', false, 'start refused');
        self::assertSame([], $mesh->sent);
        $after = array_slice($topics->frames('leader'), count($frames));
        self::assertCount(1, $after);
        self::assertInstanceOf(PeerTopicChangeDTO::class, $after[0]);
        self::assertInstanceOf(HostedAgentFailure::class, $after[0]->change->value);
        self::assertEquals($order, $after[0]->change->value->key->placementId);
        self::assertSame('start refused', $after[0]->change->value->reason);
    }

    public function testTruthSourceRefusalWinsOverAStopDuringRestart(): void
    {
        [$placement, $mesh, $sink] = $this->fixture();
        $placement->restartElsewhere('chat', '7', self::HOST, self::TARGET);
        $placement->registry()->put(new PlacementRecord('chat', '7', self::HOST, PlacementState::Refused));

        FakePlacementMesh::status($placement, self::HOST, PeerAgentStatusDTO::stopped('chat', '7'));

        self::assertSame(PlacementState::Refused, $placement->registry()->get('chat:7')?->state);
        self::assertCount(1, $mesh->sent);
        self::assertSame([['chat', '7', 'placement refused by the truth-source guard']], $sink->notPlaced);
    }

    private function endReplacementSession(ClusterPlacement $placement, RestartTestMesh $mesh): void
    {
        [$nodeId, $place] = $mesh->sent[1];
        self::assertSame(self::TARGET, $nodeId);
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $place);
        $mesh->silent = [self::TARGET];
        $placement->noteNodeOffline(self::TARGET, 1000.0);
        $mesh->completeRequest($place, new PeerRequestOutcome(DeliveryOutcome::Unknown));
        self::assertSame($place->placementId, $placement->registry()->get('chat:7')?->placementId);
    }

    /**
     * @param ?PlacementObserver $observer Observer whose degraded outcomes the test checks
     * @return array{ClusterPlacement, RestartTestMesh, RestartTestSink} Isolated placement harness
     */
    private function fixture(?PlacementObserver $observer = null, bool $rejoinStops = true): array
    {
        $mesh = new RestartTestMesh([
            self::HOST => [self::SLOTS],
            self::TARGET => [self::SLOTS],
        ]);
        $sink = new RestartTestSink();
        $placement = new ClusterPlacement('leader', $mesh, new RestartTestExecutor(), $observer, failoverGraceMs: 1000, restartSink: $sink);
        $topics = new PlacementTopicsFixture('leader', $placement, $rejoinStops);
        $placement->onBecameLeader(1000.0, term: 1);
        $topics->hosted(self::HOST, new HostedAgentsPicture([], null));
        $topics->hosted(self::TARGET, new HostedAgentsPicture([], null));
        $placement->tick(1000.0);
        $placement->placeAgentOnNode('chat', '7', self::HOST);
        $order = $mesh->sent[0][1];
        $mesh->completeRequest($order, new PeerRequestOutcome(DeliveryOutcome::Done,
            reply: PeerAgentStatusDTO::started('chat', '7', 1, $order->placementId, 1)));
        $mesh->sent = [];

        return [$placement, $mesh, $sink];
    }
}

/** Peer links and capabilities mutable at the stop boundary. */
final class RestartTestMesh implements PlacementMesh
{
    use PlacementRequestFixture;

    /** @var list<array{string, PeerDTO}> */
    public array $sent = [];

    /** @var list<string> Nodes whose link has gone silent */
    public array $silent = [];

    public ?Closure $onDelivered = null;

    public ?Closure $readingCapabilities = null;

    /** @param array<string, list<string>> $capabilities Node capabilities */
    public function __construct(public array $capabilities)
    {
    }

    public function sendToNode(string $nodeId, PeerDTO $frame): bool
    {
        $this->sent[] = [$nodeId, $frame];
        $linked = !in_array($nodeId, $this->silent, true);
        if (!$linked) {
            return false;
        }

        $this->onDelivered?->__invoke($nodeId, $frame);
        return true;
    }

    public function broadcastToNodes(PeerDTO $frame): void
    {
    }

    public function nodeCapabilities(string $nodeId): ?array
    {
        $this->readingCapabilities?->__invoke();
        return $this->capabilities[$nodeId] ?? null;
    }

    public function nodePlacementReading(string $nodeId): NodePlacementReading
    {
        return NodePlacementReading::Open;
    }

    public function onlineNodeIds(): array
    {
        return array_keys($this->capabilities);
    }

    public function afterRtWritesAnswered(Closure $then): void
    {
        $then();
    }
}

/** Local executor used only for capability and cost reads. */
final class RestartTestExecutor implements PlacementExecutor
{
    public function requiredCapabilities(string $agentType, ?string $agentIndex): array
    {
        return [];
    }

    public function placementProfile(string $agentType, ?string $agentIndex): ResourceProfile
    {
        return ResourceProfile::none();
    }

    /**
     * @param string $agentType Fixture input
     * @param ?string $agentIndex Fixture input
     * @param ?AgentStartSink $immediateStartSink Synchronous notification port for this call
     * @return ?int Fixture placement result
     */
    public function executePlacement(string $agentType, ?string $agentIndex, ?AgentStartSink $immediateStartSink = null): ?int
    {
        return 1;
    }

    public function placedWorkerId(string $agentType, ?string $agentIndex): ?int
    {
        return 1;
    }

    public function busyUntilMs(string $agentType, ?string $agentIndex): ?int
    {
        return null;
    }

    /**
     * @param string $agentType Fixture input
     * @param ?string $agentIndex Fixture input
     * @param ?Closure $stopped Fixture input
     * @param ?AgentStartSink $immediateStartSink Synchronous notification port for this call
     */
    public function revokePlacement(
        string $agentType,
        ?string $agentIndex,
        ?Closure $stopped = null,
        ?AgentStartSink $immediateStartSink = null,
    ): void
    {
        $stopped?->__invoke();
    }
}

/** Captures the final restart result sent to the master. */
final class RestartTestSink implements PlacementRestartSink
{
    /** @var list<array{string, ?string, string}> */
    public array $placed = [];

    /** @var list<array{string, ?string, string}> */
    public array $notPlaced = [];

    public ?Closure $afterRefusal = null;

    public function onRestartPlaced(string $agentType, ?string $agentIndex, string $nodeId): void
    {
        $this->placed[] = [$agentType, $agentIndex, $nodeId];
    }

    public function onRestartNotPlaced(string $agentType, ?string $agentIndex, string $reason): void
    {
        $this->notPlaced[] = [$agentType, $agentIndex, $reason];
        $this->afterRefusal?->__invoke();
    }
}
