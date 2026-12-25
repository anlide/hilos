<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Tests\Unit\Cluster\Placement\PlacementTopicsFixture;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestSession;
use Hilos\Tests\Unit\Cluster\Peer\PeerWaiterScenario;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerNetwork;
use Hilos\Tests\Unit\Fixtures\PageAgentRestartTestManager;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementMesh;
use Hilos\Tests\Unit\Cluster\Placement\PlacementRequestFixture;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerCommandReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\MoveObstacle;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementRestartSink;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\PlacementDuty;
use Hilos\Cluster\Placement\PlacementObserver;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Constants\CommandConstants;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Daemon\AgentRestarts;
use Hilos\Core\Daemon\PeerCommandRefusalSource;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Server\AbstractServer;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Command\CommandReplyOrigins;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Utils\Logger;
use Closure;
use EventBase;
use Generator;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\DaemonDeparture;
use Hilos\Core\Daemon\Master\MasterFailureUnit;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\EventLoop\Exception\EventLoopPollException;
use Hilos\Tests\Fixtures\TimerRegistrationFixture;
use LogicException;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Hilos\Tests\Unit\Fixtures\LogsRuntimeFixture;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/** The local restart keeps its mark until a start fact, beyond every caller's wait. */
final class AgentRestartsTest extends TestCase
{
    use LogsRuntimeFixture;

    /** @var class-string<Hilos> */
    private string $previousAppClass;
    private ?SignalRouter $previousRouter;
    private ?RtContext $previousRt;
    private ?ClusterContext $previousCluster;
    private ?EnvAccessor $previousEnv;
    /** @var array<string, string|false> */
    private array $previousClusterEnv = [];
    private AgentRestartsTestAgents $agents;
    private AgentRestartsTestWorker $worker;
    private AgentRestarts $restarts;
    /** @var list<array{string, PeerAgentRestartDTO, Closure(PeerRequestOutcome): void}> */
    private array $forwarded = [];

