<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Closure;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Exception\PlacementRetryRegistrationException;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Request\PeerRequests;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Topic\HostedAgentFailure;
use Hilos\Cluster\Peer\Topic\HostedAgentFailureKey;
use Hilos\Cluster\Peer\Topic\HostedAgentRemoval;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementDuty;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Hilos;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Tests\Fixtures\TimerRegistrationFixture;
use Hilos\Tests\Unit\Cluster\Peer\MembershipLeadershipFixture;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerNetwork;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerPipe;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerTransport;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

final class ClusterPlacementOrderOutcomeTest extends TestCase
{
    use MembershipLeadershipFixture;

    #[TestWith([DeliveryOutcome::NotDelivered])]
    #[TestWith([DeliveryOutcome::Expired])]
    #[TestWith([DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader])]
    public function testDeclinedAdmissionRestoresThePreviousReservation(DeliveryOutcome $delivery, ?DeliveryRefusalReason $reason = null): void
    {
        [$leader, $mesh] = $this->leader();
        $leader->placeAgentOnNode('render', '9', 'host');
        $first = $mesh->sent[0][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $first);
        $mesh->completeRequest($first, new PeerRequestOutcome(DeliveryOutcome::Done, reply: self::workerStarted($first)));
        $previous = $leader->registry()->get('render:9');
        self::assertTrue($previous->workerStarted);
        $capacity = $leader->registry()->capacityReleaseRevision();

        $leader->placeAgentOnNode('render', '9', 'host');
        $second = $mesh->sent[1][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $second);
        self::assertSame($second->placementId, $leader->registry()->get('render:9')?->placementId);
        $mesh->completeRequest($second, new PeerRequestOutcome($delivery, $reason));

        self::assertSame($previous, $leader->registry()->get('render:9'));
        self::assertSame($capacity, $leader->registry()->capacityReleaseRevision());
        self::assertCount(2, $mesh->sent, 'A request rejected before its handler ran needs no stop');
    }

    #[TestWith([PlacementState::Stopped, true])]
    #[TestWith([PlacementState::Stopped, false])]
    #[TestWith([PlacementState::Failed, true])]
    #[TestWith([PlacementState::Failed, false])]
    public function testTerminalPreviousOrderAndDeclinedAdmissionReleaseOneReservation(PlacementState $terminal, bool $statusFirst): void
    {
        [$leader, $mesh, $first, $second] = $this->replacement();
        $capacity = $leader->registry()->capacityReleaseRevision();
        $pending = $leader->registry()->get('render:9');
        $status = $terminal === PlacementState::Stopped
            ? PeerAgentStatusDTO::stopped('render', '9', $first->placementId, 7)
            : PeerAgentStatusDTO::failed('render', '9', 'worker unavailable', placementId: $first->placementId, authorityTerm: 7);
        $mesh->online = ['host'];
        new ReflectionProperty($leader, 'tickNow')->setValue($leader, 1000.0);
        $declined = new PeerRequestOutcome(DeliveryOutcome::Expired);
        if ($statusFirst) {
            $leader->onAgentStatus('host', $status);
            self::assertSame($pending, $leader->registry()->get('render:9'));
            self::assertSame($capacity, $leader->registry()->capacityReleaseRevision());
            $leader->onAgentStatus('host', self::workerStarted($first));
        }
        $mesh->completeRequest($second, $declined);
        $leader->onAgentStatus('host', $status);
        $leader->onAgentStatus('host', $status);
        $mesh->completeRequest($second, $declined);
        $failed = $leader->registry()->get('render:9');
        self::assertSame(PlacementState::Failed, $failed?->state);
        self::assertSame($second->placementId, $failed->placementId);
        self::assertSame("placement request expired on node 'host'", $failed->reason);
        self::assertSame($capacity + 1, $leader->registry()->capacityReleaseRevision());
        self::assertCount(2, $mesh->sent);
        $leader->tick(1100.0);
        $retry = $mesh->sent[2][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $retry);
        self::assertTrue($second->placementId->precedes($retry->placementId));
        self::assertSame($retry->placementId, $leader->registry()->get('render:9')?->placementId);
    }

    #[TestWith([PlacementState::Stopped, true, true])]
    #[TestWith([PlacementState::Stopped, true, false])]
    #[TestWith([PlacementState::Stopped, false, true])]
    #[TestWith([PlacementState::Stopped, false, false])]
    #[TestWith([PlacementState::Failed, true, true])]
    #[TestWith([PlacementState::Failed, true, false])]
    #[TestWith([PlacementState::Failed, false, true])]
    #[TestWith([PlacementState::Failed, false, false])]
    #[TestWith([PlacementState::Stopped, true, true, true])]
    #[TestWith([PlacementState::Stopped, false, true, true])]
    #[TestWith([PlacementState::Failed, true, true, true])]
    #[TestWith([PlacementState::Failed, false, true, true])]
    public function testAnIndependentlyConfirmedPreviousOrderKeepsItsOwnTerminalResult(
        PlacementState $terminal,
        bool $rejoin,
        bool $factFirst,
        bool $terminalBeforeDecline = false,
    ): void
    {
        [$leader, $mesh, $first, $second] = $this->replacement(workerStarted: $rejoin, rejoinBetweenOrders: $rejoin);
        $mesh->online = ['host'];
        new ReflectionProperty($leader, 'tickNow')->setValue($leader, 1000.0);
        $capacity = $leader->registry()->capacityReleaseRevision();
        $expired = new PeerRequestOutcome(DeliveryOutcome::Expired);
        if (!$factFirst) {
            $mesh->completeRequest($second, $expired);
        }
        $topics = PlacementTopicsFixture::forPlacement($leader);
        $topics->hosted('host', self::previousOrderReport($mesh, $first));
        $fact = new HostedAgentsChange($terminal === PlacementState::Stopped
            ? new HostedAgentRemoval('render', '9', $first->placementId)
            : new HostedAgentFailure(new HostedAgentFailureKey('render', '9', $first->placementId), 'worker unavailable', 7, true));
        if ($terminalBeforeDecline) {
            $topics->change('host', $fact);
            self::assertSame($capacity, $leader->registry()->capacityReleaseRevision());
        }
        if ($factFirst) {
            self::assertSame($second->placementId, $leader->registry()->get('render:9')?->placementId);
            $mesh->completeRequest($second, $expired);
        }
        if (!$terminalBeforeDecline) {
            $refusals = $leader->placementRefusals();
            self::assertCount(1, $refusals);
            self::assertSame("placement request expired on node 'host'", $refusals[0]->reason);
        }

        $topics->change('host', $fact);
        $topics->change('host', $fact);
        self::assertSame($capacity + 1, $leader->registry()->capacityReleaseRevision());
        $record = $leader->registry()->get('render:9');
        if ($terminal === PlacementState::Failed) {
            self::assertSame($first->placementId, $record?->placementId);
            self::assertSame('worker unavailable', $record->reason);
        } else {
            self::assertNull($record);
            $leader->tick(1100.0);
            self::assertNull($leader->registry()->get('render:9'));
            $refusals = $leader->placementRefusals();
            self::assertCount(1, $refusals);
            self::assertSame("placement request expired on node 'host'", $refusals[0]->reason);
        }
        self::assertSame(2, self::placeOrdersSent($mesh));
    }

