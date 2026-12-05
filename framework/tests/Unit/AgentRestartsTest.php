<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Tests\Unit\Cluster\Peer\PeerWaiterScenario;
use Hilos\Tests\Unit\Fixtures\PageAgentRestartTestManager;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementMesh;
use Hilos\Tests\Unit\Cluster\Placement\PlacementQueryFixture;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementReportDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementRestartSink;
use Hilos\Cluster\Placement\PlacementState;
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
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Command\CommandReplyOrigins;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Server\WorkerServer;
use Closure;
use EventBase;
use Generator;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use LogicException;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Hilos\Tests\Unit\Fixtures\LogsRuntimeFixture;
use ReflectionClass;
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
    /** @var list<array{string, PeerAgentRestartDTO}> */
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
        self::assertNull(Hilos::$sr?->getNextQueuedSignal());
        self::assertSame([], $this->worker->restarted);
    }

    public function testKnownRemoteNodesWithRefusingLinksGiveDestinationSpecificErrors(): void
    {
        $this->installCluster(false, ['self' => ['slots=10'], 'remote' => ['slots=10'], 'leader' => ['slots=10']]);
        $peer = new ReflectionClass(PeerServer::class)->newInstanceWithoutConstructor();
        $this->restarts = new AgentRestarts(
            $this->agents,
            fn (): WorkerServer => $this->worker,
            new CommandReplyOrigins(),
            static fn (): PeerServer => $peer,
        );

        $this->restarts->request($this->request('replica', 'replica-request', 'remote'));
        self::assertSame('Node remote is silent', $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE]);
        $this->restarts->request($this->request('singleton', 'leader-request'));
        self::assertSame('The leader leader is unreachable', $this->nextReply()->payload[CommandConstants::FIELD_MESSAGE]);
        self::assertFalse($peer->sendToNode('leader', new PeerAgentRestartDTO('probe', 'self', 'singleton', null, null, false)));
        self::assertSame([], $this->worker->restarted);
    }

    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function testUnwrittenRestartUsesTheOriginalCallerAndLeaderAtSessionEnd(bool $wasLeader, bool $overflow): void
    {
        $this->mountLogsRuntime();
        try {
            $this->publishLogNode('b', 'East');
            $runtime = $this->createStub(RtContext::class);
            $runtime->method('__get')->willReturnMap([[HilosClusterNode::RT_COLLECTION, Hilos::$rt->hilosClusterNodes]]);
            Hilos::$rt = $runtime;
            $manager = new PageAgentRestartTestManager();
            PeerWaiterScenario::run($manager, function (PeerWaiterScenario $peer) use ($manager, $wasLeader, $overflow): void {
                $origins = new ReflectionProperty(DaemonManager::class, 'commandReplyOrigins')->getValue($manager);
                Hilos::$cluster->registerLeadership(new AgentRestartsTestLeadership(false, $overflow && $wasLeader ? 'b' : 'c'));
                if ($overflow) {
                    $peer->fillWindows();
                } else {
                    $peer->cut();
                }
                $before = $peer->session->counters()->sent;
                self::assertTrue($peer->server->sendToNode('b', new PeerAgentRestartDTO('restart', 'console', 'reader', null, 'host', false)));
                self::assertSame($before + 1, $peer->session->counters()->sent);
                if (!$overflow) {
                    Hilos::$cluster->registerLeadership(new AgentRestartsTestLeadership(false, $wasLeader ? 'b' : 'c'));
                }
                $peer->end($overflow);
                Hilos::$cluster->registerLeadership(new AgentRestartsTestLeadership(false, $wasLeader ? 'c' : 'b'));
                self::assertNull($origins->take('restart', microtime(true)));
                $peer->network->run();
                $message = $wasLeader ? 'The leader East (b) is unreachable' : 'Node East (b) is silent';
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

    public function testWrittenRestartDoesNotQueueARefusalOrRegisterAReturnPath(): void
    {
        $manager = new PageAgentRestartTestManager();
        PeerWaiterScenario::run($manager, static function (PeerWaiterScenario $peer) use ($manager): void {
            self::assertTrue($peer->server->sendToNode('b', new PeerAgentRestartDTO('written', 'console', 'reader', null, null, false)));
            self::assertSame($peer->session->counters()->sent, $peer->session->writtenThrough());
            $peer->end();
            $peer->network->run();
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            $origins = new ReflectionProperty(DaemonManager::class, 'commandReplyOrigins')->getValue($manager);
            self::assertNull($origins->take('written', microtime(true)));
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

    public function testLeaderMovesPolicyOnlyAfterOldHostReportsStopped(): void
    {
        [$placement, $mesh] = $this->installCluster(true, ['self' => [], 'remote' => [], 'target' => ['slots=10']]);
        $placement->onBecameLeader(1000.0);
        FakePlacementMesh::reply($placement, 'remote', new PeerPlacementReportDTO([]));
        FakePlacementMesh::reply($placement, 'target', new PeerPlacementReportDTO([]));
        $placement->tick(1000.0);
        $order = new PlacementId('self', 0, 1);
        $placement->registry()->put(new PlacementRecord('policy', null, 'remote', PlacementState::Started, placementId: $order));

        $this->restarts->request($this->request('policy'));
        self::assertSame('remote', $mesh->sent[0][0]);
        self::assertInstanceOf(PeerStopAgentDTO::class, $mesh->sent[0][1]);
        self::assertSame('remote', $placement->registry()->get('policy')?->nodeId);
        self::assertSame(['policy'], array_column($this->restarts->restartingAgents(), 'id'));
        self::assertNull(Hilos::$sr?->getNextQueuedSignal());

        $placement->onAgentStatus('remote', $mesh->sent[0][1]->stoppedStatus());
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
     * @return array{ClusterPlacement, AgentRestartsTestMesh} Cluster placement and its peer port
     */
    private function installCluster(bool $leader, array $capabilities): array
    {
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
        $placement = new ClusterPlacement('self', $mesh, new AgentRestartsTestExecutor(), restartSink: $sink);
        $context->registerPlacement($placement);
        $this->restarts = new AgentRestarts(
            $this->agents,
            fn (): WorkerServer => $this->worker,
            new CommandReplyOrigins(),
            sendRestartFrame: function (string $nodeId, PeerAgentRestartDTO $frame): bool {
                $this->forwarded[] = [$nodeId, $frame];
                return true;
            },
        );
        $sink->restarts = $this->restarts;

        return [$placement, $mesh];
    }

    /**
     * @param string $id Agent id
     * @param string $correlationId Command id
     * @param ?string $nodeId Requested node
     * @return CommandRequestDTO Parsed request
     */
    private function request(string $id, string $correlationId = 'c1', ?string $nodeId = null): CommandRequestDTO
    {
        [$type, $index] = array_pad(explode(':', $id, 2), 2, null);
        return new CommandRequestDTO($correlationId, 'agent:restart', [
            CommandConstants::FIELD_AGENT_TYPE => $type,
            CommandConstants::FIELD_AGENT_INDEX => $index,
            CommandConstants::FIELD_NODE_ID => $nodeId,
        ]);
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
    use PlacementQueryFixture;

    /** @var list<array{string, PeerDTO}> */
    public array $sent = [];

    /** @param array<string, list<string>> $capabilities Capabilities by online node */
    public function __construct(private readonly array $capabilities)
    {
    }

    public function request(string $nodeId, PeerDTO $frame, Closure $onOutcome): void
    {
        $this->sendToNode($nodeId, $frame);
    }

    public function sendToNode(string $nodeId, PeerDTO $frame): bool
    {
        $this->sent[] = [$nodeId, $frame];
        $this->captureFixtureQuery($frame, $nodeId);
        return true;
    }

    public function broadcastToNodes(PeerDTO $frame): void
    {
        $this->captureFixtureQuery($frame);
    }

    public function nodeCapabilities(string $nodeId): ?array
    {
        return $this->capabilities[$nodeId] ?? null;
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
        'indexed' => [AgentRegistryKey::INDEXED => true],
        'lazy' => [AgentRegistryKey::INDEXED => true, AgentRegistryKey::IDLE_TIMEOUT => 240],
        'monopoly' => [],
    ];
}
