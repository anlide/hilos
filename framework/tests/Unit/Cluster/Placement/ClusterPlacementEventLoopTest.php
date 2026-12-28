<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainDTO;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use Hilos\Core\Agent\Exception\AgentNotLinkedToWorkerException;
use Hilos\Core\Agent\Exception\NoSuitableWorkerException;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Socket\DeliveryOutcome;
use Closure;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Exception\PlacementCapabilityException;
use Hilos\Cluster\Exception\PlacementRetryRegistrationException;
use Hilos\Cluster\PlacementVerdictSink;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Hilos;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementDuty;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementRefusalCode;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\PlacementTimer;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Hilos\Tests\Fixtures\TimerRegistrationFixture;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Placement\PlacementObserver;
use RuntimeException;
use ReflectionProperty;
use ReflectionMethod;
use WeakReference;

/** Actual native deadlines and guarded portions; no production span is waited out. */
final class ClusterPlacementEventLoopTest extends TestCase
{
    use NodeDrainFixture;

    private EventLoop $loop;

    /** @var list<ClusterPlacement> Owners detached before native base cleanup */
    private array $owners = [];

    /** @var list<EventLoop> Registration fixtures closed after their placement owners detach */
    private array $registrationLoops = [];

    /**
     * @param int $failures Number of native registrations to refuse
     * @param int $attempts Observed native base acquisitions
     * @return EventLoop Native loop that accepts subsequent registrations
     */
    private function registrationLoop(int $failures, int &$attempts): EventLoop
    {
        $loop = TimerRegistrationFixture::loop(static function () use ($failures, &$attempts): void {
            if (++$attempts <= $failures) {
                throw new RuntimeException('Placement timer unavailable');
            }
        });
        $this->registrationLoops[] = $loop;
        return $loop;
    }

    /** @param PlacementState $state Placement state whose remote outcome remains unknown */
    #[TestWith([PlacementState::Placing])]
    #[TestWith([PlacementState::Stopped])]
    public function testAnUnknownRemoteOrderDoesNotScheduleAProbe(PlacementState $state): void
    {
        [$placement, $mesh] = $this->leader();
        $placement->attachEventLoop($this->loop);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $placement->placeAgentOnNode('render', '1', 'host');
        if ($state === PlacementState::Stopped) {
            $placement->stopAgentOnNode('render', '1', 'host');
        }
        $order = $mesh->sent[array_key_last($mesh->sent)][1];
        $mesh->completeRequest($order, new PeerRequestOutcome(DeliveryOutcome::Unknown));
        $placement->dispatchReady();
        $mesh->sent = [];

        $clock->setValue($placement, 110.0);
        $this->loop->tick();
        $placement->dispatchReady();
        self::assertSame([], $mesh->sent);
        self::assertSame($state, $placement->registry()->get('render:1')?->state);
        self::assertSame('host', $placement->registry()->get('render:1')?->nodeId);
        self::assertFalse($placement->hasReadyWork());
        self::assertFalse($this->loop->hasReadyWork());
    }

    public function testAHostedSnapshotReceivedDuringPlaceCannotJudgeTheNewOrder(): void
    {
        [$placement, $mesh, , $topics] = $this->leader(withTopics: true);
        $mesh->online = ['leader', 'host'];
        $first = $topics->session('host');
        $this->assertNotSame($first, $topics->reconnect('host'));
        $topics->hosted('host', new HostedAgentsPicture([], null));
        $placement->tick(1000.0);
        $mesh->send = static function (string $node, PeerDTO $frame) use ($topics): void {
            if ($frame instanceof PeerPlaceAgentDTO) {
                $topics->hosted($node, new HostedAgentsPicture([], null));
            }
        };
        $mesh->sent = [];
        $placement->placeAgentOnNode('render', '1', 'host');
        $current = $placement->registry()->get('render:1');
        self::assertSame('host', $current?->nodeId);
        self::assertSame(PlacementState::Placing, $current->state);
        self::assertCount(1, array_filter($mesh->sent, static fn (array $sent): bool => $sent[1] instanceof PeerPlaceAgentDTO));
        self::assertEquals($mesh->sent[0][1]->placementId, $current->placementId);
    }

    /** @param bool $native Whether to reconcile in the native loop or the explicit-time tick */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testRegistryReconciliationRetiresOnlyStopsThatLostTheirAssignment(bool $native): void
    {
        [$placement, $mesh, , $topics] = $this->leader(withTopics: true, rejoinStops: true);
        $mesh->online = ['leader', 'host'];
        $topics->hosted('host', new HostedAgentsPicture([], null));
        if ($native) {
            $placement->attachEventLoop($this->loop);
        }
        foreach (['missing', 'superseded', 'exact'] as $index) {
            $placement->placeAgentOnNode('render', $index, 'host');
            $placement->stopAgentOnNode('render', $index, 'host');
        }
        $obligations = new ReflectionProperty($placement, 'peerStops');
        $old = $obligations->getValue($placement);
        self::assertCount(3, $old);
        $exact = $old['render:exact']->order->placementId;
        $placement->registry()->forget('render:missing');
        $placement->registry()->put(new PlacementRecord('render', 'superseded', 'host', PlacementState::Placing,
            placementId: new PlacementId($exact->leaderNodeId, $exact->term, $exact->sequence + 1)));
        $placement->registry()->put(new PlacementRecord('render', 'exact', 'host', PlacementState::Started,
            placementId: new PlacementId($exact->leaderNodeId, $exact->term, $exact->sequence)));
        if ($native) {
            $placement->dispatchReady();
        } else {
            $placement->tick(1000.0);
        }

        self::assertSame(['render:exact' => $old['render:exact']], $obligations->getValue($placement));
        if ($native) {
            $this->loop->tick();
        } else {
            $placement->tick(1001.0);
        }
        $mesh->sent = [];
        $topics->reconnect('host');
        if ($native) {
            $this->loop->tick();
        }
        $replay = array_values(array_filter(array_column($mesh->sent, 1),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerStopAgentDTO));
        self::assertEquals([$old['render:exact']->order], $replay);
    }

    public function testUnrelatedRegistryEditsDoNotRenewAFutureWaitOrCreateRunnableWork(): void
    {
        [$placement, $mesh] = $this->leader();
        (new ReflectionProperty($placement, 'tickNow'))->setValue($placement, hrtime(true) / 1e9 + 100.0);
        $placement->attachEventLoop($this->loop);
        $placement->registry()->put(new PlacementRecord('render', '1', null, PlacementState::Failed));
        $placement->dispatchReady();
        $timer = $this->timer($placement, PlacementDuty::Retry, 'render:1');
        $handle = $timer->handle;
        $due = $handle->getDeadline();
        $mesh->sent = [];
        for ($pass = 0; $pass < 5; ++$pass) {
            $placement->registry()->put(new PlacementRecord('render', 'other', null, PlacementState::Stopped, (string)$pass));
            $placement->dispatchReady();
            $this->loop->tick();
            $placement->dispatchReady();
            self::assertSame($timer, $this->timer($placement, PlacementDuty::Retry, 'render:1'));
            self::assertSame($handle, $timer->handle);
            self::assertSame($due, $handle->getDeadline());
        }
        self::assertSame([], $mesh->sent);
        self::assertFalse($placement->hasReadyWork());
    }

    public function testOverdueFailoverSleepsBehindAReportBarrierUntilActualSettlement(): void
    {
        $mesh = new NativePlacementMesh();
        $mesh->online = ['leader', 'reporter'];
        $executor = new NativePlacementExecutor();
        $placement = $this->owner(new ClusterPlacement('leader', $mesh, $executor));
        $past = hrtime(true) / 1e9 - 100.0;
        PlacementTopicsFixture::forPlacement($placement);
        $placement->onBecameLeader($past, 2);
        $placement->registry()->put(new PlacementRecord('render', '1', 'lost', PlacementState::Started));
        $placement->noteNodeOffline('lost', $past);
        $placement->attachEventLoop($this->loop);
        for ($pass = 0; $pass < 4; ++$pass) {
            $this->loop->tick();
            $placement->dispatchReady();
        }
        $this->assertSame([], $executor->executed);
        $this->assertFalse($placement->hasReadyWork(), 'A past failover behind a null report wait is dormant');
        FakePlacementMesh::hosted($placement, 'reporter', new HostedAgentsPicture([], null));
        $this->assertSame([], $executor->executed, 'The last report has not imported the complete original');
        $placement->dispatchReady();
        $this->assertSame([['render', '1']], $executor->executed);
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:1')?->state);
    }

    public function testHostedDepartureGraceKeepsTheOriginalOfflineObservationAcrossRepeatedLoss(): void
    {
        $mesh = new NativePlacementMesh();
        $mesh->online = ['leader', 'reporter'];
        $placement = $this->owner(new ClusterPlacement('leader', $mesh, new NativePlacementExecutor()));
        $topics = PlacementTopicsFixture::forPlacement($placement);
        $past = hrtime(true) / 1e9 - 100.0;
        $placement->onBecameLeader($past, 1);
        $placement->noteNodeOffline('reporter', $past);
        $original = $this->timer($placement, PlacementDuty::HostedDeparture, 'reporter');
        $placement->noteNodeOffline('reporter', $past + 3.0);
        $this->assertSame($original, $this->timer($placement, PlacementDuty::HostedDeparture, 'reporter'));
        $this->assertSame($past + 8.0, $original?->at);
        $placement->attachEventLoop($this->loop);
        $placement->dispatchReady();
        $this->assertNull($topics->original->snapshot()->picture->view);
        $this->loop->tick();
        $placement->dispatchReady();
        $this->assertSame([], $topics->original->snapshot()->picture->view?->placementSnapshot->records);
    }

    public function testManyDueRetriesMakeOnlyOneAttemptPerGuardedPassAndKeepTheirSuffix(): void
    {
        $mesh = new NativePlacementMesh();
        $mesh->capabilities = ['leader' => []];
        $policy = new RetryTestPolicy();
        $placement = $this->owner(new ClusterPlacement('leader', $mesh, new NativePlacementExecutor(), policy: $policy));
        $past = hrtime(true) / 1e9 - 100.0;
        $placement->onBecameLeader($past, 1);
        foreach (['1', '2', '3'] as $index) {
            $placement->registry()->put(new PlacementRecord('render', $index, null, PlacementState::Failed));
        }
        $placement->tick($past);
        $placement->attachEventLoop($this->loop);
        $placement->dispatchReady();
        $this->loop->tick();
        $policy->throwNext = true;
        $placement->dispatchReady();
        $this->assertSame(1, $policy->attempts);
        $this->assertTrue($placement->hasReadyWork(), 'Due peers continue without another input frame');
        $placement->dispatchReady();
        $this->assertSame(2, $policy->attempts);
        $placement->dispatchReady();
        $this->assertSame(3, $policy->attempts, 'An exception cannot starve the other ready waiters');
        for ($pass = 0; $pass < 3; ++$pass) {
            $this->loop->tick();
            $placement->dispatchReady();
        }
        $this->assertSame(3, $policy->attempts);
        $this->assertFalse($placement->hasReadyWork());
    }

    /** @param string $source First native registration, already fired Retry, or transfer to a new loop */
    #[TestWith(['dirty'])]
    #[TestWith(['due'])]
    #[TestWith(['rebind'])]
    public function testTwoFailedRegistrationsKeepTheExactRetryAndItsNeighbor(string $source): void
    {
        [$placement, , $executor] = $this->leader();
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $placement->attachEventLoop($this->loop);
        foreach (['first', 'second'] as $index) {
            $placement->registry()->put(new PlacementRecord('render', $index, null, PlacementState::Failed));
        }
        $attempts = 0;
        $loop = $this->registrationLoop(2, $attempts);
        $escaped = null;
        if ($source !== 'dirty') {
            $placement->dispatchReady();
            $first = $this->timer($placement, PlacementDuty::Retry, 'render:first');
            self::assertSame(15.0, $first->handle->getDeadline());
            $escaped = new ReflectionProperty(EventLoopTimer::class, 'callback')->getValue($first->handle);
        }
        if ($source === 'due') {
            $clock->setValue($placement, 15.0);
            $this->loop->tick();
        }
        if ($source === 'rebind') {
            $placement->attachEventLoop($loop);
            $escaped();
        } else {
            new ReflectionProperty($placement, 'eventLoop')->setValue($placement, $loop);
            $placement->dispatchReady();
        }
        $retry = $this->timer($placement, PlacementDuty::Retry, 'render:first');
        self::assertNull($retry->handle);
        $placement->dispatchReady();
        $at = $source === 'due' ? 20.0 : 15.0;
        self::assertSame($at, $retry->handle->getDeadline());
        self::assertSame(3, $attempts);
        if ($source === 'due') {
            self::assertSame([['render', 'second']], $executor->executed);
        } else {
            self::assertSame([], $executor->executed);
            self::assertSame(15.0, $this->timer($placement, PlacementDuty::Retry, 'render:second')->handle->getDeadline());
        }
        $clock->setValue($placement, $at);
        $loop->tick();
        $placement->dispatchReady();
        $placement->dispatchReady();
        self::assertEqualsCanonicalizing([['render', 'first'], ['render', 'second']], $executor->executed);
        self::assertNull($this->timer($placement, PlacementDuty::Retry, 'render:first'));
    }

