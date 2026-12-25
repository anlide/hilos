<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Constants\TimeConstants;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Placement\BestFitPlacementPolicy;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\PlacementCandidate;
use Hilos\Cluster\Placement\PlacementPolicy;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementRefusal;
use Hilos\Cluster\Placement\PlacementRefusalCode;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Utils\Logger;
use LogicException;
use ReflectionProperty;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exercises the shared waiting queue through requests, registry outcomes and explicit tick times. */
final class ClusterPlacementRetryTest extends TestCase
{
    protected function tearDown(): void
    {
        Logger::resetLogFile();
        parent::tearDown();
    }

    public function testNewNoFitWorkIsOneWaitingRecordWithNoHostAndStructuralDiagnosis(): void
    {
        [$placement, $mesh, , $policy] = $this->waiting(
            ['1'],
            now: hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND,
        );
        $record = $placement->registry()->get('render:1');
        $this->assertNotNull($record);
        $this->assertSame(PlacementState::Unplaced, $record->state);
        $this->assertNull($record->nodeId);
        $this->assertSame('no capable and online node fits the agent', $record->reason);
        $this->assertSame(PlacementRefusalCode::NoDeclaredCapacity, $record->refusals[0]->reasonCode);
        $this->assertSame(1, $policy->attempts);

        $mesh->sent = [];
        foreach (['asker-a', 'asker-b', 'asker-a'] as $asker) {
            $mesh->receivePlacementRequest($placement, $asker, new PeerPlacementRequestDTO('render', '1', 0));
        }
        $this->assertSame(1, $policy->attempts, 'Different requesters share the same interval');
        $this->assertSame($record, $placement->registry()->get('render:1'));
        $this->assertCount(1, $placement->registry()->all());
        $this->assertCount(3, $mesh->sent, 'Each request gets the last negative verdict immediately');
        foreach ($mesh->sent as [, $verdict]) {
            $this->assertInstanceOf(PeerPlacementVerdictDTO::class, $verdict);
            $this->assertSame(PlacementState::Unplaced, $verdict->state);
            $this->assertSame($record->reason, $verdict->reason);
            $this->assertEquals($record->refusals, $verdict->refusals);
        }
    }

    public function testFailedRequestsFromDifferentNodesReceiveTheLastVerdictDuringTheSamePause(): void
    {
        [$placement, $mesh, , $policy] = $this->waiting(
            ['1'],
            fail: true,
            now: hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND,
        );
        $mesh->sent = [];
        foreach (['first', 'second'] as $asker) {
            $mesh->receivePlacementRequest($placement, $asker, new PeerPlacementRequestDTO('render', '1', 0));
        }
        $this->assertSame(1, $policy->attempts);
        $this->assertCount(2, $mesh->sent);
        foreach ($mesh->sent as [, $verdict]) {
            $this->assertInstanceOf(PeerPlacementVerdictDTO::class, $verdict);
            $this->assertSame(PlacementState::Failed, $verdict->state);
            $this->assertSame('policy failed before choosing a host', $verdict->reason);
            $this->assertNull($verdict->nodeId);
        }
    }

    public function testRoundRobinDoesNotStarveLateWaitersWhenEveryTickIsPastAllDeadlines(): void
    {
        [$placement, $mesh, , $policy] = $this->waiting(['1', '2', '3']);
        $placement->tick(1005.0);
        $this->assertSame(4, $policy->attempts);
        $mesh->capabilities['leader'] = ['slots=10'];
        $placement->tick(1010.0);
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:2')?->state);
        $this->assertSame(PlacementState::Unplaced, $placement->registry()->get('render:1')?->state);
        $placement->tick(1015.0);
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:3')?->state);
        $this->assertSame(PlacementState::Unplaced, $placement->registry()->get('render:1')?->state);
        $placement->tick(1020.0);
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:1')?->state);
        $this->assertSame(7, $policy->attempts);
    }

    public function testPeriodicRetryUsesOnlyTheSuppliedTimeAndCannotWakeItself(): void
    {
        [$placement, , , $policy] = $this->waiting(['1']);
        $placement->tick(1004.999);
        $this->assertSame(1, $policy->attempts);
        $placement->tick(1005.0);
        $this->assertSame(2, $policy->attempts);
        $placement->tick(1005.0);
        $placement->tick(1009.999);
        $this->assertSame(2, $policy->attempts, 'The retry failure does not free live capacity');
        $placement->tick(1010.0);
        $this->assertSame(3, $policy->attempts);
    }

