<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Backup\Agent\BackupAgent;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\Daemon\AgentDeclarationDuty;
use Hilos\Core\Daemon\AgentLossSink;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Analytics\AnalyticsVisitsAgentDaemon;
use Hilos\Core\Analytics\VisitClaimData;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Environment\EnvAccessor;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\ProtectedMode\ProtectedModeFreezeStore;
use Hilos\ProtectedMode\ProtectedModeSwitch;
use Hilos\ProtectedMode\VisitRestoreMark;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Worker\DTO\VisitClaimOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerVisitClaimDTO;
use Hilos\Socket\Worker\DTO\WorkerVisitSettledDTO;
use Hilos\Utils\Helpers\TimeHelper;
use PHPUnit\Framework\Attributes\TestWith;
use Hilos\Core\Analytics\VisitRestore;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Topic\HostedAgentFailure;
use Hilos\Cluster\Peer\Topic\HostedAgentRemoval;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Tests\Unit\Cluster\Placement\PlacementTopicsFixture;
use Hilos\Cluster\Placement\PlacementRecovery;
use Hilos\Socket\Worker\DTO\WorkerAgentStartFailedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartedDTO;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementMesh;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Placement\AgentLocationKind;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Process;
use Hilos\Cluster\Placement\PlacementId;
use Closure;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\LeadershipTerm;
use Hilos\Cluster\PendingLeadership;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\ProtectedMode\FrozenAgentPlacement;
use Hilos\Runtime\RtSyncApplicator;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\State\Item\TableLagRuntime;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\PlacementAware;
use Hilos\Core\Agent\TopologyAgentFactory;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use Hilos\Core\Agent\DTO\AgentMessageDTOInterface;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\LiveConnectionRoster;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Server\AwaitingStopReportStart;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Transport\SocketTransportInterface;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\AgentStopDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStoppedDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Utils\LogLevel;
use Hilos\Utils\Logger;
use LogicException;
use Hilos\Tests\Unit\Cluster\Peer\MembershipLeadershipFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * A stop report from an old worker instance must precede a new start of the same agent.
 */
final class WorkerServerStartAfterStopTest extends TestCase
{
    use MembershipLeadershipFixture;

    private const string AGENT_TYPE = 'unit_start_after_stop';

    private const int ORIGINAL_WORKER = 17;

    private const int OTHER_WORKER = 18;

    private const string INITIATOR_TYPE = 'restorer';

    /** @var class-string<Hilos> App class bound before this test touched it */
    private string $boundAppClass;

    private ?RtContext $previousRt;

    private ?SignalRouter $previousRouter;

    private ?EnvAccessor $previousEnv;

    private ?ClusterContext $previousCluster;