    /** @param string $ending Fact that retires or takes over the deferred registration */
    #[TestWith(['exhausted'])]
    #[TestWith(['stop'])]
    #[TestWith(['authority'])]
    #[TestWith(['rebind'])]
    public function testDeferredRegistrationEndsWithItsOriginalOwner(string $ending): void
    {
        [$placement, , $executor] = $this->leader();
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $attempts = 0;
        $loop = $this->registrationLoop(3, $attempts);
        $placement->attachEventLoop($loop);
        $placement->registry()->put(new PlacementRecord('render', 'first', null, PlacementState::Failed));
        $placement->dispatchReady();
        self::assertSame(2, $attempts);
        if ($ending === 'stop') {
            $placement->stopAgentOnNode('render', 'first', null);
        } elseif ($ending === 'authority') {
            $placement->onLostLeadership();
            $placement->onBecameLeader(11.0, 2);
            $placement->stopAgentOnNode('render', 'first', null);
        } elseif ($ending === 'rebind') {
            $placement->attachEventLoop($this->loop);
        }
        $placement->dispatchReady();
        $placement->dispatchReady();
        self::assertSame($ending === 'exhausted' ? 3 : 2, $attempts);
        self::assertFalse($placement->hasReadyWork());
        $timer = $this->timer($placement, PlacementDuty::Retry, 'render:first');
        if ($ending === 'rebind') {
            self::assertSame(15.0, $timer->handle->getDeadline());
            $clock->setValue($placement, 15.0);
            $this->loop->tick();
            $placement->dispatchReady();
            self::assertSame([['render', 'first']], $executor->executed);
        } else {
            self::assertNull($timer);
            self::assertSame([], $executor->executed);
            if ($ending === 'exhausted') {
                $placement->requirePlacement('render', 'first');
                self::assertSame(15.0, $this->timer($placement, PlacementDuty::Retry, 'render:first')->handle->getDeadline());
                $clock->setValue($placement, 15.0);
                $loop->tick();
                $placement->dispatchReady();
                self::assertSame([['render', 'first']], $executor->executed);
            }
        }
    }