    public function testExternalFailureUsesTheSameMonotonicRetryClockAsTheOwnerPass(): void
    {
        $mesh = new FakePlacementMesh(['leader' => []], online: ['leader']);
        $policy = new RetryTestPolicy();
        $placement = new ClusterPlacement('leader', $mesh, new FakePlacementExecutor(), policy: $policy);
        $before = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $placement->onBecameLeader($before);
        $mesh->receivePlacementRequest($placement, 'asker', new PeerPlacementRequestDTO('render', 'clock', 0));
        $after = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;

        $placement->tick($before + 4.999);
        $this->assertSame(1, $policy->attempts, 'An external failure keeps its original five seconds');
        $placement->tick($after + 5.0);
        $this->assertSame(2, $policy->attempts, 'The local monotonic pass can reach the external event deadline');
    }

    /** @return iterable<string, array{bool, ?string}> Waiting outcomes with optional host history */
    public static function waitingStopOutcomes(): iterable
    {
        foreach ([false, true] as $failed) {
            yield ($failed ? 'failed' : 'unplaced') . ' without host' => [$failed, null];
            yield ($failed ? 'failed' : 'unplaced') . ' with history' => [$failed, 'reporter'];
        }
    }

    /**
     * @param bool $failed Whether the attempt failed before selecting a host
     * @param ?string $previousNode Historical attempted host
     */
    #[DataProvider('waitingStopOutcomes')]
    public function testLateStopPreservesWaitingDiagnosisAndItsOriginalRetryDeadline(bool $failed, ?string $previousNode): void
    {
        [$placement, $mesh, , $policy] = $this->waiting(['1'], fail: $failed);
        $waiting = $placement->registry()->get('render:1');
        $this->assertNotNull($waiting);
        $waiting = new PlacementRecord('render', '1', $previousNode, $waiting->state, $waiting->reason, $waiting->refusals);
        $placement->registry()->put($waiting);
        $waiting = $placement->registry()->get('render:1');
        $diagnosis = $placement->placementRefusals();
        $revision = $placement->registry()->revision();
        $placement->tick(1002.0);

        FakePlacementMesh::status($placement, 'reporter', PeerAgentStatusDTO::stopped('render', '1'));
        FakePlacementMesh::status($placement, 'reporter', PeerAgentStatusDTO::stopped('render', '1'));

        $this->assertSame($waiting, $placement->registry()->get('render:1'));
        $this->assertSame($diagnosis, $placement->placementRefusals());
        $this->assertSame($revision, $placement->registry()->revision());
        $mesh->capabilities['leader'] = ['slots=10'];
        $placement->tick(1004.999);
        $this->assertSame(1, $policy->attempts);
        $placement->tick(1005.0);
        $this->assertSame(2, $policy->attempts);
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:1')?->state);
        $this->assertSame([], $placement->placementRefusals());
    }

    public function testSingletonAndIndexedWaitsUseTheSameBoundedFairPass(): void
    {
        [$placement, $mesh, , $policy] = $this->waiting([null, '1', '2']);
        $mesh->capabilities['leader'] = ['slots=10'];
        $placement->tick(1005.0);
        $this->assertSame(4, $policy->attempts);
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render')?->state);
        $this->assertSame(PlacementState::Unplaced, $placement->registry()->get('render:1')?->state);
        $placement->tick(1005.0);
        $this->assertSame(5, $policy->attempts);
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:1')?->state);
        $placement->tick(1005.0);
        $this->assertSame(6, $policy->attempts);
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:2')?->state);
        $placement->tick(1100.0);
        $this->assertSame(6, $policy->attempts, 'Success removes the schedule');
    }

