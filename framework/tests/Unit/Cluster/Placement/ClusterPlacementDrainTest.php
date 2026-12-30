<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Closure;
use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Placement\BestFitPlacementPolicy;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\HostedCleanupStop;
use Hilos\Cluster\Placement\MoveEnd;
use Hilos\Cluster\Placement\NodeDrainEntry;
use Hilos\Cluster\Placement\NodeDrainReport;
use Hilos\Cluster\Placement\NodeDrainSource;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\PlacementCandidate;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementPolicy;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Hilos;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WeakReference;

/** Control replies are inline. Placement keeps its real selection, stop, return and worker proof. */
final class ClusterPlacementDrainTest extends TestCase
{
    use NodeDrainFixture;

    protected function setUp(): void
    {
        $this->setUpDrain();
    }

    protected function tearDown(): void
    {
        $this->tearDownDrain();
    }

    public function testBlockAloneDoesNothingAndAnExplicitEmptyPassCanFinish(): void
    {
        $this->block();
        $this->turns();
        self::assertSame('none', $this->report()->status);
        $this->begin();
        $this->turns();
        $report = $this->report();
        self::assertSame(['complete', 0, 0, [], []], [$report->status, $report->total, $report->moved, $report->remaining, $report->withdrawn]);
        self::assertSame(['replica'], $report->nodeDuties);
        self::assertSame(['singleton'], $report->leaderDuties);
        self::assertSame('blocked', $report->mode);
    }

    /** One slot on c is occupied until the first pass has accounted for all twenty addresses. */
    public function testOneDrainMovesSeventeenThenEighteenOnlyAfterTheNextWorkerConfirms(): void
    {
        $this->mesh->capabilities['b'] = ['slots=17'];
        $this->mesh->capabilities['c'] = ['slots=1'];
        $this->topics->hosted('c', new HostedAgentsPicture([$this->running('owner', 1)], null));
        $this->local('pinned');
        $this->local('busy');
        for ($i = 1; $i <= 18; ++$i) {
            $this->local('plain', (string)$i);
        }
        $this->executor->busyUntilMs = 321;
        $this->block();
        $this->begin();
        $this->until(fn (): bool => ($this->report()->remaining[1]->reason ?? null) === 'busy');
        $this->executor->busyUntilMs = null;
        for ($i = 1; $i <= 17; ++$i) {
            $this->turns();
            self::assertCount($i, $this->starts());
            [$node, $start] = $this->starts()[$i - 1];
            self::assertSame(['b', 'plain', (string)$i], [$node, $start->agentType, $start->agentIndex]);
            $this->topics->change('b', new HostedAgentsChange(
                new PeerPlacedAgentEntry('plain', (string)$i, $start->placementId, PlacementState::Started, workerStarted: true),
            ));
        }
        $this->turns();
        $partial = $this->report();
        self::assertSame(['a', 'a-start', 1, 'partial', 20, 17],
            [$partial->nodeId, $partial->start, $partial->revision, $partial->status, $partial->total, $partial->moved]);
        self::assertSame(['pinned', 'busy', 'no_destination'], array_column($partial->remaining, 'reason'));
        self::assertSame('18', $partial->remaining[2]->agentIndex);
        self::assertCount(17, $this->executor->revoked);

        $this->leader->stopAgentOnNode('owner', null, 'c');
        $this->mesh->answerStopRequest($this->mesh->sent[17][1]);
        $this->turns();
        self::assertCount(18, $this->starts());
        [$node, $last] = $this->starts()[17];
        self::assertSame(['c', 'plain', '18'], [$node, $last->agentType, $last->agentIndex]);
        $this->host('c', $last, false);
        $moving = $this->report();
        self::assertSame(['in_progress', 17, 'moving'], [$moving->status, $moving->moved, $moving->remaining[2]->state]);
        self::assertGreaterThan($partial->version, $moving->version);
        $this->host('c', $last);
        $after = $this->report();
        self::assertSame(['a', 'a-start', 1, 'partial', 20, 18],
            [$after->nodeId, $after->start, $after->revision, $after->status, $after->total, $after->moved]);
        self::assertGreaterThan($moving->version, $after->version);
        self::assertEquals(array_slice($partial->remaining, 0, 2), $after->remaining);
        self::assertSame([], $after->withdrawn);
        self::assertCount(18, $this->executor->revoked);
        self::assertCount(18, $this->starts());
    }

    /** The nine running copies on a keep their orders when the other node offers more room. */
    public function testABlockAloneLeavesNineAndOneOnTheirHosts(): void
    {
        $this->topics->hosted('b', new HostedAgentsPicture([$this->running('owner', 1)], null));
        $orders = [];
        for ($i = 1; $i <= 9; ++$i) {
            $this->local('plain', (string)$i);
            $orders[$i] = $this->leader->confirmedWorkerOrder("plain:$i", 'a');
            self::assertNotNull($orders[$i]);
        }
        $this->block();
        $this->turns();
        $this->leader->noteNodeOnline('c', 1000.1);
        $this->leader->notePlacementOpen('b', 1000.1);
        $this->turns();
        $this->leader->tick(1010.0);
        self::assertSame('none', $this->report()->status);
        self::assertNotNull($this->leader->confirmedWorkerOrder('owner', 'b'));
        foreach ($orders as $index => $order) {
            self::assertEquals($order, $this->leader->confirmedWorkerOrder("plain:$index", 'a'));
        }
        self::assertSame([], $this->executor->revoked);
        self::assertSame([], $this->mesh->sent);
    }

    public function testLocalBusyAndPinnedPassTheTurnToTheWriterAndCountItOnlyOnWorkerProof(): void
    {
        $this->local('busy');
        $this->local('pinned');
        $this->local('owner');
        $this->executor->busyUntilMs = 123;
        $this->block();
        $this->begin();
        $this->until(fn (): bool => ($this->report()->remaining[0]->reason ?? null) === 'busy');
        $this->executor->busyUntilMs = null;
        $this->turns();
        self::assertSame([['owner', null]], $this->executor->revoked);
        $start = $this->starts()[0][1];
        $this->host('b', $start, false);
        self::assertSame(0, $this->report()->moved);
        self::assertSame('moving', $this->report()->remaining[2]->state);
        $this->host('b', $start);
        $report = $this->report();
        self::assertSame(['partial', 3, 1], [$report->status, $report->total, $report->moved]);
        self::assertSame(['busy', 'pinned'], array_column($report->remaining, 'reason'));
        self::assertSame([123, null], array_column($report->remaining, 'busyUntilMs'));
        self::assertSame(['busy', 'pinned'], array_column($report->remaining, 'agentType'));
        self::assertSame([], $report->withdrawn);
        $this->begin();
        $this->turns();
        self::assertEquals($report, $this->report());
    }

    public function testAStartAdmittedBeforeTheBlockWaitsForItsDeferredFact(): void
    {
        $this->executor->waitsForWorker = true;
        $this->leader->placeAgentOnNode('plain', null, 'a');
        $old = $this->leader->localPlacementId('plain');
        $this->block();
        $this->begin();
        $this->turns();
        self::assertSame('in_progress', $this->report()->status);
        self::assertSame('state_unknown', $this->report()->remaining[0]->reason);
        self::assertSame([['plain'], 'waiting'], [$this->drainRow()['held'], $this->drainRow()['stage']], 'The inspection names what holds the end');
        $this->executor->waitsForWorker = false;
        $publish = null;
        $this->leader->noteAgentStarted('plain', null, placementId: $old, afterWrites: static function (Closure $send) use (&$publish): void {
            $publish = $send;
        });
        $this->turns();
        self::assertSame([], $this->executor->revoked);
        self::assertSame(1, $this->report()->total);
        $publish();
        $this->turns();
        self::assertSame([['plain', null]], $this->executor->revoked);
        self::assertEquals($old, $this->report()->remaining[0]->placementId);
        $this->host('b', $this->starts()[0][1]);
        self::assertSame('complete', $this->report()->status);
        self::assertSame(1, $this->report()->moved);
    }

    public function testAnUnconfirmedStopAndAMissingRecordCannotProveAnEmptyDrain(): void
    {
        $this->local('plain');
        $this->mesh->holdRtWritesAnswered = true;
        $this->leader->stopAgentOnNode('plain', null, 'a');
        $this->block();
        $this->begin();
        $this->turns();
        self::assertSame('in_progress', $this->report()->status);
        self::assertSame(1, $this->report()->total);
        self::assertSame([], $this->report()->withdrawn);
        $this->leader->registry()->forget('plain');
        $this->mesh->releaseRtWritesAnswered();
        $this->turns();
        self::assertSame(['in_progress', 0, []], [$this->report()->status, $this->report()->moved, $this->report()->withdrawn]);
        self::assertCount(1, $this->report()->remaining);
    }