    /** @param bool $named Whether the first Retry comes from a named order held until import */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testRebuildCompletesBothAcceptedRequestsWhenOneRegistrationFails(bool $named): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10'], 'missing' => ['slots=10']], online: ['leader', 'reporter']);
        $executor = new NativePlacementExecutor();
        $placement = $this->owner(new ClusterPlacement('leader', $mesh, $executor));
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        PlacementTopicsFixture::forPlacement($placement);
        $placement->onBecameLeader(10.0, 2);
        if ($named) {
            $placement->placeAgentOnNode('render', 'first', 'missing');
        }
        foreach (['first', 'second'] as $index) {
            $mesh->receivePlacementRequest($placement, $index, new PeerPlacementRequestDTO('render', $index, 2));
        }
        $records = $named ? [] : [new PlacementRecord('render', 'first', null, PlacementState::Failed, 'worker unavailable')];
        $donor = new PlacementSnapshot('old', 1, 4, $records);
        $attempts = 0;
        $loop = $this->registrationLoop(2, $attempts);
        $placement->attachEventLoop($loop);
        FakePlacementMesh::hosted($placement, 'reporter', new HostedAgentsPicture([], $donor));
        $placement->dispatchReady();
        self::assertCount(2, $mesh->outcomes);
        self::assertSame(['first', 'second'], array_column($mesh->outcomes, 0));
        self::assertSame(PlacementState::Failed, $mesh->outcomes[0][1]->reply->state);
        self::assertSame($named ? "peer send refused for node 'missing'" : 'worker unavailable', $mesh->outcomes[0][1]->reply->reason);
        self::assertSame(PlacementState::Started, $mesh->outcomes[1][1]->reply->state);
        self::assertSame([['render', 'second']], $executor->executed);
        $placement->dispatchReady();
        self::assertSame(3, $attempts);
        self::assertSame(15.0, $this->timer($placement, PlacementDuty::Retry, 'render:first')->handle->getDeadline());
        $clock->setValue($placement, 15.0);
        $loop->tick();
        $placement->dispatchReady();
        self::assertSame([['render', 'second'], ['render', 'first']], $executor->executed);
        self::assertCount(2, $mesh->outcomes);
    }

    /** @param bool $unarmed Whether the capacity fact first finds an unregistered periodic Retry */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testCapacityKeepsTheOriginalFactAndTheFollowupAfterRegistrationFailure(bool $unarmed): void
    {
        [$placement, , $executor] = $this->leader();
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $placement->attachEventLoop($this->loop);
        $placement->registry()->put(new PlacementRecord('render', 'failed', null, PlacementState::Failed));
        $placement->dispatchReady();
        $attempts = 0;
        $loop = $this->registrationLoop(2, $attempts);
        $binding = new ReflectionProperty($placement, 'eventLoop');
        $placement->registry()->put(new PlacementRecord('render', 'first', null, PlacementState::Unplaced));
        $placement->registry()->put(new PlacementRecord('render', 'second', null, PlacementState::Unplaced));
        if (!$unarmed) {
            $placement->dispatchReady();
        }
        $binding->setValue($placement, $loop);
        $placement->noteNodeOnline('host', 11.0);
        $placement->noteNodeOnline('host', 12.0);
        $placement->dispatchReady();
        $placement->registry()->put(new PlacementRecord('render', 'later', null, PlacementState::Unplaced));
        $placement->dispatchReady();
        foreach (['first' => 11.0, 'second' => 11.0, 'later' => 12.0, 'failed' => 15.0] as $index => $at) {
            self::assertSame($at, $this->timer($placement, PlacementDuty::Retry, 'render:' . $index)->handle->getDeadline());
        }
        self::assertSame(3, $attempts);
        $clock->setValue($placement, 12.0);
        $loop->tick();
        for ($pass = 0; $pass < 3; ++$pass) {
            $placement->dispatchReady();
        }
        self::assertEqualsCanonicalizing([['render', 'first'], ['render', 'second'], ['render', 'later']], $executor->executed);
        self::assertSame(15.0, $this->timer($placement, PlacementDuty::Retry, 'render:failed')->handle->getDeadline());
    }

    /** @param bool $report Whether a single correlated report or the shared failover grace establishes the loss */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testBothLostAgentsAreReconciledWhenTheFirstRetryCannotRegister(bool $report): void
    {
        $mesh = new FakePlacementMesh(['leader' => []], online: ['leader']);
        $losses = [];
        $observer = $this->createStub(PlacementObserver::class);
        $observer->method('onPlacementDegraded')->willReturnCallback(static function (string $type, string $index) use (&$losses): void {
            $losses[] = $index;
        });
        $executor = new NativePlacementExecutor();
        $placement = $this->owner(new ClusterPlacement('leader', $mesh, $executor, $observer));
        new PlacementTopicsFixture('leader', $placement, rejoinStops: true);
        $placement->onBecameLeader(10.0, 1);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $placement->attachEventLoop($this->loop);
        foreach (['first', 'second'] as $index) {
            $placement->registry()->put(new PlacementRecord('render', $index, 'lost', PlacementState::Started));
        }
        $placement->dispatchReady();
        if ($report) {
            $this->openReturningHost($placement, 'lost', 10.0);
        } else {
            $placement->noteNodeOffline('lost', 2.0);
            $this->loop->tick();
        }
        $attempts = 0;
        $loop = $this->registrationLoop(1, $attempts);
        new ReflectionProperty($placement, 'eventLoop')->setValue($placement, $loop);
        if ($report) {
            FakePlacementMesh::hosted($placement, 'lost', new HostedAgentsPicture([], null));
        }
        $placement->dispatchReady();
        self::assertSame(['first', 'second'], $losses);
        self::assertSame(2, $attempts);
        $mesh->capabilities['leader'] = ['slots=10'];
        $clock->setValue($placement, 15.0);
        $placement->dispatchReady();
        $loop->tick();
        $placement->dispatchReady();
        $placement->dispatchReady();
        self::assertEqualsCanonicalizing([['render', 'first'], ['render', 'second']], $executor->executed);
    }

    /**
     * @param int $failures Native registrations refused while recording the failed attempt
     * @param int $profileRead Profile read to fail, or zero to fail the actual start
     */
    #[TestWith([0, 0])]
    #[TestWith([1, 0])]
    #[TestWith([0, 1])]
    #[TestWith([1, 1])]
    #[TestWith([0, 2])]
    #[TestWith([1, 2])]
    public function testReportRetainsTheDiagnosisAtTheStageWhereReplacementFailed(int $failures, int $profileRead): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']], online: ['leader']);
        $executor = new NativePlacementExecutor();
        $losses = [];
        $observer = $this->createStub(PlacementObserver::class);
        $observer->method('onPlacementDegraded')->willReturnCallback(static function (string $type, string $index) use (&$losses, $mesh): void {
            self::assertSame([], $mesh->outcomes);
            $losses[] = [$type, $index];
        });
        $placement = $this->owner(new ClusterPlacement('leader', $mesh, $executor, $observer));
        new PlacementTopicsFixture('leader', $placement, rejoinStops: true);
        $placement->onBecameLeader(10.0, 2);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $placement->attachEventLoop($this->loop);
        $firstOrder = new PlacementId('former', 1, 21);
        $secondOrder = new PlacementId('former', 1, 22);
        foreach (['first' => $firstOrder, 'second' => $secondOrder] as $index => $order) {
            $placing = new PlacementRecord('render', $index, 'lost', PlacementState::Placing, placementId: $order);
            if ($profileRead !== 0) {
                $placement->registry()->put($placing);
                $mesh->receivePlacementRequest($placement, $index, new PeerPlacementRequestDTO('render', $index, 2));
            }
            $placement->registry()->put($placing->withState(PlacementState::Started));
        }
        $placement->dispatchReady();
        $this->openReturningHost($placement, 'lost', 10.0);
        $cause = $profileRead === 0 ? new NoSuitableWorkerException('regular', false) : new AgentDaemonCreationFailedException('render', 'first');
        $reads = 0;
        $executor->readingProfile = static function (string $index) use ($profileRead, &$reads, $cause): void {
            if ($index === 'first' && ++$reads === $profileRead) {
                throw $cause;
            }
        };
        $issued = null;
        $executor->executing = static function (string $type, string $index) use ($profileRead, $cause, $mesh, $placement, &$issued): void {
            if ($profileRead === 0) {
                $mesh->receivePlacementRequest($placement, $index, new PeerPlacementRequestDTO($type, $index, 2));
                if ($index === 'first') {
                    $issued = $placement->registry()->get('render:first')->placementId;
                    throw $cause;
                }
            }
        };
        $attempts = 0;
        $loop = $this->registrationLoop($failures, $attempts);
        new ReflectionProperty($placement, 'eventLoop')->setValue($placement, $loop);
        FakePlacementMesh::hosted($placement, 'lost', new HostedAgentsPicture([], null));
        $placement->dispatchReady();

        self::assertSame($failures + 1, $attempts);
        $executions = $profileRead === 0 ? [['render', 'first'], ['render', 'second']] : [['render', 'second']];
        self::assertSame($executions, $executor->executed);
        $lost = $placement->registry()->get('render:first');
        if ($profileRead === 0) {
            self::assertSame([], $losses);
            self::assertSame(PlacementState::Failed, $lost->state);
            self::assertSame('leader', $lost->nodeId);
            self::assertNotNull($issued);
            self::assertSame($issued, $lost->placementId);
            self::assertSame(2, $issued->term);
            $state = PlacementState::Failed;
        } else {
            self::assertSame([['render', 'first']], $losses);
            self::assertSame(PlacementState::Unplaced, $lost->state);
            self::assertSame('lost', $lost->nodeId);
            self::assertSame($firstOrder, $lost->placementId);
            $state = PlacementState::Unplaced;
        }
        self::assertSame($cause->getMessage(), $lost->reason);
        $diagnosis = PeerPlacementVerdictDTO::notPlaced('render', 'first', $state, $cause->getMessage())->withAuthorityTerm(2);
        $started = PeerPlacementVerdictDTO::placed('render', 'second', 'leader')->withAuthorityTerm(2);
        self::assertEquals([['first', new PeerRequestOutcome(DeliveryOutcome::Done, reply: $diagnosis)],
            ['second', new PeerRequestOutcome(DeliveryOutcome::Done, reply: $started)]], $mesh->outcomes);
        self::assertSame(15.0, $this->timer($placement, PlacementDuty::Retry, 'render:first')->handle->getDeadline());
        $executor->executing = null;
        $clock->setValue($placement, 11.0);
        $placement->noteNodeOnline('leader', 11.0);
        $placement->dispatchReady();
        if ($profileRead === 0) {
            self::assertSame($lost, $placement->registry()->get('render:first'));
            self::assertSame($executions, $executor->executed);
            self::assertSame(15.0, $this->timer($placement, PlacementDuty::Retry, 'render:first')->handle->getDeadline());
            $clock->setValue($placement, 15.0);
        }
        $loop->tick();
        $placement->dispatchReady();
        self::assertSame(PlacementState::Started, $placement->registry()->get('render:first')->state);
        self::assertSame([...$executions, ['render', 'first']], $executor->executed);
        self::assertCount(2, $mesh->outcomes);
    }

    #[TestWith([null, false])]
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function testTheSecondFitCheckRecordsOnlyItsOwnRefusal(?bool $succeeds, bool $changesAuthority): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10'], 'nested' => ['slots=10']], online: ['leader'], linked: ['nested']);
        $executor = $this->createStub(PlacementExecutor::class);
        $placement = $this->owner(new ClusterPlacement('leader', $mesh, $executor));
        new PlacementTopicsFixture('leader', $placement, rejoinStops: true);
        $placement->onBecameLeader(10.0, 2);
        new ReflectionProperty($placement, 'tickNow')->setValue($placement, 10.0);
        $placement->attachEventLoop($this->loop);
        $old = new PlacementRecord('render', '9', 'lost', PlacementState::Started, placementId: new PlacementId('former', 1, 21));
        $placement->registry()->put($old);
        $this->openReturningHost($placement, 'lost', 10.0);
        $reads = 0;
        $nested = $refusals = $retry = null;
        $executor->method('placementProfile')->willReturnCallback(static function () use (
            $placement, $succeeds, $changesAuthority, &$reads, &$nested, &$refusals, &$retry,
        ): ResourceProfile {
            if (++$reads !== 2) {
                return ResourceProfile::none();
            }
            if ($succeeds === null) {
                return ResourceProfile::costs(['cpu' => 1.0]);
            }
            if ($changesAuthority) {
                $placement->onLostLeadership();
                $placement->onBecameLeader(10.0, 3);
                $placement->tick(10.0);
            }
            if ($succeeds) {
                $placement->placeAgentOnNode('render', '9', 'nested');
            } else {
                try {
                    $placement->placeAgentOnNode('render', '9', 'no-capacity');
                    self::fail('The named target declares no resources');
                } catch (PlacementCapabilityException $refusal) {
                    self::assertSame('no-capacity', $refusal->refusal->nodeId);
                }
            }
            $nested = $placement->registry()->get('render:9');
            $refusals = $placement->placementRefusals();
            $retry = new ReflectionProperty($placement, 'retryAt')->getValue($placement);
            return ResourceProfile::costs(['cpu' => 1.0]);
        });

        FakePlacementMesh::hosted($placement, 'lost', new HostedAgentsPicture([], null));
        $placement->dispatchReady();

        if ($succeeds === null) {
            $refused = $placement->registry()->get('render:9');
            self::assertSame(PlacementState::Unplaced, $refused->state);
            self::assertSame('lost', $refused->nodeId);
            self::assertSame($old->placementId, $refused->placementId);
            self::assertEquals(
                PlacementCapabilityException::insufficientCapacity('leader', 'render:9', ['cpu' => ['cost' => 1.0, 'free' => 0.0]])->refusal,
                $refused->refusals[0],
            );
            self::assertSame($refused->refusals, $placement->placementRefusals()[0]->refusals);
            self::assertSame(15.0, $this->timer($placement, PlacementDuty::Retry, 'render:9')->at);
            return;
        }
        self::assertNotNull($nested);
        self::assertSame($succeeds ? PlacementState::Placing : PlacementState::Unplaced, $nested->state);
        self::assertSame($nested, $placement->registry()->get('render:9'));
        self::assertSame($refusals, $placement->placementRefusals());
        self::assertSame($retry, new ReflectionProperty($placement, 'retryAt')->getValue($placement));
    }

    /**
     * The host came back without the agent and with its mode unconfirmed, so its return is spent for the agent and
     * a later join does not offer it again. The opened host does, whichever fact joins its wake in the queue (HIL-2778).
     */
    public function testAJoinQueuedAfterAnOpenedNodeDoesNotNarrowItsWake(): void
    {
        $mesh = new FakePlacementMesh(['lost' => ['slots=10']], linked: ['lost'], online: ['leader', 'lost']);
        $mesh->placementReadings['lost'] = NodePlacementReading::Unknown;
        $placement = $this->owner(new ClusterPlacement('leader', $mesh, new NativePlacementExecutor()));
        new PlacementTopicsFixture('leader', $placement, rejoinStops: true);
        $placement->onBecameLeader(10.0, 2);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $placement->attachEventLoop($this->loop);
        $placement->registry()->put(
            new PlacementRecord('render', '9', 'lost', PlacementState::Started, placementId: new PlacementId('former', 1, 21)),
        );
        $this->openReturningHost($placement, 'lost', 10.0);
        FakePlacementMesh::hosted($placement, 'lost', new HostedAgentsPicture([], null));
        $placement->dispatchReady();
        $waiting = $placement->registry()->get('render:9');
        self::assertSame(PlacementState::Unplaced, $waiting?->state);
        self::assertSame(PlacementRefusalCode::PlacementModeUnknown, $waiting->refusals[1]->reasonCode);

        $clock->setValue($placement, 11.0);
        $mesh->placementReadings['lost'] = NodePlacementReading::Open;
        $placement->notePlacementOpen('lost', 11.0);
        $placement->noteNodeOnline('lost', 11.0);
        for ($pass = 0; $pass < 5 && $placement->hasReadyWork(); ++$pass) {
            $placement->dispatchReady();
            $this->loop->tick();
        }

        $placed = $placement->registry()->get('render:9');
        self::assertSame(PlacementState::Placing, $placed?->state);
        self::assertSame('lost', $placed->nodeId);
    }

    public function testCapacityAdvancesOnlyUnplacedAndKeepsTheOriginalFailedDeadline(): void
    {
        [$placement, $mesh] = $this->leader();
        $placement->attachEventLoop($this->loop);
        $placement->registry()->put(new PlacementRecord('render', 'failed', null, PlacementState::Failed));
        $placement->registry()->put(new PlacementRecord('render', 'unplaced', null, PlacementState::Unplaced));
        $placement->dispatchReady();
        $failed = $this->timer($placement, PlacementDuty::Retry, 'render:failed');
        $unplaced = $this->timer($placement, PlacementDuty::Retry, 'render:unplaced');
        $mesh->capabilities['leader'] = [];
        $placement->noteNodeOnline('leader', hrtime(true) / 1e9);
        $placement->dispatchReady();
        $this->assertSame($failed, $this->timer($placement, PlacementDuty::Retry, 'render:failed'));
        $this->assertLessThan($unplaced?->at, $this->timer($placement, PlacementDuty::Retry, 'render:unplaced')?->at);
        $this->assertGreaterThan(hrtime(true) / 1e9, $failed?->at);
    }

    /** @return iterable<string, array{bool}> Both existing Started source entrances */
    public static function resumedEntrances(): iterable
    {
        yield 'status reply' => [true];
        yield 'registry fact' => [false];
    }

    /** @param bool $status Whether Started arrives through the status handler */
    #[DataProvider('resumedEntrances')]
    public function testRemoteRetryKeepsItsResumeFactWhilePlacingSleeps(bool $status): void
    {
        $log = tempnam(sys_get_temp_dir(), 'placement-native-resume');
        Logger::setLogFile($log);
        try {
            [$placement, $mesh] = $this->leader();
            $mesh->online = ['host'];
            $placement->registry()->put(new PlacementRecord('render', 'resumed', null, PlacementState::Unplaced));
            $placement->tick(hrtime(true) / 1e9 - 100.0);
            $placement->attachEventLoop($this->loop);
            $placement->dispatchReady();
            $this->loop->tick();
            $placement->dispatchReady();
            $placement->dispatchReady();
            $this->loop->tick();
            $placement->dispatchReady();
            $this->assertSame(PlacementState::Placing, $placement->registry()->get('render:resumed')?->state);
            $this->assertNull($this->timer($placement, PlacementDuty::Retry, 'render:resumed'));
            $this->assertFalse($placement->hasReadyWork(), 'A pending placement is an event-only wait');
            $resumed = "Placement resumed: 'render:resumed' on 'host'";
            $this->assertSame(0, substr_count(file_get_contents($log), $resumed));
            if ($status) {
                FakePlacementMesh::status($placement, 'host', PeerAgentStatusDTO::started('render', 'resumed', 1));
            } else {
                $placement->registry()->put(new PlacementRecord('render', 'resumed', 'host', PlacementState::Started));
            }
            $placement->dispatchReady();
            FakePlacementMesh::status($placement, 'host', PeerAgentStatusDTO::started('render', 'resumed', 1));
            $this->assertSame(1, substr_count(file_get_contents($log), $resumed), 'Started consumes the original resume fact once');
        } finally {
            Logger::resetLogFile();
            unlink($log);
        }
    }

    /** @return iterable<string, array{bool}> Both actual hosting roles owe the same fence ordering */
    public static function hostingRoles(): iterable
    {
        yield 'slave host' => [false];
        yield 'master host' => [true];
    }

    /** @param bool $master Whether the host led before losing quorum */
    #[DataProvider('hostingRoles')]
    public function testFenceRevokesAllWorkBeforeTheEmptyCompleteReportAndDoesNotRenew(bool $master): void
    {
        $mesh = new NativePlacementMesh();
        $mesh->capabilities['host'] = ['slots=100'];
        $executor = new NativePlacementExecutor();
        $placement = $this->owner(new ClusterPlacement('host', $mesh, $executor));
        $topics = PlacementTopicsFixture::forPlacement($placement);
        if ($master) {
            $mesh->online = ['host'];
            $placement->onBecameLeader(hrtime(true) / 1e9, 1);
            $placement->placeAgentOnNode('render', '1', 'host');
        } else {
            PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('render', '1', new PlacementId('leader', 0, 1)));
        }
        $executor->waitsForWorker = true;
        if ($master) {
            $placement->placeAgentOnNode('render', '2', 'host');
        } else {
            PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('render', '2', new PlacementId('leader', 0, 2)));
        }
        $past = hrtime(true) / 1e9 - 100.0;
        $placement->noteQuorumLost($past);
        $original = $this->timer($placement, PlacementDuty::SelfFence, 'host');
        $placement->noteQuorumLost($past + 2.0);
        $placement->noteNodeOnline('leader', $past + 3.0);
        $this->assertSame($past + 6.0, $original?->at);
        $this->assertSame($original, $this->timer($placement, PlacementDuty::SelfFence, 'host'));
        $topics->subscribe('present');
        $placement->attachEventLoop($this->loop);
        $this->loop->tick();
        $this->assertSame([], $executor->revoked, 'Native timer work never calls the executor');
        $placement->dispatchReady();
        $this->assertSame([['render', '1'], ['render', '2']], $executor->revoked);
        $frames = $topics->subscribe('returning');
        $this->assertInstanceOf(PeerTopicSnapshotDTO::class, $frames[0]);
        $this->assertSame(PeerTopicName::HostedAgents, $frames[0]->topic);
        $this->assertSame([], $frames[0]->picture->agents);
    }

    public function testSynchronousRevokeCannotEraseNewAuthorityOrPublishAFalseEmptySet(): void
    {
        $mesh = new NativePlacementMesh();
        $executor = new NativePlacementExecutor();
        $placement = $this->owner(new ClusterPlacement('host', $mesh, $executor));
        PlaceRequestFixture::receive($placement, 'old', new PeerPlaceAgentDTO('render', '1', new PlacementId('old', 0, 1)));
        PlaceRequestFixture::receive($placement, 'old', new PeerPlaceAgentDTO('render', '2', new PlacementId('old', 0, 2)));
        $placement->noteQuorumLost(hrtime(true) / 1e9 - 100.0);
        $executor->revoking = static function () use ($placement, $executor): void {
            $executor->revoking = null;
            PlaceRequestFixture::receive($placement, 'new', new PeerPlaceAgentDTO('render', '1', new PlacementId('new', 1, 3)));
            PlaceRequestFixture::receive($placement, 'new', new PeerPlaceAgentDTO('render', '2', new PlacementId('new', 1, 4)));
        };
        $mesh->broadcast = [];
        $placement->attachEventLoop($this->loop);
        $this->loop->tick();
        $placement->dispatchReady();
        $this->assertSame('new', new ReflectionProperty($placement, 'placingLeaderId')->getValue($placement));
        $this->assertCount(2, new ReflectionProperty($placement, 'hosted')->getValue($placement));
        $this->assertSame([['render', '1']], $executor->revoked, 'The old suffix must not revoke a newly accepted incarnation');
        $this->assertSame([], $mesh->broadcast, 'No old empty complete report may describe the new hosted set');
    }

    public function testFiniteDirtyPrefixContinuesUnderNewFactsAndPublishesOnlyTheCompleteCohort(): void
    {
        [$placement, , , $topics] = $this->leader(withTopics: true);
        (new ReflectionProperty($placement, 'tickNow'))->setValue($placement, 10.0);
        $placement->attachEventLoop($this->loop);
        $placement->dispatchReady();
        $before = $topics->original->currentVersion();
        for ($index = 0; $index < 70; ++$index) {
            $placement->registry()->put(new PlacementRecord('render', (string)$index, null, PlacementState::Failed));
        }
        $placement->dispatchReady();
        $this->assertTrue($placement->hasReadyWork());
        $this->assertSame($before, $topics->original->currentVersion(), 'A partial discovery cohort is not a complete publication');
        $first = $this->timer($placement, PlacementDuty::Retry, 'render:0');
        $placement->registry()->put(new PlacementRecord('render', '0', null, PlacementState::Failed, 'new diagnostic'));
        $placement->dispatchReady();
        $this->assertNotNull($this->timer($placement, PlacementDuty::Retry, 'render:63'));
        $this->assertNull($this->timer($placement, PlacementDuty::Retry, 'render:69'));
        $placement->dispatchReady();
        $this->assertSame($first, $this->timer($placement, PlacementDuty::Retry, 'render:0'));
        $this->assertNotNull($this->timer($placement, PlacementDuty::Retry, 'render:69'));
        $this->assertSame($before + 1, $topics->original->currentVersion());
        $this->assertCount(70, $topics->original->snapshot()->picture->view->placementSnapshot->records);
        $placement->registry()->clear();
        for ($pass = 0; $pass < 3; ++$pass) {
            $placement->dispatchReady();
        }
        $this->assertSame($before + 2, $topics->original->currentVersion());
        $this->assertSame([], $topics->original->snapshot()->picture->view->placementSnapshot->records);
        $this->assertNull($this->timer($placement, PlacementDuty::Retry, 'render:69'));
    }

    /** A later destination can wake the tail, but the next stop still needs the preceding receipt. */
    public function testDrainKeepsItsPortionsAndSleepsWhileTheSourceOwesAnAnswer(): void
    {
        $this->setUpDrain();
        $this->owner($this->leader);
        for ($index = 1; $index <= 40; ++$index) {
            $this->local('plain', (string)$index);
        }
        $this->mesh->placementReadings['b'] = $this->mesh->placementReadings['c'] = NodePlacementReading::Blocked;
        $this->block();
        $now = hrtime(true) / 1e9 + 60.0;
        new ReflectionProperty($this->leader, 'tickNow')->setValue($this->leader, $now);
        $this->leader->attachEventLoop($this->loop);
        $this->begin();
        $this->leader->dispatchReady();
        self::assertSame(32, $this->report()->total);
        self::assertTrue($this->leader->hasReadyWork());
        $this->dispatchDrain();
        $partial = $this->report();
        self::assertSame(['partial', 40, 0], [$partial->status, $partial->total, $partial->moved]);
        self::assertSame(array_fill(0, 40, 'no_destination'), array_column($partial->remaining, 'reason'));
        self::assertSame($now + 5.0, $this->timer($this->leader, PlacementDuty::Drain, 'a')->at);
        self::assertNull($this->timer($this->leader, PlacementDuty::Retry, 'plain:1'));

        $this->mesh->placementReadings['b'] = NodePlacementReading::Open;
        $this->leader->notePlacementOpen('b', $now);
        $this->leader->dispatchReady();
        self::assertTrue($this->leader->hasReadyWork());
        $this->dispatchDrain();
        self::assertSame([['plain', '1']], $this->executor->revoked);
        $first = $this->starts()[0][1];
        $receipt = null;
        $this->onWrite = static function (PeerNodeDrainDTO $request, Closure $answer) use (&$receipt): void {
            if ($request->entry?->state === 'moved') {
                $receipt = $answer;
            } else {
                $answer();
            }
        };
        $this->topics->change('b', new HostedAgentsChange(
            new PeerPlacedAgentEntry('plain', '1', $first->placementId, PlacementState::Started, workerStarted: true),
        ));
        $this->dispatchDrain();
        self::assertInstanceOf(Closure::class, $receipt);
        self::assertSame(1, $this->report()->moved);
        $this->mesh->placementReadings['c'] = NodePlacementReading::Open;
        $this->leader->noteNodeOnline('c', $now);
        $this->dispatchDrain();
        self::assertCount(1, $this->starts());
        $receipt();
        self::assertCount(1, $this->executor->revoked);
        $this->dispatchDrain();
        self::assertSame([['plain', '1'], ['plain', '2']], $this->executor->revoked);
        self::assertCount(2, $this->starts());
        $this->onWrite = null;
        for ($index = 2; $index <= 40; ++$index) {
            self::assertCount($index, $this->starts());
            [$node, $start] = $this->starts()[$index - 1];
            self::assertSame((string)$index, $start->agentIndex);
            $this->topics->change($node, new HostedAgentsChange(
                new PeerPlacedAgentEntry('plain', (string)$index, $start->placementId, PlacementState::Started, workerStarted: true),
            ));
            $this->dispatchDrain();
        }
        self::assertSame(['complete', 40, []], [$this->report()->status, $this->report()->moved, $this->report()->remaining]);
        self::assertCount(40, $this->executor->revoked);
        self::assertNull($this->timer($this->leader, PlacementDuty::Drain, 'a'));
    }

    /** @param bool $manual Whether the due retry runs on a supplied tick or a native notification */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testDrainRetainsItsDeadlineAcrossRegistrationFailureAndRebinding(bool $manual): void
    {
        $this->setUpDrain();
        $this->owner($this->leader);
        $this->local('busy');
        $this->local('pinned');
        $this->executor->busyUntilMs = 456;
        $this->block();
        $now = hrtime(true) / 1e9 - 60.0;
        $clock = new ReflectionProperty($this->leader, 'tickNow');
        $clock->setValue($this->leader, $now);
        $arms = 0;
        $first = $this->registrationLoop(1, $arms);
        $this->leader->attachEventLoop($first);
        $this->begin();
        $this->dispatchDrain();
        self::assertSame(2, $arms);
        $wait = $this->timer($this->leader, PlacementDuty::Drain, 'a');
        self::assertSame($now + 5.0, $wait->handle->getDeadline());
        $old = new ReflectionProperty(EventLoopTimer::class, 'callback')->getValue($wait->handle);
        $this->leader->detachEventLoop();
        self::assertNull($wait->handle);
        $clock->setValue($this->leader, $now + 4.0);
        $this->leader->attachEventLoop($this->loop);
        $this->dispatchDrain();
        $old();
        self::assertFalse($this->leader->hasReadyWork());
        self::assertSame($now + 5.0, $wait->handle->getDeadline());
        $before = $this->report();
        self::assertSame(['busy', 'pinned'], array_column($before->remaining, 'reason'));
        $this->leader->tick($now + 4.99);
        self::assertEquals($before, $this->report());
        $clock->setValue($this->leader, $wait->at);
        if ($manual) {
            $this->leader->tick($wait->at);
        } else {
            $this->loop->tick();
            self::assertTrue($this->leader->hasReadyWork());
            self::assertEquals($before, $this->report());
        }
        $this->dispatchDrain();
        $after = $this->report();
        self::assertSame($before->version + 3, $after->version);
        self::assertSame(['busy', 'pinned'], array_column($after->remaining, 'reason'));
        self::assertSame([], $this->executor->revoked);
        $again = $this->timer($this->leader, PlacementDuty::Drain, 'a');
        self::assertSame($now + 10.0, $again->at);
        $retired = new ReflectionProperty(EventLoopTimer::class, 'callback')->getValue($again->handle);
        $this->leadership->quorum = false;
        $this->leader->reconcileAuthority();
        self::assertNull($this->timer($this->leader, PlacementDuty::Drain, 'a'));
        $this->leadership->quorum = true;
        $this->leader->reconcileAuthority();
        $this->dispatchDrain();
        $retired();
        self::assertFalse($this->leader->hasReadyWork());
        self::assertNotSame($again, $this->timer($this->leader, PlacementDuty::Drain, 'a'));
        self::assertEquals($after, $this->report());
        $this->executor->busyUntilMs = null;
        $clock->setValue($this->leader, $again->at);
        $this->leader->tick($again->at);
        $this->dispatchDrain();
        self::assertSame([['busy', null]], $this->executor->revoked);
        self::assertCount(1, $this->starts());
        self::assertNull($this->timer($this->leader, PlacementDuty::Drain, 'a'));
    }

    public function testDetachRebindRetainsDueAndRejectsAnEscapedOldCallback(): void
    {
        [$placement] = $this->leader();
        (new ReflectionProperty($placement, 'tickNow'))->setValue($placement, hrtime(true) / 1e9 + 100.0);
        $placement->registry()->put(new PlacementRecord('render', '1', null, PlacementState::Failed));
        $placement->attachEventLoop($this->loop);
        $placement->dispatchReady();
        $timer = $this->timer($placement, PlacementDuty::Retry, 'render:1');
        $callback = new ReflectionProperty(EventLoopTimer::class, 'callback')->getValue($timer->handle);
        $due = $timer->at;
        $placement->detachEventLoop();
        $this->assertNull($timer->handle);
        $placement->attachEventLoop($this->loop);
        $placement->dispatchReady();
        $this->loop->tick();
        $placement->dispatchReady();
        $callback();
        $this->assertSame($due, $timer->handle?->getDeadline());
        $this->assertFalse($placement->hasReadyWork());
    }

    public function testNativeHandlesDoNotRetainAnAbandonedOwner(): void
    {
        $placement = new ClusterPlacement('host', new NativePlacementMesh(), new NativePlacementExecutor());
        PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('render', '1', new PlacementId('leader', 0, 1)));
        $placement->noteNodeOffline('leader', hrtime(true) / 1e9);
        $placement->attachEventLoop($this->loop);
        $weak = WeakReference::create($placement);
        unset($placement);
        gc_collect_cycles();
        $this->assertNull($weak->get(), 'Only process-local weak generation callbacks may reach a detached owner');
    }

    public function testAnEarlierHostedPictureCannotBorrowAReentrantSessionsCutoff(): void
    {
        [$placement, $mesh, , $topics] = $this->leader(withTopics: true, rejoinStops: true);
        $topics->hosted('host', new HostedAgentsPicture([], null));
        $placement->tick(1000.0);
        $placement->placeAgentOnNode('render', 'missing', 'host');
        $original = $placement->registry()->get('render:missing');
        $placement->registry()->put(new PlacementRecord('render', 'wrong', 'elsewhere', PlacementState::Started));
        $mesh->send = static function (string $node, PeerDTO $frame) use ($placement, $mesh, $topics): void {
            if ($frame instanceof PeerStopAgentDTO) {
                $mesh->send = null;
                $placement->noteNodeOffline($node, 1000.0);
                $placement->noteNodeOnline($node, 1000.0);
                $topics->reconnect($node);
            }
        };

        $topics->hosted('host', new HostedAgentsPicture([
            new PeerPlacedAgentEntry('render', 'wrong', new PlacementId('leader', 1, 1), PlacementState::Started),
        ], null));
        $placement->tick(1000.0);
        self::assertSame($original, $placement->registry()->get('render:missing'));
        $mesh->capabilities['host'] = [];
        $topics->hosted('host', new HostedAgentsPicture([], null));
        $placement->tick(1000.0);
        self::assertSame('leader', $placement->registry()->get('render:missing')?->nodeId);
    }

    public function testSynchronousStartedStatusIsNotOverwrittenByTheReturningPlacementSend(): void
    {
        [$placement, $mesh] = $this->leader();
        $mesh->send = static function (string $node, PeerDTO $frame) use ($placement): void {
            if ($frame instanceof PeerPlaceAgentDTO) {
                $placement->onAgentStatus($node, PeerAgentStatusDTO::started(
                    $frame->agentType, $frame->agentIndex, 1, $frame->placementId, $frame->placementId->term,
                ));
            }
        };
        $placement->attachEventLoop($this->loop);
        $placement->placeAgentOnNode('render', 'sync', 'host');
        $placement->dispatchReady();
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:sync')?->state);
        $this->assertFalse($placement->hasReadyWork());
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testOnlyThePublishedOrderThatKeepsItsBindingCanReachItsHost(bool $rebind, bool $remote): void
    {
        [$placement, $mesh, $executor] = $this->leader();
        $placement->attachEventLoop($this->loop);
        $newLoop = new EventLoop();
        $this->registrationLoops[] = $newLoop;
        $target = $remote ? 'host' : 'leader';
        $order = null;
        $placement->setHoldWake(static function (?string $agentId) use ($placement, $target, $rebind, $newLoop, &$order): void {
            if ($agentId !== 'render:9' || $placement->registry()->get($agentId)?->state !== PlacementState::Placing) {
                return;
            }
            $order = $placement->registry()->get($agentId)->placementId;
            if ($rebind) {
                $placement->attachEventLoop($newLoop);
            } else {
                $placement->stopAgentOnNode('render', '9', $target);
            }
        });
        $placement->placeAgentOnNode('render', '9', $target);

        self::assertNotNull($order);
        self::assertSame([], $executor->executed);
        self::assertSame([], array_filter(array_column($mesh->sent, 1), static fn (PeerDTO $frame): bool => $frame instanceof PeerPlaceAgentDTO));
        $record = $placement->registry()->get('render:9');
        self::assertSame($order, $record?->placementId);
        self::assertSame($rebind ? PlacementState::Failed : PlacementState::Stopped, $record->state);
        self::assertSame($rebind ? $target : null, $record->nodeId);
        self::assertSame($rebind ? [] : [['render', '9']], $executor->revoked);
        $retry = $this->timer($placement, PlacementDuty::Retry, 'render:9');
        if ($rebind) {
            self::assertNotNull($retry?->handle);
        } else {
            self::assertNull($retry);
        }
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testUnsentPeerOrderAnswersThroughItsNewBinding(bool $failFirstArm, bool $cancelDuringArm): void
    {
        [$placement, $mesh, $executor] = $this->leader();
        $mesh->online = ['host'];
        $placement->attachEventLoop($this->loop);
        new ReflectionProperty($placement, 'tickNow')->setValue($placement, 10.0);
        $arms = 0;
        $newLoop = TimerRegistrationFixture::loop(static function () use ($placement, $failFirstArm, $cancelDuringArm, &$arms): void {
            if (++$arms === 1 && $failFirstArm) {
                if ($cancelDuringArm) {
                    $placement->stopAgentOnNode('render', '9', null);
                }
                throw new RuntimeException('Retry timer temporarily unavailable');
            }
        });
        $this->registrationLoops[] = $newLoop;
        $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Placing));
        $mesh->receivePlacementRequest($placement, 'observer', new PeerPlacementRequestDTO('render', '9', 1));
        $placement->registry()->forget('render:9');
        $placement->setHoldWake(static function (?string $agentId) use ($placement, $newLoop): void {
            if ($agentId === 'render:9' && $placement->registry()->get($agentId)?->state === PlacementState::Placing) {
                $placement->attachEventLoop($newLoop);
            }
        });
        $immediate = new FakePlacementVerdictSink();
        if ($cancelDuringArm) {
            $registered = new FakePlacementVerdictSink();
            Hilos::$cluster = new ClusterContext();
            Hilos::$cluster->registerPlacementVerdictSink($registered);
        }
        try {
            $placement->requirePlacement('render', '9', $immediate);
            self::assertSame([], $executor->executed);
            self::assertSame([], array_filter(array_column($mesh->sent, 1),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerPlaceAgentDTO));
            $retry = $this->timer($placement, PlacementDuty::Retry, 'render:9');
            if ($cancelDuringArm) {
                self::assertSame(PlacementState::Stopped, $placement->registry()->get('render:9')?->state);
                self::assertNull($retry);
                self::assertSame([], $immediate->notPlaced);
                self::assertCount(1, $registered->notPlaced);
            } else {
                $failed = $placement->registry()->get('render:9');
                self::assertSame(PlacementState::Failed, $failed?->state);
                self::assertSame(15.0, $retry?->handle?->getDeadline());
                self::assertSame([['render', '9', "failed: {$failed->reason}"]], $immediate->notPlaced);
            }
            self::assertSame($failFirstArm && !$cancelDuringArm ? 2 : 1, $arms);
            self::assertCount(1, $mesh->outcomes);
            $verdict = $mesh->outcomes[0][1]->reply;
            self::assertInstanceOf(PeerPlacementVerdictDTO::class, $verdict);
            self::assertSame(PlacementState::Failed, $verdict->state);
            self::assertSame($cancelDuringArm ? 'placement canceled' : $failed->reason, $verdict->reason);
        } finally {
            Hilos::$cluster = null;
        }
    }

    #[TestWith([true, false])]
    #[TestWith([true, true])]
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    public function testAReentrantRetryRegistrationCannotResumeAnOldSelection(bool $cancel, bool $failArm): void
    {
        [$placement, $mesh, $executor] = $this->leader();
        $mesh->online = [];
        $duringRetry = false;
        $newRefusal = $newTimer = null;
        $eventLoop = new ReflectionProperty($placement, 'eventLoop');
        $loop = $this->loop;
        $registration = TimerRegistrationFixture::loop(function () use (
            $placement, $cancel, $failArm, $eventLoop, $loop, &$duringRetry, &$newRefusal, &$newTimer,
        ): void {
            if (!$duringRetry) {
                return;
            }
            $duringRetry = false;
            if ($cancel) {
                $placement->stopAgentOnNode('render', '9', null);
            } else {
                $registering = $eventLoop->getValue($placement);
                $eventLoop->setValue($placement, $loop);
                try {
                    $placement->placeAgentOnBestNode('render', '9');
                } finally {
                    $eventLoop->setValue($placement, $registering);
                }
                $newRefusal = $placement->placementRefusals()[0];
                $newTimer = $this->timer($placement, PlacementDuty::Retry, 'render:9');
            }
            if ($failArm) {
                throw new RuntimeException('Retry timer temporarily unavailable');
            }
        });
        $this->registrationLoops[] = $registration;
        $placement->attachEventLoop($loop);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $placement->placeAgentOnBestNode('render', '9');
        $waiting = $placement->registry()->get('render:9');
        $firstRefusal = $placement->placementRefusals()[0];
        $loop->tick();
        $eventLoop->setValue($placement, $registration);
        $duringRetry = true;
        $clock->setValue($placement, 15.0);
        $placement->dispatchReady();

        self::assertFalse($duringRetry);
        self::assertSame([], $executor->executed);
        if ($cancel) {
            self::assertSame(PlacementState::Stopped, $placement->registry()->get('render:9')?->state);
            self::assertNull($this->timer($placement, PlacementDuty::Retry, 'render:9'));
        } else {
            self::assertSame($waiting, $placement->registry()->get('render:9'));
            self::assertNotSame($firstRefusal, $newRefusal);
            self::assertSame([$newRefusal], $placement->placementRefusals());
            self::assertSame($newTimer, $this->timer($placement, PlacementDuty::Retry, 'render:9'));
            self::assertSame(20.0, $newTimer?->handle?->getDeadline());
        }
    }

    public function testTheFinalRegistrationCannotRetireAnEqualDeadlineWithANewRefusal(): void
    {
        [$placement, $mesh] = $this->leader();
        $mesh->online = [];
        $arms = 0;
        $newRefusal = null;
        $eventLoop = new ReflectionProperty($placement, 'eventLoop');
        $loop = $this->loop;
        $registration = TimerRegistrationFixture::loop(static function () use ($placement, $eventLoop, $loop, &$arms, &$newRefusal): never {
            if (++$arms === 3) {
                $registering = $eventLoop->getValue($placement);
                $eventLoop->setValue($placement, $loop);
                try {
                    $placement->placeAgentOnBestNode('render', '9');
                    $newRefusal = $placement->placementRefusals()[0];
                } finally {
                    $eventLoop->setValue($placement, $registering);
                }
            }
            throw new RuntimeException('Retry timer temporarily unavailable');
        });
        $this->registrationLoops[] = $registration;
        $placement->attachEventLoop($registration);
        new ReflectionProperty($placement, 'tickNow')->setValue($placement, 10.0);
        try {
            $placement->placeAgentOnBestNode('render', '9');
            self::fail('The registering caller receives the first error');
        } catch (PlacementRetryRegistrationException $error) {
            self::assertSame('Retry timer temporarily unavailable', $error->getPrevious()->getPrevious()?->getMessage());
        }
        $waiting = $placement->registry()->get('render:9');
        $firstRefusal = $placement->placementRefusals()[0];
        $timer = $this->timer($placement, PlacementDuty::Retry, 'render:9');
        self::assertSame(2, $arms);
        self::assertNotNull($timer);
        $placement->dispatchReady();
        $placement->dispatchReady();
        self::assertSame(3, $arms);
        self::assertSame($waiting, $placement->registry()->get('render:9'));
        self::assertNotSame($firstRefusal, $newRefusal);
        self::assertSame([$newRefusal], $placement->placementRefusals());
        self::assertSame($timer, $this->timer($placement, PlacementDuty::Retry, 'render:9'));
        self::assertSame(15.0, $timer->handle?->getDeadline());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFinalRegistrationFailureFinishesTheWaitingVerdictAfterRetiringTheDuty(bool $readBeforeNext): void
    {
        [$placement, $mesh] = $this->leader();
        $mesh->online = [];
        $arms = 0;
        $loop = $this->registrationLoop(6, $arms);
        $placement->attachEventLoop($loop);
        new ReflectionProperty($placement, 'tickNow')->setValue($placement, 10.0);
        $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Placing));
        $placement->requirePlacement('render', '9');
        $mesh->receivePlacementRequest($placement, 'observer', new PeerPlacementRequestDTO('render', '9', 1));
        $placement->registry()->forget('render:9');
        $placement->dispatchReady();

        $guard = null;
        $sink = $this->createMock(PlacementVerdictSink::class);
        $sink->expects($this->once())->method('onAgentNotPlaced')->willReturnCallback(
            static function (string $type, string $index, string $reason, mixed $recovery, Closure $current) use (&$guard): void {
                $guard = $current;
                self::assertTrue($current());
            },
        );
        $previous = Hilos::$cluster;
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerPlacementVerdictSink($sink);
        try {
            try {
                $placement->placeAgentOnBestNode('render', '9');
                self::fail('The direct selection should report the failed timer registration');
            } catch (PlacementRetryRegistrationException) {
                self::assertSame(2, $arms);
            }
            $waiting = $placement->registry()->get('render:9');
            $placement->dispatchReady();
            self::assertSame([], $mesh->outcomes);
            $placement->dispatchReady();
            self::assertSame(3, $arms);
            self::assertNull($this->timer($placement, PlacementDuty::Retry, 'render:9'));
            self::assertSame($waiting, $placement->registry()->get('render:9'));
            self::assertCount(1, $mesh->outcomes);
            self::assertSame(PlacementState::Unplaced, $mesh->outcomes[0][1]->reply->state);
            if ($readBeforeNext) {
                self::assertTrue($guard());
            }
            $mesh->receivePlacementRequest($placement, 'next-observer', new PeerPlacementRequestDTO('render', '9', 1));
            if ($readBeforeNext) {
                self::assertFalse($guard());
            }
            $placement->dispatchReady();
            $placement->dispatchReady();
            self::assertSame(6, $arms);
            self::assertNull($this->timer($placement, PlacementDuty::Retry, 'render:9'));
            self::assertSame($waiting, $placement->registry()->get('render:9'));
            self::assertCount(2, $mesh->outcomes);
            self::assertFalse($guard());
        } finally {
            Hilos::$cluster = $previous;
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheLastRegistrationArmDeliversTheRemainingVerdict(bool $lastFails): void
    {
        [$placement, $mesh] = $this->leader();
        $mesh->online = ['host'];
        $arms = 0;
        $registration = $this->registrationLoop($lastFails ? 3 : 2, $arms);
        $placement->attachEventLoop($this->loop);
        new ReflectionProperty($placement, 'tickNow')->setValue($placement, 10.0);
        $placement->placeAgentOnNode('render', '9', 'host');
        $order = $placement->registry()->get('render:9')->placementId;
        $placement->requirePlacement('render', '9');
        $mesh->receivePlacementRequest($placement, 'observer', new PeerPlacementRequestDTO('render', '9', 1));
        $sink = $this->createMock(PlacementVerdictSink::class);
        $sink->expects($this->once())->method('onAgentNotPlaced')->willReturnCallback(static function () use ($placement, $registration): void {
            $record = $placement->registry()->get('render:9');
            new ReflectionProperty($placement, 'eventLoop')->setValue($placement, $registration);
            try {
                new ReflectionMethod($placement, 'beginRetry')->invoke($placement, $record, 10.0, 'periodic');
                self::fail('The next logical Retry is awaiting its last registration');
            } catch (PlacementRetryRegistrationException) {
            }
        });
        $previous = Hilos::$cluster;
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerPlacementVerdictSink($sink);
        try {
            $placement->onAgentStatus('host', PeerAgentStatusDTO::failed('render', '9', 'no worker', placementId: $order, authorityTerm: 1));
            $record = $placement->registry()->get('render:9');
            self::assertSame([], $mesh->outcomes);
            for ($pass = 0; $pass < 4; ++$pass) {
                $placement->dispatchReady();
            }
            self::assertSame(3, $arms);
            self::assertCount(1, $mesh->outcomes);
            self::assertSame(PlacementState::Failed, $mesh->outcomes[0][1]->reply->state);
            self::assertSame($record, $placement->registry()->get('render:9'));
            self::assertSame($order, $record->placementId);
            self::assertSame($lastFails ? null : 15.0, $this->timer($placement, PlacementDuty::Retry, 'render:9')?->at);
        } finally {
            Hilos::$cluster = $previous;
        }
    }

    public function testReboundLocalFailureKeepsTheImmediateSinkAndTheOriginalError(): void
    {
        [$placement, $mesh, $executor] = $this->leader();
        $placement->attachEventLoop($this->loop);
        new ReflectionProperty($placement, 'tickNow')->setValue($placement, 10.0);
        $arms = 0;
        $newLoop = $this->registrationLoop(1, $arms);
        $failure = new EventLoopException('Local start could not be scheduled');
        $root = new FakePlacementVerdictSink();
        $immediate = $this->createMock(PlacementVerdictSink::class);
        $guard = null;
        $immediate->expects($this->once())->method('onAgentNotPlaced')->willReturnCallback(
            static function (string $type, string $index, string $reason, mixed $recovery, Closure $current) use ($failure, &$guard): void {
                self::assertSame(['render', '9', "failed: {$failure->getMessage()}"], [$type, $index, $reason]);
                self::assertTrue($current());
                $guard = $current;
            },
        );
        $executor->executing = static function () use ($placement, $newLoop, $failure): never {
            $placement->attachEventLoop($newLoop);
            throw $failure;
        };
        $previousCluster = Hilos::$cluster;
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerPlacementVerdictSink($root);
        try {
            try {
                $placement->requirePlacement('render', '9', $immediate);
                self::fail('The direct asking caller still receives the executor error');
            } catch (EventLoopException $error) {
                self::assertSame($failure, $error);
            }
            self::assertSame([], $root->notPlaced);
            self::assertSame(2, $arms);
            self::assertSame(15.0, $this->timer($placement, PlacementDuty::Retry, 'render:9')?->handle?->getDeadline());
            $executor->executing = null;
            $placement->placeAgentOnNode('render', '9', 'leader');
            self::assertFalse($guard());

            $mesh->online = ['host'];
            $placement->requirePlacement('render', '10', $immediate);
            $late = $placement->registry()->get('render:10');
            self::assertNotNull($late?->placementId);
            $placement->onAgentStatus('host', PeerAgentStatusDTO::failed('render', '10', 'no worker',
                placementId: $late->placementId, authorityTerm: $late->placementId->term));
            self::assertSame([['render', '10', 'failed: no worker']], $root->notPlaced);
        } finally {
            Hilos::$cluster = $previousCluster;
        }
    }

    #[TestWith([null])]
    #[TestWith([EventLoopException::class])]
    #[TestWith([NoSuitableWorkerException::class])]
    #[TestWith([AgentNotLinkedToWorkerException::class])]
    public function testPeriodicResultAnswersTheAskAlreadyWaitingForRetry(?string $failureClass): void
    {
        [$placement, $mesh, $executor] = $this->leader();
        $mesh->online = ['host'];
        $placement->attachEventLoop($this->loop);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Placing));
        $mesh->receivePlacementRequest($placement, 'observer', new PeerPlacementRequestDTO('render', '9', 1));
        $placement->registry()->put(new PlacementRecord('render', '9', null, PlacementState::Failed));
        $mesh->online = [];
        $placement->dispatchReady();
        $timer = $this->timer($placement, PlacementDuty::Retry, 'render:9');
        self::assertSame(15.0, $timer?->at);
        self::assertSame([], $mesh->outcomes);
        $failure = match ($failureClass) {
            EventLoopException::class => new EventLoopException('No worker is ready'),
            NoSuitableWorkerException::class => new NoSuitableWorkerException('regular', false),
            AgentNotLinkedToWorkerException::class => new AgentNotLinkedToWorkerException('render:9'),
            null => null,
        };
        $issued = null;
        if ($failure !== null) {
            $mesh->online = ['leader'];
            $executor->executing = static function () use ($placement, $failure, &$issued): never {
                $issued = $placement->registry()->get('render:9')->placementId;
                throw $failure;
            };
        }
        $clock->setValue($placement, 15.0);
        $this->loop->tick();
        $placement->dispatchReady();
        self::assertCount(1, $mesh->outcomes);
        $result = $placement->registry()->get('render:9');
        self::assertSame($failure === null ? PlacementState::Unplaced : PlacementState::Failed, $mesh->outcomes[0][1]->reply->state);
        self::assertSame($issued, $result?->placementId);
        self::assertSame($result->reason, $mesh->outcomes[0][1]->reply->reason);
        $retry = $this->timer($placement, PlacementDuty::Retry, 'render:9');
        self::assertSame(20.0, $retry?->at);
        $placement->dispatchReady();
        self::assertSame($retry, $this->timer($placement, PlacementDuty::Retry, 'render:9'));
        self::assertCount(1, $mesh->outcomes);
        self::assertSame($failure === null ? [] : [['render', '9']], $executor->executed);
    }

    #[TestWith(['rebind'])]
    #[TestWith(['replacement'])]
    #[TestWith(['authority loss'])]
    public function testSynchronousLocalCancellationSettlesItsExactStopAfterRebind(string $change): void
    {
        [$placement, $mesh, $executor] = $this->leader();
        $executor->waitsForWorker = true;
        $placement->placeAgentOnNode('render', '7', 'leader');
        $order = $placement->registry()->get('render:7')->placementId;
        $placement->requirePlacement('render', '7');
        $mesh->receivePlacementRequest($placement, 'old', new PeerPlacementRequestDTO('render', '7', 1));
        $next = new EventLoop();
        $this->registrationLoops[] = $next;
        $first = new RuntimeException('The local cancellation sink failed');
        $sink = $this->createMock(PlacementVerdictSink::class);
        $sink->expects($this->once())->method('onAgentNotPlaced')->willReturnCallback(
            static function () use ($placement, $next, $mesh, $first): never {
                $placement->attachEventLoop($next);
                $mesh->receivePlacementRequest($placement, 'new', new PeerPlacementRequestDTO('render', '7', 1));
                throw $first;
            },
        );
        $cluster = Hilos::$cluster;
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerPlacementVerdictSink($sink);
        $confirmed = [];
        $executor->revoking = static function () use ($placement, $mesh, $executor, $change): void {
            $executor->revoking = null;
            $executor->waitsForWorker = false;
            if ($change === 'authority loss') {
                $placement->onLostLeadership();
            } elseif ($change === 'replacement') {
                $placement->stopAgentOnNode('render', '7', 'leader');
                $mesh->receivePlacementRequest($placement, 'latest', new PeerPlacementRequestDTO('render', '7', 1));
            }
        };
        $raised = null;
        $placement->setHoldWake(static function (?string $id) use ($placement, &$confirmed, &$raised): void {
            if ($id === 'render:7') {
                $current = $placement->registry()->get($id);
                if ($current?->state === PlacementState::Stopped && $current->nodeId === null) {
                    $confirmed[] = $current->placementId;
                }
            }
            if ($id === 'render:retry' && $placement->registry()->get($id)?->state === PlacementState::Placing) {
                try {
                    $placement->stopAgentOnNode('render', '7', 'leader');
                } catch (RuntimeException $error) {
                    $raised = $error;
                }
            }
        });
        try {
            $clock = new ReflectionProperty($placement, 'tickNow');
            $clock->setValue($placement, 10.0);
            $placement->attachEventLoop($this->loop);
            $placement->registry()->put(new PlacementRecord('render', 'retry', null, PlacementState::Failed));
            $placement->dispatchReady();
            $clock->setValue($placement, 15.0);
            $this->loop->tick();
            $placement->dispatchReady();

            self::assertSame($first, $raised);
            self::assertFalse($placement->hasPendingLocalStop('render:7'));
            self::assertCount($change === 'replacement' ? 3 : 2, $mesh->outcomes);
            self::assertSame('old', $mesh->outcomes[0][0]);
            self::assertSame('placement canceled', $mesh->outcomes[0][1]->reply->reason);
            self::assertSame('new', $mesh->outcomes[1][0]);
            if ($change === 'authority loss') {
                self::assertSame([], $confirmed);
                self::assertNull($placement->registry()->get('render:7'));
                self::assertSame(DeliveryRefusalReason::NotLeader, $mesh->outcomes[1][1]->reason);
                self::assertSame([['render', '7']], $executor->executed);
                return;
            }
            self::assertSame([$order], $confirmed);
            $outcome = $mesh->outcomes[1][1];
            if ($change === 'replacement') {
                self::assertSame('placement canceled', $outcome->reply->reason);
                self::assertSame('latest', $mesh->outcomes[2][0]);
                $outcome = $mesh->outcomes[2][1];
            }
            self::assertSame(PlacementState::Started, $outcome->reply->state);
            self::assertSame([['render', '7'], ['render', '7']], $executor->executed);
        } finally {
            Hilos::$cluster = $cluster;
        }
    }

    #[TestWith(['equal waiting'])]
    #[TestWith(['refused'])]
    #[TestWith(['rebind'])]
    #[TestWith(['retry'])]
    public function testTheCurrentNegativeDecisionAnswersTheRemainingAsker(string $change): void
    {
        [$placement, $mesh] = $this->leader();
        $mesh->online = ['host'];
        $placement->attachEventLoop($this->loop);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $placement->placeAgentOnNode('render', '9', 'host');
        $order = $placement->registry()->get('render:9')?->placementId;
        $placement->requirePlacement('render', '9');
        $mesh->receivePlacementRequest($placement, 'observer', new PeerPlacementRequestDTO('render', '9', 1));
        $mesh->online = [];

        $nextLoop = new EventLoop();
        $guard = null;
        $waiting = null;
        $sink = $this->createMock(PlacementVerdictSink::class);
        $sink->expects($this->once())->method('onAgentNotPlaced')->willReturnCallback(
            static function (string $type, string $index, string $reason, mixed $recovery, Closure $current) use (
                $placement, $change, $nextLoop, &$guard, &$waiting,
            ): void {
                $guard = $current;
                self::assertSame('failed: no worker', $reason);
                if ($change === 'refused') {
                    $placement->registry()->put(new PlacementRecord($type, $index, null, PlacementState::Refused));
                }
                if ($change === 'equal waiting') {
                    $placement->placeAgentOnBestNode($type, $index);
                    $waiting = $placement->registry()->get('render:9');
                    $diagnosis = $placement->placementRefusals()[0];
                    $placement->placeAgentOnBestNode($type, $index);
                    self::assertSame($waiting, $placement->registry()->get('render:9'));
                    self::assertNotSame($diagnosis, $placement->placementRefusals()[0]);
                } elseif ($change === 'retry') {
                    $waiting = $placement->registry()->get('render:9');
                    $diagnosis = $placement->placementRefusals()[0];
                    $duties = new ReflectionProperty($placement, 'timers');
                    $previousRetry = $duties->getValue($placement)[PlacementDuty::Retry->value]['render:9'];
                    $nextRetry = new ReflectionMethod($placement, 'beginRetry')->invoke($placement, $waiting, 10.0, 'periodic');
                    self::assertNotSame($previousRetry, $nextRetry);
                    self::assertSame($previousRetry->at, $nextRetry->at);
                    self::assertSame($waiting, $placement->registry()->get('render:9'));
                    self::assertSame($diagnosis, $placement->placementRefusals()[0]);
                } else {
                    $placement->attachEventLoop($nextLoop);
                }
            },
        );
        $previous = Hilos::$cluster;
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerPlacementVerdictSink($sink);
        try {
            $placement->onAgentStatus('host', PeerAgentStatusDTO::failed('render', '9', 'no worker', placementId: $order, authorityTerm: 1));
            self::assertFalse($guard());
            self::assertSame([], $mesh->outcomes);
            $placement->dispatchReady();
            self::assertCount(1, $mesh->outcomes);
            $verdict = $mesh->outcomes[0][1]->reply;
            self::assertInstanceOf(PeerPlacementVerdictDTO::class, $verdict);
            self::assertSame(match ($change) {
                'equal waiting' => PlacementState::Unplaced,
                'refused' => PlacementState::Refused,
                default => PlacementState::Failed,
            }, $verdict->state);
            if ($waiting !== null) {
                self::assertSame($waiting, $placement->registry()->get('render:9'));
            }
            $placement->dispatchReady();
            self::assertCount(1, $mesh->outcomes);
        } finally {
            Hilos::$cluster = $previous;
            $placement->detachEventLoop();
            $nextLoop->close();
        }
    }

    #[TestWith(['replacement'])]
    #[TestWith(['session departure'])]
    #[TestWith(['leadership loss'])]
    #[TestWith(['same diagnosis'])]
    public function testTheLocalDiagnosisCanChangeWhatTheNextPlacementAskerIsOwed(string $change): void
    {
        [$placement, $mesh] = $this->leader();
        $mesh->online = ['host', 'new-host'];
        $mesh->capabilities['new-host'] = ['slots=10'];
        $placement->attachEventLoop($this->loop);
        new ReflectionProperty($placement, 'tickNow')->setValue($placement, 10.0);
        $placement->placeAgentOnNode('render', '9', 'host');
        $order = $placement->registry()->get('render:9')->placementId;
        $placement->requirePlacement('render', '9');

        $identity = NodeIdentity::of('leader', 'Leader', NodeRole::Master, []);
        $server = new PeerServer('127.0.0.1', 0, $identity, [], PeerTestTls::unread(), PeerTestMarkers::shared());
        $session = new PeerNodeSession($server, 'departing-observer', 'current', 'start', static function (): void {});
        $departingOutcomes = [];
        $departing = new PeerRequestReply(static function (PeerRequestOutcome $outcome) use (&$departingOutcomes): void {
            $departingOutcomes[] = $outcome;
        }, $session->deferredReplies);
        $ask = new PeerPlacementRequestDTO('render', '9', 1);
        $placement->onPlacementRequest($session->nodeId, $ask, $departing);
        $departing->returned();
        $mesh->receivePlacementRequest($placement, 'observer', $ask);

        $guard = null;
        $sink = $this->createMock(PlacementVerdictSink::class);
        $sink->expects($this->once())->method('onAgentNotPlaced')->willReturnCallback(
            static function (string $type, string $index, string $reason, mixed $recovery, Closure $current) use (
                $placement, $session, $change, &$guard,
            ): void {
                self::assertSame(['render', '9', 'failed: no worker'], [$type, $index, $reason]);
                self::assertTrue($current());
                $guard = $current;
                if ($change === 'leadership loss') {
                    $placement->onLostLeadership();
                } elseif ($change !== 'same diagnosis') {
                    if ($change === 'session departure') {
                        $session->releaseDeferredReplies();
                    }
                    $placement->placeAgentOnNode('render', '9', 'new-host');
                }
            },
        );
        $previousCluster = Hilos::$cluster;
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerPlacementVerdictSink($sink);
        try {
            $placement->onAgentStatus('host', PeerAgentStatusDTO::failed('render', '9', 'no worker',
                placementId: $order, authorityTerm: 1));
            self::assertNotNull($guard);
            self::assertSame($change === 'same diagnosis', $guard());
            if ($change === 'leadership loss') {
                self::assertCount(1, $mesh->outcomes);
                self::assertCount(1, $departingOutcomes);
                self::assertSame(DeliveryRefusalReason::NotLeader, $mesh->outcomes[0][1]->reason);
                self::assertSame(DeliveryRefusalReason::NotLeader, $departingOutcomes[0]->reason);
                return;
            }
            if ($change !== 'same diagnosis') {
                self::assertSame([], $mesh->outcomes);
                self::assertSame([], $departingOutcomes);
                $next = $placement->registry()->get('render:9');
                self::assertSame('new-host', $next?->nodeId);
                $placement->onAgentStatus('new-host', PeerAgentStatusDTO::started(
                    'render', '9', 3, $next->placementId, 1, workerStarted: true,
                ));
            }
            self::assertCount(1, $mesh->outcomes);
            self::assertCount($change === 'session departure' ? 0 : 1, $departingOutcomes);
            foreach ([$mesh->outcomes[0][1], ...$departingOutcomes] as $outcome) {
                self::assertSame(DeliveryOutcome::Done, $outcome->outcome);
                self::assertInstanceOf(PeerPlacementVerdictDTO::class, $outcome->reply);
                self::assertSame($change === 'same diagnosis' ? PlacementState::Failed : PlacementState::Started, $outcome->reply->state);
                self::assertSame($change === 'same diagnosis' ? 'no worker' : null, $outcome->reply->reason);
                self::assertSame($change === 'same diagnosis' ? null : 'new-host', $outcome->reply->nodeId);
            }
        } finally {
            Hilos::$cluster = $previousCluster;
        }
    }

    #[TestWith(['same refusal'])]
    #[TestWith(['other refusal'])]
    #[TestWith(['rebind'])]
    #[TestWith(['rebind', true])]
    public function testAWaitingNotificationKeepsItsOwnBasis(string $change, bool $named = false): void
    {
        [$placement, $mesh, $executor] = $this->leader(withTopics: true, rejoinStops: true);
        $placement->attachEventLoop($this->loop);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $mesh->capabilities['leader'] = [];
        $lost = new PlacementRecord('render', '9', 'host', PlacementState::Started, placementId: new PlacementId('former', 1, 21));
        if (!$named) {
            $placement->registry()->put($lost);
        }
        if (!$named) {
            $this->openReturningHost($placement, 'host', 10.0);
        }
        $waiting = $nested = $diagnosis = $retry = null;
        $newLoop = new EventLoop();
        $this->registrationLoops[] = $newLoop;
        $placement->setHoldWake(function (?string $agentId) use (
            $placement, $mesh, $change, $newLoop, $clock, &$waiting, &$nested, &$diagnosis, &$retry,
        ): void {
            if ($agentId !== 'render:9' || $waiting !== null || $placement->registry()->get($agentId)?->state !== PlacementState::Unplaced) {
                return;
            }
            $waiting = $placement->registry()->get($agentId);
            if ($change === 'rebind') {
                $placement->attachEventLoop($newLoop);
                return;
            }
            if ($change === 'other refusal') {
                $mesh->online = [];
            }
            $clock->setValue($placement, 11.0);
            $placement->placeAgentOnBestNode('render', '9');
            $nested = $placement->registry()->get($agentId);
            $diagnosis = $placement->placementRefusals()[0];
            $retry = $this->timer($placement, PlacementDuty::Retry, $agentId);
            $clock->setValue($placement, 10.0);
        });

        if ($named) {
            try {
                $placement->placeAgentOnNode('render', '9', 'leader');
                self::fail('The named target lacks capacity');
            } catch (PlacementCapabilityException $refusal) {
                self::assertSame('leader', $refusal->refusal->nodeId);
            }
        } else {
            FakePlacementMesh::hosted($placement, 'host', new HostedAgentsPicture([], null));
            $placement->dispatchReady();
        }

        self::assertNotNull($waiting);
        self::assertSame([], $executor->executed);
        if ($change === 'rebind') {
            self::assertSame($waiting, $placement->registry()->get('render:9'));
            self::assertSame([], $placement->placementRefusals());
            self::assertNull($this->timer($placement, PlacementDuty::Retry, 'render:9'));
            return;
        }
        self::assertSame($change === 'same refusal', $nested === $waiting);
        self::assertSame($nested, $placement->registry()->get('render:9'));
        self::assertSame([$diagnosis], $placement->placementRefusals());
        self::assertSame($retry, $this->timer($placement, PlacementDuty::Retry, 'render:9'));
        self::assertSame(16.0, $retry->at);
    }

    #[TestWith(['order'])]
    #[TestWith(['new attempt'])]
    #[TestWith(['lost authority'])]
    #[TestWith(['order', 1])]
    #[TestWith(['order', 1, true])]
    public function testAReboundExecutorFailureStillBelongsToTheExactLocalOrder(
        string $ownership, int $registrationFailures = 0, bool $nativeError = false,
    ): void
    {
        [$placement, $mesh, $executor] = $this->leader(withTopics: true, rejoinStops: true);
        $placement->attachEventLoop($this->loop);
        new ReflectionProperty($placement, 'tickNow')->setValue($placement, 10.0);
        $lost = new PlacementRecord('render', '9', 'host', PlacementState::Placing, placementId: new PlacementId('former', 1, 21));
        $placement->registry()->put($lost);
        $mesh->receivePlacementRequest($placement, 'caller', new PeerPlacementRequestDTO('render', '9', 1));
        $placement->registry()->put($lost->withState(PlacementState::Started));
        $this->openReturningHost($placement, 'host', 10.0);
        $cause = $nativeError ? new EventLoopException('Local start could not be scheduled') : new NoSuitableWorkerException('regular', false);
        $attempts = 0;
        $newLoop = $this->registrationLoop($registrationFailures, $attempts);
        $issued = $successor = null;
        $executor->executing = static function () use ($placement, $executor, $cause, $newLoop, $ownership, &$issued, &$successor): void {
            $issued = $placement->registry()->get('render:9');
            $executor->executing = null;
            $placement->attachEventLoop($newLoop);
            if ($ownership === 'new attempt') {
                $placement->placeAgentOnNode('render', '9', 'leader');
                $successor = $placement->registry()->get('render:9');
            } elseif ($ownership === 'lost authority') {
                $placement->onLostLeadership();
            }
            throw $cause;
        };
        try {
            FakePlacementMesh::hosted($placement, 'host', new HostedAgentsPicture([], null));
            $placement->dispatchReady();
            self::assertFalse($nativeError, 'The report should receive its original event loop error');
        } catch (EventLoopException $error) {
            self::assertSame($cause, $error);
        }

        if ($ownership !== 'order') {
            self::assertSame($successor, $placement->registry()->get('render:9'));
            self::assertSame([], $placement->placementRefusals());
            self::assertNull($this->timer($placement, PlacementDuty::Retry, 'render:9'));
            return;
        }
        $failed = $placement->registry()->get('render:9');
        self::assertSame(PlacementState::Failed, $failed?->state);
        self::assertSame($issued->placementId, $failed->placementId);
        self::assertSame('leader', $failed->nodeId);
        self::assertSame($cause->getMessage(), $failed->reason);
        self::assertSame($failed->reason, $placement->placementRefusals()[0]->reason);
        self::assertSame($registrationFailures + 1, $attempts);
        self::assertSame(15.0, $this->timer($placement, PlacementDuty::Retry, 'render:9')->handle->getDeadline());
        self::assertSame([['render', '9']], $executor->executed);
        self::assertSame([], $executor->revoked);
        $verdict = PeerPlacementVerdictDTO::notPlaced('render', '9', PlacementState::Failed, $failed->reason)->withAuthorityTerm(1);
        self::assertEquals([['caller', new PeerRequestOutcome(DeliveryOutcome::Done, reply: $verdict)]], $mesh->outcomes);
    }

    public function testNativeImportKeepsCancellationAheadOfOverdueFailoverAndHeldDemand(): void
    {
        $mesh = new NativePlacementMesh();
        $mesh->online = ['leader', 'reporter'];
        $executor = new NativePlacementExecutor();
        $placement = $this->owner(new ClusterPlacement('leader', $mesh, $executor));
        $past = hrtime(true) / 1e9 - 100.0;
        PlacementTopicsFixture::forPlacement($placement);
        $order = new PlacementId('old', 1, 1);
        $historical = new PlacementSnapshot('old', 1, 3, [
            new PlacementRecord('render', '1', 'lost', PlacementState::Started, placementId: $order),
        ]);
        new ReflectionProperty(ClusterPlacement::class, 'retainedSnapshot')->setValue($placement, $historical);
        $placement->onBecameLeader($past, 2);
        $placement->noteNodeOffline('lost', $past);
        $placement->placeAgentOnNode('render', '1', 'leader');
        $placement->attachEventLoop($this->loop);
        $this->loop->tick();
        $placement->dispatchReady();
        $donor = new PlacementSnapshot('old', 1, 4, [
            new PlacementRecord('render', '1', 'lost', PlacementState::Stopped, placementId: $order),
        ]);
        FakePlacementMesh::hosted($placement, 'reporter', new HostedAgentsPicture([], $donor));
        $basis = new ReflectionProperty(ClusterPlacement::class, 'hostedPlacement')->getValue($placement);
        $this->assertSame($donor, $basis->recovery, 'The returning copy supplies the newer confirmed history');
        $this->assertSame([], $executor->executed);
        $placement->dispatchReady();
        // Explicit held demand waits for the inherited real host's stop, rather than bypassing it.
        $this->assertSame(PlacementState::Stopped, $placement->registry()->get('render:1')?->state);
        $this->assertSame('lost', $placement->registry()->get('render:1')?->nodeId);
        $this->assertSame([], $executor->executed);
        $this->assertNull($this->timer($placement, PlacementDuty::Failover, 'render:1'));
    }

    public function testCapacityFactAccountsForTheOriginalDirtySuffixWithoutBeingResetByLaterFacts(): void
    {
        [$placement] = $this->leader();
        $placement->attachEventLoop($this->loop);
        $placement->dispatchReady();
        for ($index = 0; $index < 70; ++$index) {
            $placement->registry()->put(new PlacementRecord('render', (string)$index, null, PlacementState::Unplaced));
        }
        $eventAt = hrtime(true) / 1e9;
        $placement->noteNodeOnline('host', $eventAt);
        for ($pass = 0; $pass < 5; ++$pass) {
            $placement->dispatchReady();
            $placement->registry()->put(new PlacementRecord('chat', (string)$pass, null, PlacementState::Stopped));
            $placement->noteNodeOnline('host', $eventAt + 1.0);
        }
        $last = $this->timer($placement, PlacementDuty::Retry, 'render:69');
        $this->assertNotNull($last);
        $this->assertSame($eventAt, $last->at, 'The original event advances the original suffix despite follow-up facts');
    }

    public function testEarlyCandidateConfirmsOnIndependentAuthorityWithoutAnotherViewOrBrowserConsumer(): void
    {
        $previousCluster = Hilos::$cluster;
        try {
            $authority = new SnapshotTestLeadership(null, 1);
            Hilos::$cluster = new ClusterContext();
            Hilos::$cluster->registerLeadership($authority);
            $placement = $this->owner(new ClusterPlacement('follower', new NativePlacementMesh(), new NativePlacementExecutor()));
            $snapshot = new PlacementSnapshot('leader', 2, 3, []);
            $placement->attachEventLoop($this->loop);
            PlacementTopicsFixture::receiveView($placement, 'leader', new PlacementView('leader', [], $snapshot));
            $placement->reconcileAuthority();
            $placement->dispatchReady();
            $this->loop->tick();
            $placement->dispatchReady();
            $this->assertNull($placement->placementSnapshot());
            $this->assertFalse($placement->hasReadyWork());
            $authority->leader = 'leader';
            $authority->currentTerm = 2;
            $placement->reconcileAuthority();
            $this->assertTrue($placement->hasReadyWork());
            $placement->dispatchReady();
            $this->assertSame($snapshot, $placement->placementSnapshot());
            $this->assertSame([], $placement->registry()->all());
        } finally {
            Hilos::$cluster = $previousCluster;
        }
    }

    public function testRetryExecutorReentryCannotRunASecondAttemptInsideTheSameGuardedPass(): void
    {
        [$placement, , $executor] = $this->leader();
        $past = hrtime(true) / 1e9 - 100.0;
        foreach (['1', '2'] as $index) {
            $placement->registry()->put(new PlacementRecord('render', $index, null, PlacementState::Failed));
        }
        $placement->tick($past);
        $placement->attachEventLoop($this->loop);
        $placement->dispatchReady();
        $executor->executing = static function () use ($placement): void {
            $placement->dispatchReady();
        };
        $this->loop->tick();
        $placement->dispatchReady();
        $this->assertCount(1, $executor->executed);
        $placement->dispatchReady();
        $this->assertCount(2, $executor->executed);
    }

    /** @return iterable<string, array{string}> Actual facts that cancel a still-identified placing leader's loss */
    public static function fenceCancellations(): iterable
    {
        yield 'identified leader returns' => ['online'];
        yield 'another leader takes over' => ['query'];
        yield 'host wins leadership' => ['promotion'];
    }

    /** @param string $fact Independent cancellation source */
    #[DataProvider('fenceCancellations')]
    public function testAuthorityCancellationRetiresAnAlreadyReadyFence(string $fact): void
    {
        $mesh = new NativePlacementMesh();
        $executor = new NativePlacementExecutor();
        $placement = $this->owner(new ClusterPlacement('host', $mesh, $executor));
        PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('render', '1', new PlacementId('leader', 0, 1)));
        $placement->noteNodeOffline('leader', hrtime(true) / 1e9 - 100.0);
        $placement->attachEventLoop($this->loop);
        $this->loop->tick();
        if ($fact === 'online') {
            $placement->noteNodeOnline('leader', hrtime(true) / 1e9);
        } elseif ($fact === 'query') {
            PlacementTopicsFixture::recognize($placement, 'new', 1);
        } else {
            $mesh->online = ['host'];
            $placement->onBecameLeader(hrtime(true) / 1e9, 2);
        }
        $placement->dispatchReady();
        $this->assertSame([], $executor->revoked);
        $this->assertNull($this->timer($placement, PlacementDuty::SelfFence, 'host'));
    }

    public function testActualNativeArmFailureKeepsItsEventLoopException(): void
    {
        $placement = $this->owner(new ClusterPlacement('host', new NativePlacementMesh(), new NativePlacementExecutor()));
        PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('render', '1', new PlacementId('leader', 0, 1)));
        $placement->attachEventLoop($this->loop);
        $this->expectException(EventLoopException::class);
        $placement->noteQuorumLost(NAN);
    }

    public function testUndeliveredPlacementCannotInventAReleasedReservation(): void
    {
        [$placement, $mesh] = $this->leader();
        $mesh->delivered = false;
        $before = $placement->registry()->capacityReleaseRevision();
        $placement->placeAgentOnNode('render', 'no-link', 'host');
        $this->assertSame(PlacementState::Failed, $placement->registry()->get('render:no-link')?->state);
        $this->assertSame($before, $placement->registry()->capacityReleaseRevision());
    }

    public function testInitialPlacementViewKeepsTheSameRoutesAndRegistryAfterJoin(): void
    {
        [$placement, $mesh, , $topics] = $this->leader(withTopics: true);
        $mesh->online = ['leader', 'host'];
        $topics->hosted('host', new HostedAgentsPicture([new PeerPlacedAgentEntry('render', 'late')], null));
        $placement->tick(1000.0);
        $placement->tick(1000.0);
        $frames = $topics->subscribe('newcomer');
        self::assertCount(2, $frames);
        $view = $frames[1]->picture->view;
        self::assertCount(1, $view->agents['host']);
        self::assertCount(1, $view->placementSnapshot->records);
        self::assertSame('render:late', $view->placementSnapshot->records[0]->agentId());
    }

    public function testOldPlacementCompletionCannotCancelTheReplacementLossAtAnEqualDue(): void
    {
        [$placement, $mesh] = $this->leader();
        $past = hrtime(true) / 1e9 - 100.0;
        $placement->registry()->put(new PlacementRecord('render', '1', 'host', PlacementState::Started));
        $placement->noteNodeOffline('host', $past);
        $placement->attachEventLoop($this->loop);
        $old = $this->timer($placement, PlacementDuty::Failover, 'render:1');
        $callback = new ReflectionProperty(EventLoopTimer::class, 'callback')->getValue($old->handle);
        $mesh->send = static function (string $node, PeerDTO $frame) use ($placement, $past): void {
            if ($frame instanceof PeerPlaceAgentDTO) {
                $placement->noteNodeOnline($node, $past);
                $placement->noteNodeOffline($node, $past);
            }
        };
        $placement->placeAgentOnNode('render', '1', 'host');
        $fresh = $this->timer($placement, PlacementDuty::Failover, 'render:1');
        $this->assertNotNull($fresh);
        $this->assertNotSame($old, $fresh);
        $this->assertSame($old->at, $fresh->at);
        $callback();
        $this->assertSame([], new ReflectionProperty($placement, 'readyTimers')->getValue($placement)[PlacementDuty::Failover->value] ?? []);
    }

    public function testAStartedExecutorReturnLosingAuthorityCannotLeaveUntrackedWork(): void
    {
        [$placement, , $executor] = $this->leader();
        $executor->executing = static function () use ($placement): void {
            $placement->noteQuorumLost(hrtime(true) / 1e9);
        };
        $placement->placeAgentOnNode('render', 'abandoned', 'leader');
        $this->assertNull($placement->registry()->get('render:abandoned'));
        $this->assertSame([['render', 'abandoned']], $executor->revoked);
        $this->assertSame([], new ReflectionProperty($placement, 'hosted')->getValue($placement));
    }

    public function testSynchronousTakeoverDuringLeadershipReleaseCannotBeForgottenByTheOlderQuorumLoss(): void
    {
        [$placement] = $this->leader();
        $placement->placeAgentOnNode('render', '1', 'leader');
        $reply = new PeerRequestReply(static function () use ($placement): void {
            PlacementTopicsFixture::recognize($placement, 'new', 2);
        });
        $reply->defer();
        $reply->returned();
        new ReflectionMethod($placement, 'rememberPlacementAsker')->invoke($placement, 'render:2', $reply);
        $placement->attachEventLoop($this->loop);
        $placement->noteQuorumLost(hrtime(true) / 1e9 - 100.0);
        $this->loop->tick();
        $placement->dispatchReady();
        $this->assertSame('new', new ReflectionProperty($placement, 'placingLeaderId')->getValue($placement));
        $this->assertNull($this->timer($placement, PlacementDuty::SelfFence, 'leader'));
        $this->assertCount(1, new ReflectionProperty($placement, 'hosted')->getValue($placement));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnExecutingFailoverPrefixLeavesTheOtherAddressesToTheirOwnReadyDuty(bool $rebind): void
    {
        [$placement, , $executor] = $this->leader();
        (new ReflectionProperty($placement, 'tickNow'))->setValue($placement, 110.0);
        $placement->registry()->put(new PlacementRecord('render', '1', 'host', PlacementState::Started));
        $placement->registry()->put(new PlacementRecord('render', '2', 'other-host', PlacementState::Started));
        $placement->noteNodeOffline('host', 10.0);
        $placement->noteNodeOffline('other-host', 10.0);
        $placement->attachEventLoop($this->loop);
        $placement->dispatchReady();
        $this->loop->tick();
        $executor->executing = function () use ($placement, $executor, $rebind): void {
            $executor->executing = null;
            if ($rebind) {
                $placement->detachEventLoop();
                $placement->attachEventLoop($this->loop);
            } else {
                $placement->noteNodeOnline('other-host', 10.0);
                $placement->noteNodeOffline('other-host', 10.0);
            }
        };

        $placement->dispatchReady();
        self::assertSame([['render', '1']], $executor->executed);
        $this->loop->tick();
        $placement->dispatchReady();
        self::assertSame([['render', '1'], ['render', '2']], $executor->executed);
    }

    public function testRebindingInReconciliationLeavesTheNextRetryReady(): void
    {
        [$placement, $mesh, $executor] = $this->leader();
        $placement->attachEventLoop($this->loop);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $placement->registry()->put(new PlacementRecord('render', '2', null, PlacementState::Failed, 'worker unavailable'));
        $placement->dispatchReady();
        $timer = $this->timer($placement, PlacementDuty::Retry, 'render:2');
        self::assertSame(15.0, $timer?->at);
        $clock->setValue($placement, 15.0);
        $this->loop->tick();
        $placement->registry()->put(new PlacementRecord('render', '1', 'host', PlacementState::Placing));
        $placement->requirePlacement('render', '1');
        $mesh->receivePlacementRequest($placement, 'observer', new PeerPlacementRequestDTO('render', '1', 1));
        $placement->registry()->put(new PlacementRecord('render', '1', 'host', PlacementState::Failed, 'worker unavailable'));
        new ReflectionMethod($placement, 'queuePlacementDiagnosis')->invoke($placement, 'render:1');
        $sink = $this->createMock(PlacementVerdictSink::class);
        $sink->expects($this->once())->method('onAgentNotPlaced')->willReturnCallback(function () use ($placement): void {
            $placement->detachEventLoop();
            $placement->attachEventLoop($this->loop);
        });
        $previous = Hilos::$cluster;
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerPlacementVerdictSink($sink);
        try {
            $placement->dispatchReady();
            self::assertSame($timer, $this->timer($placement, PlacementDuty::Retry, 'render:2'));
            self::assertSame([], $executor->executed);
            $placement->dispatchReady();
            self::assertSame([['render', '2']], $executor->executed);
            self::assertCount(1, $mesh->outcomes);
        } finally {
            Hilos::$cluster = $previous;
        }
    }

    public function testARefusalPublishedInARetiredPassStillAnswersItsOwnWaiter(): void
    {
        [$placement, $mesh, $executor] = $this->leader();
        $placement->attachEventLoop($this->loop);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $placement->registry()->put(new PlacementRecord('render', '1', null, PlacementState::Failed, 'worker unavailable'));
        $placement->dispatchReady();
        $placement->placeAgentOnNode('render', '2', 'host');
        $mesh->receivePlacementRequest($placement, 'observer', new PeerPlacementRequestDTO('render', '2', 1));
        $order = $placement->registry()->get('render:2')->placementId;
        $executor->executing = static function () use ($placement): void {
            $placement->refusePlacement('render', '2', 'host');
        };
        $placement->setHoldWake(function (?string $id) use ($placement): void {
            if ($id === 'render:2' && $placement->registry()->get($id)?->state === PlacementState::Refused) {
                $placement->setHoldWake(null);
                $placement->detachEventLoop();
                $placement->attachEventLoop($this->loop);
            }
        });
        $clock->setValue($placement, 15.0);
        $this->loop->tick();
        $placement->dispatchReady();
        self::assertSame([], $mesh->outcomes);
        $placement->dispatchReady();
        self::assertCount(1, $mesh->outcomes);
        self::assertSame(PlacementState::Refused, $mesh->outcomes[0][1]->reply->state);
        self::assertSame($order, $placement->registry()->get('render:2')?->placementId);
        self::assertNull($this->timer($placement, PlacementDuty::Retry, 'render:2'));
        $placement->dispatchReady();
        self::assertFalse($placement->hasReadyWork());
        self::assertCount(1, $mesh->outcomes);
    }

    public function testRebindingInCapacityArmLeavesTheRemainingAddressOnItsOriginalTimer(): void
    {
        [$placement, , $executor] = $this->leader();
        $placement->attachEventLoop($this->loop);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $placement->registry()->put(new PlacementRecord('render', '1', null, PlacementState::Unplaced, 'no fit'));
        $placement->registry()->put(new PlacementRecord('render', '2', null, PlacementState::Unplaced, 'no fit'));
        $placement->dispatchReady();
        $timer = $this->timer($placement, PlacementDuty::Retry, 'render:2');
        self::assertSame(15.0, $timer?->at);
        $next = new EventLoop();
        $this->registrationLoops[] = $next;
        $first = TimerRegistrationFixture::loop(static function () use ($placement, $next): void {
            $placement->attachEventLoop($next);
        });
        $this->registrationLoops[] = $first;
        new ReflectionProperty($placement, 'eventLoop')->setValue($placement, $first);
        $clock->setValue($placement, 11.0);
        $placement->noteNodeOnline('host', 11.0);
        $placement->dispatchReady();
        self::assertSame($timer, $this->timer($placement, PlacementDuty::Retry, 'render:2'));
        self::assertSame([], $executor->executed);
        $placement->dispatchReady();
        self::assertSame(11.0, $this->timer($placement, PlacementDuty::Retry, 'render:2')?->at);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->loop = new EventLoop();
    }

    protected function tearDown(): void
    {
        foreach ($this->owners as $owner) {
            $owner->detachEventLoop();
        }
        foreach ($this->registrationLoops as $loop) {
            $loop->close();
        }
        if (isset($this->network)) {
            $this->tearDownDrain();
        }
        $this->loop->cleanup();
        Logger::resetLogFile();
        parent::tearDown();
    }

    private function dispatchDrain(): void
    {
        for ($pass = 0; $pass < 200 && $this->leader->hasReadyWork(); ++$pass) {
            $this->leader->dispatchReady();
        }
        self::assertFalse($this->leader->hasReadyWork());
    }

    /** @return array{ClusterPlacement, NativePlacementMesh, NativePlacementExecutor, ?PlacementTopicsFixture} Leader and isolated ports */
    private function leader(bool $withTopics = false, bool $rejoinStops = false): array
    {
        $mesh = new NativePlacementMesh();
        $executor = new NativePlacementExecutor();
        $placement = $this->owner(new ClusterPlacement('leader', $mesh, $executor));
        $topics = $withTopics ? new PlacementTopicsFixture('leader', $placement, $rejoinStops) : null;
        $placement->onBecameLeader(hrtime(true) / 1e9, 1);

        return [$placement, $mesh, $executor, $topics];
    }

    /** Opens the next session after the old host's complete copy belonged to the departing generation. */
    private function openReturningHost(ClusterPlacement $placement, string $node, float $now): void
    {
        $topics = PlacementTopicsFixture::forPlacement($placement);
        $topics->session($node);
        $placement->noteNodeOffline($node, $now);
        $placement->noteNodeOnline($node, $now);
        $topics->reconnect($node);
    }

    /**
     * @param ClusterPlacement $placement Owner whose lifetime belongs to this case
     * @return ClusterPlacement Same owner for setup expressions
     */
    private function owner(ClusterPlacement $placement): ClusterPlacement
    {
        $this->owners[] = $placement;

        return $placement;
    }

    /**
     * @param ClusterPlacement $placement Inspected owner
     * @param PlacementDuty $duty Addressed phase
     * @param string $key Exact node or agent
     * @return ?PlacementTimer Current logical incarnation
     */
    private function timer(ClusterPlacement $placement, PlacementDuty $duty, string $key): ?PlacementTimer
    {
        return new ReflectionProperty($placement, 'timers')->getValue($placement)[$duty->value][$key] ?? null;
    }
}