    protected function setUp(): void
    {
        $this->previousAppClass = Hilos::appClass();
        $this->previousRouter = Hilos::$sr;
        $this->previousRt = Hilos::$rt;
        $this->previousCluster = Hilos::$cluster;
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        foreach (['CLUSTER_ENABLED', 'CLUSTER_NODE_ID', 'CLUSTER_NODE_NAME', 'CLUSTER_NODE_ROLE'] as $key) {
            $this->previousClusterEnv[$key] = getenv($key);
        }
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, AgentRestartsTestHilos::class);
        Hilos::$sr = new SignalRouter();
        Hilos::$rt = null;
        Hilos::$cluster = null;
        $this->agents = new AgentRestartsTestAgents();
        $this->worker = new AgentRestartsTestWorker();
        $this->restarts = new AgentRestarts(
            $this->agents,
            fn (): WorkerServer => $this->worker,
            new CommandReplyOrigins(),
        );
    }

    protected function tearDown(): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousAppClass);
        Hilos::$sr = $this->previousRouter;
        Hilos::$rt = $this->previousRt;
        Hilos::$cluster = $this->previousCluster;
        Hilos::$env = $this->previousEnv;
        foreach ($this->previousClusterEnv as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
        }
        parent::tearDown();
    }

    public function testFinalRepliesReadNamesForLocalAndRemoteDestinations(): void
    {
        $this->mountLogsRuntime();
        try {
            $this->publishLogNode('standalone', 'Local');
            $this->publishLogNode('remote', 'Remote');
            $this->agents->started['replica'] = true;
            $this->worker->linked['replica'] = true;
            $this->restarts->request($this->request('replica'));
            $this->restarts->onAgentStarted('replica');
            self::assertSame(['agentId' => 'replica', 'nodeId' => 'standalone', 'nodeName' => 'Local'], $this->nextReply()->payload);
            $this->restarts->fromPeer(new PeerAgentRestartDTO('peer-request', 'asking-node', 'replica', null, 'standalone', false));
            $this->restarts->onAgentStarted('replica');
            self::assertSame(['agentId' => 'replica', 'nodeId' => 'standalone', 'nodeName' => 'Local'], $this->nextReply()->payload);

            $this->installCluster(true, ['self' => ['slots=10'], 'remote' => ['slots=10']]);
            Hilos::$cluster->placement()->registry()->put(new PlacementRecord('policy', null, 'self', PlacementState::Started));
            $this->restarts->request($this->request('policy'));
            $this->restarts->onRestartPlaced('policy', null, 'remote');
            self::assertSame(['agentId' => 'policy', 'nodeId' => 'remote', 'nodeName' => 'Remote'], $this->nextReply()->payload);
        } finally {
            $this->restoreLogsRuntime();
        }
    }

    public function testSilentNodeRefusalsUseLastKnownNamesAndUnknownNodesUseIds(): void
    {
        $this->mountLogsRuntime();
        try {
            $this->publishLogNode('remote', 'Offline node', false);
            $this->installCluster(true, ['self' => ['slots=10'], 'remote' => ['slots=10']]);
            Hilos::$cluster->registry()->markOffline('remote', 101.0);
            $this->restarts->request($this->request('replica', nodeId: 'remote'));
            self::assertSame('Node Offline node (remote) is silent', $this->nextReply()->payload['message']);
            $this->restarts->request($this->request('replica', nodeId: 'Offline node'));
            self::assertSame('No node Offline node in this installation', $this->nextReply()->payload['message']);
            Hilos::$cluster->placement()->registry()->put(new PlacementRecord('policy', null, 'remote', PlacementState::Started));
            $this->restarts->request($this->request('policy'));
            self::assertSame('Node Offline node (remote) is silent', $this->nextReply()->payload['message']);
        } finally {
            $this->restoreLogsRuntime();
        }
    }

    public function testEveryLocalKindStopsAndStartsOnItsFormerWorker(): void
    {
        foreach (['replica', 'singleton', 'policy', 'indexed:7', 'lazy:8', 'monopoly'] as $id) {
            $this->agents->started[$id] = true;
            $this->worker->linked[$id] = true;
            $before = $this->restarts->revision();

            $this->restarts->request($this->request($id), 100.0);

            self::assertSame($before + 1, $this->restarts->revision());
            self::assertSame([$id], array_column($this->restarts->restartingAgents(), 'id'));
            self::assertSame('standalone', $this->restarts->restartingAgents()[0]->nodeId);
            self::assertSame($id, $this->worker->restarted[array_key_last($this->worker->restarted)][0]);
            $this->restarts->onAgentStarted($id);
            $reply = $this->nextReply();
            self::assertSame(CommandConstants::STATUS_OK, $reply->status);
            self::assertSame($id, $reply->payload[CommandConstants::FIELD_AGENT_ID]);
            self::assertSame('standalone', $reply->payload[CommandConstants::FIELD_NODE_ID]);
            self::assertArrayHasKey(CommandConstants::FIELD_NODE_NAME, $reply->payload);
            self::assertNull($reply->payload[CommandConstants::FIELD_NODE_NAME]);
            self::assertSame($before + 2, $this->restarts->revision());
            self::assertSame([], $this->restarts->restartingAgents());
        }
        self::assertSame(true, $this->worker->restarted[2][1], 'POLICY carries the placement sanction');
        self::assertSame(false, $this->worker->restarted[0][1], 'A node replica needs no sanction');
    }

    public function testASecondCallerJoinsOneOpenRestartAndGetsItsOwnReply(): void
    {
        $this->agents->started['replica'] = true;
        $this->worker->linked['replica'] = true;
        $this->restarts->request($this->request('replica', 'c1'), 100.0);
        $this->restarts->request($this->request('replica', 'c2'), 105.0);

        self::assertCount(1, $this->worker->restarted);
        self::assertSame(1, $this->restarts->revision());
        $this->restarts->onAgentStarted('replica');
        self::assertSame('c1', $this->nextReply()->correlationId);
        self::assertSame('c2', $this->nextReply()->correlationId);
        self::assertSame(2, $this->restarts->revision());
    }

    public function testOpenMarksAreSortedById(): void
    {
        foreach (['singleton', 'replica'] as $id) {
            $this->agents->started[$id] = true;
            $this->worker->linked[$id] = true;
            $this->restarts->request($this->request($id, $id), 100.0);
        }

        self::assertSame(['replica', 'singleton'], array_column($this->restarts->restartingAgents(), 'id'));
        self::assertSame(2, $this->restarts->revision());
    }

    public function testThirteenSecondWindowAnswersButKeepsTheOpenMark(): void
    {
        $this->agents->started['replica'] = true;
        $this->worker->linked['replica'] = true;
        $this->restarts->request($this->request('replica'), 100.0);

        $this->restarts->tick(112.9);
        self::assertNull(Hilos::$sr?->getNextQueuedSignal());
        $this->restarts->tick(113.0);
        self::assertSame('Agent replica is not up yet after 13s; the restart goes on', $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE]);
        self::assertSame(1, $this->restarts->revision());
        self::assertCount(1, $this->restarts->restartingAgents());
        $this->restarts->onAgentStarted('replica');
        self::assertNull(Hilos::$sr?->getNextQueuedSignal());
        self::assertSame(2, $this->restarts->revision());
    }

    public function testAnAbandonedCallerLeavesNoReplyWhileTheRestartContinues(): void
    {
        $this->agents->started['replica'] = true;
        $this->worker->linked['replica'] = true;
        $this->restarts->request($this->request('replica'), 100.0);
        $this->restarts->onCommandAbandoned('c1');
        $this->restarts->onAgentStarted('replica');

        self::assertNull(Hilos::$sr?->getNextQueuedSignal());
        self::assertSame([], $this->restarts->restartingAgents());
    }

    public function testValidationAndLocalRefusalsNeverStopTheAgent(): void
    {
        $cases = [
            [$this->request('absent'), 'No agent type absent in this installation'],
            [$this->request('indexed'), 'Agent type indexed needs an index: indexed:<index>'],
            [$this->request('replica:1'), 'Agent type replica takes no index'],
            [$this->request('replica', nodeId: 'missing'), 'No node missing in this installation'],
            [$this->request('replica'), 'Agent replica is not running on node standalone'],
        ];
        foreach ($cases as [$request, $message]) {
            $this->restarts->request($request);
            self::assertSame($message, $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE]);
        }
        self::assertSame([], $this->worker->restarted);
        self::assertSame(0, $this->restarts->revision());
    }

    public function testFreezePendingStartAndLostWorkerLinkRefuseBeforeStop(): void
    {
        $this->agents->started['replica'] = true;
        $this->worker->linked['replica'] = true;
        $runtime = new AgentRestartsFreezeRt();
        $runtime->hilosProtectedModeRuntime->phase = ProtectedModeRuntime::PHASE_ACTIVE;
        Hilos::$rt = $runtime;
        $this->restarts->request($this->request('replica'));
        self::assertSame(
            'Node standalone is frozen by protected mode; replica was not stopped',
            $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE],
        );

        Hilos::$rt = null;
        $this->agents->started['replica'] = false;
        $this->restarts->request($this->request('replica'));
        self::assertSame('Agent replica is not running on node standalone', $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE]);

        $this->agents->started['replica'] = true;
        unset($this->worker->linked['replica']);
        $this->restarts->request($this->request('replica'));
        self::assertSame(
            'Agent replica could not be stopped: its worker link is gone',
            $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE],
        );
        self::assertSame([], $this->worker->restarted);
    }

    public function testStopAndStartFailuresCloseTheMarkAndAnswer(): void
    {
        $this->agents->started['replica'] = true;
        $this->worker->linked['replica'] = true;
        $this->worker->failure = new LogicException('old link went away');
        $this->restarts->request($this->request('replica'));
        self::assertSame(
            'Agent replica could not be stopped: its worker link is gone',
            $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE],
        );
        self::assertSame([], $this->restarts->restartingAgents());

        $this->worker->failure = new RuntimeException('no worker room');
        $this->worker->afterRestart = function (): void {
            $this->agents->started['replica'] = false;
        };
        $this->restarts->request($this->request('replica'));
        self::assertSame(
            'Agent replica did not start again: no worker room',
            $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE],
        );
        self::assertSame([], $this->restarts->restartingAgents());

        $this->worker->failure = null;
        $this->worker->afterRestart = null;
        $this->agents->started['replica'] = true;
        $this->restarts->request($this->request('replica'));
        $this->restarts->onAgentStartFailed('replica', 'onStart refused');
        self::assertSame(
            'Agent replica did not start again: onStart refused',
            $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE],
        );
    }

    public function testQuietStartGateAndWorkerLossEndTheOpenMark(): void
    {
        $this->agents->started['replica'] = true;
        $this->worker->linked['replica'] = true;
        $this->worker->afterRestart = function (): void {
            unset($this->agents->started['replica']);
        };
        $this->restarts->request($this->request('replica'));
        self::assertSame(
            'Agent replica did not start again: the local start gate refused it',
            $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE],
        );
        self::assertSame([], $this->restarts->restartingAgents());

        $this->worker->afterRestart = null;
        $this->agents->started['replica'] = true;
        $this->restarts->request($this->request('replica'));
        $this->restarts->onAgentsLost(['replica']);
        self::assertSame(
            'Agent replica did not start again: its worker was lost',
            $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE],
        );
        self::assertSame([], $this->restarts->restartingAgents());
    }

    public function testNoWorkerServerRefusesWithoutOpeningAMark(): void
    {
        $restarts = new AgentRestarts($this->agents, static fn (): ?WorkerServer => null, new CommandReplyOrigins());
        $restarts->request($this->request('replica'));

        self::assertSame('This daemon restarts no agents', $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE]);
        self::assertSame(0, $restarts->revision());
    }

    public function testDepartedAskerIsRemovedAndLeadershipLossClosesOnlyLeaderWork(): void
    {
        $this->agents->started['replica'] = true;
        $this->worker->linked['replica'] = true;
        $foreign = new CommandRequestDTO('c1', 'agent:restart', [
            CommandConstants::FIELD_AGENT_TYPE => 'replica',
            CommandConstants::FIELD_AGENT_INDEX => null,
            CommandConstants::FIELD_NODE_ID => null,
        ], 'n2');
        $this->restarts->request($foreign, 100.0);
        $this->restarts->onNodeLeft('n2');
        $this->restarts->onAgentStarted('replica');
        self::assertNull(Hilos::$sr?->getNextQueuedSignal());

        $this->agents->started['singleton'] = true;
        $this->worker->linked['singleton'] = true;
        $this->restarts->executeHere($this->request('singleton'), 'singleton', null, 'singleton', 'standalone', true, 200.0);
        $this->restarts->onLostLeadership();
        self::assertSame(
            'Leadership changed during the restart of singleton',
            $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE],
        );
        self::assertSame([], $this->restarts->restartingAgents());
    }

    public function testForeignCallerIsRememberedOnlyWhenItsReplyIsQueued(): void
    {
        $origins = new CommandReplyOrigins();
        $restarts = new AgentRestarts($this->agents, fn (): WorkerServer => $this->worker, $origins);
        $this->agents->started['replica'] = true;
        $this->worker->linked['replica'] = true;
        $foreign = new CommandRequestDTO('c-foreign', 'agent:restart', [
            CommandConstants::FIELD_AGENT_TYPE => 'replica',
            CommandConstants::FIELD_AGENT_INDEX => null,
            CommandConstants::FIELD_NODE_ID => null,
        ], 'n2');

        $restarts->request($foreign, 100.0);
        self::assertNull($origins->take('c-foreign', microtime(true)));
        $restarts->onAgentStarted('replica');

        self::assertSame('n2', $origins->take('c-foreign', microtime(true)));
        self::assertSame('c-foreign', $this->nextReply()->correlationId);
    }

    public function testPeerReplicaRequestStopsAtItsReceivingNodeAndKeepsTheOrigin(): void
    {
        $origins = new CommandReplyOrigins();
        $restarts = new AgentRestarts($this->agents, fn (): WorkerServer => $this->worker, $origins);
        $this->agents->started['replica'] = true;
        $this->worker->linked['replica'] = true;

        $restarts->fromPeer(new PeerAgentRestartDTO('c-peer', 'asking-node', 'replica', null, 'standalone', false));
        self::assertSame('replica', $restarts->restartingAgents()[0]->id);
        $restarts->onAgentStarted('replica');

        self::assertSame('asking-node', $origins->take('c-peer', microtime(true)));
        self::assertSame('standalone', $this->nextReply()->payload[CommandConstants::FIELD_NODE_ID]);
    }

    public function testReleasedInPlaceRestartKeepsTheOriginalRouteUntilItsDeferredOutcome(): void
    {
        $this->installCluster(false, ['self' => ['slots=10'], 'leader' => ['slots=10']]);
        $origins = new CommandReplyOrigins();
        $restarts = new AgentRestarts($this->agents, fn (): WorkerServer => $this->worker, $origins);
        $this->agents->started['policy'] = true;
        $this->worker->linked['policy'] = true;
        $routeLive = true;
        $route = static function () use (&$routeLive): bool {
            return $routeLive;
        };

        $restarts->fromPeer(new PeerAgentRestartDTO('placed-restart', 'caller', 'policy', null, 'self', true), $route);
        self::assertSame('policy', $restarts->restartingAgents()[0]->id);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        $restarts->onNodeLeft('caller');
        $restarts->onAgentStarted('policy');
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertInstanceOf(PeerCommandRefusalSource::class, $signal->signalSource);
        self::assertSame('caller', $signal->signalSource->remoteOrigin);
        self::assertSame($route, $signal->signalSource->returnRoute);
        self::assertSame('placed-restart', $signal->data->correlationId);
        self::assertNull($origins->take('placed-restart', microtime(true)));
        $routeLive = false;
        self::assertFalse(($signal->signalSource->returnRoute)());
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testRemoteReplicaAndLeaderRequestsCarryOneFinalPeerAddress(): void
    {
        $this->installCluster(false, ['self' => ['slots=10'], 'remote' => ['slots=10'], 'leader' => ['slots=10']]);

        $this->restarts->request($this->request('replica', 'replica-request', 'remote'));
        $this->restarts->request($this->request('singleton', 'leader-request'));

        self::assertCount(2, $this->forwarded);
        self::assertSame('remote', $this->forwarded[0][0]);
        self::assertSame('replica-request', $this->forwarded[0][1]->correlationId);
        self::assertSame('self', $this->forwarded[0][1]->originNodeId);
        self::assertSame('remote', $this->forwarded[0][1]->nodeId);
        self::assertFalse($this->forwarded[0][1]->inPlace);
        self::assertSame('leader', $this->forwarded[1][0]);
        self::assertSame('leader-request', $this->forwarded[1][1]->correlationId);
        self::assertNull($this->forwarded[1][1]->nodeId);
        self::assertFalse($this->forwarded[1][1]->inPlace);
        ($this->forwarded[0][2])(new PeerRequestOutcome(DeliveryOutcome::Done));
        ($this->forwarded[1][2])(new PeerRequestOutcome(DeliveryOutcome::Done));
        self::assertNull(Hilos::$sr?->getNextQueuedSignal());
        self::assertSame([], $this->worker->restarted);
    }

    public function testKnownRemoteNodesWithRefusingLinksGiveDestinationSpecificErrors(): void
    {
        $this->installCluster(false, ['self' => ['slots=10'], 'remote' => ['slots=10'], 'leader' => ['slots=10']]);
        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('self', router: Hilos::$sr);
            $this->restarts = new AgentRestarts(
                $this->agents,
                fn (): WorkerServer => $this->worker,
                new CommandReplyOrigins(),
                static fn (): PeerServer => $network->server('self'),
            );

            $this->restarts->request($this->request('replica', 'replica-request', 'remote'));
            $this->restarts->request($this->request('singleton', 'leader-request'));
            self::assertNull(Hilos::$sr?->getNextQueuedSignal());
            $network->run();
            self::assertEquals(CommandReplyDTO::error('replica-request', 'Node remote is silent'), $this->nextReply());
            self::assertEquals(CommandReplyDTO::error('leader-request', 'The leader leader is unreachable'), $this->nextReply());
            self::assertNull(Hilos::$sr?->getNextQueuedSignal());
            self::assertSame([], $this->worker->restarted);
        } finally {
            $network->close();
        }
    }

    #[TestWith([DeliveryOutcome::Unknown, null, 'leader left before answering; the restart may have happened'])]
    #[TestWith([DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed, 'The restart failed on leader'])]
    #[TestWith([DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader, 'leader does not take this restart from self'])]
    public function testAForwardedRestartReturnsThePeerError(
        DeliveryOutcome $outcome, ?DeliveryRefusalReason $reason, string $message,
    ): void {
        $this->installCluster(false, ['self' => [], 'leader' => []]);
        $this->restarts->request($this->request('singleton', 'restart'));
        ($this->forwarded[0][2])(new PeerRequestOutcome($outcome, $reason));
        self::assertEquals(CommandReplyDTO::error('restart', $message), $this->nextReply());
        self::assertNull(Hilos::$sr?->getNextQueuedSignal());
    }

    public function testExpiredRestartLogsOneWarningAndRepliesToTheOriginalCommand(): void
    {
        $this->installCluster(false, ['self' => [], 'leader' => []]);
        $log = tempnam(sys_get_temp_dir(), 'restart-expired');
        self::assertIsString($log);
        Logger::setLogFile($log);
        try {
            $logAtReply = null;
            Hilos::$sr->setQueueWake(static function () use ($log, &$logAtReply): void {
                $logAtReply = (string)file_get_contents($log);
            });
            $this->restarts->request($this->request('indexed:37', 'late-restart'));
            ($this->forwarded[0][2])(new PeerRequestOutcome(DeliveryOutcome::Expired));
            $contents = (string)file_get_contents($log);
            $warning = 'Peer agent restart expired before it could run';
            self::assertSame(1, substr_count($contents, $warning));
            self::assertMatchesRegularExpression('/WARNING[^\n]*' . preg_quote($warning, '/') . '/', $contents);
            self::assertStringContainsString(
                $warning . ' {"agentId":"indexed:37","correlationId":"late-restart","originNodeId":"self","targetNodeId":"leader","inPlace":false}',
                $logAtReply,
            );
            self::assertEquals(
                CommandReplyDTO::error('late-restart', 'leader received the restart too late; it was not run'), $this->nextReply(),
            );
            self::assertNull(Hilos::$sr?->getNextQueuedSignal());
        } finally {
            Logger::resetLogFile();
            unlink($log);
        }
    }

    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function testUnwrittenRestartUsesTheOriginalCallerAndDestinationRole(bool $toLeader, bool $overflow): void
    {
        $this->mountLogsRuntime();
        try {
            $this->publishLogNode('b', 'East');
            $runtime = $this->createStub(RtContext::class);
            $runtime->method('__get')->willReturnMap([[HilosClusterNode::RT_COLLECTION, Hilos::$rt->hilosClusterNodes]]);
            Hilos::$rt = $runtime;
            $manager = new PageAgentRestartTestManager();
            PeerWaiterScenario::run($manager, function (PeerWaiterScenario $peer) use ($manager, $toLeader, $overflow): void {
                $origins = new ReflectionProperty(DaemonManager::class, 'commandReplyOrigins')->getValue($manager);
                $restarts = new ReflectionProperty(DaemonManager::class, 'agentRestarts')->getValue($manager);
                Hilos::$cluster->registerLeadership(new AgentRestartsTestLeadership(false, $toLeader ? 'b' : 'c'));
                if ($overflow) {
                    $peer->fillWindows();
                } else {
                    $peer->cut();
                }
                $before = $peer->session->counters()->sent;
                new ReflectionMethod(AgentRestarts::class, 'forward')->invoke(
                    $restarts, new CommandRequestDTO('restart', 'agent:restart', originNodeId: 'console'), 'reader', null, 'b', false, $toLeader,
                );
                self::assertSame($before + 1, $peer->session->counters()->sent);
                Hilos::$cluster->registerLeadership(new AgentRestartsTestLeadership(false, $toLeader ? 'c' : 'b'));
                $peer->end($overflow);
                self::assertNull($origins->take('restart', microtime(true)));
                $peer->network->run();
                $message = $toLeader ? 'The leader b is unreachable' : 'Node East (b) is silent';
                $reply = Hilos::$sr->getNextQueuedSignal();
                self::assertSame(SignalTypeConstants::COMMAND_REPLY, $reply?->signalType->getType());
                self::assertSame('restart', $reply->signalName->getName());
                self::assertEquals(CommandReplyDTO::error('restart', $message), $reply->data);
                self::assertSame('console', $origins->take('restart', microtime(true)));
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
            });
        } finally {
            $this->restoreLogsRuntime();
        }
    }

    public function testWrittenRestartWithoutAnAnswerReturnsOneUnknownError(): void
    {
        $manager = new PageAgentRestartTestManager();
        PeerWaiterScenario::run($manager, static function (PeerWaiterScenario $peer) use ($manager): void {
            $restarts = new ReflectionProperty(DaemonManager::class, 'agentRestarts')->getValue($manager);
            new ReflectionMethod(AgentRestarts::class, 'forward')->invoke(
                $restarts, new CommandRequestDTO('written', 'agent:restart', originNodeId: 'console'), 'reader', null, 'b', false, false,
            );
            self::assertSame($peer->session->counters()->sent, $peer->session->writtenThrough());
            $peer->end();
            $peer->network->run();
            self::assertEquals(
                CommandReplyDTO::error('written', 'b left before answering; the restart may have happened'), Hilos::$sr->getNextQueuedSignal()?->data,
            );
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            $origins = new ReflectionProperty(DaemonManager::class, 'commandReplyOrigins')->getValue($manager);
            self::assertSame('console', $origins->take('written', microtime(true)));
        });
    }

    public function testLeaderRefusesPlacingAbsentAndWrongNodePolicyRecordsPrecisely(): void
    {
        [$placement] = $this->installCluster(true, ['self' => ['slots=10'], 'remote' => ['slots=10']]);

        $placement->registry()->put(new PlacementRecord('policy', null, 'remote', PlacementState::Placing));
        $this->restarts->request($this->request('policy', nodeId: 'self'));
        self::assertSame('Agent policy is still being placed', $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE]);

        $placement->registry()->forget('policy');
        $this->restarts->request($this->request('policy'));
        self::assertSame('Agent policy is not running anywhere', $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE]);

        $placement->registry()->put(new PlacementRecord('policy', null, 'remote', PlacementState::Started));
        $this->restarts->request($this->request('policy', nodeId: 'self'));
        self::assertSame('Agent policy runs on node remote, not on self', $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE]);
        self::assertSame([], $this->worker->restarted);
        self::assertSame([], $this->forwarded);
    }

    /** No-host records must refuse a restart before any node is addressed or any worker stopped. */
    public function testPolicyRecordsWithoutHostsCannotBeRestarted(): void
    {
        [$placement, $mesh] = $this->installCluster(true, ['self' => [], 'remote' => ['slots=10']]);
        foreach ([PlacementState::Failed, PlacementState::Unplaced, PlacementState::Stopped] as $state) {
            $record = new PlacementRecord('policy', null, null, $state);
            $placement->registry()->put($record);

            $this->restarts->request($this->request('policy'));

            self::assertSame('Agent policy is not running anywhere', $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE]);
            self::assertSame($record, $placement->registry()->get('policy'));
        }
        self::assertSame([], $this->worker->restarted);
        self::assertSame([], $this->forwarded);
        self::assertSame([], $mesh->sent);
        self::assertSame([], $this->restarts->restartingAgents());
    }

    public function testLeaderKeepsPolicyOnRemoteHostWhenItIsTheBestNode(): void
    {
        [$placement] = $this->installCluster(true, ['self' => [], 'remote' => ['slots=10']]);
        $placement->registry()->put(new PlacementRecord('policy', null, 'remote', PlacementState::Started));

        $this->restarts->request($this->request('policy'));

        self::assertSame('remote', $this->forwarded[0][0]);
        self::assertSame('remote', $this->forwarded[0][1]->nodeId);
        self::assertTrue($this->forwarded[0][1]->inPlace);
        self::assertNull(Hilos::$sr?->getNextQueuedSignal());
        self::assertSame([], $this->worker->restarted);
    }

    /** No other mark tells the leader about this restart, and an unfinished one must not look movable. */
    #[TestWith([DeliveryOutcome::Done])]
    #[TestWith([DeliveryOutcome::Refused])]
    #[TestWith([DeliveryOutcome::NotDelivered])]
    #[TestWith([DeliveryOutcome::Unknown])]
    #[TestWith([DeliveryOutcome::Expired])]
    public function testAForwardedRestartHoldsTheAddressUntilItsHostAnswers(DeliveryOutcome $outcome): void
    {
        $placement = $this->leaderOfARunningPolicyAgent();
        $this->restarts->request($this->request('policy'));
        self::assertTrue($this->forwarded[0][1]->inPlace);
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('policy', null)->obstacle);

        ($this->forwarded[0][2])(new PeerRequestOutcome(
            $outcome, $outcome === DeliveryOutcome::Refused ? DeliveryRefusalReason::HandlerFailed : null,
        ));

        self::assertTrue($placement->moveVerdict('policy', null)->isAllowed());
    }

    public function testARestartTheTransportCouldNotTakeHoldsNothing(): void
    {
        $placement = $this->leaderOfARunningPolicyAgent();
        $restarts = new AgentRestarts($this->agents, fn (): WorkerServer => $this->worker, new CommandReplyOrigins(),
            sendRestartFrame: static fn () => throw new RuntimeException('no transport'));

        $restarts->request($this->request('policy'));

        self::assertSame('No node can take policy now; it was not stopped', $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE]);
        self::assertTrue($placement->moveVerdict('policy', null)->isAllowed());
    }

    /** The policy prefers another node, and the pinned agent still comes back where it ran. */
    public function testLeaderRestartsAPinnedAgentOnItsHostWhenAnotherNodeIsBetter(): void
    {
        [$placement, $mesh] = $this->installCluster(true, ['self' => [], 'remote' => [], 'target' => ['slots=10']]);
        self::assertSame('target', $placement->bestNodeFor('pinned', null));
        $record = new PlacementRecord('pinned', null, 'remote', PlacementState::Started);
        $placement->registry()->put($record);

        $this->restarts->request($this->request('pinned'));

        self::assertCount(1, $this->forwarded);
        self::assertSame('remote', $this->forwarded[0][0]);
        self::assertSame('remote', $this->forwarded[0][1]->nodeId);
        self::assertTrue($this->forwarded[0][1]->inPlace);
        self::assertNull(Hilos::$sr?->getNextQueuedSignal());
        self::assertSame([], $mesh->sent);
        self::assertSame($record, $placement->registry()->get('pinned'));
    }

    /** The same shortage that refuses an ordinary agent does not concern a pinned one. */
    public function testLeaderRestartsAPinnedAgentOnItsHostWhenNoNodeFits(): void
    {
        [$placement, $mesh] = $this->installCluster(true, ['self' => [], 'remote' => []]);
        self::assertNull($placement->bestNodeFor('pinned', null));
        $placement->registry()->put(new PlacementRecord('policy', null, 'remote', PlacementState::Started));
        $placement->registry()->put(new PlacementRecord('pinned', null, 'remote', PlacementState::Started));

        $this->restarts->request($this->request('policy'));
        self::assertSame('No node can take policy now; it was not stopped', $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE]);
        self::assertSame([], $this->forwarded);

        $this->restarts->request($this->request('pinned'));
        self::assertNull(Hilos::$sr?->getNextQueuedSignal());
        self::assertCount(1, $this->forwarded);
        self::assertSame('remote', $this->forwarded[0][0]);
        self::assertTrue($this->forwarded[0][1]->inPlace);
        self::assertSame([], $mesh->sent);
    }

    public function testLeaderMovesPolicyOnlyAfterOldHostReportsStopped(): void
    {
        [$placement, $mesh] = $this->installCluster(true, ['self' => [], 'remote' => [], 'target' => ['slots=10']]);
        PlacementTopicsFixture::forPlacement($placement);
        $placement->onBecameLeader(1000.0);
        FakePlacementMesh::hosted($placement, 'remote', new HostedAgentsPicture([], null));
        FakePlacementMesh::hosted($placement, 'target', new HostedAgentsPicture([], null));
        $placement->tick(1000.0);
        $order = new PlacementId('self', 0, 1);
        $placement->registry()->put(new PlacementRecord('policy', null, 'remote', PlacementState::Started, placementId: $order));

        $this->restarts->request($this->request('policy'));
        self::assertSame('remote', $mesh->sent[0][0]);
        self::assertInstanceOf(PeerStopAgentDTO::class, $mesh->sent[0][1]);
        self::assertSame('remote', $placement->registry()->get('policy')?->nodeId);
        self::assertSame(['policy'], array_column($this->restarts->restartingAgents(), 'id'));
        self::assertNull(Hilos::$sr?->getNextQueuedSignal());

        $stop = $mesh->sent[0][1];
        $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus()));
        self::assertSame('target', $placement->registry()->get('policy')?->nodeId);
        $assignment = $placement->registry()->get('policy')?->placementId;
        self::assertNotNull($assignment);
        $placement->onAgentStatus('target', PeerAgentStatusDTO::started('policy', null, 1, $assignment, $assignment->term));
        self::assertNull(Hilos::$sr?->getNextQueuedSignal());
        self::assertSame(['policy'], array_column($this->restarts->restartingAgents(), 'id'));
        $placement->onAgentStatus('target', PeerAgentStatusDTO::started('policy', null, 1, $assignment, $assignment->term, workerStarted: true));
        $reply = $this->nextReply();
        self::assertSame(CommandConstants::STATUS_OK, $reply->status);
        self::assertSame('target', $reply->payload[CommandConstants::FIELD_NODE_ID]);
        self::assertSame([], $this->restarts->restartingAgents());
    }

    /** The host has the most room, so only its placement block sends the restarted agent away (HIL-2778). */
    public function testLeaderMovesPolicyOffABlockedHostOnlyAfterItReportsStopped(): void
    {
        [$placement, $mesh] = $this->installCluster(true, ['self' => [], 'remote' => ['slots=100'], 'target' => ['slots=10']]);
        PlacementTopicsFixture::forPlacement($placement);
        $placement->onBecameLeader(1000.0);
        FakePlacementMesh::hosted($placement, 'remote', new HostedAgentsPicture([], null));
        FakePlacementMesh::hosted($placement, 'target', new HostedAgentsPicture([], null));
        $placement->tick(1000.0);
        $order = new PlacementId('self', 0, 1);
        $placement->registry()->put(new PlacementRecord('policy', null, 'remote', PlacementState::Started, placementId: $order));
        self::assertSame('remote', $placement->bestNodeFor('policy', null));
        $mesh->placementReadings['remote'] = NodePlacementReading::Blocked;

        $this->restarts->request($this->request('policy'));

        self::assertSame([], $this->forwarded);
        self::assertCount(1, $mesh->sent);
        [$stoppedNode, $stop] = $mesh->sent[0];
        self::assertSame('remote', $stoppedNode);
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        self::assertSame('remote', $placement->registry()->get('policy')?->nodeId);

        $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus()));

        $assignment = $placement->registry()->get('policy');
        self::assertSame('target', $assignment?->nodeId);
        self::assertNotNull($assignment->placementId);
        $placement->onAgentStatus('target', PeerAgentStatusDTO::started(
            'policy', null, 1, $assignment->placementId, $assignment->placementId->term, workerStarted: true,
        ));
        $reply = $this->nextReply();
        self::assertSame(CommandConstants::STATUS_OK, $reply->status);
        self::assertSame('target', $reply->payload[CommandConstants::FIELD_NODE_ID]);
    }

    public function testLeaderDoesNotStopPolicyOnABlockedHostWhenNoOtherNodeFits(): void
    {
        [$placement, $mesh] = $this->installCluster(true, ['self' => [], 'remote' => ['slots=10']]);
        $record = new PlacementRecord('policy', null, 'remote', PlacementState::Started);
        $placement->registry()->put($record);
        $mesh->placementReadings['remote'] = NodePlacementReading::Blocked;

        $this->restarts->request($this->request('policy'));

        self::assertSame('No node can take policy now; it was not stopped', $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE]);
        self::assertSame([], $this->forwarded);
        self::assertSame([], $mesh->sent);
        self::assertSame($record, $placement->registry()->get('policy'));
        self::assertSame([], $this->restarts->restartingAgents());
    }

    /** A pinned agent is not placed anew by its restart, so the block of its host does not concern it (HIL-2778). */
    public function testLeaderRestartsAPinnedAgentInPlaceOnABlockedHost(): void
    {
        [$placement, $mesh] = $this->installCluster(true, ['self' => [], 'remote' => ['slots=10'], 'target' => ['slots=10']]);
        $record = new PlacementRecord('pinned', null, 'remote', PlacementState::Started);
        $placement->registry()->put($record);
        $mesh->placementReadings['remote'] = NodePlacementReading::Blocked;
        self::assertSame('target', $placement->bestNodeFor('pinned', null));

        $this->restarts->request($this->request('pinned'));

        self::assertCount(1, $this->forwarded);
        self::assertSame('remote', $this->forwarded[0][0]);
        self::assertSame('remote', $this->forwarded[0][1]->nodeId);
        self::assertTrue($this->forwarded[0][1]->inPlace);
        self::assertNull(Hilos::$sr?->getNextQueuedSignal());
        self::assertSame([], $mesh->sent);
        self::assertSame($record, $placement->registry()->get('pinned'));
    }

    public function testTheDaemonKeepsAMoveCallerWhenItsOldHostRejoinsBeforeGrace(): void
    {
        $manager = new class extends DaemonManager {
            /** @return SignalRouter Router holding the local caller's reply */
            protected function createSignalRouter(): SignalRouter
            {
                return new SignalRouter();
            }

            /** @return AgentManagerDaemon Agent roster for the daemon */
            protected function createAgentManagerDaemon(): AgentManagerDaemon
            {
                return new AgentRestartsTestAgents();
            }
        };
        [$placement, $mesh] = $this->installCluster(true, ['self' => [], 'remote' => [], 'target' => ['slots=10']], $manager);
        $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $topics = new PlacementTopicsFixture('self', $placement, rejoinStops: true);
        $placement->onBecameLeader($now, 7);
        FakePlacementMesh::hosted($placement, 'remote', new HostedAgentsPicture([], null));
        FakePlacementMesh::hosted($placement, 'target', new HostedAgentsPicture([], null));
        $placement->tick($now);
        $order = new PlacementId('self', 7, 1);
        $placement->registry()->put(new PlacementRecord('policy', null, 'remote', PlacementState::Started, placementId: $order));
        $this->restarts->request($this->request('policy', 'live-caller'), $now);
        [$nodeId, $stop] = $mesh->sent[0];
        self::assertSame('remote', $nodeId);
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        self::assertSame($order, $stop->placementId);

        $identity = NodeIdentity::of('remote', 'Node remote', NodeRole::Master, []);
        self::assertTrue(Hilos::$cluster->registry()->markOffline('remote', $now));
        $manager->onNodeLeft(ClusterNode::fromIdentity($identity, false, $now));
        $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Unknown));
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame('remote', $placement->registry()->get('policy')?->nodeId);

        Hilos::$cluster->registry()->recordPeer($identity, $now + 0.1);
        $placement->noteNodeOnline('remote', $now + 0.1);
        $previousHost = $topics->session('remote');
        $joinedHost = $topics->reconnect('remote');
        self::assertNotSame($previousHost, $joinedHost);
        $stops = array_values(array_filter(array_column($mesh->sent, 1),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerStopAgentDTO));
        self::assertEquals([$stop, $stop], $stops);
        $mesh->completeRequest($stops[1], new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus()), attempt: 1);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        $topics->hosted('remote', new HostedAgentsPicture([], null));
        $placement->tick($now + 0.1);
        $replacement = $placement->registry()->get('policy');
        self::assertSame('target', $replacement?->nodeId);
        self::assertTrue($order->precedes($replacement->placementId));
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        $started = PeerAgentStatusDTO::started('policy', null, 1, $replacement->placementId, 7, workerStarted: true);
        $placement->onAgentStatus('target', $started);
        $placement->onAgentStatus('target', $started);
        $reply = $this->nextReply();
        self::assertSame('live-caller', $reply->correlationId);
        self::assertSame(CommandConstants::STATUS_OK, $reply->status);
        self::assertSame('target', $reply->payload[CommandConstants::FIELD_NODE_ID]);
        self::assertSame([], $this->restarts->restartingAgents());
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testNativeDeadlineOnlyCuesTheGuardAndLeavesTheRestartOpen(): void
    {
        $loop = new EventLoop();
        $wakes = 0;
        try {
            $this->restarts->attachEventLoop($loop, static function () use (&$wakes): void { ++$wakes; });
            $this->agents->started['replica'] = true;
            $this->worker->linked['replica'] = true;
            $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
            $this->restarts->request($this->request('replica'), $now - CommandChannelWindows::AGENT_WAIT_SECONDS);
            $this->poll($loop);
            self::assertSame(1, $wakes);
            self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'Native readiness executes no restart business');
            $this->restarts->tick();
            self::assertSame('Agent replica is not up yet after 13s; the restart goes on', $this->nextReply()->payload['message']);
            self::assertNull($this->timer()->getDeadline());
            self::assertSame(1, $this->restarts->revision());
            self::assertCount(1, $this->restarts->restartingAgents());
            $this->poll($loop);
            self::assertSame(1, $wakes);
            self::assertFalse($loop->hasReadyWork());
            $this->restarts->onAgentStarted('replica');
            self::assertSame(2, $this->restarts->revision());
            self::assertSame([], $this->restarts->restartingAgents());
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            $this->restarts->detachEventLoop();
            $loop->close();
        }
    }

    public function testJoinedCallersKeepOriginalWindowsAcrossRemovalAndRebind(): void
    {
        $loop = new EventLoop();
        $other = new EventLoop();
        $wakes = 0;
        $wake = static function () use (&$wakes): void { ++$wakes; };
        try {
            $this->restarts->attachEventLoop($loop, $wake);
            $this->agents->started['replica'] = true;
            $this->worker->linked['replica'] = true;
            $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
            $this->restarts->request($this->request('replica', 'first'), $now);
            $this->restarts->request($this->request('replica', 'second'), $now + 2);
            self::assertFalse($loop->hasReadyWork(), 'Pending callers are not runnable');
            $old = $this->timer();
            $generation = new ReflectionProperty(EventLoopTimer::class, 'generation')->getValue($old);
            self::assertSame($now + 13.0, $old->getDeadline());
            $this->restarts->request($this->request('replica', 'first'), $now + 4);
            $this->poll($loop);
            self::assertSame($generation, new ReflectionProperty(EventLoopTimer::class, 'generation')->getValue($old));
            $this->restarts->onCommandAbandoned('first');
            self::assertSame($now + 15.0, $old->getDeadline());
            $this->restarts->attachEventLoop($other, $wake);
            self::assertNull($old->getDeadline());
            self::assertSame($now + 15.0, $this->timer()->getDeadline());
            $this->poll($loop);
            $this->poll($other);
            self::assertSame(0, $wakes);
            $this->restarts->tick($now + 14.0);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            $this->restarts->tick($now + 15.0);
            self::assertSame('second', $this->nextReply()->correlationId);
            self::assertNull($this->timer()->getDeadline());
            self::assertSame(1, $this->restarts->revision());
            self::assertCount(1, $this->worker->restarted);
        } finally {
            $this->restarts->detachEventLoop();
            $loop->close();
            $other->close();
        }
    }

    public function testRetiredNativeCallbackCannotWakeANewRun(): void
    {
        $loop = new EventLoop();
        $wakes = 0;
        try {
            $this->restarts->attachEventLoop($loop, static function () use (&$wakes): void { ++$wakes; });
            $this->agents->started['replica'] = true;
            $this->worker->linked['replica'] = true;
            $this->restarts->request($this->request('replica', 'old'), 0.0);
            $loop->getEventBase()->loop(EventBase::LOOP_NONBLOCK);
            $this->restarts->onAgentStarted('replica');
            self::assertSame('old', $this->nextReply()->correlationId);
            $before = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
            $this->restarts->request($this->request('replica', 'new'));
            $after = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
            $deadline = $this->timer()->getDeadline();
            self::assertGreaterThanOrEqual($before + 13.0, $deadline);
            self::assertLessThanOrEqual($after + 13.0, $deadline);
            $this->poll($loop);
            self::assertSame(0, $wakes);
            self::assertSame($deadline, $this->timer()->getDeadline());
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            $this->restarts->onCommandAbandoned('new');
            self::assertNull($this->timer()->getDeadline());
            self::assertSame(3, $this->restarts->revision());
            $this->restarts->onAgentStarted('replica');
            self::assertSame(4, $this->restarts->revision());
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            $this->restarts->detachEventLoop();
            $loop->close();
        }
    }

    public function testPeerCallerUsesMonotonicOwnerTimeAndRemovesOnlyDepartingOrigin(): void
    {
        $loop = new EventLoop();
        try {
            $this->restarts->attachEventLoop($loop, static function (): void {});
            $this->agents->started['replica'] = true;
            $this->worker->linked['replica'] = true;
            $before = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
            $this->restarts->fromPeer(new PeerAgentRestartDTO('peer', 'asking-node', 'replica', null, 'standalone', false));
            $after = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
            self::assertGreaterThanOrEqual($before + 13.0, $this->timer()->getDeadline());
            self::assertLessThanOrEqual($after + 13.0, $this->timer()->getDeadline());
            $this->restarts->request($this->request('replica', 'local'), $after + 2);
            $this->restarts->onNodeLeft('asking-node');
            self::assertSame($after + 15.0, $this->timer()->getDeadline());
            $this->restarts->onLostLeadership();
            self::assertSame($after + 15.0, $this->timer()->getDeadline());
            $this->restarts->onAgentStarted('replica');
            self::assertSame('local', $this->nextReply()->correlationId);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            self::assertNull($this->timer()->getDeadline());
        } finally {
            $this->restarts->detachEventLoop();
            $loop->close();
        }
    }

    public function testSynchronousFailureCancelsTheDeadlineBeforeNativeDispatch(): void
    {
        $loop = new EventLoop();
        $wakes = 0;
        try {
            $this->restarts->attachEventLoop($loop, static function () use (&$wakes): void { ++$wakes; });
            $this->agents->started['replica'] = true;
            $this->worker->linked['replica'] = true;
            $this->worker->failure = new LogicException('lost link');
            $this->restarts->request($this->request('replica'), 0.0);
            self::assertSame('Agent replica could not be stopped: its worker link is gone', $this->nextReply()->payload['message']);
            self::assertNull($this->timer()->getDeadline());
            $this->poll($loop);
            self::assertSame(0, $wakes);
            self::assertSame([], $this->restarts->restartingAgents());
            self::assertSame(2, $this->restarts->revision());
        } finally {
            $this->restarts->detachEventLoop();
            $loop->close();
        }
    }

    public function testAnOldSynchronousFailureCannotCloseAReenteredRestart(): void
    {
        $loop = new EventLoop();
        try {
            $this->restarts->attachEventLoop($loop, static function (): void {});
            $this->agents->started['replica'] = true;
            $this->worker->linked['replica'] = true;
            $this->worker->afterRestart = function (): void {
                $this->worker->afterRestart = null;
                $this->restarts->onAgentStarted('replica');
                $this->restarts->request($this->request('replica', 'new'));
                throw new LogicException('The old worker call failed after completion');
            };
            $this->restarts->request($this->request('replica', 'old'), 0.0);
            self::assertSame('old', $this->nextReply()->correlationId);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            self::assertCount(1, $this->restarts->restartingAgents());
            self::assertSame(3, $this->restarts->revision());
            self::assertNotNull($this->timer()->getDeadline());
            $this->restarts->onAgentStarted('replica');
            self::assertSame('new', $this->nextReply()->correlationId);
            self::assertNull($this->timer()->getDeadline());
            self::assertSame(4, $this->restarts->revision());
        } finally {
            $this->restarts->detachEventLoop();
            $loop->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAcceptedMoveRepliesToBothCallersBeforeRecoveringTheOtherDeadline(bool $failsAgain): void
    {
        [$placement, $mesh] = $this->installCluster(true, ['self' => [], 'remote' => [], 'target' => ['slots=10'], 'origin' => []]);
        PlacementTopicsFixture::forPlacement($placement);
        $placement->onBecameLeader(1000.0, 7);
        foreach (['remote', 'target', 'origin'] as $peer) {
            FakePlacementMesh::hosted($placement, $peer, new HostedAgentsPicture([], null));
        }
        $placement->tick(1000.0);
        $old = new PlacementId('self', 7, 1);
        $placement->registry()->put(new PlacementRecord('policy', null, 'remote', PlacementState::Started, placementId: $old));
        $mesh->sent = [];
        $loop = new EventLoop();
        $arms = 0;
        $first = new RuntimeException('First deadline registration failed');
        $second = new RuntimeException('Second deadline registration failed');
        $registration = TimerRegistrationFixture::loop(static function () use (&$arms, $first, $second, $failsAgain): void {
            if (++$arms === 1) {
                throw $first;
            }
            if ($failsAgain) {
                throw $second;
            }
        });
        $wakes = 0;
        try {
            $this->restarts->attachEventLoop($loop, static function () use (&$wakes): void {
                ++$wakes;
            });
            $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
            $this->restarts->request($this->request('policy', 'local-move'), $now);
            $this->restarts->fromPeer(new PeerAgentRestartDTO('remote-move', 'origin', 'policy', null, null, false));
            $this->agents->started['replica'] = true;
            $this->worker->linked['replica'] = true;
            $this->restarts->request($this->request('replica', 'neighbor'), $now + 2.0);
            $deadline = $now + 2.0 + CommandChannelWindows::AGENT_WAIT_SECONDS;
            $order = $mesh->sent[0][1];
            $mesh->completeRequest($order, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $order->stoppedStatus()));
            $place = $mesh->sent[1][1];
            $mesh->capabilities = [];
            new ReflectionProperty(EventLoopTimer::class, 'loop')->setValue($this->timer(), $registration);

            try {
                $mesh->completeRequest($place, new PeerRequestOutcome(DeliveryOutcome::Expired));
                self::fail('Expected the accepted outcome to preserve the registration failure');
            } catch (EventLoopException $failure) {
                self::assertSame($first, $failure->getPrevious());
            }
            self::assertSame('local-move', $this->nextReply()->correlationId);
            self::assertSame('remote-move', $this->nextReply()->correlationId);
            $origins = new ReflectionProperty(AgentRestarts::class, 'replyOrigins')->getValue($this->restarts);
            self::assertNull($origins->take('local-move', microtime(true)));
            self::assertSame('origin', $origins->take('remote-move', microtime(true)));
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            self::assertSame(['replica'], array_column($this->restarts->restartingAgents(), 'id'));
            self::assertSame(1, $wakes);

            try {
                $this->restarts->tick($now);
                self::assertFalse($failsAgain);
                self::assertSame($deadline, $this->timer()->getDeadline());
            } catch (EventLoopException $failure) {
                self::assertTrue($failsAgain);
                self::assertSame($second, $failure->getPrevious());
            }
            self::assertSame(2, $arms);
            self::assertSame(1, $wakes);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            if (!$failsAgain) {
                $this->restarts->tick($deadline);
                self::assertSame('neighbor', $this->nextReply()->correlationId);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
            }
        } finally {
            $this->restarts->detachEventLoop();
            $registration->close();
            $loop->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testNumberedEntryReturnsNormallyOnlyAfterItsOwnSynchronousReply(bool $accepted): void
    {
        $loop = new EventLoop();
        $raised = new RuntimeException('Native deadline registration failed');
        $attempts = 0;
        $registration = TimerRegistrationFixture::loop(static function () use (&$attempts, $raised): void {
            if (++$attempts === 1) {
                throw $raised;
            }
        });
        try {
            $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
            $this->restarts->attachEventLoop($loop, static function (): void {});
            foreach (['replica', 'singleton'] as $id) {
                $this->agents->started[$id] = true;
                $this->worker->linked[$id] = true;
            }
            $this->restarts->executeHere($this->request('singleton', 'neighbor'), 'singleton', null, 'singleton', 'standalone', false, $now + 5.0);
            $timerLoop = new ReflectionProperty(EventLoopTimer::class, 'loop');
            if ($accepted) {
                $this->worker->afterRestart = function () use ($timerLoop, $registration): void {
                    $timerLoop->setValue($this->timer(), $registration);
                    $this->restarts->onAgentStartFailed('replica', 'worker did not start');
                };
            } else {
                $timerLoop->setValue($this->timer(), $registration);
            }
            try {
                $this->restarts->fromPeer(new PeerAgentRestartDTO('numbered', 'origin', 'replica', null, 'standalone', false));
                self::assertTrue($accepted);
                $reply = $this->nextReply();
                self::assertSame('numbered', $reply->correlationId);
                self::assertSame('Agent replica did not start again: worker did not start', $reply->payload[CommandConstants::FIELD_MESSAGE]);
                self::assertSame(['singleton'], array_column($this->restarts->restartingAgents(), 'id'));
            } catch (EventLoopException $failure) {
                self::assertFalse($accepted);
                self::assertSame($raised, $failure->getPrevious());
            }
            self::assertSame(1, $attempts);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            $this->restarts->detachEventLoop();
            $registration->close();
            $loop->close();
        }
    }

    #[TestWith(['grace', 1])]
    #[TestWith(['grace', 2])]
    #[TestWith(['change', 1])]
    #[TestWith(['report', 1])]
    #[TestWith(['report-missing', 1])]
    #[TestWith(['grace', 1, 'observer'])]
    #[TestWith(['grace', 0, 'observer'])]
    #[TestWith(['grace', 1, 'direct'])]
    #[TestWith(['grace', 1, 'poll'])]
    #[TestWith(['change', 1, 'registry'])]
    #[TestWith(['report', 1, 'pair'])]
    #[TestWith(['report', 2, 'pair'])]
    #[TestWith(['report', 1, 'changed'])]
    #[TestWith(['report', 1, 'ready'])]
    #[TestWith(['report', 1, 'rebind'])]
    #[TestWith(['report', 1, 'empty'])]
    #[TestWith(['grace', 1, 'pair'])]
    #[TestWith(['change', 1, 'empty', 'open'])]
    #[TestWith(['change', 2, 'empty', 'refuse-open'])]
    #[TestWith(['change', 2, 'empty', 'refuse-join'])]
    #[TestWith(['change', 2, 'pair', 'refuse-earlier'])]
    #[TestWith(['change', 1, 'pair', 'later'])]
    public function testNativePlacementOutcomeRecoversTheNextCommandDeadline(
        string $entry,
        int $armFailures,
        ?string $scenario = null,
        ?string $admission = null,
    ): void {
        $master = new AgentRestartsTestGuardedMaster();
        $master->registerServer($this->worker);
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        $registrationFailure = new RuntimeException('Command deadline registration failed');
        $arms = [];
        $reportRead = false;
        $registration = TimerRegistrationFixture::loop(static function () use (&$arms, &$reportRead, $armFailures, $registrationFailure): void {
            $arms[] = $reportRead;
            if (count($arms) <= $armFailures) {
                throw $registrationFailure;
            }
        });
        try {
            $network->addNode('self', router: Hilos::$sr);
            $network->addNode('target');
            $network->addNode('origin');
            $target = $network->link('self', 'target');
            $origin = $network->link('self', 'origin');
            $network->run();
            $network->registerMaster('self', $master);
            $network->within('self', function () use (
                $master, $network, $target, $origin, $loop, $registration, $entry, $scenario, $admission, $armFailures, $registrationFailure,
                &$arms, &$reportRead,
            ): void {
                $portFailure = match ($scenario) {
                    'poll' => new EventLoopPollException('Placement observer could not poll'),
                    'observer', 'direct', 'registry' => new RuntimeException('Placement publication failed'),
                    default => null,
                };
                $observer = $this->createMock(PlacementObserver::class);
                if ($entry === 'grace') {
                    $observer->expects($scenario === 'pair' ? self::exactly(2) : self::once())->method('onPlacementDegraded')
                        ->willReturnCallback(static function () use ($portFailure): void {
                            if ($portFailure !== null) {
                                throw $portFailure;
                            }
                        });
                }
                [$placement, $mesh] = $this->installCluster(
                    true, ['self' => [], 'remote' => [], 'target' => ['slots=10'], 'origin' => []], $master, $observer,
                );
                $peer = $network->server('self');
                $originWriter = $peer->activeLinkSnapshot()['origin'];
                $originReader = $network->server('origin')->activeLinkSnapshot()['self'];
                $originSession = $originWriter->nodeSession();
                new ReflectionProperty(PeerServer::class, 'agentRestartDoor')->setValue($peer, $master);
                new ReflectionProperty(PeerServer::class, 'placement')->setValue($peer, $placement);
                $peer->setClientSocketAttacher(static function (): void {});
                new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($master, $loop);
                new ReflectionMethod(DaemonManager::class, 'attachCommandRequestEventLoop')->invoke($master);
                new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($master);
                $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
                $topics = new PlacementTopicsFixture('self', $placement, rejoinStops: $entry === 'report-missing', server: $peer);
                $placement->onBecameLeader($now, 7);
                foreach (['remote', 'target', 'origin'] as $node) {
                    FakePlacementMesh::hosted($placement, $node, new HostedAgentsPicture([], null));
                }
                $placement->tick($now);

                $asked = match (true) {
                    $scenario === 'ready' => $now - CommandChannelWindows::AGENT_WAIT_SECONDS - 2.0,
                    $admission === 'later' => $now - 2.0,
                    default => $now,
                };
                $old = new PlacementId('self', 7, 1);
                $placement->registry()->put(new PlacementRecord('policy', null, 'remote', PlacementState::Started, placementId: $old));
                $this->restarts->request($this->request('policy', 'first', originNodeId: 'origin'), $asked);
                $this->restarts->request($this->request('policy', 'joined', originNodeId: 'origin'), $asked);
                $stop = $mesh->sent[0][1];
                $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus()));
                $order = $placement->registry()->get('policy')->placementId;
                $entries = [new PeerPlacedAgentEntry('policy', null, $order, PlacementState::Started, workerStarted: true)];

                if (in_array($scenario, ['pair', 'changed', 'ready', 'rebind', 'empty', 'registry'], true)) {
                    $index = 'batch';
                    $second = new PlacementId('self', 7, $order->sequence + 1);
                    $placement->registry()->put(new PlacementRecord(
                        'indexed-policy', $index, 'remote', PlacementState::Started, placementId: $second,
                    ));
                    $this->restarts->request($this->request("indexed-policy:$index", 'second', originNodeId: 'origin'), $now + 10.0);
                    $stop = array_find(
                        array_reverse($mesh->sent),
                        static fn (array $sent): bool => $sent[1] instanceof PeerStopAgentDTO && $sent[1]->agentIndex === $index,
                    )[1];
                    $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus()));
                    $secondOrder = $placement->registry()->get("indexed-policy:$index")->placementId;
                    $entries[] = new PeerPlacedAgentEntry('indexed-policy', $index, $secondOrder, PlacementState::Started, workerStarted: true);
                    if ($scenario === 'registry') {
                        $placement->setHoldWake(static function (?string $id) use ($portFailure, $index): void {
                            if ($id === "indexed-policy:$index") {
                                throw $portFailure;
                            }
                        });
                    }
                }

                $deadline = null;
                $readRuns = new ReflectionProperty(AgentRestarts::class, 'runs');
                $outcomes = [];
                $handoffDeadlines = [];
                $sendRestart = function (string $correlation) use ($network, &$outcomes): void {
                    $network->within('target', static function () use ($network, $correlation, &$outcomes): void {
                        $sender = $network->server('target');
                        $sender->request('self', new PeerAgentRestartDTO($correlation, 'target', 'replica', null, 'self', false),
                            static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                                $outcomes[] = $outcome;
                            });
                        foreach ($sender->getClients() as $client) {
                            $client->write();
                        }
                    });
                };
                if ($admission !== null) {
                    foreach (['replica', 'singleton'] as $id) {
                        $master->getAgentManagerDaemon()->started[$id] = true;
                        $this->worker->linked[$id] = true;
                    }
                    if ($admission === 'refuse-join') {
                        $this->restarts->request($this->request('replica', 'abandoned'), $now + 5.0);
                        $this->restarts->onCommandAbandoned('abandoned');
                    }
                    if ($scenario === 'pair') {
                        $neighborAsked = $now + ($admission === 'later' ? -1.0 : 5.0);
                        $this->restarts->executeHere(
                            $this->request('singleton', 'neighbor'), 'singleton', null, 'singleton', 'self', false, $neighborAsked,
                        );
                        $deadline = $neighborAsked + CommandChannelWindows::AGENT_WAIT_SECONDS;
                    }
                    $this->worker->afterRestart = function () use (&$handoffDeadlines): void {
                        $handoffDeadlines[] = $this->timer()->getDeadline();
                    };
                } elseif ($scenario !== 'empty') {
                    $master->getAgentManagerDaemon()->started['replica'] = true;
                    $this->worker->linked['replica'] = true;
                    $neighborAsked = $now + ($scenario === 'changed' ? 15.0 : 5.0);
                    if ($scenario === 'ready') {
                        $this->restarts->request($this->request('replica', 'expired', originNodeId: 'origin'), $asked + 1.0);
                    }
                    $this->restarts->request($this->request('replica', 'neighbor', originNodeId: 'origin'), $neighborAsked);
                    $deadline = $neighborAsked + CommandChannelWindows::AGENT_WAIT_SECONDS;
                }
                $neighborRun = $readRuns->getValue($this->restarts)['singleton'] ?? null;
                $joinRun = $readRuns->getValue($this->restarts)['replica'] ?? null;
                $handoffs = $this->worker->restarted;

                if ($entry === 'report-missing') {
                    $attacher = new ReflectionProperty(AbstractServer::class, 'clientSocketAttacher');
                    $attacher->setValue($peer, null);
                    $placement->noteNodeOffline('target', $now);
                    $network->restart('target');
                    $target = $network->link('self', 'target');
                    $network->run();
                    $placement->noteNodeOnline('target', $now);
                    $peer->setClientSocketAttacher(static function (): void {});
                }
                $originPrefix = $originReader->nodeSession()->session->receivedThrough();
                $originWireStart = count($origin->deliveredFrames('self'));
                self::assertSame($originPrefix, $originSession->session->admittedThrough());
                $peer->attachEventLoop($loop);
                $targetLink = array_find($peer->getClients(), static fn (PeerLink $link): bool => $link->remoteIdentity()?->nodeId === 'target');
                self::assertNotNull($targetLink);
                if ($entry === 'grace') {
                    $placement->noteNodeOffline('target', 0.0);
                    $mesh->capabilities = [];
                } else {
                    $version = ($topics->session('target')->placementTopic(PeerTopicName::HostedAgents)?->copyVersion() ?? 0) + 1;
                    if ($entry === 'report' || $entry === 'report-missing') {
                        $frames = [new PeerTopicSnapshotDTO(
                            PeerTopicName::HostedAgents, $version, new HostedAgentsPicture($entry === 'report-missing' ? [] : $entries, null),
                        )];
                    } else {
                        $frames = [];
                        foreach ($entries as $hosted) {
                            $frames[] = new PeerTopicChangeDTO(PeerTopicName::HostedAgents, $version++, new HostedAgentsChange($hosted));
                        }
                    }
                    $network->within('target', static function () use ($network, $frames): void {
                        $sender = $network->server('target');
                        foreach ($frames as $frame) {
                            self::assertTrue($sender->sendToNode('self', $frame));
                        }
                        foreach ($sender->getClients() as $client) {
                            $client->write();
                        }
                    });
                    if ($admission !== null) {
                        $sendRestart('numbered');
                    }
                    $read = $loop->createReadyWork(function () use (
                        $master, $peer, $targetLink, $entry, $scenario, $admission, $readRuns, $registration, &$arms, &$reportRead,
                    ): void {
                        if ($admission !== null) {
                            self::assertSame([], $arms);
                            $runs = $readRuns->getValue($this->restarts);
                            self::assertSame(['first', 'joined'], array_keys($runs['policy']->waiters));
                            self::assertSame(['second'], array_keys($runs['indexed-policy:batch']->waiters));
                        }
                        $master->readPeer($peer, $targetLink);
                        if ($entry === 'report' || $entry === 'report-missing') {
                            self::assertSame([], $arms, 'Reading the snapshot leaves deadline registration to placement duty');
                            self::assertSame(['first', 'joined'], array_keys($readRuns->getValue($this->restarts)['policy']->waiters));
                        }
                        if ($admission !== null) {
                            $runs = $readRuns->getValue($this->restarts);
                            self::assertArrayNotHasKey('policy', $runs);
                            self::assertArrayNotHasKey('indexed-policy:batch', $runs);
                            self::assertSame($admission === 'later' ? [false] : [false, false], $arms);
                            self::assertTrue(new ReflectionProperty(DaemonManager::class, 'agentRestartDeadlineDue')->getValue($master));
                            if ($admission !== 'open') {
                                self::assertNull($this->timer()->getDeadline());
                            }
                        }
                        $reportRead = true;
                        if ($scenario === 'rebind') {
                            $peer->setPlacementDuty(function (Closure $operation) use ($master, $peer, $registration, $readRuns, &$arms): void {
                                $this->restarts->runPeerPlacementDuty($operation);
                                $peer->setPlacementDuty($this->restarts->runPeerPlacementDuty(...));
                                self::assertSame([true], $arms);
                                $runs = $readRuns->getValue($this->restarts);
                                self::assertArrayNotHasKey('policy', $runs);
                                self::assertArrayNotHasKey('indexed-policy:batch', $runs);
                                $due = new ReflectionProperty(DaemonManager::class, 'agentRestartDeadlineDue');
                                self::assertTrue($due->getValue($master));
                                self::assertNull($this->timer()->getDeadline());
                                $due->setValue($master, false);
                                $this->restarts->attachEventLoop($registration, static function () use ($master, $due): void {
                                    $due->setValue($master, true);
                                });
                                self::assertTrue($due->getValue($master), 'Rebinding restores the pending deadline cue');
                            });
                        }
                    });
                    $read->markReady();
                }

                new ReflectionProperty(EventLoopTimer::class, 'loop')->setValue($this->timer(), $registration);
                if ($scenario === 'direct') {
                    try {
                        $placement->tick($now);
                        self::fail('The direct caller must receive the first exception');
                    } catch (EventLoopException $failure) {
                        self::assertSame($registrationFailure, $failure->getPrevious());
                    }
                } else {
                    new ReflectionMethod(DaemonManager::class, 'runGuardedIteration')->invoke($master, $now);
                }

                if ($entry === 'grace') {
                    $unplaced = $placement->registry()->get('policy');
                    self::assertSame(PlacementState::Unplaced, $unplaced?->state);
                    self::assertSame($unplaced->reason, $placement->placementRefusals()[0]->reason);
                    $timers = new ReflectionProperty(ClusterPlacement::class, 'timers')->getValue($placement);
                    self::assertArrayHasKey('policy', $timers[PlacementDuty::Retry->value]);
                    if ($scenario === 'pair') {
                        self::assertSame(PlacementState::Unplaced, $placement->registry()->get('indexed-policy:batch')?->state);
                        self::assertArrayHasKey('indexed-policy:batch', $timers[PlacementDuty::Retry->value]);
                    }
                }
                $expectedRuns = match (true) {
                    $admission === 'open', $admission === 'refuse-join' => ['replica'],
                    $admission === 'refuse-earlier' => ['singleton'],
                    $admission === 'later' => ['replica', 'singleton'],
                    $scenario === 'registry' => ['indexed-policy:batch', 'replica'],
                    $scenario === 'empty' => [],
                    default => ['replica'],
                };
                self::assertSame($expectedRuns, array_column($this->restarts->restartingAgents(), 'id'));
                $replyIds = ['first', 'joined'];
                if (count($entries) === 2 && $scenario !== 'registry') {
                    $replyIds[] = 'second';
                }

                $departure = new ReflectionProperty(DaemonManager::class, 'departure')->getValue($master);
                if (($entry === 'grace' && $portFailure !== null) || ($admission === null && $armFailures === 2)) {
                    if ($scenario === 'direct') {
                        self::assertSame([], $master->failures);
                        self::assertSame([false], $arms);
                    } else {
                        self::assertSame(DaemonDeparture::Failed, $departure);
                        self::assertCount(1, $master->failures);
                        self::assertSame(MasterFailureUnit::LOOP_ITERATION, $master->failures[0]->unit);
                        if ($portFailure !== null) {
                            self::assertSame($portFailure, $master->failures[0]->failure);
                            self::assertSame([false], $arms);
                        } else {
                            self::assertSame($registrationFailure, $master->failures[0]->failure->getPrevious());
                            self::assertSame($entry === 'report' ? [true, true] : [false, false], $arms);
                            self::assertNull(new ReflectionProperty(AgentRestarts::class, 'deadlineTimer')->getValue($this->restarts));
                        }
                    }
                    foreach ($replyIds as $correlationId) {
                        $reply = $this->nextReply();
                        self::assertSame($correlationId, $reply->correlationId);
                        self::assertSame($entry === 'grace' ? CommandConstants::STATUS_ERROR : CommandConstants::STATUS_OK, $reply->status);
                    }
                    self::assertNull(Hilos::$sr->getNextQueuedSignal());
                    self::assertSame($originPrefix, $originSession->session->admittedThrough());
                    return;
                }
                self::assertNotSame(DaemonDeparture::Failed, $departure);
                self::assertSame($scenario !== 'registry', $peer->hasActiveLinkToNode('target'));
                if ($scenario === 'registry') {
                    self::assertCount(1, $master->failures);
                    self::assertSame(MasterFailureUnit::CONNECTION, $master->failures[0]->unit);
                    self::assertSame($portFailure, $master->failures[0]->failure);
                } else {
                    self::assertSame([], $master->failures);
                }
                self::assertFalse(new ReflectionProperty(DaemonManager::class, 'agentRestartDeadlineDue')->getValue($master));
                if ($admission !== null) {
                    $runs = $readRuns->getValue($this->restarts);
                    self::assertSame($neighborRun, $runs['singleton'] ?? null);
                    $refused = $armFailures === 2;
                    self::assertSame($refused ? $handoffs : [...$handoffs, ['replica', false]], $this->worker->restarted);
                    self::assertSame(match ($admission) {
                        'later' => [false, true],
                        'refuse-earlier' => [false, false, true],
                        default => [false, false],
                    }, $arms);
                    if ($refused) {
                        self::assertSame($joinRun, $runs['replica'] ?? null);
                        self::assertSame([], $joinRun?->waiters ?? []);
                        self::assertSame([], $handoffDeadlines);
                    } else {
                        $admittedDeadline = $runs['replica']->waiters['numbered']->askedAt + CommandChannelWindows::AGENT_WAIT_SECONDS;
                        self::assertSame([$admission === 'later' ? null : $admittedDeadline], $handoffDeadlines);
                        $deadline ??= $admittedDeadline;
                    }
                }
                self::assertSame($deadline, $this->timer()->getDeadline());
                if ($admission === null) {
                    self::assertSame(match ($entry) {
                        'grace' => [false, false],
                        'change' => [false, true],
                        default => $scenario === 'empty' ? [true] : [true, true],
                    }, $arms);
                }
                if ($entry === 'report-missing') {
                    $replacement = $placement->registry()->get('policy');
                    self::assertSame(PlacementState::Placing, $replacement?->state);
                    self::assertTrue($order->precedes($replacement->placementId));
                }
                if ($scenario === 'ready') {
                    $replyIds[] = 'expired';
                }
                $lastReplyPosition = $originPrefix + count($replyIds);
                self::assertSame($lastReplyPosition, $originSession->session->admittedThrough());
                self::assertSame($originPrefix, $originReader->nodeSession()->session->receivedThrough());
                $this->drainRestartPeerOutput($loop, $originWriter, static function () use ($network, $originReader): void {
                    $network->within('origin', static fn () => PeerTestSession::readAvailable($originReader));
                });
                self::assertSame($originWriter, $originSession->writer());
                self::assertSame($lastReplyPosition, $originReader->nodeSession()->session->receivedThrough());
                $positions = [];
                $replies = [];
                foreach (array_slice($origin->deliveredFrames('self'), $originWireStart) as $line) {
                    $wire = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                    if (isset($wire[PeerSessionWire::FIELD_SEQUENCE]) || $wire[PeerDTO::TYPE] === PeerCommandReplyDTO::MESSAGE_TYPE) {
                        $reply = PeerDTO::fromWire($line);
                        self::assertInstanceOf(PeerCommandReplyDTO::class, $reply);
                        self::assertArrayHasKey(PeerSessionWire::FIELD_SEQUENCE, $wire);
                        $positions[] = $wire[PeerSessionWire::FIELD_SEQUENCE];
                        $replies[] = $reply->signal->data;
                    }
                }
                self::assertSame(range($originPrefix + 1, $lastReplyPosition), $positions);
                self::assertSame($replyIds, array_column($replies, 'correlationId'));
                foreach ($replies as $reply) {
                    if ($reply->correlationId === 'expired') {
                        self::assertSame(CommandConstants::STATUS_ERROR, $reply->status);
                        self::assertStringContainsString('is not up yet after 13s', $reply->payload[CommandConstants::FIELD_MESSAGE]);
                    } else {
                        self::assertSame(
                            in_array($entry, ['grace', 'report-missing'], true) ? CommandConstants::STATUS_ERROR : CommandConstants::STATUS_OK,
                            $reply->status,
                        );
                    }
                }
                if ($admission === null) {
                    return;
                }

                $sender = $network->server('target');
                $readTarget = static fn () => $network->within('target', $sender->onTick(...));
                $this->drainRestartPeerOutput($loop, $targetLink, $readTarget);
                $requestIds = [];
                $returned = [];
                foreach ($target->deliveredFrames('target') as $line) {
                    $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                    if ($data[PeerDTO::TYPE] === PeerAgentRestartDTO::MESSAGE_TYPE) {
                        $requestIds[] = PeerRequestWire::envelopeOf($data)->requestId;
                    }
                }
                foreach ($target->deliveredFrames('self') as $line) {
                    $outcome = PeerDTO::fromWire($line);
                    if ($outcome instanceof PeerRequestOutcomeDTO) {
                        $returned[] = [$outcome->requestId, $outcome->outcome, $outcome->reason];
                    }
                    self::assertNotInstanceOf(PeerCommandReplyDTO::class, $outcome);
                }
                self::assertCount(1, $requestIds);
                $expected = $armFailures === 2
                    ? new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed)
                    : new PeerRequestOutcome(DeliveryOutcome::Done);
                self::assertSame([[$requestIds[0], $expected->outcome, $expected->reason]], $returned);
                self::assertEquals([$expected], $outcomes);

                $correlation = 'numbered';
                if ($armFailures === 2) {
                    $correlation = $admission === 'refuse-join' ? 'numbered' : 'retry';
                    $sendRestart($correlation);
                    $master->readPeer($peer, $targetLink);
                    $this->drainRestartPeerOutput($loop, $targetLink, $readTarget);
                    self::assertEquals([$expected, new PeerRequestOutcome(DeliveryOutcome::Done)], $outcomes);
                    self::assertSame(
                        $admission === 'refuse-join' ? $handoffs : [...$handoffs, ['replica', false]],
                        $this->worker->restarted,
                    );
                    $runs = $readRuns->getValue($this->restarts);
                    self::assertSame($neighborRun, $runs['singleton'] ?? null);
                    if ($joinRun !== null) {
                        self::assertSame($joinRun, $runs['replica']);
                    }
                    self::assertSame([$correlation], array_keys($runs['replica']->waiters));
                    self::assertSame(
                        $runs['replica']->waiters[$correlation]->askedAt + CommandChannelWindows::AGENT_WAIT_SECONDS,
                        $this->timer()->getDeadline(),
                    );
                }
                $this->restarts->onAgentStarted('replica');
                $reply = $this->nextReply();
                self::assertSame($correlation, $reply->correlationId);
                self::assertSame(CommandConstants::STATUS_OK, $reply->status);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
            });
        } finally {
            $this->restarts->detachEventLoop();
            $network->server('self')->detachEventLoop();
            $network->close();
            $registration->close();
            $loop->close();
        }
    }

    public function testTheNextNumberedRequestCanTakeWorkTheFirstArmRefused(): void
    {
        $master = new AgentRestartsTestGuardedMaster();
        $master->registerServer($this->worker);
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        $arms = 0;
        $registration = TimerRegistrationFixture::loop(static function () use (&$arms): void {
            if (++$arms === 1) {
                throw new RuntimeException('First arm refused before the Worker received the restart');
            }
        });
        try {
            $network->addNode('self', router: Hilos::$sr);
            $network->addNode('origin');
            $network->link('self', 'origin');
            $network->run();
            $network->registerMaster('self', $master);
            $network->within('self', function () use ($master, $network, $loop, $registration): void {
                [$placement] = $this->installCluster(true, ['self' => [], 'origin' => []], $master);
                $receiver = $network->server('self');
                $sender = $network->server('origin');
                new ReflectionProperty(PeerServer::class, 'agentRestartDoor')->setValue($receiver, $master);
                new ReflectionProperty(PeerServer::class, 'placement')->setValue($receiver, $placement);
                new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($master, $loop);
                new ReflectionMethod(DaemonManager::class, 'attachCommandRequestEventLoop')->invoke($master);
                foreach (['replica', 'singleton'] as $id) {
                    $master->getAgentManagerDaemon()->started[$id] = true;
                    $this->worker->linked[$id] = true;
                }
                $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
                $this->restarts->executeHere($this->request('singleton', 'neighbor'), 'singleton', null, 'singleton', 'self', false, $now + 5.0);
                $neighbor = $this->timer()->getDeadline();
                new ReflectionProperty(EventLoopTimer::class, 'loop')->setValue($this->timer(), $registration);

                $outcomes = [];
                $send = static function (string $correlation) use ($network, $sender, $receiver, &$outcomes): void {
                    $network->within('origin', static function () use ($sender, $correlation, &$outcomes): void {
                        $sender->request('self', new PeerAgentRestartDTO($correlation, 'origin', 'replica', null, 'self', false),
                            static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                                $outcomes[] = $outcome;
                            });
                        $sender->onTick();
                    });
                    $receiver->onTick();
                    $network->within('origin', $sender->onTick(...));
                };
                $send('refused');
                self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed)], $outcomes);
                self::assertSame([['singleton', false]], $this->worker->restarted);
                self::assertSame(['singleton'], array_column($this->restarts->restartingAgents(), 'id'));
                new ReflectionMethod(DaemonManager::class, 'dispatchCommandRequestDeadlines')->invoke($master);
                self::assertSame($neighbor, $this->timer()->getDeadline());

                $send('accepted');
                self::assertEquals(new PeerRequestOutcome(DeliveryOutcome::Done), $outcomes[1]);
                self::assertSame([['singleton', false], ['replica', false]], $this->worker->restarted);
                $this->restarts->onAgentStarted('replica');
                self::assertSame('accepted', $this->nextReply()->correlationId);
                self::assertSame($neighbor, $this->timer()->getDeadline());
                $this->restarts->onAgentStarted('singleton');
                self::assertSame('neighbor', $this->nextReply()->correlationId);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
            });
        } finally {
            $this->restarts->detachEventLoop();
            $network->close();
            $registration->close();
            $loop->close();
        }
    }

    public function testAnUnarmedJoinLeavesTheExistingRunAndItsReadyCallerWithTheirOwner(): void
    {
        $loop = new EventLoop();
        $raised = new RuntimeException('Join deadline registration failed');
        $registration = TimerRegistrationFixture::loop(static fn () => throw $raised);
        $wakes = 0;
        try {
            $this->restarts->attachEventLoop($loop, static function () use (&$wakes): void { ++$wakes; });
            foreach (['replica', 'singleton'] as $id) {
                $this->agents->started[$id] = true;
                $this->worker->linked[$id] = true;
            }
            $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
            $this->restarts->request($this->request('singleton', 'neighbor'), $now + 3.0);
            $this->restarts->request($this->request('replica', 'first'), $now - CommandChannelWindows::AGENT_WAIT_SECONDS);
            $timer = $this->timer();
            $timerLoop = new ReflectionProperty(EventLoopTimer::class, 'loop');
            $timerLoop->setValue($timer, $registration);
            $this->restarts->request($this->request('replica', 'equal'), $now - CommandChannelWindows::AGENT_WAIT_SECONDS);
            $this->restarts->request($this->request('replica', 'first'), 0.0);
            $loop->getEventBase()->loop(EventBase::LOOP_NONBLOCK);
            self::assertNull($timer->getDeadline());
            try {
                $this->restarts->request($this->request('replica', 'refused'), $now);
                self::fail('The join must preserve its registration error');
            } catch (EventLoopException $failure) {
                self::assertSame($raised, $failure->getPrevious());
            }
            self::assertSame(1, $wakes);
            self::assertSame([['singleton', false], ['replica', false]], $this->worker->restarted);
            $timerLoop->setValue($timer, $loop);
            $this->restarts->tick($now);
            self::assertSame('first', $this->nextReply()->correlationId);
            self::assertSame('equal', $this->nextReply()->correlationId);
            self::assertSame($now + 3.0 + CommandChannelWindows::AGENT_WAIT_SECONDS, $timer->getDeadline());
            $this->restarts->onAgentStarted('replica');
            self::assertSame(['singleton'], array_column($this->restarts->restartingAgents(), 'id'));
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            $this->restarts->detachEventLoop();
            $registration->close();
            $loop->close();
        }
    }

    public function testLeadershipLossFinishesItsCohortBeforeRecoveringTheIndependentDeadline(): void
    {
        $loop = new EventLoop();
        $arms = 0;
        $registration = TimerRegistrationFixture::loop(static function () use (&$arms): void {
            if (++$arms === 1) {
                throw new RuntimeException('Independent deadline registration failed');
            }
        });
        $wakes = 0;
        try {
            $this->restarts->attachEventLoop($loop, static function () use (&$wakes): void {
                ++$wakes;
            });
            $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
            foreach (['replica', 'singleton', 'indexed:7'] as $offset => $id) {
                [$type, $index] = array_pad(explode(':', $id), 2, null);
                $this->agents->started[$id] = true;
                $this->worker->linked[$id] = true;
                $this->restarts->executeHere($this->request($id, $id), $type, $index, $id, 'standalone', $index === null, $now + $offset);
            }
            new ReflectionProperty(EventLoopTimer::class, 'loop')->setValue($this->timer(), $registration);
            $this->restarts->onLostLeadership();
            self::assertSame('Leadership changed during the restart of replica', $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE]);
            self::assertSame('Leadership changed during the restart of singleton', $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE]);
            self::assertSame(['indexed:7'], array_column($this->restarts->restartingAgents(), 'id'));
            self::assertSame(1, $wakes);
            $this->restarts->tick($now);
            self::assertSame($now + 2.0 + CommandChannelWindows::AGENT_WAIT_SECONDS, $this->timer()->getDeadline());
            self::assertSame(2, $arms);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            $this->restarts->detachEventLoop();
            $registration->close();
            $loop->close();
        }
    }

    public function testPolicyJoinExpiresOnlyItsFirstCallerAndLeadershipLossKeepsLocalWork(): void
    {
        [$placement] = $this->installCluster(true, ['self' => [], 'remote' => [], 'target' => ['slots=10']]);
        $placement->registry()->put(new PlacementRecord('policy', null, 'remote', PlacementState::Started));
        $loop = new EventLoop();
        try {
            $this->restarts->attachEventLoop($loop, static function (): void {});
            $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
            $this->restarts->request($this->request('policy', 'first'), $now);
            $this->restarts->request($this->request('policy', 'second'), $now + 2);
            self::assertSame($now + 13.0, $this->timer()->getDeadline());
            self::assertSame(1, $this->restarts->revision());
            $this->restarts->tick($now + 13.0);
            self::assertSame('first', $this->nextReply()->correlationId);
            self::assertSame($now + 15.0, $this->timer()->getDeadline());
            self::assertCount(1, $this->restarts->restartingAgents());
            $this->agents->started['replica'] = true;
            $this->worker->linked['replica'] = true;
            $this->restarts->request($this->request('replica', 'local'), $now + 4);
            $this->restarts->onLostLeadership();
            self::assertSame('second', $this->nextReply()->correlationId);
            self::assertSame($now + 17.0, $this->timer()->getDeadline());
            self::assertSame(['replica'], array_column($this->restarts->restartingAgents(), 'id'));
            $this->restarts->onAgentsLost(['replica']);
            self::assertSame('local', $this->nextReply()->correlationId);
            self::assertNull($this->timer()->getDeadline());
        } finally {
            $this->restarts->detachEventLoop();
            $loop->close();
        }
    }

    public function testDepartingHostCannotConsumeARunReplacedDuringAnEarlierReply(): void
    {
        $loop = new EventLoop();
        $replies = [];
        $router = $this->createMock(SignalRouter::class);
        Hilos::$sr = $router;
        $router->method('queueSignal')->willReturnCallback(function ($source, $type, $name, CommandReplyDTO $reply) use (&$replies): void {
            $replies[] = $reply->correlationId;
            if ($reply->correlationId === 'old-a') {
                $this->restarts->onAgentStarted('singleton');
                $this->restarts->executeHere(
                    $this->request('singleton', 'new-b'), 'singleton', null, 'singleton', 'kept-host', false,
                    hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND,
                );
            }
        });
        try {
            $this->restarts->attachEventLoop($loop, static function (): void {});
            foreach (['replica' => 'old-a', 'singleton' => 'old-b'] as $id => $correlation) {
                $this->agents->started[$id] = true;
                $this->worker->linked[$id] = true;
                $this->restarts->executeHere(
                    $this->request($id, $correlation), $id, null, $id, 'departed-host', false, 0.0,
                );
            }
            $this->restarts->onNodeLeft('departed-host');
            self::assertSame(['old-a', 'old-b'], $replies);
            self::assertSame(['singleton'], array_column($this->restarts->restartingAgents(), 'id'));
            self::assertSame('kept-host', $this->restarts->restartingAgents()[0]->nodeId);
            self::assertSame(5, $this->restarts->revision());
            self::assertNotNull($this->timer()->getDeadline());
            $this->restarts->onAgentStarted('singleton');
            self::assertSame(['old-a', 'old-b', 'new-b'], $replies);
            self::assertSame(6, $this->restarts->revision());
            self::assertNull($this->timer()->getDeadline());
        } finally {
            $this->restarts->detachEventLoop();
            $loop->close();
        }
    }

    /**
     * @param bool $originalRun Whether a restart was open when the worker died
     * @param bool $replacement Whether a live replacement starts and accepts another restart before the old effect
     */
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    #[TestWith([true, false])]
    public function testDeferredWorkerLossAnswersOnlyTheRestartPresentAtReceipt(bool $originalRun, bool $replacement): void
    {
        $replies = [];
        $manager = new class extends DaemonManager {
            /** @return SignalRouter Ordinary router for the retained effect driver */
            protected function createSignalRouter(): SignalRouter
            {
                return new SignalRouter();
            }

            /** @return AgentManagerDaemon Roster replaced with the restart owner's roster below */
            protected function createAgentManagerDaemon(): AgentManagerDaemon
            {
                return new AgentRestartsTestAgents();
            }
        };
        $this->agents = $manager->getAgentManagerDaemon();
        $this->restarts = new ReflectionProperty(DaemonManager::class, 'agentRestarts')->getValue($manager);
        $manager->registerServer($this->worker);
        Hilos::$sr = $this->createMock(SignalRouter::class);
        Hilos::$sr->method('queueSignal')->willReturnCallback(
            static function ($source, $type, $name, CommandReplyDTO $reply) use (&$replies): void {
                $replies[] = $reply;
            },
        );
        $this->agents->started['replica'] = true;
        $this->worker->linked['replica'] = true;
        if ($originalRun) {
            $this->restarts->request($this->request('replica', 'old'));
        }
        $headSteps = 0;
        SignalDispatcherFixture::queue($manager,
            static function () use (&$headSteps): Generator {
                yield;
                for ($step = 0; $step < 512; $step++) {
                    $headSteps++;
                    yield;
                }
            });
        unset($this->agents->started['replica'], $this->worker->linked['replica']);
        $manager->reportAgentsLostWithWorker(1, false, ['replica']);
        self::assertLessThan(512, $headSteps, 'The original finite head still holds the loss effect back');
        if ($replacement) {
            $this->agents->started['replica'] = true;
            $this->worker->linked['replica'] = true;
            $this->worker->workerIndex = 2;
            $manager->onAgentStarted('replica');
            self::assertSame(2, $this->worker->placedWorkerId('replica', null), 'The new restart addresses the live replacement worker');
            $this->restarts->request($this->request('replica', 'new'));
        }
        for ($portion = 0; $portion < 32; $portion++) {
            new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($manager);
        }
        self::assertSame(512, $headSteps);
        if ($replacement) {
            self::assertSame($originalRun ? ['old'] : [], array_column($replies, 'correlationId'));
            self::assertSame(['replica'], array_column($this->restarts->restartingAgents(), 'id'));
            $manager->onAgentStarted('replica');
            self::assertSame($originalRun ? ['old', 'new'] : ['new'], array_column($replies, 'correlationId'));
            self::assertSame(CommandConstants::STATUS_OK, $replies[array_key_last($replies)]->status);
        } else {
            self::assertSame(['old'], array_column($replies, 'correlationId'));
            self::assertSame(CommandConstants::STATUS_ERROR, $replies[0]->status);
            self::assertSame('Agent replica did not start again: its worker was lost', $replies[0]->payload['message']);
        }
        self::assertSame([], $this->restarts->restartingAgents());
    }

    /**
     * @param EventLoop $loop Native loop supplying successive write allowances
     * @param PeerLink $writer Reply route selected during the guarded iteration
     * @param Closure(): void $read Recipient's normal read and dispatch
     */
    private function drainRestartPeerOutput(EventLoop $loop, PeerLink $writer, Closure $read): void
    {
        for ($turn = 0; $turn < 64; ++$turn) {
            $loop->tick();
            $writer->write();
            $read();
            if (!$writer->hasPendingWrite()) {
                return;
            }
        }
        self::fail('The restart reply writer must finish its queued output');
    }

    /** @return EventLoopTimer This owner's current caller deadline handle */
    private function timer(): EventLoopTimer
    {
        return new ReflectionProperty(AgentRestarts::class, 'deadlineTimer')->getValue($this->restarts);
    }

    /** @param EventLoop $loop Nonblocking native and ready portions to drive */
    private function poll(EventLoop $loop): void
    {
        for ($pass = 0; $pass < 4; ++$pass) {
            $loop->tick();
        }
    }

    /**
     * @param bool $leader Whether this node holds leadership
     * @param array<string, list<string>> $capabilities Capabilities of online nodes
     * @param ?DaemonManager $manager Live daemon when the membership hooks are exercised
     * @param ?PlacementObserver $observer Observes placement degradation
     * @return array{ClusterPlacement, AgentRestartsTestMesh} Cluster placement and its peer port
     */
    private function installCluster(
        bool $leader, array $capabilities, ?DaemonManager $manager = null, ?PlacementObserver $observer = null,
    ): array {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=self');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');
        Hilos::$env = new EnvAccessor();
        $context = new ClusterContext();
        $context->registerLeadership(new AgentRestartsTestLeadership($leader, $leader ? 'self' : 'leader'));
        Hilos::$cluster = $context;
        foreach ($capabilities as $nodeId => $tags) {
            if ($nodeId !== 'self') {
                $context->registry()->recordPeer(NodeIdentity::of($nodeId, 'Node ' . $nodeId, NodeRole::Master, $tags), 100.0);
            }
        }
        $mesh = new AgentRestartsTestMesh($capabilities);
        $sink = new AgentRestartsTestRestartSink();
        $placement = new ClusterPlacement('self', $mesh, new AgentRestartsTestExecutor(), observer: $observer, restartSink: $manager ?? $sink);
        $context->registerPlacement($placement);
        if ($manager !== null) {
            $this->restarts = new ReflectionProperty(DaemonManager::class, 'agentRestarts')->getValue($manager);
            return [$placement, $mesh];
        }
        $this->restarts = new AgentRestarts(
            $this->agents,
            fn (): WorkerServer => $this->worker,
            new CommandReplyOrigins(),
            sendRestartFrame: function (string $nodeId, PeerAgentRestartDTO $frame, Closure $onOutcome): void {
                $this->forwarded[] = [$nodeId, $frame, $onOutcome];
            },
        );
        $sink->restarts = $this->restarts;

        return [$placement, $mesh];
    }

    /** @return ClusterPlacement Leader free to move an agent that its remote host reports as running */
    private function leaderOfARunningPolicyAgent(): ClusterPlacement
    {
        [$placement] = $this->installCluster(true, ['self' => [], 'remote' => ['slots=10']]);
        $topics = PlacementTopicsFixture::forPlacement($placement);
        $placement->onBecameLeader(1000.0, 1);
        $topics->hosted('remote', new HostedAgentsPicture([
            new PeerPlacedAgentEntry('policy', null, new PlacementId('self', 1, 1), PlacementState::Started, workerStarted: true),
        ], null));
        for ($pass = 0; $pass < 3; ++$pass) {
            $placement->tick(1000.1);
        }
        self::assertTrue($placement->moveVerdict('policy', null)->isAllowed());

        return $placement;
    }

    /**
     * @param string $id Agent id
     * @param string $correlationId Command id
     * @param ?string $nodeId Requested node
     * @param ?string $originNodeId Node holding the command connection
     * @return CommandRequestDTO Parsed request
     */
    private function request(string $id, string $correlationId = 'c1', ?string $nodeId = null, ?string $originNodeId = null): CommandRequestDTO
    {
        [$type, $index] = array_pad(explode(':', $id, 2), 2, null);
        return new CommandRequestDTO($correlationId, 'agent:restart', [
            CommandConstants::FIELD_AGENT_TYPE => $type,
            CommandConstants::FIELD_AGENT_INDEX => $index,
            CommandConstants::FIELD_NODE_ID => $nodeId,
        ], $originNodeId);
    }

    /** @return CommandReplyDTO Next queued command outcome */
    private function nextReply(): CommandReplyDTO
    {
        $reply = Hilos::$sr?->getNextQueuedSignal()?->data;
        self::assertInstanceOf(CommandReplyDTO::class, $reply);
        return $reply;
    }
}