    protected function setUp(): void
    {
        $this->boundAppClass = Hilos::appClass();
        $this->previousRt = Hilos::$rt;
        $this->previousRouter = Hilos::$sr;
        $this->previousCluster = Hilos::$cluster;
        $this->previousEnv = Hilos::$env;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, StartAfterStopTestHilos::class);
        Hilos::$cluster = null;
        Hilos::$rt = null;
        Hilos::$sr = new SignalRouter();
    }

    protected function tearDown(): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->boundAppClass);
        Hilos::$rt = $this->previousRt;
        Hilos::$sr = $this->previousRouter;
        Hilos::$cluster = $this->previousCluster;
        Hilos::$env = $this->previousEnv;

        parent::tearDown();
    }

    /**
     * A received stop must already be logged before advancing the deferred start.
     */
    public function testLateStopReportPrecedesTheNewInstanceAndTheOldWorkerIsPreferred(): void
    {
        $logFile = tempnam(sys_get_temp_dir(), 'hilos-start-after-stop-');
        $this->assertNotFalse($logFile);
        $previousLogFile = new ReflectionProperty(Logger::class, 'logFile')->getValue();
        $previousShowLogLevel = new ReflectionProperty(Logger::class, 'showLogLevel')->getValue();
        $previousWriteLevel = Logger::writeLevel();
        Logger::setLogFile($logFile);
        Logger::setShowLogLevel(true);
        Logger::setWriteLevel(LogLevel::Info);

        try {
            [$server, $manager, $original] = $this->runningAgent();
            $other = $server->addWorker(self::OTHER_WORKER);

            $server->restartAgentHere(self::AGENT_TYPE, null, false);
            $server->startPublic();
            $server->advancePublic();
            $this->assertTrue($server->isAgentAwaitingStopReport(self::AGENT_TYPE));
            $this->assertTrue($original->awaitsStopReport(self::AGENT_TYPE));
            $this->assertFalse($manager->hasAgent(self::AGENT_TYPE));
            $this->assertCount(1, $original->startedAgentTypes);
            $this->assertSame([], $other->startedAgentTypes);
            $this->assertSame('', file_get_contents($logFile));

            $original->reportStop();

            $this->assertFalse($original->awaitsStopReport(self::AGENT_TYPE));
            $this->assertFalse($manager->hasAgent(self::AGENT_TYPE));
            $this->assertTrue($server->isAgentAwaitingStopReport(self::AGENT_TYPE));
            $this->assertCount(1, $original->startedAgentTypes);
            $this->assertSame([], $other->startedAgentTypes);
            $stopLog = file_get_contents($logFile);
            $this->assertNotFalse($stopLog);
            $this->assertMatchesRegularExpression(
                "/\A\[[^\r\n]+\] \[INFO\] Agent 'unit_start_after_stop' stopped on worker #17\n\z/",
                $stopLog,
            );

            $server->advancePublic();

            $this->assertFalse($server->isAgentAwaitingStopReport(self::AGENT_TYPE));
            $this->assertSame([self::AGENT_TYPE, self::AGENT_TYPE], $original->startedAgentTypes);
            $this->assertSame([], $other->startedAgentTypes);
            $this->assertSame(self::ORIGINAL_WORKER, $manager->getAgentWorkerId(self::AGENT_TYPE));
            $this->assertSame($stopLog, file_get_contents($logFile));
        } finally {
            if ($previousLogFile === null) {
                Logger::resetLogFile();
            } else {
                Logger::setLogFile($previousLogFile);
            }
            Logger::setShowLogLevel($previousShowLogLevel);
            Logger::setWriteLevel($previousWriteLevel);
            unlink($logFile);
        }
    }

    /** @param bool $failed Whether the first worker request ended with StartFailed instead of Stopped */
    #[DataProvider('settledStopReports')]
    public function testStopCompletionCannotRemoveAReplacementSeatedOnTheReportingLink(bool $failed): void
    {
        [$server, $manager, $worker] = $this->runningAgent();
        if (!$failed) {
            $worker->reportStarted();
        }
        $server->revokePlacement(self::AGENT_TYPE, null, $server->startPublic(...));

        if ($failed) {
            $worker->reportFailure('source wait failed');
        } else {
            $worker->reportStop();
        }
        self::assertSame([self::AGENT_TYPE, self::AGENT_TYPE], $worker->startedAgentTypes);
        self::assertSame($worker, $manager->getAgent(self::AGENT_TYPE)?->getWorkerClient());
        $worker->reportStarted();
        self::assertTrue($manager->isAgentStarted(self::AGENT_TYPE));
    }

    public static function settledStopReports(): iterable
    {
        yield 'worker stopped' => [false];
        yield 'failed start discharged the stop' => [true];
    }

    public function testAStopSettledByFailedStartCannotCompleteTheReplacementStop(): void
    {
        [$server, $manager, $worker] = $this->runningAgent();
        $orders = new ReflectionProperty(WorkerClient::class, 'stopsAwaitingReport');
        $oldReports = new ReflectionProperty(WorkerClient::class, 'stopsSettledByFailedStart');
        $server->revokePlacement(self::AGENT_TYPE, null, $server->startPublic(...));
        $old = $orders->getValue($worker)[self::AGENT_TYPE];
        $worker->reportFailure('source wait failed');
        self::assertSame([$old => self::AGENT_TYPE], $oldReports->getValue($worker));
        self::assertSame($worker, $manager->getAgent(self::AGENT_TYPE)?->getWorkerClient());

        $completed = false;
        $server->revokePlacement(self::AGENT_TYPE, null, static function () use (&$completed): void {
            $completed = true;
        });
        $current = $orders->getValue($worker)[self::AGENT_TYPE];
        self::assertNotSame($old, $current);
        $worker->reportStop(stopId: $old);
        $worker->reportStop(stopId: $old);
        self::assertSame([], $oldReports->getValue($worker));
        self::assertTrue($worker->awaitsStopReport(self::AGENT_TYPE));
        self::assertFalse($completed);

        Hilos::$rt = new StartAfterStopTestRtContext();
        $this->queueOldWrite($manager, static function (bool $applied): void {
            self::assertTrue($applied);
        });
        $worker->reportStop(stopId: $current);
        self::assertFalse($worker->awaitsStopReport(self::AGENT_TYPE));
        self::assertFalse($completed);
        $this->settleOldWrite();
        self::assertTrue($completed);
    }

    public function testPlacementAcceptedDuringStopWaitKeepsItsSanction(): void
    {
        [$server] = $this->runningAgent();
        $server->stopPublic();
        $server->startPublic();

        $this->assertNull($server->executePlacement(self::AGENT_TYPE, null));
        $awaiting = new ReflectionProperty(WorkerServer::class, 'agentsAwaitingStopReport')->getValue($server);
        $this->assertInstanceOf(AwaitingStopReportStart::class, $awaiting[self::AGENT_TYPE]);
        $this->assertTrue($awaiting[self::AGENT_TYPE]->placedByLeader);
    }

    /** A follower sends its own registered launch and the leader's exact order through the worker start. */
    public function testTheVisitDispatchUsesTheHostLaunchOnAPlacedWorker(): void
    {
        $enabled = getenv(EnvConstants::CLUSTER_ENABLED->name);
        try {
            putenv('CLUSTER_ENABLED=true');
            Hilos::$env = new EnvAccessor();
            Hilos::$cluster = new ClusterContext();
            Hilos::$cluster->registerLocalStart('abcdef0123456789');
            Hilos::$cluster->registerLeadership(new MembershipLeadership());
            $this->observeMaster('leader', 7);
            [$server, $manager, $link] = $this->serverWithWorker();
            $link->setIsMonopolistic(true);
            $mesh = new FakePlacementMesh(['follower' => ['slots=10']], linked: ['leader']);
            $placement = new ClusterPlacement('follower', $mesh, $server);
            Hilos::$cluster->registerPlacement($placement);
            $topics = new PlacementTopicsFixture('follower', $placement, rejoinStops: true);
            $topics->subscribe('leader');
            $order = new PlacementId('leader', 7, 4);
            $type = AnalyticsVisitsAgent::AGENT_TYPE;
            $mesh->receivePlaceRequest($placement, 'leader', new PeerPlaceAgentDTO($type, null, $order));
            self::assertCount(1, $link->sent);
            $start = WorkerDTO::factoryWorkerDTO($link->sent[0]);
            self::assertInstanceOf(AgentStartDTO::class, $start);
            self::assertSame('abcdef0123456789', $start->masterStart);
            self::assertSame(1, $start->startSequence);
            self::assertTrue($order->equals($start->placementId));
            self::assertNull($placement->confirmedLocalWorkerOrder($type));
            $link->acceptFrame(new WorkerAgentStartedDTO($type, $type));
            self::assertTrue($manager->isAgentStarted($type));
            self::assertTrue($order->equals($placement->confirmedLocalWorkerOrder($type)));
            $link->acceptFrame(new WorkerVisitClaimDTO(
                new VisitClaimData($type, $start->masterStart, 1, str_repeat('ac', 16), $order, false), 1, TimeHelper::nowMs() + 5000,
            ));
            // The fake placement port has no transport session to the elected leader.
            self::assertSame(DeliveryOutcome::NotDelivered, WorkerDTO::factoryWorkerDTO($link->sent[1])->outcome);

            $round = new VisitRestore(str_repeat('b', 32), 'generation');
            $this->restoreFreeze($server, $round);
            $server->rosterStepPublic();
            $stop = WorkerDTO::factoryWorkerDTO($link->sent[2]);
            $link->acceptFrame(WorkerAgentStoppedDTO::forOrder($type, $stop->stopId));
            $server->rosterStepPublic();
            $this->lift($server);
            $server->rosterStepPublic();
            $again = WorkerDTO::factoryWorkerDTO($link->sent[3]);
            self::assertEquals($round, $again->visitRestore);
            self::assertTrue($order->equals($again->placementId));
            self::assertSame($start->masterStart, $again->masterStart);
            self::assertSame(2, $again->startSequence);
            $link->acceptFrame(new WorkerAgentStartedDTO($type, $type));
            self::assertTrue($order->equals($placement->confirmedLocalWorkerOrder($type)));

            // A later restore without a cluster generation cannot reuse this round or fall back to an ordinary start.
            $this->restoreFreeze($server, new VisitRestore(str_repeat('c', 32), null));
            $server->rosterStepPublic();
            $stop = WorkerDTO::factoryWorkerDTO($link->sent[4]);
            $link->acceptFrame(WorkerAgentStoppedDTO::forOrder($type, $stop->stopId));
            $server->rosterStepPublic();
            $this->lift($server);
            $server->rosterStepPublic();
            self::assertCount(5, $link->sent);
            self::assertFalse($manager->hasAgent($type));
        } finally {
            putenv($enabled === false ? 'CLUSTER_ENABLED' : 'CLUSTER_ENABLED=' . $enabled);
        }
    }

    /**
     * The grant, report and adoption can all occur within one stand tick.
     *
     * @param ?bool $installed First worker answer, absent when the timer wins
     * @param bool $expired Whether the original installation deadline has passed
     */
    #[TestWith([false, false])]
    #[TestWith([null, true])]
    #[TestWith([true, true])]
    #[TestWith([true, false])]
    public function testVisitSettlementFollowsTheAdoptedOrder(?bool $installed, bool $expired): void
    {
        $this->withVisitHandover(function (
            StartAfterStopTestWorkerServer $server, StartAfterStopTestWorkerClient $link, AgentStartDTO $start,
            VisitClaimOutcomeDTO $grant, ClusterPlacement $placement, EventLoop $loop,
        ) use ($installed, $expired): void {
            $type = $start->agentId;
            $pending = new ReflectionProperty(WorkerServer::class, 'visitRestore');
            $link->acceptFrame(new WorkerVisitSettledDTO($type, str_repeat('b', 32), true));
            if ($expired) {
                $link->now += 5.0;
            }
            if ($installed === null) {
                $link->onTick();
            } else {
                $link->acceptFrame(new WorkerVisitSettledDTO($type, $grant->claimId, $installed));
            }
            $link->acceptFrame(new WorkerVisitSettledDTO($type, $grant->claimId, !$installed));
            $link->now += 6.0;
            $link->onTick();
            $link->acceptFrame($this->visitRequest($start, 2));
            self::assertCount(1, $link->sent);
            $link->acceptFrame(new WorkerVisitSettledDTO($type, $grant->claimId, true));
            self::assertSame([], $link->stoppedAgents);
            self::assertEquals($start->visitRestore, $pending->getValue($server));
            self::assertFalse($loop->hasReadyWork());

            $this->publishVisitOrder($placement, $start->placementId, 1);
            self::assertTrue($start->placementId->equals($placement->confirmedLocalWorkerOrder($type)));
            self::assertTrue($loop->hasReadyWork());
            $loop->tick();
            $placement->onMembershipLeadershipChanged();
            self::assertFalse($loop->hasReadyWork());
            if ($installed && !$expired) {
                self::assertNull($pending->getValue($server));
                self::assertSame([], $link->stoppedAgents);
                self::assertCount(1, $link->sent);
                return;
            }
            self::assertSame([[$type, null]], $link->stoppedAgents);
            self::assertNull($placement->confirmedLocalWorkerOrder($type));
            self::assertCount(2, $link->sent);
            $stop = WorkerDTO::factoryWorkerDTO($link->sent[1]);
            self::assertInstanceOf(AgentStopDTO::class, $stop);
            $link->acceptFrame(WorkerAgentStoppedDTO::forOrder($type, $stop->stopId));
            $server->advancePublic();
            self::assertCount(3, $link->sent);
            $next = WorkerDTO::factoryWorkerDTO($link->sent[2]);
            self::assertSame(2, $next->startSequence);
            self::assertSame($start->masterStart, $next->masterStart);
            self::assertTrue($start->placementId->equals($next->placementId));
            self::assertEquals($start->visitRestore, $next->visitRestore);
            $link->acceptFrame(new WorkerAgentStartedDTO($type, $type));
            $link->acceptFrame(new WorkerVisitSettledDTO($type, $grant->claimId, true));
            $placement->onMembershipLeadershipChanged();
            $loop->tick();
            self::assertSame([[$type, null]], $link->stoppedAgents);
            self::assertEquals($start->visitRestore, $pending->getValue($server));
        });
    }

    /**
     * @param ?bool $installed Whether success or loss was retained, null for expiry
     * @param bool $local Whether the successor changed the order on this very host
     */
    #[TestWith([false, true])]
    #[TestWith([null, true])]
    #[TestWith([null, false])]
    #[TestWith([true, true])]
    public function testVisitSettlementCannotReturnWithASupersededOrder(?bool $installed, bool $local): void
    {
        $this->withVisitHandover(function (
            StartAfterStopTestWorkerServer $server, StartAfterStopTestWorkerClient $link, AgentStartDTO $start,
            VisitClaimOutcomeDTO $grant, ClusterPlacement $placement, EventLoop $loop,
        ) use ($installed, $local): void {
            if ($installed !== null) {
                $link->acceptFrame(new WorkerVisitSettledDTO($start->agentId, $grant->claimId, $installed));
            } elseif ($local) {
                $link->now += 5.0;
                $link->onTick();
            }
            $this->publishVisitOrder($placement, $start->placementId, 1);
            $this->publishVisitOrder($placement, new PlacementId('successor', 8, 1), 2, $local ? 'host' : 'other');
            self::assertNull($placement->confirmedLocalWorkerOrder($start->agentId));
            // Both changes precede the worker link's next turn.
            $this->publishVisitOrder($placement, $start->placementId, 3);
            self::assertTrue($start->placementId->equals($placement->confirmedLocalWorkerOrder($start->agentId)));
            if ($installed === null && !$local) {
                // The replacement also retires a grant whose timer has yet to fire.
                $link->now += 5.0;
                $link->onTick();
            }
            $loop->tick();
            $link->acceptFrame(new WorkerVisitSettledDTO($start->agentId, $grant->claimId, true));
            self::assertCount(1, $link->sent);
            self::assertSame([], $link->stoppedAgents);
            self::assertEquals($start->visitRestore, new ReflectionProperty(WorkerServer::class, 'visitRestore')->getValue($server));
            self::assertFalse($loop->hasReadyWork());
        });
    }

    /** A placement wake can lose its authority before the worker gets its turn. */
    public function testVisitSettlementWaitsAgainUntilThePlacingLeaderReturns(): void
    {
        $this->withVisitHandover(function (
            StartAfterStopTestWorkerServer $server, StartAfterStopTestWorkerClient $link, AgentStartDTO $start,
            VisitClaimOutcomeDTO $grant, ClusterPlacement $placement, EventLoop $loop,
        ): void {
            $type = $start->agentId;
            $link->acceptFrame(new WorkerVisitSettledDTO($type, $grant->claimId, false));
            $this->publishVisitOrder($placement, $start->placementId, 1);
            self::assertTrue($loop->hasReadyWork());
            new ReflectionProperty(ClusterPlacement::class, 'tickNow')->setValue($placement, 1000.0);
            $placement->noteNodeOffline('successor', 1000.0);
            $loop->tick();
            self::assertSame([], $link->stoppedAgents);
            self::assertFalse($loop->hasReadyWork());
            $placement->noteNodeOnline('successor', 1000.0);
            self::assertNull($placement->confirmedLocalWorkerOrder($type));
            self::assertFalse($loop->hasReadyWork());
            $placement->onPlacingLeaderReturn('successor', 8);
            self::assertTrue($start->placementId->equals($placement->confirmedLocalWorkerOrder($type)));
            $loop->tick();
            self::assertSame([[$type, null]], $link->stoppedAgents);
            self::assertTrue($server->isAgentAwaitingStopReport($type));
        });
    }

    /** @param bool $freeze Whether a new roster round or IPC loss retires the queued success */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testVisitSettlementCannotCrossAFreezeOrLinkLoss(bool $freeze): void
    {
        $this->withVisitHandover(function (
            StartAfterStopTestWorkerServer $server, StartAfterStopTestWorkerClient $link, AgentStartDTO $start,
            VisitClaimOutcomeDTO $grant, ClusterPlacement $placement, EventLoop $loop,
        ) use ($freeze): void {
            $link->acceptFrame(new WorkerVisitSettledDTO($start->agentId, $grant->claimId, true));
            $this->publishVisitOrder($placement, $start->placementId, 1);
            self::assertTrue($loop->hasReadyWork());
            if ($freeze) {
                // Lift before the first roster portion, leaving the same execution and restore round.
                $this->close($server);
                $this->lift($server);
            } else {
                $link->retireIncomingAgentSends();
            }
            self::assertNull(new ReflectionProperty(WorkerClient::class, 'visitDispatch')->getValue($link));
            $loop->tick();
            self::assertEquals($start->visitRestore, new ReflectionProperty(WorkerServer::class, 'visitRestore')->getValue($server));
            self::assertSame([], $link->stoppedAgents);
            self::assertFalse($loop->hasReadyWork());
        });
    }

    /**
     * @param Closure(StartAfterStopTestWorkerServer, StartAfterStopTestWorkerClient, AgentStartDTO, VisitClaimOutcomeDTO,
     *     ClusterPlacement, EventLoop): void $run Settlement during the successor's placement rebuild
     */
    private function withVisitHandover(Closure $run): void
    {
        $enabled = getenv(EnvConstants::CLUSTER_ENABLED->name);
        $loop = new EventLoop();
        try {
            putenv('CLUSTER_ENABLED=true');
            Hilos::$env = new EnvAccessor();
            Hilos::$cluster = new ClusterContext();
            Hilos::$cluster->registerLocalStart('abcdef0123456789');
            $leader = $this->createStubForIntersectionOfInterfaces([Leadership::class, LeadershipTerm::class]);
            $leader->method('amLeader')->willReturn(true);
            $leader->method('hasQuorum')->willReturn(true);
            $leader->method('leaderId')->willReturn('host');
            $leader->method('term')->willReturn(7);
            Hilos::$cluster->registerLeadership($leader);
            $this->mountProtectedMode();
            [$server, $manager, $link] = $this->serverWithWorker();
            $link->setIsMonopolistic(true);
            $link->now = 1000.0;
            $placement = new ClusterPlacement('host', new FakePlacementMesh(['host' => ['slots=10']], online: ['host']), $server);
            Hilos::$cluster->registerPlacement($placement);
            new PlacementTopicsFixture('host', $placement, rejoinStops: true);
            $master = new StartAfterStopTestDaemonManager();
            $master->registerServer($server);
            new ReflectionMethod(DaemonManager::class, 'bindParkedSignalOwners')->invoke($master);
            $placement->onBecameLeader(1000.0, 7);
            $round = new VisitRestore(str_repeat('a', 32), 'generation');
            $server->expectVisitRestore(new VisitRestoreMark($round));
            $type = AnalyticsVisitsAgent::AGENT_TYPE;
            $placement->placeAgentOnNode($type, null, 'host');
            self::assertCount(1, $link->sent);
            $start = WorkerDTO::factoryWorkerDTO($link->sent[0]);
            self::assertEquals($round, $start->visitRestore);
            $link->acceptFrame(new WorkerAgentStartedDTO($type, $type));
            self::assertTrue($manager->isAgentStarted($type));
            $link->acceptFrame($this->visitRequest($start, 1));
            $grant = $link->writeOutcome();
            self::assertSame(DeliveryOutcome::Done, $grant->outcome);
            new ReflectionProperty(AbstractClient::class, 'readyWork')->setValue($link, $loop->createReadyWork($link->onTick(...)));
            $placement->onLostLeadership();
            $this->observeMaster('successor', 8);
            PlacementTopicsFixture::recognize($placement, 'successor', 8);
            self::assertTrue($start->placementId->equals($placement->localPlacementId($type)));
            self::assertNull($placement->confirmedLocalWorkerOrder($type));
            $run($server, $link, $start, $grant, $placement, $loop);
        } finally {
            $loop->close();
            putenv($enabled === false ? 'CLUSTER_ENABLED' : 'CLUSTER_ENABLED=' . $enabled);
        }
    }

    /**
     * @param ClusterPlacement $placement Former leader still hosting the worker
     * @param PlacementId $order Order confirmed by the successor
     * @param int $revision Complete view revision
     * @param string $node Host in this revision
     */
    private function publishVisitOrder(ClusterPlacement $placement, PlacementId $order, int $revision, string $node = 'host'): void
    {
        $type = AnalyticsVisitsAgent::AGENT_TYPE;
        $record = new PlacementRecord($type, null, $node, PlacementState::Started, placementId: $order, workerStarted: true);
        PlacementTopicsFixture::receiveView($placement, 'successor', new PlacementView(
            'successor', [$node => [new PeerPlacedAgentEntry($type, null)]], new PlacementSnapshot('successor', 8, $revision, [$record]),
        ));
    }

    /** A repeated settlement cannot act on the replacement. Both launches own their own dispatch scale. */
    public function testVisitDispatchSurvivesOnlyUntilItsExactSettlement(): void
    {
        [$server, $manager, $link, $first] = $this->visitServer();
        $type = AnalyticsVisitsAgent::AGENT_TYPE;
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $first->masterStart);
        self::assertSame(1, $first->startSequence);
        self::assertFalse($manager->isAgentStarted($type));
        $link->acceptFrame($this->visitRequest($first, 1));
        self::assertSame(DeliveryOutcome::Refused, WorkerDTO::factoryWorkerDTO($link->sent[1])->outcome);
        $link->acceptFrame(new WorkerAgentStartedDTO($type, $type));
        self::assertTrue($manager->isAgentStarted($type));

        $other = $server->addWorker(self::OTHER_WORKER);
        $request = $this->visitRequest($first, 2);
        $other->acceptFrame($request);
        self::assertSame(DeliveryOutcome::Refused, WorkerDTO::factoryWorkerDTO($other->sent[0])->outcome);
        $link->acceptFrame($request);
        $answer = $link->writeOutcome();
        self::assertEquals(new VisitClaimOutcomeDTO($type, $request->claim->claimId, 2, DeliveryOutcome::Done), $answer);
        $lost = new WorkerVisitSettledDTO($type, $answer->claimId, false);
        $other->acceptFrame($lost);
        self::assertSame([], $link->stoppedAgents);
        $link->acceptFrame($lost);
        self::assertSame([[$type, null]], $link->stoppedAgents);
        $stop = WorkerDTO::factoryWorkerDTO($link->sent[2]);
        self::assertInstanceOf(AgentStopDTO::class, $stop);
        $link->acceptFrame(WorkerAgentStoppedDTO::forOrder($type, $stop->stopId));
        $server->advancePublic();
        $second = WorkerDTO::factoryWorkerDTO($link->sent[3]);
        self::assertSame($first->masterStart, $second->masterStart);
        self::assertSame(2, $second->startSequence);
        $link->acceptFrame(new WorkerAgentStartedDTO($type, $type));
        $link->acceptFrame($this->visitRequest($first, 3));
        self::assertSame(DeliveryOutcome::Refused, WorkerDTO::factoryWorkerDTO($link->sent[4])->outcome);
        $link->acceptFrame($this->visitRequest($second, 4));
        $next = $link->writeOutcome();
        self::assertSame(DeliveryOutcome::Done, $next->outcome);
        $link->acceptFrame($lost);
        $link->acceptFrame(new WorkerVisitSettledDTO($type, $next->claimId, true));
        $link->acceptFrame(new WorkerVisitSettledDTO($type, $next->claimId, false));
        self::assertSame([[$type, null]], $link->stoppedAgents);
        self::assertTrue($manager->isAgentStarted($type));

        [, , , $cold] = $this->visitServer();
        self::assertNotSame($first->masterStart, $cold->masterStart);
        self::assertSame(1, $cold->startSequence);
    }

    /** @param bool $report Whether a late installed answer or the timer observes expiry first */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheVisitInstallDeadlineIsFixedByTheFirstByte(bool $report): void
    {
        [, , $link, $start] = $this->visitServer();
        $type = $start->agentId;
        $link->acceptFrame(new WorkerAgentStartedDTO($type, $type));
        $link->acceptFrame($this->visitRequest($start, 1, true));
        self::assertSame(DeliveryOutcome::Expired, WorkerDTO::factoryWorkerDTO($link->sent[1])->outcome);
        $request = $this->visitRequest($start, 2);
        $link->acceptFrame($request);
        $dispatch = new ReflectionProperty(WorkerClient::class, 'visitDispatch')->getValue($link);
        self::assertNull($dispatch->settleBy);
        $before = $link->pulseNow();
        $answer = $link->writeOutcome();
        self::assertSame(DeliveryOutcome::Done, $answer->outcome);
        $deadline = $dispatch->settleBy;
        self::assertGreaterThanOrEqual($before + 5.0, $deadline);
        self::assertLessThanOrEqual($link->pulseNow() + 5.0, $deadline);
        $link->acceptFrame($request);
        $link->acceptFrame($this->visitRequest($start, 3));
        self::assertSame($deadline, $dispatch->settleBy);
        $dispatch->settleBy = $link->pulseNow();
        $settled = new WorkerVisitSettledDTO($type, $answer->claimId, true);
        if ($report) {
            $link->acceptFrame($settled);
        } else {
            $link->onTick();
        }
        self::assertSame([[$type, null]], $link->stoppedAgents);
        $link->acceptFrame($settled);
        $link->onTick();
        self::assertCount(1, $link->stoppedAgents);
    }

    /** @param bool $restoring Whether the grant lost with the link belongs to a pending restore */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testVisitLossHandsTheAddressBackToPolicyAfterIssuance(bool $restoring): void
    {
        $round = $restoring ? new VisitRestore(str_repeat('e', 32), null) : null;
        [$server, $manager, $link, $start] = $this->visitServer($round);
        self::assertEquals($round, $start->visitRestore);
        $type = $start->agentId;
        $link->acceptFrame(new WorkerAgentStartedDTO($type, $type));
        $link->acceptFrame($this->visitRequest($start, 1));
        $answer = $link->writeOutcome();
        self::assertSame(DeliveryOutcome::Done, $answer->outcome);
        $duty = new AgentDeclarationDuty(5.0);
        $duty->replaceTargets([$type => new AgentId($type)]);
        $duty->reconcile($server, true);
        $duty->dispatch();
        self::assertFalse($duty->hasReadyWork());
        $loss = $this->createMock(AgentLossSink::class);
        $loss->expects(self::once())->method('reportAgentsLostWithWorker')->with(self::ORIGINAL_WORKER, true, [$type])
            ->willReturnCallback(static fn () => $duty->noteChanged($type));
        $manager->registerAgentLossSink($loss);
        $other = $server->addWorker(self::OTHER_WORKER);
        $other->setIsMonopolistic(true);
        new ReflectionMethod(WorkerClient::class, 'onClose')->invoke($link);
        self::assertTrue($duty->hasReadyWork());
        $duty->dispatch();
        self::assertCount(1, $other->sent);
        $next = WorkerDTO::factoryWorkerDTO($other->sent[0]);
        self::assertSame(2, $next->startSequence);
        self::assertSame($start->masterStart, $next->masterStart);
        self::assertEquals($round, $next->visitRestore);
        $other->acceptFrame(new WorkerAgentStartedDTO($type, $type));
        $other->acceptFrame(new WorkerVisitSettledDTO($type, $answer->claimId, false));
        $duty->dispatch();
        self::assertCount(1, $other->sent);
        self::assertTrue($manager->isAgentStarted($type));
    }

    /** A sent stop, a different report and a real report ahead of the last write are all too early. */
    public function testTheRestoreWalkSleepsUntilTheExactStopAndItsStreamedWrites(): void
    {
        [$server, $manager, $link, $start] = $this->visitServer();
        $type = $start->agentId;
        $link->acceptFrame(new WorkerAgentStartedDTO($type, $type));
        $link->acceptFrame($this->visitRequest($start, 1));
        $grant = $link->writeOutcome();
        $link->acceptFrame(new WorkerVisitSettledDTO($type, $grant->claimId, true));

        $loop = new EventLoop();
        $completed = 0;
        $switch = $this->createMock(ProtectedModeSwitch::class);
        $switch->expects(self::once())->method('onRosterStopped')->willReturnCallback(static function () use (&$completed): void {
            ++$completed;
        });
        Hilos::$cluster->registerProtectedMode($switch);
        new ReflectionProperty(WorkerServer::class, 'protectedModeRosterWork')->setValue(
            $server, $loop->createReadyWork($server->rosterStepPublic(...)),
        );
        try {
            $round = new VisitRestore(str_repeat('a', 32), null);
            $this->restoreFreeze($server, $round);
            self::assertTrue($loop->hasReadyWork());
            $loop->tick();
            $stop = WorkerDTO::factoryWorkerDTO($link->sent[1]);
            self::assertInstanceOf(AgentStopDTO::class, $stop);
            self::assertFalse($manager->hasAgent($type));
            self::assertSame(0, $completed);
            self::assertFalse($loop->hasReadyWork());
            $link->acceptFrame(WorkerAgentStoppedDTO::forOrder($type, $stop->stopId + 1));
            $link->acceptFrame(new WorkerAgentStoppedDTO($type));
            self::assertTrue($link->awaitsStopReport($type));
            $this->queueOldWrite($manager, static function (bool $applied): void {
                self::assertTrue($applied);
            });
            $link->acceptFrame(WorkerAgentStoppedDTO::forOrder($type, $stop->stopId));
            self::assertFalse($link->awaitsStopReport($type));
            self::assertSame(0, $completed);
            self::assertFalse($loop->hasReadyWork());
            $this->settleOldWrite();
            self::assertTrue($loop->hasReadyWork());
            $loop->tick();
            self::assertSame(1, $completed);
            $link->acceptFrame(WorkerAgentStoppedDTO::forOrder($type, $stop->stopId));
            self::assertFalse($loop->hasReadyWork());

            $this->mountProtectedMode();
            $server->resumeAgentsForProtectedMode();
            $loop->tick();
            self::assertEquals($round, WorkerDTO::factoryWorkerDTO($link->sent[2])->visitRestore);
        } finally {
            $loop->close();
        }
    }

    /** @param bool $retired Whether the worker had detached and its slot had been reused before the freeze */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAVisitProcessOutlivingItsLinkStillBlocksTheImport(bool $retired): void
    {
        Hilos::$cluster = new ClusterContext();
        Hilos::$env = new EnvAccessor();
        [$server, $manager, $link] = $this->serverWithWorker();
        $link->setIsMonopolistic(true);
        new ReflectionProperty(AbstractClient::class, 'transport')->setValue($link, $this->createStub(SocketTransportInterface::class));
        $process = $this->createStub(Process::class);
        $running = true;
        $process->method('getStatus')->willReturnCallback(static function () use (&$running): array {
            return [Process::STATUS_RUNNING => $running];
        });
        $process->method('hasExited')->willReturnCallback(static function () use (&$running): bool {
            return !$running;
        });
        $process->method('isInFlight')->willReturnCallback(static function () use (&$running): bool {
            return $running;
        });
        $key = WorkerConstants::TYPE_MONOPOLISTIC . WorkerConstants::KEY_SEPARATOR . self::ORIGINAL_WORKER;
        $slot = [
            WorkerConstants::FIELD_WORKER_PROCESS => $process,
            WorkerConstants::FIELD_WORKER_TYPE => WorkerConstants::TYPE_MONOPOLISTIC,
            WorkerConstants::FIELD_WORKER_INDEX => self::ORIGINAL_WORKER,
        ];
        new ReflectionProperty(WorkerServer::class, 'workers')->setValue($server, [$key => $slot]);
        new ReflectionProperty(WorkerServer::class, 'cachedLogDirectory')->setValue($server, '/tmp');
        $server->noteWorkerRegistered($link);
        $type = AnalyticsVisitsAgent::AGENT_TYPE;
        $server->ensureAgentUp($type, null);
        $link->acceptFrame(new WorkerAgentStartedDTO($type, $type));
        self::assertTrue($manager->isAgentStarted($type));
        $switch = $this->createMock(ProtectedModeSwitch::class);
        $switch->expects(self::once())->method('onRosterStopped')->willReturnCallback(static function () use (&$running): void {
            self::assertFalse($running);
        });
        Hilos::$cluster->registerProtectedMode($switch);
        $round = new VisitRestore(str_repeat('d', 32), null);
        if (!$retired) {
            $this->restoreFreeze($server, $round);
            $server->rosterStepPublic();
            self::assertTrue($link->awaitsStopReport($type));
        }
        new ReflectionMethod(WorkerClient::class, 'onClose')->invoke($link);
        $server->disconnectWorker(self::ORIGINAL_WORKER);
        self::assertFalse($manager->hasAgent($type));
        if ($retired) {
            new ReflectionMethod(WorkerServer::class, 'retireWorker')->invoke($server, $key, $slot);
            $replacement = $server->addWorker(self::ORIGINAL_WORKER);
            $replacement->setIsMonopolistic(true);
            $server->ensureAgentUp($type, null);
            $replacement->acceptFrame(new WorkerAgentStartedDTO($type, $type));
            $this->restoreFreeze($server, $round);
            $server->rosterStepPublic();
            $stop = WorkerDTO::factoryWorkerDTO($replacement->sent[1]);
            $replacement->acceptFrame(WorkerAgentStoppedDTO::forOrder($type, $stop->stopId));
        }
        $sweep = new ReflectionMethod(WorkerServer::class, 'tickWorkerProcesses');
        $sweep->invoke($server);
        $server->rosterStepPublic();
        $running = false;
        $sweep->invoke($server);
        $server->rosterStepPublic();
        $server->rosterStepPublic();
    }

    /** @param bool $timeout Whether the deadline or a negative result ends the first installation */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheFirstDispatchAfterAnInactiveRestartKeepsTheRoundThroughReplacement(bool $timeout): void
    {
        $directory = tempnam(sys_get_temp_dir(), 'visit-start');
        unlink($directory);
        mkdir($directory);
        $log = getenv(EnvConstants::DAEMON_LOG_FILE->name);
        $file = $directory . '/' . ProtectedModeFreezeStore::FILE_NAME;
        try {
            putenv(EnvConstants::DAEMON_LOG_FILE->name . '=' . $directory . '/daemon.log');
            Hilos::$env = new EnvAccessor();
            Hilos::$cluster = new ClusterContext();
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, StartAfterStopAnalyticsHilos::class);
            $round = new VisitRestore(str_repeat('d', 32), null);
            $store = new ProtectedModeFreezeStore();
            $store->recordVisitRestore(new VisitRestoreMark($round));
            $store->forget();
            $original = file_get_contents($file);
            $this->mountProtectedMode();
            $master = new StartAfterStopTestDaemonManager();
            [$server, , $link] = $this->serverWithWorker();
            $master->registerServer($server);
            new ReflectionMethod(DaemonManager::class, 'restoreProtectedModeFreeze')->invoke($master);
            $link->setIsMonopolistic(true);
            $type = AnalyticsVisitsAgent::AGENT_TYPE;
            $server->ensureAgentUp($type, null);
            $start = WorkerDTO::factoryWorkerDTO($link->sent[0]);
            self::assertEquals($round, $start->visitRestore);
            self::assertSame(1, $start->startSequence);
            $link->acceptFrame(new WorkerAgentStartedDTO($type, $type));
            $link->acceptFrame($this->visitRequest($start, 1));
            $first = $link->writeOutcome();
            self::assertSame(DeliveryOutcome::Done, $first->outcome);
            if ($timeout) {
                new ReflectionProperty(WorkerClient::class, 'visitDispatch')->getValue($link)->settleBy = $link->pulseNow();
                $link->onTick();
            } else {
                $link->acceptFrame(new WorkerVisitSettledDTO($type, $first->claimId, false));
            }
            $link->acceptFrame(WorkerAgentStoppedDTO::forOrder($type, WorkerDTO::factoryWorkerDTO($link->sent[1])->stopId));
            $server->advancePublic();
            $next = WorkerDTO::factoryWorkerDTO($link->sent[2]);
            self::assertSame(2, $next->startSequence);
            self::assertEquals($round, $next->visitRestore);
            $link->acceptFrame(new WorkerAgentStartedDTO($type, $type));
            $link->acceptFrame($this->visitRequest($next, 2));
            $current = $link->writeOutcome();
            self::assertSame(DeliveryOutcome::Done, $current->outcome);
            $pending = new ReflectionProperty(WorkerServer::class, 'visitRestore');
            $link->acceptFrame(new WorkerVisitSettledDTO($type, $first->claimId, true));
            self::assertEquals($round, $pending->getValue($server));
            $link->acceptFrame(new WorkerVisitSettledDTO($type, $current->claimId, true));
            self::assertNull($pending->getValue($server));
            self::assertSame($original, file_get_contents($file));
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
            rmdir($directory);
            putenv($log === false ? 'DAEMON_LOG_FILE' : 'DAEMON_LOG_FILE=' . $log);
        }
    }

    /** A replay survives failure, a newer round supersedes it and only timely success consumes that round. */
    public function testVisitRestoreFollowsDispatchUntilAnExactInstallation(): void
    {
        [$server, , $link, $start] = $this->visitServer();
        $type = $start->agentId;
        $link->acceptFrame(new WorkerAgentStartedDTO($type, $type));
        $first = new VisitRestore(str_repeat('a', 32), null);
        $second = new VisitRestore(str_repeat('b', 32), null);
        $this->restoreFreeze($server, $first);
        $server->rosterStepPublic();
        $link->acceptFrame(WorkerAgentStoppedDTO::forOrder($type, WorkerDTO::factoryWorkerDTO($link->sent[1])->stopId));
        $server->rosterStepPublic();
        $this->lift($server);
        $server->rosterStepPublic();
        $replay = WorkerDTO::factoryWorkerDTO($link->sent[2]);
        self::assertEquals($first, $replay->visitRestore);
        $link->acceptFrame(new WorkerAgentStartedDTO($type, $type));
        $link->acceptFrame($this->visitRequest($replay, 1));
        $late = $link->writeOutcome();
        self::assertSame(DeliveryOutcome::Done, $late->outcome);
        new ReflectionProperty(WorkerClient::class, 'visitDispatch')->getValue($link)->settleBy = $link->pulseNow();
        $link->acceptFrame(new WorkerVisitSettledDTO($type, $late->claimId, true));
        $link->acceptFrame(WorkerAgentStoppedDTO::forOrder($type, WorkerDTO::factoryWorkerDTO($link->sent[3])->stopId));
        $server->advancePublic();
        $replacement = WorkerDTO::factoryWorkerDTO($link->sent[4]);
        self::assertEquals($first, $replacement->visitRestore);
        $link->acceptFrame(new WorkerAgentStartedDTO($type, $type));
        $link->acceptFrame($this->visitRequest($replacement, 2));
        $old = $link->writeOutcome();
        self::assertSame(DeliveryOutcome::Done, $old->outcome);
        $this->restoreFreeze($server, $second);
        $link->acceptFrame(new WorkerVisitSettledDTO($type, $old->claimId, true));
        $server->rosterStepPublic();
        $link->acceptFrame(WorkerAgentStoppedDTO::forOrder($type, WorkerDTO::factoryWorkerDTO($link->sent[5])->stopId));
        $server->rosterStepPublic();
        $this->lift($server);
        $server->rosterStepPublic();
        $next = WorkerDTO::factoryWorkerDTO($link->sent[6]);
        self::assertEquals($second, $next->visitRestore);
        $link->acceptFrame(new WorkerAgentStartedDTO($type, $type));
        $link->acceptFrame($this->visitRequest($next, 3));
        $current = $link->writeOutcome();
        self::assertSame(DeliveryOutcome::Done, $current->outcome);
        $link->acceptFrame(new WorkerVisitSettledDTO($type, $old->claimId, true));
        $link->acceptFrame(new WorkerVisitSettledDTO($type, $current->claimId, true));
        $this->mountProtectedMode();
        $this->close($server);
        $server->rosterStepPublic();
        $link->acceptFrame(WorkerAgentStoppedDTO::forOrder($type, WorkerDTO::factoryWorkerDTO($link->sent[7])->stopId));
        $this->lift($server);
        $server->rosterStepPublic();
        $ordinary = WorkerDTO::factoryWorkerDTO($link->sent[8]);
        self::assertNull($ordinary->visitRestore);
        self::assertSame($start->masterStart, $ordinary->masterStart);
        self::assertSame(5, $ordinary->startSequence);
    }

    /**
     * @param StartAfterStopTestWorkerServer $server Node receiving the freeze
     * @param VisitRestore $round Exact attempt and generation
     */
    private function restoreFreeze(StartAfterStopTestWorkerServer $server, VisitRestore $round): void
    {
        $this->mountProtectedMode();
        RtSyncApplicator::applyUpdated(new RtSyncUpdatedSignalData(
            ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::ID, [
                ProtectedModeRuntime::phase => ProtectedModeRuntime::PHASE_ACTIVATING,
                ProtectedModeRuntime::entryMode => ProtectedModeRuntime::ENTRY_MODE_FREEZE,
                ProtectedModeRuntime::operation => BackupAgent::RESTORE_OPERATION,
                ProtectedModeRuntime::initiatorAgentType => BackupAgent::AGENT_TYPE,
                ProtectedModeRuntime::freezeAttemptId => $round->freezeAttemptId,
                ProtectedModeRuntime::freezeId => $round->freezeId,
            ],
        ), false);
        $server->stopAgentsForProtectedMode(BackupAgent::AGENT_TYPE, null);
    }

    /** A positive decision queued before the full freeze must change at its actual IPC turn. */
    public function testFreezeRevokesAnUnwrittenVisitOutcome(): void
    {
        [$server, , $link, $start] = $this->visitServer();
        $this->mountProtectedMode();
        $link->acceptFrame(new WorkerAgentStartedDTO($start->agentId, $start->agentId));
        $link->acceptFrame($this->visitRequest($start, 1));
        self::assertSame(DeliveryOutcome::Done, $link->peekOutcome()->outcome);
        $this->close($server);
        $this->lift($server);
        self::assertSame(DeliveryOutcome::Unknown, $link->writeOutcome()->outcome);
        self::assertSame([], $link->stoppedAgents);
    }

    /**
     * @param ?VisitRestore $round Restore completed before taking a seat
     * @return array{StartAfterStopTestWorkerServer, StartAfterStopTestAgentManagerDaemon, StartAfterStopTestWorkerClient, AgentStartDTO} Dispatch
     */
    private function visitServer(?VisitRestore $round = null): array
    {
        Hilos::$cluster = new ClusterContext();
        Hilos::$env ??= new EnvAccessor();
        self::assertFalse(Hilos::$cluster->isEnabled());
        [$server, $manager, $link] = $this->serverWithWorker();
        $link->setIsMonopolistic(true);
        if ($round !== null) {
            $this->restoreFreeze($server, $round);
            $server->rosterStepPublic();
            $this->lift($server);
            $server->rosterStepPublic();
        }
        $server->ensureAgentUp(AnalyticsVisitsAgent::AGENT_TYPE, null);
        self::assertCount(1, $link->sent);
        $start = WorkerDTO::factoryWorkerDTO($link->sent[0]);
        self::assertInstanceOf(AgentStartDTO::class, $start);
        self::assertSame(AnalyticsVisitsAgent::AGENT_TYPE, $start->agentId);
        return [$server, $manager, $link, $start];
    }

    /**
     * @param AgentStartDTO $start Original dispatch
     * @param int $number Attempt number
     * @param bool $expired Whether the request reached its deadline
     * @return WorkerVisitClaimDTO Serialized through the same link as the startup report
     */
    private function visitRequest(AgentStartDTO $start, int $number, bool $expired = false): WorkerVisitClaimDTO
    {
        return new WorkerVisitClaimDTO(
            new VisitClaimData(
                $start->agentId, $start->masterStart, $start->startSequence, str_repeat((string)$number, 32), $start->placementId, false,
            ),
            $number, TimeHelper::nowMs() + ($expired ? 0 : 5000),
        );
    }

    /** Restarting the same placement on another link advances the master's number once. */
    public function testPlacementAndDispatchNumberReachEachNewInstanceBeforeItsStartHook(): void
    {
        [$server, $manager, $original, $placement, , $order] = $this->managedAgent();
        $worker = $this->receivingWorker($original);
        self::assertCount(1, $original->sent);
        $first = WorkerDTO::factoryWorkerDTO($original->sent[0]);
        self::assertInstanceOf(AgentStartDTO::class, $first);
        self::assertTrue($order->equals($first->placementId));
        self::assertSame(1, $first->startSequence);
        $agent = $worker->start($first);
        self::assertSame([[$first->placementId, 1]], $agent->starts);
        self::assertTrue($manager->isAgentStarted(self::AGENT_TYPE));

        $repeat = new AgentStartDTO(self::AGENT_TYPE, placementId: new PlacementId('leader', 7, 9), startSequence: 11);
        self::assertSame($agent, $worker->start($repeat));
        self::assertSame([[$first->placementId, 1]], $agent->bindings);
        self::assertSame([[$first->placementId, 1]], $agent->starts);

        $roster = $this->createStub(LiveConnectionRoster::class);
        $roster->method('liveAcceptKeys')->willReturn(['still-open']);
        $server->setLiveConnectionRoster($roster);
        $placement->beginInPlaceRestart(self::AGENT_TYPE, null);
        $server->restartAgentHere(self::AGENT_TYPE, null, true);
        $other = $server->addWorker(self::OTHER_WORKER);
        $server->advancePublic();
        self::assertTrue($server->isAgentAwaitingStopReport(self::AGENT_TYPE));
        self::assertCount(2, $original->sent);
        self::assertInstanceOf(AgentStopDTO::class, WorkerDTO::factoryWorkerDTO($original->sent[1]));
        self::assertSame([], $other->sent);

        $server->disconnectWorker(self::ORIGINAL_WORKER);
        $server->advancePublic();
        self::assertCount(1, $other->sent);
        $next = WorkerDTO::factoryWorkerDTO($other->sent[0]);
        self::assertInstanceOf(AgentStartDTO::class, $next);
        self::assertSame(['still-open'], $next->liveAcceptKeys);
        self::assertTrue($order->equals($next->placementId));
        self::assertSame(2, $next->startSequence);
        $replacement = $this->receivingWorker($other)->start($next);
        self::assertNotSame($agent, $replacement);
        self::assertSame([[$next->placementId, 2]], $replacement->starts);
        self::assertTrue($manager->isAgentStarted(self::AGENT_TYPE));
        self::assertSame(self::OTHER_WORKER, $manager->getAgentWorkerId(self::AGENT_TYPE));
    }

    /** A missing field and a field sent as null have different meanings on this link. */
    public function testOlderStartsAndIndependentOptionalFieldsRoundTripButInvalidValuesAreRefused(): void
    {
        $early = [WorkerDTO::TYPE => AgentStartDTO::MESSAGE_TYPE, AgentConstants::FIELD_AGENT_ID => self::AGENT_TYPE];
        $canonical = $early + [AgentConstants::FIELD_LIVE_ACCEPT_KEYS => []];
        self::assertSame($canonical, AgentStartDTO::fromArray($early)->toArray());
        self::assertSame($canonical, AgentStartDTO::fromArray($early + [AgentConstants::FIELD_LIVE_ACCEPT_KEYS => null])->toArray());

        $old = $early + [AgentConstants::FIELD_LIVE_ACCEPT_KEYS => ['open']];
        self::assertSame($old, AgentStartDTO::fromArray($early + [AgentConstants::FIELD_LIVE_ACCEPT_KEYS => [null, '', 'open']])->toArray());
        $order = ['leaderNodeId' => 'placing-node', 'term' => 0, 'sequence' => 5];
        foreach ([[], ['placementId' => $order], ['startSequence' => 8], ['placementId' => $order, 'startSequence' => 8]] as $fields) {
            $start = WorkerDTO::factoryWorkerDTO(json_encode($old + $fields, JSON_THROW_ON_ERROR));
            self::assertInstanceOf(AgentStartDTO::class, $start);
            self::assertSame($old + $fields, $start->toArray());
            self::assertEquals($start, AgentStartDTO::fromArray($start->toArray()));
            $worker = new StartAfterStopTestWorker(self::ORIGINAL_WORKER, $this->createStub(WorkerDaemonClient::class));
            self::assertSame([[$start->placementId, $start->startSequence]], $worker->start($start)->starts);
        }

        foreach ([
            AgentConstants::FIELD_LIVE_ACCEPT_KEYS => ['open'],
            'placementId' => [null, 'placing-node', [], ['term' => -1] + $order, ['sequence' => 0] + $order, ['leaderNodeId' => ' '] + $order],
            'startSequence' => [null, '8', 1.5, false, 0, -1],
        ] as $key => $mistakes) {
            foreach ($mistakes as $value) {
                $json = json_encode([$key => $value] + $old, JSON_THROW_ON_ERROR);
                try {
                    WorkerDTO::factoryWorkerDTO($json);
                    self::fail('Accepted malformed start ' . $json);
                } catch (InvalidFormatException $failure) {
                    self::assertNotSame('', $failure->getMessage());
                }
            }
        }
    }

    public function testRestartRefusesWhenTheOldRosterRecordCannotBeStopped(): void
    {
        [$server] = $this->runningAgent();
        $server->disconnectWorker(self::ORIGINAL_WORKER);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('could not be stopped');
        $server->restartAgentHere(self::AGENT_TYPE, null, false);
    }

    public function testAClosedLinkEndsTheStopWaitAndStartsOnAnotherWorker(): void
    {
        [$server, $manager] = $this->runningAgent();
        $server->stopPublic();
        $server->startPublic();
        $other = $server->addWorker(self::OTHER_WORKER);
        $server->disconnectWorker(self::ORIGINAL_WORKER);

        $server->advancePublic();

        $this->assertFalse($server->isAgentAwaitingStopReport(self::AGENT_TYPE));
        $this->assertSame([self::AGENT_TYPE], $other->startedAgentTypes);
        $this->assertSame(self::OTHER_WORKER, $manager->getAgentWorkerId(self::AGENT_TYPE));
    }

    public function testGateRefusalAfterStopReportAnswersTheDeferredStart(): void
    {
        [$server, $manager, $original] = $this->runningAgent();
        $sink = new StartAfterStopTestStartSink();
        $manager->registerAgentStartSink($sink);
        $server->stopPublic();
        $server->startPublic();
        $server->refuseRtClaim(self::AGENT_TYPE, null);
        $original->reportStop();

        $server->advancePublic();

        $this->assertSame([self::AGENT_TYPE], $sink->failedAgentIds);
        $this->assertFalse($manager->hasAgent(self::AGENT_TYPE));
    }

    public function testAnotherStartAfterTheReportLeavesTheWaitForItsVerdict(): void
    {
        [$server, $manager, $original] = $this->runningAgent();
        $sink = new StartAfterStopTestStartSink();
        $manager->registerAgentStartSink($sink);
        $server->stopPublic();
        $server->startPublic();
        $server->refuseRtClaim(self::AGENT_TYPE, null);
        $original->reportStop();

        $server->startPublic();
        $this->assertTrue($server->isAgentAwaitingStopReport(self::AGENT_TYPE));
        $server->advancePublic();

        $this->assertSame([self::AGENT_TYPE], $sink->failedAgentIds);
    }

    public function testAStartFailureAfterTheOldLinkClosesAnswersTheDeferredStart(): void
    {
        [$server, $manager] = $this->runningAgent();
        $sink = new StartAfterStopTestStartSink();
        $manager->registerAgentStartSink($sink);
        $server->stopPublic();
        $server->startPublic();
        $server->disconnectWorker(self::ORIGINAL_WORKER);

        $server->advancePublic();

        $this->assertSame([self::AGENT_TYPE], $sink->failedAgentIds);
        $this->assertFalse($manager->hasAgent(self::AGENT_TYPE));
    }

    public function testStopCancelsAStartWaitingForItsEarlierStopReport(): void
    {
        [$server, , $original] = $this->runningAgent();
        $server->stopPublic();
        $server->startPublic();

        $server->stopPublic();
        $original->reportStop();
        $server->advancePublic();

        $this->assertFalse($server->isAgentAwaitingStopReport(self::AGENT_TYPE));
        $this->assertSame([self::AGENT_TYPE], $original->startedAgentTypes);
    }

    public function testDeferredStartCountsAsUnderWayForTheMastersFrameHold(): void
    {
        [$server, $manager] = $this->runningAgent();
        $server->stopPublic();
        $server->startPublic();
        $this->assertTrue($server->isAgentAwaitingStopReport(self::AGENT_TYPE));
        $daemon = new ReflectionClass(StartAfterStopTestDaemonManager::class)->newInstanceWithoutConstructor();
        new ReflectionProperty(DaemonManager::class, 'agentManagerDaemon')->setValue($daemon, $manager);

        $this->assertTrue(new ReflectionClass(DaemonManager::class)
            ->getMethod('isAgentStartUnderWay')->invoke($daemon, $server, self::AGENT_TYPE));
    }

    /** The master's private wait and the report/refreeze window cannot be observed reliably on the stand. */
    public function testReportUnderRefreezeRefusesTheWaitButTheNextLiftReturnsTheAgent(): void
    {
        [$server, $manager, $original] = $this->waitingReplay();
        $sink = new StartAfterStopTestStartSink();
        $manager->registerAgentStartSink($sink);
        $this->close($server);
        $server->rosterStepPublic();
        $this->assertTrue($original->awaitsStopReport(self::AGENT_TYPE));
        $this->assertSame([[self::AGENT_TYPE, null]], $original->stoppedAgents);

        $original->reportStop();
        $server->advancePublic();
        $this->assertSame([self::AGENT_TYPE], $sink->failedAgentIds);
        $this->assertSame([self::AGENT_TYPE], $original->startedAgentTypes);

        $this->lift($server);
        $server->rosterStepPublic();
        $server->advancePublic();
        $server->rosterStepPublic();
        $this->assertSame([self::AGENT_TYPE, self::AGENT_TYPE], $original->startedAgentTypes);
        $this->assertTrue($manager->hasAgent(self::AGENT_TYPE));
    }

    public function testReportAfterLiftBeforeReplayStartsOnlyOneNewInstance(): void
    {
        [$server, , $original] = $this->waitingReplay();
        $this->close($server);
        $server->rosterStepPublic();
        $this->lift($server);
        $this->assertSame([[self::AGENT_TYPE, null]], $original->startedAgents);

        $original->reportStop();
        $server->advancePublic();
        $this->assertSame([[self::AGENT_TYPE, null], [self::AGENT_TYPE, null]], $original->startedAgents);
        $server->rosterStepPublic();
        $server->advancePublic();
        $this->lift($server);
        $server->rosterStepPublic();
        $this->assertSame([[self::AGENT_TYPE, null], [self::AGENT_TYPE, null]], $original->startedAgents);
        $this->assertSame([], $this->waitingReplayIndex($server));
    }

    public function testLiftAndItsReplayPortionStillWaitForTheOldReport(): void
    {
        [$server, , $original] = $this->waitingReplay();
        $this->close($server);
        $server->rosterStepPublic();
        $this->assertTrue($server->awaitsProtectedModeResume(self::AGENT_TYPE, null));
        $this->assertSame(1, $server->getProtectedModeAgentDiagnostics()[ProtectedModeRuntime::stoppedAgentCount]);
        $this->lift($server);
        $server->rosterStepPublic();
        $server->advancePublic();
        $server->rosterStepPublic();
        $this->assertSame([[self::AGENT_TYPE, null]], $original->startedAgents);
        $this->assertTrue($server->isAgentAwaitingStopReport(self::AGENT_TYPE));
        $this->assertFalse($server->awaitsProtectedModeResume(self::AGENT_TYPE, null));
        $this->assertSame(0, $server->getProtectedModeAgentDiagnostics()[ProtectedModeRuntime::stoppedAgentCount]);

        $original->reportStop();
        $server->advancePublic();
        $server->advancePublic();
        $this->lift($server);
        $server->rosterStepPublic();
        $this->assertSame([[self::AGENT_TYPE, null], [self::AGENT_TYPE, null]], $original->startedAgents);
        $this->assertSame([], $this->waitingReplayIndex($server));
    }

    public function testDepartedOldLinkKeepsTheWriteBarrierAndThenUsesAnotherWorker(): void
    {
        [$server, $manager, $original] = $this->waitingReplay();
        $other = $server->addWorker(self::OTHER_WORKER);
        $events = [];
        $this->queueOldWrite($manager, static function (bool $applied) use (&$events): void {
            self::assertTrue($applied);
            $events[] = 'old write';
        });
        $other->onAgentStart = static function (string $type, ?string $index) use (&$events): void {
            self::assertSame(['old write'], $events);
            self::assertSame(11, Hilos::$rt->hilosTableLagRuntime->windowMs);
            $events[] = 'start';
        };
        $this->close($server);
        $server->rosterStepPublic();
        $this->lift($server);
        $server->rosterStepPublic();
        $server->disconnectWorker(self::ORIGINAL_WORKER);
        $server->advancePublic();
        $this->assertSame([[self::AGENT_TYPE, null]], $original->startedAgents);
        $this->assertSame([], $other->startedAgents);
        $this->assertSame([], $events);

        $this->settleOldWrite();
        $server->advancePublic();
        $server->advancePublic();
        $this->lift($server);
        $server->rosterStepPublic();
        $this->assertSame(['old write', 'start'], $events);
        $this->assertSame([[self::AGENT_TYPE, null]], $other->startedAgents);
        $this->assertSame(self::OTHER_WORKER, $manager->getAgentWorkerId(self::AGENT_TYPE));
        $this->assertSame([], $this->waitingReplayIndex($server));
    }

    /** @return array<string, array{bool}> Ordinary request before or after the freeze's replay request */
    public static function ordinaryRequestOrders(): array
    {
        return ['before replay' => [true], 'after replay' => [false]];
    }

    /** @param bool $ordinaryFirst Whether the ordinary request precedes the first replay */
    #[DataProvider('ordinaryRequestOrders')]
    public function testOrdinaryRequestKeepsReplayOriginSanctionAndPreferredWorker(bool $ordinaryFirst): void
    {
        [$server, $manager, $original] = $this->stoppedForFreeze('42');
        $other = $server->addWorker(self::OTHER_WORKER);
        $agentId = self::AGENT_TYPE . AgentConstants::ID_SEPARATOR . '42';
        if ($ordinaryFirst) {
            $server->startPublic('42');
        }
        $this->lift($server);
        $server->rosterStepPublic();
        if (!$ordinaryFirst) {
            $server->startPublic('42');
        }
        $waits = new ReflectionProperty(WorkerServer::class, 'agentsAwaitingStopReport')->getValue($server);
        $this->assertTrue($waits[$agentId]->protectedModeReplay);
        $this->assertTrue($waits[$agentId]->placedByLeader);
        $this->assertSame(self::ORIGINAL_WORKER, $waits[$agentId]->preferredWorkerId);
        $this->assertSame($original, $waits[$agentId]->awaitedWorker);

        // A reentrant refreeze at the wake must already see the merged wait and its replay index.
        $server->setAgentHoldWake(function (?string $woken) use ($server, $agentId): void {
            self::assertSame($agentId, $woken);
            $server->setAgentHoldWake(null);
            self::assertArrayHasKey($agentId, $this->waitingReplayIndex($server));
            $this->close($server);
        });
        $server->startPublic('42');
        $original->reportStop('42');
        $server->advancePublic();
        $server->rosterStepPublic();
        $this->assertTrue($server->awaitsProtectedModeResume(self::AGENT_TYPE, '42'));
        $this->lift($server);
        $server->rosterStepPublic();
        $server->advancePublic();
        $this->assertSame([[self::AGENT_TYPE, '42'], [self::AGENT_TYPE, '42']], $original->startedAgents);
        $this->assertSame([], $other->startedAgents);
        $this->assertSame(self::ORIGINAL_WORKER, $manager->getAgentWorkerId($agentId));
    }

    /** @return array<string, array{bool}> Both ordinary local and leader-sanctioned waits */
    public static function ordinaryWaitKinds(): array
    {
        return ['local start' => [false], 'leader placement' => [true]];
    }

    /** @param bool $placedByLeader Whether placement sanctions the ordinary start */
    #[DataProvider('ordinaryWaitKinds')]
    public function testUnmarkedWaitIsNotInheritedOrRetriedAfterFreezeRefusal(bool $placedByLeader): void
    {
        [$server, $manager, $original] = $this->runningAgent();
        $this->mountProtectedMode();
        $sink = new StartAfterStopTestStartSink();
        $manager->registerAgentStartSink($sink);
        $server->stopPublic();
        if ($placedByLeader) {
            $this->assertNull($server->executePlacement(self::AGENT_TYPE, null));
        } else {
            $server->startPublic();
        }
        $this->assertSame([], $this->waitingReplayIndex($server));
        $this->close($server);
        $server->rosterStepPublic();
        $this->assertSame([], $server->getProtectedModeStoppedAgents());
        $original->reportStop();
        $server->advancePublic();
        $this->assertSame([self::AGENT_TYPE], $sink->failedAgentIds);
        $this->lift($server);
        $server->rosterStepPublic();
        $server->advancePublic();
        $this->assertSame([[self::AGENT_TYPE, null]], $original->startedAgents);
        $this->assertFalse($manager->hasAgent(self::AGENT_TYPE));
    }

    public function testExplicitStopRemovesWaitingReplayBeforeAnotherRefreeze(): void
    {
        [$server, , $original] = $this->waitingReplay();
        $this->assertCount(1, $this->waitingReplayIndex($server));
        $server->stopPublic();
        $this->assertSame([], $this->waitingReplayIndex($server));
        $this->close($server);
        $server->rosterStepPublic();
        $original->reportStop();
        $server->advancePublic();
        $this->lift($server);
        $server->rosterStepPublic();
        $server->advancePublic();
        $this->assertSame([], $server->getProtectedModeStoppedAgents());
        $this->assertSame([[self::AGENT_TYPE, null]], $original->startedAgents);
    }

    public function testReadReportWaitsForRealStreamSettlementBeforeTheNewInstanceWrites(): void
    {
        [$server, $manager, $original] = $this->waitingReplay();
        $events = [];
        $this->queueOldWrite($manager, static function (bool $applied) use (&$events): void {
            self::assertTrue($applied);
            self::assertSame(11, Hilos::$rt->hilosTableLagRuntime->windowMs);
            $events[] = 'old write';
        });
        $original->onAgentStart = static function (string $type, ?string $index) use (&$events): void {
            self::assertSame(['old write'], $events, 'No old write may remain unsettled at the actual start');
            self::assertSame(11, Hilos::$rt->hilosTableLagRuntime->windowMs);
            RtSyncApplicator::applyUpdated(new RtSyncUpdatedSignalData(
                TableLagRuntime::RT_ITEM, TableLagRuntime::ID, [TableLagRuntime::windowMs => 29],
            ), false);
            $events[] = 'new instance';
        };
        $this->close($server);
        $server->rosterStepPublic();
        $original->reportStop();
        $this->assertFalse($original->awaitsStopReport(self::AGENT_TYPE));
        $server->advancePublic();
        $this->lift($server);
        $server->rosterStepPublic();
        $server->advancePublic();
        $this->assertSame([], $events);
        $this->assertSame([[self::AGENT_TYPE, null]], $original->startedAgents);
        $this->assertSame(0, Hilos::$rt->hilosTableLagRuntime->windowMs);

        $this->settleOldWrite();
        $server->advancePublic();
        $server->advancePublic();
        $this->lift($server);
        $server->rosterStepPublic();
        $this->assertSame(['old write', 'new instance'], $events);
        $this->assertSame([[self::AGENT_TYPE, null], [self::AGENT_TYPE, null]], $original->startedAgents);
        $this->assertSame(29, Hilos::$rt->hilosTableLagRuntime->windowMs, 'The old tail cannot overwrite the new instance');
        $this->assertSame([], $this->waitingReplayIndex($server));
    }

    public function testReportBeforeFirstPreparationPortionCannotEraseTheRefreezeSnapshot(): void
    {
        [$server, , $original] = $this->waitingReplay();
        $this->close($server);
        $original->reportStop();
        $server->advancePublic();
        $this->assertSame([], $this->waitingReplayIndex($server));
        $this->assertTrue($server->awaitsProtectedModeResume(self::AGENT_TYPE, null));
        $this->assertSame(1, $server->getProtectedModeAgentDiagnostics()[ProtectedModeRuntime::stoppedAgentCount]);
        $server->rosterStepPublic();
        $this->lift($server);
        $server->rosterStepPublic();
        $server->advancePublic();
        $this->assertSame([[self::AGENT_TYPE, null], [self::AGENT_TYPE, null]], $original->startedAgents);
    }

    public function testLiftCancelsPartialPreparationAndAnotherCloseLiftKeepsOneActualStart(): void
    {
        [$server, $manager, $original] = $this->waitingReplay();
        $this->fillPreparation($manager);
        $this->close($server);
        $server->rosterStepPublic();
        $this->assertNotNull(new ReflectionProperty(WorkerServer::class, 'protectedModeStopPreparation')->getValue($server));
        $this->lift($server);
        $this->close($server);
        $original->reportStop();
        $server->advancePublic();
        $server->rosterStepPublic();
        $this->assertNotNull(new ReflectionProperty(WorkerServer::class, 'protectedModeStopPreparation')->getValue($server));
        $this->assertSame(1, $server->getProtectedModeAgentDiagnostics()[ProtectedModeRuntime::stoppedAgentCount]);

        $this->lift($server);
        $server->rosterStepPublic();
        $server->advancePublic();
        $this->lift($server);
        $server->rosterStepPublic();
        $this->assertSame([[self::AGENT_TYPE, null], [self::AGENT_TYPE, null]], $original->startedAgents);
        $this->assertSame([], $this->waitingReplayIndex($server));
    }

    public function testStopLogKeepsTheDistinctRequestCountAfterWaitsEndAndPrintsZeroToo(): void
    {
        [$server, $manager, $original] = $this->waitingReplay();
        $server->startPublic();
        $server->startPublic();
        $this->fillPreparation($manager);
        $log = $this->captureLogs(function () use ($server, $original): void {
            $this->close($server);
            $server->rosterStepPublic();
            $original->reportStop();
            $server->advancePublic();
            $this->assertSame([], $this->waitingReplayIndex($server));
            $server->rosterStepPublic();
            $server->rosterStepPublic();
            $server->rosterStepPublic();

            $this->mountProtectedMode();
            [$withoutReplay] = $this->runningAgent();
            $this->close($withoutReplay);
            $withoutReplay->rosterStepPublic();
            $withoutReplay->rosterStepPublic();
        });
        preg_match_all('/Protected mode: froze this node[^\r\n]+/', $log, $lines);
        $this->assertSame([
            'Protected mode: froze this node for restorer, stopped 0 agent(s) over 1 pass(es), kept 1 waiting replay(s) for the lift',
            'Protected mode: froze this node for restorer, stopped 1 agent(s) over 1 pass(es), kept 0 waiting replay(s) for the lift',
        ], $lines[0]);
    }

    public function testCurrentPolicyReplayReportsASynchronousFailureOnce(): void
    {
        [$server, $manager, $worker, $placement, $mesh, $id] = $this->managedAgent();
        $worker->reportStarted();
        $this->close($server);
        $server->rosterStepPublic();
        $worker->reportStop();
        $server->disconnectWorker(self::ORIGINAL_WORKER);
        $mesh->sent = [];
        $before = count($this->hostedChanges($placement, 'leader'));

        $this->lift($server);
        $server->rosterStepPublic();
        $worker->reportFailure('late worker refusal');

        self::assertFalse($manager->hasAgent(self::AGENT_TYPE));
        self::assertNull($placement->localPlacementId(self::AGENT_TYPE));
        self::assertSame([], $mesh->sent);
        $changes = array_slice($this->hostedChanges($placement, 'leader'), $before);
        self::assertCount(1, $changes);
        $failed = $changes[0]->value;
        self::assertInstanceOf(HostedAgentFailure::class, $failed);
        self::assertTrue($id->equals($failed->key->placementId));
        self::assertStringContainsString('No suitable regular worker available', $failed->reason);
        self::assertSame(7, $failed->authorityTerm);
        self::assertSame($id, $placement->placementRecovery(self::AGENT_TYPE)?->origin);
    }

    public function testOnlyTheCurrentWorkerReportsProofAndFailureForAReplay(): void
    {
        [$server, $manager, $worker, $placement, $mesh, $id] = $this->managedAgent();
        self::assertFalse($mesh->sent[0][1]->workerStarted, 'The early worker address is provisional');
        $worker->reportStarted();
        $started = array_last($this->hostedChanges($placement, 'leader'))->value;
        self::assertInstanceOf(PeerPlacedAgentEntry::class, $started);
        self::assertTrue($started->workerStarted);
        self::assertTrue($id->equals($started->placementId));

        $this->close($server);
        $server->rosterStepPublic();
        $this->lift($server);
        $server->rosterStepPublic();
        $worker->reportStop();
        $server->disconnectWorker(self::ORIGINAL_WORKER);
        $replacement = $server->addWorker(self::ORIGINAL_WORKER);
        $server->advancePublic();
        $mesh->sent = [];
        $worker->reportStarted();
        $worker->reportFailure('old link');
        self::assertSame($replacement, $manager->getAgent(self::AGENT_TYPE)?->getWorkerClient());
        self::assertSame([], $mesh->sent);
        $report = $this->firstHostedPicture($placement, 'observer');
        self::assertSame(PlacementState::Placing, $report->agents[0]->state);
        self::assertFalse($report->agents[0]->workerStarted);

        $sink = new StartAfterStopTestStartSink();
        $manager->registerAgentStartSink($sink);
        $replacement->reportFailure('source did not arrive');
        $replacement->reportFailure('duplicate failure');
        self::assertSame([], $mesh->sent);
        $changes = $this->hostedChanges($placement, 'observer');
        self::assertCount(1, $changes);
        $failed = $changes[0]->value;
        self::assertInstanceOf(HostedAgentFailure::class, $failed);
        self::assertSame('source did not arrive', $failed->reason);
        self::assertSame([$id], $sink->failedRecoveryOrders);
        self::assertTrue($id->equals($failed->key->placementId));
        self::assertNull($placement->localPlacementId(self::AGENT_TYPE));
    }

    public function testReplacementWorkerCloseReportsItsOrderOnlyAfterStreamedWrites(): void
    {
        [, $manager, $worker, $placement, $mesh, $order] = $this->managedAgent();
        self::assertFalse($mesh->sent[0][1]->workerStarted);
        $mesh->sent = [];
        $this->queueOldWrite($manager, static function (bool $applied): void {
            self::assertTrue($applied);
        });

        new ReflectionMethod(WorkerClient::class, 'onClose')->invoke($worker);
        self::assertNull($manager->getAgent(self::AGENT_TYPE));
        self::assertNull($placement->localPlacementId(self::AGENT_TYPE));
        self::assertSame([], $mesh->sent);

        $before = $this->hostedChanges($placement, 'leader');
        self::assertSame([], array_filter($before, static fn (HostedAgentsChange $change): bool => $change->value instanceof HostedAgentRemoval));
        $this->settleOldWrite();
        $published = array_slice($this->hostedChanges($placement, 'leader'), count($before));
        self::assertCount(1, $published);
        self::assertEquals(new HostedAgentRemoval(self::AGENT_TYPE, null, $order), $published[0]->value);
        $worker->reportStarted();
        self::assertSame([...$before, ...$published], $this->hostedChanges($placement, 'leader'));
        self::assertSame([], $mesh->sent);
    }

    public function testRevokingAFrozenPolicyOrderCancelsItsReplayWithoutFailure(): void
    {
        [$server, , $worker, $placement, $mesh] = $this->managedAgent();
        $worker->reportStarted();
        $this->close($server);
        $server->rosterStepPublic();
        $this->lift($server);
        $server->rosterStepPublic();
        $stop = new PeerStopAgentDTO(self::AGENT_TYPE, null, 7, 'stop', $placement->localPlacementId(self::AGENT_TYPE));
        $mesh->receiveStopRequest($placement, 'leader', $stop);
        $mesh->sent = [];
        $worker->reportStop();
        $server->advancePublic();

        self::assertNull($placement->localPlacementId(self::AGENT_TYPE));
        self::assertSame([self::AGENT_TYPE], $worker->startedAgentTypes);
        self::assertCount(1, $mesh->sent);
        self::assertSame(PlacementState::Stopped, $mesh->sent[0][1]->state);
    }

    /** @param bool $waitForWorker Whether the replay already reached the worker-connection queue */
    #[DataProvider('interruptedReplayWaits')]
    public function testAReplayThatLosesAuthorityWhileWaitingLeavesNoHostedOrderOrFailure(bool $waitForWorker): void
    {
        [$server, $manager, $worker, $placement, $mesh, $order] = $this->managedAgent();
        $worker->reportStarted();
        $this->close($server);
        $server->rosterStepPublic();
        $this->lift($server);
        $server->rosterStepPublic();
        if ($waitForWorker) {
            $this->holdReplayForConnectingWorker($server, $worker);
        } else {
            self::assertTrue($server->isAgentAwaitingStopReport(self::AGENT_TYPE));
        }
        $sink = new StartAfterStopTestStartSink();
        $manager->registerAgentStartSink($sink);
        $placement->onPlacementRelease('leader', 1000.0);
        $mesh->sent = [];
        $mesh->holdRtWritesAnswered = true;

        if ($waitForWorker) {
            $replacement = $server->addWorker(self::OTHER_WORKER);
            $server->advanceWorkerWaitPublic();
            self::assertSame([], $replacement->startedAgentTypes);
        } else {
            $worker->reportStop();
            $server->advancePublic();
        }
        self::assertSame([$order], $sink->failedRecoveryOrders);
        self::assertSame([], $mesh->sent);
        self::assertNull($placement->localPlacementId(self::AGENT_TYPE));
        self::assertSame([self::AGENT_TYPE], $worker->startedAgentTypes);

        $this->observeMaster('successor', 8);
        PlacementTopicsFixture::recognize($placement, 'successor', 8);
        self::assertSame([], $mesh->sent);
        $mesh->releaseRtWritesAnswered();
        self::assertSame([], $mesh->sent);
        $placement->tick(1000.0);
        self::assertEquals(new HostedAgentsPicture([], null), $this->firstHostedPicture($placement, 'successor'));
    }

    public function testConfirmedTerminalViewRevokesReplayBeforeTheStopArrives(): void
    {
        [$server, , $worker, $placement, $mesh, $order] = $this->managedAgent();
        $worker->reportStarted();
        $this->close($server);
        $server->rosterStepPublic();
        $this->lift($server);
        $server->rosterStepPublic();
        self::assertTrue($server->isAgentAwaitingStopReport(self::AGENT_TYPE));

        $terminal = new PlacementRecord(self::AGENT_TYPE, null, 'follower', PlacementState::Stopped, placementId: $order);
        PlacementTopicsFixture::receiveView($placement, 'leader',
            new PlacementView('leader', [], new PlacementSnapshot('leader', 7, 1, [$terminal])));
        $mesh->sent = [];
        $worker->reportStop();
        $server->advancePublic();
        self::assertSame([self::AGENT_TYPE], $worker->startedAgentTypes);
        self::assertSame([], $mesh->sent, 'The addressable stop has not arrived and no failure is due');
    }

    /** @param PlacementState $state State of the confirmed successor order */
    #[DataProvider('successorStartStates')]
    public function testConfirmedRemoteReplacementTakesLocalStartSanctionAndKeepsRecovery(PlacementState $state): void
    {
        [$server, , $worker, $placement, $mesh, $order] = $this->managedAgent();
        $worker->reportStarted();
        $this->close($server);
        $server->rosterStepPublic();
        $recovery = $placement->placementRecovery(self::AGENT_TYPE);
        self::assertNotNull($recovery);
        $this->observeMaster('successor', 8);
        PlacementTopicsFixture::recognize($placement, 'successor', 8);
        $new = new PlacementId('successor', 8, 1);
        $agents = ['other' => [new PeerPlacedAgentEntry(self::AGENT_TYPE, null)]];
        $next = new PlacementRecord(self::AGENT_TYPE, null, 'other', $state, placementId: $new);
        PlacementTopicsFixture::receiveView($placement, 'successor', new PlacementView('successor', $agents,
            new PlacementSnapshot('successor', 8, 1, [$next])));
        self::assertFalse($placement->isLocalPlacementCurrent(self::AGENT_TYPE, $order));
        $this->lift($server);
        $server->rosterStepPublic();
        $worker->reportStop();
        $server->advancePublic();
        self::assertSame([self::AGENT_TYPE], $worker->startedAgentTypes);
        $mesh->receiveStopRequest($placement, 'successor', new PeerStopAgentDTO(self::AGENT_TYPE, null, 8, 'stop', $order));
        self::assertFalse($placement->isPlacementRecoveryCanceled(self::AGENT_TYPE, $recovery));
        self::assertNull($placement->startedPlacementRecovery(self::AGENT_TYPE, $recovery));

        $proof = new PlacementRecord(self::AGENT_TYPE, null, 'other', PlacementState::Started, placementId: $new, workerStarted: true);
        PlacementTopicsFixture::receiveView($placement, 'successor', new PlacementView('successor', $agents,
            new PlacementSnapshot('successor', 8, 2, [$proof])));
        self::assertSame(AgentLocationKind::Node, $placement->startedPlacementRecovery(self::AGENT_TYPE, $recovery)?->kind);
    }

    public static function successorStartStates(): iterable
    {
        yield 'pending successor' => [PlacementState::Placing];
        yield 'started without worker proof' => [PlacementState::Started];
    }

    public function testFreshAndAdoptedOrdersCanReplayWithAnEarlierTerminalView(): void
    {
        [$server, $manager, $worker, $placement, $mesh, $order] = $this->managedAgent();
        $earlier = new PlacementId('leader', 6, $order->sequence);
        $record = new PlacementRecord(self::AGENT_TYPE, null, null, PlacementState::Stopped, placementId: $earlier);
        PlacementTopicsFixture::receiveView($placement, 'leader', new PlacementView('leader', [], new PlacementSnapshot('leader', 7, 1, [$record])));
        $worker->reportStarted();

        $this->close($server);
        $server->rosterStepPublic();
        $placement->onPlacementRelease('leader', 1000.0);
        $mesh->sent = [];
        $this->observeMaster('successor', 8);
        PlacementTopicsFixture::recognize($placement, 'successor', 8);
        self::assertSame([], $mesh->sent);
        $report = $this->firstHostedPicture($placement, 'successor');
        self::assertTrue($order->equals($report->agents[0]->placementId));
        self::assertSame(PlacementState::Placing, $report->agents[0]->state);

        $this->lift($server);
        $server->rosterStepPublic();
        $worker->reportStop();
        $server->advancePublic();
        $worker->reportStarted();
        self::assertTrue($manager->isAgentStarted(self::AGENT_TYPE));
        $started = array_last($this->hostedChanges($placement, 'successor'))->value;
        self::assertInstanceOf(PeerPlacedAgentEntry::class, $started);
        self::assertTrue($started->workerStarted);
        self::assertTrue($order->equals($started->placementId));
        self::assertSame(PlacementState::Started, $started->state);
    }

    /** @param bool $waitForWorker Whether the next replay waits for a worker instead of its earlier stop report */
    #[DataProvider('interruptedReplayWaits')]
    public function testRefreezeKeepsTheCurrentPolicyRecoveryUntilTheNextWorkerReport(bool $waitForWorker): void
    {
        [$server, $manager, $worker, $placement, $mesh, $order] = $this->managedAgent();
        $worker->reportStarted();
        $this->close($server);
        $server->rosterStepPublic();
        $this->lift($server);
        $server->rosterStepPublic();

        if ($waitForWorker) {
            $this->holdReplayForConnectingWorker($server, $worker);
        } else {
            self::assertTrue($server->isAgentAwaitingStopReport(self::AGENT_TYPE));
        }
        $sink = new StartAfterStopTestStartSink();
        $manager->registerAgentStartSink($sink);
        $recovery = $placement->placementRecovery(self::AGENT_TYPE);
        $mesh->sent = [];

        $this->close($server);
        $server->rosterStepPublic();
        if (!$waitForWorker) {
            $worker->reportStop();
            $server->advancePublic();
        }
        self::assertSame([$order], $sink->failedRecoveryOrders);
        self::assertSame($recovery, $placement->placementRecovery(self::AGENT_TYPE));
        self::assertSame([], $mesh->sent);
        if ($waitForWorker) {
            $worker = $server->addWorker(self::OTHER_WORKER);
        }

        $this->lift($server);
        $server->rosterStepPublic();
        self::assertFalse($manager->isAgentStarted(self::AGENT_TYPE));
        $worker->reportStarted();
        self::assertTrue($manager->isAgentStarted(self::AGENT_TYPE));
        self::assertSame(AgentLocationKind::Here, $placement->startedPlacementRecovery(self::AGENT_TYPE, $recovery)?->kind);
    }

    /** @return iterable<string, array{bool}> Queues whose replay must survive a second freeze */
    public static function interruptedReplayWaits(): iterable
    {
        yield 'earlier stop report' => [false];
        yield 'worker connection' => [true];
    }

    /** @param bool $freeze Whether to close the start gate while authority remains current */
    #[DataProvider('closedStartSanctions')]
    public function testStartedWithoutSanctionCannotSetTheRosterOrBecomeHostedProof(bool $freeze): void
    {
        [$server, $manager, $worker, $placement, $mesh, $order] = $this->managedAgent();
        $worker->reportStarted();
        $this->close($server);
        $server->rosterStepPublic();
        $this->lift($server);
        $server->rosterStepPublic();
        $worker->reportStop();
        $server->advancePublic();
        self::assertCount(2, $worker->startedAgentTypes);
        $recovery = $placement->placementRecovery(self::AGENT_TYPE);
        $sink = new StartAfterStopTestStartSink();
        $manager->registerAgentStartSink($sink);

        if ($freeze) {
            $this->close($server);
        } else {
            $placement->onPlacementRelease('leader', 1000.0);
        }
        $mesh->sent = [];
        $worker->reportStarted();
        self::assertFalse($manager->isAgentStarted(self::AGENT_TYPE));
        self::assertSame([], $sink->startedAgentIds);
        self::assertSame([], $mesh->sent);
        $mesh->holdRtWritesAnswered = true;
        $this->observeMaster('successor', 8);
        PlacementTopicsFixture::recognize($placement, 'successor', 8);
        self::assertNull($placement->startedPlacementRecovery(self::AGENT_TYPE, $recovery));
        self::assertTrue($worker->awaitsStopReport(self::AGENT_TYPE));
        if (!$freeze) {
            self::assertSame([], $mesh->sent);
            self::assertNull($placement->localPlacementId(self::AGENT_TYPE));
            $worker->reportStop();
            self::assertSame([], $mesh->sent);
            $mesh->releaseRtWritesAnswered();
            self::assertSame([], $mesh->sent);
            $placement->tick(1000.0);
            self::assertEquals(new HostedAgentsPicture([], null), $this->firstHostedPicture($placement, 'successor'));
        } else {
            $picture = $this->firstHostedPicture($placement, 'successor');
            self::assertSame(PlacementState::Placing, $picture->agents[0]->state);
            self::assertFalse($picture->agents[0]->workerStarted);
            self::assertTrue($order->equals($placement->localPlacementId(self::AGENT_TYPE)));
        }
    }

    /** @return iterable<string, array{bool}> Distinct ways a pending worker loses permission to complete */
    public static function closedStartSanctions(): iterable
    {
        yield 'leader released the placement authority' => [false];
        yield 'the freeze gate closed before stopping the roster' => [true];
    }

    public function testARefusedRtClaimRevokesTheLocallyKnownOrderBeforeTheLeadersStop(): void
    {
        [$server, $manager, $worker, $placement, $mesh, $order] = $this->managedAgent();
        $daemon = new StartAfterStopTestDaemonManager();
        $daemon->registerServer($server);
        $worker->reportStarted();
        $mesh->sent = [];
        $mesh->holdRtWritesAnswered = true;

        $daemon->applyRtClaimRefusal(new RtClaimRefusal(
            'test_collection', [], self::AGENT_TYPE, null, self::AGENT_TYPE, 'follower', 'holder', 7,
        ));
        self::assertNull($placement->localPlacementId(self::AGENT_TYPE));
        self::assertTrue($worker->awaitsStopReport(self::AGENT_TYPE));
        self::assertTrue(new ReflectionMethod($server, 'rtClaimRefusesStart')->invoke($server, self::AGENT_TYPE, null));
        $stop = new PeerStopAgentDTO(self::AGENT_TYPE, null, 7, 'exact-stop', $order);
        $mesh->receiveStopRequest($placement, 'leader', $stop);
        PlacementTopicsFixture::recognize($placement, 'leader', 7);
        self::assertSame([], $mesh->sent);
        $worker->reportStop();
        self::assertFalse($manager->hasAgent(self::AGENT_TYPE));
        self::assertFalse($server->allowsPlacementRecovery(self::AGENT_TYPE, null));
        self::assertSame([], $mesh->sent);

        $mesh->releaseRtWritesAnswered();
        self::assertEquals([['leader', $stop->stoppedStatus()]], $mesh->sent);
        $placement->tick(1000.0);
        self::assertEquals([['leader', $stop->stoppedStatus()]], $mesh->sent);
        self::assertEquals(new HostedAgentsPicture([], null), $this->firstHostedPicture($placement, 'observer'));
    }

    public function testLateWorkerFailureAfterAuthorityReleaseKeepsTheOriginalRecovery(): void
    {
        [$server, $manager, $worker, $placement, $mesh, $order] = $this->managedAgent();
        $worker->reportStarted();
        $this->close($server);
        $server->rosterStepPublic();
        $this->lift($server);
        $server->rosterStepPublic();
        $worker->reportStop();
        $server->advancePublic();
        $sink = new StartAfterStopTestStartSink();
        $manager->registerAgentStartSink($sink);
        $placement->onPlacementRelease('leader', 1000.0);
        $mesh->sent = [];
        $worker->reportFailure('source did not arrive');
        self::assertSame([], $mesh->sent);
        self::assertSame([$order], $sink->failedRecoveryOrders);
        self::assertNull($placement->localPlacementId(self::AGENT_TYPE));
    }

    public function testLocalPolicyRetryPublishesProofOnlyAfterTheWorkerStarts(): void
    {
        [$server, , $worker] = $this->serverWithWorker();
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']], online: ['leader']);
        $placement = new ClusterPlacement('leader', $mesh, $server);
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerLeadership(new PendingLeadership());
        Hilos::$cluster->registerPlacement($placement);
        $this->mountProtectedMode();
        $placement->onBecameLeader(1000.0, 7);
        $placement->placeAgentOnNode(self::AGENT_TYPE, null, 'leader');
        $old = $placement->registry()->get(self::AGENT_TYPE);
        self::assertFalse($old->workerStarted);
        $worker->reportFailure('source wait failed');

        self::assertSame(PlacementState::Failed, $placement->registry()->get(self::AGENT_TYPE)?->state);
        $due = new ReflectionProperty(ClusterPlacement::class, 'retryAt')->getValue($placement)[self::AGENT_TYPE];
        $placement->tick($due);
        $replacement = $placement->placementSnapshot()?->records[0];
        self::assertSame(PlacementState::Started, $replacement?->state);
        self::assertFalse($replacement->workerStarted);
        self::assertFalse($old->placementId->equals($replacement->placementId));
        $worker->reportStarted();

        $proven = $placement->placementSnapshot()?->records[0];
        self::assertTrue($proven?->workerStarted);
        self::assertTrue($replacement->placementId->equals($proven->placementId));
    }

    public function testRefreezeConsumesTheOldWorkerFailureAsAStopAndKeepsThePolicyOrderForLift(): void
    {
        [$server, $manager, $worker, $placement, $mesh, $order] = $this->managedAgent();
        $worker->reportStarted();
        $this->close($server);
        $server->rosterStepPublic();
        $worker->reportStop();
        $this->lift($server);
        $server->rosterStepPublic();
        self::assertCount(2, $worker->startedAgentTypes);

        $this->close($server);
        $server->rosterStepPublic();
        $mesh->sent = [];
        $worker->reportFailure('late refusal behind refreeze');
        $server->advancePublic();
        self::assertSame([], $mesh->sent);
        self::assertTrue($order->equals($placement->localPlacementId(self::AGENT_TYPE)));
        self::assertFalse($manager->hasAgent(self::AGENT_TYPE));

        $this->lift($server);
        $server->rosterStepPublic();
        self::assertCount(3, $worker->startedAgentTypes, 'The failed worker no longer owes a stop report');
        $before = count($this->hostedChanges($placement, 'leader'));
        $worker->reportStarted();
        self::assertSame([], $mesh->sent);
        $published = array_slice($this->hostedChanges($placement, 'leader'), $before);
        self::assertCount(1, $published);
        $entry = $published[0]->value;
        self::assertInstanceOf(PeerPlacedAgentEntry::class, $entry);
        self::assertTrue($entry->workerStarted);
        self::assertTrue($order->equals($entry->placementId));
    }

    /** @return list<HostedAgentsChange> Hosted deltas retained for this recipient's exact session */
    private function hostedChanges(ClusterPlacement $placement, string $node): array
    {
        $changes = [];
        foreach (PlacementTopicsFixture::forPlacement($placement)->frames($node) as $frame) {
            if ($frame instanceof PeerTopicChangeDTO && $frame->change instanceof HostedAgentsChange) {
                $changes[] = $frame->change;
            }
        }
        return $changes;
    }

    /** @return HostedAgentsPicture First version delivered to a new recipient */
    private function firstHostedPicture(ClusterPlacement $placement, string $node): HostedAgentsPicture
    {
        $frames = PlacementTopicsFixture::forPlacement($placement)->subscribe($node);
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $frames[0] ?? null);
        self::assertSame(PeerTopicName::HostedAgents, $frames[0]->topic);
        self::assertInstanceOf(HostedAgentsPicture::class, $frames[0]->picture);
        return $frames[0]->picture;
    }

    /** @return array{StartAfterStopTestWorkerServer, StartAfterStopTestAgentManagerDaemon, StartAfterStopTestWorkerClient,
     *     ClusterPlacement, FakePlacementMesh, PlacementId} One managed order on a real master roster */
    private function managedAgent(): array
    {
        [$server, $manager, $worker] = $this->serverWithWorker();
        $mesh = new FakePlacementMesh(['follower' => ['slots=10']], linked: ['leader']);
        $placement = new ClusterPlacement('follower', $mesh, $server);
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerLeadership(new MembershipLeadership());
        $this->observeMaster('leader', 7);
        Hilos::$cluster->registerPlacement($placement);
        $topics = new PlacementTopicsFixture('follower', $placement, rejoinStops: true);
        $topics->subscribe('leader');
        $this->mountProtectedMode();
        $id = new PlacementId('leader', 7, 1);
        $mesh->receivePlaceRequest($placement, 'leader', new PeerPlaceAgentDTO(self::AGENT_TYPE, null, $id));

        return [$server, $manager, $worker, $placement, $mesh, $id];
    }

    /**
     * @param StartAfterStopTestWorkerClient $link Selected IPC on the master
     * @return StartAfterStopTestWorker Worker returning its start report to the same link
     */
    private function receivingWorker(StartAfterStopTestWorkerClient $link): StartAfterStopTestWorker
    {
        $client = $this->createStub(WorkerDaemonClient::class);
        $client->method('isConnected')->willReturn(true);
        $client->method('send')->willReturnCallback(static function (WorkerDTO|array $frame) use ($link): void {
            $line = WorkerDaemonClient::encodeLine($frame);
            if (WorkerDTO::factoryWorkerDTO($line) instanceof WorkerAgentStartedDTO) {
                new ReflectionMethod(WorkerClient::class, 'processMessage')->invoke($link, $line);
            }
        });
        return new StartAfterStopTestWorker($link->getWorkerIndex(), $client);
    }

    /**
     * @param StartAfterStopTestWorkerServer $server Real owner of both replay waits
     * @param StartAfterStopTestWorkerClient $worker Worker whose earlier stop was still pending
     */
    private function holdReplayForConnectingWorker(StartAfterStopTestWorkerServer $server, StartAfterStopTestWorkerClient $worker): void
    {
        $worker->reportStop();
        $server->disconnectWorker(self::ORIGINAL_WORKER);
        new ReflectionProperty(WorkerServer::class, 'workers')->setValue($server, [
            WorkerConstants::TYPE_REGULAR . WorkerConstants::KEY_SEPARATOR . self::OTHER_WORKER => [
                WorkerConstants::FIELD_WORKER_PROCESS => $this->createStub(Process::class),
                WorkerConstants::FIELD_WORKER_TYPE => WorkerConstants::TYPE_REGULAR,
                WorkerConstants::FIELD_WORKER_INDEX => self::OTHER_WORKER,
            ],
        ]);
        $server->advancePublic();
        self::assertTrue($server->isAgentAwaitingWorker(self::AGENT_TYPE));
    }

    /** Mounts the production phase row without unrelated application runtime data. */
    private function mountProtectedMode(): void
    {
        Hilos::$rt = new StartAfterStopTestRtContext();
        Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::create());
    }

    /**
     * @param StartAfterStopTestWorkerServer $server Node whose exact replay index is checked
     * @return array<string, FrozenAgentPlacement> Private wait membership, never a replacement for the stop barrier
     */
    private function waitingReplayIndex(StartAfterStopTestWorkerServer $server): array
    {
        return new ReflectionProperty(WorkerServer::class, 'protectedModeWaitingReplays')->getValue($server);
    }

    /**
     * Carries example instance data in an existing scalar row; no table delay is exercised.
     *
     * @param StartAfterStopTestAgentManagerDaemon $manager Real stream settlement owner
     * @param Closure(bool): void $settled Observation after application and hand-over
     */
    private function queueOldWrite(StartAfterStopTestAgentManagerDaemon $manager, Closure $settled): void
    {
        Hilos::$rt->mountFeatureItem(TableLagRuntime::RT_ITEM, TableLagRuntime::create());
        $manager->handleWorkerRtSyncStream(RtSyncStreamOperation::fromSignalData(new RtSyncUpdatedSignalData(
            TableLagRuntime::RT_ITEM, TableLagRuntime::ID, [TableLagRuntime::windowMs => 11],
        ), 1), $settled);
    }

    /** Consumes the real dispatch carrier and applies it before settling the manager's production barrier. */
    private function settleOldWrite(): void
    {
        $entry = Hilos::$sr->consumeDispatchEntry();
        $this->assertInstanceOf(SignalDTO::class, $entry);
        $this->assertInstanceOf(RtSyncUpdatedSignalData::class, $entry->data);
        RtSyncApplicator::applyUpdated($entry->data, false);
        RtSyncStreamSettle::settle($entry->data, true);
        $this->assertNull(Hilos::$sr->consumeDispatchEntry(), 'No old tail remains after this write is handed on');
    }

    /** @param StartAfterStopTestAgentManagerDaemon $manager Roster padded with preserved agents to span preparation portions */
    private function fillPreparation(StartAfterStopTestAgentManagerDaemon $manager): void
    {
        for ($index = 0; $index < 130; $index++) {
            $manager->addAgent(
                (string)$manager->buildAgentId(HilosAgentType::HILOS_MAIL, (string)$index),
                new StartAfterStopTestAgentDaemon(), self::ORIGINAL_WORKER, false,
            );
        }
    }

    /**
     * @param Closure(): void $work Walk whose existing closing log is observed
     * @return string Log produced with all Logger bindings restored afterwards
     */
    private function captureLogs(Closure $work): string
    {
        $logFile = tempnam(sys_get_temp_dir(), 'hilos-replay-log-');
        $this->assertNotFalse($logFile);
        $previousLogFile = new ReflectionProperty(Logger::class, 'logFile')->getValue();
        $previousShowLogLevel = new ReflectionProperty(Logger::class, 'showLogLevel')->getValue();
        $previousWriteLevel = Logger::writeLevel();
        Logger::setLogFile($logFile);
        Logger::setShowLogLevel(true);
        Logger::setWriteLevel(LogLevel::Info);
        try {
            $work();
            $log = file_get_contents($logFile);
            $this->assertNotFalse($log);
            return $log;
        } finally {
            if ($previousLogFile === null) {
                Logger::resetLogFile();
            } else {
                Logger::setLogFile($previousLogFile);
            }
            Logger::setShowLogLevel($previousShowLogLevel);
            Logger::setWriteLevel($previousWriteLevel);
            unlink($logFile);
        }
    }

    /** @param StartAfterStopTestWorkerServer $server Node whose verification window closes */
    private function close(StartAfterStopTestWorkerServer $server): void
    {
        RtSyncApplicator::applyUpdated(new RtSyncUpdatedSignalData(
            ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::ID,
            [ProtectedModeRuntime::phase => ProtectedModeRuntime::PHASE_ACTIVE],
        ), false);
        $server->stopAgentsForProtectedMode(self::INITIATOR_TYPE, null);
    }

    /** @param StartAfterStopTestWorkerServer $server Node whose remembered roster is replayed */
    private function lift(StartAfterStopTestWorkerServer $server): void
    {
        RtSyncApplicator::applyUpdated(new RtSyncUpdatedSignalData(
            ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::ID,
            [ProtectedModeRuntime::phase => ProtectedModeRuntime::PHASE_VERIFYING],
        ), false);
        $server->resumeAgentsForProtectedMode();
    }

    /** @return array{StartAfterStopTestWorkerServer, StartAfterStopTestAgentManagerDaemon, StartAfterStopTestWorkerClient} Waiting replay */
    private function waitingReplay(): array
    {
        $running = $this->stoppedForFreeze();
        $this->lift($running[0]);
        $running[0]->rosterStepPublic();

        return $running;
    }

    /**
     * @param ?string $agentIndex Instance to stop, or null for the singleton
     * @return array{StartAfterStopTestWorkerServer, StartAfterStopTestAgentManagerDaemon, StartAfterStopTestWorkerClient} Frozen agent
     */
    private function stoppedForFreeze(?string $agentIndex = null): array
    {
        $running = $this->runningAgent($agentIndex);
        $this->mountProtectedMode();
        $this->close($running[0]);
        $running[0]->rosterStepPublic();

        return $running;
    }

    /**
     * @param ?string $agentIndex Instance to start, or null for the singleton
     * @return array{StartAfterStopTestWorkerServer, StartAfterStopTestAgentManagerDaemon, StartAfterStopTestWorkerClient}
     *     Server with one agent on its original worker
     */
    private function runningAgent(?string $agentIndex = null): array
    {
        $running = $this->serverWithWorker();
        $running[0]->startPublic($agentIndex);
        return $running;
    }

    /** @return array{StartAfterStopTestWorkerServer, StartAfterStopTestAgentManagerDaemon, StartAfterStopTestWorkerClient} Empty roster */
    private function serverWithWorker(): array
    {
        $manager = new StartAfterStopTestAgentManagerDaemon();
        $server = new ReflectionClass(StartAfterStopTestWorkerServer::class)->newInstanceWithoutConstructor();
        new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($server, $manager);
        $original = $server->addWorker(self::ORIGINAL_WORKER);
        return [$server, $manager, $original];
    }
}