/** Records port effects and optionally returns synchronous mesh facts on the same stack. */
final class NativePlacementMesh implements PlacementMesh
{
    use PlacementRequestFixture;

    /** @var array<string, list<string>> Advertised node capabilities */
    public array $capabilities = ['leader' => ['slots=100'], 'host' => ['slots=100']];

    /** @var list<string> Current online roster */
    public array $online = ['leader'];

    /** @var list<array{string, PeerDTO}> Addressed port calls */
    public array $sent = [];

    /** @var list<PeerDTO> Complete broadcasts */
    public array $broadcast = [];

    public ?Closure $send = null;

    public ?Closure $broadcasting = null;

    public bool $delivered = true;

    public function sendToNode(string $nodeId, PeerDTO $frame): bool
    {
        $this->sent[] = [$nodeId, $frame];
        $this->send?->__invoke($nodeId, $frame);

        return $this->delivered;
    }

    public function broadcastToNodes(PeerDTO $frame): void
    {
        $this->broadcast[] = $frame;
        $this->broadcasting?->__invoke($frame);
    }

    public function nodeCapabilities(string $nodeId): ?array
    {
        return $this->capabilities[$nodeId] ?? null;
    }

    public function nodePlacementReading(string $nodeId): NodePlacementReading
    {
        return NodePlacementReading::Open;
    }