    public function testAnExceptionInTheFirstWaitDoesNotStarveLaterAgents(): void
    {
        [$placement, $mesh, , $policy] = $this->waiting(['1', '2', '3']);
        $mesh->capabilities['leader'] = ['slots=10'];
        $policy->throwNext = true;
        $placement->tick(1005.0);
        $failed = $placement->registry()->get('render:1');
        $this->assertSame(PlacementState::Failed, $failed?->state);
        $this->assertNull($failed?->nodeId);
        $this->assertSame('policy failed before choosing a host', $failed?->reason);
        $placement->tick(1005.0);
        $placement->tick(1005.0);
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:2')?->state);
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:3')?->state);
        $this->assertSame(6, $policy->attempts);
        $placement->tick(1009.999);
        $this->assertSame(6, $policy->attempts);
        $placement->tick(1010.0);
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:1')?->state);
    }

    public function testJoinOnlyWakesUnplacedAndDoesNoPlacementInTheCallback(): void
    {
        [$placement, $mesh, , $policy] = $this->waiting(['1']);
        $mesh->capabilities['leader'] = ['slots=10'];
        $placement->noteNodeOnline('leader', 1001.0);
        $this->assertSame(1, $policy->attempts);
        $placement->tick(1001.0);
        $this->assertSame(2, $policy->attempts);
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:1')?->state);
    }

    public function testFailedKeepsFiveSecondsAcrossJoinAndCapacityRelease(): void
    {
        [$placement, $mesh, , $policy] = $this->waiting(['1'], fail: true);
        $this->assertSame(PlacementState::Failed, $placement->registry()->get('render:1')?->state);
        $mesh->capabilities['leader'] = ['slots=10'];
        $placement->registry()->put(new PlacementRecord('other', null, 'leader', PlacementState::Started));
        $placement->registry()->forget('other');
        $placement->noteNodeOnline('leader', 1001.0);
        $placement->tick(1001.0);
        $placement->tick(1004.999);
        $this->assertSame(1, $policy->attempts);
        $placement->tick(1005.0);
        $this->assertSame(2, $policy->attempts);
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:1')?->state);
    }

    public function testAnOpenedNodeWakesUnplacedAndDoesNoPlacementInTheCallback(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'hil2778-');
        Logger::setLogFile($log);
        [$placement, $mesh, , $policy] = $this->waiting(['1'], blocked: ['leader', 'reporter']);
        $mesh->capabilities['leader'] = ['slots=10'];
        $mesh->placementReadings = [];

        $placement->notePlacementOpen('leader', 1001.0);