    public function testInlineBusyEndsOnceAndTheNextAddressWaitsForTheResultWrite(): void
    {
        $this->topics->hosted('b', new HostedAgentsPicture([$this->running('busy', 1), $this->running('plain', 2)], null));
        $this->turns(3);
        $this->block('b');
        $release = null;
        $this->onWrite = static function (PeerNodeDrainDTO $request, Closure $answer) use (&$release): void {
            if ($request->entry?->reason === 'busy') {
                $release = $answer;
            } else {
                $answer();
            }
        };
        $this->mesh->whenPositioned = function (string $node, PeerStopAgentDTO $stop): void {
            self::assertSame('moving', $this->report($node)->remaining[0]->state);
            self::assertEquals($stop->placementId, $this->report($node)->remaining[0]->placementId);
            $this->mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::Busy, until: 456));
        };
        $this->begin('b');
        $this->turns();
        self::assertCount(1, $this->mesh->sent);
        self::assertSame([], $this->report('b')->leaderDuties);
        self::assertSame(456, $this->report('b')->remaining[0]->busyUntilMs);
        $this->mesh->whenPositioned = null;
        $release();
        $release();
        self::assertCount(1, $this->mesh->sent);
        $this->turns();
        self::assertCount(2, $this->mesh->sent);
        self::assertSame('plain', $this->mesh->sent[1][1]->agentType);
        self::assertSame(['remaining', 'moving'], array_column($this->report('b')->remaining, 'state'));
    }

    public function testUnknownAssignmentKeepsOnlyItsOwnSourceOccupied(): void
    {
        $this->local('plain');
        $this->local('owner');
        $this->topics->hosted('b', new HostedAgentsPicture([$this->running('busy', 1)], null));
        $this->turns(3);
        $this->block();
        $this->block('b');
        $this->begin();
        $this->turns();
        $this->mesh->completeRequest($this->starts()[0][1], new PeerRequestOutcome(DeliveryOutcome::Unknown));
        $this->begin('b');
        $this->turns();
        self::assertSame(['moving', 'pending'], array_column($this->report()->remaining, 'state'));
        self::assertSame('moving', $this->report('b')->remaining[0]->state);
        $stop = $this->mesh->sent[1][1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        $this->mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::Busy));
        $this->turns();
        self::assertSame('partial', $this->report('b')->status);
        self::assertSame('in_progress', $this->report()->status);
        self::assertCount(1, $this->executor->revoked);
        self::assertCount(1, $this->starts());
    }

    /** @param string $change Fact changed while the source was confirming moving */
    #[TestWith(['quorum'])]
    #[TestWith(['open'])]
    #[TestWith(['cancel'])]
    public function testMovingConfirmationRechecksAuthorityAndTheExactOrder(string $change): void
    {
        $this->local('plain');
        $this->block();
        $this->onWrite = function (PeerNodeDrainDTO $request, Closure $answer) use ($change): void {
            if ($request->entry?->state === 'moving') {
                match ($change) {
                    'quorum' => $this->leadership->quorum = false,
                    'open' => Hilos::$cluster->registerLocalPlacementMode(new NodePlacementModeState(NodePlacementMode::Open, 2)),
                    'cancel' => $this->leader->stopAgentOnNode('plain', null, 'a'),
                };
            }
            $answer();
        };
        $this->begin();
        $this->turns();
        self::assertSame([], $this->starts());
        self::assertCount($change === 'cancel' ? 1 : 0, $this->executor->revoked);
        if ($change === 'cancel') {
            self::assertSame('complete', $this->report()->status);
            self::assertSame('canceled', $this->report()->withdrawn[0]->reason);
        }
    }

    /** @param bool $return Whether both destination orders decline and the move uses its ordinary return */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testOpeningAfterStopAdmissionLetsTheAcceptedMoveFinish(bool $return): void
    {
        $this->local('plain');
        $this->local('owner');
        $old = $this->leader->localPlacementId('plain');
        $neighbor = $this->leader->localPlacementId('owner');
        $this->executor->holdStopped = true;
        $this->block();
        $this->begin();
        $this->turns();
        self::assertSame([['plain', null]], $this->executor->revoked);
        self::assertEquals($old, $this->report()->remaining[0]->placementId);
        self::assertCount(1, $this->executor->heldStopped);
        self::assertSame([], $this->starts());

        Hilos::$cluster->registerLocalPlacementMode(new NodePlacementModeState(NodePlacementMode::Open, 2));
        $this->turns();
        self::assertSame([], $this->starts());
        $this->executor->releaseStopped();
        $this->turns();
        self::assertCount(1, $this->starts());
        $start = $this->starts()[0][1];
        self::assertSame('plain', $start->agentType);
        self::assertTrue($old->precedes($start->placementId));
        if ($return) {
            $this->declinePair(0, 'b');
            $this->confirmReturn();
            $restored = $this->leader->confirmedWorkerOrder('plain', 'a');
            self::assertNotNull($restored);
            self::assertTrue($this->starts()[1][1]->placementId->precedes($restored));
            self::assertNull($this->leader->confirmedWorkerOrder('plain', 'b'));
        } else {
            $this->host('b', $start);
            self::assertEquals($start->placementId, $this->leader->confirmedWorkerOrder('plain', 'b'));
            self::assertNull($this->leader->localPlacementId('plain'));
        }
        self::assertEquals($neighbor, $this->leader->confirmedWorkerOrder('owner', 'a'));
        self::assertSame([['plain', null]], $this->executor->revoked);
        self::assertCount($return ? 2 : 1, $this->starts());
        self::assertSame(NodeDrainReport::UNKNOWN, $this->report()->status);
    }

    public function testALateReturnRequiresASecondMovingConfirmationBeforeTheLocalStop(): void
    {
        $this->local('plain');
        $this->local('owner');
        $this->leader->movePlanned('owner', null, static function (MoveEnd $end): void {});
        $this->block();
        $this->begin();
        $this->until(fn (): bool => ($this->report()->remaining[0]->state ?? null) === NodeDrainEntry::MOVING);
        $first = $this->report();
        self::assertSame([['owner', null]], $this->executor->revoked);

        $this->declinePair(0, 'b');
        $this->leader->noteAgentStarted('owner', null, placementId: $this->leader->localPlacementId('owner'));
        $late = $this->report();
        self::assertSame([$first->version + 1, 2], [$late->version, $late->total]);
        self::assertSame(['moving', 'pending'], array_column($late->remaining, 'state'));
        self::assertSame([['owner', null]], $this->executor->revoked);

        $writes = [];
        $this->onWrite = function (PeerNodeDrainDTO $request, Closure $answer) use (&$writes): void {
            if ($writes === []) {
                self::assertSame([['owner', null]], $this->executor->revoked);
            }
            $writes[] = $request;
            $answer();
        };
        $this->until(fn (): bool => count($this->starts()) === 3);
        self::assertSame([$late->version, NodeDrainEntry::MOVING, 'plain'],
            [$writes[0]->version, $writes[0]->entry->state, $writes[0]->entry->agentId()]);
        self::assertEquals($first->remaining[0]->placementId, $writes[0]->entry->placementId);
        self::assertSame([['owner', null], ['plain', null]], $this->executor->revoked);
        $this->host('b', $this->starts()[2][1]);
        self::assertSame(1, $this->report()->moved);
    }

    public function testInterruptedMoveWaitsForConfirmedCancellation(): void
    {
        $this->ordered();
        $this->leader->stopAgentOnNode('plain', null, 'b');
        $this->turns();
        self::assertSame('interrupted', $this->report()->remaining[0]->reason);
        self::assertSame('in_progress', $this->report()->status);
        $this->mesh->answerStopRequest($this->mesh->sent[1][1]);
        $this->turns();
        $report = $this->report();
        self::assertSame(['complete', 1, 0, []], [$report->status, $report->total, $report->moved, $report->remaining]);
        self::assertSame(['withdrawn', 'canceled'], [$report->withdrawn[0]->state, $report->withdrawn[0]->reason]);
        self::assertCount(1, $this->starts());
    }

    /** A later fit, independent of the failed start, gives the returned worker another opportunity. */
    public function testFailureAfterAcceptanceWaitsForANewSuitableDestination(): void
    {
        $first = $this->ordered();
        $this->failStart($first);
        $this->confirmReturn();
        self::assertSame('returned', $this->report()->remaining[0]->reason);
        self::assertSame('partial', $this->report()->status);
        $returned = $this->report();
        $this->begin();
        $this->leader->tick(1010.0);
        $this->leader->tick(1020.0);
        self::assertEquals($returned, $this->report());
        self::assertCount(1, $this->executor->revoked);
        self::assertCount(1, $this->starts());
        $this->mesh->capabilities['c'] = ['slots=0'];
        $this->leader->noteNodeOnline('c', 1020.0);
        $this->turns(now: 1020.0);
        self::assertEquals($returned, $this->report());
        $this->mesh->capabilities['c'] = ['slots=60'];
        $this->leader->noteNodeOnline('c', 1020.0);
        $this->turns(now: 1020.0);
        self::assertSame(['b', 'c'], array_column($this->starts(), 0));
        self::assertCount(2, $this->executor->revoked);
        $this->host('c', $this->starts()[1][1], now: 1020.0);
        self::assertSame(['complete', 1], [$this->report()->status, $this->report()->moved]);
    }

    public function testAnEquivalentCapacityAnnouncementDoesNotResumeAReturn(): void
    {
        $this->mesh->capabilities['c'] = ['worker', 'slots=1', 'gpu', 'cpu=8'];
        $this->leader->noteNodeOnline('c', 1000.1);
        $this->failStart($this->ordered());
        $this->confirmReturn();
        $returned = $this->report();
        self::assertSame(['partial', 'returned'], [$returned->status, $returned->remaining[0]->reason]);
        $this->mesh->placementReadings['b'] = NodePlacementReading::Blocked;

        foreach ([
            ['worker', 'slots=1.0', 'gpu', 'cpu=8'],
            ['cpu=8', 'gpu', 'slots=9', 'worker', 'slots=1', 'gpu'],
        ] as $equivalent) {
            $this->mesh->capabilities['c'] = $equivalent;
            $this->leader->noteNodeOnline('c', 1000.1);
            $this->turns();
            self::assertEquals($returned, $this->report());
            self::assertSame([['plain', null]], $this->executor->revoked);
            self::assertSame(['b'], array_column($this->starts(), 0));
        }

        $this->mesh->capabilities['c'] = ['worker', 'slots=2', 'gpu', 'cpu=8'];
        $this->leader->noteNodeOnline('c', 1000.1);
        $this->turns();
        self::assertSame(['b', 'c'], array_column($this->starts(), 0));
        self::assertSame([['plain', null], ['plain', null]], $this->executor->revoked);
        $this->host('c', $this->starts()[1][1]);
        $final = $this->report();
        self::assertSame([$returned->start, $returned->revision, 'complete', 1], [$final->start, $final->revision, $final->status, $final->moved]);
    }

    /** A temporary reservation released during a return cannot start another round on the same source. */
    public function testTwoReturnsCannotSupplyOneAnotherWithFreshCapacity(): void
    {
        $this->local('plain');
        $this->local('owner');
        $this->block();
        $this->begin();
        $this->turns();
        foreach (['plain', 'owner'] as $index => $type) {
            $start = $this->starts()[$index][1];
            self::assertSame($type, $start->agentType);
            $this->failStart($start);
            $this->until(fn (): bool => $this->leader->localPlacementId($type) !== null);
            $this->leader->noteAgentStarted($type, null, placementId: $this->leader->localPlacementId($type));
            $this->turns();
        }
        self::assertSame('partial', $this->report()->status);
        self::assertSame(['returned', 'returned'], array_column($this->report()->remaining, 'reason'));
        self::assertCount(2, $this->starts());
        self::assertCount(2, $this->executor->revoked);
    }

    public function testAnOrdinaryWaitLetsTheNextAddressProceed(): void
    {
        $this->local('plain');
        $this->local('owner');
        $this->block();
        $this->begin();
        $this->turns();
        $this->mesh->capabilities['a'] = ['slots=0'];
        $this->failStart($this->starts()[0][1]);
        $this->turns();
        self::assertSame('waiting', $this->report()->remaining[0]->reason);
        self::assertSame('moving', $this->report()->remaining[1]->state);
        // The released reservation wakes Unplaced. Only the ordinary retry issues this second order for plain.
        self::assertSame(['plain', 'plain', 'owner'], array_column(array_column($this->starts(), 1), 'agentType'));
        self::assertSame([['plain', null], ['owner', null]], $this->executor->revoked);
        self::assertSame(['b', 'b', 'c'], array_column($this->starts(), 0));
        $this->host('c', $this->starts()[2][1]);
        self::assertSame('in_progress', $this->report()->status);
        self::assertSame(1, $this->report()->moved);
        $this->host('b', $this->starts()[1][1]);
        self::assertSame('complete', $this->report()->status);
        self::assertSame(2, $this->report()->moved);
        self::assertCount(3, $this->starts());
    }

    /** @param string $next Outcome of the only additional pass */
    #[TestWith(['success'])]
    #[TestWith(['declined'])]
    #[TestWith(['no target'])]
    public function testOnlyTwoProvenDeclinesAndAConfirmedReturnAllowOnePassOnANewTarget(string $next): void
    {
        $this->local('plain');
        $this->local('pinned');
        $this->block();
        $this->begin();
        $this->turns();
        if ($next === 'no target') {
            $this->mesh->placementReadings['c'] = NodePlacementReading::Blocked;
        }
        $this->declinePair(0, 'b');
        $back = $this->leader->localPlacementId('plain');
        $this->turns();
        self::assertSame('moving', $this->report()->remaining[0]->state, 'The return needs worker confirmation');
        self::assertCount(1, $this->executor->revoked);
        $this->leader->noteAgentStarted('plain', null, placementId: $back);
        $this->until(fn (): bool => $this->report()->status === 'partial');
        $first = $this->report();
        self::assertSame(['returned', 'pinned'], array_column($first->remaining, 'reason'));
        self::assertEquals($back, $first->remaining[0]->placementId);
        self::assertSame(0, $first->moved);
        self::assertCount(1, $this->executor->revoked);
        $this->begin();
        $this->turns();
        if ($next === 'no target') {
            self::assertSame('returned', $this->report()->remaining[0]->reason);
            self::assertCount(1, $this->executor->revoked);
            self::assertCount(2, $this->starts());
            $this->leader->tick(1006.0);
            $this->leader->noteNodeOnline('b', 1006.0);
            $this->turns(now: 1006.0);
            self::assertEquals($first, $this->report());
            $this->mesh->placementReadings['b'] = NodePlacementReading::Blocked;
            $this->turns(now: 1006.0);
            $this->mesh->placementReadings['b'] = NodePlacementReading::Open;
            $this->leader->notePlacementOpen('b', 1006.0);
            $this->turns(now: 1006.0);
            self::assertEquals($first, $this->report());
            self::assertCount(2, $this->starts());
            $this->mesh->placementReadings['c'] = NodePlacementReading::Open;
            $this->leader->notePlacementOpen('c', 1006.0);
            $this->turns(now: 1006.0);
            self::assertSame(['b', 'b', 'c'], array_column($this->starts(), 0));
            self::assertCount(2, $this->executor->revoked);
            $this->host('c', $this->starts()[2][1], now: 1006.0);
            self::assertSame(1, $this->report()->moved);
            return;
        }
        self::assertSame(['b', 'b', 'c'], array_column($this->starts(), 0));
        self::assertCount(2, $this->executor->revoked);
        if ($next === 'declined') {
            $this->declinePair(2, 'c');
            $this->confirmReturn();
            self::assertSame('returned', $this->report()->remaining[0]->reason);
            self::assertSame(0, $this->report()->moved);
            self::assertCount(4, $this->starts());
        } else {
            $this->host('c', $this->starts()[2][1]);
            self::assertSame(1, $this->report()->moved);
            self::assertSame(['pinned'], array_column($this->report()->remaining, 'reason'));
        }
        $final = $this->report();
        self::assertSame('partial', $final->status);
        $orders = $this->starts();
        $this->begin();
        $this->turns();
        $this->leader->tick(1010.0);
        $this->leader->tick(1020.0);
        self::assertEquals($final, $this->report());
        self::assertSame($orders, $this->starts());
        self::assertCount(2, $this->executor->revoked);
    }

    public function testTheNextIndependentOpeningCanUseAnEarlierDeclinedTarget(): void
    {
        $this->ordered();
        $this->declinePair(0, 'b');
        $this->confirmReturn();
        self::assertSame(['b', 'b', 'c'], array_column($this->starts(), 0));
        $this->declinePair(2, 'c');
        $this->confirmReturn();
        $returned = $this->report();
        self::assertSame(['partial', 'returned', 0], [$returned->status, $returned->remaining[0]->reason, $returned->moved]);
        $this->mesh->placementReadings['b'] = NodePlacementReading::Blocked;
        $this->mesh->placementReadings['c'] = NodePlacementReading::Blocked;
        $this->begin();
        $this->turns(now: 1010.0);
        self::assertEquals($returned, $this->report());
        self::assertCount(2, $this->executor->revoked);
        $this->mesh->placementReadings['b'] = NodePlacementReading::Open;
        $this->leader->notePlacementOpen('b', 1010.0);
        $this->turns(now: 1010.0);
        self::assertSame(['b', 'b', 'c', 'c', 'b'], array_column($this->starts(), 0));
        self::assertCount(3, $this->executor->revoked);
        $this->host('b', $this->starts()[4][1], now: 1010.0);
        self::assertSame([$returned->start, $returned->revision, 'complete', 1],
            [$this->report()->start, $this->report()->revision, $this->report()->status, $this->report()->moved]);
    }

    /** A late address advances the source version before admission of the additional Stop. */
    public function testAnUnadmittedAdditionalStopKeepsItsExclusions(): void
    {
        $this->mesh->capabilities['a'] = ['slots=0'];
        $this->topics->hosted('b', new HostedAgentsPicture([$this->running('plain', 1)], null));
        $this->turns();
        $this->block('b');
        $this->begin('b');
        $this->turns();
        $firstStop = $this->mesh->sent[0][1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $firstStop);
        $this->mesh->answerStopRequest($firstStop);
        $this->topics->hosted('b', new HostedAgentsPicture([], null));
        $this->turns();
        $this->declinePair(0, 'c');
        $back = $this->starts()[2][1];
        self::assertSame(['c', 'c', 'b'], array_column($this->starts(), 0));
        $this->mesh->capabilities['a'] = ['slots=1'];
        $this->host('b', $back);
        $stale = $this->mesh->sent[array_key_last($this->mesh->sent)][1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $stale);
        self::assertEquals($back->placementId, $stale->placementId);
        $extra = $this->running('pinned', 100);
        $this->records['b']->put('b', 'b-start', 1, $stale->drain->version,
            new NodeDrainEntry('pinned', null, $extra->placementId, NodeDrainEntry::PENDING, 'b'));
        $this->topics->change('b', new HostedAgentsChange($extra));
        $this->mesh->completeRequest($stale, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::DrainMismatch));
        $this->turns();
        $fresh = $this->mesh->sent[array_key_last($this->mesh->sent)][1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $fresh);
        self::assertNotSame($stale->stopId, $fresh->stopId);
        self::assertSame($stale->drain->version + 2, $fresh->drain->version);
        self::assertEquals($stale->placementId, $fresh->placementId);
        self::assertCount(3, $this->starts());
        $this->mesh->answerStopRequest($fresh);
        $this->topics->hosted('b', new HostedAgentsPicture([$extra], null));
        $this->turns();
        self::assertSame(['c', 'c', 'b'], array_column($this->starts(), 0));
        $this->leader->noteAgentStarted('plain', null, placementId: $this->leader->localPlacementId('plain'));
        $this->turns();
        $final = $this->report('b');
        self::assertSame(['partial', 1, 'a'], [$final->status, $final->moved, $this->leader->registry()->get('plain')->nodeId]);
        self::assertSame(['pinned'], array_column($final->remaining, 'reason'));
    }

    /**
     * @param bool $duringSelection Whether the other worker returns inside the policy call
     * @param bool $canceled Whether the operator stops the drain's worker during the new moving write
     */
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function testALateLocalReturnKeepsTheUnadmittedAdditionalMovesExclusions(bool $duringSelection, bool $canceled): void
    {
        $this->local('plain');
        $this->local('owner');
        $this->leader->movePlanned('owner', null, static function (MoveEnd $end): void {});
        $this->mesh->placementReadings['c'] = NodePlacementReading::Blocked;
        $this->block();
        $this->begin();
        $this->turns();
        $this->declinePair(1, 'b');
        $back = $this->leader->localPlacementId('plain');
        $this->mesh->placementReadings['c'] = NodePlacementReading::Open;
        $this->leader->noteAgentStarted('plain', null, placementId: $back);
        $this->until(fn (): bool => $this->report()->remaining[0]->state === NodeDrainEntry::MOVING
            && $back->equals($this->report()->remaining[0]->placementId));
        $stale = $this->report();
        self::assertEquals($back, $stale->remaining[0]->placementId);
        self::assertSame([['owner', null], ['plain', null]], $this->executor->revoked);

        $returnOwner = function (): void {
            $this->mesh->placementReadings['c'] = NodePlacementReading::Blocked;
            $this->mesh->completeRequest($this->starts()[0][1], new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            $this->mesh->completeRequest($this->starts()[3][1], new PeerRequestOutcome(DeliveryOutcome::Expired));
            $this->leader->noteAgentStarted('owner', null, placementId: $this->leader->localPlacementId('owner'));
        };
        if ($duringSelection) {
            $policy = $this->createStub(PlacementPolicy::class);
            $bestFit = new BestFitPlacementPolicy();
            $returnDuringPick = $returnOwner;
            $policy->method('selectNode')->willReturnCallback(static function (
                array $tags, ResourceProfile $cost, array $candidates,
            ) use ($bestFit, &$returnDuringPick): ?string {
                $target = $bestFit->selectNode($tags, $cost, $candidates);
                $return = $returnDuringPick;
                $returnDuringPick = null;
                $return?->__invoke();
                return $target;
            });
            new ReflectionProperty(ClusterPlacement::class, 'policy')->setValue($this->leader, $policy);
        } else {
            $returnOwner();
        }

        $release = null;
        $this->onWrite = static function (PeerNodeDrainDTO $request, Closure $answer) use ($stale, &$release): void {
            if ($request->entry?->agentId() === 'plain' && $request->entry->state === NodeDrainEntry::MOVING) {
                self::assertSame($stale->version + 1, $request->version);
                self::assertEquals($stale->remaining[0], $request->entry);
                $release = $answer;
            } else {
                $answer();
            }
        };
        $this->until(static function () use (&$release): bool {
            return $release !== null;
        });
        $this->turns();
        self::assertSame($stale->version + 2, $this->report()->version);
        self::assertSame([['owner', null], ['plain', null]], $this->executor->revoked);

        $this->onWrite = null;
        $this->leader->stopAgentOnNode('owner', null, 'a');
        if ($canceled) {
            $this->leader->stopAgentOnNode('plain', null, 'a');
            $this->mesh->placementReadings['c'] = NodePlacementReading::Open;
            $this->leader->notePlacementOpen('c', 1000.1);
            $release();
            $this->turns();
            $final = $this->report();
            self::assertSame(['complete', 0, []], [$final->status, $final->moved, $final->remaining]);
            self::assertSame(['plain', 'owner'], array_column($final->withdrawn, 'agentType'));
            self::assertSame([['owner', null], ['plain', null], ['owner', null], ['plain', null]], $this->executor->revoked);
            self::assertSame(['b', 'b', 'b', 'b'], array_column($this->starts(), 0));
            return;
        }
        $release();
        $this->turns();
        self::assertSame([['owner', null], ['plain', null], ['owner', null]], $this->executor->revoked);
        self::assertSame(['returned'], array_column($this->report()->remaining, 'reason'));
        self::assertSame(['owner'], array_column($this->report()->withdrawn, 'agentType'));
        self::assertSame(['b', 'b', 'b', 'b'], array_column($this->starts(), 0));

        $this->mesh->placementReadings['c'] = NodePlacementReading::Open;
        $this->leader->notePlacementOpen('c', 1000.1);
        $this->turns();
        self::assertSame([['owner', null], ['plain', null], ['owner', null], ['plain', null]], $this->executor->revoked);
        self::assertSame(['b', 'b', 'b', 'b', 'c'], array_column($this->starts(), 0));
        $this->host('c', $this->starts()[4][1]);
        self::assertSame(1, $this->report()->moved);
    }

    /** @param bool $staleWrite Whether another local return beats the fresh write to the source */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testRereadingAnUnconfirmedMovingWriteKeepsTheAdditionalMovesExclusions(bool $staleWrite): void
    {
        $this->mesh->placementReadings['c'] = NodePlacementReading::Blocked;
        $this->local('plain');
        $this->local('owner');
        $this->leader->movePlanned('owner', null, static function (MoveEnd $end): void {});
        if ($staleWrite) {
            $this->local('busy');
            $this->leader->movePlanned('busy', null, static function (MoveEnd $end): void {});
        }
        $this->block();
        $this->begin();
        $this->turns();
        $this->declinePair($staleWrite ? 2 : 1, 'b');
        $back = $this->leader->localPlacementId('plain');
        $this->mesh->placementReadings['c'] = NodePlacementReading::Open;
        $this->leader->noteAgentStarted('plain', null, placementId: $back);
        $this->until(fn (): bool => $this->report()->remaining[0]->state === NodeDrainEntry::MOVING
            && $back->equals($this->report()->remaining[0]->placementId));
        $stale = $this->report();

        $return = function (string $type): void {
            foreach ([DeliveryOutcome::NotDelivered, DeliveryOutcome::Expired] as $outcome) {
                $orders = array_values(array_filter($this->starts(), static fn (array $sent): bool => $sent[1]->agentType === $type));
                $this->mesh->completeRequest($orders[array_key_last($orders)][1], new PeerRequestOutcome($outcome));
            }
            $this->leader->noteAgentStarted($type, null, placementId: $this->leader->localPlacementId($type));
        };
        $this->mesh->placementReadings['c'] = NodePlacementReading::Blocked;
        $return('owner');
        self::assertSame($stale->version + 1, $this->report()->version);
        $this->beforeWrite = static function (PeerNodeDrainDTO $request) use ($staleWrite, $return): void {
            if ($staleWrite && $request->entry?->agentId() === 'plain' && $request->entry->state === NodeDrainEntry::MOVING) {
                $return('busy');
            }
        };
        $release = null;
        $this->onWrite = static function (PeerNodeDrainDTO $request, Closure $answer, PeerRequestOutcome $outcome) use (
            $stale, $staleWrite, &$release,
        ): void {
            if ($request->entry?->agentId() !== 'plain' || $request->entry->state !== NodeDrainEntry::MOVING) {
                $answer();
                return;
            }
            self::assertSame([$stale->start, $stale->revision, $stale->version + 1, self::TERM],
                [$request->start, $request->revision, $request->version, $request->authorityTerm]);
            self::assertEquals($stale->remaining[0], $request->entry);
            self::assertSame($staleWrite ? DeliveryOutcome::Refused : DeliveryOutcome::Done, $outcome->outcome);
            self::assertSame($staleWrite ? DeliveryRefusalReason::HandlerFailed : null, $outcome->reason);
            $release = $answer;
        };
        $this->until(static function () use (&$release): bool {
            return $release !== null;
        });
        $this->beforeWrite = $this->onWrite = null;
        $this->turns();
        self::assertSame($stale->version + 2, $this->report()->version);
        self::assertEquals($stale->remaining[0], $this->report()->remaining[0]);
        $this->leader->stopAgentOnNode('owner', null, 'a');
        if ($staleWrite) {
            $this->leader->stopAgentOnNode('busy', null, 'a');
        }
        $stops = $this->executor->revoked;
        self::assertSame(1, count(array_keys(array_column($stops, 0), 'plain', true)));
        $orders = $this->starts();
        $release($staleWrite ? null : new PeerRequestOutcome(DeliveryOutcome::Unknown));
        $this->turns();
        self::assertSame($stops, $this->executor->revoked);
        self::assertSame($orders, $this->starts());
        $returned = $this->report();
        self::assertSame(['partial', 'returned', 0], [$returned->status, $returned->remaining[0]->reason, $returned->moved]);
        self::assertEquals($back, $this->leader->confirmedWorkerOrder('plain', 'a'));
        self::assertEquals($back, $returned->remaining[0]->placementId);

        $confirmed = null;
        $this->onWrite = static function (PeerNodeDrainDTO $request, Closure $answer, PeerRequestOutcome $outcome) use (
            $returned, $stale, &$confirmed,
        ): void {
            self::assertSame([$returned->start, $returned->revision, $returned->version, self::TERM],
                [$request->start, $request->revision, $request->version, $request->authorityTerm]);
            self::assertEquals($stale->remaining[0], $request->entry);
            self::assertSame(DeliveryOutcome::Done, $outcome->outcome);
            $confirmed = $answer;
        };
        $this->mesh->placementReadings['c'] = NodePlacementReading::Open;
        $this->leader->notePlacementOpen('c', 1000.1);
        $this->until(static function () use (&$confirmed): bool {
            return $confirmed !== null;
        });
        self::assertSame($returned->version + 1, $this->report()->version);
        $release();
        $this->turns();
        self::assertSame($stops, $this->executor->revoked);
        self::assertSame($orders, $this->starts());
        $this->onWrite = null;
        $confirmed();
        $this->turns();
        self::assertSame([...$stops, ['plain', null]], $this->executor->revoked);
        self::assertSame([...array_column($orders, 0), 'c'], array_column($this->starts(), 0));
        $this->host('c', $this->starts()[count($orders)][1]);
        self::assertSame(1, $this->report()->moved);
    }

    public function testTheFirstAdditionalMovingWriteSurvivesAPortionedReadAfterReceiptLoss(): void
    {
        new ReflectionProperty(NodeDrainSource::class, 'nowNs')->setValue($this->sources['a'], static fn (): int => 0);
        $this->mesh->placementReadings['c'] = NodePlacementReading::Blocked;
        $this->local('pinned');
        $this->ordered();
        $this->declinePair(0, 'b');
        $this->confirmReturn();
        $returned = $this->report();
        self::assertSame(['pinned', 'returned'], array_column($returned->remaining, 'reason'));

        $release = null;
        $this->onWrite = static function (PeerNodeDrainDTO $request, Closure $answer, PeerRequestOutcome $outcome) use ($returned, &$release): void {
            self::assertSame([$returned->version, 'plain', NodeDrainEntry::MOVING],
                [$request->version, $request->entry?->agentId(), $request->entry?->state]);
            self::assertEquals($returned->remaining[1]->placementId, $request->entry->placementId);
            self::assertSame(DeliveryOutcome::Done, $outcome->outcome);
            $release = $answer;
        };
        $this->mesh->placementReadings['c'] = NodePlacementReading::Open;
        $this->leader->notePlacementOpen('c', 1000.1);
        $this->until(static function () use (&$release): bool {
            return $release !== null;
        });
        $this->onWrite = null;
        $this->mesh->placementReadings['c'] = NodePlacementReading::Blocked;
        $release(new PeerRequestOutcome(DeliveryOutcome::Unknown));

        // The last read page has both entries. Each turn can collect only one.
        for ($turn = 0; $turn < 12 && $this->control->hasReadyWork(); ++$turn) {
            $this->control->advance(self::TERM, 2, static fn (): bool => true);
        }
        $this->turns();
        self::assertSame([['plain', null]], $this->executor->revoked);
        self::assertSame(['b', 'b'], array_column($this->starts(), 0));
        self::assertEquals($returned->remaining, $this->report()->remaining);
        self::assertGreaterThan($returned->version + 1, $this->report()->version);
    }

    public function testNoDestinationLeavesTheSourceRunningAndRepeatedReadsIssueNothing(): void
    {
        $this->local('plain');
        $this->mesh->placementReadings['b'] = $this->mesh->placementReadings['c'] = NodePlacementReading::Blocked;
        $this->block();
        $this->begin();
        $this->turns();
        $partial = $this->report();
        self::assertSame('partial', $partial->status);
        self::assertSame('no_destination', $partial->remaining[0]->reason);
        $this->begin();
        $this->turns();
        self::assertEquals($partial, $this->report());
        self::assertSame([], $this->executor->revoked);
        self::assertSame([], $this->starts());
        $this->turns(now: 1005.1);
        self::assertEquals($partial, $this->report());
        $this->mesh->placementReadings['b'] = NodePlacementReading::Open;
        $this->turns(now: 1010.09);
        self::assertEquals($partial, $this->report());
        self::assertSame([], $this->starts());
        $this->turns(now: 1010.1);
        self::assertSame(['b'], array_column($this->starts(), 0));
        $this->host('b', $this->starts()[0][1], now: 1010.1);
        self::assertSame('complete', $this->report()->status);
    }

    /** Quorum recovery reads the partial version, then the online fact supplies the missing condition. */
    public function testARebuiltPartialWaitsForRoomAndKeepsTheOriginalBlock(): void
    {
        $this->local('plain');
        $this->mesh->online = ['a'];
        unset($this->mesh->capabilities['b'], $this->mesh->capabilities['c']);
        $this->block();
        $this->begin();
        $this->turns();
        $partial = $this->report();
        self::assertSame(['no_destination'], array_column($partial->remaining, 'reason'));
        $this->leadership->quorum = false;
        $this->turns();
        $this->mesh->online[] = 'b';
        $this->mesh->capabilities['b'] = ['slots=50'];
        $this->leadership->quorum = true;
        $this->turns();
        self::assertEquals($partial, $this->report());
        self::assertSame([], $this->starts());
        $this->leader->noteNodeOnline('b', 1000.1);
        $this->turns();
        self::assertSame(['b'], array_column($this->starts(), 0));
        $this->host('b', $this->starts()[0][1]);
        $after = $this->report();
        self::assertSame(['complete', 1, 1, 'a-start'], [$after->status, $after->moved, $after->revision, $after->start]);
        self::assertSame($partial->version + 3, $after->version);
    }

    /** Opening and blocking the source again gives the new block no drain to wake. */
    public function testAnOpenSourceRetiresTheOldDeadlineAndTheOldCapacityWait(): void
    {
        $this->local('plain');
        $this->mesh->placementReadings['b'] = $this->mesh->placementReadings['c'] = NodePlacementReading::Blocked;
        $this->block();
        $this->begin();
        $this->turns();
        self::assertSame('partial', $this->report()->status);
        Hilos::$cluster->registerLocalPlacementMode(new NodePlacementModeState(NodePlacementMode::Open, 2));
        Hilos::$cluster->registerLocalPlacementMode(new NodePlacementModeState(NodePlacementMode::Blocked, 3));
        $this->mesh->placementReadings['b'] = NodePlacementReading::Open;
        $this->leader->notePlacementOpen('b', 1000.1);
        $this->turns();
        $this->leader->tick(1010.0);
        self::assertSame('unknown', $this->report()->status);
        self::assertSame('none', $this->records['a']->read('a', 'a-start', 3, true)->status);
        self::assertSame([], $this->executor->revoked);
        self::assertSame([], $this->starts());
    }

    /** Only the matching host confirmation can ask the busy worker again ahead of its timer. */
    public function testFreshEvidenceForOneBusyWorkerLeavesItsNeighborAsleep(): void
    {
        $one = $this->running('busy', 1);
        $two = $this->running('plain', 2);
        $this->topics->hosted('b', new HostedAgentsPicture([$one, $two], null));
        $this->turns(3);
        $this->block('b');
        $this->mesh->whenPositioned = function (string $node, PeerStopAgentDTO $stop): void {
            $this->mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::Busy, until: 456));
        };
        $this->begin('b');
        $this->turns(20);
        $partial = $this->report('b');
        self::assertSame(['busy', 'busy'], array_column($partial->remaining, 'reason'));
        self::assertCount(2, $this->mesh->sent);
        $this->leader->notePlacementOpen('c', 1000.1);
        $this->turns();
        self::assertEquals($partial, $this->report('b'));
        $this->topics->change('b', new HostedAgentsChange($two));
        $this->turns();
        self::assertCount(3, $this->mesh->sent);
        self::assertSame('plain', $this->mesh->sent[2][1]->agentType);
        self::assertSame($partial->version + 3, $this->report('b')->version);
    }

    public function testAStopWaitingForTransportAdmissionLosesItsPermissionWithQuorum(): void
    {
        $this->topics->hosted('b', new HostedAgentsPicture([$this->running('plain', 1)], null));
        $this->turns(3);
        $this->block('b');
        $admit = null;
        $this->mesh->deferStopAdmission = static function (Closure $send) use (&$admit): void {
            $admit = $send;
        };
        $this->begin('b');
        $this->turns();
        self::assertInstanceOf(Closure::class, $admit);
        $this->mesh->deferStopAdmission = null;
        $this->leadership->quorum = false;
        $admit();
        $this->turns();
        self::assertSame([], $this->mesh->sent);
        self::assertSame('moving', $this->report('b')->remaining[0]->state);
    }

    public function testAStopWaitingForTransportAdmissionRechecksItsDestination(): void
    {
        $this->mesh->capabilities['a'] = ['slots=0'];
        $this->topics->hosted('b', new HostedAgentsPicture([$this->running('plain', 1)], null));
        $this->turns(3);
        $this->block('b');
        $admit = null;
        $this->mesh->deferStopAdmission = static function (Closure $send) use (&$admit): void {
            $admit = $send;
        };
        $this->begin('b');
        $this->turns();
        self::assertInstanceOf(Closure::class, $admit);
        $this->mesh->deferStopAdmission = null;
        $this->block('c');
        $admit();
        $this->turns();
        self::assertSame([], $this->mesh->sent);
        self::assertSame('no_destination', $this->report('b')->remaining[0]->reason);
        self::assertSame('b', $this->leader->registry()->get('plain')->nodeId);
    }

    public function testAnEarlierObstacleIsWithdrawnWhenCanceledDuringTheNextMove(): void
    {
        $this->local('pinned');
        $this->local('plain');
        $this->block();
        $this->begin();
        $this->turns();
        self::assertSame('pinned', $this->report()->remaining[0]->reason);
        $this->leader->stopAgentOnNode('pinned', null, 'a');
        $this->turns();
        self::assertCount(1, $this->starts());
        $this->host('b', $this->starts()[0][1]);
        $report = $this->report();
        self::assertSame(['complete', 2, 1, []], [$report->status, $report->total, $report->moved, $report->remaining]);
        self::assertSame('pinned', $report->withdrawn[0]->agentType);
        self::assertSame('canceled', $report->withdrawn[0]->reason);
    }

    /** @param bool $reported Whether the target had already reported its reservation when the outcome was lost */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testUncertainCleanupOfAFailedHandlerHoldsTheSource(bool $reported): void
    {
        $this->local('plain');
        $this->local('owner');
        $this->block();
        $this->begin();
        $this->turns();
        $failed = $this->starts()[0][1];
        $this->mesh->completeRequest($failed, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed));
        $stop = $this->mesh->sent[array_key_last($this->mesh->sent)][1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        self::assertEquals($failed->placementId, $stop->placementId);
        if ($reported) {
            $this->host('b', $failed, false);
        }
        $stops = static fn (array $sent): bool => $sent[1] instanceof PeerStopAgentDTO;
        $beforeStops = array_column(array_filter($this->mesh->sent, $stops), 1);
        $this->mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Unknown));
        $this->turns();
        self::assertSame(['moving', 'pending'], array_column($this->report()->remaining, 'state'));
        self::assertSame([['plain', null]], $this->executor->revoked);
        self::assertCount(1, $this->starts());
        self::assertSame($beforeStops, array_column(array_filter($this->mesh->sent, $stops), 1));
        $before = $this->report();

        if (!$reported) {
            $this->host('b', $failed, false);
            self::assertEquals($before, $this->report());
        }
        // The same holder's next picture reports that the failed order finished stopping.
        $this->topics->hosted('b', new HostedAgentsPicture([], null));
        $this->turns();
        self::assertSame([['plain', null], ['owner', null]], $this->executor->revoked);
        self::assertCount(2, $this->starts());
        $next = $this->starts()[1][1];
        self::assertSame('owner', $next->agentType);
        $this->host('b', $next);
        $report = $this->report();
        self::assertSame([$before->start, $before->revision, 'partial', 1], [$report->start, $report->revision, $report->status, $report->moved]);
        self::assertSame(['waiting'], array_column($report->remaining, 'reason'));
        self::assertEquals($before->remaining[0]->placementId, $report->remaining[0]->placementId);
    }

    public function testRefusedWorkIsNeverStartedAgainByThePass(): void
    {
        $this->local('plain');
        $this->executor->holdStopped = true;
        $this->block();
        $this->begin();
        $this->turns();
        self::assertSame('moving', $this->report()->remaining[0]->state);
        $this->leader->refusePlacement('plain', null, 'a');
        $this->turns();
        self::assertSame('in_progress', $this->report()->status);
        $this->executor->releaseStopped();
        $this->turns();
        self::assertSame('refused', $this->report()->remaining[0]->reason);
        self::assertSame('partial', $this->report()->status);
        self::assertSame([], $this->starts());
        self::assertSame([['plain', null]], $this->executor->executed);
    }

    public function testAnAcceptedFailureOnTheSecondPickDoesNotProveTwoDeclines(): void
    {
        $first = $this->ordered();
        $this->mesh->completeRequest($first, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader));
        $this->until(fn (): bool => count($this->starts()) === 2);
        $this->failStart($this->starts()[1][1]);
        $this->confirmReturn();
        self::assertSame('partial', $this->report()->status);
        self::assertSame('returned', $this->report()->remaining[0]->reason);
        self::assertCount(1, $this->executor->revoked);
        self::assertCount(2, $this->starts());
    }

    public function testTheAdditionalPassExcludesBothDistinctTargets(): void
    {
        $first = $this->ordered();
        $this->mesh->placementReadings['b'] = NodePlacementReading::Blocked;
        $this->mesh->completeRequest($first, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader));
        $this->until(fn (): bool => count($this->starts()) === 2);
        self::assertSame(['b', 'c'], array_column($this->starts(), 0));
        $this->mesh->placementReadings['b'] = NodePlacementReading::Open;
        $this->mesh->completeRequest($this->starts()[1][1], new PeerRequestOutcome(DeliveryOutcome::Expired));
        $this->confirmReturn();
        self::assertCount(1, $this->executor->revoked);
        self::assertSame('returned', $this->report()->remaining[0]->reason);
        self::assertSame('partial', $this->report()->status);
    }

    public function testALateAddressInvalidatesTheLeadersWriteAndJoinsTheSamePass(): void
    {
        $this->topics->hosted('b', new HostedAgentsPicture([$this->running('pinned', 1)], null));
        $this->turns(3);
        $this->block('b');
        $this->begin('b');
        $this->until(fn (): bool => $this->report('b')->total === 1);
        $state = $this->records['b'];
        $extra = $this->running('busy', 2);
        $state->put('b', 'b-start', 1, $state->version, new NodeDrainEntry('busy', null, $extra->placementId, NodeDrainEntry::PENDING, 'b'));
        $this->topics->hosted('b', new HostedAgentsPicture([$this->running('pinned', 1), $extra], null));
        $this->turns();
        $report = $this->report('b');
        self::assertSame(2, $report->total);
        self::assertSame('pinned', $report->remaining[0]->reason);
        self::assertSame('moving', $report->remaining[1]->state);
        self::assertCount(1, $this->mesh->sent);
        self::assertEquals($extra->placementId, $this->mesh->sent[0][1]->placementId);
    }

    /** The local source keeps its own record through a real loss and rebuild of the placement registry. */
    public function testFormerLeaderRecoversItsLocalMoveOnlyAfterTheWorkerConfirms(): void
    {
        $start = $this->ordered();
        $this->host('b', $start, false);
        $before = $this->report();
        self::assertSame(['moving'], array_column($before->remaining, 'state'));
        $this->leader->onLostLeadership();
        $this->turns(3);
        self::assertEquals($before, $this->report());
        $this->leader->onBecameLeader(1000.1, ++$this->leadership->term);
        $this->turns();
        self::assertEquals($before, $this->report());
        $this->host('b', $start);
        self::assertSame(['complete', 1], [$this->report()->status, $this->report()->moved]);
        self::assertSame([['plain', null]], $this->executor->revoked);
        self::assertCount(1, $this->starts());
    }

    /** A later order on its own cannot prove that the planned stop of the original worker completed. */
    public function testAnIdleDepartureAndAnotherDemandDoNotSettleAMove(): void
    {
        $this->local('plain');
        $this->local('owner');
        $this->block();
        $this->begin();
        $this->until(fn (): bool => ($this->report()->remaining[0]->state ?? null) === 'moving');
        $before = $this->report();
        $this->leadership->quorum = false;
        $this->turns(2);
        $this->leader->noteAgentStopped('plain', null);
        $this->leadership->quorum = true;
        $this->turns();
        self::assertNull($this->leader->registry()->get('plain'));
        self::assertEquals($before, $this->report());
        $this->leader->placeAgentOnNode('plain', null, 'b');
        $other = $this->starts()[0][1];
        $this->host('b', $other);
        self::assertEquals($other->placementId, $this->leader->confirmedWorkerOrder('plain', 'b'));
        self::assertEquals($before, $this->report());
        self::assertCount(1, $this->starts());
        self::assertSame([], $this->executor->revoked);
    }

    /** A delayed failure must not start a cleanup Stop or return on the retired pass. */
    public function testTheOldAssignmentCannotIssueCleanupAfterAQuorumEdge(): void
    {
        $start = $this->ordered();
        $before = $this->report();
        self::assertSame('moving', $before->remaining[0]->state);
        $this->leadership->quorum = false;
        $this->turns(2);
        $this->leadership->quorum = true;
        $this->turns(2);
        $this->mesh->completeRequest($start, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed));
        $this->turns();
        self::assertCount(1, $this->mesh->sent);
        self::assertSame([['plain', null]], $this->executor->executed);
        self::assertEquals($before, $this->report());
    }

    /** The ordinary retry has the address and the old worker has finished its writes. */
    public function testRecoveryLeavesAConfirmedWaitToOrdinaryPlacement(): void
    {
        $start = $this->ordered();
        $this->mesh->capabilities['a'] = ['slots=0'];
        $this->mesh->capabilities['b'] = $this->mesh->capabilities['c'] = ['slots=0'];
        $this->failStart($start);
        $this->until(fn (): bool => $this->leader->registry()->get('plain')?->state === PlacementState::Unplaced);
        self::assertSame('moving', $this->report()->remaining[0]->state);
        $this->leadership->quorum = false;
        $this->turns(2);
        $this->leadership->quorum = true;
        $this->turns();
        $report = $this->report();
        self::assertSame(['partial', 0], [$report->status, $report->moved]);
        self::assertSame(['waiting'], array_column($report->remaining, 'reason'));
        self::assertCount(1, $this->starts());
        self::assertSame([['plain', null]], $this->executor->revoked);
        $this->mesh->capabilities['b'] = ['slots=1'];
        $this->leader->noteNodeOnline('b', 1000.1);
        $this->turns();
        self::assertCount(2, $this->starts());
        $this->host('b', $this->starts()[1][1], false);
        self::assertEquals($report, $this->report());
        $this->host('b', $this->starts()[1][1]);
        self::assertSame(['complete', 1], [$this->report()->status, $this->report()->moved]);
        self::assertCount(2, $this->starts());
        self::assertSame([['plain', null]], $this->executor->revoked);
    }

    /** The last confirmed source order is still the predecessor of the canceled placement. */
    public function testAConfirmedCancellationSettlesTheRecoveredMove(): void
    {
        $start = $this->ordered();
        $this->leader->stopAgentOnNode('plain', null, 'b');
        $this->leadership->quorum = false;
        $this->turns(2);
        $this->leadership->quorum = true;
        $this->turns();
        self::assertSame(['moving'], array_column($this->report()->remaining, 'state'));
        $this->mesh->answerStopRequest($this->mesh->sent[1][1]);
        $this->turns();
        $report = $this->report();
        self::assertSame(['complete', 0, []], [$report->status, $report->moved, $report->remaining]);
        self::assertSame(['canceled'], array_column($report->withdrawn, 'reason'));
        self::assertEquals($start->placementId, $report->withdrawn[0]->placementId);
        self::assertCount(1, $this->starts());
    }

    public function testRecoveryRecordsRefusalAfterTheExactStopCompletes(): void
    {
        $this->local('plain');
        $this->local('owner');
        $old = $this->leader->localPlacementId('plain');
        $this->executor->holdStopped = true;
        $this->block();
        $this->begin();
        $this->turns();
        $before = $this->report();
        self::assertSame(['moving', 'pending'], array_column($before->remaining, 'state'));
        self::assertEquals($old, $before->remaining[0]->placementId);
        self::assertSame([['plain', null]], $this->executor->revoked);

        $this->leadership->quorum = false;
        $this->turns(2);
        $this->leader->refusePlacement('plain', null, 'a');
        $this->leadership->quorum = true;
        $this->turns();
        self::assertEquals($before, $this->report());
        self::assertSame([], $this->starts());

        $this->executor->holdStopped = false;
        $this->executor->releaseStopped();
        $this->turns();
        self::assertCount(1, $this->starts());
        $next = $this->starts()[0][1];
        self::assertSame('owner', $next->agentType);
        $this->host('b', $next);
        $report = $this->report();
        self::assertSame(['partial', 1], [$report->status, $report->moved]);
        self::assertSame(['refused'], array_column($report->remaining, 'reason'));
        self::assertEquals($old, $report->remaining[0]->placementId);
        self::assertNull($this->leader->localPlacementId('plain'));
        self::assertSame([['plain', null], ['owner', null]], $this->executor->executed);
    }

    /** Losing the history of the two declines rules out an extra pass on a guessed destination. */
    public function testTheRecoveredReturnCannotReconstructDeclinedTargets(): void
    {
        $this->ordered();
        $this->declinePair(0, 'b');
        $return = $this->leader->localPlacementId('plain');
        self::assertNotNull($return);
        $this->leader->noteAgentStarted('plain', null, placementId: $return);
        self::assertSame('moving', $this->report()->remaining[0]->state);
        $this->leadership->quorum = false;
        $this->turns(2);
        $this->leadership->quorum = true;
        $this->turns();
        $report = $this->report();
        self::assertSame(['partial', 0], [$report->status, $report->moved]);
        self::assertSame(['returned'], array_column($report->remaining, 'reason'));
        self::assertEquals($return, $report->remaining[0]->placementId);
        $this->leader->noteNodeOnline('c', 1000.1);
        $this->turns();
        self::assertEquals($report, $this->report());
        self::assertSame([['plain', null]], $this->executor->revoked);
        self::assertCount(2, $this->starts());
    }

    /** @param bool $partial Whether the return was recorded before the loss of authority */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testARecoveredReturnWakesOnNewRoomUnderTheSameBlock(bool $partial): void
    {
        $this->mesh->capabilities['c'] = ['slots=1'];
        $this->topics->hosted('c', new HostedAgentsPicture([$this->running('owner', 1)], null));
        $this->turns();
        $this->failStart($this->ordered());
        $this->mesh->placementReadings['b'] = NodePlacementReading::Blocked;
        if ($partial) {
            $this->confirmReturn();
            self::assertSame('partial', $this->report()->status);
        } else {
            $this->until(fn (): bool => $this->leader->localPlacementId('plain') !== null);
            $this->leader->noteAgentStarted('plain', null, placementId: $this->leader->localPlacementId('plain'));
            self::assertSame('moving', $this->report()->remaining[0]->state);
        }
        $this->leadership->quorum = false;
        $this->turns(2);
        $this->leadership->quorum = true;
        $this->turns();
        $returned = $this->report();
        self::assertSame(['partial', 'returned', 0], [$returned->status, $returned->remaining[0]->reason, $returned->moved]);
        $this->begin();
        $this->turns(now: 1010.0);
        self::assertEquals($returned, $this->report());
        self::assertCount(1, $this->executor->revoked);
        if ($partial) {
            $this->mesh->placementReadings['b'] = NodePlacementReading::Open;
            $this->leader->notePlacementOpen('b', 1010.0);
        } else {
            $this->topics->hosted('c', new HostedAgentsPicture([], null));
        }
        $this->turns(now: 1010.0);
        $target = $partial ? 'b' : 'c';
        self::assertSame(['b', $target], array_column($this->starts(), 0));
        self::assertCount(2, $this->executor->revoked);
        $this->host($target, $this->starts()[1][1], now: 1010.0);
        self::assertSame([$returned->start, $returned->revision, 'complete', 1],
            [$this->report()->start, $this->report()->revision, $this->report()->status, $this->report()->moved]);
    }

    /** @param bool $manual Whether to run the placement turn without a bound event loop */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testCapacityCheckChargesSkippedRecordsAndSharesTheTargetLoad(bool $manual): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->local('plain', (string)$i);
        }
        $this->local('pinned');
        $this->mesh->capabilities['b'] = ['slots=70'];
        $this->mesh->placementReadings['b'] = $this->mesh->placementReadings['c'] = NodePlacementReading::Blocked;
        $this->block();
        $this->begin();
        $this->until(fn (): bool => $this->report()->status === NodeDrainReport::PARTIAL);
        $partial = $this->report();
        self::assertSame(['no_destination', 'no_destination', 'no_destination', 'pinned'], array_column($partial->remaining, 'reason'));
        for ($i = 0; $i < 80; ++$i) {
            $this->leader->registry()->put(new PlacementRecord('pinned', "stopped-$i", null, PlacementState::Stopped));
            $this->leader->registry()->put(new PlacementRecord('pinned', "other-$i", 'c', PlacementState::Started));
        }
        for ($i = 0; $i < 70; ++$i) {
            $this->leader->registry()->put(new PlacementRecord('pinned', "reservation-$i", 'b', PlacementState::Placing));
        }
        $loop = $manual ? null : new EventLoop();
        if ($loop !== null) {
            $this->leader->attachEventLoop($loop);
        }
        $turn = $manual ? fn () => $this->turns(1) : $this->leader->dispatchReady(...);
        try {
            $this->executor->profileReads = 0;
            $this->mesh->placementReadings['b'] = NodePlacementReading::Open;
            $this->leader->notePlacementOpen('b', 1000.1);
            $turn();
            self::assertSame(0, $this->executor->profileReads, 'The skipped prefix costs steps too');
            self::assertEquals($partial, $this->report());
            for ($i = 0; $i < 13; ++$i) {
                $turn();
                self::assertSame(0, $this->executor->profileReads);
            }
            for ($i = 0; $i < 12; ++$i) {
                $before = $this->executor->profileReads;
                $turn();
                self::assertLessThanOrEqual(32, $this->executor->profileReads - $before);
            }
            self::assertSame(73, $this->executor->profileReads);
            self::assertEquals($partial, $this->report());
            self::assertFalse($this->leader->hasReadyWork());
            self::assertSame([], $this->starts());

            $this->mesh->placementReadings['b'] = NodePlacementReading::Blocked;
            $turn();
            $this->executor->profileReads = 0;
            $this->mesh->placementReadings['b'] = NodePlacementReading::Open;
            $this->leader->notePlacementOpen('b', 1000.1);
            $turn();
            $this->leader->stopAgentOnNode('pinned', null, 'a');
            $this->leader->registry()->forget('pinned:reservation-0');
            if ($loop !== null) {
                $this->leader->detachEventLoop();
                $this->leader->attachEventLoop($loop);
            }
            $turn();
            $turn();
            self::assertSame(['canceled'], array_column($this->report()->withdrawn, 'reason'));
            self::assertSame(0, $this->executor->profileReads);
            self::assertSame([], $this->starts());
            for ($i = 0; $i < 55 && $this->report()->remaining[0]->reason !== null; ++$i) {
                $before = $this->executor->profileReads;
                $turn();
                self::assertLessThanOrEqual(32, $this->executor->profileReads - $before);
                self::assertSame([], $this->starts());
            }
            self::assertSame('moving', $this->report()->remaining[0]->state);
            for ($i = 0; $i < 25 && $this->starts() === []; ++$i) {
                $before = $this->executor->profileReads;
                $turn();
                self::assertLessThanOrEqual(32, $this->executor->profileReads - $before);
            }
            self::assertSame(['b'], array_column($this->starts(), 0));
            self::assertSame([['pinned', null], ['plain', '0']], $this->executor->revoked);
        } finally {
            $this->leader->detachEventLoop();
            $loop?->close();
        }
    }

    /** @param bool $manual Whether to exercise the manual or native placement loop */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnAddressedDrainOfferDoesNotReadTheRoster(bool $manual): void
    {
        $partial = $this->waitForDestination();
        for ($i = 0; $i < 80; ++$i) {
            $this->addDestination("empty-$i", []);
        }
        $this->mesh->capabilities['b'] = [];
        $this->withDrainTurns($manual, function (Closure $turn) use ($partial): void {
            $this->mesh->placementReadings['b'] = NodePlacementReading::Open;
            $this->leader->notePlacementOpen('b', 1000.1);
            $this->mesh->onlineRowsRead = 0;
            $this->mesh->capabilityReads = [];
            $turn();
            self::assertSame(0, $this->mesh->onlineRowsRead, 'An offer for b costs no roster rows');
            self::assertNotEmpty($this->mesh->capabilityReads);
            self::assertSame(['b'], array_values(array_unique($this->mesh->capabilityReads)));
            self::assertEquals($partial, $this->report());
            self::assertFalse($this->control->hasReadyWork());
            self::assertSame([], $this->executor->revoked);
        });
    }

    /** @param bool $manual Whether to exercise the manual or native placement loop */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testDrainRetryRetainsTheMembershipTailAtTheBudgetBoundary(bool $manual): void
    {
        $partial = $this->waitForDestination();
        for ($i = 0; $i < 24; ++$i) {
            $this->addDestination("offline-$i", null);
        }
        for ($i = 0; $i < 80; ++$i) {
            $this->addDestination("empty-$i", []);
        }
        $this->withDrainTurns($manual, function (Closure $turn) use ($partial): void {
            $turn();
            self::assertSame(['waiting', null], $this->drainStage());
            $this->control->retry('a');
            self::assertSame(['checking', null], $this->drainStage(), 'The due address has not had its turn yet');
            $this->mesh->onlineRowsRead = 0;
            $this->mesh->capabilityReads = [];
            $turn();
            self::assertLessThanOrEqual(
                32, $this->mesh->onlineRowsRead + count($this->mesh->capabilityReads), 'Roster and candidate reads share a turn',
            );
            self::assertCount(26, $this->mesh->capabilityReads, 'The blocked and offline prefix exhausts this portion');
            self::assertSame('offline-23', $this->mesh->capabilityReads[25]);
            self::assertTrue($this->control->hasReadyWork());
            // The inspection judges the other nodes itself, and its reads are not the portion's.
            $portion = [$this->mesh->onlineRowsRead, $this->mesh->capabilityReads];
            self::assertSame(['checking', 'plain'], $this->drainStage());
            [$this->mesh->onlineRowsRead, $this->mesh->capabilityReads] = $portion;
            self::assertEquals($partial, $this->report());

            for ($i = 0; $i < 10 && $this->control->hasReadyWork(); ++$i) {
                $before = count($this->mesh->capabilityReads);
                $turn();
                self::assertLessThanOrEqual(32, count($this->mesh->capabilityReads) - $before);
            }
            self::assertSame(0, $this->mesh->onlineRowsRead);
            self::assertCount(106, $this->mesh->capabilityReads, 'Every remaining member was read once');
            self::assertSame('empty-79', $this->mesh->capabilityReads[105]);
            self::assertFalse($this->control->hasReadyWork());
            self::assertEquals($partial, $this->report());
            self::assertSame([], $this->executor->revoked);

            $this->control->retry('a');
            $turn();
            $this->addDestination('fresh', ['slots=10']);
            $this->leader->noteNodeOnline('fresh', 1000.1);
            $this->topics->hosted('fresh', new HostedAgentsPicture([], null));
            $this->leader->placeAgentOnNode('owner', null, 'fresh');
            for ($i = 0; $i < 4 && $this->starts() === []; ++$i) {
                $turn();
            }
            self::assertCount(1, $this->starts());
            self::assertSame('owner', $this->starts()[0][1]->agentType);
            self::assertEquals($partial, $this->report());
            for ($i = 0; $i < 20 && $this->report()->remaining[0]->reason !== null; ++$i) {
                $turn();
                self::assertSame([], $this->executor->revoked);
            }
            self::assertSame('moving', $this->report()->remaining[0]->state);
            for ($i = 0; $i < 20 && count($this->starts()) === 1; ++$i) {
                $turn();
            }
            self::assertSame(['fresh', 'fresh'], array_column($this->starts(), 0), 'A host added behind the cursor gets its own offer');
            self::assertSame('plain', $this->starts()[1][1]->agentType);
        });
    }

    /**
     * @param bool $manual Whether to exercise the manual or native placement loop
     * @param bool $closes Whether both targets close before the deferred fit decision
     */
    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    #[TestWith([false, true])]
    public function testTheFitDecisionWaitsForBudgetAndTheMoveStillRanksTargets(bool $manual, bool $closes): void
    {
        $partial = $this->waitForDestination();
        for ($i = 0; $i < 23; ++$i) {
            $this->addDestination("offline-$i", null);
        }
        $this->addDestination('first-fit', ['slots=1']);
        $this->addDestination('better-fit', ['slots=50']);
        $this->withDrainTurns($manual, function (Closure $turn) use ($partial, $closes): void {
            $turn();
            $this->control->retry('a');
            $this->mesh->onlineRowsRead = 0;
            $this->mesh->capabilityReads = [];
            $turn();
            self::assertSame('first-fit', $this->mesh->capabilityReads[25]);
            self::assertCount(26, $this->mesh->capabilityReads);
            self::assertEquals($partial, $this->report(), 'Reading the candidate uses the last available step');
            self::assertTrue($this->control->hasReadyWork());

            if ($closes) {
                $this->mesh->placementReadings['first-fit'] = $this->mesh->placementReadings['better-fit'] = NodePlacementReading::Blocked;
                $turn();
                self::assertSame('better-fit', $this->mesh->capabilityReads[26]);
                self::assertCount(27, $this->mesh->capabilityReads);
                self::assertSame(0, $this->mesh->onlineRowsRead);
                self::assertEquals($partial, $this->report());
                self::assertSame([], $this->executor->revoked);
                $turn();
                self::assertCount(27, $this->mesh->capabilityReads);
                self::assertEquals($partial, $this->report());
                self::assertFalse($this->control->hasReadyWork());
                return;
            }
            $turn();
            self::assertCount(26, $this->mesh->capabilityReads, 'The decision resumes at that candidate and ends there');
            self::assertSame(0, $this->mesh->onlineRowsRead);
            self::assertSame('moving', $this->report()->remaining[0]->state);
            self::assertSame([], $this->executor->revoked);
            for ($i = 0; $i < 10 && $this->starts() === []; ++$i) {
                $turn();
            }
            self::assertSame(['better-fit'], array_column($this->starts(), 0));
            self::assertSame([['plain', null]], $this->executor->revoked);
        });
    }

    /**
     * @param bool $manual Whether to exercise the manual or native placement loop
     * @param bool $fallback Whether to measure the selection after a declined assignment
     */
    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    #[TestWith([false, true])]
    public function testBothDrainSelectionsPayForTheRosterInPortions(bool $manual, bool $fallback): void
    {
        $this->local('plain');
        for ($i = 0; $i < 80; ++$i) {
            $this->addDestination("empty-$i", []);
        }
        $this->addDestination('strong', ['slots=100']);
        $this->block();
        $this->begin();

        $this->withDrainTurns($manual, function (Closure $turn, ?EventLoop $loop) use ($fallback): void {
            for ($i = 0; $i < 50; ++$i) {
                if ($fallback ? $this->starts() !== [] : ($this->report()->remaining[0] ?? null)?->state === 'moving') {
                    break;
                }
                $turn();
            }
            self::assertSame('moving', $this->report()->remaining[0]->state);
            $this->mesh->onlineRowsRead = 0;
            $this->mesh->capabilityReads = [];
            $expected = $fallback ? ['strong'] : [];
            self::assertSame($expected, array_column($this->starts(), 0));
            if ($fallback) {
                $this->mesh->completeRequest($this->starts()[0][1], new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
                self::assertSame([], $this->mesh->capabilityReads, 'The reply only queues the second choice');
            }
            $turn();
            self::assertLessThanOrEqual(32, $this->mesh->onlineRowsRead + count($this->mesh->capabilityReads));
            self::assertContains('b', $this->mesh->capabilityReads);
            self::assertNotContains('empty-79', $this->mesh->capabilityReads);
            self::assertSame($expected, array_column($this->starts(), 0));
            self::assertSame($fallback ? [['plain', null]] : [], $this->executor->revoked);
            if ($loop !== null) {
                $this->leader->detachEventLoop();
                $this->leader->attachEventLoop($loop);
            }

            for ($i = 0; $i < 60 && count($this->starts()) === count($expected); ++$i) {
                $before = count($this->mesh->capabilityReads);
                $turn();
                self::assertLessThanOrEqual(32, count($this->mesh->capabilityReads) - $before);
            }
            self::assertSame([...$expected, 'strong'], array_column($this->starts(), 0));
            self::assertSame(0, $this->mesh->onlineRowsRead);
            self::assertSame(1, count(array_keys($this->mesh->capabilityReads, 'b', true)), 'Rebinding keeps the paid prefix');
            self::assertSame([['plain', null]], $this->executor->revoked);
        });
    }

    /**
     * @param bool $manual Whether to exercise the manual or native placement loop
     * @param bool $losesQuorum Whether the issuing authority expires during the walk
     */
    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    #[TestWith([false, true])]
    public function testSelectingAfterMovingRechecksTheWinnerAndTheIssuingAuthority(bool $manual, bool $losesQuorum): void
    {
        $this->local('plain');
        for ($i = 0; $i < 80; ++$i) {
            $this->addDestination("empty-$i", []);
        }
        $this->block();
        $this->begin();

        $this->withDrainTurns($manual, function (Closure $turn) use ($losesQuorum): void {
            for ($i = 0; $i < 25 && ($this->report()->remaining[0] ?? null)?->state !== NodeDrainEntry::MOVING; ++$i) {
                $turn();
            }
            self::assertSame(NodeDrainEntry::MOVING, $this->report()->remaining[0]->state);
            $moving = $this->report();
            $this->mesh->capabilityReads = [];
            $turn();
            self::assertContains('b', $this->mesh->capabilityReads);
            self::assertNotContains('empty-79', $this->mesh->capabilityReads);
            self::assertSame([], $this->executor->revoked);

            if ($losesQuorum) {
                $this->leadership->quorum = false;
            } else {
                $this->block('b');
            }
            for ($i = 0; $i < 40 && $this->starts() === []; ++$i) {
                $turn();
            }
            if ($losesQuorum) {
                self::assertSame([], $this->starts());
                self::assertSame([], $this->executor->revoked);
                self::assertFalse($this->control->hasReadyWork());
                return;
            }
            self::assertSame(['c'], array_column($this->starts(), 0));
            self::assertSame([['plain', null]], $this->executor->revoked);
            self::assertEquals($moving, $this->report(), 'A changed destination leaves the exact source confirmation in force');
        });
    }

    /** @param bool $manual Whether to exercise the manual or native placement loop */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAFallbackWithoutRoomReturnsToTheSourceAfterItsPortionedDiagnosis(bool $manual): void
    {
        $first = $this->ordered();
        for ($i = 0; $i < 80; ++$i) {
            $this->addDestination("empty-$i", []);
            $this->leader->registry()->put(new PlacementRecord('pinned', "held-$i", 'c', PlacementState::Placing));
        }
        $this->block('b');
        $this->block('c');
        $this->mesh->onlineRowsRead = 0;
        $this->mesh->capabilityReads = [];
        $this->executor->profileReads = 0;
        $this->mesh->completeRequest($first, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        self::assertNull($this->leader->localPlacementId('plain'));
        self::assertSame([], $this->mesh->capabilityReads);

        $this->withDrainTurns($manual, function (Closure $turn): void {
            for ($i = 0; $i < 75 && $this->leader->localPlacementId('plain') === null; ++$i) {
                $before = count($this->mesh->capabilityReads) + $this->executor->profileReads;
                $turn();
                self::assertLessThanOrEqual(32, count($this->mesh->capabilityReads) + $this->executor->profileReads - $before);
            }
            $back = $this->leader->localPlacementId('plain');
            self::assertNotNull($back);
            self::assertSame(0, $this->mesh->onlineRowsRead);
            self::assertGreaterThanOrEqual(80, $this->executor->profileReads);
            self::assertSame(['b'], array_column($this->starts(), 0));
            self::assertSame([['plain', null]], $this->executor->revoked);
            $this->leader->noteAgentStarted('plain', null, placementId: $back);
            for ($i = 0; $i < 6; ++$i) {
                $turn();
            }
            self::assertSame('returned', $this->report()->remaining[0]->reason);
            self::assertSame(['b'], array_column($this->starts(), 0));
            self::assertFalse($this->control->hasReadyWork());
        });
    }

    /**
     * @param bool $manual Whether to exercise the manual or native placement loop
     * @param bool $cleanup Whether the second target first owes a Stop
     */
    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    #[TestWith([false, true])]
    public function testASecondDeclineQueuesTheExactReturn(bool $manual, bool $cleanup): void
    {
        $first = $this->ordered();
        $this->mesh->completeRequest($first, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        $this->until(fn (): bool => count($this->starts()) === 2);
        for ($i = 0; $i < 80; ++$i) {
            $this->leader->registry()->put(new PlacementRecord('singleton', "held-$i", 'a', PlacementState::Placing));
        }
        $this->executor->profileReads = 0;
        $this->mesh->capabilityReads = [];
        $second = $this->starts()[1][1];
        if ($cleanup) {
            $this->mesh->completeRequest($second, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed));
            $stop = array_last($this->mesh->sent)[1];
            self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
            self::assertEquals($second->placementId, $stop->placementId);
            self::assertNull($this->leader->localPlacementId('plain'));
            $this->mesh->answerStopRequest($stop);
        } else {
            $this->mesh->completeRequest($second, new PeerRequestOutcome(DeliveryOutcome::Expired));
        }
        self::assertSame(0, $this->executor->profileReads, 'The reply only queues the narrow return');
        self::assertSame([], $this->mesh->capabilityReads);
        self::assertNull($this->leader->localPlacementId('plain'));

        $this->withDrainTurns($manual, function (Closure $turn) use ($cleanup): void {
            for ($i = 0; $i < 30 && $this->leader->localPlacementId('plain') === null; ++$i) {
                $before = $this->executor->profileReads;
                $turn();
                self::assertLessThanOrEqual(32, $this->executor->profileReads - $before);
            }
            $restored = $this->leader->localPlacementId('plain');
            self::assertNotNull($restored);
            self::assertSame(['b', 'b'], array_column($this->starts(), 0));
            self::assertSame([['plain', null]], $this->executor->revoked);
            $this->leader->noteAgentStarted('plain', null, placementId: $restored);
            for ($i = 0; $i < 30 && count($this->starts()) === 2; ++$i) {
                $turn();
            }
            self::assertSame($cleanup ? ['b', 'b'] : ['b', 'b', 'c'], array_column($this->starts(), 0));
            self::assertSame($cleanup ? [['plain', null]] : [['plain', null], ['plain', null]], $this->executor->revoked);
            if ($cleanup) {
                self::assertSame('returned', $this->report()->remaining[0]->reason);
            }
        });
    }

    /** @param bool $manual Whether to exercise the manual or native placement loop */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAReservationOvertakesThePortionedFirstFit(bool $manual): void
    {
        $partial = $this->waitForDestination();
        for ($i = 0; $i < 23; ++$i) {
            $this->addDestination("offline-$i", null);
        }
        $this->addDestination('fresh', ['slots=1']);
        $this->withDrainTurns($manual, function (Closure $turn) use ($partial): void {
            $turn();
            $this->control->retry('a');
            $this->mesh->capabilityReads = [];
            $turn();
            self::assertSame('fresh', $this->mesh->capabilityReads[25]);
            self::assertEquals($partial, $this->report());
            $this->leader->registry()->put(new PlacementRecord('owner', null, 'fresh', PlacementState::Placing));
            for ($i = 0; $i < 5; ++$i) {
                $turn();
                self::assertEquals($partial, $this->report());
            }
            self::assertSame([], $this->executor->revoked);
            $this->leader->registry()->forget('owner');
            for ($i = 0; $i < 20 && $this->starts() === []; ++$i) {
                $turn();
            }
            self::assertSame(['fresh'], array_column($this->starts(), 0));
            self::assertSame([['plain', null]], $this->executor->revoked);
        });
    }

    /**
     * @param bool $manual Whether to exercise the manual or native placement loop
     * @param bool $fills Whether the first target fills while the holder picture is unavailable
     */
    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    #[TestWith([false, true])]
    public function testTheHeldFirstPlaceResumesWithTheExactFitOrItsPortionedReplacement(bool $manual, bool $fills): void
    {
        $this->mesh->capabilities['a'] = ['slots=0'];
        $this->mesh->capabilities['c'] = ['slots=1'];
        $this->addDestination('fresh', ['slots=1']);
        $this->topics->hosted('fresh', new HostedAgentsPicture([], null));
        $this->topics->hosted('b', new HostedAgentsPicture([$this->running('plain', 1)], null));
        $this->turns();
        $this->block('b');
        $this->begin('b');
        $this->turns();
        $stop = $this->mesh->sent[0][1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        $this->leader->observeHostedAgents($this->topics->session('c'), null, null);
        $this->mesh->answerStopRequest($stop);
        $this->topics->hosted('b', new HostedAgentsPicture([], null));
        $this->turns();
        self::assertSame([], $this->starts(), 'The address waits for the former holders');

        for ($i = 0; $i < 80; ++$i) {
            $this->leader->registry()->put(new PlacementRecord('pinned', "held-$i", 'fresh', PlacementState::Placing));
        }
        $this->mesh->capabilities['fresh'] = ['slots=100'];
        if ($fills) {
            $this->topics->hosted('c', new HostedAgentsPicture([$this->running('owner', 1)], null));
        } else {
            $this->topics->hosted('c', new HostedAgentsPicture([], null));
        }
        $this->withDrainTurns($manual, function (Closure $turn) use ($fills): void {
            $this->executor->profileReads = 0;
            for ($i = 0; $i < 45 && $this->starts() === []; ++$i) {
                $before = $this->executor->profileReads;
                $turn();
                self::assertLessThanOrEqual(32, $this->executor->profileReads - $before);
            }
            self::assertSame([$fills ? 'fresh' : 'c'], array_column($this->starts(), 0));
            if (!$fills) {
                self::assertSame(0, $this->executor->profileReads, 'The wake reuses the already paid first fit');
            }
            self::assertSame([], $this->executor->revoked);
            $start = $this->starts()[0];
            $order = $start[1];
            $entry = new PeerPlacedAgentEntry('plain', null, $order->placementId, PlacementState::Started, workerStarted: true);
            $this->topics->change($start[0], new HostedAgentsChange($entry));
            for ($i = 0; $i < 8; ++$i) {
                $turn();
            }
            self::assertSame(1, $this->report('b')->moved);
        });
    }

    /** @param bool $manual Whether to exercise the manual or native placement loop */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testSleepingPlaceDoesNotKeepUnrelatedHolderHistory(bool $manual): void
    {
        $this->mesh->capabilities['a'] = ['slots=0'];
        $this->mesh->capabilities['b'] = ['slots=1'];
        $this->addDestination('former', []);
        $this->addDestination('quiet', []);
        $this->addDestination('quiet-other', []);
        $this->topics->hosted('former', new HostedAgentsPicture([], null));
        $this->topics->hosted('quiet', new HostedAgentsPicture([], null));
        $this->topics->hosted('quiet-other', new HostedAgentsPicture([], null));
        $this->topics->hosted('c', new HostedAgentsPicture([$this->running('plain', 1)], null));
        $this->turns();
        $this->block('c');
        $this->begin('c');
        $this->until(fn (): bool => $this->mesh->sent !== []);
        $stop = $this->mesh->sent[0][1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        $this->leader->observeHostedAgents($this->topics->session('former'), null, null);
        $this->mesh->answerStopRequest($stop);
        $this->topics->hosted('c', new HostedAgentsPicture([], null));

        $basis = new ReflectionProperty($this->leader, 'hostedPlacement')->getValue($this->leader);
        $journal = new ReflectionProperty($basis, 'holderJournal');
        $proofs = new ReflectionProperty($basis, 'drainProofs');
        $this->withDrainTurns($manual, function (Closure $turn) use ($basis, $journal, $proofs): void {
            for ($i = 0; $i < 10; ++$i) {
                $turn();
            }
            $this->topics->hosted('former', new HostedAgentsPicture([$this->running('plain', 1)], null));
            for ($i = 0; $i < 10; ++$i) {
                $turn();
            }
            $proof = $proofs->getValue($basis)['plain']['assignment']->get();
            self::assertSame('former', $proof->blocked);
            self::assertNotNull($basis->entry('plain', 'former'));
            self::assertSame([], $basis->drainAdmissions);
            self::assertTrue($basis->isWaiting('plain'));
            self::assertTrue($proof->isParked());
            self::assertSame([], $this->starts());
            for ($i = 0; $i < 192; ++$i) {
                $this->topics->hosted($i % 2 === 0 ? 'quiet' : 'quiet-other', new HostedAgentsPicture([], null));
                self::assertNull($journal->getValue($basis)->tail);
                $turn();
                self::assertSame([], $basis->drainAdmissions);
            }
            self::assertSame($proof, $proofs->getValue($basis)['plain']['assignment']->get());
            self::assertSame('former', $proof->blocked);
            self::assertSame([], $this->starts());
            // A fresh picture wakes the exact address even when it still carries the old order.
            $this->topics->hosted('former', new HostedAgentsPicture([$this->running('plain', 1)], null));
            for ($i = 0; $i < 6; ++$i) {
                $turn();
            }
            self::assertSame('former', $proof->blocked);
            self::assertSame([], $this->starts());
            $this->topics->hosted('former', new HostedAgentsPicture([], null));
            for ($i = 0; $i < 8; ++$i) {
                $turn();
            }
            self::assertSame(['b'], array_column($this->starts(), 0));
            $order = $this->starts()[0][1]->placementId;
            $this->topics->change('b', new HostedAgentsChange(
                new PeerPlacedAgentEntry('plain', null, $order, PlacementState::Started, workerStarted: true),
            ));
            for ($i = 0; $i < 8; ++$i) {
                $turn();
            }
            self::assertSame(1, $this->report('c')->moved);
            self::assertCount(1, $this->starts());
        });
    }

    /** @param bool $manual Whether to exercise the manual or native placement loop */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testParkedDrainPlaceAndAnotherHolderProofCanFinishIndependently(bool $manual): void
    {
        $this->mesh->capabilities['c'] = ['slots=0'];
        for ($i = 0; $i < 70; ++$i) {
            $this->addDestination("former-$i", []);
            $this->topics->hosted("former-$i", new HostedAgentsPicture([], null));
        }
        $this->local('plain');
        $old = $this->leader->confirmedWorkerOrder('plain', 'a');
        self::assertNotNull($old);
        $this->block();
        $this->mesh->holdRtWritesAnswered = true;
        $basis = new ReflectionProperty($this->leader, 'hostedPlacement')->getValue($this->leader);
        $proofs = new ReflectionProperty($basis, 'drainProofs');
        $cleanup = new ReflectionProperty($this->leader, 'peerCleanup')->getValue($this->leader);
        $this->withDrainTurns($manual, function (Closure $turn) use ($old, $basis, $proofs, $cleanup): void {
            $this->begin();
            for ($i = 0; $i < 96 && $this->executor->revoked === []; ++$i) {
                $turn();
            }
            self::assertSame([['plain', null]], $this->executor->revoked);
            self::assertSame([], $this->starts());
            self::assertNull($proofs->getValue($basis)['plain']['assignment'] ?? null);
            $this->mesh->holdRtWritesAnswered = false;
            $this->mesh->releaseRtWritesAnswered();
            $proof = null;
            for ($i = 0; $i < 12 && $proof === null; ++$i) {
                $turn();
                $proof = ($proofs->getValue($basis)['plain']['assignment'] ?? null)?->get();
            }
            self::assertNotNull($proof);
            self::assertFalse($proof->isParked());
            self::assertFalse($proof->isClear());
            $former = new HostedAgentsPicture([
                new PeerPlacedAgentEntry('plain', null, $old, PlacementState::Started, workerStarted: true),
            ], null);
            for ($i = 0; $i < PeerCleanup::STEPS_PER_TURN; ++$i) {
                $this->topics->hosted($i % 2 === 0 ? 'former-1' : 'former-2', new HostedAgentsPicture([], null));
            }
            $this->topics->hosted('former-0', $former);
            $continuing = $basis->beginDrainProof('pinned', false);
            for ($i = 0; $i < 4 && !$proof->isParked(); ++$i) {
                $turn();
            }
            self::assertTrue($proof->isParked());
            self::assertSame('former-0', $proof->blocked);
            self::assertTrue($cleanup->hasPending());
            // The native pass can apply more staged facts before the first proof parks.
            for ($i = 0; $i < 96 && !$continuing->isClear(); ++$i) {
                $continuing->nextHost();
            }
            self::assertTrue($continuing->isClear());

            $published = [];
            for ($portion = 0; $portion < 2; ++$portion) {
                for ($i = 0; $i < PeerCleanup::STEPS_PER_TURN; ++$i) {
                    $published[] = $i % 2 === 0 ? 'former-3' : 'former-4';
                    $this->topics->hosted($published[array_key_last($published)], new HostedAgentsPicture([], null));
                }
                $cleanup->advance();
            }
            self::assertFalse($cleanup->hasPending());
            foreach ($published as $node) {
                self::assertSame($node, $continuing->nextHost());
            }
            unset($continuing);
            self::assertSame([], $this->starts());

            $this->topics->hosted('former-0', $former);
            for ($i = 0; $i < 8; ++$i) {
                $turn();
            }
            self::assertSame('former-0', $proof->blocked);
            self::assertSame([], $this->starts());
            self::assertSame(0, $this->report()->moved);
            $this->topics->hosted('former-0', new HostedAgentsPicture([], null));
            for ($i = 0; $i < 16 && $this->starts() === []; ++$i) {
                $turn();
            }
            self::assertSame(['b'], array_column($this->starts(), 0));
            self::assertSame(0, $this->report()->moved);

            $receipt = null;
            $this->onWrite = static function (PeerNodeDrainDTO $request, Closure $answer) use (&$receipt): void {
                if ($request->entry?->state === NodeDrainEntry::MOVED) {
                    self::assertNull($receipt);
                    $receipt = $answer;
                } else {
                    $answer();
                }
            };
            $place = $this->starts()[0][1];
            $this->topics->change('b', new HostedAgentsChange(
                new PeerPlacedAgentEntry('plain', null, $place->placementId, PlacementState::Started, workerStarted: true),
            ));
            for ($i = 0; $i < 8; ++$i) {
                $turn();
            }
            self::assertNotNull($receipt);
            self::assertSame([NodeDrainReport::IN_PROGRESS, 1], [$this->report()->status, $this->report()->moved]);
            $receipt();
            for ($i = 0; $i < 8; ++$i) {
                $turn();
            }
            self::assertSame(['complete', 1], [$this->report()->status, $this->report()->moved]);
            self::assertCount(1, $this->starts());
            self::assertSame([['plain', null]], $this->executor->revoked);
        });
    }

    /**
     * @param bool $manual Whether to drive the tick or the native ready pass
     * @param bool $deferred Whether to hold the transport before it numbers Place
     * @param bool $local Whether the destination is this leader
     */
    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    #[TestWith([false, true])]
    #[TestWith([true, false, true])]
    #[TestWith([false, false, true])]
    public function testFirstDrainPlacePaysForFormerHostsAcrossTurns(bool $manual, bool $deferred, bool $local = false): void
    {
        $target = $local ? 'a' : 'c';
        $this->mesh->capabilities[$local ? 'c' : 'a'] = ['slots=0'];
        $this->topics->hosted('b', new HostedAgentsPicture([$this->running('plain', 1)], null));
        for ($i = 0; $i < 70; ++$i) {
            $node = "former-$i";
            $this->addDestination($node, []);
            $this->topics->hosted($node, new HostedAgentsPicture([], null));
        }
        $this->turns(6);
        $this->block('b');
        $this->begin('b');
        $this->until(fn (): bool => $this->mesh->sent !== []);
        $stop = $this->mesh->sent[0][1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        $this->mesh->holdPlaceAdmission = $deferred;
        $this->withDrainTurns($manual, function (Closure $turn) use ($deferred, $stop, $target, $local): void {
            $this->mesh->answerStopRequest($stop);
            self::assertNull($this->leader->registry()->get('plain')?->nodeId);
            $turn();
            self::assertSame([], $this->starts(), 'One portion cannot exclude seventy former hosts');
            self::assertSame([], $this->executor->executed);
            if ($deferred) {
                for ($i = 0; $i < 12 && $this->leader->registry()->get('plain')?->nodeId !== $target; ++$i) {
                    $turn();
                }
                self::assertSame($target, $this->leader->registry()->get('plain')?->nodeId);
            }
            $extra = $this->running('plain', 2);
            $this->topics->change('former-0', new HostedAgentsChange($extra));
            $this->mesh->releasePlaceAdmissions();
            for ($i = 0; $i < 8; ++$i) {
                $turn();
            }
            self::assertSame([], $this->starts());
            self::assertSame([], $this->executor->executed);
            $this->topics->hosted('former-0', new HostedAgentsPicture([], null));
            for ($i = 0; $i < 16 && $this->starts() === [] && $this->executor->executed === []; ++$i) {
                $turn();
            }
            if ($local) {
                self::assertSame([['plain', null]], $this->executor->executed);
                self::assertSame([], $this->starts());
                $this->leader->noteAgentStarted('plain', null, placementId: $this->leader->localPlacementId('plain'));
            } else {
                self::assertSame([$target], array_column($this->starts(), 0));
                $order = $this->starts()[0][1]->placementId;
                $this->topics->change($target,
                    new HostedAgentsChange(new PeerPlacedAgentEntry('plain', null, $order, PlacementState::Started, workerStarted: true)));
            }
            for ($i = 0; $i < 8; ++$i) {
                $turn();
            }
            self::assertSame(1, $this->report('b')->moved);
        });
    }

    /** @param bool $manual Whether to exercise the manual or native placement loop */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testCompletedCleanupsLeaveAPortionedCheckBeforeTheSourceStop(bool $manual): void
    {
        $this->local('plain');
        $this->local('pinned');
        $old = new PeerPlacedAgentEntry('plain', null, new PlacementId('a', self::TERM - 1, 1),
            PlacementState::Started, workerStarted: true);
        for ($i = 0; $i < 70; ++$i) {
            $node = "cleanup-$i";
            $this->addDestination($node, []);
            $this->topics->hosted($node, new HostedAgentsPicture([$old], null));
            $this->turns(1);
            Hilos::$cluster->registry()->markOffline($node, 1000.1);
            $this->leader->noteNodeOffline($node, 1000.1);
            $this->turns(1);
        }
        self::assertCount(70, $this->mesh->sent);
        $this->turns(10, 1020.0);
        self::assertNotNull($this->leader->confirmedWorkerOrder('plain', 'a'));
        $this->block();
        $this->mesh->holdRtWritesAnswered = true;
        $this->withDrainTurns($manual, function (Closure $turn): void {
            $this->begin();
            $turn();
            $turn();
            $turn();
            self::assertSame([], $this->executor->revoked);
            self::assertNotContains('moving', array_column($this->report()->remaining, 'state'));
            for ($i = 0; $i < 45 && $this->executor->revoked === []; ++$i) {
                $turn();
            }
            self::assertSame([['plain', null]], $this->executor->revoked);
            self::assertSame([], $this->starts(), 'The local Stop must still wait for the RT write answers');
            $this->mesh->releaseRtWritesAnswered();
            for ($i = 0; $i < 16 && $this->starts() === []; ++$i) {
                $turn();
            }
            self::assertSame(['b'], array_column($this->starts(), 0));
            $this->host('b', $this->starts()[0][1]);
            self::assertSame(1, $this->report()->moved);
            self::assertSame(['pinned'], array_column($this->report()->remaining, 'reason'));
            self::assertSame([['plain', null]], $this->executor->revoked);
        });
    }

    /** @param bool $manual Whether to exercise the manual or native placement loop */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnOrdinaryWorkerFactPassesDeferredDrainCleanups(bool $manual): void
    {
        for ($i = 0; $i < 32; ++$i) {
            $this->local('pinned', (string)$i);
        }
        $this->block();
        $this->begin();
        $this->turns(32);
        $basis = new ReflectionProperty($this->leader, 'hostedPlacement')->getValue($this->leader);
        $stops = [];
        $delivered = [];
        for ($i = 0; $i < 32; ++$i) {
            $id = "pinned:$i";
            self::assertNotNull($this->control->cleanupEntry($this->leader->registry()->get($id)));
            for ($j = 0; $j < 40; ++$j) {
                $node = "cleanup-$j";
                $order = new PeerStopAgentDTO('pinned', (string)$i, self::TERM, str_repeat('a', 32), new PlacementId('a', self::TERM - 1, 1));
                $stops[$id][$node] = new HostedCleanupStop($order);
                $basis->noteCleanupStop($id, $node, true);
            }
            $basis->queueReadyAddress($id);
            $basis->wait($id, [], static function () use (&$delivered, $id): void {
                $delivered[] = $id;
            });
        }
        new ReflectionProperty($this->leader, 'cleanupStops')->setValue($this->leader, $stops);
        $this->topics->change('b', new HostedAgentsChange($this->running('plain', 100)));
        $this->withDrainTurns($manual, function (Closure $turn, ?EventLoop $loop) use ($basis, &$delivered): void {
            $turn();
            self::assertCount(32, $basis->drainReadyCleanups);
            self::assertSame([], $delivered);
            $ticket = $basis->ready['pinned:31'];
            $basis->wake('pinned:31');
            self::assertSame($ticket, $basis->ready['pinned:31']);
            $turn();
            self::assertNotNull($this->leader->confirmedWorkerOrder('plain', 'b'));
            self::assertNotEmpty($basis->drainReadyCleanups);
            self::assertTrue($basis->viewAwaitsSnapshots());
            self::assertSame([], $delivered);
            if ($loop !== null) {
                $this->leader->detachEventLoop();
                $this->leader->attachEventLoop($loop);
            }
            for ($i = 0; $i < 96 && $delivered === []; ++$i) {
                $turn();
            }
            self::assertNotEmpty($delivered, 'A drain fact is delivered after its cleanup cursor reaches EOF');
            self::assertNotEmpty($basis->drainReadyCleanups);
            Hilos::$cluster->registerLocalPlacementMode(new NodePlacementModeState(NodePlacementMode::Open, 2));
            for ($i = 0; $i < 8; ++$i) {
                $turn();
            }
            sort($delivered);
            $expected = array_map(static fn (int $index): string => "pinned:$index", range(0, 31));
            sort($expected);
            self::assertSame($expected, $delivered);
            self::assertSame([], $basis->drainReadyCleanups);
            self::assertSame([], $basis->ready);
            self::assertFalse($basis->viewAwaitsSnapshots());
        });
    }

    public function testRetiringDrainDisposesOfItsRemovedInventoryInPortionsAfterRebind(): void
    {
        $entries = [];
        for ($i = 0; $i < 160; ++$i) {
            $entries[] = new PeerPlacedAgentEntry('pinned', (string)$i, new PlacementId('a', self::TERM, $i + 1),
                PlacementState::Started, workerStarted: true);
        }
        $this->topics->hosted('b', new HostedAgentsPicture($entries, null));
        $this->turns(20);
        $this->block('b');
        $this->begin('b');
        $passes = new ReflectionProperty($this->control, 'passes');
        $this->until(fn (): bool => ($passes->getValue($this->control)['b']->inventory ?? null)?->current() !== null);
        $registry = $this->leader->registry();
        $first = $passes->getValue($this->control)['b']->inventory->current()->agentIndex;
        $index = new ReflectionProperty($registry, 'addresses')->getValue($registry);
        $positions = array_map(WeakReference::create(...), new ReflectionProperty($index, 'positions')->getValue($index));
        $tail = array_slice($positions, (int)$first, preserve_keys: true);
        self::assertGreaterThan(PeerCleanup::STEPS_PER_TURN, count($tail));
        foreach (array_keys($tail) as $id) {
            $registry->forget($id);
        }
        $live = static fn (): int => count(array_filter($tail, static fn (WeakReference $ref): bool => $ref->get() !== null));
        self::assertSame(count($tail), $live());
        $loop = new EventLoop();
        $this->leader->attachEventLoop($loop);
        try {
            $this->control->retire();
            self::assertSame([], $passes->getValue($this->control));
            self::assertSame(count($tail), $live());
        } finally {
            $this->leader->detachEventLoop();
            $loop->close();
        }
        $cleanup = new ReflectionProperty($this->leader, 'peerCleanup')->getValue($this->leader);
        $cleanup->advance();
        self::assertSame(count($tail) - PeerCleanup::STEPS_PER_TURN, $live());
        $cleanup->advance();
        $cleanup->advance();
        self::assertSame(0, $live());
    }

    /** @param bool $manual Whether to exercise the manual or native placement loop */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnExcludedHostCannotRestartEitherDrainRanking(bool $manual): void
    {
        $this->ordered();
        $this->declinePair(0, 'b');
        for ($i = 0; $i < 80; ++$i) {
            $this->addDestination("empty-$i", []);
        }
        $this->addDestination('fresh', ['slots=10']);
        $this->withDrainTurns($manual, function (Closure $turn): void {
            $returned = $this->leader->localPlacementId('plain');
            $this->leader->noteAgentStarted('plain', null, placementId: $returned);
            for ($i = 0; $i < 25; ++$i) {
                $entry = $this->report()->remaining[0];
                if ($entry->state === NodeDrainEntry::MOVING && $returned->equals($entry->placementId)) {
                    break;
                }
                $turn();
            }
            self::assertSame(NodeDrainEntry::MOVING, $this->report()->remaining[0]->state);
            self::assertEquals($returned, $this->report()->remaining[0]->placementId);
            $this->mesh->capabilityReads = [];
            $turn();
            self::assertContains('c', $this->mesh->capabilityReads);
            self::assertNotContains('empty-79', $this->mesh->capabilityReads);
            $this->block('c');

            $churn = function (int $starts) use ($turn): void {
                for ($i = 0; $i < 45 && count($this->starts()) === $starts; ++$i) {
                    $this->leader->registry()->put(new PlacementRecord('owner', (string)$i, 'b', PlacementState::Placing));
                    Hilos::$cluster->registry()->mergeMembership(NodeIdentity::of('fresh', "name-$i", NodeRole::Slave, ['slots=10.0']), 2.0);
                    $before = count($this->mesh->capabilityReads);
                    $turn();
                    self::assertLessThanOrEqual(32, count($this->mesh->capabilityReads) - $before);
                    $this->leader->registry()->forget("owner:$i");
                }
            };
            $churn(2);
            self::assertSame(['b', 'b', 'fresh'], array_column($this->starts(), 0));
            self::assertSame(1, count(array_keys($this->mesh->capabilityReads, 'empty-0', true)));

            $this->mesh->placementReadings['c'] = NodePlacementReading::Open;
            $this->mesh->capabilities['c'] = ['slots=30'];
            $members = Hilos::$cluster->registry();
            $members->mergeMembership(NodeIdentity::of('c', 'c', NodeRole::Slave, ['slots=30']), 2.0);
            $members->notePlacementMode('c', NodePlacementMode::Open, 2, 2.0);
            $this->mesh->capabilityReads = [];
            $this->mesh->completeRequest($this->starts()[2][1], new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            self::assertSame([], $this->mesh->capabilityReads);
            $turn();
            self::assertContains('c', $this->mesh->capabilityReads);
            self::assertNotContains('empty-79', $this->mesh->capabilityReads);
            for ($i = 0; $i < 30; ++$i) {
                $this->leader->registry()->put(new PlacementRecord('busy', (string)$i, 'c', PlacementState::Placing));
            }
            $churn(3);
            self::assertSame(['b', 'b', 'fresh', 'fresh'], array_column($this->starts(), 0));
            self::assertSame(1, count(array_keys($this->mesh->capabilityReads, 'empty-0', true)));
            self::assertSame([['plain', null], ['plain', null]], $this->executor->revoked);
        });
    }

    public function testAnOfferCanLoseRoomBetweenTwoSubscribers(): void
    {
        $this->local('plain');
        $this->local('owner');
        $plain = new NodeDrainEntry('plain', null, $this->leader->localPlacementId('plain'), NodeDrainEntry::PENDING, 'a');
        $owner = new NodeDrainEntry('owner', null, $this->leader->localPlacementId('owner'), NodeDrainEntry::PENDING, 'a');
        $this->mesh->capabilities['b'] = ['slots=1'];
        $offer = $this->leader->drainDestinationOffer('b');
        iterator_count($offer);
        self::assertTrue($this->leader->acceptsDrainOffer($plain, ...$offer->getReturn()));

        $this->leader->placeAgentOnNode('busy', null, 'b');
        self::assertSame(['b'], array_column($this->starts(), 0));
        self::assertFalse($this->leader->acceptsDrainOffer($owner, ...$offer->getReturn()));
        $this->leader->registry()->forget('busy');
        $fresh = $this->leader->drainDestinationOffer('b');
        iterator_count($fresh);
        self::assertTrue($this->leader->acceptsDrainOffer($owner, ...$fresh->getReturn()));
    }

    public function testAProvisionalFirstPlaceRechecksBeforeTakingAPeerPosition(): void
    {
        $this->local('plain');
        $this->mesh->capabilities['b'] = ['slots=1'];
        $this->mesh->capabilities['c'] = ['slots=1'];
        $this->mesh->holdPlaceAdmission = true;
        $this->block();
        $this->begin();
        $this->turns();
        $order = $this->leader->registry()->get('plain');
        self::assertSame(['b', PlacementState::Placing], [$order?->nodeId, $order?->state]);
        self::assertSame([], $this->starts());
        self::assertSame([['plain', null]], $this->executor->revoked);

        $this->leader->registry()->put(new PlacementRecord('owner', null, 'b', PlacementState::Placing));
        $this->mesh->releasePlaceAdmissions();
        self::assertSame([], $this->starts(), 'A competing reservation arrived before the request was positioned');
        $this->turns();
        self::assertSame(['c'], array_column($this->starts(), 0));
        self::assertTrue($order->placementId->precedes($this->starts()[0][1]->placementId));
        $this->host('c', $this->starts()[0][1]);
        self::assertSame(1, $this->report()->moved);
        self::assertSame([['plain', null]], $this->executor->revoked);
    }

    public function testAProjectPolicyCanDeclineAPrecheckedReturnAndLeaveItAsleep(): void
    {
        $policy = new class implements PlacementPolicy {
            public bool $declines = false;

            /** @var list<array<string, bool>> Whether each offered candidate fit under the common gate */
            public array $offers = [];

            /**
             * @param list<string> $requiredTags Required tags of the placed agent
             * @param ResourceProfile $cost Its resource cost
             * @param array<string, PlacementCandidate> $candidates Whole candidate map
             * @return ?string Best fit before the project declines
             */
            public function selectNode(array $requiredTags, ResourceProfile $cost, array $candidates): ?string
            {
                if (!$this->declines) {
                    return new BestFitPlacementPolicy()->selectNode($requiredTags, $cost, $candidates);
                }
                $this->offers[] = array_map(
                    static fn (PlacementCandidate $candidate): bool => $candidate->accepts($requiredTags, $cost), $candidates,
                );
                return null;
            }
        };
        $this->tearDownDrain();
        $this->setUpDrain($policy);
        $this->addDestination('empty', []);
        $this->ordered();
        $this->declinePair(0, 'b');
        $policy->declines = true;
        $this->confirmReturn();
        $report = $this->report();
        self::assertSame(['partial', 'returned'], [$report->status, $report->remaining[0]->reason]);
        self::assertSame([['c' => true, 'empty' => false]], $policy->offers, 'The project sees the full map after the tried host is excluded');
        self::assertFalse($this->control->hasReadyWork());
        self::assertSame([['plain', null]], $this->executor->revoked);

        $this->mesh->placementReadings['c'] = NodePlacementReading::Blocked;
        $this->turns();
        $this->mesh->placementReadings['c'] = NodePlacementReading::Open;
        $this->leader->notePlacementOpen('c', 1000.1);
        $this->turns();
        self::assertSame([['c' => true, 'empty' => false], ['c' => true, 'empty' => false]], $policy->offers);
        self::assertEquals($report, $this->report());
        self::assertSame(['b', 'b'], array_column($this->starts(), 0));
        self::assertSame([['plain', null]], $this->executor->revoked);
        self::assertFalse($this->control->hasReadyWork());
    }

    public function testInspectionNamesTheShortageOfEveryOtherNodeForAnAddressWithoutADestination(): void
    {
        $partial = $this->fillDestinations();

        $inspection = Hilos::$cluster->inspect();
        $full = static fn (string $node): array => [
            'nodeId' => $node, 'reasonCode' => 'insufficient_capacity', 'missingCapabilities' => [],
            'shortfalls' => (object)['slots' => ['cost' => 1.0, 'free' => 0.0]],
        ];
        self::assertEquals([
            'term' => self::TERM, 'scanning' => false, 'passes' => [[
                'nodeId' => 'a', 'start' => 'a-start', 'revision' => 1, 'version' => $partial->version,
                'stage' => 'waiting', 'agentId' => null, 'held' => [],
                'noDestination' => [['agentId' => 'plain', 'refusals' => [$full('b'), $full('c')]]],
            ]],
        ], $inspection['drainPasses']);
        self::assertSame($partial->toArray(), $inspection['drain']);
        self::assertSame(['singleton'], $inspection['drain']['leaderDuties'], 'This source leads');
        self::assertSame(['c'], array_column($this->leader->drainDestinationRefusals($partial->remaining[0], ['b' => true]), 'nodeId'));

        $this->mesh->capabilities['b'] = ['slots=2'];
        self::assertSame([['agentId' => 'plain', 'refusals' => []]], $this->drainRow()['noDestination'], 'Room is judged at the answer');
        $this->leadership->quorum = false;
        $inspection = Hilos::$cluster->inspect();
        self::assertNull($inspection['drainPasses'], 'A leader without a majority leads no drains');
        self::assertSame($partial->toArray(), $inspection['drain']);
        $this->turns(1);
        $this->leadership->quorum = true;
        $this->turns();
        $row = $this->drainRow();
        self::assertSame(['waiting', $partial->version], [$row['stage'], $row['version']], 'A partial record is read, not collected');
    }

    /** The same drain, taken two steps at a time, goes the same way whether or not it is inspected at every step. */
    public function testRepeatedInspectionAgreesWithItselfAndLeavesTheDrainAndTheLastRefusalAlone(): void
    {
        $run = function (bool $inspected): array {
            $this->local('pinned');
            $this->local('plain');
            $this->local('owner');
            $this->mesh->capabilities['c'] = [];
            $this->mesh->capabilities['b'] = ['slots=1'];
            $this->block();
            $this->leader->placeAgentOnBestNode('busy', null);
            $this->leader->placeAgentOnBestNode('plain', 'extra');
            $refusals = $this->leader->placementRefusals();
            self::assertSame(['plain:extra'], array_map(static fn ($refusal): string => $refusal->agentId(), $refusals));
            $this->begin();
            $trace = $stages = [];
            for ($step = 0; $step < 120; ++$step) {
                if ($inspected) {
                    $first = Hilos::$cluster->inspect();
                    self::assertEquals($first, Hilos::$cluster->inspect());
                    self::assertSame($this->report()->toArray(), $first['drain']);
                    $pass = $first['drainPasses']['passes'][0];
                    if (end($stages) !== [$pass['stage'], $pass['agentId']]) {
                        $stages[] = [$pass['stage'], $pass['agentId']];
                    }
                }
                self::assertSame($refusals, $this->leader->placementRefusals());
                $this->sources['a']->advance(1);
                $this->control->advance(self::TERM, 2, static fn (): bool => true);
                $report = $this->report();
                // Order numbers come from the clock, so the two runs are compared without them.
                $trace[] = [$report->version, $report->status, array_map(
                    static fn (NodeDrainEntry $entry): array => [$entry->agentId(), $entry->state, $entry->reason], $report->remaining ?? [],
                ), $this->control->hasReadyWork(), count($this->mesh->sent)];
            }
            self::assertSame(['partial', 'pinned', 'no_destination', 'no_destination'],
                [$this->report()->status, ...array_column($this->report()->remaining, 'reason')]);
            self::assertEqualsCanonicalizing(['plain', 'owner'], array_column($this->drainRow()['noDestination'], 'agentId'),
                'Only the addresses left without a destination, not the pinned one');
            return [$trace, $stages];
        };

        [$alone] = $run(false);
        $this->tearDownDrain();
        $this->setUpDrain();
        [$watched, $stages] = $run(true);

        self::assertSame($alone, $watched);
        self::assertSame([
            ['reading', null], ['checking', null], ['choosing', 'plain'], ['checking', 'plain'],
            ['checking', null], ['choosing', 'owner'], ['checking', 'owner'], ['waiting', null],
        ], $stages, 'The last address is still being checked between its choice and its outcome');
    }

    /**
     * @param class-string<LogicException|AgentDaemonCreationFailedException> $failure What describing the agent throws:
     *     an invalid declaration, or a project factory that built no agent
     */
    #[TestWith([LogicException::class])]
    #[TestWith([AgentDaemonCreationFailedException::class])]
    public function testAnAgentThatCannotBeDescribedLeavesTheRestOfTheInspectionWhole(string $failure): void
    {
        $partial = $this->fillDestinations();
        $before = Hilos::$cluster->inspect();
        self::assertCount(2, $before['drainPasses']['passes'][0]['noDestination'][0]['refusals']);

        $this->executor->profileFailure = new $failure('plain');

        $expected = $before;
        $expected['drainPasses']['passes'][0]['noDestination'][0]['refusals'] = null;
        self::assertEquals($expected, Hilos::$cluster->inspect());
        self::assertEquals($partial, $this->report());
        $this->executor->profileFailure = null;
        self::assertNull($this->leader->drainDestinationRefusals(
            new NodeDrainEntry('plain', null, null, NodeDrainEntry::REMAINING, null, NodeDrainEntry::NO_DESTINATION), [],
        ), 'Without its source the other nodes cannot be told from it');
    }

    /** A source whose route or mode changed is to be checked again, though no drain was begun on it. */
    public function testAChangedSourceIsStillToBeCheckedUntilTheLeaderTakesItUp(): void
    {
        $this->block();
        $this->turns();
        $checked = ['term' => self::TERM, 'scanning' => false, 'passes' => []];
        self::assertSame($checked, Hilos::$cluster->inspect()['drainPasses']);

        $this->control->sourceChanged('a');
        self::assertSame([...$checked, 'scanning' => true], Hilos::$cluster->inspect()['drainPasses']);

        $this->turns();
        self::assertSame($checked, Hilos::$cluster->inspect()['drainPasses']);
    }

    /** The empty record is read in one step, and the placements of another node still have to be walked in portions. */
    public function testAPassIsReadingUntilItHasWalkedTheWholeRegistry(): void
    {
        foreach (['1', '2', '3', '4', '5', '6'] as $index) {
            $this->leader->placeAgentOnNode('plain', $index, 'b');
        }
        $this->block();
        $this->turns();
        $this->begin();
        $seen = [];
        for ($step = 0; $step < 20 && $this->report()->status === 'in_progress'; ++$step) {
            $row = $this->drainRow();
            $seen[] = [$row['version'], $row['stage']];
            $this->sources['a']->advance(1);
            $this->control->advance(self::TERM, 2, static fn (): bool => true);
        }
        self::assertSame([[0, 'reading'], ...array_fill(0, 6, [1, 'reading']), [1, 'waiting']], $seen);
        self::assertSame('complete', $this->report()->status);
    }

    /** The new leader has read the source's record, and cannot tell what became of the move before the source's picture arrives. */
    public function testANewLeaderWaitsForThePictureOfTheSourceBeforeItRecoversTheMove(): void
    {
        $this->leader->placeAgentOnNode('plain', null, 'b');
        $this->host('b', $this->starts()[0][1]);
        $this->block('b');
        $this->begin('b');
        $this->turns();
        self::assertSame(['moving'], array_column($this->report('b')->remaining, 'state'));

        $this->leader->onLostLeadership();
        $this->turns(3);
        $this->topics->retire('b');
        $this->leader->onBecameLeader(1000.1, ++$this->leadership->term);
        $this->turns();
        self::assertSame(['waiting', 'plain'], $this->drainStage());

        $this->topics->hosted('b', new HostedAgentsPicture([], null));
        self::assertSame(['recovering', 'plain'], $this->drainStage());
    }

    /** An address that changes while the finish waits for the browsers of the source is not decided before the entrance changes state. */
    public function testAPassWaitingForBrowsersIsWaitingEvenWhenAnAddressChanges(): void
    {
        $this->local('pinned');
        $this->block();
        $this->begin();
        Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Leaving);
        $this->turns();
        self::assertSame('in_progress', $this->report()->status);
        self::assertSame(['waiting', null], $this->drainStage());
        self::assertSame([], $this->drainRow()['held']);

        $this->leader->stopAgentOnNode('pinned', null, 'a');
        $this->turns();
        self::assertSame(['waiting', null], $this->drainStage());

        Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Closed);
        $this->turns();
        $report = $this->report();
        self::assertSame(['complete', ['pinned']], [$report->status, array_column($report->withdrawn, 'agentType')]);
    }

    /** While the write of an address is not acknowledged, no move names that address yet. */
    public function testAPassNamesTheAddressWhoseWriteItAwaits(): void
    {
        $seen = [];
        $this->onWrite = function (PeerNodeDrainDTO $request, Closure $answer) use (&$seen): void {
            if ($request->entry?->state === NodeDrainEntry::MOVING) {
                $seen[] = $this->drainStage();
            }
            $answer();
        };
        $this->ordered();
        self::assertSame([['recording', 'plain']], $seen);
    }

    /** @return array{string, ?string} Stage of the only pass and the address it is busy with */
    private function drainStage(): array
    {
        $row = $this->drainRow();
        return [$row['stage'], $row['agentId']];
    }

    /** @return array<string, mixed> The only pass in the leader's inspection */
    private function drainRow(): array
    {
        $passes = Hilos::$cluster->inspect()['drainPasses']['passes'];
        self::assertCount(1, $passes);
        return $passes[0];
    }

    /** @return NodeDrainReport Partial drain of a whose only agent finds the single slot of b and of c taken */
    private function fillDestinations(): NodeDrainReport
    {
        $this->mesh->capabilities['b'] = $this->mesh->capabilities['c'] = ['slots=1'];
        $this->topics->hosted('b', new HostedAgentsPicture([$this->running('owner', 1)], null));
        $this->topics->hosted('c', new HostedAgentsPicture([$this->running('busy', 2)], null));
        $this->local('plain');
        $this->block();
        $this->begin();
        $this->turns();
        $report = $this->report();
        self::assertSame(['partial', 'no_destination'], [$report->status, $report->remaining[0]->reason]);
        return $report;
    }

    private function waitForDestination(): NodeDrainReport
    {
        $this->local('plain');
        $this->mesh->placementReadings['b'] = $this->mesh->placementReadings['c'] = NodePlacementReading::Blocked;
        $this->block();
        $this->begin();
        $this->turns();
        $report = $this->report();
        self::assertSame(['partial', 'no_destination'], [$report->status, $report->remaining[0]->reason]);
        return $report;
    }

    /**
     * @param string $node Destination to record
     * @param ?list<string> $capabilities Online declaration, or null for a known offline node
     */
    private function addDestination(string $node, ?array $capabilities): void
    {
        $registry = Hilos::$cluster->registry();
        $registry->recordPeer(NodeIdentity::of($node, $node, NodeRole::Slave, $capabilities ?? []), 1.0, $node . '-start');
        if ($capabilities === null) {
            $registry->markOffline($node, 2.0);
        } else {
            $this->mesh->online[] = $this->mesh->linked[] = $node;
            $this->mesh->capabilities[$node] = $capabilities;
        }
    }

    /**
     * @param bool $manual Whether to exercise the manual or native placement loop
     * @param Closure(Closure, ?EventLoop): void $run Scenario that advances one loop turn at a time
     */
    private function withDrainTurns(bool $manual, Closure $run): void
    {
        $loop = $manual ? null : new EventLoop();
        if ($loop !== null) {
            $this->leader->attachEventLoop($loop);
        }
        try {
            $run($manual ? fn () => $this->turns(1) : $this->leader->dispatchReady(...), $loop);
        } finally {
            $this->leader->detachEventLoop();
            $loop?->close();
        }
    }

    public function testNativePortionsRetainTheTailAndSleepAfterTheLastObstacle(): void
    {
        for ($i = 0; $i < 70; ++$i) {
            $this->local('pinned', (string)$i);
        }
        $this->block();
        $loop = new EventLoop();
        $this->leader->attachEventLoop($loop);
        try {
            $this->begin();
            $this->leader->dispatchReady();
            self::assertSame(32, $this->report()->total);
            for ($turn = 0; $turn < 120 && $this->leader->hasReadyWork(); ++$turn) {
                $this->leader->dispatchReady();
            }
            self::assertFalse($this->leader->hasReadyWork());
            self::assertSame(['partial', 70, 0], [$this->report()->status, $this->report()->total, $this->report()->moved]);
        } finally {
            $this->leader->detachEventLoop();
            $loop->close();
        }
    }

    private function ordered(): PeerPlaceAgentDTO
    {
        $this->local('plain');
        $this->block();
        $this->begin();
        $this->turns();
        self::assertCount(1, $this->executor->revoked);
        return $this->starts()[0][1];
    }

    private function running(string $type, int $sequence): PeerPlacedAgentEntry
    {
        return new PeerPlacedAgentEntry($type, null, new PlacementId('a', self::TERM, $sequence), PlacementState::Started, workerStarted: true);
    }

    private function host(string $node, PeerPlaceAgentDTO $start, bool $worker = true, float $now = 1000.1): void
    {
        $entry = new PeerPlacedAgentEntry(
            $start->agentType, $start->agentIndex, $start->placementId, PlacementState::Started, workerStarted: $worker,
        );
        $this->topics->hosted($node, new HostedAgentsPicture([$entry], null));
        $this->turns(now: $now);
    }

    private function failStart(PeerPlaceAgentDTO $start): void
    {
        $this->mesh->completeRequest($start, new PeerRequestOutcome(DeliveryOutcome::Done, reply: PeerAgentStatusDTO::failed(
            $start->agentType, $start->agentIndex, 'placement request expired', placementId: $start->placementId, authorityTerm: self::TERM,
        )));
    }

    private function confirmReturn(): void
    {
        $this->until(fn (): bool => $this->leader->localPlacementId('plain') !== null);
        $this->leader->noteAgentStarted('plain', null, placementId: $this->leader->localPlacementId('plain'));
        $this->turns();
    }

    private function declinePair(int $first, string $target): void
    {
        $one = $this->starts()[$first][1];
        $this->mesh->completeRequest($one, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        $this->until(fn (): bool => isset($this->starts()[$first + 1]));
        $two = $this->starts()[$first + 1][1];
        self::assertSame([$target, $target], array_slice(array_column($this->starts(), 0), $first));
        self::assertTrue($one->placementId->precedes($two->placementId));
        $this->mesh->completeRequest($two, new PeerRequestOutcome(DeliveryOutcome::Expired));
        $this->until(function () use ($two, $target): bool {
            $record = $this->leader->registry()->get($two->agentType);
            return $record?->nodeId !== $target && $record?->state->hostsAgent()
                && $two->placementId->precedes($record->placementId);
        });
    }

    private function until(Closure $observed): void
    {
        for ($turn = 0; $turn < 20 && !$observed(); ++$turn) {
            $this->turns(1);
        }
        self::assertTrue($observed());
    }
}