/** Synthetic roster, enough to distinguish running and pending agents. */
final class AgentRestartsTestAgents extends AgentManagerDaemon
{
    /** @var array<string, bool> */
    public array $started = [];

    /** @param string $agentId Agent id */
    public function hasAgent(string $agentId): bool
    {
        return array_key_exists($agentId, $this->started);
    }

    /** @param string $agentId Agent id */
    public function isAgentStarted(string $agentId): bool
    {
        return $this->started[$agentId] ?? false;
    }

    /**
     * @param string $agentType Unused agent type
     * @param ?string $agentIndex Unused index
     * @return AgentDaemonInterface Never returned
     */
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        throw new LogicException('No agent is created by this test');
    }
}

/** Captures the worker request without running a worker process. */
final class AgentRestartsTestWorker extends WorkerServer
{
    public int $workerIndex = 1;

    /** @var array<string, true> */
    public array $linked = [];

    /** @var list<array{0: string, 1: bool}> */
    public array $restarted = [];

    public ?Throwable $failure = null;

    public ?Closure $afterRestart = null;

    public function __construct()
    {
    }

    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @return ?int One linked worker, or null
     */
    public function placedWorkerId(string $agentType, ?string $agentIndex): ?int
    {
        $id = $agentIndex === null ? $agentType : $agentType . ':' . $agentIndex;
        return isset($this->linked[$id]) ? $this->workerIndex : null;
    }

    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param bool $placedByLeader Placement sanction
     * @param ?AgentStartSink $immediateStartSink Synchronous notification port for this call
     */
    public function restartAgentHere(string $agentType, ?string $agentIndex, bool $placedByLeader, ?AgentStartSink $immediateStartSink = null): void
    {
        ($this->afterRestart)?->__invoke();
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $id = $agentIndex === null ? $agentType : $agentType . ':' . $agentIndex;
        $this->restarted[] = [$id, $placedByLeader];
    }