final class StartAfterStopTestWorkerServer extends WorkerServer
{
    /** @param ?string $agentIndex Instance to start, or null for the singleton */
    public function startPublic(?string $agentIndex = null): void
    {
        $this->startAgent(StartAfterStopTestAgentDaemon::AGENT_TYPE, $agentIndex);
    }

    /** @param ?string $agentIndex Instance to stop, or null for the singleton */
    public function stopPublic(?string $agentIndex = null): void
    {
        $this->stopAgent(StartAfterStopTestAgentDaemon::AGENT_TYPE, $agentIndex);
    }

    public function advancePublic(): void
    {
        new ReflectionClass(WorkerServer::class)->getMethod('advanceAgentsAwaitingStopReport')->invoke($this);
    }

    public function advanceWorkerWaitPublic(): void
    {
        $this->advanceAgentsAwaitingWorker();
    }

    /** Advances one production roster portion without a clock or a second process. */
    public function rosterStepPublic(): void
    {
        $this->advanceProtectedModeRoster();
    }

    /**
     * @param int $workerIndex Index of the connection added to this server
     * @return StartAfterStopTestWorkerClient Connection reporting into this server's real manager
     */
    public function addWorker(int $workerIndex): StartAfterStopTestWorkerClient
    {
        $client = new ReflectionClass(StartAfterStopTestWorkerClient::class)->newInstanceWithoutConstructor();
        $client->setWorkerIndex($workerIndex);
        new ReflectionProperty(WorkerClient::class, 'isRegistered')->setValue($client, true);
        new ReflectionProperty(WorkerClient::class, 'agentManager')->setValue(
            $client,
            new ReflectionProperty(WorkerServer::class, 'agentManager')->getValue($this),
        );
        new ReflectionProperty(WorkerClient::class, 'workerServer')->setValue($client, $this);
        $this->addClient($client);
        $this->noteWorkerRegistered($client);

        return $client;
    }

