<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Generator;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Core\Daemon\SignalDispatcher;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Hilos\Constants\TimeConstants;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Group\DTO\GroupJoinSignalData;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Hilos;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUpdateSubscriptionSignalDTO;
use Hilos\Tests\Unit\Cluster\Placement\PlacementViewTestExecutor;
use Hilos\Tests\Unit\Cluster\Placement\PlacementViewTestMesh;
use Hilos\Tests\Unit\Cluster\Peer\MembershipLeadershipFixture;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestClient;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestServer;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Socket;
use Hilos\Tests\Unit\Cluster\Placement\PlaceRequestFixture;

require_once __DIR__ . '/DaemonManagerHeldAgentSignalTest.php';
require_once __DIR__ . '/Cluster/Placement/ClusterPlacementViewTest.php';
require_once __DIR__ . '/HilosConnectionBindUserGroupsTest.php';
require_once __DIR__ . '/Socket/WebSocket/DaemonManagerDeliveryTest.php';
require_once __DIR__ . '/Socket/WebSocket/WebSocketClientDeliveryTest.php';

/** Actual owner facts and due-now native deadlines, with no worker processes or production-clock waits. */
final class DaemonManagerParkedReleaseEventLoopTest extends TestCase
{
    use MembershipLeadershipFixture;

    private const string CONNECTION_OWNER = 'parked-release-connection-owner';

    private HeldAgentSignalTestManager $manager;
    private EventLoop $loop;
    private ClusterPlacement $placement;
    private PlacementViewTestMesh $mesh;
    private ?ClusterContext $previousCluster;
    private ?SignalRouter $previousRouter;
    private ?RtContext $previousRt;
    private ?DeliveryTestClient $browser = null;
    private ?Socket $browserEnd = null;
    /** @var class-string<Hilos> Facade restored after the scenario */
    private string $previousApp;