    public function onlineNodeIds(): array
    {
        return $this->online;
    }

    public function afterRtWritesAnswered(Closure $then): void
    {
        $then();
    }
}

/** Executor facts remain distinct from physical worker stop acknowledgements. */
final class NativePlacementExecutor implements PlacementExecutor
{
    /** @var list<array{string, ?string}> Accepted starts */
    public array $executed = [];

    /** @var list<array{string, ?string}> Logical revocations */
    public array $revoked = [];

    public bool $waitsForWorker = false;

    public ?Closure $revoking = null;

    public ?Closure $executing = null;

    public ?Closure $readingProfile = null;

    public function requiredCapabilities(string $agentType, ?string $agentIndex): array
    {
        return [];
    }

    public function placementProfile(string $agentType, ?string $agentIndex): ResourceProfile
    {
        $this->readingProfile?->__invoke($agentIndex);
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
        $this->executed[] = [$agentType, $agentIndex];
        $this->executing?->__invoke($agentType, $agentIndex);

        return $this->waitsForWorker ? null : 1;
    }

    public function placedWorkerId(string $agentType, ?string $agentIndex): ?int
    {
        return $this->waitsForWorker ? null : 1;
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
        $this->revoked[] = [$agentType, $agentIndex];
        $this->revoking?->__invoke($agentType, $agentIndex);
        $stopped?->__invoke();
    }
}