    /** @param int $workerIndex Exact old connection removed through the production settlement door */
    public function disconnectWorker(int $workerIndex): void
    {
        foreach ($this->clients as $client) {
            if ($client->getWorkerIndex() === $workerIndex) {
                $this->removeClient($client);
            }
        }
    }

    protected function onStart(): void
    {
    }
}

final class StartAfterStopTestWorkerClient extends WorkerClient
{
    /** @var list<string> Serialized frames after the link's ordering queue */
    public array $sent = [];

    /** @var list<string> Agent types this worker was told to start */
    public array $startedAgentTypes = [];

    /** @var list<array{string, ?string}> Type and index of every actual start sent */
    public array $startedAgents = [];

    /** @var list<array{string, ?string}> Type and index of every actual stop sent */
    public array $stoppedAgents = [];

    /** @var ?Closure(string, ?string): void Observation at the actual send, after recording its identity */
    public ?Closure $onAgentStart = null;

    public ?float $now = null;

    /** @return float Controlled monotonic receipt time during leadership handover */
    public function pulseNow(): float
    {
        return $this->now ?? parent::pulseNow();
    }

    /**
     * @param string $agentType Agent type actually sent to this worker
     * @param ?string $agentIndex Instance actually sent, or null for the singleton
     * @param list<string> $liveAcceptKeys Browser roster passed to the link
     * @param ?PlacementId $placementId Managed order passed to the link
     * @param ?int $startSequence Master dispatch number passed to the link
     * @param ?string $masterStart Launch label for visits
     * @param ?VisitRestore $visitRestore Pending restore round
     */
    public function sendAgentStart(
        string $agentType,
        ?string $agentIndex = null,
        array $liveAcceptKeys = [],
        ?PlacementId $placementId = null,
        ?int $startSequence = null,
        ?string $masterStart = null,
        ?VisitRestore $visitRestore = null,
    ): void {
        $this->startedAgentTypes[] = $agentType;
        $this->startedAgents[] = [$agentType, $agentIndex];
        parent::sendAgentStart($agentType, $agentIndex, $liveAcceptKeys, $placementId, $startSequence, $masterStart, $visitRestore);
        $this->onAgentStart?->__invoke($agentType, $agentIndex);
    }