    #[TestWith([false, true])]
    #[TestWith([true, true])]
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    public function testAnIdleStopWhileAdmissionIsOpenContinuesOnlyTheLiveDemand(bool $leaves, bool $demand): void
    {
        [$leader, $mesh, $first, $second] = $this->replacement(workerStarted: false);
        $mesh->online = ['host'];
        $capacity = $leader->registry()->capacityReleaseRevision();
        $wakes = [];
        if ($demand) {
            $leader->setHoldWake(static function (?string $agentId) use ($leader, &$wakes): void {
                if ($agentId !== null && $leader->registry()->get($agentId)?->workerStarted) {
                    $wakes[] = $agentId;
                }
            });
            $leader->requirePlacement('render', '9');
            $mesh->receivePlacementRequest($leader, 'caller', new PeerPlacementRequestDTO('render', '9', 7));
        }
        $leader->onAgentStatus('host', self::workerStarted($first));
        $leader->onAgentStatus('host', self::terminalStatus($first, PlacementState::Stopped));
        $target = 'host';
        if ($leaves) {
            $target = 'alternate';
            $mesh->online = $mesh->linked = [$target];
            $mesh->capabilities[$target] = ['slots=10'];
            $leader->noteNodeOffline('host', 1000.0);
        }
        $mesh->completeRequest($second, new PeerRequestOutcome(DeliveryOutcome::Expired));

        self::assertSame($capacity + 1, $leader->registry()->capacityReleaseRevision());
        self::assertSame([], $mesh->outcomes);
        self::assertSame([], $wakes);
        if (!$demand) {
            self::assertNull($leader->registry()->get('render:9'));
            self::assertSame(2, self::placeOrdersSent($mesh));
            return;
        }
        if ($leaves) {
            $leader->tick(1008.0);
        }
        self::assertSame(3, self::placeOrdersSent($mesh));
        [$node, $next] = $mesh->sent[array_key_last($mesh->sent)];
        self::assertSame($target, $node);
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $next);
        self::assertTrue($second->placementId->precedes($next->placementId));
        $mesh->completeRequest($next, new PeerRequestOutcome(DeliveryOutcome::Done, reply: self::workerStarted($next)));
        $placed = PeerPlacementVerdictDTO::placed('render', '9', $target)->withAuthorityTerm(7);
        self::assertEquals([['caller', new PeerRequestOutcome(DeliveryOutcome::Done, reply: $placed)]], $mesh->outcomes);
        self::assertSame(['render:9', 'render:9'], $wakes);
        self::assertSame($capacity + 1, $leader->registry()->capacityReleaseRevision());
    }

    #[TestWith([PlacementState::Stopped])]
    #[TestWith([PlacementState::Failed])]
    #[TestWith([PlacementState::Failed, true])]
    public function testASendExceptionKeepsThePreviousOrdersIndependentTerminal(PlacementState $terminal, bool $retryUnavailable = false): void
    {
        $mesh = new RestartTestMesh(['host' => ['slots=10']]);
        $leader = new ClusterPlacement('leader', $mesh, new FakePlacementExecutor());
        PlacementTopicsFixture::forPlacement($leader);
        $leader->onBecameLeader(1000.0, 7);
        FakePlacementMesh::hosted($leader, 'host', new HostedAgentsPicture([], null));
        $leader->tick(1000.0);
        $leader->placeAgentOnNode('render', '9', 'host');
        $first = $mesh->sent[0][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $first);
        $leader->onAgentStatus('host', PeerAgentStatusDTO::started('render', '9', 1, $first->placementId, 7));
        $capacity = $leader->registry()->capacityReleaseRevision();
        $sendFailure = new RuntimeException('Request could not be submitted');
        $mesh->onDelivered = static function (string $node, PeerDTO $frame) use ($leader, $first, $terminal, $sendFailure): void {
            if ($frame instanceof PeerPlaceAgentDTO) {
                $leader->onAgentStatus($node, self::workerStarted($first));
                $leader->onAgentStatus($node, self::terminalStatus($first, $terminal));
                self::assertSame($frame->placementId, $leader->registry()->get('render:9')?->placementId);
                throw $sendFailure;
            }
        };
        $registrationFailure = new RuntimeException('Retry timer temporarily unavailable');
        $registrations = 0;
        $loop = TimerRegistrationFixture::loop(static function () use (&$registrations, $registrationFailure, $retryUnavailable): void {
            if (++$registrations === 1 && $retryUnavailable) {
                throw $registrationFailure;
            }
        });
        new ReflectionProperty($leader, 'tickNow')->setValue($leader, 1000.0);
        $leader->attachEventLoop($loop);
        try {
            $leader->placeAgentOnNode('render', '9', 'host');
            self::fail('The named placement must propagate the original port exception');
        } catch (PlacementRetryRegistrationException $failure) {
            self::assertTrue($retryUnavailable);
            self::assertSame($registrationFailure, $failure->getPrevious()->getPrevious());
            self::assertSame($sendFailure, $failure->attemptFailure);
        } catch (RuntimeException $failure) {
            self::assertFalse($retryUnavailable);
            self::assertSame($sendFailure, $failure);
        } finally {
            $leader->detachEventLoop();
            $loop->close();
        }
        $record = $leader->registry()->get('render:9');
        if ($terminal === PlacementState::Failed) {
            self::assertSame($first->placementId, $record?->placementId);
            self::assertSame('worker unavailable', $record->reason);
            self::assertSame($retryUnavailable ? 2 : 1, $registrations);
        } else {
            self::assertNull($record);
            self::assertSame(0, $registrations);
        }
        self::assertSame($capacity + 1, $leader->registry()->capacityReleaseRevision());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testASecondDepartureNeedsAnotherReportBeforeAddingWorkerProof(bool $stopInFlight): void
    {
        [$leader, $mesh, $first, $second] = $this->replacement();
        $leader->noteNodeOffline('host', 1000.0);
        $mesh->completeRequest($second, new PeerRequestOutcome(DeliveryOutcome::Expired));
        $leader->noteNodeOnline('host', 1000.1);
        PlacementTopicsFixture::forPlacement($leader)->reconnect('host');
        FakePlacementMesh::hosted($leader, 'host', self::previousOrderReport($mesh, $first, workerStarted: false));
        $leader->tick(1000.1);
        self::assertSame(PlacementState::Placing, $leader->registry()->get('render:9')?->state);

        $stop = null;
        if ($stopInFlight) {
            $mesh->capabilities['target'] = ['slots=10'];
            $mesh->linked[] = 'target';
            $leader->restartElsewhere('render', '9', 'host', 'target', direct: true);
            $stop = $mesh->sent[array_key_last($mesh->sent)][1];
            self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
            self::assertSame($first->placementId, $stop->placementId);
        }
        $proof = self::workerStarted($first);
        $leader->noteNodeOffline('host', 1001.0);
        $leader->onAgentStatus('host', $proof);
        $this->assertWorkerProof($leader, $first, false);
        $leader->noteNodeOnline('host', 1001.1);
        PlacementTopicsFixture::forPlacement($leader)->reconnect('host');
        $leader->onAgentStatus('host', $proof);
        $this->assertWorkerProof($leader, $first, false);

        FakePlacementMesh::hosted($leader, 'host', self::previousOrderReport($mesh, $first));
        $this->assertWorkerProof($leader, $first, !$stopInFlight);
        if ($stop !== null) {
            self::assertSame($stop, $mesh->sent[array_key_last($mesh->sent)][1]);
            $mesh->answerStopRequest($stop);
            $leader->tick(1001.1);
            [$node, $replacement] = $mesh->sent[array_key_last($mesh->sent)];
            self::assertSame('target', $node);
            self::assertInstanceOf(PeerPlaceAgentDTO::class, $replacement);
            self::assertTrue($second->placementId->precedes($replacement->placementId));
        }
    }

    public function testTheDepartureWatermarkLetsANewOrderConfirmBeforeTheRejoinReport(): void
    {
        [$leader, $mesh, $first, $second] = $this->replacement();
        $mesh->completeRequest($second, new PeerRequestOutcome(DeliveryOutcome::Expired));
        PlacementTopicsFixture::forPlacement($leader)->reconnect('host');
        FakePlacementMesh::hosted($leader, 'host', self::previousOrderReport($mesh, $first));
        $leader->noteNodeOffline('host', 1000.0);
        self::assertSame($first->placementId, $leader->registry()->get('render:9')?->placementId);
        self::assertTrue($leader->registry()->get('render:9')->workerStarted);
        self::assertNull($leader->confirmedWorkerOrder('render:9', 'host'));

        $leader->noteNodeOnline('host', 1000.1);
        PlacementTopicsFixture::forPlacement($leader)->reconnect('host');
        $leader->onAgentStatus('host', PeerAgentStatusDTO::stopped('render', '9', $first->placementId, 7));
        self::assertNull($leader->registry()->get('render:9'));
        FakePlacementMesh::hosted($leader, 'host', new HostedAgentsPicture([], null));
        $leader->placeAgentOnNode('render', '9', 'host');
        $third = $mesh->sent[array_key_last($mesh->sent)][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $third);
        self::assertTrue($second->placementId->precedes($third->placementId));
        $leader->onAgentStatus('host', PeerAgentStatusDTO::started('render', '9', 1, $third->placementId, 7));
        $leader->placeAgentOnNode('render', '9', 'host');
        $fourth = $mesh->sent[array_key_last($mesh->sent)][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $fourth);
        $mesh->completeRequest($fourth, new PeerRequestOutcome(DeliveryOutcome::Expired));

        $leader->onAgentStatus('host', self::workerStarted($third));
        $this->assertWorkerProof($leader, $third, true);
        FakePlacementMesh::hosted($leader, 'host', self::previousOrderReport($mesh, $first));
        $this->assertWorkerProof($leader, $third, true);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function testInPlaceRestartWithdrawsTheWorkerProofAcrossDeclinedAdmission(bool $statusFirst, bool $rejoining = false): void
    {
        [$leader, $mesh] = $this->leader();
        $reader = PlacementTopicsFixture::forPlacement($leader);
        $hostMesh = new FakePlacementMesh(['host' => ['slots=10']], linked: ['leader']);
        $host = new ClusterPlacement('host', $hostMesh, new FakePlacementExecutor());
        $publisher = PlacementTopicsFixture::forPlacement($host);
        $leader->placeAgentOnNode('render', '9', 'host');
        $first = $mesh->sent[0][1];
        $hostMesh->receivePlaceRequest($host, 'leader', $first);
        $admitted = $hostMesh->placeOutcomes[0][1];
        self::assertFalse($admitted->reply->workerStarted);
        $publisher->subscribe('leader');
        $reader->hosted('host', $host->hostedAgentsPicture());
        $mesh->completeRequest($first, $admitted);
        $host->noteAgentStarted('render', '9', placementId: $first->placementId);
        $worker = array_last($publisher->frames('leader'));
        self::assertInstanceOf(PeerTopicChangeDTO::class, $worker);
        $reader->change('host', $worker->change);
        $this->assertWorkerProof($leader, $first, true);

        $leader->placeAgentOnNode('render', '9', 'host');
        $second = $mesh->sent[1][1];
        $released = $leader->registry()->capacityReleaseRevision();
        $expired = new PeerRequestOutcome(DeliveryOutcome::Expired);
        if (!$statusFirst) {
            $mesh->completeRequest($second, $expired);
            $this->assertWorkerProof($leader, $first, true);
        }
        if ($rejoining) {
            $leader->noteNodeOffline('host', 1000.0);
            $leader->noteNodeOnline('host', 1000.1);
            $reader->reconnect('host');
        }
        $host->beginInPlaceRestart('render', '9');
        $withdrawn = array_last($publisher->frames('leader'));
        self::assertInstanceOf(PeerTopicChangeDTO::class, $withdrawn);
        self::assertEquals($first->placementId, $withdrawn->change->value->placementId);
        self::assertFalse($withdrawn->change->value->workerStarted);
        if ($rejoining) {
            $reader->hosted('host', $host->hostedAgentsPicture());
        } else {
            $reader->change('host', $withdrawn->change);
        }
        if ($statusFirst) {
            self::assertSame($second->placementId, $leader->registry()->get('render:9')?->placementId);
            $mesh->completeRequest($second, $expired);
            $reader->hosted('host', $host->hostedAgentsPicture());
            $leader->tick(1000.1);
        }
        $this->assertWorkerProof($leader, $first, false);
        self::assertSame($released, $leader->registry()->capacityReleaseRevision());

        $host->noteAgentStarted('render', '9', placementId: $first->placementId);
        $worker = array_last($publisher->frames('leader'));
        self::assertInstanceOf(PeerTopicChangeDTO::class, $worker);
        $reader->change('host', $worker->change);
        $this->assertWorkerProof($leader, $first, true);
        self::assertCount(1, $hostMesh->placeOutcomes);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testPreviousWorkerProofSurvivesDeclinedAdmission(bool $statusFirst): void
    {
        [$leader, $mesh, $first, $second] = $this->replacement(workerStarted: false);
        $proof = self::workerStarted($first);
        if ($statusFirst) {
            $leader->onAgentStatus('host', $proof);
            self::assertSame($second->placementId, $leader->registry()->get('render:9')?->placementId);
        }
        $mesh->completeRequest($second, new PeerRequestOutcome(DeliveryOutcome::Expired));
        if (!$statusFirst) {
            $leader->onAgentStatus('host', $proof);
        }
        self::assertSame($first->placementId, $leader->confirmedWorkerOrder('render:9', 'host'));
        self::assertCount(2, $mesh->sent);
    }

    #[TestWith([false, true])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    public function testADepartedHostNeedsAnExactRejoinToAddWorkerProof(bool $alreadyConfirmed, bool $statusFirst): void
    {
        [$leader, $mesh, $first, $second] = $this->replacement(workerStarted: $alreadyConfirmed);
        $leader->noteNodeOffline('host', 1000.0);
        $started = self::workerStarted($first);
        if ($statusFirst) {
            $leader->onAgentStatus('host', $started);
        }
        $mesh->completeRequest($second, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        if (!$statusFirst) {
            $leader->onAgentStatus('host', $started);
        }
        self::assertSame($alreadyConfirmed, $leader->registry()->get('render:9')->workerStarted);
        self::assertNull($leader->confirmedWorkerOrder('render:9', 'host'));

        $leader->noteNodeOnline('host', 1000.1);
        PlacementTopicsFixture::forPlacement($leader)->reconnect('host');
        $leader->onAgentStatus('host', $started);
        self::assertNull($leader->confirmedWorkerOrder('render:9', 'host'));

        FakePlacementMesh::hosted($leader, 'host', self::previousOrderReport($mesh, $first));
        $leader->tick(1000.1);
        self::assertSame($first->placementId, $leader->confirmedWorkerOrder('render:9', 'host'));
        self::assertSame(2, self::placeOrdersSent($mesh));
    }

    #[TestWith([false, 'between orders'])]
    #[TestWith([true, 'between orders'])]
    #[TestWith([false, 'unrelated'])]
    #[TestWith([false, 'before both'])]
    public function testAHostedSnapshotBetweenOrdersJudgesOnlyTheRollbackBasis(bool $reportsPrevious, string $correlation): void
    {
        [$leader, $mesh] = $this->leader();
        $topics = PlacementTopicsFixture::forPlacement($leader);
        $leader->placeAgentOnNode('render', '9', 'host');
        $first = $mesh->sent[0][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $first);
        $mesh->completeRequest($first, new PeerRequestOutcome(DeliveryOutcome::Done,
            reply: PeerAgentStatusDTO::started('render', '9', 1, $first->placementId, 7)));
        $lost = $correlation === 'between orders' && !$reportsPrevious;
        $mesh->sent = [];
        if ($correlation === 'between orders') {
            $leader->noteNodeOffline('host', 1000.0);
            $leader->noteNodeOnline('host', 1000.1);
            $topics->reconnect('host');
            $picture = $reportsPrevious ? self::previousOrderReport($mesh, $first) : new HostedAgentsPicture([], null);
            $topics->hosted('host', $picture);
            $leader->tick(1000.1);
        }
        if (!$lost) {
            $leader->placeAgentOnNode('render', '9', 'host');
        }
        if ($correlation === 'unrelated') {
            $topics->hosted('neighbor', new HostedAgentsPicture([], null));
        }
        $second = $mesh->sent[0][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $second);
        self::assertSame($second->placementId, $leader->registry()->get('render:9')?->placementId);
        $mesh->completeRequest($second, new PeerRequestOutcome(DeliveryOutcome::Expired));

        $current = $leader->registry()->get('render:9');
        self::assertSame($lost ? $second->placementId : $first->placementId, $current?->placementId);
        self::assertSame($lost ? PlacementState::Failed : PlacementState::Started, $current->state);
        self::assertSame($reportsPrevious, $current->workerStarted);
        self::assertCount(1, $mesh->sent);
    }

    public function testRollbackAnswersPeerAndLocalDemandForTheRestoredWorker(): void
    {
        [$leader, $mesh, $first, $second] = $this->replacement();
        $mesh->receivePlacementRequest($leader, 'caller', new PeerPlacementRequestDTO('render', '9', 7));
        $leader->requirePlacement('render', '9');
        $wakes = [];
        $leader->setHoldWake(static function (?string $agentId) use (&$wakes): void {
            $wakes[] = $agentId;
        });
        $expired = new PeerRequestOutcome(DeliveryOutcome::Expired);
        $mesh->completeRequest($second, $expired);
        $mesh->completeRequest($second, $expired);

        $placed = PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm(7);
        self::assertEquals([['caller', new PeerRequestOutcome(DeliveryOutcome::Done, reply: $placed)]], $mesh->outcomes);
        self::assertSame(['render:9', 'render:9'], $wakes);
        self::assertSame($first->placementId, $leader->confirmedWorkerOrder('render:9', 'host'));
        self::assertCount(3, $mesh->sent);
    }

    public function testAReentrantDepartureSuspendsTheRestOfTheRollbackAnswers(): void
    {
        [$leader, $mesh, $first, $second] = $this->replacement();
        [, $session] = $this->requestSession();
        $answers = [];
        $firstReply = new PeerRequestReply(static function (PeerRequestOutcome $outcome) use (&$answers, $leader, $session): void {
            $answers[] = $outcome;
            $session->releaseDeferredReplies();
            $leader->noteNodeOffline('host', 1000.0);
        });
        $withdrawn = new PeerRequestReply(static function (PeerRequestOutcome $outcome) use (&$answers): void {
            $answers[] = $outcome;
        }, $session->deferredReplies);
        foreach ([$firstReply, $withdrawn] as $reply) {
            $leader->onPlacementRequest('caller', new PeerPlacementRequestDTO('render', '9', 7), $reply);
            $reply->returned();
        }
        $mesh->receivePlacementRequest($leader, 'other', new PeerPlacementRequestDTO('render', '9', 7));
        $leader->requirePlacement('render', '9');
        $mesh->completeRequest($second, new PeerRequestOutcome(DeliveryOutcome::Expired));
        $placed = new PeerRequestOutcome(DeliveryOutcome::Done, reply: PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm(7));
        self::assertEquals([$placed], $answers);
        self::assertSame([], $mesh->outcomes);
        self::assertCount(2, $mesh->sent);

        $mesh->receivePlacementRequest($leader, 'new caller', new PeerPlacementRequestDTO('render', '9', 7));
        $leader->onAgentStatus('host', self::workerStarted($first));
        self::assertSame([], $mesh->outcomes);

        $leader->noteNodeOnline('host', 1000.1);
        PlacementTopicsFixture::forPlacement($leader)->reconnect('host');
        $wakes = [];
        $leader->setHoldWake(static function (?string $agentId) use (&$wakes): void {
            $wakes[] = $agentId;
        });
        $report = self::previousOrderReport($mesh, $first);
        FakePlacementMesh::hosted($leader, 'host', $report);
        FakePlacementMesh::hosted($leader, 'host', $report);
        $leader->tick(1000.1);
        self::assertEquals([$placed], $answers);
        self::assertEquals([['other', $placed], ['new caller', $placed]], $mesh->outcomes);
        self::assertSame(['render:9'], $wakes);
        foreach ($mesh->sent as [$nodeId, $frame]) {
            self::assertNotInstanceOf(PeerStopAgentDTO::class, $frame);
        }
        self::assertSame(2, self::placeOrdersSent($mesh));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testARejoinWakeCanRetireTheExactReservationBeforeTheNextReply(bool $idleStop): void
    {
        [$leader, $mesh, $first, $second] = $this->replacement();
        $mesh->online = ['host'];
        $capacity = $leader->registry()->capacityReleaseRevision();
        $leader->requirePlacement('render', '9');
        $mesh->receivePlacementRequest($leader, 'caller', new PeerPlacementRequestDTO('render', '9', 7));
        $leader->noteNodeOffline('host', 1000.0);
        $mesh->completeRequest($second, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        $placed = new PeerRequestOutcome(DeliveryOutcome::Done, reply: PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm(7));
        $mesh->receivePlacementRequest($leader, 'new caller', new PeerPlacementRequestDTO('render', '9', 7));
        self::assertSame([], $mesh->outcomes);

        $leader->noteNodeOnline('host', 1000.1);
        $topics = PlacementTopicsFixture::forPlacement($leader);
        $topics->reconnect('host');
        $wakes = [];
        $leader->setHoldWake(static function (?string $agentId) use ($leader, $topics, $first, $idleStop, &$wakes): void {
            $wakes[] = $agentId;
            if ($wakes === ['render:9']) {
                if ($idleStop) {
                    $topics->removed('host', new HostedAgentRemoval('render', '9', $first->placementId));
                } else {
                    $leader->placeAgentOnNode('render', '9', 'host');
                }
            }
        });
        FakePlacementMesh::hosted($leader, 'host', self::previousOrderReport($mesh, $first));
        $leader->tick(1000.1);
        $leader->tick(1000.1);
        $replacement = $mesh->sent[array_key_last($mesh->sent)][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $replacement);
        $placementWakes = $idleStop ? ['render:9', 'render:9', null, 'render:9'] : ['render:9', 'render:9'];
        self::assertSame($placementWakes, $wakes);
        self::assertSame([], $mesh->outcomes);
        self::assertSame($idleStop ? $capacity + 1 : $capacity, $leader->registry()->capacityReleaseRevision());

        $mesh->completeRequest($replacement, new PeerRequestOutcome(DeliveryOutcome::Done, reply: self::workerStarted($replacement)));
        self::assertEquals([['caller', $placed], ['new caller', $placed]], $mesh->outcomes);
        self::assertSame([...$placementWakes, 'render:9'], $wakes);
        self::assertSame($replacement->placementId, $leader->confirmedWorkerOrder('render:9', 'host'));
        self::assertSame(3, self::placeOrdersSent($mesh));
    }

    public function testTheUnansweredReplyWaitsForAnotherRejoinAfterASecondDeparture(): void
    {
        [$leader, $mesh, $first, $second] = $this->replacement();
        $leader->requirePlacement('render', '9');
        $mesh->receivePlacementRequest($leader, 'caller', new PeerPlacementRequestDTO('render', '9', 7));
        $leader->noteNodeOffline('host', 1000.0);
        $mesh->completeRequest($second, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        $leader->noteNodeOnline('host', 1000.1);
        PlacementTopicsFixture::forPlacement($leader)->reconnect('host');
        $leader->setHoldWake(static function (?string $agentId) use ($leader): void {
            if ($agentId === 'render:9') {
                $leader->setHoldWake(null);
                $leader->noteNodeOffline('host', 1000.2);
                PlacementTopicsFixture::forPlacement($leader)->reconnect('host');
                $leader->noteNodeOnline('host', 1000.3);
            }
        });
        FakePlacementMesh::hosted($leader, 'host', self::previousOrderReport($mesh, $first));
        $leader->tick(1000.1);
        self::assertSame([], $mesh->outcomes);

        $report = self::previousOrderReport($mesh, $first);
        FakePlacementMesh::hosted($leader, 'host', $report);
        FakePlacementMesh::hosted($leader, 'host', $report);
        $leader->tick(1000.3);
        $placed = PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm(7);
        self::assertEquals([['caller', new PeerRequestOutcome(DeliveryOutcome::Done, reply: $placed)]], $mesh->outcomes);
        self::assertSame(2, self::placeOrdersSent($mesh));
    }

    public function testRepeatedNamedDemandStillRetriesWhenNoOrderWasAdmitted(): void
    {
        [$leader, $mesh] = $this->leader();
        $leader->placeAgentOnNode('render', '9', 'host');
        $leader->placeAgentOnNode('render', '9', 'host');
        $capacity = $leader->registry()->capacityReleaseRevision();
        $mesh->online = ['host'];
        new ReflectionProperty($leader, 'tickNow')->setValue($leader, 1000.0);
        $submitted = $mesh->sent;
        [$requests, $session] = $this->requestSession();
        foreach ($submitted as [$nodeId, $place]) {
            self::assertSame('host', $nodeId);
            self::assertInstanceOf(PeerPlaceAgentDTO::class, $place);
            $pending = $requests->open($session, static fn (PeerRequestOutcome $outcome) => $mesh->completeRequest($place, $outcome));
            $requests->settle($session, $pending->id, new PeerRequestOutcome(DeliveryOutcome::Expired));
        }

        self::assertSame(PlacementState::Placing, $leader->registry()->get('render:9')?->state);
        $requests->advance();
        $failed = $leader->registry()->get('render:9');
        self::assertSame(PlacementState::Failed, $failed?->state);
        self::assertSame("placement request expired on node 'host'", $failed->reason);
        self::assertSame($capacity, $leader->registry()->capacityReleaseRevision());
        self::assertCount(1, $submitted);
        $leader->tick(1100.0);
        self::assertCount(2, $mesh->sent);
        [$nodeId, $retry] = $mesh->sent[1];
        self::assertSame('host', $nodeId);
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $retry);
        self::assertTrue($place->placementId->precedes($retry->placementId));
        self::assertSame($retry->placementId, $leader->registry()->get('render:9')?->placementId);
    }

    public function testHandlerFailureDiagnosesAndRevokesTheExactOrderBeforeRetry(): void
    {
        [$leader, $mesh] = $this->leader();
        $leader->placeAgentOnNode('render', '9', 'host');
        $place = $mesh->sent[0][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $place);
        new ReflectionProperty($leader, 'tickNow')->setValue($leader, 1000.0);
        $mesh->completeRequest($place, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed));
        $failed = $leader->registry()->get('render:9');
        self::assertSame(PlacementState::Failed, $failed?->state);
        self::assertSame($place->placementId, $failed->placementId);
        self::assertSame("placement handler failed on node 'host'", $failed->reason);
        $stop = $mesh->sent[1][1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        self::assertSame($place->placementId, $stop->placementId);

        $mesh->online = ['host'];
        $leader->tick(1100.0);
        $retry = $mesh->sent[2][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $retry);
        self::assertTrue($place->placementId->precedes($retry->placementId));
        self::assertSame($retry->placementId, $leader->registry()->get('render:9')?->placementId);
    }

    public function testADeferredAdmissionFailureReportsItsDiagnosisWhenRetryRegistrationFails(): void
    {
        [$leader, $mesh] = $this->leader();
        $leader->placeAgentOnNode('render', '9', 'host');
        $place = $mesh->sent[0][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $place);
        $mesh->receivePlacementRequest($leader, 'caller', new PeerPlacementRequestDTO('render', '9', 7));
        self::assertSame([], $mesh->outcomes);

        $registrations = 0;
        $loop = TimerRegistrationFixture::loop(static function () use (&$registrations): void {
            if (++$registrations === 1) {
                throw new RuntimeException('Retry timer temporarily unavailable');
            }
        });
        new ReflectionProperty($leader, 'tickNow')->setValue($leader, 1000.0);
        $leader->attachEventLoop($loop);
        try {
            $mesh->completeRequest($place, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            $verdict = PeerPlacementVerdictDTO::notPlaced('render', '9', PlacementState::Failed, "peer send refused for node 'host'")
                ->withAuthorityTerm(7);
            self::assertEquals([['caller', new PeerRequestOutcome(DeliveryOutcome::Done, reply: $verdict)]], $mesh->outcomes);
            self::assertSame(2, $registrations);
        } finally {
            $leader->detachEventLoop();
            $loop->close();
        }
    }

    public function testADeferredOutcomeCannotUndoASeparateFailureOfTheSameOrder(): void
    {
        [$leader, $mesh] = $this->leader();
        $leader->placeAgentOnNode('render', '9', 'host');
        $place = $mesh->sent[0][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $place);
        $leader->onAgentStatus('host', PeerAgentStatusDTO::failed(
            'render', '9', 'worker unavailable', placementId: $place->placementId, authorityTerm: 7,
        ));
        $failed = $leader->registry()->get('render:9');
        self::assertSame(PlacementState::Failed, $failed?->state);

        $mesh->completeRequest($place, new PeerRequestOutcome(DeliveryOutcome::Done, reply: self::workerStarted($place)));
        self::assertSame($failed, $leader->registry()->get('render:9'));
        self::assertCount(1, $mesh->sent);
    }

    #[TestWith([true, false])]
    #[TestWith([true, true])]
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    public function testRejoinJudgesThePendingOrderOnEitherSideOfAnUnknownOutcome(bool $hosted, bool $reportFirst): void
    {
        [$leader, $mesh] = $this->leader();
        $leader->placeAgentOnNode('render', '9', 'host');
        $place = $mesh->sent[0][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $place);
        $pending = $leader->registry()->get('render:9');
        $capacity = $leader->registry()->capacityReleaseRevision();
        [$requests, $session] = $this->requestSession();
        $written = $requests->open($session, static function (PeerRequestOutcome $outcome) use ($mesh, $place): void {
            self::assertSame(DeliveryOutcome::Unknown, $outcome->outcome);
            $mesh->completeRequest($place, $outcome);
        });
        $written->sequence = 2;
        $requests->end($session, $written->sequence);
        if (!$reportFirst) {
            $requests->advance();
            self::assertSame($pending, $leader->registry()->get('render:9'));
        }

        $mesh->online = ['host'];
        $leader->noteNodeOffline('host', 1000.0);
        $leader->noteNodeOnline('host', 1000.1);
        PlacementTopicsFixture::forPlacement($leader)->reconnect('host');
        $entries = $hosted ? [new PeerPlacedAgentEntry('render', '9', $place->placementId, PlacementState::Started, workerStarted: true)] : [];
        FakePlacementMesh::hosted($leader, 'host', new HostedAgentsPicture($entries, null));
        $leader->tick(1000.1);
        $current = $leader->registry()->get('render:9');
        $requests->advance();
        self::assertSame($current, $leader->registry()->get('render:9'));
        self::assertSame($hosted ? PlacementState::Started : PlacementState::Placing, $current?->state);
        self::assertSame($hosted, $current->workerStarted);
        self::assertSame($hosted, $place->placementId->equals($current->placementId));
        self::assertSame($capacity + ($hosted ? 0 : 1), $leader->registry()->capacityReleaseRevision());
        self::assertSame($hosted ? 1 : 2, self::placeOrdersSent($mesh));
        foreach ($mesh->sent as [, $frame]) {
            self::assertNotInstanceOf(PeerStopAgentDTO::class, $frame);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAReportCoveringBothOrdersKeepsThePreviousWorkerAcrossAnExpiredOutcome(bool $reportFirst): void
    {
        [$leader, $mesh, $first, $second] = $this->replacement(workerStarted: false);
        $hostMesh = new FakePlacementMesh(['host' => ['slots=10']], linked: ['leader']);
        $host = new ClusterPlacement('host', $hostMesh, new FakePlacementExecutor());
        $hostMesh->receivePlaceRequest($host, 'leader', $first);
        $host->noteAgentStarted('render', '9', placementId: $first->placementId);
        $mesh->receivePlacementRequest($leader, 'caller', new PeerPlacementRequestDTO('render', '9', 7));
        $capacity = $leader->registry()->capacityReleaseRevision();
        PlacementTopicsFixture::forPlacement($leader)->reconnect('host');
        $report = $host->hostedAgentsPicture();
        self::assertInstanceOf(HostedAgentsPicture::class, $report);
        [$requests, $session] = $this->requestSession();
        $written = $requests->open($session, static function (PeerRequestOutcome $outcome) use ($mesh, $second): void {
            $mesh->completeRequest($second, $outcome);
        });
        $requests->settle($session, $written->id, new PeerRequestOutcome(DeliveryOutcome::Expired));
        if ($reportFirst) {
            FakePlacementMesh::hosted($leader, 'host', $report);
            self::assertSame($second->placementId, $leader->registry()->get('render:9')?->placementId);
            self::assertSame([], $mesh->outcomes);
        }
        $requests->advance();
        FakePlacementMesh::hosted($leader, 'host', $report);
        $requests->advance();
        $leader->tick(1000.0);

        $this->assertWorkerProof($leader, $first, true);
        self::assertSame($capacity, $leader->registry()->capacityReleaseRevision());
        foreach ($mesh->sent as [, $frame]) {
            self::assertNotInstanceOf(PeerStopAgentDTO::class, $frame);
        }
        $placed = new PeerRequestOutcome(DeliveryOutcome::Done, reply: PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm(7));
        self::assertEquals([['caller', $placed]], $mesh->outcomes);
        self::assertSame(2, self::placeOrdersSent($mesh));
    }

    #[TestWith([DeliveryOutcome::Done])]
    #[TestWith([DeliveryOutcome::Refused])]
    public function testAReportOfThePreviousWorkerDoesNotOverrideAFailedPlaceHandler(DeliveryOutcome $delivery): void
    {
        [$leader, $mesh, $first, $second] = $this->replacement();
        PlacementTopicsFixture::forPlacement($leader)->reconnect('host');
        FakePlacementMesh::hosted($leader, 'host', self::previousOrderReport($mesh, $first));
        self::assertSame($second->placementId, $leader->registry()->get('render:9')?->placementId);

        $handlerFailed = $delivery === DeliveryOutcome::Refused;
        $outcome = $handlerFailed
            ? new PeerRequestOutcome($delivery, DeliveryRefusalReason::HandlerFailed)
            : new PeerRequestOutcome($delivery, reply: PeerAgentStatusDTO::failed(
                'render', '9', 'worker unavailable', placementId: $second->placementId, authorityTerm: 7,
            ));
        $mesh->completeRequest($second, $outcome);
        $record = $leader->registry()->get('render:9');
        self::assertSame($second->placementId, $record?->placementId);
        self::assertSame(PlacementState::Failed, $record->state);
        self::assertSame($handlerFailed ? "placement handler failed on node 'host'" : 'worker unavailable', $record->reason);
        if ($handlerFailed) {
            $stop = $mesh->sent[array_key_last($mesh->sent)][1];
            self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
            self::assertSame($second->placementId, $stop->placementId);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([true, PlacementState::Stopped])]
    #[TestWith([true, PlacementState::Failed])]
    #[TestWith([true, PlacementState::Stopped, true])]
    #[TestWith([true, PlacementState::Failed, true])]
    public function testRejoinWithTheOldOrderWaitsForItsWorkerAndWritesBeforeReplacing(
        bool $reportFirst,
        ?PlacementState $terminal = null,
        bool $refuseReplacement = false,
    ): void {
        [$leader, $mesh, $localExecutor] = $this->leader();
        $hostMesh = new FakePlacementMesh(['host' => ['slots=10']], linked: ['leader']);
        $executor = new FakePlacementExecutor();
        $host = new ClusterPlacement('host', $hostMesh, $executor);
        $publisher = PlacementTopicsFixture::forPlacement($host);
        $reader = PlacementTopicsFixture::forPlacement($leader);
        $leader->placeAgentOnNode('render', '9', 'host');
        $first = $mesh->sent[0][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $first);
        $hostMesh->receivePlaceRequest($host, 'leader', $first);
        $publisher->subscribe('leader');
        $reader->hosted('host', $host->hostedAgentsPicture());
        $host->noteAgentStarted('render', '9', placementId: $first->placementId);
        $proof = array_last($publisher->frames('leader'));
        self::assertInstanceOf(PeerTopicChangeDTO::class, $proof);
        self::assertTrue($proof->change->value->workerStarted);
        $reader->change('host', $proof->change);
        $leader->tick(1000.0);

        $leader->placeAgentOnNode('render', '9', 'host');
        $second = $mesh->sent[1][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $second);
        [$requests, $session] = $this->requestSession();
        $outcomes = [];
        $written = $requests->open($session, static function (PeerRequestOutcome $outcome) use (&$outcomes, $mesh, $second): void {
            $outcomes[] = $outcome->outcome;
            $mesh->completeRequest($second, $outcome);
        });
        $written->sequence = 2;
        $mesh->online = $mesh->linked = [];
        $leader->noteNodeOffline('host', 1000.0);
        $requests->end($session, $written->sequence);
        if (!$reportFirst) {
            $requests->advance();
            self::assertSame([DeliveryOutcome::Unknown], $outcomes);
        }
        $pending = $leader->registry()->get('render:9');
        self::assertSame($second->placementId, $pending?->placementId);
        // The first order's queued outcome leaves the newer order alone.
        $mesh->completeRequest($first, $hostMesh->placeOutcomes[0][1]);
        self::assertSame($pending, $leader->registry()->get('render:9'));

        $mesh->online = $mesh->linked = ['host'];
        $leader->noteNodeOnline('host', 1000.1);
        PlacementTopicsFixture::forPlacement($leader)->reconnect('host');
        $report = $host->hostedAgentsPicture();
        self::assertInstanceOf(HostedAgentsPicture::class, $report);
        self::assertCount(1, $report->agents);
        self::assertSame($first->placementId, $report->agents[0]->placementId);

        $mesh->sent = [];
        $capacity = $leader->registry()->capacityReleaseRevision();
        FakePlacementMesh::hosted($leader, 'host', $report);
        if ($terminal !== null) {
            self::assertSame($pending, $leader->registry()->get('render:9'));
            if ($terminal === PlacementState::Stopped) {
                $host->noteAgentStopped('render', '9');
            } else {
                $host->noteAgentStartFailed('render', '9', 'worker unavailable', placementId: $first->placementId);
            }
            $terminalFrame = array_last($publisher->frames('leader'));
            self::assertInstanceOf(PeerTopicChangeDTO::class, $terminalFrame);
            self::assertInstanceOf($terminal === PlacementState::Stopped ? HostedAgentRemoval::class : HostedAgentFailure::class,
                $terminalFrame->change->value);
            $reader->change('host', $terminalFrame->change);
            $reader->hosted('host', $host->hostedAgentsPicture());
            self::assertSame($pending, $leader->registry()->get('render:9'));
            self::assertSame([], $mesh->sent);
        }
        if ($refuseReplacement) {
            $leader->requirePlacement('render', '9');
            $mesh->receivePlacementRequest($leader, 'caller', new PeerPlacementRequestDTO('render', '9', 7));
            $mesh->capabilities['leader'] = ['slots=10'];
            $mesh->online = ['leader'];
            $localExecutor->failWith = new RuntimeException('worker could not start');
            new ReflectionProperty($leader, 'tickNow')->setValue($leader, 1000.1);
        }
        $cluster = Hilos::$cluster;
        $sink = new FakePlacementVerdictSink();
        try {
            if ($refuseReplacement) {
                Hilos::$cluster = new ClusterContext();
                Hilos::$cluster->registerPlacementVerdictSink($sink);
            }
            $requests->advance();
            $leader->tick(1000.1);
            $leader->tick(1000.1);
        } finally {
            Hilos::$cluster = $cluster;
        }
        self::assertSame([DeliveryOutcome::Unknown], $outcomes);
        if ($refuseReplacement) {
            $failed = $leader->registry()->get('render:9');
            self::assertSame(PlacementState::Failed, $failed->state);
            self::assertSame('leader', $failed->nodeId);
            self::assertTrue($second->placementId->precedes($failed->placementId));
            self::assertSame('worker could not start', $failed->reason);
            self::assertSame($failed->reason, $leader->placementRefusals()[0]->reason);
            self::assertSame($failed, $leader->placementSnapshot()?->records[0]);
            self::assertSame($capacity + 2, $leader->registry()->capacityReleaseRevision());
            $diagnosis = PeerPlacementVerdictDTO::notPlaced('render', '9', PlacementState::Failed, 'worker could not start');
            self::assertEquals([['caller', $diagnosis->withAuthorityTerm(7)]], $mesh->sent);
            self::assertEquals([['caller', new PeerRequestOutcome(DeliveryOutcome::Done, reply: $diagnosis->withAuthorityTerm(7))]],
                $mesh->outcomes);
            self::assertSame([['render', '9', 'failed: worker could not start']], $sink->notPlaced);
            $leader->noteNodeOnline('host', 1000.2);
            $leader->tick(1000.2);
            self::assertSame($failed, $leader->registry()->get('render:9'));
            return;
        }
        if ($terminal !== null) {
            self::assertCount(1, $mesh->sent);
            [$nodeId, $replacement] = $mesh->sent[0];
            self::assertSame('host', $nodeId);
            self::assertInstanceOf(PeerPlaceAgentDTO::class, $replacement);
            self::assertTrue($second->placementId->precedes($replacement->placementId));
            self::assertSame($replacement->placementId, $leader->registry()->get('render:9')?->placementId);
            self::assertSame($capacity + 1, $leader->registry()->capacityReleaseRevision());
            $reader->hosted('host', $host->hostedAgentsPicture());
            $leader->tick(1000.1);
            self::assertCount(1, $mesh->sent);
            self::assertSame($capacity + 1, $leader->registry()->capacityReleaseRevision());
            return;
        }
        self::assertSame(PlacementState::Stopped, $leader->registry()->get('render:9')?->state);
        self::assertCount(1, $mesh->sent);
        [$nodeId, $stop] = $mesh->sent[0];
        self::assertSame('host', $nodeId);
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        self::assertSame($first->placementId, $stop->placementId);

        $executor->holdStopped = $hostMesh->holdRtWritesAnswered = true;
        $hostMesh->receiveStopRequest($host, 'leader', $stop, recordReplyAsFrame: false);
        self::assertSame([['render', '9']], $executor->revoked);
        self::assertSame([], $hostMesh->outcomes);
        $executor->releaseStopped();
        self::assertSame([], $hostMesh->outcomes);
        self::assertCount(1, $mesh->sent);
        $hostMesh->releaseRtWritesAnswered();
        self::assertEquals([['leader', new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus())]], $hostMesh->outcomes);
        $mesh->completeRequest($stop, $hostMesh->outcomes[0][1]);
        self::assertCount(2, $mesh->sent);
        $replacement = $mesh->sent[1][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $replacement);
        self::assertTrue($second->placementId->precedes($replacement->placementId));
        $hostMesh->holdRtWritesAnswered = false;
        $hostMesh->receivePlaceRequest($host, 'leader', $replacement);
        $mesh->completeRequest($replacement, $hostMesh->placeOutcomes[array_key_last($hostMesh->placeOutcomes)][1]);
        $host->noteAgentStarted('render', '9', placementId: $replacement->placementId);
        $proof = array_last($publisher->frames('leader'));
        self::assertInstanceOf(PeerTopicChangeDTO::class, $proof);
        self::assertTrue($proof->change->value->workerStarted);
        $reader->change('host', $proof->change);
        $leader->tick(1000.1);
        self::assertSame([['render', '9'], ['render', '9']], $executor->executed);
        self::assertEquals($replacement->placementId, $leader->registry()->get('render:9')?->placementId);
        self::assertTrue($leader->registry()->get('render:9')?->workerStarted);
    }

    public function testFailoverReplacesAnUnknownOrderAfterHostGrace(): void
    {
        [$leader, $mesh] = $this->leader();
        $leader->placeAgentOnNode('render', '9', 'host');
        $old = $mesh->sent[0][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $old);
        $mesh->completeRequest($old, new PeerRequestOutcome(DeliveryOutcome::Unknown));
        $mesh->capabilities['target'] = ['slots=10'];
        $mesh->online = $mesh->linked = ['target'];
        $leader->noteNodeOffline('host', 1000.0);
        $leader->tick(1000.0);
        self::assertCount(1, $mesh->sent);

        $leader->tick(1100.0);
        [$nodeId, $place] = $mesh->sent[1];
        self::assertSame('target', $nodeId);
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $place);
        self::assertTrue($old->placementId->precedes($place->placementId));
        self::assertSame(PlacementState::Placing, $leader->registry()->get('render:9')?->state);
        $mesh->completeRequest($place, new PeerRequestOutcome(DeliveryOutcome::Done, reply: self::workerStarted($place)));
        self::assertSame('target', $leader->registry()->get('render:9')?->nodeId);
        self::assertTrue($leader->registry()->get('render:9')?->workerStarted);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnEarlierRejoinQuestionCannotSettleAnUnknownOrderIssuedAfterIt(bool $reportsOlderOrder): void
    {
        [$leader, $mesh] = $this->leader();
        $leader->placeAgentOnNode('render', '9', 'host');
        $old = $mesh->sent[0][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $old);
        $mesh->completeRequest($old, new PeerRequestOutcome(DeliveryOutcome::Done, reply: self::workerStarted($old)));
        $topics = PlacementTopicsFixture::forPlacement($leader);
        $topics->reconnect('host');
        $topics->hosted('host', self::previousOrderReport($mesh, $old));
        $leader->tick(1000.0);
        $mesh->sent = [];
        $leader->placeAgentOnNode('render', '9', 'host');
        $place = $mesh->sent[0][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $place);
        $pending = $leader->registry()->get('render:9');
        $mesh->completeRequest($place, new PeerRequestOutcome(DeliveryOutcome::Unknown));
        $oldEntry = new PeerPlacedAgentEntry('render', '9', $old->placementId, PlacementState::Started, workerStarted: true);
        FakePlacementMesh::hosted($leader, 'host', new HostedAgentsPicture($reportsOlderOrder ? [$oldEntry] : [], null));

        self::assertSame($pending, $leader->registry()->get('render:9'));
        self::assertCount(1, $mesh->sent);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testOldOutcomesCannotClaimANewerAttemptOrAuthority(bool $newTerm): void
    {
        [$leader, $mesh] = $this->leader();
        $leader->placeAgentOnNode('render', '9', 'host');
        $old = $mesh->sent[0][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $old);
        if ($newTerm) {
            $leader->onLostLeadership();
            $leader->onBecameLeader(1001.0, 8);
            $leader->tick(1001.0);
        } else {
            // A separate status can acknowledge admission before the request's own outcome is drained.
            $leader->onAgentStatus('host', PeerAgentStatusDTO::started('render', '9', 1, $old->placementId, 7));
        }
        $leader->placeAgentOnNode('render', '9', 'host');
        $current = $leader->registry()->get('render:9');
        self::assertNotNull($current?->placementId);
        self::assertTrue($old->placementId->precedes($current->placementId));
        $mesh->completeRequest($old, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed));
        self::assertSame($current, $leader->registry()->get('render:9'));
        self::assertSame([], array_filter(array_column($mesh->sent, 1), static fn ($frame) => $frame instanceof PeerStopAgentDTO));
    }

    /**
     * The old writer stays in the node's picture until the peers answered its writes; red without
     * the wait ahead of the hosted removal in {@see ClusterPlacement::trackLocalStop()}.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAFailedReplacementWaitsForTheOldWorkerAndItsWritesUnlessSuperseded(bool $superseded): void
    {
        $mesh = new FakePlacementMesh(['host' => ['slots=10', 'gpu']], linked: ['leader']);
        $executor = new FakePlacementExecutor(['gpu']);
        $host = new ClusterPlacement('host', $mesh, $executor);
        $first = new PeerPlaceAgentDTO('render', '9', new PlacementId('leader', 7, 1));
        $failed = new PeerPlaceAgentDTO('render', '9', new PlacementId('leader', 7, 2));
        $mesh->receivePlaceRequest($host, 'leader', $first);
        self::assertSame(DeliveryOutcome::Done, $mesh->placeOutcomes[0][1]->outcome);
        $mesh->placeOutcomes = [];

        $mesh->capabilities['host'] = ['slots=10'];
        $executor->holdStopped = $mesh->holdRtWritesAnswered = true;
        $mesh->receivePlaceRequest($host, 'leader', $failed);
        self::assertSame([['render', '9']], $executor->revoked);
        self::assertSame([], $mesh->placeOutcomes);
        self::assertSame($first->placementId, $host->hostedAgentsPicture()->agents[0]->placementId);
        $executor->releaseStopped();
        self::assertCount(1, $mesh->heldRtWritesAnswered);
        self::assertSame([], $mesh->placeOutcomes);
        self::assertSame([$first->placementId], array_column($host->hostedAgentsPicture()->agents, 'placementId'));

        if ($superseded) {
            $mesh->capabilities['host'][] = 'gpu';
            $new = new PeerPlaceAgentDTO('render', '9', new PlacementId('leader', 7, 3));
            $executor->waitsForWorker = true;
            $mesh->receivePlaceRequest($host, 'leader', $new);
            $refused = new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader);
            self::assertEquals([['leader', $refused]], $mesh->placeOutcomes);
            $executor->releaseStopped();
            $mesh->releaseRtWritesAnswered();
            self::assertCount(1, $mesh->placeOutcomes);
            self::assertSame([$new->placementId], array_column($host->hostedAgentsPicture()->agents, 'placementId'));
            $executor->seatedWorkerId = 1;
            $host->noteAgentStarted('render', '9', placementId: $new->placementId);
            self::assertEquals(['leader', new PeerRequestOutcome(DeliveryOutcome::Done, reply: self::workerStarted($new))], $mesh->placeOutcomes[1]);
            return;
        }

        $mesh->releaseRtWritesAnswered();
        self::assertSame([], $host->hostedAgentsPicture()->agents);
        self::assertCount(1, $mesh->placeOutcomes);
        $outcome = $mesh->placeOutcomes[0][1];
        self::assertSame(DeliveryOutcome::Done, $outcome->outcome);
        self::assertInstanceOf(PeerAgentStatusDTO::class, $outcome->reply);
        self::assertSame($failed->placementId, $outcome->reply->placementId);
        self::assertSame(PlacementState::Failed, $outcome->reply->state);
    }

    public function testAStoppedWorkerCanSupplyTheFirstStatusOnlyAfterItsWrites(): void
    {
        $mesh = new FakePlacementMesh(['host' => ['slots=10']], linked: ['leader']);
        $mesh->holdRtWritesAnswered = true;
        $executor = new FakePlacementExecutor();
        $executor->waitsForWorker = true;
        $host = new ClusterPlacement('host', $mesh, $executor);
        $place = new PeerPlaceAgentDTO('render', '9', new PlacementId('leader', 7, 1));
        $mesh->receivePlaceRequest($host, 'leader', $place);
        $host->noteAgentStopped('render', '9');
        self::assertSame([], $mesh->placeOutcomes);

        $mesh->releaseRtWritesAnswered();
        $stopped = PeerAgentStatusDTO::stopped('render', '9', $place->placementId, 7);
        self::assertEquals([['leader', new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stopped)]], $mesh->placeOutcomes);
    }

    /**
     * The stopped copy leaves the node's picture behind the peers' answers; red without the wait
     * ahead of the hosted removal in {@see ClusterPlacement::trackLocalStop()}.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLocalStopFactsFollowWorkerWritesAcrossAuthorityChanges(bool $replaced): void
    {
        $mesh = new FakePlacementMesh(['host' => ['slots=10']], linked: ['leader', 'successor']);
        $mesh->holdRtWritesAnswered = true;
        $host = new ClusterPlacement('host', $mesh, new FakePlacementExecutor());
        $place = new PeerPlaceAgentDTO('render', '9', new PlacementId('leader', 7, 1));
        $mesh->receivePlaceRequest($host, 'leader', $place);
        $reserved = $host->hostedAgentsPicture();
        self::assertSame(PlacementState::Started, $reserved->agents[0]->state);
        self::assertFalse($reserved->agents[0]->workerStarted);

        $afterStartWrites = null;
        $host->noteAgentStarted('render', '9', placementId: $place->placementId, afterWrites: static function (Closure $done) use (
            &$afterStartWrites,
        ): void {
            $afterStartWrites = $done;
        });
        self::assertEquals($reserved->agents, $host->hostedAgentsPicture()->agents);
        $afterStartWrites();
        $started = $host->hostedAgentsPicture();
        self::assertTrue($started->agents[0]->workerStarted);
        self::assertFalse($reserved->agents[0]->workerStarted);

        $afterWrites = null;
        $host->noteAgentStopped('render', '9', static function (Closure $done) use (&$afterWrites): void {
            $afterWrites = $done;
        });
        self::assertNull($host->localPlacementId('render:9'));
        self::assertEquals($started->agents, $host->hostedAgentsPicture()->agents);
        self::assertSame([], $mesh->heldRtWritesAnswered);

        PlacementTopicsFixture::recognize($host, 'successor', 8);
        if ($replaced) {
            $new = new PeerPlaceAgentDTO('render', '9', new PlacementId('successor', 8, 1));
            $mesh->receivePlaceRequest($host, 'successor', $new);
        }
        $afterWrites();

        self::assertCount(1, $mesh->heldRtWritesAnswered);
        self::assertEquals(
            [$replaced ? $new->placementId : $place->placementId], array_column($host->hostedAgentsPicture()->agents, 'placementId'),
        );
        $mesh->releaseRtWritesAnswered();
        self::assertEquals($replaced ? [$new->placementId] : [], array_column($host->hostedAgentsPicture()->agents, 'placementId'));
    }

    public function testATakeoverRefusesTheOldReplyAndSendsWorkerProofToTheNewHolder(): void
    {
        $mesh = new FakePlacementMesh(['host' => ['slots=10']], linked: ['leader', 'successor']);
        $executor = new FakePlacementExecutor();
        $executor->waitsForWorker = true;
        $host = new ClusterPlacement('host', $mesh, $executor);
        $place = new PeerPlaceAgentDTO('render', '9', new PlacementId('leader', 7, 1));
        $mesh->receivePlaceRequest($host, 'leader', $place);
        PlacementTopicsFixture::recognize($host, 'successor', 8);
        $publisher = PlacementTopicsFixture::forPlacement($host);
        $publisher->subscribe('successor');
        $refused = new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader);
        self::assertEquals([['leader', $refused]], $mesh->placeOutcomes);

        $executor->seatedWorkerId = 1;
        $host->noteAgentStarted('render', '9', placementId: $place->placementId);
        $proof = array_last($publisher->frames('successor'));
        self::assertInstanceOf(PeerTopicChangeDTO::class, $proof);
        self::assertEquals(new HostedAgentsChange(new PeerPlacedAgentEntry(
            'render', '9', $place->placementId, PlacementState::Started, workerStarted: true,
        )), $proof->change);
        self::assertSame([], $mesh->sent);
        self::assertCount(1, $mesh->placeOutcomes);
    }

    #[TestWith(['report'])]
    #[TestWith(['unknown'])]
    #[TestWith(['idle'])]
    #[TestWith(['idle', false])]
    #[TestWith(['declined'])]
    public function testTheOrderAttemptedAtRemovalKeepsItsFailure(string $removal, bool $demand = true): void
    {
        [$leader, $mesh, $executor] = $this->leader();
        $leader->placeAgentOnNode('render', '9', 'host');
        $first = $mesh->sent[0][1];
        if ($removal === 'unknown' || $removal === 'declined') {
            $leader->onAgentStatus('host', PeerAgentStatusDTO::started('render', '9', 1, $first->placementId, 7));
            $leader->placeAgentOnNode('render', '9', 'host');
            $second = $mesh->sent[1][1];
        }
        if ($removal === 'declined') {
            $leader->onAgentStatus('host', self::workerStarted($first));
            $leader->onAgentStatus('host', self::terminalStatus($first, PlacementState::Stopped));
        }
        if ($demand) {
            $leader->requirePlacement('render', '9');
            $mesh->receivePlacementRequest($leader, 'caller', new PeerPlacementRequestDTO('render', '9', 7));
        }
        if (!isset($second)) {
            // Model a host already admitted while its two requests still await their verdicts.
            $leader->registry()->put($leader->registry()->get('render:9')->withState(PlacementState::Started));
        }
        $waiters = new ReflectionProperty($leader, 'placementVerdictWaiters');
        $waiting = $waiters->getValue($leader);
        self::assertSame($demand, isset($waiting['render:9']));
        if ($removal === 'unknown') {
            $leader->noteNodeOffline('host', 1000.0);
            $leader->noteNodeOnline('host', 1000.0);
            $topics = PlacementTopicsFixture::forPlacement($leader);
            $topics->reconnect('host');
            $topics->hosted('host', self::previousOrderReport($mesh, $first));
            $topics->removed('host', new HostedAgentRemoval('render', '9', $first->placementId));
        } elseif ($removal === 'report') {
            $leader->noteNodeOffline('host', 1000.0);
            $leader->noteNodeOnline('host', 1000.0);
            PlacementTopicsFixture::forPlacement($leader)->reconnect('host');
            $report = new HostedAgentsPicture([], null);
        }
        $capacity = $leader->registry()->capacityReleaseRevision();
        $mesh->online = ['leader'];
        $mesh->capabilities['leader'] = ['slots=10'];
        $executor->failWith = new RuntimeException('worker could not start');
        new ReflectionProperty($leader, 'tickNow')->setValue($leader, 1000.0);
        $timers = new ReflectionProperty($leader, 'timers');
        $nested = $diagnosis = $retry = null;
        $leader->setHoldWake(static function (?string $agentId) use (
            $leader, $mesh, $executor, $timers, &$nested, &$diagnosis, &$retry,
        ): void {
            if ($agentId !== 'render:9' || $leader->registry()->get($agentId) !== null || $nested !== null) {
                return;
            }
            try {
                $leader->placeAgentOnNode('render', '9', 'leader');
                self::fail('The local executor must report its failure');
            } catch (RuntimeException $failure) {
                self::assertSame($executor->failWith, $failure);
            }
            $nested = $leader->registry()->get($agentId);
            $diagnosis = $leader->placementRefusals()[0];
            $retry = $timers->getValue($leader)[PlacementDuty::Retry->value][$agentId];
            $mesh->online = [];
        });

        if ($removal === 'unknown') {
            [$requests, $session] = $this->requestSession();
            $written = $requests->open($session, static function (PeerRequestOutcome $outcome) use ($mesh, $second): void {
                self::assertSame(DeliveryOutcome::Unknown, $outcome->outcome);
                $mesh->completeRequest($second, $outcome);
            });
            $written->sequence = 2;
            $requests->end($session, $written->sequence);
            $requests->advance();
        } elseif ($removal === 'declined') {
            $mesh->completeRequest($second, new PeerRequestOutcome(DeliveryOutcome::Expired));
        } elseif ($removal === 'report') {
            FakePlacementMesh::hosted($leader, 'host', $report);
        } else {
            $leader->onAgentStatus('host', self::terminalStatus($first, PlacementState::Stopped));
        }

        $leader->tick(1000.0);
        self::assertNotNull($nested);
        self::assertSame(PlacementState::Failed, $nested->state);
        self::assertSame('leader', $nested->nodeId);
        self::assertTrue(($second ?? $first)->placementId->precedes($nested->placementId));
        self::assertSame($nested, $leader->registry()->get('render:9'));
        self::assertSame([$diagnosis], $leader->placementRefusals());
        self::assertSame($retry, $timers->getValue($leader)[PlacementDuty::Retry->value]['render:9']);
        self::assertSame(1005.0, $retry->at);
        self::assertSame(1005.0, new ReflectionProperty($leader, 'retryAt')->getValue($leader)['render:9']);
        self::assertSame($capacity + 2, $leader->registry()->capacityReleaseRevision());
        self::assertSame(isset($second) ? 2 : 1, self::placeOrdersSent($mesh));
        self::assertSame($waiting, $waiters->getValue($leader));
        self::assertSame([], $mesh->outcomes);
        foreach ($mesh->sent as [, $frame]) {
            self::assertNotInstanceOf(PeerStopAgentDTO::class, $frame);
        }
    }

    /**
     * Both proofs of the stop leave the host behind the peers' answers; the leader's duty is still open
     * before them, red without the wait ahead of the hosted removal in {@see ClusterPlacement::trackLocalStop()}.
     */
    #[TestWith([false], 'outcome before snapshot')]
    #[TestWith([true], 'snapshot before outcome')]
    #[TestWith([true, true], 'replacement published while previous worker is stopping')]
    public function testTheExactRejoinStopAndFirstHostedSnapshotReleaseOneDuty(bool $pictureFirst, bool $replaced = false): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $nowMs = 100_000;
            $requestNow = static function () use (&$nowMs): int {
                return $nowMs;
            };
            $network->addNode('leader', requestNowMs: $requestNow);
            $network->addNode('host', capabilities: ['slots=10'], requestNowMs: $requestNow);
            $leaderServer = $network->server('leader');
            $hostServer = $network->server('host');
            $hostMesh = new FakePlacementMesh(['host' => ['slots=10']], linked: ['leader']);
            $hostMesh->holdRtWritesAnswered = true;
            $executor = new FakePlacementExecutor();
            $executor->holdStopped = true;
            $leader = new ClusterPlacement('leader', $leaderServer, new FakePlacementExecutor());
            $host = new ClusterPlacement('host', $hostMesh, $executor);
            new ReflectionProperty(PeerServer::class, 'placement')->setValue($hostServer, $host);

            $leaderServer->registerHostedAgentsTopic($leader, rejoinStops: true);
            $snapshotTurn = null;
            $waitToPublish = false;
            if ($pictureFirst) {
                $hostServer->registerHostedAgentsTopic($host, rejoinStops: true);
            } else {
                $hosted = $hostServer->registerPlacementTopic(
                    PeerTopicName::HostedAgents,
                    $host->hostedAgentsPicture(),
                    static function (): void {},
                    snapshotBarrier: static function (PeerNodeSession $held, Closure $send) use (&$snapshotTurn, &$waitToPublish): void {
                        if ($waitToPublish) {
                            $snapshotTurn = $send;
                        } else {
                            $send();
                        }
                    },
                );
                $host->bindHostedAgentsTopic($hosted, static fn (): array => []);
                $host->enableHostedStopRejoin();
            }
            $network->within('host', fn () => $this->observeMaster('leader', 7));
            $network->within('leader', function () use ($leader, $leaderServer): void {
                $leaderServer->publishLeadership(7, true);
                $leader->onBecameLeader(1000.0, 7);
            });
            $first = $network->link('leader', 'host');
            $network->run();
            if (!$pictureFirst) {
                $network->within('host', static fn () =>
                    $hostServer->startPlacementTopic($hostServer->activeLinkSnapshot()['leader']->nodeSession(), PeerTopicName::HostedAgents));
                $network->run();
            }

            $network->within('leader', static fn () => $leader->placeAgentOnNode('render', '9', 'host'));
            $network->run();
            $order = $leader->registry()->get('render:9')?->placementId;
            self::assertNotNull($order);
            self::assertEquals($order, $host->localPlacementId('render:9'));
            $network->within('leader', static fn () => $leader->stopAgentOnNode('render', '9', 'host'));
            $network->run();
            self::assertSame([['render', '9']], $executor->revoked);
            $initialRevision = $leader->registry()->revision();
            [$initial] = self::stopRequestsOn($first);
            $oldSession = $leaderServer->activeLinkSnapshot()['host']->nodeSession();

            $first->cut();
            $network->run();
            $resumed = $network->link('leader', 'host');
            $network->run();
            self::assertSame($oldSession, $leaderServer->activeLinkSnapshot()['host']->nodeSession());
            self::assertSame([], self::stopRequestsOn($resumed));

            if ($replaced) {
                $replacement = new PlacementId('leader', $order->term, $order->sequence + 1);
                $network->within('host', static fn () =>
                    PlaceRequestFixture::receive($host, 'leader', new PeerPlaceAgentDTO('render', '9', $replacement)));
                self::assertEquals($replacement, $host->hostedAgentsPicture()->agents[0]->placementId);
                self::assertTrue($host->hasPendingLocalStop('render:9'));
            }

            $resumed->cut();
            $network->run();
            $network->outlast('leader', 'host');
            $network->outlast('host', 'leader');
            ++$nowMs;
            $waitToPublish = !$pictureFirst;
            $rejoin = $network->link('leader', 'host');
            $network->run();
            $fresh = $leaderServer->activeLinkSnapshot()['host']->nodeSession();
            self::assertNotSame($oldSession, $fresh);
            self::assertSame($oldSession->remoteStart, $fresh->remoteStart);
            $requests = self::stopRequestsOn($rejoin);
            self::assertCount(1, $requests);
            [$repeat] = $requests;
            self::assertEquals(PeerStopAgentDTO::fromArray($initial), PeerStopAgentDTO::fromArray($repeat));
            self::assertNotSame($initial[PeerRequestWire::FIELD_REQUEST_ID], $repeat[PeerRequestWire::FIELD_REQUEST_ID]);
            self::assertGreaterThan($initial[PeerRequestWire::FIELD_DEADLINE_AT_MS], $repeat[PeerRequestWire::FIELD_DEADLINE_AT_MS]);
            self::assertNull($leaderServer->freshPlacementTopicPicture($fresh, PeerTopicName::HostedAgents));
            self::assertSame('host', $leader->registry()->get('render:9')?->nodeId);
            self::assertSame($initialRevision, $leader->registry()->revision());

            $network->within('host', $executor->releaseStopped(...));
            $network->run();
            self::assertCount(1, $hostMesh->heldRtWritesAnswered);
            // Neither proof of the stop leaves the host before the peers answered the writes of the copy.
            self::assertNull($leaderServer->freshPlacementTopicPicture($fresh, PeerTopicName::HostedAgents));
            self::assertSame('host', $leader->registry()->get('render:9')?->nodeId);
            self::assertSame($initialRevision, $leader->registry()->revision());

            $network->within('host', $hostMesh->releaseRtWritesAnswered(...));
            $network->run();
            $sent = array_map(PeerDTO::fromWire(...), $rejoin->deliveredFrames('host'));
            $outcomes = array_filter(
                $sent,
                static fn (?PeerDTO $frame): bool => $frame instanceof PeerRequestOutcomeDTO
                    && $frame->requestId === $repeat[PeerRequestWire::FIELD_REQUEST_ID],
            );
            self::assertCount(1, $outcomes);
            $result = reset($outcomes);
            self::assertSame(DeliveryOutcome::Done, $result->outcome);
            self::assertEquals(PeerStopAgentDTO::fromArray($repeat)->stoppedStatus(), $result->reply);
            if ($pictureFirst) {
                $pictures = array_filter($sent, static fn (?PeerDTO $frame): bool =>
                    $frame instanceof PeerTopicSnapshotDTO && $frame->topic === PeerTopicName::HostedAgents);
                self::assertCount(1, $pictures);
                self::assertLessThan(array_key_first($outcomes), array_key_first($pictures), 'The picture leaves ahead of the reply');
                self::assertInstanceOf(HostedAgentsPicture::class, $leaderServer->freshPlacementTopicPicture($fresh, PeerTopicName::HostedAgents));
            }
            if (!$pictureFirst) {
                self::assertNull($leaderServer->freshPlacementTopicPicture($fresh, PeerTopicName::HostedAgents));
                self::assertSame($initialRevision + 1, $leader->registry()->revision());
                self::assertNotNull($snapshotTurn);
                $network->within('host', $snapshotTurn);
                $network->run();
                self::assertInstanceOf(HostedAgentsPicture::class, $leaderServer->freshPlacementTopicPicture($fresh, PeerTopicName::HostedAgents));
            }
            self::assertSame(PlacementState::Stopped, $leader->registry()->get('render:9')?->state);
            self::assertNull($leader->registry()->get('render:9')?->nodeId);
            self::assertSame($initialRevision + 1, $leader->registry()->revision());
            self::assertSame([['render', '9']], $executor->revoked);
        } finally {
            $network->close();
        }
    }

    public function testAFreshCopyBeforeANewOrderAndUnrelatedChangesCannotSettleItsStop(): void
    {
        $mesh = new FakePlacementMesh(['host' => ['slots=10']], linked: ['host'], online: ['host']);
        $leader = new ClusterPlacement('leader', $mesh, new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture('leader', $leader, rejoinStops: true);
        $previous = $topics->session('host');
        $leader->onBecameLeader(1000.0, 7);

        $empty = new HostedAgentsPicture([], null);
        $topics->hosted('host', $empty);
        $leader->placeAgentOnNode('render', '9', 'host');
        $old = $leader->registry()->get('render:9')->placementId;
        $leader->stopAgentOnNode('render', '9', 'host');
        $oldStop = $mesh->sent[array_key_last($mesh->sent)][1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $oldStop);

        $previous->session->end(PeerSessionEndReason::Silence);
        $leader->noteNodeOffline('host', 1000.0);
        $leader->noteNodeOnline('host', 1000.1);
        $admitReplay = null;
        $mesh->deferStopAdmission = static function (Closure $admit) use (&$admitReplay): void {
            self::assertNull($admitReplay);
            $admitReplay = $admit;
        };
        $fresh = $topics->reconnect('host');
        $mesh->deferStopAdmission = null;
        self::assertNotNull($admitReplay);
        $topics->hosted('host', $empty);
        $leader->placeAgentOnNode('render', '9', 'host');
        $new = $leader->registry()->get('render:9')->placementId;
        self::assertTrue($old->precedes($new));
        $beforeAdmission = $mesh->sent;
        $admitReplay();
        self::assertSame($beforeAdmission, $mesh->sent);
        $leader->stopAgentOnNode('render', '9', 'host');
        $newStop = $mesh->sent[array_key_last($mesh->sent)][1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $newStop);
        self::assertEquals($new, $newStop->placementId);
        $beforeReplay = $mesh->sent;
        $leader->replayHostedStops($fresh);
        self::assertSame($beforeReplay, $mesh->sent);

        $other = new HostedAgentsChange(new PeerPlacedAgentEntry('render', '10', null, PlacementState::Started));
        $changed = $empty->withChange($other);
        $copy = $topics->delivery('host', PeerTopicName::HostedAgents);
        $version = $copy->copyVersion();
        $copy->receive(new PeerTopicChangeDTO(PeerTopicName::HostedAgents, $version + 1, $other));
        $copy->receive(new PeerTopicChangeDTO(PeerTopicName::HostedAgents, $version + 3, $other));
        self::assertNull($copy->freshPicture());
        $copy->receive(new PeerTopicSnapshotDTO(PeerTopicName::HostedAgents, $version + 3, $changed));
        $mesh->completeRequest($oldStop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $oldStop->stoppedStatus()));
        $mesh->completeRequest($newStop, new PeerRequestOutcome(DeliveryOutcome::Unknown));
        self::assertSame('host', $leader->registry()->get('render:9')?->nodeId);
        self::assertEquals($new, $leader->registry()->get('render:9')?->placementId);

        $upsert = new HostedAgentsChange(new PeerPlacedAgentEntry('render', '9', $new, PlacementState::Started));
        $copy->receive(new PeerTopicChangeDTO(PeerTopicName::HostedAgents, $version + 4, $upsert));
        $topics->removed('host', new HostedAgentRemoval('render', '9', $old));
        self::assertSame('host', $leader->registry()->get('render:9')?->nodeId);
        $topics->removed('host', new HostedAgentRemoval('render', '9', $new));
        $released = $leader->registry()->get('render:9');
        self::assertNull($released?->nodeId);
        self::assertSame(PlacementState::Stopped, $released->state);
        $mesh->completeRequest($newStop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $newStop->stoppedStatus()));
        self::assertSame($released, $leader->registry()->get('render:9'));
    }

    /** @return list<array<string, mixed>> Numbered Stop request envelopes read from the leader */
    private static function stopRequestsOn(ScriptedPeerPipe $pipe): array
    {
        $orders = [];
        foreach ($pipe->deliveredFrames('leader') as $line) {
            if (ScriptedPeerTransport::frameType($line) === PeerStopAgentDTO::MESSAGE_TYPE) {
                $orders[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
        }
        return $orders;
    }

    /** @return array{ClusterPlacement, FakePlacementMesh, FakePlacementExecutor} Leader with a linked and capable host */
    private function leader(bool $withTopics = true): array
    {
        $mesh = new FakePlacementMesh(['host' => ['slots=10']], linked: ['host'], online: $withTopics ? ['leader', 'host'] : []);
        $executor = new FakePlacementExecutor();
        $leader = new ClusterPlacement('leader', $mesh, $executor);
        if ($withTopics) {
            $topics = new PlacementTopicsFixture('leader', $leader, rejoinStops: true);
        }
        $leader->onBecameLeader(1000.0, 7);
        if ($withTopics) {
            $topics->hosted('host', new HostedAgentsPicture([], null));
        }
        $leader->tick(1000.0);
        return [$leader, $mesh, $executor];
    }

    /** @return array{ClusterPlacement, FakePlacementMesh, PeerPlaceAgentDTO, PeerPlaceAgentDTO} Started order and pending replacement */
    private function replacement(bool $workerStarted = true, bool $rejoinBetweenOrders = false, bool $withTopics = true): array
    {
        [$leader, $mesh] = $this->leader(withTopics: $withTopics || $rejoinBetweenOrders);
        $leader->placeAgentOnNode('render', '9', 'host');
        $first = $mesh->sent[0][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $first);
        $leader->onAgentStatus('host', PeerAgentStatusDTO::started('render', '9', 1, $first->placementId, 7, workerStarted: $workerStarted));
        if ($rejoinBetweenOrders) {
            $topics = PlacementTopicsFixture::forPlacement($leader);
            $topics->reconnect('host');
            $topics->hosted('host', self::previousOrderReport($mesh, $first, $workerStarted));
            $leader->tick(1000.0);
        }
        $leader->placeAgentOnNode('render', '9', 'host');
        $second = $mesh->sent[array_key_last($mesh->sent)][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $second);
        return [$leader, $mesh, $first, $second];
    }

    /** @return array{PeerRequests, PeerNodeSession, PeerServer} Request queue and its session without a live socket */
    private function requestSession(): array
    {
        $local = NodeIdentity::of('leader', 'Leader', NodeRole::Master, []);
        $server = new PeerServer('127.0.0.1', 0, $local, [], PeerTestTls::unread(), PeerTestMarkers::shared());
        return [new PeerRequests(), new PeerNodeSession($server, 'host', 'current', 'start', static function (): void {}), $server];
    }

    private static function previousOrderReport(
        FakePlacementMesh $mesh,
        PeerPlaceAgentDTO $previous,
        bool $workerStarted = true,
    ): HostedAgentsPicture
    {

        return new HostedAgentsPicture([
            new PeerPlacedAgentEntry('render', '9', $previous->placementId, $workerStarted ? PlacementState::Started : PlacementState::Placing,
                workerStarted: $workerStarted),
        ], null);
    }

    private function assertWorkerProof(ClusterPlacement $leader, PeerPlaceAgentDTO $order, bool $proved): void
    {
        $leader->tick(1000.0);
        $leader->tick(1000.0);
        $record = $leader->registry()->get('render:9');
        self::assertEquals($order->placementId, $record?->placementId);
        self::assertSame($proved, $record->workerStarted);
        self::assertEquals($proved ? $order->placementId : null, $leader->confirmedWorkerOrder('render:9', 'host'));
        self::assertSame($proved, $leader->permitsWorkerRelay('render:9', 'host', $order->placementId));
        $snapshot = $leader->placementSnapshot();
        self::assertSame($record, $snapshot?->records[0]);
        $entry = $snapshot->toArray()[PlacementSnapshot::FIELD_RECORDS][0];
        if ($proved) {
            self::assertTrue($entry[PlacementRecord::FIELD_WORKER_STARTED]);
        } else {
            self::assertArrayNotHasKey(PlacementRecord::FIELD_WORKER_STARTED, $entry);
        }
    }

    private static function placeOrdersSent(FakePlacementMesh $mesh): int
    {
        return count(array_filter(array_column($mesh->sent, 1), static fn ($frame) => $frame instanceof PeerPlaceAgentDTO));
    }

    private static function terminalStatus(PeerPlaceAgentDTO $place, PlacementState $terminal): PeerAgentStatusDTO
    {
        return $terminal === PlacementState::Stopped
            ? PeerAgentStatusDTO::stopped($place->agentType, $place->agentIndex, $place->placementId, $place->placementId->term)
            : PeerAgentStatusDTO::failed($place->agentType, $place->agentIndex, 'worker unavailable',
                placementId: $place->placementId, authorityTerm: $place->placementId->term);
    }

    private static function workerStarted(PeerPlaceAgentDTO $place): PeerAgentStatusDTO
    {
        return PeerAgentStatusDTO::started(
            $place->agentType, $place->agentIndex, 1, $place->placementId, $place->placementId->term, workerStarted: true,
        );
    }
}