    protected function onStart(): void
    {
    }
}

final class AgentRestartsTestGuardedMaster extends DaemonManager
{
    /** @var list<ContainedFailure> */
    public array $failures = [];

    protected function onContainedFailure(ContainedFailure $failure): void
    {
        $this->failures[] = $failure;
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new AgentRestartsTestAgents();
    }

    protected function startServers(): void
    {
        // The scripted network supplies its linked sockets before the guarded iteration.
    }

    public function readPeer(PeerServer $server, PeerLink $link): void
    {
        $this->onClientRead($server, $link);
    }
}

/** Mounted freeze row for the pre-stop guard. */
final class AgentRestartsFreezeRt extends RtContext
{
    public object $hilosProtectedModeRuntime;

    public function __construct()
    {
        $this->hilosProtectedModeRuntime = (object)['phase' => ProtectedModeRuntime::PHASE_INACTIVE];
    }

    public function configure(): void
    {
    }
}

/** Leadership verdict for a master receiving a restart request. */
final class AgentRestartsTestLeadership implements Leadership
{
    public function __construct(private readonly bool $leader, private readonly string $leaderId)
    {
    }

    public function amLeader(): bool
    {
        return $this->leader;
    }

    public function leaderId(): ?string
    {
        return $this->leaderId;
    }