    /**
     * Records the send while retaining the production wait for the worker's report.
     *
     * @param string $agentType Agent type stopped on this worker
     * @param ?string $agentIndex Instance stopped, or null for the singleton
     * @param bool $keepPageMirrors Restart disposition passed through to the worker link
     */
    public function sendAgentStop(string $agentType, ?string $agentIndex = null, bool $keepPageMirrors = false): void
    {
        $this->stoppedAgents[] = [$agentType, $agentIndex];
        parent::sendAgentStop($agentType, $agentIndex, $keepPageMirrors);
    }

    /** @param string $message Complete IPC frame without the line delimiter */
    public function send(string $message): void
    {
        $this->sent[] = $message;
    }

    /** @param WorkerDTO $frame Report on this link */
    public function acceptFrame(WorkerDTO $frame): void
    {
        new ReflectionMethod(WorkerClient::class, 'processMessage')->invoke($this, $frame->toJson());
    }

    /** @return VisitClaimOutcomeDTO Original queued answer, before any first byte */
    public function peekOutcome(): VisitClaimOutcomeDTO
    {
        return WorkerDTO::factoryWorkerDTO($this->writeBuffer);
    }

    /** @return VisitClaimOutcomeDTO Answer actually accepted by the IPC writer */
    public function writeOutcome(): VisitClaimOutcomeDTO
    {
        $line = $this->bytesToWrite();
        $this->onTransportWrite(strlen($line), 0);
        $this->consumeWrittenBytes(strlen($line));
        return WorkerDTO::factoryWorkerDTO($line);
    }