    protected function setUp(): void
    {
        $this->previousCluster = Hilos::$cluster;
        $this->previousRouter = Hilos::$sr;
        $this->previousRt = Hilos::$rt;
        $this->previousApp = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, ParkedReleaseTestHilos::class);
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerLeadership(new MembershipLeadership());
        $this->mesh = new PlacementViewTestMesh();
        $this->placement = new ClusterPlacement('here', $this->mesh, new PlacementViewTestExecutor());
        Hilos::$cluster->registerPlacement($this->placement);
        Hilos::$cluster->registerWorkerPlacement($this->placement);
        $this->manager = new HeldAgentSignalTestManager();
        $this->loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->manager, $this->loop);
        $this->attach();
    }

    protected function tearDown(): void
    {
        new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->manager);
        $this->browser?->close();
        if ($this->browserEnd !== null) {
            socket_close($this->browserEnd);
        }
        RtTruthSourceRegistry::unregisterAgent(self::CONNECTION_OWNER);
        Hilos::$rt = $this->previousRt;
        Hilos::$sr = $this->previousRouter;
        Hilos::$cluster = $this->previousCluster;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
    }

    public function testAnOpenRequestHasNoTimerAndItsOutcomeArmsTheHeldSignalsRetry(): void
    {
        $this->observeMaster('leader', 0);
        $this->queue();
        $this->settle();
        self::assertCount(1, $this->manager->heldFrames());
        self::assertCount(1, $this->mesh->sent);
        self::assertSame([], $this->timers());
        self::assertFalse($this->loop->hasReadyWork());
        for ($portion = 0; $portion < 4; $portion++) {
            $this->manager->drainQueue();
            $this->loop->tick();
        }
        self::assertSame([], $this->timers());
        self::assertCount(1, $this->mesh->sent);

        $clock = new ReflectionProperty(ClusterPlacement::class, 'tickNow');
        $now = hrtime(true) / 1e9;
        $clock->setValue($this->placement, $now);
        $this->mesh->completeRequest($this->mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::Expired));
        $timer = $this->timer();
        self::assertSame($now + 5.0, $timer->getDeadline());
        self::assertFalse($this->loop->hasReadyWork());
        $this->settle();
        self::assertCount(1, $this->mesh->sent);

        $clock->setValue($this->placement, $now + 5.0);
        $timer->armAt($now - 1.0);
        $this->settle();
        self::assertCount(2, $this->mesh->sent, 'The timer must retry without another incoming frame');
        self::assertCount(1, $this->manager->heldFrames());
        self::assertSame([], $this->timers());
        self::assertFalse($this->loop->hasReadyWork());
    }

    public function testARealLeaderFactBypassesTheOldMissingLeaderSuppression(): void
    {
        $this->queue();
        $this->settle();
        self::assertSame([], $this->mesh->sent);
        self::assertNotNull($this->timer()->getDeadline());
        self::assertFalse($this->loop->hasReadyWork());

        $this->observeMaster('leader', 0);
        $this->settle();
        self::assertCount(1, $this->mesh->sent);
        self::assertSame('leader', $this->mesh->sent[0][0]);
        self::assertSame([], $this->timers());
        $this->placement->noteNodeOnline('other', 100.0);
        $this->settle();
        self::assertCount(1, $this->mesh->sent, 'An open request still belongs to the same authority');

        $this->mesh->completeRequest($this->mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::Unknown));
        $old = $this->timer();
        self::assertNotNull($old->getDeadline());
        $this->placement->noteNodeOnline('other', 101.0);
        $this->settle();
        self::assertCount(2, $this->mesh->sent, 'A placement fact ends a retry pause immediately');
        self::assertNull($old->getDeadline());
        self::assertSame([], $this->timers());
        self::assertCount(1, $this->manager->heldFrames());
        self::assertFalse($this->loop->hasReadyWork());
    }

    #[TestWith(['before discovery'])]
    #[TestWith(['after selection'])]
    #[TestWith(['coalesced global'])]
    #[TestWith(['coalesced address'])]
    #[TestWith(['unrelated address'])]
    public function testPlacementDiscoveryRetriesOnlyForAFactAfterTheOutcome(string $turn): void
    {
        $agentId = HeldAgentSignalTestRouter::COLD_AGENT;
        $this->observeMaster('leader', 0);
        $this->queue();
        $this->settle();
        self::assertCount(1, $this->mesh->sent);
        self::assertSame([], $this->timers());

        $now = hrtime(true) / 1e9;
        new ReflectionProperty(ClusterPlacement::class, 'tickNow')->setValue($this->placement, $now);
        $addressFact = $turn === 'coalesced address';
        if ($addressFact) {
            SignalDispatcherFixture::owner($this->manager)->notePlacementFact($agentId);
        } else {
            $this->placement->noteNodeOnline('other', $now);
        }
        if ($turn === 'after selection') {
            $this->selectPlacementCandidate();
        }
        $this->mesh->completeRequest($this->mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::Unknown));
        self::assertSame($now + 5.0, $this->timer()->getDeadline());
        if ($addressFact) {
            SignalDispatcherFixture::owner($this->manager)->notePlacementFact($agentId);
        } elseif ($turn === 'coalesced global') {
            $this->placement->noteNodeOnline('other', $now);
        } else {
            if ($turn === 'unrelated address') {
                $this->placement->registry()->put(new PlacementRecord('another', null, 'elsewhere', PlacementState::Started));
            }
            $this->settle();
            self::assertCount(1, $this->mesh->sent);
            self::assertSame($now + 5.0, $this->placement->onDemandRetryAt($agentId));
            self::assertSame($now + 5.0, $this->timer()->getDeadline());
            self::assertCount(1, $this->manager->heldFrames());
            $this->placement->noteNodeOnline('other', $now);
        }
        $this->settle();
        self::assertCount(2, $this->mesh->sent);
        self::assertSame([], $this->timers());
        self::assertCount(1, $this->manager->heldFrames());
        $this->placement->noteNodeOnline('other', $now);
        $this->settle();
        self::assertCount(2, $this->mesh->sent);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testASelectedFactCannotRetryForAReplacementHoldAtTheSameAddress(bool $alreadyAwaitingStart): void
    {
        $agentId = HeldAgentSignalTestRouter::COLD_AGENT;
        $this->observeMaster('leader', 0);
        $holds = $this->manager->agentSignalHolds();
        if ($alreadyAwaitingStart) {
            $waiting = new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName(HeldAgentSignalTestRouter::COLD_PUSH), new SignalData([]));
            $this->manager->parkSignalAgent(null, $waiting, $agentId);
        }
        $this->queue();
        $this->settle();
        self::assertCount(1, $this->mesh->sent);
        $now = hrtime(true) / 1e9;
        new ReflectionProperty(ClusterPlacement::class, 'tickNow')->setValue($this->placement, $now);
        $this->mesh->completeRequest($this->mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::Unknown));
        $this->placement->noteNodeOnline('other', $now);
        $this->selectPlacementCandidate();
        $id = $holds->placementCandidates()->current();
        $parked = $holds->get($id)->parked;
        $holds->settle($id);
        if ($alreadyAwaitingStart) {
            $holds->park($holds->agentCandidates($agentId)->current(), $parked);
        } else {
            $this->manager->parkSignalAgent(null, $parked->signal, $agentId, awaitingPlacement: true);
        }
        $this->settle();
        self::assertCount(1, $this->mesh->sent);
        self::assertSame($now + 5.0, $this->timer()->getDeadline());
        self::assertCount(1, $this->manager->heldFrames());
        $this->placement->noteNodeOnline('other', $now);
        $this->settle();
        self::assertCount(2, $this->mesh->sent);
        self::assertSame([], $this->timers());
    }

    #[TestWith(['timer'])]
    #[TestWith(['progress'])]
    #[TestWith(['later hold'])]
    #[TestWith(['same cohort'])]
    public function testTheOriginalDeliveryMustStillApplyWhenTheSelectedFactAsks(string $turn): void
    {
        $this->observeMaster('leader', 0);
        $agentId = HeldAgentSignalTestRouter::COLD_AGENT;
        $current = true;
        Hilos::$sr->queueGuardedSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName(HeldAgentSignalTestRouter::COLD_PUSH), new SignalData([]), static function () use (&$current): bool {
                return $current;
            });
        if ($turn === 'same cohort') {
            $this->queue(HeldAgentSignalTestRouter::COLD_FOLLOW_UP);
        }
        $this->settle();
        self::assertCount(1, $this->mesh->sent);
        $now = hrtime(true) / 1e9;
        $clock = new ReflectionProperty(ClusterPlacement::class, 'tickNow');
        $clock->setValue($this->placement, $now);
        $this->mesh->completeRequest($this->mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::Unknown));
        $timer = $this->timer();
        $this->placement->noteNodeOnline('other', $now);
        $probe = $this->selectPlacementCandidate();
        if ($turn === 'same cohort') {
            $probe->next();
        }
        $current = false;
        if ($turn === 'later hold') {
            $this->queue(HeldAgentSignalTestRouter::COLD_FOLLOW_UP);
        } elseif ($turn === 'same cohort') {
            $probe->next();
            self::assertCount(1, $this->mesh->sent, 'The stale candidate consumes one step before its live neighbor is visited');
            $this->settle();
            self::assertCount(2, $this->mesh->sent);
            self::assertNull($timer->getDeadline());
            return;
        }
        $this->settle();
        self::assertCount(1, $this->mesh->sent);
        self::assertSame($now + 5.0, $this->placement->onDemandRetryAt($agentId));
        self::assertSame($now + 5.0, $timer->getDeadline());

        $clock->setValue($this->placement, $now + 5.0);
        if ($turn === 'progress') {
            $wake = new ReflectionProperty(WorkerServer::class, 'agentHoldWake')->getValue($this->manager->workerServer);
            $wake($agentId);
            $this->settle();
            self::assertCount(1, $this->mesh->sent);
        }
        $timer->armAt($now - 1.0);
        $this->settle();
        self::assertCount($turn === 'later hold' ? 2 : 1, $this->mesh->sent);
        self::assertNull($timer->getDeadline());
        self::assertFalse($this->loop->hasReadyWork());
    }

    #[TestWith(['fact'])]
    #[TestWith(['progress'])]
    #[TestWith(['timer'])]
    #[TestWith(['timer', true])]
    public function testLeavingTheGroupAfterSelectionEndsItsPlacementDemand(string $turn, bool $withCommand = false): void
    {
        $this->observeMaster('leader', 0);
        $agentId = HeldAgentSignalTestRouter::COLD_AGENT;
        $group = HeldAgentSignalTestRouter::COLD_PUSH;
        $server = new DeliveryTestServer();
        $this->manager->registerServer($server);
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        [$socket, $this->browserEnd] = $sockets;
        socket_set_nonblock($socket);
        $this->browser = new DeliveryTestClient($socket);
        $this->browser->acceptKey = 'tab';
        $server->attach($this->browser);
        Hilos::$rt = new BindUserGroupsRtContext();
        Hilos::$rt->configure();
        RtTruthSourceRegistry::register(BindUserGroupsRtContext::connections, TruthSourceKeys::all(), self::CONNECTION_OWNER);
        $previousAgent = ExecutionContext::currentAgentId();
        try {
            ExecutionContext::setCurrentAgentId(self::CONNECTION_OWNER);
            Hilos::$rt->connectionsRegistry()->actions->register('tab', null);
        } finally {
            ExecutionContext::setCurrentAgentId($previousAgent);
        }
        $target = $server->clientTarget('tab');
        self::assertNotNull($target);
        $generation = $this->manager->currentLocalGroupGeneration($target);
        self::assertNotNull($generation);
        $this->manager->applyLocalGroupJoin($target, new GroupJoinSignalData($group, 'tab', membershipGeneration: $generation));
        Hilos::$sr->queueSignal(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::GROUP_UPDATE_SUBSCRIPTION),
            new SignalName($group), new WebSocketGroupUpdateSubscriptionSignalDTO('tab', $group, ['seat' => 'new']));
        $this->settle();
        if ($withCommand) {
            Hilos::$sr->queueSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::COMMAND_REQUEST),
                new SignalName(HeldAgentSignalTestRouter::COLD_COMMAND), new CommandRequestDTO('caller', HeldAgentSignalTestRouter::COLD_COMMAND));
            $this->settle();
            self::assertCount(2, $this->manager->heldFrames());
        }
        self::assertCount(1, $this->mesh->sent);
        $authority = $this->manager->heldFrames()[0]->groupOperation;
        $now = hrtime(true) / 1e9;
        $clock = new ReflectionProperty(ClusterPlacement::class, 'tickNow');
        $clock->setValue($this->placement, $now);
        $this->mesh->completeRequest($this->mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::Unknown));
        $timer = $this->timer();
        if ($turn === 'fact') {
            $this->placement->noteNodeOnline('other', $now);
            $this->selectPlacementCandidate();
        } else {
            $clock->setValue($this->placement, $now + 5.0);
            if ($turn === 'timer') {
                $timer->armAt($now - 1.0);
                $this->loop->tick();
            } else {
                $wake = new ReflectionProperty(WorkerServer::class, 'agentHoldWake')->getValue($this->manager->workerServer);
                $wake($agentId);
            }
            $probe = $this->selectPlacementCandidate('progress:agent:' . $agentId);
            if ($withCommand) {
                $probe->next();
            }
        }
        self::assertTrue($authority->isCurrent());
        Hilos::$sr->unsubscribeFromGroup($group, new WebSocketGroupUnsubscribeSignalDTO('tab', $group));
        self::assertFalse($authority->isCurrent());
        if ($withCommand) {
            self::assertNull($timer->getDeadline());
            $this->manager->onCommandAbandoned('caller');
            self::assertCount(1, $this->manager->heldFrames());
            self::assertSame($authority, $this->manager->heldFrames()[0]->groupOperation);
            self::assertNull($timer->getDeadline(), 'Removing the caller must leave the spent deadline disarmed');
        }
        $this->settle();
        self::assertCount(1, $this->mesh->sent);
        self::assertSame($now + 5.0, $this->placement->onDemandRetryAt($agentId));
        if ($turn !== 'timer') {
            self::assertSame($now + 5.0, $timer->getDeadline());
            $clock->setValue($this->placement, $now + 5.0);
            $timer->armAt($now - 1.0);
            $this->settle();
            self::assertCount(1, $this->mesh->sent);
        }
        self::assertNull($timer->getDeadline());
        self::assertFalse($this->loop->hasReadyWork());
        if ($withCommand) {
            Hilos::$sr->queueSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::COMMAND_REQUEST),
                new SignalName(HeldAgentSignalTestRouter::COLD_COMMAND), new CommandRequestDTO('next', HeldAgentSignalTestRouter::COLD_COMMAND));
            $this->settle();
            self::assertCount(2, $this->mesh->sent);
            $this->mesh->completeRequest($this->mesh->sent[1][1], new PeerRequestOutcome(DeliveryOutcome::Unknown));
            self::assertSame($now + 10.0, $this->timer()->getDeadline());
            $clock->setValue($this->placement, $now + 10.0);
            $this->timer()->armAt(0.0);
            $this->settle();
            self::assertCount(3, $this->mesh->sent);
            $this->manager->onCommandAbandoned('next');
        }
        $this->manager->workerServer->seatAgentUnderWay($agentId);
        $this->manager->reportStarted($agentId);
        $this->settle();
        self::assertSame([], $this->manager->heldFrames());
        self::assertSame([], $this->manager->workerServer->deliveries);
        self::assertSame([], $this->timers());
    }

    /**
     * @param string $key Queued discovery to advance through its first candidate
     * @return Generator Probe parked between selection and its next guarded step
     */
    private function selectPlacementCandidate(string $key = 'placement:all'): Generator
    {
        $state = SignalDispatcherFixture::owner($this->manager)->signalDispatchState();
        $state->agentProbe = $state->agentDiscoveries[$key]();
        unset($state->agentDiscoveries[$key]);
        $state->agentProbe->next();
        self::assertTrue($state->agentProbe->valid());
        return $state->agentProbe;
    }

    public function testStartedPlacementVerdictReleasesOnlyTheHeldDestinationWithoutAnotherInput(): void
    {
        $this->observeMaster('leader', 0);
        $this->queue(HeldAgentSignalTestRouter::SHARED_PUSH);
        $this->settle();
        self::assertCount(1, $this->manager->heldFrames());
        self::assertSame([HeldAgentSignalTestRouter::SHARED_PUSH . '@' . HeldAgentSignalTestRouter::UP_AGENT],
            $this->manager->workerServer->deliveries);

        $this->mesh->answerRequest($this->mesh->sent[array_key_last($this->mesh->sent)][1], PeerPlacementVerdictDTO::placed(
            HeldAgentSignalTestRouter::COLD_AGENT, null, 'elsewhere',
        ));
        $this->settle();
        self::assertSame([], $this->manager->heldFrames());
        self::assertSame([HeldAgentSignalTestRouter::SHARED_PUSH . '@' . HeldAgentSignalTestRouter::UP_AGENT],
            $this->manager->workerServer->deliveries, 'An already delivered destination must not receive the frame again');
        self::assertSame([], $this->timers());
        self::assertFalse($this->loop->hasReadyWork());
    }

    public function testRebindCancelsOldDueWorkAndKeepsTheOutcomeDeadline(): void
    {
        $this->observeMaster('leader', 0);
        $this->queue();
        $this->settle();
        $this->mesh->completeRequest($this->mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        $old = $this->timer();
        $original = $old->getDeadline();
        $dispatcher = SignalDispatcherFixture::owner($this->manager);
        $oldPlacementWake = new ReflectionProperty(SignalDispatcher::class, 'placementHoldWake')->getValue($dispatcher);
        $oldRetryWake = new ReflectionProperty(SignalDispatcher::class, 'placementRetryWake')->getValue($dispatcher);
        $oldWorkerWake = new ReflectionProperty(SignalDispatcher::class, 'workerHoldWake')->getValue($dispatcher);
        $old->armAt(hrtime(true) / 1e9 - 1.0);
        $this->attach();
        $this->settle();
        self::assertNull($old->getDeadline());
        self::assertSame($original, $this->timer()->getDeadline());
        self::assertCount(1, $this->mesh->sent);
        self::assertFalse($this->loop->hasReadyWork());
        $this->timer()->armAt(null);
        $oldPlacementWake(HeldAgentSignalTestRouter::COLD_AGENT);
        $oldWorkerWake(HeldAgentSignalTestRouter::COLD_AGENT);
        $oldRetryWake(HeldAgentSignalTestRouter::COLD_AGENT);
        self::assertNull($this->timer()->getDeadline());
        self::assertFalse($this->loop->hasReadyWork(), 'Escaped callbacks from an old binding must stay canceled');
    }

    public function testADepartingDispatcherLeavesTheReplacementRetryWakeInstalled(): void
    {
        $this->observeMaster('leader', 0);
        $this->queue();
        $this->settle();
        $paused = [];
        $this->placement->setRetryWake(static function (string $agentId) use (&$paused): void {
            $paused[] = $agentId;
        });
        SignalDispatcherFixture::owner($this->manager)->detachEventLoop();
        $this->mesh->completeRequest($this->mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        self::assertSame([HeldAgentSignalTestRouter::COLD_AGENT], $paused);
        self::assertSame([], $this->timers());
    }

    public function testTheLeadersOwnStartedAnswerReleasesAWaitAdmittedAfterTheRegistryFact(): void
    {
        $this->placement->onBecameLeader((hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND), 1);
        $this->placement->registry()->put(new PlacementRecord(
            HeldAgentSignalTestRouter::COLD_AGENT, null, 'elsewhere', PlacementState::Started,
        ));
        new ReflectionMethod(DaemonManager::class, 'parkUntilAgentUp')->invoke($this->manager, SignalDispatcherFixture::direct(),
            new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName(HeldAgentSignalTestRouter::COLD_PUSH), new SignalData([])),
            HeldAgentSignalTestRouter::COLD_AGENT, true);
        $this->settle();
        self::assertFalse($this->loop->hasReadyWork());
        new ReflectionMethod(DaemonManager::class, 'requireOnDemandPlacement')->invoke($this->manager,
            HeldAgentSignalTestRouter::COLD_AGENT, null);
        $this->settle();
        self::assertSame([], $this->manager->heldFrames());
        self::assertSame([], $this->timers());
        self::assertFalse($this->loop->hasReadyWork());
    }

    public function testLocalPlacementProgressBecomesARealStartWaitWithoutAnotherPlacementTimer(): void
    {
        $this->observeMaster('leader', 0);
        $this->queue();
        $this->settle();
        $this->mesh->answerRequest($this->mesh->sent[array_key_last($this->mesh->sent)][1], PeerPlacementVerdictDTO::placed(
            HeldAgentSignalTestRouter::COLD_AGENT, null, 'here',
        ));
        $this->settle();
        self::assertCount(1, $this->manager->heldFrames());
        self::assertFalse($this->manager->heldFrames()[0]->awaitingPlacement);
        self::assertSame([], $this->timers());
        self::assertFalse($this->loop->hasReadyWork());
        $order = new PlacementId('leader', 0, 1);
        PlaceRequestFixture::receive($this->placement, 'leader', new PeerPlaceAgentDTO(HeldAgentSignalTestRouter::COLD_AGENT, null, $order));
        $this->manager->workerServer->reportPlacementWorkerStarted(HeldAgentSignalTestRouter::COLD_AGENT, $order);
        $this->manager->reportStarted(HeldAgentSignalTestRouter::COLD_AGENT);
        $this->settle();
        self::assertSame([HeldAgentSignalTestRouter::COLD_PUSH . '@' . HeldAgentSignalTestRouter::COLD_AGENT],
            $this->manager->workerServer->deliveries);
        self::assertSame([], $this->manager->heldFrames());
    }

    public function testAForwardedHoldChecksAnAlreadyKnownRemoteAddressOnceAtAdmission(): void
    {
        $this->observeMaster('leader', 0);
        $this->placement->requirePlacement(HeldAgentSignalTestRouter::COLD_AGENT, null);
        $this->mesh->answerRequest($this->mesh->sent[array_key_last($this->mesh->sent)][1], PeerPlacementVerdictDTO::placed(
            HeldAgentSignalTestRouter::COLD_AGENT, null, 'elsewhere',
        ));
        $this->manager->deliverSignalToAgent(HeldAgentSignalTestRouter::COLD_AGENT, null,
            new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName(HeldAgentSignalTestRouter::COLD_PUSH), new SignalData([])));
        $this->settle();
        self::assertSame([], $this->manager->heldFrames());
        self::assertSame([], $this->manager->workerServer->deliveries);
        self::assertSame([], $this->timers());
        self::assertFalse($this->loop->hasReadyWork());
    }

    public function testAbandoningTheLastPlacementCallerCancelsItsOldNativeRetry(): void
    {
        $this->observeMaster('leader', 0);
        Hilos::$sr->queueSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::COMMAND_REQUEST),
            new SignalName(HeldAgentSignalTestRouter::COLD_COMMAND),
            new CommandRequestDTO('departed', HeldAgentSignalTestRouter::COLD_COMMAND));
        $this->settle();
        $this->mesh->completeRequest($this->mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        $old = $this->timer();
        $old->armAt(hrtime(true) / 1e9 - 1.0);
        $this->manager->onCommandAbandoned('departed');
        $this->settle();
        self::assertNull($old->getDeadline());
        self::assertSame([], $this->manager->heldFrames());
        self::assertSame([], $this->timers());
        self::assertCount(1, $this->mesh->sent);
        self::assertSame([], $this->manager->workerServer->deliveries);
        self::assertFalse($this->loop->hasReadyWork());
    }

    private function attach(): void
    {
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->manager);
    }

    /** @param string $name Existing fixture frame, whose actual destination lookup uses the placement owner */
    private function queue(string $name = HeldAgentSignalTestRouter::COLD_PUSH): void
    {
        Hilos::$sr->queueSignal(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName($name), new SignalData([]));
    }

    private function settle(): void
    {
        $runnable = new ReflectionMethod(DaemonManager::class, 'hasRunnableSignalDispatch');
        for ($portion = 0; $portion < 1000; $portion++) {
            $this->loop->tick();
            $this->manager->drainQueue();
            if (!$runnable->invoke($this->manager) && !$this->loop->hasReadyWork()) {
                return;
            }
        }
        self::fail('A blocked hold kept dispatch runnable');
    }

    /** @return array<string, EventLoopTimer> Native retries for unresolved placement addresses only */
    private function timers(): array
    {
        return new ReflectionProperty(SignalDispatcher::class, 'placementSignalTimers')->getValue(SignalDispatcherFixture::owner($this->manager));
    }

    /** @return EventLoopTimer This scenario's one unresolved address */
    private function timer(): EventLoopTimer
    {
        return $this->timers()[HeldAgentSignalTestRouter::COLD_AGENT];
    }
}

abstract class ParkedReleaseTestHilos extends Hilos
{
    public const array AGENTS = [
        HeldAgentSignalTestRouter::COLD_AGENT => [AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY],
        HeldAgentSignalTestRouter::UP_AGENT => [AgentRegistryKey::SCOPE => AgentScope::NODE],
    ];
}