    public function leaderWebSocketOpen(): bool
    {
        return true;
    }

    public function hasQuorum(): bool
    {
        return true;
    }
}

/** Placement peer facts kept separate from restart forwarding. */
final class AgentRestartsTestMesh implements PlacementMesh
{
    use PlacementRequestFixture;

    /** @var list<array{string, PeerDTO}> */
    public array $sent = [];

    /** @var array<string, NodePlacementReading> Placement mode read of a node, by node id; a node not named here is open */
    public array $placementReadings = [];

    /** @param array<string, list<string>> $capabilities Capabilities by online node */
    public function __construct(public array $capabilities)
    {
    }

    public function sendToNode(string $nodeId, PeerDTO $frame): bool
    {
        $this->sent[] = [$nodeId, $frame];
        return true;
    }

    public function broadcastToNodes(PeerDTO $frame): void
    {
    }

    public function nodeCapabilities(string $nodeId): ?array
    {
        return $this->capabilities[$nodeId] ?? null;
    }

    public function nodePlacementReading(string $nodeId): NodePlacementReading
    {
        return $this->placementReadings[$nodeId] ?? NodePlacementReading::Open;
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

/** Policy cost and worker lookup for restart placement. */
final class AgentRestartsTestExecutor implements PlacementExecutor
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

/** Returns the placement completion to the master waiting for the command. */
final class AgentRestartsTestRestartSink implements PlacementRestartSink
{
    public ?AgentRestarts $restarts = null;

    public function onRestartPlaced(string $agentType, ?string $agentIndex, string $nodeId): void
    {
        $this->restarts?->onRestartPlaced($agentType, $agentIndex, $nodeId);
    }

    public function onRestartNotPlaced(string $agentType, ?string $agentIndex, string $reason): void
    {
        $this->restarts?->onRestartNotPlaced($agentType, $agentIndex, $reason);
    }
}

/** Registry with each local lifecycle shape the restart command accepts. */
abstract class AgentRestartsTestHilos extends Hilos
{
    public const array AGENTS = [
        'replica' => [AgentRegistryKey::SCOPE => AgentScope::NODE],
        'singleton' => [],
        'policy' => [AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY],
        'pinned' => [AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY, AgentRegistryKey::PINNED => true],
        'indexed-policy' => [AgentRegistryKey::INDEXED => true, AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY],
        'indexed' => [AgentRegistryKey::INDEXED => true],
        'lazy' => [AgentRegistryKey::INDEXED => true, AgentRegistryKey::IDLE_TIMEOUT => 240],
        'monopoly' => [],
    ];
}