    public function reportStarted(): void
    {
        $type = StartAfterStopTestAgentDaemon::AGENT_TYPE;
        new ReflectionClass(WorkerClient::class)->getMethod('processMessage')->invoke($this, new WorkerAgentStartedDTO($type, $type)->toJson());
    }

    /** @param string $reason Reason supplied by the worker */
    public function reportFailure(string $reason): void
    {
        $type = StartAfterStopTestAgentDaemon::AGENT_TYPE;
        new ReflectionClass(WorkerClient::class)->getMethod('processMessage')->invoke(
            $this, new WorkerAgentStartFailedDTO($type, $type, reason: $reason)->toJson(),
        );
    }

    /**
     * Deliver the worker's stop report through the production decoder and handler.
     *
     * @param ?string $agentIndex Instance reported stopped, or null for the singleton
     * @param ?int $stopId Identity of the reported order
     */
    public function reportStop(?string $agentIndex = null, ?int $stopId = null): void
    {
        $agentId = StartAfterStopTestAgentDaemon::AGENT_TYPE . ($agentIndex === null ? '' : AgentConstants::ID_SEPARATOR . $agentIndex);
        $report = $stopId === null ? new WorkerAgentStoppedDTO($agentId) : WorkerAgentStoppedDTO::forOrder($agentId, $stopId);
        new ReflectionClass(WorkerClient::class)->getMethod('processMessage')->invoke(
            $this,
            $report->toJson(),
        );
    }
}