        $this->assertSame(1, $policy->attempts);
        $this->assertSame(PlacementState::Unplaced, $placement->registry()->get('render:1')?->state);
        $placement->tick(1001.0);
        $this->assertSame(2, $policy->attempts);
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:1')?->state);
        $lines = file_get_contents($log);
        $this->assertSame(1, substr_count($lines, "Placement waiting: 'render:1'"));
        $this->assertSame(1, substr_count($lines, "Placement retry: 'render:1' trigger=placement_open"));
        unlink($log);
    }

    public function testFailedKeepsFiveSecondsAcrossAnOpenedNode(): void
    {
        [$placement, $mesh, , $policy] = $this->waiting(['1'], fail: true);
        $this->assertSame(PlacementState::Failed, $placement->registry()->get('render:1')?->state);
        $mesh->capabilities['leader'] = ['slots=10'];
        $placement->notePlacementOpen('leader', 1001.0);
        $placement->tick(1001.0);
        $placement->tick(1004.999);
        $this->assertSame(1, $policy->attempts);
        $placement->tick(1005.0);
        $this->assertSame(2, $policy->attempts);
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:1')?->state);
    }

    /** Waking a record that has no retry yet writes its waiting line, so a silent log shows that nothing was woken. */
    public function testAnOpenedNodeWakesNothingOnANodeThatDoesNotLead(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'hil2778-');
        Logger::setLogFile($log);
        $policy = new RetryTestPolicy();
        $follower = new ClusterPlacement('leader', new FakePlacementMesh(['leader' => ['slots=10']], online: ['leader']),
            new FakePlacementExecutor(), policy: $policy);
        $waiting = new PlacementRecord('render', '1', null, PlacementState::Unplaced, 'no nodes');
        $follower->registry()->put($waiting);

        $follower->notePlacementOpen('leader', 1001.0);
        $follower->tick(1100.0);

        $this->assertSame(0, $policy->attempts);
        $this->assertSame($waiting, $follower->registry()->get('render:1'));
        $this->assertSame('', file_get_contents($log));
        unlink($log);
    }

    public function testThePeriodicRetryUnderAStandingBlockKeepsTheDiagnosisAndTheOneWaitingLine(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'hil2778-');
        Logger::setLogFile($log);
        [$placement, $mesh, , $policy] = $this->waiting(['1'], blocked: ['leader', 'reporter']);
        $mesh->capabilities = ['leader' => ['slots=10'], 'reporter' => ['slots=10']];
        $diagnosis = static fn (): array => array_map(
            static fn (PlacementRefusal $refusal): array => [$refusal->nodeId, $refusal->reasonCode],
            $placement->registry()->get('render:1')->refusals,
        );
        $blocked = [['leader', PlacementRefusalCode::PlacementBlocked], ['reporter', PlacementRefusalCode::PlacementBlocked]];
        $this->assertSame($blocked, $diagnosis());

        foreach ([1005.0, 1010.0] as $retry => $now) {
            $placement->tick($now);
            $this->assertSame($retry + 2, $policy->attempts);
            $this->assertSame(PlacementState::Unplaced, $placement->registry()->get('render:1')?->state);
            $this->assertSame('no capable and online node fits the agent', $placement->registry()->get('render:1')?->reason);
            $this->assertSame($blocked, $diagnosis());
        }

        $lines = file_get_contents($log);
        $this->assertSame(1, substr_count($lines, "Placement waiting: 'render:1'"));
        $this->assertSame(2, substr_count($lines, "Placement retry: 'render:1' trigger=periodic"));
        unlink($log);
    }

    public function testReleasingAReservationWakesUnplacedBeforeThePeriodicDeadline(): void
    {
        [$placement, $mesh, , $policy] = $this->waiting(['1']);
        $mesh->capabilities['leader'] = ['slots=1'];
        $placement->registry()->put(new PlacementRecord('other', null, 'leader', PlacementState::Placing));
        $placement->tick(1001.0);
        $this->assertSame(1, $policy->attempts, 'Adding occupancy is not a release');
        $placement->registry()->put(new PlacementRecord('other', null, 'leader', PlacementState::Stopped));
        $placement->tick(1001.0);
        $this->assertSame(2, $policy->attempts);
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:1')?->state);
    }

    public function testARequestAfterTheSharedDeadlineUsesTheSameRetryAndSuccessPath(): void
    {
        [$placement, $mesh, , $policy] = $this->waiting(['1']);
        $mesh->capabilities['leader'] = ['slots=10'];
        $mesh->receivePlacementRequest($placement, 'another', new PeerPlacementRequestDTO('render', '1', 0));
        $this->assertSame(2, $policy->attempts, 'The local time of this external request is past the supplied deadline');
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:1')?->state);
        $placement->tick(1100.0);
        $this->assertSame(2, $policy->attempts);
    }

    public function testRefusedAndExplicitStopRemoveWaitingWork(): void
    {
        [$placement, , , $policy] = $this->waiting(['1', '2']);
        $placement->refusePlacement('render', '1', 'leader');
        $placement->stopAgentOnNode('render', '2', 'leader');
        $placement->tick(1100.0);
        $this->assertSame(2, $policy->attempts);
        $this->assertSame(PlacementState::Refused, $placement->registry()->get('render:1')?->state);
        $this->assertEquals(
            new PlacementRecord('render', '2', null, PlacementState::Stopped),
            $placement->registry()->get('render:2'),
        );
    }

    public function testLeadershipLossStopsTheOldSchedule(): void
    {
        [$placement, $mesh, , $policy] = $this->waiting(['1']);
        $mesh->capabilities['leader'] = ['slots=10'];
        $placement->onLostLeadership();
        $placement->noteNodeOnline('leader', 1001.0);
        $placement->tick(1100.0);
        $mesh->receivePlacementRequest($placement, 'asker', new PeerPlacementRequestDTO('render', '1', 0));
        $this->assertSame(1, $policy->attempts);
    }

    public function testQuorumLossStopsRetriesEvenWhenTheLeaderHostsNothing(): void
    {
        [$placement, $mesh, , $policy] = $this->waiting(['1']);
        $placement->noteQuorumLost(1001.0);
        $mesh->capabilities['leader'] = ['slots=10'];
        $placement->tick(1100.0);
        $this->assertSame(1, $policy->attempts);
    }

    public function testWaitingIsHeldBehindTheRebuildBarrierAndNoFollowerRetries(): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']], online: ['leader', 'unreported']);
        $policy = new RetryTestPolicy();
        $placement = new ClusterPlacement('leader', $mesh, new FakePlacementExecutor(), policy: $policy);
        PlacementTopicsFixture::forPlacement($placement);
        $placement->onBecameLeader(1000.0);
        $placement->registry()->put(new PlacementRecord('render', '1', null, PlacementState::Unplaced, 'no nodes'));
        $placement->noteNodeOnline('leader', 1000.0);
        $placement->tick(1010.0);
        $this->assertSame(0, $policy->attempts, 'Rebuild must settle before queued placement');
        FakePlacementMesh::hosted($placement, 'unreported', new HostedAgentsPicture([], null));
        $placement->tick(1010.0);
        $this->assertSame(1, $policy->attempts);

        $follower = new ClusterPlacement('leader', $mesh, new FakePlacementExecutor(), policy: $policy);
        $follower->registry()->put(new PlacementRecord('render', '2', null, PlacementState::Failed, 'no worker'));
        $follower->tick(1010.0);
        $follower->noteNodeOnline('leader', 1011.0);
        $follower->tick(1100.0);
        $this->assertSame(1, $policy->attempts, 'A follower has no retry authority');
    }

    public function testAQueuedRemotePlacementWaitsForItsStatusAndIsNeverRetriedWhilePlacing(): void
    {
        [$placement, $mesh, , $policy] = $this->waiting(['1']);
        $mesh->capabilities['reporter'] = ['slots=1'];
        $placement->tick(1005.0);
        $this->assertSame(PlacementState::Placing, $placement->registry()->get('render:1')?->state);
        $placement->tick(1010.0);
        $this->assertSame(2, $policy->attempts);
        FakePlacementMesh::status($placement, 'reporter', PeerAgentStatusDTO::started('render', '1', 1));
        $placement->tick(1100.0);
        $this->assertSame(2, $policy->attempts);
    }

    public function testOnePlacementFailureIsConsumedOnceAndCannotFailTheNextOrderToTheSameNode(): void
    {
        [$placement, $mesh] = $this->waiting(['1']);
        $mesh->capabilities['reporter'] = ['slots=1'];
        $placement->tick(1005.0);
        $firstId = $placement->registry()->get('render:1')?->placementId;
        $this->assertNotNull($firstId);
        $failure = PeerAgentStatusDTO::failed('render', '1', 'worker could not resume', placementId: $firstId, authorityTerm: 0);
        $placement->onAgentStatus('reporter', $failure);
        $failed = $placement->registry()->get('render:1');
        $this->assertSame(PlacementState::Failed, $failed?->state);

        $placement->onAgentStatus('reporter', $failure);
        $this->assertSame($failed, $placement->registry()->get('render:1'));

        $placement->placeAgentOnNode('render', '1', 'reporter');
        $replacement = $placement->registry()->get('render:1');
        $this->assertSame(PlacementState::Placing, $replacement?->state);
        $this->assertSame('reporter', $replacement->nodeId);
        $this->assertFalse($firstId->equals($replacement->placementId));

        $sentBeforeLateReports = $mesh->sent;
        $placement->onAgentStatus('reporter', PeerAgentStatusDTO::started('render', '1', 1, $firstId, 0, true));
        $placement->onAgentStatus('reporter', $failure);
        $this->assertSame($replacement, $placement->registry()->get('render:1'));
        $this->assertSame($sentBeforeLateReports, $mesh->sent, 'An old report does not stop the newer copy');
    }

    public function testTheCurrentFailureKeepsItsRetryDeadlineAcrossDuplicatesAndChecksTheSendingNode(): void
    {
        [$placement, $mesh, , $policy] = $this->waiting(['1']);
        $mesh->capabilities['reporter'] = ['slots=1'];
        $placement->tick(1005.0);
        $order = $placement->registry()->get('render:1');
        self::assertNotNull($order?->placementId);
        $failure = PeerAgentStatusDTO::failed('render', '1', 'refused', placementId: $order->placementId, authorityTerm: 0);
        $placement->onAgentStatus('other', $failure);
        self::assertSame($order, $placement->registry()->get('render:1'));
        $placement->onAgentStatus('reporter', $failure);

        $retryAt = new ReflectionProperty(ClusterPlacement::class, 'retryAt');
        $due = $retryAt->getValue($placement)['render:1'];
        $placement->tick($due - 0.001);
        $placement->onAgentStatus('reporter', $failure);
        self::assertSame($due, $retryAt->getValue($placement)['render:1']);
        self::assertSame(2, $policy->attempts);
        $placement->tick($due);
        self::assertSame(3, $policy->attempts);
        $replacement = $placement->registry()->get('render:1');
        self::assertSame('reporter', $replacement?->nodeId);
        self::assertSame(PlacementState::Placing, $replacement->state);
        self::assertFalse($order->placementId->equals($replacement->placementId));
    }

    public function testChangedDiagnosisDoesNotWakeTheQueueOrDuplicateItsEntryLog(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'hil446-');
        Logger::setLogFile($log);
        [$placement, $mesh, , $policy] = $this->waiting(['1']);
        $mesh->capabilities['leader'] = ['slots=0'];
        $placement->tick(1005.0);
        $this->assertSame(PlacementRefusalCode::InsufficientCapacity, $placement->registry()->get('render:1')?->refusals[0]->reasonCode);
        $placement->tick(1005.0);
        $this->assertSame(2, $policy->attempts);
        $lines = file_get_contents($log);
        $this->assertSame(1, substr_count($lines, "Placement waiting: 'render:1'"));
        $this->assertSame(1, substr_count($lines, "Placement retry: 'render:1' trigger=periodic"));
        $mesh->capabilities['leader'] = ['slots=1'];
        $placement->noteNodeOnline('leader', 1006.0);
        $placement->tick(1006.0);
        $lines = file_get_contents($log);
        $this->assertSame(1, substr_count($lines, "Placement resumed: 'render:1' on 'leader'"));
        unlink($log);
    }

    /**
     * The initial requests are held behind a real rebuild, then executed inside tick(1000).
     * This gives every deadline the same explicit origin without sleeps or private time edits.
     *
     * @param list<?string> $indexes Agent indexes, including singleton null
     * @param bool $fail Whether the first selection throws before any host is chosen
     * @param float $now Explicit origin of the initial attempts
     * @param list<string> $blocked Nodes under a placement block during those attempts
     * @return array{ClusterPlacement, FakePlacementMesh, FakePlacementExecutor, RetryTestPolicy} Driven coordinator and ports
     */
    private function waiting(array $indexes, bool $fail = false, float $now = 1000.0, array $blocked = []): array
    {
        $mesh = new FakePlacementMesh(['leader' => [], 'reporter' => []], linked: ['reporter'], online: ['leader', 'reporter']);
        $mesh->placementReadings = array_fill_keys($blocked, NodePlacementReading::Blocked);
        $executor = new FakePlacementExecutor();
        $policy = new RetryTestPolicy();
        $policy->throwNext = $fail;
        $placement = new ClusterPlacement('leader', $mesh, $executor, policy: $policy);
        PlacementTopicsFixture::forPlacement($placement);
        $placement->onBecameLeader($now);
        foreach ($indexes as $index) {
            $mesh->receivePlacementRequest($placement, 'asker', new PeerPlacementRequestDTO('render', $index, 0));
        }
        FakePlacementMesh::hosted($placement, 'reporter', new HostedAgentsPicture([], null));
        $placement->tick($now);

        return [$placement, $mesh, $executor, $policy];
    }
}

/** Counts actual policy attempts independently of the retry implementation. */
final class RetryTestPolicy implements PlacementPolicy
{
    public int $attempts = 0;

    public bool $throwNext = false;

    /**
     * @param list<string> $requiredTags Required tags
     * @param ResourceProfile $cost Charged cost
     * @param array<string, PlacementCandidate> $candidates Current candidates
     * @return ?string Best fit, or null
     * @throws LogicException When this attempt deliberately fails before choosing
     */
    public function selectNode(array $requiredTags, ResourceProfile $cost, array $candidates): ?string
    {
        $this->attempts++;
        if ($this->throwNext) {
            $this->throwNext = false;
            throw new LogicException('policy failed before choosing a host');
        }
        return new BestFitPlacementPolicy()->selectNode($requiredTags, $cost, $candidates);
    }
}