final class StartAfterStopTestAgentManagerDaemon extends AgentManagerDaemon
{
    /**
     * @param string $agentType Fixture's one application agent type
     * @param ?string $agentIndex Instance retained through stop and replay
     * @return AgentDaemonInterface Ordinary daemon linked by the production start path
     */
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        if ($agentType === AnalyticsVisitsAgent::AGENT_TYPE) {
            return TopologyAgentFactory::createDaemon(StartAfterStopTestHilos::class, $agentType, $agentIndex);
        }
        return new StartAfterStopTestAgentDaemon($agentIndex);
    }
}

final class StartAfterStopTestAgentDaemon extends AbstractAgentDaemon
{
    public const string AGENT_TYPE = 'unit_start_after_stop';

    /** @param ?string $agentIndex Instance carried by the real manager's roster */
    public function __construct(?string $agentIndex = null)
    {
        $this->agentIndex = $agentIndex;
    }

    public function requiresMonopolisticProcess(): bool
    {
        return false;
    }

    public function sendToUser(AgentMessageDTOInterface $message): void
    {
    }
}

abstract class StartAfterStopTestHilos extends Hilos
{
    public const array AGENTS = [
        AnalyticsVisitsAgent::AGENT_TYPE => [
            AgentRegistryKey::SCOPE => AgentScope::CLUSTER,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
            AgentRegistryKey::WORKER => AnalyticsVisitsAgent::class,
            AgentRegistryKey::DAEMON => AnalyticsVisitsAgentDaemon::class,
        ],
        StartAfterStopTestAgentDaemon::AGENT_TYPE => [
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
            AgentRegistryKey::WORKER => StartAfterStopTestAgent::class,
        ],
    ];
}

/** The declared feature makes a saved restore relevant to the master at bootstrap. */
abstract class StartAfterStopAnalyticsHilos extends StartAfterStopTestHilos
{
    protected const array FEATURES = [HilosFeature::ANALYTICS];
}

final class StartAfterStopTestWorker extends WorkerManager
{
    /**
     * @param int $index Slot chosen by the master
     * @param WorkerDaemonClient $client Return path for the worker's reports
     */
    public function __construct(int $index, WorkerDaemonClient $client)
    {
        parent::__construct($index);
        $this->daemonClient = $client;
    }

    /**
     * @param AgentStartDTO $frame Start received on this link
     * @return StartAfterStopTestAgent Instance retained by the worker
     */
    public function start(AgentStartDTO $frame): StartAfterStopTestAgent
    {
        ExecutionContext::run(new ExecutionFrame(), fn () => $this->handleDaemonMessage($frame));
        return $this->agentManager->getAgent($frame->agentId);
    }

    /** @return SignalRouter Worker-local signal queue */
    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    /** @return AgentManager Factory using the test application's registry */
    protected function createAgentManager(): AgentManager
    {
        return new class extends AgentManager {
            /**
             * @param string $agentType Registered worker type
             * @param ?string $agentIndex Instance index
             * @return AgentInterface Fresh instance for this start
             */
            protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
            {
                return TopologyAgentFactory::createWorker(StartAfterStopTestHilos::class, $agentType, $agentIndex);
            }
        };
    }
}

final class StartAfterStopTestAgent extends AbstractAgent implements PlacementAware
{
    public const string AGENT_TYPE = StartAfterStopTestAgentDaemon::AGENT_TYPE;

    /** @var list<array{?PlacementId, ?int}> Orders supplied to this instance */
    public array $bindings = [];

    /** @var list<array{?PlacementId, ?int}|null> Last binding visible at each hook entry */
    public array $starts = [];

    /**
     * @param ?PlacementId $placementId Order read from the start
     * @param ?int $startSequence Dispatch number on that order
     * @param ?string $masterStart Launch label for visits
     * @param ?VisitRestore $visitRestore Pending restore round
     */
    public function bindPlacement(
        ?PlacementId $placementId, ?int $startSequence, ?string $masterStart = null, ?VisitRestore $visitRestore = null,
    ): void
    {
        $this->bindings[] = [$placementId, $startSequence];
    }

    /** Record what the hook can see before a duplicate start arrives. */
    public function onStart(): void
    {
        $this->starts[] = array_last($this->bindings);
    }

    /** This fixture holds no resources. */
    public function onStop(): void
    {
    }
}

final class StartAfterStopTestDaemonManager extends DaemonManager
{
    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new StartAfterStopTestAgentManagerDaemon();
    }
}

final class StartAfterStopTestStartSink implements AgentStartSink
{
    /** @var list<string> Agents whose start reached the generic sink */
    public array $startedAgentIds = [];

    /** @var list<string> Agents whose start failed */
    public array $failedAgentIds = [];

    /** @var list<PlacementId> Replay origins handed to the general start-failure sink */
    public array $failedRecoveryOrders = [];

    public function onAgentStarted(string $agentId): void
    {
        $this->startedAgentIds[] = $agentId;
    }

    public function onAgentStartFailed(string $agentId, string $reason, ?PlacementRecovery $recovery = null): void
    {
        $this->failedAgentIds[] = $agentId;
        if ($recovery !== null) {
            $this->failedRecoveryOrders[] = $recovery->origin;
        }
    }

    public function onAgentStopped(string $agentId): void
    {
    }
}

/** Mounts only the existing protected-mode singleton needed by the start gate. */
final class StartAfterStopTestRtContext extends RtContext
{
    /** No application collections are needed for this local ordering test. */
    public function configure(): void
    {
    }
}
