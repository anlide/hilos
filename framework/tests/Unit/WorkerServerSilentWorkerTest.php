<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Tests\Unit\Cluster\Placement\PlacementTopicsFixture;
use Closure;
use Hilos\API\Router\HttpRouter;
use Hilos\Socket\Client\CommandClient;
use Hilos\Socket\Client\HttpClient;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Server\HttpServer;
use Hilos\Socket\Server\CommandServer;
use ErrorException;
use Event;
use EventBase;
use Generator;
use Hilos\Cluster\AgentSignalMesh;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Placement\AgentLocationKind;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecovery;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\StandaloneLeadership;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use Hilos\Core\Agent\Exception\NoSuitableWorkerException;
use Hilos\Core\Daemon\AgentDeliveryOutcome;
use Hilos\Core\Daemon\AgentLossSink;
use Hilos\Core\Daemon\AgentSignalHolds;
use Hilos\Core\Daemon\ClientSocketDetacher;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\DaemonDeparture;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\DirectSignalDecision;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Daemon\ParkedAgentSignal;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Daemon\SignalDispatchPhase;
use Hilos\Core\Daemon\SignalDispatcher;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\Process\FailedToReadStdOutException;
use Hilos\Core\Process;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentAddressedDestination;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\LocalAgentSignalSend;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\UnconfirmedSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Database\ReHydrateRound;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\Exception\EnvException;
use Hilos\Files\Upload\UploadMemoryDeliverySink;
use Hilos\Hilos;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\Client\WorkerAgentDeliveries;
use Hilos\Socket\Client\WorkerAgentDelivery;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Server\AbstractServer;
use Hilos\Socket\Server\WorkerAgentAdmissions;
use Hilos\Socket\Server\WorkerAgentRecovery;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Socket\WebSocket\Delivery\DeliveryCleanup;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\AgentStopDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\DTO\SystemSignalDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartFailedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStoppedDTO;
use Hilos\Socket\Worker\DTO\WorkerLongOperationDTO;
use Hilos\Socket\Worker\DTO\WorkerPongDTO;
use Hilos\Socket\Worker\DTO\WorkerRegisterDTO;
use Hilos\Socket\Worker\DTO\WorkerRegisteredDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSourceRegisteredDTO;
use Hilos\Socket\Worker\DTO\WorkerSourceInterestDTO;
use Hilos\Socket\Worker\DTO\WorkerUploadSettingsDTO;
use Hilos\Socket\Worker\DTO\WorkerDbReHydratedDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Socket\Worker\WorkerBusy;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Utils\Logger;
use Hilos\Utils\LogLevel;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementMesh;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerNetwork;
use Hilos\Tests\Unit\Cluster\Peer\PeerWaiterScenario;
use Hilos\Tests\Unit\Cluster\Peer\MembershipLeadershipFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Socket;
use Throwable;
use WeakReference;
use Hilos\Tests\Unit\Cluster\Placement\PlaceRequestFixture;

final class WorkerServerSilentWorkerTest extends TestCase
{
    use MembershipLeadershipFixture;

    private ?ClusterContext $previousCluster;
    private string $previousApp;
    private ?EnvAccessor $previousEnv;
    private ?SignalRouter $previousRouter;
    private SilentWorkerServer $server;
    private SilentWorkerRoster $roster;
    private SilentWorkerClient $client;
    private Socket $peer;
    private EventLoop $loop;
    private SilentWorkerProcess $process;
    private ?SilentWorkerDeliveryMaster $master = null;

    protected function setUp(): void
    {
        $this->previousCluster = Hilos::$cluster;
        $this->previousApp = Hilos::appClass();
        $this->previousEnv = Hilos::$env;
        $this->previousRouter = Hilos::$sr;
        Hilos::$env = new class extends EnvAccessor {
            public function effectiveValueFor(string $key): mixed
            {
                return match ($key) {
                    EnvConstants::WORKER_MIN_REGULAR->name, EnvConstants::WORKER_MAX_REGULAR->name => 1,
                    EnvConstants::WORKER_MIN_MONOPOLISTIC->name => 0,
                    EnvConstants::DAEMON_LOG_FILE->name => sys_get_temp_dir() . '/daemon.log',
                    default => parent::effectiveValueFor($key),
                };
            }
        };
        Hilos::$sr = new SignalRouter();
        $this->roster = new SilentWorkerRoster();
        $this->server = new SilentWorkerServer('localhost', 0, 'worker.php', '.', $this->roster);
        $this->loop = new EventLoop();
        $this->server->attachEventLoop($this->loop);
        $this->pump();
        $this->process = $this->server->children[0];
        [$this->client, $this->peer] = $this->registerWorker();
        $this->pump();
    }

    protected function tearDown(): void
    {
        if ($this->master !== null) {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
        }
        $this->server->detachEventLoop();
        $this->client->close();
        socket_close($this->peer);
        $this->loop->close();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
        Hilos::$cluster = $this->previousCluster;
        Hilos::$env = $this->previousEnv;
        Hilos::$sr = $this->previousRouter;
        parent::tearDown();
    }

    /**
     * @param bool $http Whether the server issued an HTTP correlation or a command attempt
     * @param bool $withServer Whether the replacement reader has an independent server of the same kind
     * @param bool $departed Whether the HTTP caller closes after its GET reaches the worker
     * @param bool $peer Whether the response returns from a peer node
     */
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    #[TestWith([true, false, true])]
    #[TestWith([true, true, true])]
    #[TestWith([true, false, true, true])]
    #[TestWith([true, true, false, true])]
    public function testOrdinaryWorkerReplyReachesTheSocketParkedBeforeReaderTakeover(bool $http, bool $withServer,
        bool $departed = false, bool $peer = false): void
    {
        $master = $this->deliveryMaster();
        $fifo = Hilos::$sr;
        $this->server->requestStart('hosted');
        $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $master->dispatch();
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        foreach ($pair as $socket) {
            socket_set_nonblock($socket);
        }
        if ($http) {
            $server = new HttpServer('localhost', 0);
            $caller = new HttpClient($pair[0], server: $server);
            $routes = new HttpRouter();
            $routes->addAgentRoute('GET', '/fixture', 'hosted');
            $caller->setRouter($routes);
            $line = "GET /fixture HTTP/1.1\r\nHost: localhost\r\n\r\n";
        } else {
            $server = new CommandServer('localhost', 0);
            $caller = new CommandClient($pair[0], $server);
            $line = new CommandRequestDTO('console', 'fixture:echo')->toJson() . "\n";
        }
        $master->registerServer($server);
        try {
            socket_write($pair[1], $line);
            $caller->read();
            $out = $this->readAgentMessages($master, 1);
            self::assertCount(1, $out);
            $message = $out[0]->signal;
            $request = $message->data;
            $reply = $http ? HttpReplyDTO::response($request, 200, [], 'worker response')
                : CommandReplyDTO::ok($request->correlationId, ['value' => 7]);
            $meta = $http ? [] : [SignalDTO::COMMAND_ATTEMPT_ID => $message->meta[SignalDTO::COMMAND_ATTEMPT_ID]];
            $roster = new SilentWorkerRoster();
            $workers = new SilentWorkerServer('localhost', 0, 'worker.php', '.', $roster);
            $replacement = new SilentWorkerDeliveryMaster($roster, null, $workers, $fifo);
            if ($withServer) {
                $replacement->registerServer($http ? new HttpServer('localhost', 0) : new CommandServer('localhost', 0));
            }
            $answer = new WorkerAgentMessageDTO('hosted', new SignalDTO(new SignalSource(SignalSource::AGENT, 'hosted'),
                new SignalType($http ? SignalTypeConstants::HTTP_REPLY : SignalTypeConstants::COMMAND_REPLY),
                new SignalName($reply->correlationId), $reply, $meta));
            if ($departed) {
                $caller->close();
            }
            ob_start();
            try {
                if ($peer) {
                    PeerWaiterScenario::run($replacement, static function (PeerWaiterScenario $scenario) use ($answer, $replacement): void {
                        Hilos::$cluster->registerClientSignalSink($replacement);
                        $sent = $scenario->network->within('b', fn () => $scenario->network->server('b')->sendHttpReplyToNode('a', $answer->signal));
                        self::assertTrue($sent);
                        $scenario->network->run();
                    });
                } else {
                    if ($departed) {
                        $this->arrive($answer);
                    } else {
                        $this->arrive($answer, $answer);
                    }
                    $replacement->dispatch();
                }
            } finally {
                $log = ob_get_clean();
            }
            if ($http) {
                $warning = "HTTP: reply to #{$request->correlationId} arrived with nobody holding it";
                self::assertSame($departed || !$peer ? 1 : 0, substr_count($log, $warning));
            }
            if ($departed) {
                self::assertSame('', socket_read($pair[1], 8192));
                return;
            }
            $caller->write();
            $bytes = socket_read($pair[1], 8192);
            if ($http) {
                self::assertStringEndsWith("\r\n\r\nworker response", $bytes);
                self::assertSame(1, substr_count($bytes, 'HTTP/1.1'));
            } else {
                self::assertSame($reply->toJson() . "\n", $bytes);
            }
        } finally {
            $caller->close();
            socket_close($pair[1]);
        }
    }

    public function testTermAndLateKillRetireOnlyTheOriginalWorkerAfterItsRosterCloses(): void
    {
        $this->server->requestStart('hosted');
        $this->client->sendAgentStart('pending');
        $this->arrive(new WorkerLongOperationDTO('hosted', 'copy', 20));
        $this->tickAt(110);
        $this->tickAt(179);
        self::assertSame([], $this->process->signals);
        ob_start();
        try {
            $this->tickAt(180);
        } finally {
            $log = ob_get_clean();
        }
        self::assertMatchesRegularExpression('/Worker #1 \[type=regular\] silent for 60s past its allowance '
            . '\(declared: hosted — copy, until \d\d:\d\d:\d\d\); hosting: hosted; starts unanswered: hosted, pending; '
            . 'SIGTERM, SIGKILL in 5s/', $log);
        self::assertSame(['TERM'], $this->process->signals);
        $this->arrive(new WorkerLongOperationDTO('other', 'new', 300));
        self::assertSame('copy', $this->client->busy()->what);
        $this->tickAt(184.99);
        self::assertSame(['TERM'], $this->process->signals);
        $this->tickAt(195);
        self::assertTrue($this->client->shouldClose());
        self::assertSame(['TERM', 'KILL'], $this->process->signals);
        self::assertCount(1, $this->server->children);
        $this->server->dropClient($this->client);
        $this->pump();
        self::assertNull($this->client->busy());
        self::assertFalse($this->roster->hasAgent('hosted'));
        self::assertCount(2, $this->server->children);
        self::assertSame(1, $this->server->workerRestarts24h());
        $this->server->killSilentWorker($this->client);
        self::assertFalse($this->server->replaceSilentWorker($this->client));
        self::assertSame([], $this->server->children[1]->signals);
        self::assertGreaterThan(0, $this->process->retiredObservations);
    }

    public function testLastRegularWorkerReturnsTheMandatoryNodeStartToItsReplacement(): void
    {
        $previousApp = Hilos::appClass();
        $appClass = new ReflectionProperty(Hilos::class, 'appClass');
        $appClass->setValue(null, SilentWorkerTestHilos::class);
        try {
            $this->server->requestStart('node_replica');
            $this->tickAt(110);
            $this->tickAt(160);
            $this->tickAt(165);
            $this->server->dropClient($this->client);
            self::assertTrue($this->server->isAgentAwaitingWorker('node_replica'));
            $this->pump();
            self::assertCount(2, $this->server->children);
            [$replacement, $peer] = $this->registerWorker();
            try {
                $this->pump();
                $replacement->write();
                self::assertStringContainsString((new AgentStartDTO('node_replica', startSequence: 2))->toJson() . "\n", socket_read($peer, 8192));
                self::assertSame($replacement, $this->roster->getAgent('node_replica')?->getWorkerClient());
                self::assertSame(1, $this->server->workerRestarts24h());
            } finally {
                $replacement->close();
                socket_close($peer);
            }
        } finally {
            $appClass->setValue(null, $previousApp);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function databaseOrders(): iterable
    {
        yield 'database swap' => [WorkerConstants::MESSAGE_DB_REHYDRATE, false];
        yield 'peer session started' => [WorkerConstants::MESSAGE_DB_RE_READ, false];
        yield 'worker answered' => [WorkerConstants::MESSAGE_DB_RE_READ, true];
    }

    #[DataProvider('databaseOrders')]
    public function testIncidentNamesOnlyTheLastOrderSinceTheWorkersLastFrame(string $type, bool $answered): void
    {
        $this->client->noteOrderSent(WorkerConstants::MESSAGE_DB_REHYDRATE);
        $this->client->noteOrderSent($type);
        if ($answered) {
            $this->arrive(new WorkerPongDTO());
        }
        $this->tickAt(110);
        ob_start();
        try {
            $this->tickAt(160);
        } finally {
            $log = ob_get_clean();
        }
        $suffix = $answered ? '' : "; silent since the master's order {$type}";
        self::assertStringContainsString("(no declaration); hosting: none; starts unanswered: none{$suffix}; SIGTERM, SIGKILL in 5s", $log);
        self::assertSame(['TERM'], $this->process->signals);
    }

    /** @return iterable<string, array{float, string}> */
    public static function silenceMoments(): iterable
    {
        yield 'a hair past a whole second' => [160.000547215001, 'silent for 60s past its allowance'];
        yield 'a fraction of a second' => [160.36, 'silent for 60.4s past its allowance'];
    }

    #[DataProvider('silenceMoments')]
    public function testIncidentWritesTheSilenceToATenthOfASecond(float $now, string $silence): void
    {
        $this->tickAt(110);
        ob_start();
        try {
            $this->tickAt($now);
        } finally {
            $log = ob_get_clean();
        }
        self::assertStringContainsString($silence, $log);
        self::assertSame(['TERM'], $this->process->signals);
    }

    public function testBoundTimerObservesTheActualArmingEvenAfterNativeFiring(): void
    {
        $base = $this->startNativeClock();
        $this->client->attachEventLoop($this->loop, function (): void {
            $this->client->read();
            $this->client->onTick();
            $this->client->write();
        });
        $this->client->now = $base + 10;
        $this->pump();
        $wire = socket_read($this->peer, 8192);
        self::assertStringContainsString('{"type":"worker_ping"}', $wire);
        self::assertSame(1, substr_count($wire, 'worker_ping'));
        $this->client->now = $base + 66;
        $this->pump();
        self::assertSame([], $this->process->signals);
        self::assertSame($base + 126, $this->client->silenceWatch()->staleAt());
        $this->client->now = $base + 126;
        $this->pump();
        self::assertSame(['TERM'], $this->process->signals);
    }

    /** @return iterable<string, array{bool, bool, bool}> Order of reads, kind of the old child and upload activation */
    public static function lateRegistrations(): iterable
    {
        foreach ([false, true] as $replacementFirst) {
            foreach ([false, true] as $oldMonopolistic) {
                foreach ([false, true] as $uploads) {
                    $case = ($replacementFirst ? 'replacement first' : 'departed first')
                        . ($oldMonopolistic ? ', different kinds' : ', same kind') . ($uploads ? ', uploads' : ', no uploads');
                    yield $case => [$replacementFirst, $oldMonopolistic, $uploads];
                }
            }
        }
    }

    #[DataProvider('lateRegistrations')]
    public function testOnlyTheLaunchOccupyingTheSlotCanRegister(bool $replacementFirst, bool $oldMonopolistic, bool $uploads): void
    {
        $this->arrive(new WorkerLongOperationDTO('agent', 'copy', 300));
        $this->server->requestStart('waiting');
        $oldProcess = $this->server->launchChild($oldMonopolistic);
        [$old, $oldPeer] = $this->openWorker();
        [$replacement, $peer] = $this->openWorker();
        try {
            if ($uploads) {
                $sink = $this->createMock(UploadMemoryDeliverySink::class);
                $sink->expects(self::once())->method('onUploadSettings')->with(self::identicalTo($replacement), 256);
                $sink->expects(self::once())->method('discardUploadWorker')->with(self::identicalTo($replacement));
                $this->server->setUploadMemoryPoolSink($sink);
            }
            socket_write($oldPeer, $oldProcess->registration->toJson() . "\n"
                . (new WorkerLongOperationDTO('departed', 'stale work', 300))->toJson() . "\n"
                . (new WorkerUploadSettingsDTO(10))->toJson() . "\n");
            socket_shutdown($oldPeer, 1);
            // The pool must keep a second regular seat after this child leaves, whatever its kind.
            new ReflectionProperty(WorkerServer::class, 'minRegular')->setValue($this->server, 2);
            new ReflectionProperty(WorkerServer::class, 'maxRegular')->setValue($this->server, 2);
            $oldProcess->running = false;
            ($oldProcess->observeChild)();
            self::assertFalse($this->server->acceptsRegistration($oldProcess->registration));

            $this->pump();
            self::assertCount(3, $this->server->children);
            $newProcess = $this->server->children[2];
            self::assertSame($oldProcess->registration->workerIndex, $newProcess->registration->workerIndex);
            self::assertGreaterThan($oldProcess->registration->launch, $newProcess->registration->launch);
            socket_write($peer, $newProcess->registration->toJson() . "\n" . (new WorkerUploadSettingsDTO(256))->toJson() . "\n");
            if ($replacementFirst) {
                $replacement->read();
                $old->read();
            } else {
                $old->read();
                self::assertTrue($this->server->isAgentAwaitingWorker('waiting'));
                $replacement->read();
            }

            self::assertTrue($old->shouldClose());
            self::assertFalse($old->isRegistered());
            self::assertSame(0, $old->getWorkerIndex());
            self::assertFalse($old->hasPendingWrite());
            self::assertNull($old->busy());
            self::assertNull($old->silenceWatch()->pingAt());
            self::assertTrue($replacement->isRegistered());
            self::assertSame([spl_object_id($this->client) => 1, spl_object_id($replacement) => 2], $this->server->registrationSnapshot());
            $this->pump();
            $replacement->write();
            self::assertSame((new WorkerRegisteredDTO(2, false))->toJson() . "\n" . (new AgentStartDTO('waiting', startSequence: 1))->toJson() . "\n",
                socket_read($peer, 8192));
            $round = $this->roster->openReHydrateRound(null, null, null, [ReHydrateRound::workerParticipant(2)], 300);
            socket_write($peer, (new WorkerSourceInterestDTO([], ['records'], 1))->toJson() . "\n"
                . (new WorkerRtSourceRegisteredDTO('waiting', ['owned']))->toJson() . "\n");
            $replacement->read();

            $this->server->dropClient($old);
            self::assertSame($replacement, $this->roster->getAgent('waiting')?->getWorkerClient());
            self::assertTrue($this->roster->rtNodeSourceMap()->owns('owned'));
            self::assertTrue($this->roster->workerReaderMap()->holds(AgentManagerDaemon::workerHolderId(2), SourceChange::KIND_DB, 'records'));
            self::assertNull($this->roster->pollReHydrateVerdict(100));
            socket_write($peer, (new WorkerDbReHydratedDTO($round, true))->toJson() . "\n");
            $replacement->read();
            self::assertTrue($this->roster->pollReHydrateVerdict(100)->complete);
            self::assertSame(1, $this->server->workerRestarts24h());

            $replacement->now = 110;
            $replacement->onTick();
            $replacement->now = 160;
            $replacement->onTick();
            self::assertSame(['TERM'], $newProcess->signals);
            self::assertSame([], $oldProcess->signals);
            $newProcess->running = false;
            ($newProcess->observeChild)();
            socket_shutdown($peer, 1);
            $replacement->read();
            $this->server->dropClient($replacement);
            $this->pump();
            self::assertCount(4, $this->server->children);
            self::assertSame(2, $this->server->children[3]->registration->workerIndex);
            self::assertSame(2, $this->server->workerRestarts24h());
        } finally {
            $old->close();
            $replacement->close();
            socket_close($oldPeer);
            socket_close($peer);
        }
    }

    public function testAnOldLinkCannotCondemnTheNextOccupantOfItsIndex(): void
    {
        $this->tickAt(110);
        $oldWake = $this->process->observeChild;
        $participant = ReHydrateRound::workerParticipant(1);
        $this->roster->openReHydrateRound(null, null, null, [$participant], 300);
        socket_write($this->peer, (new WorkerAgentStoppedDTO('final-report'))->toJson() . "\n");
        $this->process->running = false;
        $oldWake();
        $this->pump();
        self::assertCount(1, $this->server->children);
        self::assertNull($this->roster->pollReHydrateVerdict(160));
        $this->tickAt(160);
        self::assertFalse($this->client->silenceWatch()->isStopping());
        socket_shutdown($this->peer, 1);
        $this->client->read();
        self::assertSame(['final-report'], $this->roster->stopped);
        self::assertTrue($this->client->shouldClose());
        $this->server->dropClient($this->client);
        self::assertTrue($this->roster->pollReHydrateVerdict(160)->complete);

        $this->pump();
        self::assertCount(2, $this->server->children);
        [$replacement, $peer] = $this->registerWorker();
        try {
            $this->server->requestStart('hosted');
            $this->roster->openReHydrateRound(null, null, null, [$participant], 300);
            $oldWake();
            $this->client->close();
            $this->server->killSilentWorker($this->client);
            self::assertFalse($this->server->replaceSilentWorker($this->client));
            self::assertSame([], $this->server->children[1]->signals);
            self::assertSame($replacement, $this->roster->getAgent('hosted')?->getWorkerClient());
            self::assertNull($this->roster->pollReHydrateVerdict(160));
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    public function testPipeFailureClosesTheRegisteredLinkBeforeReplacingItsProcess(): void
    {
        $this->server->requestStart('hosted');
        $this->process->failRead = true;
        ($this->process->observeChild)();
        self::assertNull($this->client->getSocket());
        self::assertFalse($this->roster->hasAgent('hosted'));
        $this->pump();
        self::assertCount(2, $this->server->children);
        self::assertSame(1, $this->server->workerRestarts24h());
        self::assertGreaterThan(0, $this->process->retiredObservations);
    }

    /** @return iterable<string, array{bool}> */
    public static function pipeEndings(): iterable
    {
        yield 'accepted EOF' => [true];
        yield 'peer remains open' => [false];
    }

    #[DataProvider('pipeEndings')]
    public function testPipeFailureFinishesOnlyTheAcceptedReportsBeforeReplacement(bool $eof): void
    {
        $this->server->requestStart('hosted');
        $participant = ReHydrateRound::workerParticipant(1);
        $this->roster->openReHydrateRound(null, null, null, [$participant], 300);
        $report = (new WorkerAgentStoppedDTO('report'))->toJson() . "\n";
        $last = (new WorkerAgentStoppedDTO('final-report'))->toJson() . "\n";
        socket_write($this->peer, str_repeat($report, 128) . $last);
        if ($eof) {
            socket_shutdown($this->peer, 1);
        }
        $this->client->read();
        self::assertCount(64, $this->roster->stopped);
        self::assertSame($eof, $this->client->unavailableForStart());

        $this->process->failRead = true;
        ($this->process->observeChild)();
        $this->server->requestStart('waiting');
        self::assertTrue($this->server->isAgentAwaitingWorker('waiting'));
        self::assertSame($this->client, $this->roster->getAgent('hosted')?->getWorkerClient());
        self::assertNull($this->roster->pollReHydrateVerdict(160));
        if (!$eof) {
            socket_write($this->peer, $report);
        }
        $this->client->read();
        self::assertCount(128, $this->roster->stopped);
        self::assertFalse($this->client->shouldClose());
        self::assertCount(1, $this->server->children);
        $this->client->read();
        self::assertSame([...array_fill(0, 128, 'report'), 'final-report'], $this->roster->stopped);
        self::assertTrue($this->client->shouldClose());
        $this->server->dropClient($this->client);
        self::assertTrue($this->roster->pollReHydrateVerdict(160)->complete);
        self::assertFalse($this->roster->hasAgent('hosted'));
        $this->pump();
        self::assertCount(2, $this->server->children);
        self::assertSame(1, $this->server->workerRestarts24h());
    }

    public function testFinalAgentReportsAreConsumedOnceBeforeEofWhileTheRtReaderIsBusy(): void
    {
        foreach ([11, 12, 13, 14] as $id) {
            $this->client->sendAgentDelivery($this->agentDelivery($id));
        }
        $this->client->write();
        $this->client->setRtSyncStreamWake(static function (): void {});
        $stream = new RtSyncStreamChannel(function (RtSyncStreamFrame $frame): void {
            $this->arrive(new WorkerRtSyncStreamDTO($frame));
        }, static function (): void {});
        $stream->send(new RtSyncCreatedSignalData('notes', 'one', ['text' => 'hello']));
        self::assertTrue($this->client->rtSyncStream()->isReading());

        $done = new WorkerAgentSignalOutcomeDTO(11, DeliveryOutcome::Done);
        $expired = new WorkerAgentSignalOutcomeDTO(12, DeliveryOutcome::Expired);
        $refused = new WorkerAgentSignalOutcomeDTO(
            13, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed,
        );
        $closed = new WorkerAgentSignalOutcomeDTO(14, DeliveryOutcome::Refused, DeliveryRefusalReason::PageConnectionClosed);
        socket_write($this->peer, str_repeat((new WorkerPongDTO())->toJson() . "\n", 64)
            . $done->toJson() . "\n" . $done->toJson() . "\n" . $expired->toJson() . "\n"
            . $refused->toJson() . "\n" . $closed->toJson() . "\n");
        socket_shutdown($this->peer, 1);
        $this->client->read();
        self::assertSame([], $this->server->outcomes);
        $this->client->read();
        self::assertTrue($this->client->shouldClose());
        $this->server->dropClient($this->client);
        self::assertSame([
            [11, 'note', 'hosted', 'done', null],
            [12, 'note', 'hosted', 'expired', null],
            [13, 'note', 'hosted', 'refused', 'handler_failed'],
            [14, 'note', 'hosted', 'refused', 'page_connection_closed'],
        ], $this->server->outcomes);
        self::assertSame([], $this->server->unwritten);
    }

    /** @param bool $buffered Whether the next frame arrived in the interrupted read portion */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testInterruptedReceiptReturnsOneOutcomeBeforeTheNextSendEntersIngress(bool $buffered): void
    {
        $this->client->write();
        socket_read($this->peer, 8192);
        Hilos::$sr = new SignalRouter();
        $this->closeWorkerPulseTimer();
        try {
            $frames = [$this->numberedSignal(17)];
            if ($buffered) {
                $frames[] = $this->numberedSignal(18);
            }
            $this->arrive(...$frames);
            self::fail('The master reader must see the pulse registration failure');
        } catch (EventLoopException $failure) {
            self::assertStringContainsString('open handle', $failure->getMessage());
        } finally {
            $this->client->attachEventLoop($this->loop, static function (): void {});
        }
        self::assertFalse(Hilos::$sr->hasQueuedSignals());
        $this->client->write();
        if ($buffered) {
            $this->client->read();
        } else {
            $this->arrive($this->numberedSignal(18));
        }
        self::assertSame(18, Hilos::$sr->getNextQueuedSignal()?->localSend?->sendId);
        self::assertFalse(Hilos::$sr->hasQueuedSignals());
        $this->client->write();
        self::assertSame([
            'type' => WorkerConstants::MESSAGE_DAEMON_AGENT_SIGNAL_OUTCOME,
            'agentId' => 'hosted:3',
            'sendId' => 17,
            'signalName' => 'indexed-note',
            'outcome' => 'not_delivered',
        ], json_decode(trim(socket_read($this->peer, 8192)), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testTheMasterClosingAnInterruptedReaderLogsOnlyItsDecodedSend(): void
    {
        $master = $this->deliveryMaster();
        $this->closeWorkerPulseTimer();
        socket_write($this->peer, $this->numberedSignal(17)->toJson() . "\n" . $this->numberedSignal(18)->toJson() . "\n");
        ob_start();
        try {
            new ReflectionMethod(DaemonManager::class, 'onClientRead')->invoke($master, $this->server, $this->client);
            self::assertNull($this->client->getSocket());
            $this->client->discardUploadBuffers();
            $master->dispatch();
        } finally {
            $log = ob_get_clean();
        }
        self::assertSame(1, substr_count($log, 'not_delivered'));
        self::assertMatchesRegularExpression('/WARNING.*\[sendId=17\] \[agentId=hosted:3\] Signal indexed-note: not_delivered/', $log);
    }

    /** @param string $atEof Where the decoded sends are when the connection is disposed */
    #[TestWith(['held'])]
    #[TestWith(['back in read buffer'])]
    #[TestWith(['handed to ingress'])]
    public function testEofReportsOnlyTheConfirmedSendStillHeldBehindRt(string $atEof): void
    {
        Hilos::$sr = new SignalRouter();
        $this->arrive($this->numberedSignal(16));
        self::assertSame(16, Hilos::$sr->getNextQueuedSignal()?->localSend?->sendId);
        $this->client->setRtSyncStreamWake(static function (): void {});
        $stream = new RtSyncStreamChannel(function (RtSyncStreamFrame $frame): void {
            $this->arrive(new WorkerRtSyncStreamDTO($frame));
        }, static function (): void {});
        $stream->send(new RtSyncCreatedSignalData('notes', 'one', ['text' => 'hello']));
        $channel = $this->client->rtSyncStream();
        self::assertTrue($channel->isReading());
        $this->arrive($this->numberedSignal(17),
            $this->numberedSignal(18, [SignalDelivery::META_KEY => SignalDelivery::Unconfirmed->value]),
            $this->numberedSignal(19, [PageHandoffIdentity::META_PROOF => PageHandoffIdentity::GRANTED]));
        socket_write($this->peer, substr($this->numberedSignal(20)->toJson(), 0, -1));
        socket_shutdown($this->peer, 1);
        if ($atEof !== 'handed to ingress') {
            $this->client->read();
            self::assertTrue($this->client->shouldClose());
        }
        if ($atEof !== 'held') {
            for ($i = 0; $i < 32 && $channel->isReading(); ++$i) {
                $channel->pump(new RtWorkBudget());
            }
            self::assertFalse($channel->isReading());
        }
        if ($atEof === 'handed to ingress') {
            $this->client->read();
            foreach ([17, 18, 19] as $sendId) {
                self::assertSame($sendId, Hilos::$sr->getNextQueuedSignal()?->localSend?->sendId);
            }
            $this->client->read();
            self::assertTrue($this->client->shouldClose());
        }
        ob_start();
        try {
            $this->server->dropClient($this->client);
            $this->client->discardUploadBuffers();
        } finally {
            $log = ob_get_clean();
        }
        if ($atEof === 'handed to ingress') {
            self::assertStringNotContainsString('not_delivered', $log);
        } else {
            self::assertSame(1, substr_count($log, 'not_delivered'));
            self::assertMatchesRegularExpression('/WARNING.*\[sendId=17\] \[agentId=hosted:3\] Signal indexed-note: not_delivered/', $log);
        }
        self::assertFalse(Hilos::$sr->hasQueuedSignals());
    }

    /** @param bool $replayed Whether RT has returned the held frames to the read buffer at close */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLastWorkerEofReleasesTheLinkBeforeDrainingReceivedSends(bool $replayed): void
    {
        $master = $this->deliveryMaster();
        if ($replayed) {
            $this->client->sendAgentDelivery($this->agentDelivery(17));
            $this->client->write();
        }
        $ids = range(1, 96);
        $this->holdNumberedSends($this->client, $this->peer, $ids);
        $this->arrive(new WorkerLongOperationDTO('hosted', 'last operation', 200));
        self::assertNotNull($this->client->busy());
        $this->server->prepareShutdown();
        $this->process->running = false;
        ($this->process->observeChild)();
        socket_shutdown($this->peer, 1);
        $this->client->read();
        self::assertTrue($this->client->shouldClose());
        $channel = $this->client->rtSyncStream();
        self::assertTrue($channel->isReading());
        if ($replayed) {
            for ($i = 0; $i < 32 && $channel->isReading(); ++$i) {
                $channel->pump(new RtWorkBudget());
            }
            self::assertFalse($channel->isReading());
        }

        ob_start();
        try {
            $this->server->dropClient($this->client);
            self::assertNull($this->client->getSocket());
            self::assertNull($this->client->busy());
            self::assertTrue($this->server->hasPendingAgentOutcomes());
            self::assertSame('', new ReflectionProperty(WorkerClient::class, 'heldForRtSyncStream')->getValue($this->client));
            self::assertSame('', new ReflectionProperty(WorkerClient::class, 'readBuffer')->getValue($this->client));
            self::assertFalse($this->client->hasPendingWrite());
            self::assertStringNotContainsString('not_delivered', ob_get_contents());
            $this->pump();
            self::assertTrue($this->server->isReadyToShutdown());
            $master->dispatch();
            $first = substr_count(ob_get_contents(), 'not_delivered');
            self::assertGreaterThan(0, $first);
            self::assertLessThan(count($ids), $first);
            self::assertTrue($this->server->hasPendingAgentOutcomes());
            for ($i = 0; $i < 12 && $this->server->hasPendingAgentOutcomes(); ++$i) {
                $master->dispatch();
            }
            self::assertFalse($this->server->hasPendingAgentOutcomes());
            $this->client->discardUploadBuffers();
            $master->dispatch();
        } finally {
            $log = ob_get_clean();
        }
        $this->assertLostAgentSends($ids, $log);
        self::assertSame($replayed ? [[17, 'note', 'hosted', 'unknown', null]] : [], $this->server->outcomes);
    }

    /**
     * @param string $atExit Progress of the original IPC's loss walk when the loop ends
     * @param bool $pollFailure Whether a native poll fails before the original ceiling
     */
    #[TestWith(['open', false])]
    #[TestWith(['closed', false])]
    #[TestWith(['partly drained', false])]
    #[TestWith(['open', true])]
    public function testTerminalRetirementFinishesTheRemainingReceivedSends(string $atExit, bool $pollFailure): void
    {
        $master = $this->deliveryMaster();
        $ids = range(1, 96);
        $this->holdNumberedSends($this->client, $this->peer, $ids);
        ob_start();
        try {
            if ($atExit !== 'open') {
                socket_shutdown($this->peer, 1);
                $this->client->read();
                self::assertTrue($this->client->shouldClose());
                $channel = $this->client->rtSyncStream();
                for ($i = 0; $i < 32 && $channel->isReading(); ++$i) {
                    $channel->pump(new RtWorkBudget());
                }
                self::assertFalse($channel->isReading());
                $this->server->dropClient($this->client);
                self::assertTrue($this->server->hasPendingAgentOutcomes());
                if ($atExit === 'partly drained') {
                    $master->dispatch();
                    $written = substr_count(ob_get_contents(), 'not_delivered');
                    self::assertGreaterThan(0, $written);
                    self::assertLessThan(count($ids), $written);
                    self::assertTrue($this->server->hasPendingAgentOutcomes());
                }
            }
            $effect = SignalDispatcherFixture::owner($master)->queueSignalEffect(static function (): Generator {
                yield;
                self::fail('Terminal retirement advanced an unrelated effect');
            }, null);
            $master->handleShutdown();
            new ReflectionProperty(DaemonManager::class, 'shutdownStartTime')->setValue($master, microtime(true));
            $deadline = hrtime(true) / 1e9 + ($pollFailure ? 60 : -1);
            $ceiling = new ReflectionProperty(DaemonManager::class, 'shutdownDeadline');
            $ceiling->setValue($master, $deadline);
            if ($pollFailure) {
                $event = Event::timer($this->loop->getEventBase(), static function () use ($master): void {
                    new ReflectionMethod(DaemonManager::class, 'runGuardedIteration')->invoke($master, microtime(true));
                });
                $event->add(0.0);
                set_error_handler($master->errorHandler(...));
                try {
                    $this->loop->getEventBase()->loop(EventBase::LOOP_ONCE);
                } finally {
                    restore_error_handler();
                    $event->del();
                    $event->free();
                }
                self::assertTrue(new ReflectionProperty(DaemonManager::class, 'nativeBaseFailed')->getValue($master));
            }
            self::assertFalse(new ReflectionMethod(DaemonManager::class, 'shouldContinueRunning')->invoke($master));
            $this->loop->createReadyWork(static fn () => self::fail('Retirement polled the loop again'))->markReady();
            $retire = new ReflectionMethod(DaemonManager::class, 'retireNativeOwners');
            $retire->invoke($master);
            self::assertNull($this->client->getSocket());
            self::assertSame(SignalDispatchPhase::Canceled, $effect->phase);
            self::assertFalse($this->server->hasPendingAgentOutcomes());
            self::assertSame($deadline, $ceiling->getValue($master));
            $retire->invoke($master);
        } finally {
            $log = ob_get_clean();
        }
        $this->assertLostAgentSends($ids, $log);
    }

    /**
     * @param string $consumer Owner advancing the original received-send cursor
     * @param bool $interrupted Whether the first append belongs to the interrupted read slot
     */
    #[TestWith(['dispatch', false])]
    #[TestWith(['retirement', true])]
    #[TestWith(['standalone', true])]
    public function testFailedDiagnosticAppendStillAttemptsIndependentSends(string $consumer, bool $interrupted): void
    {
        $master = $this->deliveryMaster();
        $ids = $consumer === 'dispatch' ? range(11, 106) : [11, 12, 13];
        $this->holdNumberedSends($this->client, $this->peer, $ids);
        if ($interrupted) {
            $this->closeWorkerPulseTimer();
            try {
                $this->arrive($this->numberedSignal(14));
                self::fail('Expected the pulse failure after decode');
            } catch (EventLoopException $failure) {
                self::assertStringContainsString('open handle', $failure->getMessage());
            }
        }
        $expected = $interrupted ? $ids : array_slice($ids, 1);
        if ($consumer === 'standalone') {
            $this->server->setDeliveryCleanup(new DeliveryCleanup());
        } else {
            $this->server->dropClient($this->client);
        }
        if ($consumer === 'retirement') {
            $this->server->launchChild(true);
            [$neighbor, $peer] = $this->registerWorker();
            try {
                $this->holdNumberedSends($neighbor, $peer, [21]);
                $this->server->dropClient($neighbor);
            } finally {
                socket_close($peer);
            }
            $expected[] = 21;
        }
        ob_start();
        $reporting = error_reporting();
        error_reporting($reporting | E_WARNING);
        Logger::setLogFile(__FILE__ . '/worker.log');
        set_error_handler(static function (int $severity, string $message, string $file, int $line) use ($master): bool {
            Logger::resetLogFile();
            return $master->errorHandler($severity, $message, $file, $line);
        });
        try {
            if ($consumer === 'dispatch') {
                $master->dispatch();
                $written = substr_count(ob_get_contents(), 'not_delivered');
                self::assertGreaterThan(0, $written);
                self::assertLessThan(count($expected), $written);
                self::assertTrue($this->server->hasPendingAgentOutcomes());
                for ($i = 0; $i < 12 && $this->server->hasPendingAgentOutcomes(); ++$i) {
                    $master->dispatch();
                }
            } elseif ($consumer === 'retirement') {
                new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($master);
            } else {
                $this->client->discardUploadBuffers();
            }
            self::fail('Expected the first diagnostic append to fail');
        } catch (ErrorException $failure) {
            self::assertSame(E_WARNING, $failure->getSeverity());
            self::assertStringContainsString('file_put_contents', $failure->getMessage());
            self::assertSame(DaemonDeparture::Failed, new ReflectionProperty(DaemonManager::class, 'departure')->getValue($master));
            self::assertFalse($this->server->hasPendingAgentOutcomes());
            $this->client->discardUploadBuffers();
        } finally {
            restore_error_handler();
            error_reporting($reporting);
            Logger::resetLogFile();
            $log = ob_get_clean();
        }
        $this->assertLostAgentSends($expected, $log);
    }

    public function testTerminalDetachFailureReleasesReceivedSendsWhileTheSocketStaysOpen(): void
    {
        $master = $this->deliveryMaster();
        $this->holdNumberedSends($this->client, $this->peer, [31, 32]);
        $socket = $this->client->getSocket();
        $this->server->launchChild(true);
        [$neighbor, $peer] = $this->registerWorker();
        $this->holdNumberedSends($neighbor, $peer, [33]);
        $failure = new RuntimeException('worker watch still registered');
        $detacher = $this->createStub(ClientSocketDetacher::class);
        $detacher->method('detachClientSocket')->willReturnCallback(function (WorkerClient $client) use ($master, $failure): void {
            if ($client === $this->client) {
                throw $failure;
            }
            $master->detachClientSocket($client);
        });
        $this->server->setClientSocketDetacher($detacher);
        $retire = new ReflectionMethod(DaemonManager::class, 'retireNativeOwners');
        ob_start();
        try {
            try {
                $retire->invoke($master);
                self::fail('Expected the refused detach');
            } catch (RuntimeException $raised) {
                self::assertSame($failure, $raised);
            }
            self::assertSame($socket, $this->client->getSocket());
            self::assertTrue(socket_getsockname($socket, $address));
            self::assertNull($neighbor->getSocket());
            self::assertSame([$this->client], array_values($this->server->getClients()));
            self::assertTrue($this->client->hasPendingWrite());
            $this->assertLostAgentSends([31, 32, 33], ob_get_contents());
            $this->server->setClientSocketDetacher($master);
            $this->server->dropClient($this->client);
            $this->client->discardUploadBuffers();
            $retire->invoke($master);
        } finally {
            $this->server->setClientSocketDetacher($master);
            socket_close($peer);
            $log = ob_get_clean();
        }
        $this->assertLostAgentSends([31, 32, 33], $log);
    }

    /** @param bool $captured Whether dispatch already froze the old FIFO before a later arrival */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testRetirementIncludesWorkerSendsOnTheLastRouterBeforeDispatch(bool $captured): void
    {
        $master = $this->deliveryMaster();
        $old = Hilos::$sr;
        $this->arrive($this->numberedSignal(31));
        $last = Hilos::$sr = new SignalRouter();
        if ($captured) {
            $this->roster->bindSignalDispatcher(SignalDispatcherFixture::owner($master), $last);
            Hilos::$sr = $old;
            $this->arrive($this->numberedSignal(33));
            Hilos::$sr = $last;
        }
        $last->queueSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::SYSTEM),
            new SignalName('before'), new SystemSignalDTO('one'));
        $this->arrive($this->numberedSignal(32));
        $last->queueSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::SYSTEM),
            new SignalName('after'), new SystemSignalDTO('two'));

        ob_start();
        try {
            new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($master);
        } finally {
            $log = ob_get_clean();
        }
        $this->assertLostAgentSends([31, 32], $log);
        if ($captured) {
            self::assertSame(33, $old->getNextQueuedSignal()?->localSend?->sendId);
        }
        self::assertFalse($old->hasQueuedSignals());
        self::assertSame('before', $last->getNextQueuedSignal()?->signalName->getName());
        self::assertSame('after', $last->getNextQueuedSignal()?->signalName->getName());
        self::assertFalse($last->hasQueuedSignals());
    }

    /** @param bool $native Whether dispatch has a native wake before the assignments */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testRetirementIncludesWorkerSendsAfterReturningToTheFirstRouter(bool $native): void
    {
        $master = $this->master = new SilentWorkerDeliveryMaster($this->roster, $native ? $this->loop : null, $this->server);
        $first = Hilos::$sr;
        $first->queueSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::SYSTEM),
            new SignalName('before'), new SystemSignalDTO('one'));
        $this->arrive($this->numberedSignal(31));
        $second = Hilos::$sr = new SignalRouter();
        $this->arrive($this->numberedSignal(32));
        Hilos::$sr = $first;
        $this->roster->bindSignalDispatcher(SignalDispatcherFixture::owner($master), $first);
        $this->arrive($this->numberedSignal(33));
        $first->queueSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::SYSTEM),
            new SignalName('after'), new SystemSignalDTO('two'));

        ob_start();
        try {
            if ($native) {
                new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($master);
            } else {
                $this->client->markShouldClose();
                new ReflectionMethod(DaemonManager::class, 'discardSignalDispatch')->invoke($master);
            }
        } finally {
            $log = ob_get_clean();
        }
        $this->assertLostAgentSends([31, 32, 33], $log);
        self::assertSame('before', $first->getNextQueuedSignal()?->signalName->getName());
        self::assertSame('after', $first->getNextQueuedSignal()?->signalName->getName());
        self::assertFalse($first->hasQueuedSignals());
        self::assertFalse($second->hasQueuedSignals());
    }

    /**
     * @param bool $attach Whether the receiving master installs native dispatch
     * @param bool $earlySend Whether its own equal-numbered send arrives before the old master retires
     * @param bool $shift Whether M2 dispatches the leading non-send before M1 drops its worker
     * @param bool $detach Whether M2 temporarily detaches its dispatch wake before the loss effect
     */
    #[TestWith([false, false, false, false])]
    #[TestWith([false, true, true, false])]
    #[TestWith([true, false, false, false])]
    #[TestWith([true, true, true, false])]
    #[TestWith([true, true, false, true])]
    public function testReplacementMasterKeepsItsNumberedSendOnTheSharedRouter(bool $attach, bool $earlySend, bool $shift, bool $detach): void
    {
        $master = $this->deliveryMaster();
        $router = Hilos::$sr;
        $router->queueSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::SYSTEM),
            new SignalName('before'), new SystemSignalDTO('one'));
        $this->arrive($this->numberedSignal(31));
        $other = Hilos::$sr = new SignalRouter();
        $original = SignalDispatcherFixture::owner($master);
        $this->roster->bindSignalDispatcher($original, $other);
        $this->arrive($this->numberedSignal(32));
        Hilos::$sr = $router;
        $this->arrive($this->numberedSignal(33, name: 'unrouted'));
        $router->queueSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::SYSTEM),
            new SignalName('after'), new SystemSignalDTO('two'));
        $roster = new SilentWorkerRoster();
        $workers = new SilentWorkerServer('localhost', 0, 'worker.php', '.', $roster);
        $loop = new EventLoop();
        $replacement = new SilentWorkerDeliveryMaster($roster, $attach ? $loop : null, $workers, $router);
        $receiver = SignalDispatcherFixture::owner($replacement);
        self::assertSame($attach, $receiver->isAttached());
        self::assertSame($receiver->retainedState()->intake, $router->dispatchIntake->get());
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        [$socket, $peer] = $pair;
        socket_set_nonblock($peer);
        socket_set_nonblock($socket);
        $client = new SilentWorkerClient($socket, $roster, $workers);
        $workers->acceptWorker($client);
        try {
            socket_write($peer, $workers->launchChild(false)->registration->toJson() . "\n");
            $client->read();
            $client->write();
            socket_read($peer, 8192);
            $frame = new WorkerAgentMessageDTO('hosted:3', new SignalDTO(new SignalSource(SignalSource::AGENT, 'hosted', '3'),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName('unrouted'), new AgentSignalData(new SystemSignalDTO('note'))), 31);
            if ($earlySend) {
                socket_write($peer, $frame->toJson() . "\n");
                $client->read();
            }
            // The new master may serve the non-send head. The next receipt still belongs to M1.
            if ($shift) {
                $replacement->dispatch();
                self::assertSame($earlySend ? 4 : 3, $router->getQueuedSignalCount());
            }
            if ($detach) {
                $receiver->detachEventLoop();
            }
            $wake = new ReflectionProperty(SignalRouter::class, 'queueWake');
            $receivedWake = $wake->getValue($router);
            $this->client->sendAgentDelivery($this->agentDelivery(17));
            $original->detachEventLoop();
            ob_start();
            try {
                $this->server->dropClient($this->client);
                self::assertNotEmpty($original->retainedState()->effects);
                self::assertSame($other, $original->retainedState()->intake->router);
                new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($master);
            } finally {
                $log = ob_get_clean();
            }
            $this->assertLostAgentSends([31, 32], $log);
            self::assertSame($receiver->retainedState()->intake, $router->dispatchIntake->get());
            self::assertSame($receivedWake, $wake->getValue($router));
            $subscriptions = new ReflectionProperty(SignalRouter::class, 'subscriptions')->getValue($router);
            self::assertSame($receiver->deliveryCleanup(), new ReflectionProperty($subscriptions, 'cleanup')->getValue($subscriptions));
            self::assertFalse($client->hasPendingWrite());
            if (!$shift) {
                self::assertSame('before', $router->getNextQueuedSignal()?->signalName->getName());
            }
            self::assertSame($earlySend ? 3 : 2, $router->getQueuedSignalCount());
            $step = new ReflectionMethod(SignalDispatcher::class, 'advanceOrdinarySignal');
            $step->invoke($receiver, $workers, null, null, null, null);
            self::assertSame(33, $receiver->retainedState()->active->getSignal()->localSend->sendId);
            ob_start();
            try {
                for ($i = 0; $i < 64 && $receiver->retainedState()->active !== null; $i++) {
                    $step->invoke($receiver, $workers, null, null, null, null);
                }
            } finally {
                $lateLog = ob_get_clean();
            }
            self::assertSame(1, substr_count($lateLog, '[sendId=33] [agentId=hosted:3]'));
            self::assertStringContainsString('no_agent', $lateLog);
            self::assertSame('after', $router->getNextQueuedSignal()?->signalName->getName());
            if (!$earlySend) {
                socket_write($peer, $frame->toJson() . "\n");
                $client->read();
            }
            $replacement->dispatch();
            $client->write();
            $outcome = new DaemonAgentSignalOutcomeDTO('hosted:3', 'unrouted', null, 31, DeliveryOutcome::Refused,
                new DeliveryRefusal(DeliveryRefusalReason::NoAgent));
            self::assertSame($outcome->toJson() . "\n", socket_read($peer, 8192));
            self::assertFalse($client->hasPendingWrite());
            $loop->tick();
            self::assertFalse($loop->hasReadyWork());
            $router->queueSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::SYSTEM),
                new SignalName('replacement'), new SystemSignalDTO('note'));
            self::assertSame($attach && !$detach, $loop->hasReadyWork());
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($replacement);
            $client->close();
            socket_close($peer);
            $loop->close();
        }
    }

    /** @param bool $retire Whether the successor retires or dispatches the late send */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAssignedMasterAcceptsTheLateEnvelopeOnItsOriginalLiveIpc(bool $retire): void
    {
        $master = $this->deliveryMaster();
        $first = Hilos::$sr;
        $this->arrive($this->numberedSignal(31, name: 'unrouted'));
        $second = Hilos::$sr = new SignalRouter();
        $this->roster->bindSignalDispatcher(SignalDispatcherFixture::owner($master), $second);
        Hilos::$sr = $first;
        $this->arrive($this->numberedSignal(33, name: 'unrouted'));
        $roster = new SilentWorkerRoster();
        $workers = new SilentWorkerServer('localhost', 0, 'worker.php', '.', $roster);
        $replacement = new SilentWorkerDeliveryMaster($roster, null, $workers, $first);
        $this->client->write();
        self::assertSame((new WorkerRegisteredDTO(1, false))->toJson() . "\n", socket_read($this->peer, 8192));
        $replacement->dispatch();
        self::assertSame(2, $first->getQueuedSignalCount());
        Hilos::$sr = $second;
        $master->dispatch();
        self::assertSame(1, $first->getQueuedSignalCount());
        Hilos::$sr = $first;
        if ($retire) {
            new ReflectionMethod(DaemonManager::class, 'discardSignalDispatch')->invoke($replacement);
        } else {
            $replacement->dispatch();
        }
        self::assertFalse($first->hasQueuedSignals());
        $this->client->write();
        $refused = new DeliveryRefusal(DeliveryRefusalReason::NoAgent);
        $previous = new DaemonAgentSignalOutcomeDTO('hosted:3', 'unrouted', null, 31, DeliveryOutcome::Refused, $refused);
        $late = new DaemonAgentSignalOutcomeDTO('hosted:3', 'unrouted', null, 33,
            $retire ? DeliveryOutcome::NotDelivered : DeliveryOutcome::Refused, $retire ? null : $refused);
        self::assertSame($previous->toJson() . "\n" . $late->toJson() . "\n", socket_read($this->peer, 8192));
        self::assertFalse($this->client->hasPendingWrite());
    }

    /** @param bool $terminal Whether the returning master stops before dispatching the new receipt */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLegacyReturnToADrainedRouterAcceptsTheNextWorkerSend(bool $terminal): void
    {
        $master = $this->master = new SilentWorkerDeliveryMaster($this->roster, null, $this->server);
        $first = Hilos::$sr;
        $state = SignalDispatcherFixture::owner($master)->retainedState();
        $old = $state->intake;
        $this->arrive($this->numberedSignal(31, name: 'unrouted'));
        Hilos::initSignalRouter(new SignalRouter());
        $master->dispatch();
        self::assertSame([], $state->retired);
        self::assertFalse($old->hasQueuedSignals());
        $noAgent = new DeliveryRefusal(DeliveryRefusalReason::NoAgent);
        $firstOutcome = new DaemonAgentSignalOutcomeDTO('hosted:3', 'unrouted', null, 31, DeliveryOutcome::Refused, $noAgent);
        $this->client->write();
        self::assertSame((new WorkerRegisteredDTO(1, false))->toJson() . "\n" . $firstOutcome->toJson() . "\n",
            socket_read($this->peer, 8192));

        Hilos::initSignalRouter($first);
        if (!$terminal) {
            unset($old);
            $master->dispatch();
            self::assertSame($first, $state->intake->router);
        }
        $this->arrive($this->numberedSignal(33, name: 'unrouted'));
        if ($terminal) {
            new ReflectionMethod(DaemonManager::class, 'discardSignalDispatch')->invoke($master);
        } else {
            $master->dispatch();
        }
        self::assertFalse($first->hasQueuedSignals());
        $outcome = new DaemonAgentSignalOutcomeDTO('hosted:3', 'unrouted', null, 33,
            $terminal ? DeliveryOutcome::NotDelivered : DeliveryOutcome::Refused, $terminal ? null : $noAgent);
        $this->client->write();
        self::assertSame($outcome->toJson() . "\n", socket_read($this->peer, 8192));
        self::assertFalse($this->client->hasPendingWrite());
    }

    /** @param bool $captured Whether the middle master retains the late send inside its frozen intake */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testThirdMasterRetiresOnlyBeyondTheMiddleMastersCapture(bool $captured): void
    {
        $master = $this->deliveryMaster();
        $first = Hilos::$sr;
        $this->arrive($this->numberedSignal(31, name: 'unrouted'));
        $second = Hilos::$sr = new SignalRouter();
        $this->roster->bindSignalDispatcher(SignalDispatcherFixture::owner($master), $second);
        $roster = new SilentWorkerRoster();
        $middle = new SilentWorkerDeliveryMaster($roster, null, new SilentWorkerServer('localhost', 0, 'worker.php', '.', $roster), $first);
        $owner = SignalDispatcherFixture::owner($middle);
        $stop = new PrefixMetadataWorkerServer();
        if (!$captured) {
            $roster->bindSignalDispatcher($owner, new SignalRouter());
        }
        $this->arrive($this->numberedSignal(33, name: 'unrouted'));
        $owner->captureSignalDispatchPrefixes($stop, false);
        Hilos::$sr = $second;
        $master->dispatch();
        self::assertSame(1, $first->getQueuedSignalCount());
        $thirdRoster = new SilentWorkerRoster();
        $third = new SilentWorkerDeliveryMaster($thirdRoster, null,
            new SilentWorkerServer('localhost', 0, 'worker.php', '.', $thirdRoster), $first);
        new ReflectionMethod(DaemonManager::class, 'discardSignalDispatch')->invoke($third);
        self::assertSame($captured ? 1 : 0, $first->getQueuedSignalCount());
        Hilos::$sr = $second;
        $middle->dispatch();
        self::assertFalse($first->hasQueuedSignals());
        $noAgent = new DeliveryRefusal(DeliveryRefusalReason::NoAgent);
        $previous = new DaemonAgentSignalOutcomeDTO('hosted:3', 'unrouted', null, 31, DeliveryOutcome::Refused, $noAgent);
        $late = new DaemonAgentSignalOutcomeDTO('hosted:3', 'unrouted', null, 33,
            $captured ? DeliveryOutcome::Refused : DeliveryOutcome::NotDelivered, $captured ? $noAgent : null);
        $this->client->write();
        self::assertSame((new WorkerRegisteredDTO(1, false))->toJson() . "\n" . $previous->toJson() . "\n" . $late->toJson() . "\n",
            socket_read($this->peer, 8192));
        self::assertFalse($this->client->hasPendingWrite());
    }

    /** @param bool $retire Whether departure or ordinary dispatch finishes the second captured tail */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testOverlappingIntakesKeepTheirOriginalWorkerSendBoundary(bool $retire): void
    {
        $master = $this->deliveryMaster();
        $first = Hilos::$sr;
        $owner = SignalDispatcherFixture::owner($master);
        $state = $owner->retainedState();
        $this->arrive($this->numberedSignal(31));
        $second = Hilos::$sr = new SignalRouter();
        $this->roster->bindSignalDispatcher($owner, $second);
        Hilos::$sr = $first;
        $this->roster->bindSignalDispatcher($owner, $first);
        $this->arrive($this->numberedSignal(33, name: 'unrouted'));
        Hilos::$sr = $second;
        $this->roster->bindSignalDispatcher($owner, $second);
        $stop = new PrefixMetadataWorkerServer();
        $state->stop = $owner->newSignalDispatchPrefix($stop, $stop->pendingStopDispatch());
        Hilos::$sr = $first;
        $this->arrive($this->numberedSignal(34, name: 'unrouted'));
        Hilos::$sr = $second;
        $step = new ReflectionMethod(SignalDispatcher::class, 'advanceOrdinarySignal');
        $step->invoke($owner, $this->server, null, null, null, null);
        self::assertSame(31, $state->active->getSignal()->localSend->sendId);
        self::assertSame($state->stop->id, $state->active->stopPrefixId);
        self::assertSame(2, $first->getQueuedSignalCount());

        if ($retire) {
            ob_start();
            try {
                new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($master);
            } finally {
                $log = ob_get_clean();
            }
            self::assertSame(1, substr_count($log, '[sendId=33] [agentId=hosted:3] Signal unrouted: not_delivered'));
            self::assertSame(1, substr_count($log, '[sendId=31] [agentId=hosted:3]'));
            self::assertSame(2, substr_count($log, '[sendId='));
            self::assertSame(1, $first->getQueuedSignalCount());
            self::assertSame(34, $first->getNextQueuedSignal()?->localSend?->sendId);
        } else {
            for ($i = 0; $i < 12 && !$state->stop->complete; $i++) {
                $master->dispatch();
            }
            self::assertTrue($state->stop->complete);
            $this->client->write();
            $frames = socket_read($this->peer, 8192);
            $expected = new DaemonAgentSignalOutcomeDTO('hosted:3', 'unrouted', null, 33, DeliveryOutcome::Refused,
                new DeliveryRefusal(DeliveryRefusalReason::NoAgent));
            self::assertSame(1, substr_count($frames, $expected->toJson() . "\n"));
            self::assertSame(1, $first->getQueuedSignalCount());
            Hilos::$sr = $first;
            $this->roster->bindSignalDispatcher($owner, $first);
            for ($i = 0; $i < 3 && $state->active === null; $i++) {
                $step->invoke($owner, $this->server, null, null, null, null);
            }
            self::assertSame(34, $state->active->getSignal()->localSend->sendId);
            self::assertFalse($state->stop->includesDispatch($state->active));
            $master->dispatch();
            $this->client->write();
            $late = new DaemonAgentSignalOutcomeDTO('hosted:3', 'unrouted', null, 34, DeliveryOutcome::Refused,
                new DeliveryRefusal(DeliveryRefusalReason::NoAgent));
            self::assertSame($late->toJson() . "\n", socket_read($this->peer, 8192));
        }
    }

    /** @param int $failedAppends Number of initial held outcomes whose diagnostic append fails */
    #[TestWith([1])]
    #[TestWith([2])]
    public function testRetirementPreservesTheFirstFailureOfTheStartedHoldSweep(int $failedAppends): void
    {
        $master = $this->deliveryMaster();
        $this->server->requestStart('healthy');
        $this->arrive($this->numberedSignal(31, name: 'independent'), $this->numberedSignal(32, name: 'independent'),
            $this->numberedSignal(33, name: 'independent'));
        $master->dispatch();
        $holds = $master->agentSignalHolds();
        self::assertSame(3, $holds->getParkedCount());
        $this->client->markShouldClose();
        $dispatcher = SignalDispatcherFixture::owner($master);
        $dispatcher->beginShutdown();
        $sweep = new ReflectionProperty(SignalDispatcher::class, 'shutdownHolds')->getValue($dispatcher);
        $errors = [];
        $previousLevel = Logger::writeLevel();
        $previousFile = new ReflectionProperty(Logger::class, 'logFile')->getValue();
        Logger::setWriteLevel(LogLevel::Warning);
        Logger::setLogFile(__FILE__ . '/worker.log');
        ob_start();
        set_error_handler(static function (int $severity, string $message) use (&$errors, $failedAppends): void {
            self::assertStringContainsString('file_put_contents', $message);
            $error = new RuntimeException($message);
            $errors[] = $error;
            if (count($errors) === $failedAppends) {
                Logger::resetLogFile();
            }
            throw $error;
        }, E_WARNING);
        try {
            $sweep->runPortion(1);
            self::assertCount(1, $errors);
            self::assertSame(2, $holds->getParkedCount());
            $caught = null;
            try {
                new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($master);
            } catch (RuntimeException $error) {
                $caught = $error;
            }
        } finally {
            restore_error_handler();
            Logger::setWriteLevel($previousLevel);
            Logger::resetLogFile();
            if ($previousFile !== null) {
                Logger::setLogFile($previousFile);
            }
            $log = ob_get_clean();
        }
        self::assertSame($errors[0], $caught);
        self::assertCount($failedAppends, $errors);
        self::assertSame(0, $holds->getParkedCount());
        preg_match_all('/WARNING.*\[sendId=(\d+)\] \[agentId=hosted:3\] Signal independent to healthy: not_delivered/', $log, $matches);
        self::assertSame(range(31 + $failedAppends, 33), array_map('intval', $matches[1]));
        self::assertSame(3 - $failedAppends, substr_count($log, '[sendId='));
    }

    /** @param bool $listenerRefuses Whether a second detach failure keeps the listener open */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testUnwrittenWorkerSendsRetireWhenDeadlineDetachKeepsFailing(bool $listenerRefuses): void
    {
        $master = $this->deliveryMaster();
        $this->server->requestStart('healthy');
        $this->arrive(new WorkerAgentStartedDTO('healthy', 'healthy'));
        $master->dispatch();
        $this->client->write();
        socket_read($this->peer, 8192);
        $this->arrive($this->numberedSignal(31, name: 'independent'), $this->numberedSignal(32, name: 'independent'),
            $this->numberedSignal(33, name: 'independent'));
        $master->dispatch();
        $this->client->writeLimit = 1;
        $this->client->write();
        self::assertSame('{', socket_read($this->peer, 8192));

        $timers = new ReflectionProperty(WorkerServer::class, 'directSignalTimers')->getValue($this->server);
        self::assertCount(2, $timers);
        foreach ($timers as $message => $timer) {
            if ($message->localSend->sendId === 32) {
                $deadline = $timer;
            }
        }
        self::assertNotNull($deadline->getDeadline());
        $deadlineWork = new ReflectionProperty(EventLoopTimer::class, 'ready')->getValue($deadline);
        self::assertTrue($this->server->start());
        $listener = $this->server->getSocket();
        $this->loop->registerRead($listener, static function (): void {});
        $readers = new ReflectionProperty(EventLoop::class, 'ioWork')->getValue($this->loop);
        $listenerWork = $readers['object:' . spl_object_id($listener)][Event::READ];
        $remove = new ReflectionProperty(ReadyWork::class, 'remove');
        $removeDeadline = $remove->getValue($deadlineWork);
        $removeListener = $remove->getValue($listenerWork);
        $deadlineWork->markReady();
        $listenerWork->markReady();
        $failure = new RuntimeException('Direct deadline stays registered');
        $remove->setValue($deadlineWork, static fn () => throw $failure);
        if ($listenerRefuses) {
            $remove->setValue($listenerWork, static fn () => throw new RuntimeException('Listener stays registered'));
        }
        $this->server->captureUnwritten = true;
        ob_start();
        try {
            $caught = null;
            try {
                new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($master);
            } catch (RuntimeException $error) {
                $caught = $error;
            }
            self::assertSame($failure, $caught);
            if ($listenerRefuses) {
                self::assertSame($listener, $this->server->getSocket());
                self::assertTrue(socket_getsockname($listener, $address));
            } else {
                self::assertNull($this->server->getSocket());
            }
            self::assertCount(0, $this->server->unwritten);
            self::assertCount(0, new ReflectionProperty(WorkerServer::class, 'agentAdmissions')->getValue($this->server));
            self::assertFalse($this->server->hasPendingAgentOutcomes());
            new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($master);
        } finally {
            $remove->setValue($deadlineWork, $removeDeadline);
            $remove->setValue($listenerWork, $removeListener);
            $this->loop->unregister($listener);
            $this->server->closeListener();
            $log = ob_get_clean();
        }
        foreach ([31 => 'unknown', 32 => 'not_delivered', 33 => 'not_delivered'] as $id => $outcome) {
            self::assertSame(1, substr_count($log, "[sendId={$id}] [agentId=hosted:3] Signal independent to healthy: {$outcome}"));
        }
        self::assertSame(3, substr_count($log, '[sendId='));
    }

    /** @param string $ending What happens to the connection after its write hook raises */
    #[TestWith(['replacement'])]
    #[TestWith(['retirement'])]
    #[TestWith(['next write'])]
    public function testAcceptedWorkerBatchSurvivesDeadlineReleaseFailure(string $ending): void
    {
        $master = $this->deliveryMaster();
        $this->server->requestStart('healthy');
        $this->arrive(new WorkerAgentStartedDTO('healthy', 'healthy'));
        $master->dispatch();
        $this->client->write();
        socket_read($this->peer, 8192);
        $this->arrive($this->numberedSignal(31, name: 'independent'), $this->numberedSignal(32, name: 'independent'),
            $this->numberedSignal(33, name: 'independent'));
        $master->dispatch();

        $lines = [];
        $blocked = [];
        $remove = new ReflectionProperty(ReadyWork::class, 'remove');
        $failure = new RuntimeException('First direct deadline stays registered');
        $timers = new ReflectionProperty(WorkerServer::class, 'directSignalTimers')->getValue($this->server);
        try {
            foreach ($timers as $message => $timer) {
                $id = $message->localSend->sendId;
                $lines[$id] = $message->toJson() . "\n";
                if ($id === 31 || ($id === 32 && $ending === 'retirement')) {
                    self::assertNotNull($timer->getDeadline());
                    $ready = new ReflectionProperty(EventLoopTimer::class, 'ready')->getValue($timer);
                    $blocked[] = [$ready, $remove->getValue($ready)];
                    $ready->markReady();
                    $error = $id === 31 ? $failure : new RuntimeException('Second direct deadline stays registered');
                    $remove->setValue($ready, static fn () => throw $error);
                }
            }
            $prefix = $lines[31] . $lines[32];
            $this->client->writeLimit = strlen($prefix);
            $this->client->write();
            self::fail('Expected the first deadline release to fail');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        } finally {
            foreach ($blocked as [$ready, $original]) {
                $remove->setValue($ready, $original);
            }
        }
        self::assertSame($prefix, socket_read($this->peer, 8192));
        $expected = [31 => 'unknown', 32 => 'unknown'];
        ob_start();
        try {
            if ($ending === 'replacement') {
                [$replacement, $peer] = $this->replaceHostedWorker();
                try {
                    $master->dispatch();
                    $this->pump();
                    $replacement->write();
                    socket_read($peer, 8192);
                    socket_write($peer, (new WorkerAgentStartedDTO('healthy', 'healthy'))->toJson() . "\n");
                    $replacement->read();
                    $master->dispatch();
                    $replacement->write();
                    $retried = socket_read($peer, 8192);
                    self::assertSame($lines[33], $retried);
                    self::assertFalse($replacement->hasPendingWrite());
                    $deliveryId = WorkerDTO::factoryWorkerDTO(trim($retried))->deliveryId;
                    socket_write($peer, (new WorkerAgentSignalOutcomeDTO($deliveryId, DeliveryOutcome::Done))->toJson() . "\n");
                    $replacement->read();
                } finally {
                    $replacement->close();
                    socket_close($peer);
                }
            } else {
                if ($ending === 'next write') {
                    $this->client->write();
                    self::assertSame($lines[33], socket_read($this->peer, 8192));
                    self::assertFalse($this->client->hasPendingWrite());
                }
                $expected[33] = $ending === 'retirement' ? 'not_delivered' : 'unknown';
                new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($master);
            }
        } finally {
            $log = ob_get_clean();
        }
        foreach ($expected as $id => $outcome) {
            self::assertSame(1, substr_count($log, "[sendId={$id}] [agentId=hosted:3] Signal independent to healthy: {$outcome}"));
        }
        self::assertSame(count($expected), substr_count($log, '[sendId='));
    }

    /**
     * @param bool $fullSocket Whether the write would block before the first byte
     * @param bool $failDeadline Whether accounting for the first line also raises
     */
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    public function testWorkerWriteWatchFailureKeepsTheNativePrefix(bool $fullSocket, bool $failDeadline): void
    {
        $master = $this->deliveryMaster();
        $messages = $this->queueWorkerBatch($master);
        $socket = $this->client->getSocket();
        self::assertTrue(socket_set_option($socket, SOL_SOCKET, SO_SNDBUF, 4096));
        $filler = '';
        if ($fullSocket) {
            $transport = new PlainSocketTransport($socket);
            $bytes = str_repeat('f', 65536);
            while (($count = $transport->write($bytes)) > 0) {
                $filler .= substr($bytes, 0, $count);
            }
        }
        $this->client->attachEventLoop($this->loop, static function (): void {});
        $this->loop->registerWrite($socket, static function (): void {});
        $work = new ReflectionProperty(EventLoop::class, 'ioWork')->getValue($this->loop)['object:' . spl_object_id($socket)][Event::WRITE];
        $failure = new RuntimeException('Pending WRITE watch could not be replaced');
        $restoreWatch = $this->failReadyRemoval($work, $failure);
        $restoreDeadline = $failDeadline
            ? $this->failWorkerDeadline($messages[31], new RuntimeException('First deadline could not be removed')) : null;
        try {
            $this->client->write();
            self::fail('Expected the WRITE watch failure');
        } catch (RuntimeException $raised) {
            self::assertSame($failure, $raised);
        } finally {
            $restoreWatch();
            $restoreDeadline?->__invoke();
        }
        $wire = socket_read($this->peer, 131072);
        $first = $messages[31]->toJson() . "\n";
        $second = $messages[32]->toJson() . "\n";
        $batch = $first . $second . $messages[33]->toJson() . "\n";
        $accepted = $fullSocket ? 0 : strlen($wire);
        if ($fullSocket) {
            self::assertSame($filler, $wire);
        } else {
            self::assertGreaterThan(strlen($first), $accepted);
            self::assertLessThan(strlen($first . $second), $accepted);
            self::assertSame(substr($batch, 0, $accepted), $wire);
        }
        self::assertSame(substr($batch, $accepted), new ReflectionProperty($this->client, 'writeBuffer')->getValue($this->client));
        $permissions = new ReflectionProperty(WorkerClient::class, 'writePermissions')->getValue($this->client);
        self::assertCount($fullSocket ? 3 : 1, $permissions);

        ob_start();
        try {
            new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($master);
        } finally {
            $log = ob_get_clean();
        }
        foreach ([31, 32, 33] as $id) {
            $outcome = $fullSocket || $id === 33 ? 'not_delivered' : 'unknown';
            self::assertSame(1, substr_count($log, "[sendId={$id}] [agentId=hosted:3] Signal independent to healthy: {$outcome}"));
        }
        self::assertSame(3, substr_count($log, '[sendId='));
    }

    /**
     * @param bool $poll Whether the fallback server tick owns this guard
     * @param bool $lossSinkFails Whether the project loss sink raises with another worker already available
     */
    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([false, true])]
    public function testWorkerGuardSurrendersDeliveriesWhileDetachStillFails(bool $poll, bool $lossSinkFails = false): void
    {
        $master = $this->deliveryMaster();
        $messages = $this->queueWorkerBatch($master);
        $prefix = $messages[31]->toJson() . "\n{";
        $this->client->writeLimit = strlen($prefix);
        $socket = $this->client->getSocket();
        new ReflectionMethod(DaemonManager::class, 'registerClientSocket')->invoke($master, $this->server, $this->client);
        $wake = new ReflectionProperty(AbstractClient::class, 'readyWork')->getValue($this->client);
        $run = $wake->run(...);
        if ($poll) {
            new ReflectionProperty(AbstractServer::class, 'clientSocketAttacher')->setValue($this->server, null);
            $run = $this->server->onTick(...);
        }
        $replacement = null;
        $peer = null;
        $losses = [];
        if ($lossSinkFails) {
            $this->server->launchChild(false);
            [$replacement, $peer] = $this->registerWorker();
            $replacement->write();
            socket_read($peer, 8192);
            $sink = $this->createStub(AgentLossSink::class);
            $sink->method('reportAgentsLostWithWorker')->willReturnCallback(
                function (int $workerIndex, bool $isMonopolistic, array $agentIds) use (&$losses): void {
                    $losses[] = [$workerIndex, $isMonopolistic, $agentIds, $this->roster->hasAgent('healthy')];
                    if ($workerIndex === $this->client->getWorkerIndex()) {
                        throw new RuntimeException('Worker loss notification failed');
                    }
                },
            );
            $this->roster->registerAgentLossSink($sink);
        }
        $this->roster->queueLastWorkerWrite();
        $barrier = Hilos::$sr->getNextQueuedSignal()->data;
        $failure = new RuntimeException('First written deadline could not be removed');
        $restoreDeadline = $this->failWorkerDeadline($messages[31], $failure);
        $io = new ReflectionProperty(EventLoop::class, 'ioWork');
        $key = 'object:' . spl_object_id($socket);
        $watch = $io->getValue($this->loop)[$key][Event::READ];
        $restoreRead = $this->failReadyRemoval($watch, new RuntimeException('Worker read watch could not be detached'));
        ob_start();
        try {
            try {
                $run();
                self::assertSame([$failure], $master->connectionFailures);
                self::assertSame($watch, $io->getValue($this->loop)[$key][Event::READ]);
                self::assertTrue(socket_getsockname($socket, $address));
                self::assertSame($prefix, socket_read($this->peer, 65536));
                self::assertTrue($this->client->isDeparting());
                self::assertNull($this->roster->getAgent('healthy'));
                try {
                    $this->client->sendAgentDelivery($this->agentDelivery(44));
                    self::fail('A departing connection accepted a new line');
                } catch (LogicException $refusal) {
                    self::assertStringContainsString('live registered worker', $refusal->getMessage());
                }
                $this->client->send((new WorkerPongDTO())->toJson());
                $this->client->sendInTurn('late', 'healthy', static fn () => self::fail('A closed writer checked a new permission'));
                self::assertFalse($this->client->hasPendingWrite());
                $wake->markReady();
                $run();
                self::assertSame('', (new PlainSocketTransport($this->peer))->read(65536));
                $master->dispatch();
                $recoveries = new ReflectionProperty(WorkerServer::class, 'agentRecoveries')->getValue($this->server);
                self::assertSame($messages[33], $recoveries['healthy']->head());
                if ($replacement !== null) {
                    self::assertSame([[1, false, ['healthy'], false]], $losses);
                    $replacement->write();
                    self::assertSame('', (new PlainSocketTransport($peer))->read(8192), 'Recovery must wait for the old RT write');
                }
                self::assertNull($this->roster->getAgent('healthy'));
            } finally {
                $restoreRead();
                $restoreDeadline();
            }
            $this->process->running = false;
            ($this->process->observeChild)();
            $this->server->dropClient($this->client);
            self::assertNull($this->client->getSocket());
            self::assertArrayNotHasKey($key, $io->getValue($this->loop));
            $this->pump();
            if ($replacement === null) {
                [$replacement, $peer] = $this->registerWorker();
            }
            $master->dispatch();
            $replacement->write();
            $beforeSettlement = (new PlainSocketTransport($peer))->read(8192);
            self::assertStringNotContainsString(AgentStartDTO::MESSAGE_TYPE, $beforeSettlement);
            self::assertStringNotContainsString(DaemonAgentMessageDTO::MESSAGE_TYPE, $beforeSettlement);
            RtSyncStreamSettle::settle($barrier, true);
            $this->pump();
            $master->dispatch();
            $replacement->write();
            self::assertSame((new AgentStartDTO('healthy', startSequence: 2))->toJson() . "\n", socket_read($peer, 8192));
            socket_write($peer, (new WorkerAgentStartedDTO('healthy', 'healthy'))->toJson() . "\n");
            $replacement->read();
            $master->dispatch();
            $replacement->write();
            self::assertSame($messages[33]->toJson() . "\n", socket_read($peer, 8192));
            socket_write($peer, (new WorkerAgentSignalOutcomeDTO($messages[33]->deliveryId, DeliveryOutcome::Done))->toJson() . "\n");
            $replacement->read();
            self::assertFalse($replacement->hasPendingWrite());
            if ($lossSinkFails) {
                self::assertSame([[1, false, ['healthy'], false]], $losses);
            }
        } finally {
            try {
                $replacement?->close();
                if ($peer !== null) {
                    socket_close($peer);
                }
            } finally {
                $log = ob_get_clean();
            }
        }
        foreach ([31, 32] as $id) {
            self::assertSame(1, substr_count($log, "[sendId={$id}] [agentId=hosted:3] Signal independent to healthy: unknown"));
        }
        self::assertSame(2, substr_count($log, '[sendId='));
        $master->dispatch();
        self::assertFalse($this->server->hasPendingAgentOutcomes());
    }

    /** @param string $decision How the direct line loses its admission */
    #[TestWith(['expired at write'])]
    #[TestWith(['expired by timer'])]
    #[TestWith(['busy beyond deadline'])]
    #[TestWith(['busy within deadline'])]
    public function testDirectWorkerWithdrawalSurvivesDeadlineCloseFailure(string $decision): void
    {
        $master = $this->deliveryMaster();
        $this->server->requestStart('healthy');
        $this->arrive(new WorkerAgentStartedDTO('healthy', 'healthy'));
        $this->client->write();
        socket_read($this->peer, 8192);
        $this->client->epochUs = $this->server->signalTimeMs * 1000;
        $this->server->launchChild(true);
        [$sender, $peer] = $this->registerWorker();
        try {
            $sender->write();
            socket_read($peer, 8192);
            socket_write($peer, $this->numberedSignal(31, name: 'independent')->toJson() . "\n");
            $sender->read();
            $master->dispatch();
            $timers = new ReflectionProperty(WorkerServer::class, 'directSignalTimers')->getValue($this->server);
            self::assertCount(1, $timers);
            foreach ($timers as $message => $timer) {
                $callback = new ReflectionProperty(EventLoopTimer::class, 'callback')->getValue($timer);
            }
            $busy = null;
            if (str_starts_with($decision, 'busy')) {
                $busy = $this->declareNoteWorkerBusy($decision === 'busy within deadline' ? 10 : 30, 'healthy');
            } else {
                $this->server->signalTimeMs = $message->deadlineAtMs;
            }
            $failure = new RuntimeException('Direct deadline could not be removed');
            $restore = $this->failWorkerDeadline($message, $failure);
            try {
                if ($decision === 'expired by timer') {
                    $callback();
                } else {
                    $this->client->write();
                }
                self::fail('Expected the direct deadline failure');
            } catch (RuntimeException $raised) {
                self::assertSame($failure, $raised);
            } finally {
                $restore();
            }
            self::assertSame('', (new PlainSocketTransport($this->peer))->read(8192));
            if ($decision === 'busy within deadline') {
                $recoveries = new ReflectionProperty(WorkerServer::class, 'agentRecoveries')->getValue($this->server);
                self::assertArrayHasKey('healthy', $recoveries);
                self::assertSame($message, $recoveries['healthy']->head());
                self::assertFalse($sender->hasPendingWrite());
                $this->arrive(new WorkerPongDTO());
                $retried = $this->readAgentMessages($master, 1);
                self::assertCount(1, $retried);
                self::assertSame($message->toJson(), $retried[0]->toJson());
                $this->arrive(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Expired));
                $expected = DeliveryOutcome::Expired;
            } else {
                self::assertSame([], new ReflectionProperty(WorkerServer::class, 'agentRecoveries')->getValue($this->server));
                $expected = $busy === null ? DeliveryOutcome::NotDelivered : DeliveryOutcome::Refused;
            }
            $this->server->signalTimeMs = $message->deadlineAtMs;
            $callback();
            $this->server->dropClient($this->client);
            $master->dispatch();
            $sender->write();
            $bytes = socket_read($peer, 8192);
            self::assertIsString($bytes, 'The sender receives the outcome on its original IPC');
            $reports = explode("\n", trim($bytes));
            self::assertCount(1, $reports);
            $report = WorkerDTO::factoryWorkerDTO($reports[0]);
            self::assertSame([31, 'healthy', 'independent', $expected], [$report->sendId, $report->addressee, $report->signalName, $report->outcome]);
            self::assertSame('hosted:3', $report->agentId);
            if ($expected === DeliveryOutcome::Refused) {
                self::assertSame(DeliveryRefusalReason::Busy, $report->refusal->reason);
                self::assertSame($busy->untilEpochMs, $report->refusal->until);
            }
        } finally {
            $sender->close();
            socket_close($peer);
        }
    }

    /**
     * @param SilentWorkerDeliveryMaster $master Owner of the worker dispatch
     * @return array<int, DaemonAgentMessageDTO> Direct admissions indexed by their original worker send numbers
     */
    private function queueWorkerBatch(SilentWorkerDeliveryMaster $master): array
    {
        $this->server->requestStart('healthy');
        $this->arrive(new WorkerAgentStartedDTO('healthy', 'healthy'));
        $master->dispatch();
        $this->client->write();
        socket_read($this->peer, 8192);
        foreach ([31, 32, 33] as $id) {
            $meta = $id === 32 ? ['text' => str_repeat('b', 32768)] : [];
            $line = $this->numberedSignal($id, $meta, 'independent')->toJson() . "\n";
            foreach (str_split($line, 2048) as $part) {
                self::assertSame(strlen($part), socket_write($this->peer, $part));
                $this->client->read();
            }
        }
        $master->dispatch();
        $messages = [];
        foreach (new ReflectionProperty(WorkerServer::class, 'directSignalTimers')->getValue($this->server) as $message => $timer) {
            $messages[$message->localSend->sendId] = $message;
        }
        self::assertSame([31, 32, 33], array_keys($messages));
        return $messages;
    }

    /** @return Closure(): void Restore the real removal of this line's armed deadline */
    private function failWorkerDeadline(DaemonAgentMessageDTO $message, Throwable $failure): Closure
    {
        $timers = new ReflectionProperty(WorkerServer::class, 'directSignalTimers')->getValue($this->server);
        $timer = $timers[$message];
        self::assertNotNull($timer->getDeadline());
        return $this->failReadyRemoval(new ReflectionProperty(EventLoopTimer::class, 'ready')->getValue($timer), $failure);
    }

    /** @return Closure(): void Restore the ready queue after a native watch or timer refused cleanup */
    private function failReadyRemoval(ReadyWork $work, Throwable $failure): Closure
    {
        $remove = new ReflectionProperty(ReadyWork::class, 'remove');
        $original = $remove->getValue($work);
        $work->markReady();
        $remove->setValue($work, static fn () => throw $failure);
        return static fn () => $remove->setValue($work, $original);
    }

    public function testTerminalDetachFailureSettlesBothSidesOfTheWorkerWriteBoundary(): void
    {
        $master = $this->deliveryMaster();
        $this->server->requestStart('healthy');
        $this->arrive(new WorkerAgentStartedDTO('healthy', 'healthy'));
        $master->dispatch();
        $this->client->write();
        socket_read($this->peer, 8192);
        $this->server->launchChild(true);
        [$sender, $peer] = $this->registerWorker();
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT, 'hosted', '3'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('independent'), new AgentSignalData(new SystemSignalDTO('note')));
        $failure = new RuntimeException('Destination worker watch still registered');
        $detacher = $this->createStub(ClientSocketDetacher::class);
        $detacher->method('detachClientSocket')->willReturnCallback(function (WorkerClient $client) use ($master, $failure): void {
            if ($client === $this->client) {
                throw $failure;
            }
            $master->detachClientSocket($client);
        });
        ob_start();
        try {
            foreach ([37, 38] as $id) {
                socket_write($peer, (new WorkerAgentMessageDTO('hosted:3', $signal, $id))->toJson() . "\n");
            }
            $sender->read();
            $master->dispatch();
            $this->client->writeLimit = 1;
            $this->client->write();
            self::assertSame('{', socket_read($this->peer, 8192));
            $socket = $this->client->getSocket();
            $this->server->setClientSocketDetacher($detacher);
            try {
                new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($master);
                self::fail('Expected the destination detach to fail');
            } catch (RuntimeException $raised) {
                self::assertSame($failure, $raised);
            }
            self::assertNull($sender->getSocket());
            self::assertSame($socket, $this->client->getSocket());
            self::assertTrue(socket_getsockname($socket, $address));
            $reports = ob_get_contents();
            foreach ([37 => 'unknown', 38 => 'not_delivered'] as $id => $outcome) {
                self::assertMatchesRegularExpression("/WARNING.*\[sendId={$id}\] \[agentId=hosted:3\] Signal independent to healthy: {$outcome}$/m",
                    $reports);
            }
            $this->server->setClientSocketDetacher($master);
            $this->server->dropClient($this->client);
            self::assertFalse($this->server->hasPendingAgentOutcomes());
        } finally {
            $this->server->setClientSocketDetacher($master);
            socket_close($peer);
            $log = ob_get_clean();
        }
        self::assertSame(2, substr_count($log, '[sendId='));
    }

    /**
     * @param WorkerClient $client Master end of the IPC
     * @param Socket $peer Worker end of the IPC
     * @param list<int> $ids Worker send numbers to hold behind one RT write
     */
    private function holdNumberedSends(WorkerClient $client, Socket $peer, array $ids): void
    {
        $client->setRtSyncStreamWake(static function (): void {});
        $stream = new RtSyncStreamChannel(static function (RtSyncStreamFrame $frame) use ($client, $peer): void {
            socket_write($peer, (new WorkerRtSyncStreamDTO($frame))->toJson() . "\n");
            $client->read();
        }, static function (): void {});
        $stream->send(new RtSyncCreatedSignalData('notes', 'one', ['text' => 'hello']));
        self::assertTrue($client->rtSyncStream()->isReading());
        foreach ($ids as $id) {
            socket_write($peer, $this->numberedSignal($id)->toJson() . "\n");
            $client->read();
        }
    }

    /**
     * @param list<int> $ids Expected successful diagnostic appends in receipt order
     * @param string $log Master output covering the entire loss walk
     */
    private function assertLostAgentSends(array $ids, string $log): void
    {
        preg_match_all('/WARNING.*\[sendId=(\d+)\] \[agentId=hosted:3\] Signal indexed-note: not_delivered/', $log, $matches);
        self::assertSame($ids, array_map('intval', $matches[1]));
        self::assertSame(count($ids), substr_count($log, 'not_delivered'));
    }

    /** Close the bound deadline handle so the next decoded frame fails when it renews the pulse. */
    private function closeWorkerPulseTimer(): void
    {
        $this->client->attachEventLoop($this->loop, static function (): void {});
        new ReflectionProperty(WorkerClient::class, 'pulseTimer')->getValue($this->client)->close();
    }

    /**
     * @param int $sendId Worker-local number
     * @param array<string, mixed> $meta Worker envelope declarations
     * @param string $name Signal route to exercise
     * @return WorkerAgentMessageDTO Numbered agent send for this IPC
     */
    private function numberedSignal(int $sendId, array $meta = [], string $name = 'indexed-note'): WorkerAgentMessageDTO
    {
        return new WorkerAgentMessageDTO('hosted:3', new SignalDTO(
            new SignalSource(SignalSource::AGENT, 'hosted', '3'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName($name), new AgentSignalData(new SystemSignalDTO('note')), $meta,
        ), $sendId);
    }

    public function testAnAcceptedRefusalReturnsToTheLocalSenderOnce(): void
    {
        $this->deliveryMaster();
        $sender = new LocalSignalRefusalTestSender($this->server, $this->roster);
        $this->client->sendAgentDelivery($this->agentDelivery(17, sender: $sender));
        $this->client->write();
        $report = new WorkerAgentSignalOutcomeDTO(17, DeliveryOutcome::Refused, DeliveryRefusalReason::PageConnectionClosed);

        $this->arrive($report, $report);

        self::assertSame([[
            'type' => WorkerConstants::MESSAGE_DAEMON_AGENT_SIGNAL_OUTCOME,
            'agentId' => LocalSignalRefusalTestSender::ID,
            'sendId' => 1,
            'signalName' => 'note',
            'addressee' => 'hosted',
            'outcome' => 'refused',
            'reason' => 'page_connection_closed',
        ]], array_map(static fn ($frame) => $frame->toArray(), $sender->frames()));
        self::assertSame([[17, 'note', 'hosted', 'refused', 'page_connection_closed']], $this->server->outcomes);
    }

    #[TestWith([DeliveryOutcome::Done, true])]
    #[TestWith([DeliveryOutcome::Done, false])]
    #[TestWith([DeliveryOutcome::Expired, false])]
    #[TestWith([DeliveryOutcome::Unknown, false])]
    public function testLocalOutcomeUsesTheOriginalSendAfterTheSenderMoves(DeliveryOutcome $outcome, bool $reportDone): void
    {
        $master = $this->deliveryMaster();
        $this->server->requestStart('healthy');
        $this->arrive(new WorkerAgentStartedDTO('healthy', 'healthy'));
        $this->client->write();
        socket_read($this->peer, 8192);
        $sender = new LocalSignalRefusalTestSender($this->server, $this->roster);
        $sender->queue('independent', new AgentSignalData(new SystemSignalDTO('note')), $reportDone, throughWire: true);
        $replacement = new LocalSignalRefusalTestSender($this->server, $this->roster, workerIndex: 24);
        $messages = $this->readAgentMessages($master, 1);
        self::assertCount(1, $messages);
        $delivery = $messages[0];
        self::assertNull($delivery->localSend);
        self::assertNull($delivery->signal->localSend);
        self::assertArrayNotHasKey('sendId', $delivery->toArray());

        if ($outcome === DeliveryOutcome::Unknown) {
            $this->closeExitedWorker($this->client, $this->peer, $this->process);
            $master->dispatch();
        } else {
            $report = new WorkerAgentSignalOutcomeDTO($delivery->deliveryId, $outcome);
            $this->arrive($report, $report);
        }

        self::assertSame([], $replacement->frames());
        if ($outcome === DeliveryOutcome::Done && !$reportDone) {
            self::assertSame([], $sender->frames());
        } else {
            self::assertSame([[
                'type' => WorkerConstants::MESSAGE_DAEMON_AGENT_SIGNAL_OUTCOME,
                'agentId' => LocalSignalRefusalTestSender::ID,
                'sendId' => 1,
                'signalName' => 'independent',
                'addressee' => 'healthy',
                'outcome' => $outcome->value,
            ]], array_map(static fn ($frame) => $frame->toArray(), $sender->frames()));
        }
    }

    public function testOnePartialWriteStartsEveryCrossedDeliveryAfterARevokedLine(): void
    {
        $this->server->captureUnwritten = true;
        $this->client->write();
        socket_read($this->peer, 8192);
        self::assertTrue(socket_set_option($this->client->getSocket(), SOL_SOCKET, SO_SNDBUF, 4096));
        $permitted = true;
        $this->client->sendInTurn(str_repeat('r', 32768), 'page', static function () use (&$permitted): bool {
            return $permitted;
        });
        $first = $this->agentDelivery(21);
        $large = $this->agentDelivery(22, str_repeat('private-data', 8192));
        $last = $this->agentDelivery(23);
        $this->client->sendAgentDelivery($first);
        $this->client->sendAgentDelivery($large);
        $this->client->sendAgentDelivery($last);
        $permitted = false;
        $this->client->write();
        $received = socket_read($this->peer, 131072);
        $firstLine = $first->toJson() . "\n";
        self::assertGreaterThan(strlen($firstLine), strlen($received));
        self::assertLessThan(strlen($firstLine . $large->toJson()), strlen($received));
        self::assertSame(substr($firstLine . $large->toJson(), 0, strlen($received)), $received);
        $envelope = WeakReference::create($large);
        unset($large);
        self::assertNull($envelope->get());

        $work = null;
        $this->server->setDeliveryCleanup(new DeliveryCleanup(static function (Generator $losses) use (&$work): void {
            $work = $losses;
        }));
        socket_shutdown($this->peer, 1);
        $this->client->read();
        $this->server->dropClient($this->client);
        self::assertInstanceOf(Generator::class, $work);
        $work->rewind();
        self::assertSame([], $this->server->outcomes);
        ob_start();
        try {
            $work->next();
            self::assertSame([[21, 'note', 'hosted', 'unknown', null]], $this->server->outcomes);
            $work->next();
            self::assertSame([21, 22], array_column($this->server->outcomes, 0));
            self::assertSame([], $this->server->unwritten);
            $work->next();
            self::assertSame([$last], $this->server->unwritten);
            $work->next();
            self::assertFalse($work->valid());
        } finally {
            $log = ob_get_clean();
        }
        self::assertStringContainsString('[deliveryId=22] [signal=note] [agentId=hosted]', $log);
        self::assertStringNotContainsString('private-data', $log);
    }

    public function testTheNextLineAtTheWriteBoundaryAndAReportOnTheReplacement(): void
    {
        $this->server->captureUnwritten = true;
        $this->client->write();
        $first = $this->agentDelivery(41);
        $next = $this->agentDelivery(42);
        $this->client->sendAgentDelivery($first);
        $this->client->sendAgentDelivery($next);
        $this->client->writeLimit = strlen($first->toJson() . "\n");
        $this->client->write();
        $this->process->running = false;
        ($this->process->observeChild)();
        socket_shutdown($this->peer, 1);
        $this->client->read();
        $this->server->dropClient($this->client);
        $this->pump();
        [$replacement, $peer] = $this->registerWorker();
        try {
            self::assertSame($this->client->getWorkerIndex(), $replacement->getWorkerIndex());
            $replacement->sendAgentDelivery($this->agentDelivery(43));
            $replacement->write();
            $stale = new WorkerAgentSignalOutcomeDTO(41, DeliveryOutcome::Done);
            $current = new WorkerAgentSignalOutcomeDTO(43, DeliveryOutcome::Done);
            socket_write($peer, $stale->toJson() . "\n" . $current->toJson() . "\n");
            $replacement->read();
            self::assertSame([[41, 'note', 'hosted', 'unknown', null], [43, 'note', 'hosted', 'done', null]], $this->server->outcomes);
            self::assertSame([$next], $this->server->unwritten);
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    public function testAWouldBlockWriteAndAnRtTurnTransferTheirOriginalEnvelopesOnClose(): void
    {
        $this->server->captureUnwritten = true;
        $this->client->write();
        self::assertTrue(socket_set_option($this->client->getSocket(), SOL_SOCKET, SO_SNDBUF, 4096));
        $filler = new PlainSocketTransport($this->client->getSocket());
        $bytes = str_repeat('f', 65536);
        while ($filler->write($bytes) > 0) {
        }
        $buffered = $this->agentDelivery(31);
        $behindRt = $this->agentDelivery(32);
        $this->client->sendAgentDelivery($buffered);
        $this->client->write();
        self::assertSame(0, $this->client->lastWrite);
        $this->client->setRtSyncStreamWake(static function (): void {});
        $this->client->rtSyncStream()->send(new RtSyncCreatedSignalData('notes', 'one', ['text' => 'hello']));
        $this->client->sendAgentDelivery($behindRt);
        $this->arrive(new WorkerAgentSignalOutcomeDTO(31, DeliveryOutcome::Done));
        socket_shutdown($this->peer, 1);
        $this->client->read();
        $this->server->dropClient($this->client);
        self::assertSame([$buffered, $behindRt], $this->server->unwritten);
        self::assertSame([], $this->server->outcomes);
        $this->client->rtSyncStream()->releaseWaiting();
        self::assertFalse($this->client->hasPendingWrite());
    }

    #[TestWith(['permitted'])]
    #[TestWith(['withdrawn behind RT'])]
    #[TestWith(['withdrawn at write'])]
    #[TestWith(['expired'])]
    #[TestWith(['one byte'])]
    public function testAGuardedSignalKeepsItsAdmissionUntilTheFirstByte(string $ending): void
    {
        $agentId = 'hosted';
        $name = 'guarded';
        $this->server->requestStart($agentId);
        $this->arrive(new WorkerAgentStartedDTO($agentId, $agentId));
        $this->client->write();
        self::assertTrue(socket_set_option($this->client->getSocket(), SOL_SOCKET, SO_SNDBUF, 4096));
        $transport = new PlainSocketTransport($this->client->getSocket());
        $bytes = str_repeat('f', 65536);
        while ($transport->write($bytes) > 0) {
        }

        $applicable = true;
        $this->sendNote($name, $agentId, writePermitted: static function () use (&$applicable): bool {
            return $applicable;
        });
        $this->client->write();
        self::assertSame(0, $this->client->lastWrite);
        ++$this->server->signalTimeMs;
        [$replacement, $peer] = $this->replaceHostedWorker();
        try {
            $this->pump();
            $replacement->write();
            self::assertStringContainsString(AgentStartDTO::MESSAGE_TYPE, socket_read($peer, 8192));
            $replacement->setRtSyncStreamWake(static function (): void {});
            $replacement->rtSyncStream()->send(new RtSyncCreatedSignalData('notes', 'one', ['text' => 'hello']));
            socket_write($peer, (new WorkerAgentStartedDTO($agentId, $agentId))->toJson() . "\n");
            $replacement->read();
            $this->sendNote('next', $agentId);
            $applicable = $ending !== 'withdrawn behind RT';
            $replacement->rtSyncStream()->releaseWaiting();
            if ($ending === 'one byte') {
                $replacement->writeLimit = 1;
                $replacement->write();
                self::assertSame('{', socket_read($peer, 8192));
                $applicable = false;
                socket_shutdown($peer, 1);
                $replacement->read();
                $this->server->dropClient($replacement);
                self::assertSame([[1, $name, $agentId, 'unknown', null]], $this->server->outcomes);
                return;
            }
            if ($ending === 'withdrawn at write') {
                $applicable = false;
            } elseif ($ending === 'expired') {
                $this->server->signalTimeMs = 130000;
            }
            $replacement->write();
            $replacement->rtSyncStream()->releaseWaiting();
            while ($replacement->hasPendingWrite()) {
                $replacement->write();
            }
            $lines = array_map(WorkerDTO::factoryWorkerDTO(...), explode("\n", trim(socket_read($peer, 8192))));
            $permitted = $ending === 'permitted';
            self::assertSame($permitted ? [1, 2] : [2], array_column($lines, 'deliveryId'));
            self::assertSame($permitted ? [130000, 130001] : [130001], array_column($lines, 'deadlineAtMs'));
            self::assertSame($permitted ? [$name, 'next'] : ['next'], array_map(static fn ($line) => $line->signal->signalName->getName(), $lines));
            foreach ($lines as $line) {
                socket_write($peer, (new WorkerAgentSignalOutcomeDTO($line->deliveryId, DeliveryOutcome::Done))->toJson() . "\n");
            }
            $replacement->read();
            $this->server->dropClient($replacement);
            self::assertSame([[1, $name, $agentId, $permitted ? 'done' : 'not_delivered', null], [2, 'next', $agentId, 'done', null]],
                $this->server->outcomes);
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    public function testTheReplacementReceivesTheUnwrittenPrefixBeforeANewAdmissionDuringTheLossWalk(): void
    {
        $this->server->requestStart('hosted');
        $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $this->client->write();
        self::assertTrue(socket_set_option($this->client->getSocket(), SOL_SOCKET, SO_SNDBUF, 4096));
        $filler = new PlainSocketTransport($this->client->getSocket());
        $bytes = str_repeat('f', 65536);
        while ($filler->write($bytes) > 0) {
        }
        $this->sendNote('A');
        $this->client->write();
        self::assertSame(0, $this->client->lastWrite);
        $this->client->setRtSyncStreamWake(static function (): void {});
        $this->client->rtSyncStream()->send(new RtSyncCreatedSignalData('notes', 'one', ['text' => 'hello']));
        ++$this->server->signalTimeMs;
        $this->sendNote('B');
        $walk = null;
        $this->server->setDeliveryCleanup(new DeliveryCleanup(static function (Generator $work) use (&$walk): void {
            if ($walk === null) {
                $walk = $work;
            } else {
                foreach ($work as $_) {
                }
            }
        }));
        [$replacement, $peer] = $this->replaceHostedWorker();
        try {
            $this->server->requestStart('hosted');
            socket_write($peer, (new WorkerAgentStartedDTO('hosted', 'hosted'))->toJson() . "\n");
            $replacement->read();
            ++$this->server->signalTimeMs;
            $this->sendNote('C');
            $this->server->requestStart('healthy');
            socket_write($peer, (new WorkerAgentStartedDTO('healthy', 'healthy'))->toJson() . "\n");
            $replacement->read();
            $this->sendNote('independent', 'healthy');
            $replacement->write();
            $first = array_filter(array_map(WorkerDTO::factoryWorkerDTO(...), explode("\n", trim(socket_read($peer, 8192)))),
                static fn ($frame) => $frame instanceof DaemonAgentMessageDTO);
            self::assertSame(['healthy'], array_values(array_column($first, 'agentId')));
            foreach ($walk as $_) {
            }
            while ($replacement->hasPendingWrite()) {
                $replacement->write();
            }
            $signals = array_map(WorkerDTO::factoryWorkerDTO(...), explode("\n", trim(socket_read($peer, 8192))));
            self::assertSame(['A', 'B', 'C'], array_map(static fn ($frame) => $frame->signal->signalName->getName(), $signals));
            self::assertSame([1, 2, 3], array_column($signals, 'deliveryId'));
            self::assertSame([130000, 130001, 130002], array_column($signals, 'deadlineAtMs'));
            self::assertSame([], $this->server->outcomes);
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    /** @return iterable<string, array{bool, string}> Delay on the replacement and the fact ending recovery */
    public static function delayedRecoveryWrites(): iterable
    {
        yield 'deadline behind RT' => [true, 'deadline'];
        yield 'placement refused behind RT' => [true, 'refused'];
        yield 'deadline after a zero write' => [false, 'deadline'];
        yield 'placement refused after a zero write' => [false, 'refused'];
        yield 'placement lookup failed after a zero write' => [false, 'lookup failed'];
    }

    #[DataProvider('delayedRecoveryWrites')]
    public function testTheReplacementCannotStartACanceledLine(bool $behindRt, string $ending): void
    {
        $this->server->requestStart('hosted');
        $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $this->sendNote('retry');
        [$replacement, $peer] = $this->replaceHostedWorker();
        try {
            $this->pump();
            $replacement->write();
            socket_read($peer, 8192);
            $replacement->send('prefix');
            $replacement->writeLimit = 3;
            $replacement->write();
            self::assertSame('pre', socket_read($peer, 8192));
            $replacement->writeLimit = null;
            if ($behindRt) {
                $replacement->setRtSyncStreamWake(static function (): void {});
                $replacement->rtSyncStream()->send(new RtSyncCreatedSignalData('notes', 'one', ['text' => 'hello']));
            }
            socket_write($peer, (new WorkerAgentStartedDTO('hosted', 'hosted'))->toJson() . "\n");
            $replacement->read();
            $replacement->sendInTurn('suffix', 'hosted', static fn (): bool => true);
            if (!$behindRt) {
                self::assertTrue(socket_set_option($replacement->getSocket(), SOL_SOCKET, SO_SNDBUF, 4096));
                $filler = new PlainSocketTransport($replacement->getSocket());
                $bytes = str_repeat('f', 65536);
                $filled = 0;
                while (($written = $filler->write($bytes)) > 0) {
                    $filled += $written;
                }
                $replacement->write();
                self::assertSame(0, $replacement->lastWrite);
                while ($filled > 0) {
                    $chunk = socket_read($peer, $filled);
                    self::assertIsString($chunk);
                    self::assertNotSame('', $chunk);
                    $filled -= strlen($chunk);
                }
            }

            if ($ending === 'lookup failed') {
                $router = $this->createStub(SignalRouter::class);
                $router->method('placeAgentDestination')->willThrowException(new EnvException('Cluster configuration is unavailable'));
                Hilos::$sr = $router;
            } elseif ($ending === 'refused') {
                $this->server->refuseAgentRecovery('hosted');
            } else {
                $this->server->signalTimeMs = 130000;
                if ($behindRt) {
                    $recoveries = new ReflectionProperty(WorkerServer::class, 'agentRecoveries')->getValue($this->server);
                    $recoveries['hosted']->timer->armAt(0.0);
                    $this->pump();
                    self::assertSame([[1, 'retry', 'hosted', 'not_delivered', null]], $this->server->outcomes);
                }
            }
            if ($behindRt) {
                $replacement->rtSyncStream()->releaseWaiting();
            }
            while ($replacement->hasPendingWrite()) {
                $replacement->write();
            }
            self::assertSame("fix\nsuffix\n", socket_read($peer, 8192));
            $this->server->dropClient($replacement);
            self::assertSame([[1, 'retry', 'hosted', 'not_delivered', null]], $this->server->outcomes);
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    public function testOneAcceptedRetryByteSurvivesItsDeadlineAndPlacementRefusal(): void
    {
        $this->server->requestStart('hosted');
        $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $this->sendNote('retry');
        [$replacement, $peer] = $this->replaceHostedWorker();
        try {
            $this->pump();
            $replacement->write();
            socket_read($peer, 8192);
            socket_write($peer, (new WorkerAgentStartedDTO('hosted', 'hosted'))->toJson() . "\n");
            $replacement->read();
            $replacement->writeLimit = 1;
            $replacement->write();
            self::assertSame('{', socket_read($peer, 8192));
            $this->server->signalTimeMs = 130000;
            $this->server->refuseAgentRecovery('hosted');
            $replacement->writeLimit = null;
            $replacement->write();
            $frame = WorkerDTO::factoryWorkerDTO('{' . trim(socket_read($peer, 8192)));
            self::assertSame(1, $frame->deliveryId);
            socket_write($peer, (new WorkerAgentSignalOutcomeDTO(1, DeliveryOutcome::Done))->toJson() . "\n");
            $replacement->read();
            $this->server->dropClient($replacement);
            self::assertSame([[1, 'retry', 'hosted', 'done', null]], $this->server->outcomes);
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    public function testLossOfAStartedReplacementKeepsTheOldAndNewSignalInOrder(): void
    {
        $this->server->requestStart('hosted');
        $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $this->sendNote('A');
        $work = [];
        $this->server->setDeliveryCleanup(new DeliveryCleanup(static function (Generator $effect) use (&$work): void {
            $work[] = $effect;
        }));
        [$replacement, $peer] = $this->replaceHostedWorker();
        try {
            $this->server->requestStart('hosted');
            socket_write($peer, (new WorkerAgentStartedDTO('hosted', 'hosted'))->toJson() . "\n");
            socket_shutdown($peer, 1);
            $replacement->read();
            self::assertTrue($replacement->isDeparting());
            self::assertTrue($this->roster->isAgentStarted('hosted'));
            ++$this->server->signalTimeMs;
            $this->sendNote('B');
            while ($work !== []) {
                foreach (array_shift($work) as $_) {
                }
            }
            self::assertSame([], $this->server->outcomes);
            self::assertSame($replacement, $this->roster->getAgent('hosted')->getWorkerClient());

            Hilos::$sr = new SignalRouter();
            $this->roster->queueLastWorkerWrite();
            $write = Hilos::$sr->getNextQueuedSignal()?->data;
            self::assertInstanceOf(RtSyncCreatedSignalData::class, $write);
            $child = $this->server->children[1];
            $child->running = false;
            ($child->observeChild)();
            $this->server->dropClient($replacement);
            $this->pump();
            [$next, $nextPeer] = $this->registerWorker();
            try {
                self::assertFalse($this->roster->isAgentStarted('hosted'));
                $next->write();
                self::assertStringNotContainsString(AgentStartDTO::MESSAGE_TYPE, socket_read($nextPeer, 8192));
                RtSyncStreamSettle::settle($write, true);
                while ($work !== []) {
                    foreach (array_shift($work) as $_) {
                    }
                }
                $this->pump();
                self::assertSame($next, $this->roster->getAgent('hosted')->getWorkerClient());
                socket_write($nextPeer, (new WorkerAgentStartedDTO('hosted', 'hosted'))->toJson() . "\n");
                $next->read();
                while ($work !== [] || $next->hasPendingWrite()) {
                    if ($work !== []) {
                        foreach (array_shift($work) as $_) {
                        }
                    }
                    $next->write();
                }
                $frames = array_filter(array_map(WorkerDTO::factoryWorkerDTO(...), explode("\n", trim(socket_read($nextPeer, 8192)))),
                    static fn ($frame) => $frame instanceof DaemonAgentMessageDTO);
                self::assertSame([1, 2], array_column($frames, 'deliveryId'));
                self::assertSame([130000, 130001], array_column($frames, 'deadlineAtMs'));
                self::assertSame([], $this->server->outcomes);
            } finally {
                $next->close();
                socket_close($nextPeer);
            }
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    public function testASecondUnwrittenLossRequestsFreshPolicyPlacement(): void
    {
        [$master, $placement] = $this->startManagedPolicy();
        $this->sendNote('A', 'policy');
        $this->roster->queueLastWorkerWrite();
        $write = Hilos::$sr->getNextQueuedSignal()?->data;
        self::assertInstanceOf(RtSyncCreatedSignalData::class, $write);
        [$second, $peer] = $this->replaceHostedWorker();
        try {
            $master->dispatch();
            self::assertFalse($this->roster->isAgentStarted('policy'));
            $second->write();
            self::assertStringNotContainsString(AgentStartDTO::MESSAGE_TYPE, socket_read($peer, 8192));
            RtSyncStreamSettle::settle($write, true);
            $this->pump();
            $master->dispatch();
            socket_write($peer, (new WorkerAgentStartedDTO('policy', 'policy'))->toJson() . "\n");
            $second->read();
            self::assertTrue($this->roster->isAgentStarted('policy'));
            $second->write();
            socket_read($peer, 8192);
            $master->dispatch();
            self::assertTrue($second->hasPendingWrite());
            self::assertTrue(socket_set_option($second->getSocket(), SOL_SOCKET, SO_SNDBUF, 4096));
            $filler = new PlainSocketTransport($second->getSocket());
            $bytes = str_repeat('f', 65536);
            while ($filler->write($bytes) > 0) {
            }
            $second->write();
            self::assertSame(0, $second->lastWrite);
            ++$this->server->signalTimeMs;
            $this->sendNote('B', 'policy');
            $master->dispatch();
            $this->closeExitedWorker($second, $peer, $this->server->children[1]);
            self::assertNull($placement->registry()->get('policy'));
            $this->pump();
            [$third, $thirdPeer] = $this->registerWorker();
            try {
                $master->dispatch();
                self::assertSame('leader', $placement->registry()->get('policy')?->nodeId);
                socket_write($thirdPeer, (new WorkerAgentStartedDTO('policy', 'policy'))->toJson() . "\n");
                $third->read();
                $master->dispatch();
                $third->write();
                $master->dispatch();
                $third->write();
                $frames = array_values(array_filter(array_map(WorkerDTO::factoryWorkerDTO(...),
                    explode("\n", trim(socket_read($thirdPeer, 8192)))), static fn ($frame) => $frame instanceof DaemonAgentMessageDTO));
                self::assertSame(['A', 'B'], array_map(static fn ($frame) => $frame->signal->signalName->getName(), $frames));
                self::assertSame([1, 2], array_column($frames, 'deliveryId'));
                self::assertSame([130000, 130001], array_column($frames, 'deadlineAtMs'));
                foreach ($frames as $frame) {
                    socket_write($thirdPeer, (new WorkerAgentSignalOutcomeDTO($frame->deliveryId, DeliveryOutcome::Done))->toJson() . "\n");
                }
                $third->read();
                $this->server->dropClient($third);
                $master->dispatch();
                self::assertSame([[1, 'A', 'policy', 'done', null], [2, 'B', 'policy', 'done', null]], $this->server->outcomes);
                self::assertFalse($this->server->hasPendingAgentOutcomes());
            } finally {
                $third->close();
                socket_close($thirdPeer);
            }
        } finally {
            $second->close();
            socket_close($peer);
        }
    }

    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    public function testPolicySignalsWaitForThePeerStopAndTheWorkerReport(bool $expire, bool $released): void
    {
        [$master, $placement, $mesh] = $this->startManagedPolicy();
        $first = $placement->confirmedLocalWorkerOrder('policy');
        self::assertNotNull($first);
        $mesh->holdRtWritesAnswered = true;
        $this->sendNote('A', 'policy');
        $this->roster->queueLastWorkerWrite();
        $write = Hilos::$sr->getNextQueuedSignal()->data;
        [$replacement, $peer] = $this->replaceHostedWorker();
        try {
            $master->dispatch();
            self::assertNull($this->roster->getAgent('policy'));
            self::assertSame([], $mesh->heldRtWritesAnswered);
            RtSyncStreamSettle::settle($write, true);
            self::assertCount(1, $mesh->heldRtWritesAnswered);
            if (!$expire) {
                Hilos::$sr->queueSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                    new SignalName('routed-policy'), new AgentSignalData(new SystemSignalDTO('B')));
            }
            $master->dispatch();
            self::assertNull($placement->localPlacementId('policy'));
            self::assertNull($this->roster->getAgent('policy'));
            self::assertSame($expire ? 0 : 1, $master->agentSignalHolds()->getParkedCount());
            $replacement->write();
            self::assertStringNotContainsString(AgentStartDTO::MESSAGE_TYPE, socket_read($peer, 8192));
            if ($expire) {
                $this->server->signalTimeMs = 130000;
                $recoveries = new ReflectionProperty(WorkerServer::class, 'agentRecoveries')->getValue($this->server);
                $recoveries['policy']->timer->armAt(0.0);
                $this->loop->tick();
                self::assertSame([], $this->server->outcomes);
                $master->dispatch();
                self::assertSame([[1, 'A', 'policy', 'not_delivered', null]], $this->server->outcomes);
            }
            $mesh->releaseRtWritesAnswered();
            self::assertNull($placement->localPlacementId('policy'));
            $master->dispatch();
            if ($expire) {
                self::assertNull($this->roster->getAgent('policy'));
                $replacement->write();
                $bytes = (string)socket_read($peer, 8192);
                foreach (array_filter(explode("\n", trim($bytes))) as $line) {
                    $frame = WorkerDTO::factoryWorkerDTO($line);
                    if ($frame instanceof AgentStartDTO) {
                        self::assertNotSame('policy', $frame->agentId);
                    }
                }
                self::assertStringNotContainsString(DaemonAgentMessageDTO::MESSAGE_TYPE, $bytes);
                self::assertFalse($this->server->hasPendingAgentOutcomes());
                return;
            }
            $order = $placement->localPlacementId('policy');
            self::assertNotNull($order);
            self::assertTrue($first->precedes($order));
            self::assertNull($placement->confirmedLocalWorkerOrder('policy'));
            $replacement->write();
            $start = trim(socket_read($peer, 8192));
            self::assertInstanceOf(AgentStartDTO::class, WorkerDTO::factoryWorkerDTO($start));
            socket_write($peer, (new WorkerAgentStartedDTO('policy', 'policy'))->toJson() . "\n");
            $replacement->read();
            if ($released) {
                $holds = $master->agentSignalHolds();
                $holds->release($holds->getWatermark());
                self::assertTrue($holds->hasReleased());
            }
            ++$this->server->signalTimeMs;
            $master->sendToAgent('policy', null, 'C', new SystemSignalDTO('C'));
            for ($i = 0; $i < 4; ++$i) {
                $master->dispatch();
                $replacement->write();
            }
            $frames = array_map(WorkerDTO::factoryWorkerDTO(...), explode("\n", trim(socket_read($peer, 8192))));
            self::assertSame([1, 2, 3], array_column($frames, 'deliveryId'));
            self::assertSame([130000, 130001, 130001], array_column($frames, 'deadlineAtMs'));
            self::assertSame(['A', 'routed-policy', 'C'], array_map(static fn ($frame) => $frame->signal->signalName->getName(), $frames));
            self::assertSame([], $this->server->outcomes);
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    public function testADirectSignalStillAsksAfterTheOldDeliveryExpiresAtThePeerBarrier(): void
    {
        [$master, $placement, $mesh] = $this->startManagedPolicy(follower: true);
        $placement->requirePlacement('policy', null);
        $ask = $mesh->sent[array_key_last($mesh->sent)][1];
        self::assertInstanceOf(PeerPlacementRequestDTO::class, $ask);
        $mesh->answerRequest($ask, PeerPlacementVerdictDTO::placed('policy', null, 'follower'));
        $mesh->sent = [];
        $mesh->holdRtWritesAnswered = true;
        $this->sendNote('A', 'policy');
        [$replacement, $peer] = $this->replaceHostedWorker();
        try {
            $master->dispatch();
            $master->sendToAgent('policy', null, 'B', new SystemSignalDTO('hello'));
            self::assertSame(1, $master->agentSignalHolds()->getParkedCount());
            $this->server->signalTimeMs = 130000;
            $recoveries = new ReflectionProperty(WorkerServer::class, 'agentRecoveries')->getValue($this->server);
            $recoveries['policy']->timer->armAt(0.0);
            $this->loop->tick();
            $master->dispatch();
            self::assertSame([[1, 'A', 'policy', 'not_delivered', null]], $this->server->outcomes);
            self::assertSame([], $mesh->sent);
            $mesh->releaseRtWritesAnswered();
            $master->dispatch();
            $asks = array_values(array_filter(array_column($mesh->sent, 1), static fn ($frame) => $frame instanceof PeerPlacementRequestDTO));
            self::assertCount(1, $asks);
            self::assertNull($this->roster->getAgent('policy'));
            PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('policy', null, new PlacementId('leader', 7, 2)));
            socket_write($peer, (new WorkerAgentStartedDTO('policy', 'policy'))->toJson() . "\n");
            $replacement->read();
            $master->dispatch();
            $replacement->write();
            $frames = array_values(array_filter(array_map(WorkerDTO::factoryWorkerDTO(...),
                explode("\n", trim(socket_read($peer, 8192)))), static fn ($frame) => $frame instanceof DaemonAgentMessageDTO));
            self::assertCount(1, $frames);
            self::assertSame('B', $frames[0]->signal->signalName->getName());
            self::assertSame(2, $frames[0]->deliveryId);
            self::assertSame(160000, $frames[0]->deadlineAtMs);
            self::assertSame(0, $master->agentSignalHolds()->getParkedCount());
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    #[TestWith([null, false, false])]
    #[TestWith([null, false, true])]
    #[TestWith(['next', false, false])]
    #[TestWith(['other', false, false])]
    #[TestWith(['other', true, false])]
    #[TestWith(['next', false, false, PlacementState::Placing])]
    #[TestWith(['other', true, false, PlacementState::Placing])]
    #[TestWith(['next', false, false, PlacementState::Started])]
    #[TestWith([null, false, false, null, true])]
    public function testReplacedPlacementRenewsTheOriginalSignalDemand(
        ?string $host, bool $replyFirst, bool $onlyHold, ?PlacementState $newAssignment = null, bool $firstStopped = false,
    ): void
    {
        [$master, $placement, $mesh] = $this->startManagedPolicy(follower: true);
        $master->mesh = $this->createStub(AgentSignalMesh::class);
        $forwarded = [];
        $master->mesh->method('sendSignalToNode')->willReturnCallback(static function (
            string $node, string $type, ?string $index, SignalDTO $signal,
        ) use (&$forwarded): bool {
            $forwarded[] = [$node, $signal->signalName->getName()];
            return true;
        });
        $this->sendNote('A', 'policy');
        ++$this->server->signalTimeMs;
        $this->sendNote('B', 'policy');
        $view = static function (
            int $revision, ?string $node, PlacementId $order, PlacementState $state = PlacementState::Started, bool $started = false,
        ) use ($placement): void {
            $record = new PlacementRecord('policy', null, $node ?? 'other', $state, placementId: $order, workerStarted: $started);
            PlacementTopicsFixture::receiveView($placement, 'leader', new PlacementView('leader',
                $node === null ? [] : [$node => [new PeerPlacedAgentEntry('policy', null)]],
                new PlacementSnapshot('leader', 7, $revision, [$record])));
        };
        if (!$firstStopped) {
            $view(1, 'other', new PlacementId('leader', 6, 1));
        }
        [$replacement, $peer] = $this->replaceHostedWorker();
        try {
            $master->dispatch();
            $asks = static fn (): array => array_values(array_filter(array_column($mesh->sent, 1),
                static fn ($frame) => $frame instanceof PeerPlacementRequestDTO));
            self::assertCount(1, $asks());
            $master->sendToAgent('policy', null, 'C', new SystemSignalDTO('C'));
            $master->dispatch();
            self::assertSame(1, $master->agentSignalHolds()->getParkedCount());
            if ($onlyHold) {
                $this->server->signalTimeMs = 130001;
                $this->server->wakeAgentRecovery('policy');
                $master->dispatch();
                self::assertSame([[1, 'A', 'policy', 'not_delivered', null], [2, 'B', 'policy', 'not_delivered', null]], $this->server->outcomes);
            }
            $announcement = PeerPlacementVerdictDTO::placed('policy', null, 'other');
            if ($replyFirst) {
                $mesh->answerRequest($asks()[0], $announcement);
                $master->dispatch();
                self::assertCount(1, $asks());
            }
            $order = new PlacementId('leader', $newAssignment === null ? 6 : 7, 2);
            $alreadyStarted = $newAssignment === PlacementState::Started;
            $view(2, $host, $order, $host === null ? PlacementState::Stopped : ($newAssignment ?? PlacementState::Started), $alreadyStarted);
            if (!$replyFirst) {
                if (!$alreadyStarted) {
                    $master->dispatch();
                }
                self::assertCount(1, $asks());
                $mesh->answerRequest($asks()[0], $announcement);
                self::assertSame($host, $placement->locate('policy', null)->nodeId);
            }
            $master->dispatch();
            if (!$alreadyStarted) {
                self::assertSame([], $forwarded);
                self::assertSame(1, $master->agentSignalHolds()->getParkedCount());
            }
            if ($newAssignment !== null) {
                self::assertCount(1, $asks());
                if (!$alreadyStarted) {
                    self::assertSame([], $this->server->outcomes);
                    $view(3, $host, $order, started: true);
                    $master->dispatch();
                }
                self::assertSame([[$host, 'C']], $forwarded);
                self::assertSame([[1, 'A', 'policy', 'not_delivered', null], [2, 'B', 'policy', 'not_delivered', null]], $this->server->outcomes);
                return;
            }
            self::assertCount(2, $asks());
            self::assertNotSame($asks()[0], $asks()[1]);
            PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('policy', null, new PlacementId('leader', 7, 2)));
            socket_write($peer, (new WorkerAgentStartedDTO('policy', 'policy'))->toJson() . "\n");
            $replacement->read();
            for ($i = 0; $i < 4; ++$i) {
                $master->dispatch();
                $replacement->write();
            }
            $frames = array_values(array_filter(array_map(WorkerDTO::factoryWorkerDTO(...),
                explode("\n", trim(socket_read($peer, 8192)))), static fn ($frame) => $frame instanceof DaemonAgentMessageDTO));
            self::assertSame($onlyHold ? ['C'] : ['A', 'B', 'C'], array_map(static fn ($frame) => $frame->signal->signalName->getName(), $frames));
            self::assertSame($onlyHold ? [3] : [1, 2, 3], array_column($frames, 'deliveryId'));
            self::assertSame($onlyHold ? [160001] : [130000, 130001, 130001], array_column($frames, 'deadlineAtMs'));
            self::assertSame([], $forwarded);
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    #[TestWith(['refused'])]
    #[TestWith(['behind RT'])]
    #[TestWith(['zero bytes'])]
    #[TestWith(['one byte'])]
    #[TestWith(['moved'])]
    #[TestWith(['ahead of view'])]
    #[TestWith(['lost ahead of view'])]
    #[TestWith(['moved after loss'])]
    #[TestWith(['moved before local Started'])]
    #[TestWith(['announced start'])]
    #[TestWith(['announced request replaced'])]
    #[TestWith(['announced order replaced'])]
    #[TestWith(['announced waits finish'])]
    #[TestWith(['announced FIFO finishes last'])]
    #[TestWith(['waits finish before Started'])]
    #[TestWith(['announced host disappears'])]
    #[TestWith(['announced authority changes'])]
    #[TestWith(['hold after head expires'])]
    #[TestWith(['equal remote'])]
    #[TestWith(['incomparable remote'])]
    #[TestWith(['loss during remote placing'])]
    #[TestWith(['verdict during remote placing'])]
    #[TestWith(['refused before view'])]
    #[TestWith(['head expires before verdict'])]
    #[TestWith(['replaced expiry'])]
    #[TestWith(['superseded ask'])]
    #[TestWith(['accepted verdict'])]
    #[TestWith(['new authority'])]
    #[TestWith(['new local order'])]
    #[TestWith(['new worker before verdict'])]
    #[TestWith(['new worker after verdict'])]
    #[TestWith(['new local order between portions'])]
    public function testFollowerRecoveryUsesTheReportedOrderAheadOfTheView(string $ending): void
    {
        [$master, $placement, $mesh] = $this->startManagedPolicy(follower: true);
        $lossBehindView = !in_array($ending, ['refused', 'behind RT', 'zero bytes', 'one byte', 'moved', 'ahead of view'], true);
        $mesh->holdRtWritesAnswered = true;
        $this->sendNote('A', 'policy');
        $this->roster->queueLastWorkerWrite();
        $write = Hilos::$sr->getNextQueuedSignal()->data;
        [$replacement, $peer] = $this->replaceHostedWorker();
        $asks = static fn (): array => array_values(array_filter(array_column($mesh->sent, 1),
            static fn ($frame) => $frame instanceof PeerPlacementRequestDTO && $frame->agentIndex === null));
        try {
            $master->dispatch();
            self::assertSame([], $asks());
            RtSyncStreamSettle::settle($write, true);
            $master->dispatch();
            self::assertSame([], $asks());
            $mesh->releaseRtWritesAnswered();
            self::assertSame([], $asks());
            $master->dispatch();
            self::assertCount(1, $asks());
            $mesh->answerRequest($asks()[0], PeerPlacementVerdictDTO::notPlaced('policy', null,
                PlacementState::Unplaced, 'no room'));
            self::assertSame([], $this->server->outcomes);
            if ($ending === 'refused') {
                $master->dispatch();
                self::assertSame([[1, 'A', 'policy', 'not_delivered', null]], $this->server->outcomes);
                self::assertNull($this->roster->getAgent('policy'));
                return;
            }
            $order = new PlacementId('leader', 7, 2);
            PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('policy', null, $order));
            $master->dispatch();
            $replacement->write();
            $prefix = socket_read($peer, 8192);
            self::assertStringContainsString(AgentStartDTO::MESSAGE_TYPE, $prefix);
            self::assertStringNotContainsString(DaemonAgentMessageDTO::MESSAGE_TYPE, $prefix);
            if ($ending === 'behind RT') {
                $replacement->setRtSyncStreamWake(static function (): void {});
                $replacement->rtSyncStream()->send(new RtSyncCreatedSignalData('notes', 'one', ['text' => 'hello']));
            }
            socket_write($peer, (new WorkerAgentStartedDTO('policy', 'policy'))->toJson() . "\n");
            $replacement->read();
            self::assertTrue($order->equals($placement->confirmedLocalWorkerOrder('policy')));
            $master->dispatch();
            self::assertSame([], $this->server->outcomes);
            if ($ending === 'one byte') {
                $replacement->writeLimit = 1;
                $replacement->write();
                self::assertSame(1, $replacement->lastWrite);
                $replacement->writeLimit = null;
            } elseif ($ending === 'zero bytes' || $lossBehindView) {
                self::assertTrue(socket_set_option($replacement->getSocket(), SOL_SOCKET, SO_SNDBUF, 4096));
                $filler = new PlainSocketTransport($replacement->getSocket());
                $bytes = str_repeat('f', 65536);
                $filled = 0;
                while (($written = $filler->write($bytes)) > 0) {
                    $filled += $written;
                }
                $replacement->write();
                self::assertSame(0, $replacement->lastWrite);
                while ($filled > 0) {
                    $chunk = socket_read($peer, $filled);
                    self::assertIsString($chunk);
                    self::assertNotSame('', $chunk);
                    $filled -= strlen($chunk);
                }
            }
            $olderView = $ending === 'ahead of view' || $lossBehindView;
            $node = $olderView || $ending === 'moved' ? 'other' : 'follower';
            $publishedOrder = $olderView ? new PlacementId('leader', 6, 1)
                : ($ending === 'moved' ? new PlacementId('leader', 7, 3) : $order);
            $state = in_array($ending, ['loss during remote placing', 'verdict during remote placing'], true)
                ? PlacementState::Placing : PlacementState::Started;
            PlacementTopicsFixture::receiveView($placement, 'leader',
                new PlacementView('leader', [$node => [new PeerPlacedAgentEntry('policy', null)]],
                new PlacementSnapshot('leader', 7, 1, [new PlacementRecord('policy', null, $node, $state,
                    placementId: $publishedOrder, workerStarted: $state === PlacementState::Started)])));
            if ($lossBehindView) {
                $this->assertFollowerLossBehindView($master, $placement, $mesh, $replacement, $peer, $asks, $ending);
                return;
            }
            if ($ending === 'ahead of view') {
                $master->sendToAgent('policy', null, 'B', new SystemSignalDTO('hello'));
                $replacement->write();
                $master->dispatch();
                $replacement->write();
                $frames = array_map(WorkerDTO::factoryWorkerDTO(...), explode("\n", trim(socket_read($peer, 8192))));
                self::assertSame(['A', 'B'], array_map(static fn ($frame) => $frame->signal->signalName->getName(), $frames));
                self::assertCount(1, $asks());
                return;
            }
            if ($ending !== 'moved') {
                $placement->noteNodeOffline('leader', 1000.0);
            }
            self::assertNull($placement->confirmedLocalWorkerOrder('policy'));
            $replacement->rtSyncStream()->releaseWaiting();
            $replacement->write();
            self::assertSame([], $this->server->outcomes);
            $master->dispatch();
            if ($ending === 'one byte') {
                $frame = WorkerDTO::factoryWorkerDTO(trim(socket_read($peer, 8192)));
                self::assertSame(1, $frame->deliveryId);
                socket_write($peer, (new WorkerAgentSignalOutcomeDTO(1, DeliveryOutcome::Done))->toJson() . "\n");
                $replacement->read();
            } else {
                self::assertFalse(socket_read($peer, 8192));
                if ($ending !== 'moved') {
                    self::assertSame([], $this->server->outcomes, 'Isolation still has its grace to readopt this worker');
                    $placement->tick(1006.0);
                    $master->dispatch();
                    self::assertSame([[1, 'A', 'policy', 'not_delivered', null]], $this->server->outcomes);
                }
            }
            $this->server->dropClient($replacement);
            $master->dispatch();
            self::assertSame([[1, 'A', 'policy', $ending === 'one byte' ? 'done' : 'not_delivered', null]], $this->server->outcomes);
            self::assertCount(1, $asks());
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    /**
     * @param SilentWorkerDeliveryMaster $master Live owner of dispatch and worker-loss effects
     * @param ClusterPlacement $placement Follower still showing the older remote worker
     * @param FakePlacementMesh $mesh Peer acknowledgements controlled separately from local RT
     * @param SilentWorkerClient $replacement Started worker whose write accepted zero bytes
     * @param Socket $peer Worker side of the departing IPC
     * @param Closure(): array $asks Actual on-demand requests sent to the leader
     * @param string $ending Placement sequence after the second loss
     */
    private function assertFollowerLossBehindView(
        SilentWorkerDeliveryMaster $master, ClusterPlacement $placement, FakePlacementMesh $mesh,
        SilentWorkerClient $replacement, Socket $peer, Closure $asks, string $ending,
    ): void {
        if ($ending === 'new local order between portions') {
            for ($id = 2; $id <= 96; ++$id) {
                $this->sendNote('queued-' . $id, 'policy');
            }
        }
        $this->roster->queueLastWorkerWrite();
        $lastWrite = Hilos::$sr->getNextQueuedSignal()->data;
        $this->closeExitedWorker($replacement, $peer, $this->server->children[1]);
        ++$this->server->signalTimeMs;
        if ($ending !== 'hold after head expires') {
            $master->sendToAgent('policy', null, 'B', new SystemSignalDTO('B'));
        }
        $master->dispatch();
        self::assertCount(1, $asks());
        self::assertSame([], $this->server->outcomes);
        self::assertSame($ending === 'hold after head expires' ? 0 : 1, $master->agentSignalHolds()->getParkedCount());
        RtSyncStreamSettle::settle($lastWrite, true);
        $master->dispatch();
        self::assertCount(1, $asks());
        $mesh->releaseRtWritesAnswered();
        $master->dispatch();
        self::assertCount(2, $asks());
        $refusal = PeerPlacementVerdictDTO::notPlaced('policy', null, PlacementState::Unplaced, 'no room');
        if ($ending === 'head expires before verdict' || $ending === 'replaced expiry') {
            $this->server->signalTimeMs = 130000;
            $this->server->wakeAgentRecovery('policy');
            $master->dispatch();
            self::assertSame([[1, 'A', 'policy', 'not_delivered', null]], $this->server->outcomes);
            self::assertFalse($this->server->hasPendingAgentOutcomes());
            self::assertSame(1, $master->agentSignalHolds()->getParkedCount());
            $now = hrtime(true) / 1e9 + 10.0;
            new ReflectionProperty(ClusterPlacement::class, 'tickNow')->setValue($placement, $now);
            $placement->tick($now);
            self::assertNull($placement->onDemandRetryAt('policy'));
            $placement->requirePlacement('policy', null);
            self::assertCount(2, $asks(), 'The peer request survives both the IPC head and the former ask window');
            if ($ending === 'replaced expiry') {
                $mesh->completeRequest($asks()[1], new PeerRequestOutcome(DeliveryOutcome::Unknown));
                $oldPause = $placement->onDemandRetryAt('policy');
                self::assertNotNull($oldPause);
                $placement->invalidateOnDemandAsk('policy');
                $replacementBasis = $placement->requirePlacement('policy', null, admittedOrder: new PlacementId('leader', 7, 2));
                self::assertNotNull($replacementBasis);
                self::assertCount(3, $asks());
                $mesh->answerRequest($asks()[1], $refusal);
                $placement->tick($oldPause);
                self::assertTrue($replacementBasis->isCurrent());
                self::assertNull($placement->onDemandRetryAt('policy'));
                $mesh->completeRequest($asks()[2], new PeerRequestOutcome(DeliveryOutcome::Expired));
                self::assertFalse($replacementBasis->isCurrent());
                self::assertSame(1, $master->agentSignalHolds()->getParkedCount());
                return;
            }
            $mesh->answerRequest($asks()[1], $refusal);
            $master->dispatch();
            self::assertSame(0, $master->agentSignalHolds()->getParkedCount());
            self::assertSame(['B'], $master->unreachable);
            self::assertCount(2, $asks());
            self::assertSame([[1, 'A', 'policy', 'not_delivered', null]], $this->server->outcomes);
            return;
        }
        if ($ending === 'refused before view') {
            $placement->requirePlacement('policy', 'room');
            $roomAsk = $mesh->sent[array_key_last($mesh->sent)][1];
            self::assertInstanceOf(PeerPlacementRequestDTO::class, $roomAsk);
            $mesh->answerRequest($roomAsk, PeerPlacementVerdictDTO::notPlaced('policy', 'room',
                PlacementState::Unplaced, 'no room'));
            $mesh->answerRequest($asks()[0], $refusal);
            $master->dispatch();
            self::assertSame([], $this->server->outcomes);
            self::assertSame(1, $master->agentSignalHolds()->getParkedCount());
            $older = new PlacementRecord('policy', null, 'other', PlacementState::Started,
                placementId: new PlacementId('leader', 6, 1), workerStarted: true);
            $entries = [new PeerPlacedAgentEntry('policy', null)];
            $room = new PlacementRecord('policy', 'room', 'other', PlacementState::Started,
                placementId: new PlacementId('leader', 7, 3), workerStarted: true);
            PlacementTopicsFixture::receiveView($placement, 'leader', new PlacementView('leader',
                ['other' => [...$entries, new PeerPlacedAgentEntry('policy', 'room')]],
                new PlacementSnapshot('leader', 7, 2, [$older, $room])));
            PlacementTopicsFixture::receiveView($placement, 'leader', new PlacementView('leader',
                ['other' => $entries], new PlacementSnapshot('leader', 7, 3, [$older])));
            $master->dispatch();
            self::assertCount(2, $asks(), 'A change to another agent preserves the pending request');
            $mesh->answerRequest($asks()[1], $refusal);
            self::assertSame([], $this->server->outcomes);
            $master->noteSignalPlacementFact('policy');
            PlacementTopicsFixture::receiveView($placement, 'leader', new PlacementView('leader',
                ['other' => $entries], new PlacementSnapshot('leader', 7, 4, [$older])));
            $master->dispatch();
            self::assertSame([[1, 'A', 'policy', 'not_delivered', null]], $this->server->outcomes);
            self::assertSame(0, $master->agentSignalHolds()->getParkedCount());
            self::assertCount(2, $asks());
            self::assertFalse($this->server->hasPendingAgentOutcomes());
            return;
        }
        if ($ending === 'verdict during remote placing') {
            $mesh->answerRequest($asks()[1], $refusal);
            PlacementTopicsFixture::receiveView($placement, 'leader',
                new PlacementView('leader', ['other' => [new PeerPlacedAgentEntry('policy', null)]],
                new PlacementSnapshot('leader', 7, 2, [new PlacementRecord('policy', null, 'other', PlacementState::Started,
                    placementId: new PlacementId('leader', 6, 1), workerStarted: true)])));
            $master->dispatch();
            self::assertSame([], $this->server->outcomes);
            self::assertSame(1, $master->agentSignalHolds()->getParkedCount());
            self::assertTrue($this->server->hasPendingAgentOutcomes());
            return;
        }
        if ($ending === 'new worker before verdict' || $ending === 'new worker after verdict') {
            if ($ending === 'new worker after verdict') {
                $mesh->answerRequest($asks()[1], $refusal);
            }
            PlacementTopicsFixture::receiveView($placement, 'leader',
                new PlacementView('leader', ['other' => [new PeerPlacedAgentEntry('policy', null)]],
                new PlacementSnapshot('leader', 7, 2, [new PlacementRecord('policy', null, 'other', PlacementState::Started,
                    placementId: new PlacementId('leader', 7, 3), workerStarted: true)])));
            PlacementTopicsFixture::receiveView($placement, 'leader', new PlacementView('leader', [], new PlacementSnapshot('leader', 7, 3, [])));
            if ($ending === 'new worker before verdict') {
                $mesh->answerRequest($asks()[1], $refusal);
            }
            $master->dispatch();
            self::assertSame([], $this->server->outcomes);
            self::assertSame(1, $master->agentSignalHolds()->getParkedCount());
            self::assertTrue($this->server->hasPendingAgentOutcomes());
            return;
        }
        if ($ending === 'superseded ask' || $ending === 'accepted verdict') {
            $accepted = $ending === 'accepted verdict';
            if ($accepted) {
                $mesh->answerRequest($asks()[1], $refusal);
            } else {
                $this->observeMaster('leader', 8);
                PlacementTopicsFixture::recognize($placement, 'leader', 8);
                $older = new PlacementRecord('policy', null, 'other', PlacementState::Started,
                    placementId: new PlacementId('leader', 6, 1), workerStarted: true);
                PlacementTopicsFixture::receiveView($placement, 'leader', new PlacementView('leader',
                    ['other' => [new PeerPlacedAgentEntry('policy', null)]], new PlacementSnapshot('leader', 8, 1, [$older])));
            }
            $placement->requirePlacement('policy', null);
            self::assertCount(3, $asks());
            if (!$accepted) {
                $mesh->answerRequest($asks()[1], $refusal);
            }
            $decision = new DirectSignalDecision(null);
            $decision->finish(false);
            $later = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName('C'), new AgentSignalData(new SystemSignalDTO('C')));
            if ($accepted) {
                $this->server->reserveDirectSignal('policy', $later, $decision);
            }
            $this->server->wakeAgentRecovery('policy');
            $master->dispatch();
            self::assertCount(3, $asks());
            $firstOutcome = [[1, 'A', 'policy', 'not_delivered', null]];
            self::assertSame($accepted ? $firstOutcome : [], $this->server->outcomes);
            $mesh->answerRequest($asks()[2], $refusal);
            self::assertSame($accepted ? $firstOutcome : [], $this->server->outcomes);
            $master->dispatch();
            self::assertSame($accepted ? $firstOutcome : [], $this->server->outcomes);
            self::assertSame($accepted ? 0 : 1, $master->agentSignalHolds()->getParkedCount());
            self::assertTrue($this->server->hasPendingAgentOutcomes());
            self::assertCount(4, $asks());
            $master->dispatch();
            self::assertCount(4, $asks());
            $mesh->answerRequest($asks()[3], $refusal);
            if (!$accepted) {
                $this->server->reserveDirectSignal('policy', $later, $decision);
                $master->dispatch();
                self::assertSame($firstOutcome, $this->server->outcomes);
                self::assertTrue($this->server->hasPendingAgentOutcomes());
                self::assertCount(5, $asks());
                $mesh->answerRequest($asks()[4], $refusal);
            }
            $master->dispatch();
            self::assertSame([...$firstOutcome, [2, 'C', 'policy', 'not_delivered', null]], $this->server->outcomes);
            self::assertFalse($this->server->hasPendingAgentOutcomes());
            self::assertCount($accepted ? 4 : 5, $asks());
            return;
        }
        if ($ending === 'new authority') {
            $mesh->answerRequest($asks()[1], $refusal);
            $mesh->linked[] = 'next';
            $this->observeMaster('next', 8);
            PlacementTopicsFixture::recognize($placement, 'next', 8);
            $master->dispatch();
            self::assertSame([], $this->server->outcomes);
            self::assertSame(1, $master->agentSignalHolds()->getParkedCount());
            self::assertSame(8, $asks()[2]->authorityTerm);
            return;
        }
        if (in_array($ending, ['announced start', 'announced host disappears', 'announced authority changes', 'hold after head expires',
            'equal remote', 'incomparable remote', 'announced request replaced', 'announced order replaced',
            'announced waits finish', 'announced FIFO finishes last', 'waits finish before Started'], true)) {
            $entries = ['other' => [new PeerPlacedAgentEntry('policy', null)]];
            $forwarded = [];
            $master->mesh = $this->createStub(AgentSignalMesh::class);
            $master->mesh->method('sendSignalToNode')->willReturnCallback(static function (
                string $node, string $type, ?string $index, SignalDTO $signal,
            ) use (&$forwarded): bool {
                $forwarded[] = [$node, $signal->signalName->getName()];
                return true;
            });
            $remote = new PlacementId('leader', 7, 3);
            $old = match ($ending) {
                'equal remote' => new PlacementId('leader', 7, 2),
                'incomparable remote' => new PlacementId('previous', 7, 3),
                default => new PlacementId('leader', 6, 1),
            };
            $record = new PlacementRecord('policy', null, 'other', PlacementState::Started, placementId: $old,
                workerStarted: in_array($ending, ['equal remote', 'incomparable remote'], true));
            PlacementTopicsFixture::receiveView($placement, 'leader',
                new PlacementView('leader', $entries, new PlacementSnapshot('leader', 7, 2, [$record])));
            $master->dispatch();
            self::assertSame([], $this->server->outcomes);
            if ($ending === 'hold after head expires') {
                $master->sendToAgent('policy', null, 'B', new SystemSignalDTO('B'));
            }
            $master->deliverSignalToAgent('policy', null, new SignalDTO(new SignalSource(SignalSource::DAEMON),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName('local'), new AgentSignalData(new SystemSignalDTO('local'))));
            if ($ending === 'hold after head expires') {
                $this->server->signalTimeMs = 130000;
                $this->server->wakeAgentRecovery('policy');
                $master->dispatch();
                self::assertFalse($this->server->hasPendingAgentOutcomes());
            }
            self::assertCount(2, $asks());
            $announcement = PeerPlacementVerdictDTO::placed('policy', null, 'other');
            $localOrder = new PlacementId('leader', 7, 2);
            if ($ending === 'waits finish before Started') {
                $holds = $master->agentSignalHolds();
                foreach ($holds->agentCandidates('policy') as $id) {
                    $holds->settle($id);
                }
                $this->server->signalTimeMs = 130000;
                $this->server->wakeAgentRecovery('policy');
                $master->dispatch();
                self::assertFalse($this->server->hasPendingAgentOutcomes());
                $mesh->answerRequest($asks()[1], $announcement);
                self::assertSame('other', $placement->locate('policy', null)->nodeId);
                self::assertFalse($placement->awaitsAnnouncedSignalStart('policy', $localOrder));
                return;
            }
            $mesh->answerRequest($asks()[1], $announcement);
            $expectedAsks = 2;
            if (in_array($ending, ['equal remote', 'incomparable remote'], true)) {
                self::assertFalse($placement->awaitsAnnouncedSignalStart('policy', $localOrder));
                $master->dispatch();
                self::assertCount(3, $asks());
                $mesh->answerRequest($asks()[2], PeerPlacementVerdictDTO::placed('policy', null, 'other'));
                $expectedAsks = 3;
            }
            for ($i = 0; $i < 4; ++$i) {
                $master->dispatch();
            }
            self::assertCount($expectedAsks, $asks());
            self::assertSame('other', $placement->locate('policy', null)->nodeId);
            self::assertTrue($placement->awaitsAnnouncedSignalStart('policy', $localOrder));
            self::assertFalse($placement->awaitsAnnouncedSignalStart('policy', $remote));
            Hilos::$sr->queueSignal(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                new SignalName('policy-page'), new WebSocketPageSubscribeSignalDTO('tab', 'policy-page'));
            $master->dispatch();
            self::assertCount($expectedAsks, $asks());
            self::assertSame(2, $master->agentSignalHolds()->getParkedCount());
            self::assertSame([['other', 'policy-page']], $forwarded);
            PlacementTopicsFixture::receiveView($placement, 'leader',
                new PlacementView('leader', $entries, new PlacementSnapshot('leader', 7, 3, [$record])));
            $master->dispatch();
            self::assertCount($expectedAsks, $asks());
            if ($ending === 'announced request replaced') {
                $placement->requirePlacement('policy', null);
                self::assertCount(3, $asks());
                $mesh->answerRequest($asks()[2], PeerPlacementVerdictDTO::placed('policy', null, 'other'));
                self::assertFalse($placement->awaitsAnnouncedSignalStart('policy', $localOrder));
                $master->dispatch();
                self::assertCount(4, $asks());
                return;
            }
            if ($ending === 'announced order replaced') {
                PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('policy', null, $remote));
                self::assertFalse($placement->awaitsAnnouncedSignalStart('policy', $localOrder));
                return;
            }
            if ($ending === 'announced waits finish' || $ending === 'announced FIFO finishes last') {
                if ($ending === 'announced waits finish') {
                    $this->server->signalTimeMs = 130000;
                    $this->server->wakeAgentRecovery('policy');
                    $master->dispatch();
                    self::assertTrue($placement->awaitsAnnouncedSignalStart('policy', $localOrder));
                }
                $holds = $master->agentSignalHolds();
                foreach ($holds->agentCandidates('policy') as $id) {
                    $holds->settle($id);
                }
                if ($ending === 'announced FIFO finishes last') {
                    self::assertTrue($placement->awaitsAnnouncedSignalStart('policy', $localOrder));
                    $this->server->signalTimeMs = 130000;
                    $this->server->wakeAgentRecovery('policy');
                    $master->dispatch();
                }
                self::assertSame([[1, 'A', 'policy', 'not_delivered', null]], $this->server->outcomes);
                self::assertFalse($placement->awaitsAnnouncedSignalStart('policy', $localOrder));
                Hilos::$sr->queueSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                    new SignalName('routed-policy'), new AgentSignalData(new SystemSignalDTO('fresh')));
                $master->dispatch();
                self::assertSame([['other', 'policy-page'], ['other', 'routed-policy']], $forwarded);
                self::assertSame(0, $holds->getParkedCount());
                return;
            }
            if ($ending === 'announced host disappears') {
                PlacementTopicsFixture::receiveView($placement, 'leader', new PlacementView('leader', [], new PlacementSnapshot('leader', 7, 4, [])));
                $master->dispatch();
                self::assertCount(3, $asks());
                return;
            }
            if ($ending === 'announced authority changes') {
                $mesh->linked[] = 'next';
                $this->observeMaster('next', 8);
                PlacementTopicsFixture::recognize($placement, 'next', 8);
                $master->dispatch();
                self::assertSame(8, $asks()[2]->authorityTerm);
                return;
            }
            $started = new PlacementRecord('policy', null, 'other', PlacementState::Started, placementId: $remote, workerStarted: true);
            PlacementTopicsFixture::receiveView($placement, 'leader',
                new PlacementView('leader', $entries, new PlacementSnapshot('leader', 7, 4, [$started])));
            $master->dispatch();
            self::assertSame([[1, 'A', 'policy', 'not_delivered', null]], $this->server->outcomes);
            self::assertSame(0, $master->agentSignalHolds()->getParkedCount());
            self::assertCount($expectedAsks, $asks());
            self::assertSame([['other', 'policy-page'], ['other', 'B']], $forwarded);
            PlacementTopicsFixture::receiveView($placement, 'leader',
                new PlacementView('leader', $entries, new PlacementSnapshot('leader', 7, 5, [$record])));
            Hilos::$sr->queueSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName('routed-policy'), new AgentSignalData(new SystemSignalDTO('fresh')));
            $master->dispatch();
            self::assertSame(['other', 'routed-policy'], $forwarded[2]);
            return;
        }
        if ($ending === 'moved after loss' || $ending === 'moved before local Started') {
            $forwarded = [];
            $master->mesh = $this->createStub(AgentSignalMesh::class);
            $master->mesh->method('sendSignalToNode')->willReturnCallback(static function (
                string $node, string $type, ?string $index, SignalDTO $signal,
            ) use (&$forwarded): bool {
                $forwarded[] = [$node, $signal->signalName->getName()];
                return true;
            });
            PlacementTopicsFixture::receiveView($placement, 'leader',
                new PlacementView('leader', ['other' => [new PeerPlacedAgentEntry('policy', null)]],
                new PlacementSnapshot('leader', 7, 2, [new PlacementRecord('policy', null, 'other', PlacementState::Started,
                    placementId: new PlacementId('leader', 7, 3), workerStarted: true)])));
            if ($ending === 'moved before local Started') {
                $mesh->answerRequest($asks()[1], PeerPlacementVerdictDTO::placed('policy', null, 'follower'));
            }
            $master->dispatch();
            self::assertSame([[1, 'A', 'policy', 'not_delivered', null]], $this->server->outcomes);
            self::assertSame([['other', 'B']], $forwarded);
            self::assertSame(0, $master->agentSignalHolds()->getParkedCount());
            self::assertCount(2, $asks());
            return;
        }
        $this->pump();
        [$third, $thirdPeer] = $this->registerWorker();
        try {
            if ($ending === 'new local order between portions') {
                $mesh->answerRequest($asks()[1], $refusal);
                $this->assertOrderBetweenRefusalPortions($master, $placement, $third, $thirdPeer);
                return;
            }
            if ($ending === 'new local order') {
                $mesh->answerRequest($asks()[1], $refusal);
            }
            PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('policy', null, new PlacementId('leader', 7, 3)));
            Hilos::$sr->queueSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName('routed-policy'), new AgentSignalData(new SystemSignalDTO('C')));
            $master->dispatch();
            self::assertSame(2, $master->agentSignalHolds()->getParkedCount());
            socket_write($thirdPeer, (new WorkerAgentStartedDTO('policy', 'policy'))->toJson() . "\n");
            $third->read();
            for ($i = 0; $i < 4; ++$i) {
                $master->dispatch();
                $third->write();
            }
            $frames = array_values(array_filter(array_map(WorkerDTO::factoryWorkerDTO(...),
                explode("\n", trim(socket_read($thirdPeer, 8192)))), static fn ($frame) => $frame instanceof DaemonAgentMessageDTO));
            self::assertSame(['A', 'B', 'routed-policy'], array_map(static fn ($frame) => $frame->signal->signalName->getName(), $frames));
            self::assertSame([1, 2, 3], array_column($frames, 'deliveryId'));
            self::assertSame([130000, 130001, 130001], array_column($frames, 'deadlineAtMs'));
            foreach ($frames as $frame) {
                socket_write($thirdPeer, (new WorkerAgentSignalOutcomeDTO($frame->deliveryId, DeliveryOutcome::Done))->toJson() . "\n");
            }
            $third->read();
            self::assertSame(['done', 'done', 'done'], array_column($this->server->outcomes, 3));
            self::assertCount(2, $asks());
        } finally {
            $third->close();
            socket_close($thirdPeer);
        }
    }

    /**
     * @param SilentWorkerDeliveryMaster $master Dispatch owner applying the IPC cutoff
     * @param ClusterPlacement $placement Follower receiving a replacement order between portions
     * @param SilentWorkerClient $third Newly registered worker
     * @param Socket $thirdPeer Reading end of its IPC
     */
    private function assertOrderBetweenRefusalPortions(
        SilentWorkerDeliveryMaster $master, ClusterPlacement $placement, SilentWorkerClient $third, Socket $thirdPeer,
    ): void {
        $master->dispatch();
        $settled = count($this->server->outcomes);
        self::assertGreaterThan(0, $settled);
        self::assertLessThan(64, $settled);
        self::assertSame(range(1, $settled), array_column($this->server->outcomes, 0));
        self::assertSame(array_fill(0, $settled, 'not_delivered'), array_column($this->server->outcomes, 3));
        PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('policy', null, new PlacementId('leader', 7, 3)));
        socket_write($thirdPeer, (new WorkerAgentStartedDTO('policy', 'policy'))->toJson() . "\n");
        $third->read();
        $received = [];
        while (count($received) < 96 - $settled) {
            $master->dispatch();
            $third->write();
            $bytes = socket_read($thirdPeer, 8192);
            self::assertIsString($bytes);
            self::assertNotSame('', $bytes);
            foreach (explode("\n", trim($bytes)) as $line) {
                $frame = WorkerDTO::factoryWorkerDTO($line);
                if ($frame instanceof DaemonAgentMessageDTO) {
                    $received[] = $frame;
                }
            }
        }
        self::assertSame(range($settled + 1, 96), array_column($received, 'deliveryId'));
        self::assertSame(array_fill(0, 96 - $settled, 130000), array_column($received, 'deadlineAtMs'));
        self::assertSame($settled, count($this->server->outcomes));
    }

    public function testLocalPeerSignalWaitsForTheStoppedWorkersWritesBeforeAsking(): void
    {
        [$master, $placement, $mesh] = $this->startManagedPolicy(follower: true);
        PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('policy', 'room', new PlacementId('leader', 7, 2)));
        $signal = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('note'), new AgentSignalData(new SystemSignalDTO('note')));
        $master->deliverSignalToAgent('policy', 'room', $signal);
        $master->dispatch();
        self::assertSame(1, $master->agentSignalHolds()->getParkedCount());
        $this->arrive(new WorkerAgentStartedDTO('policy:room', 'policy', 'room'));
        $this->roster->queueLastWorkerWrite();
        $write = Hilos::$sr->getNextQueuedSignal()->data;
        $mesh->holdRtWritesAnswered = true;
        $this->arrive(new WorkerAgentStoppedDTO('policy:room'));
        $asks = static fn (): array => array_values(array_filter(array_column($mesh->sent, 1),
            static fn ($frame) => $frame instanceof PeerPlacementRequestDTO && $frame->agentIndex === 'room'));
        self::assertTrue($placement->hasPendingLocalStop('policy:room'));
        $master->dispatch();
        self::assertSame([], $asks());
        RtSyncStreamSettle::settle($write, true);
        $master->dispatch();
        self::assertSame([], $asks());
        $mesh->releaseRtWritesAnswered();
        $master->dispatch();
        self::assertCount(1, $asks());
    }

    #[TestWith(['signal only'])]
    #[TestWith(['page first'])]
    #[TestWith(['signal first'])]
    #[TestWith(['outcome after stop'])]
    #[TestWith(['signal only', 'global'])]
    #[TestWith(['signal only', 'progress'])]
    #[TestWith(['outcome after stop', 'global'])]
    public function testTheLastLocalStopWakesItsOriginalPlacementHolds(string $turn, ?string $firstVisit = null): void
    {
        [$master, $placement, $mesh] = $this->startManagedPolicy(follower: true);
        $order = new PlacementId('leader', 7, 2);
        PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('policy', 'room', $order));
        $this->arrive(new WorkerAgentStartedDTO('policy:room', 'policy', 'room'));
        if ($firstVisit !== null) {
            $record = new PlacementRecord('policy', 'room', 'follower', PlacementState::Started, placementId: $order, workerStarted: true);
            PlacementTopicsFixture::receiveView($placement, 'leader',
                new PlacementView('leader', ['follower' => [new PeerPlacedAgentEntry('policy', 'room')]],
                new PlacementSnapshot('leader', 7, 1, [$record])));
        }
        $mesh->holdRtWritesAnswered = true;
        $this->arrive(new WorkerAgentStoppedDTO('policy:room'));
        $master->dispatch();
        self::assertTrue($placement->hasPendingLocalStop('policy:room'));
        $signal = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('note'), new AgentSignalData(new SystemSignalDTO('note')));
        $page = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName('room'), new WebSocketPageSubscribeSignalDTO('tab', 'room'));
        $holds = $master->agentSignalHolds();
        foreach ($turn === 'page first' ? [$page, $signal] : [$signal, $page] as $frame) {
            $master->deliverSignalToAgent('policy', 'room', $frame);
            $master->dispatch();
            $hold = $holds->get($holds->getWatermark());
            self::assertSame($frame, $hold->parked->signal);
            self::assertSame($frame === $signal, $hold->awaitingLocalStop);
            if ($frame === $signal) {
                $original = $hold;
            }
            if ($frame === $page && ($turn === 'signal only' || $turn === 'outcome after stop')) {
                $holds->settle($hold->id);
            }
        }
        $asks = static fn (): array => array_values(array_filter(array_column($mesh->sent, 1),
            static fn ($frame) => $frame instanceof PeerPlacementRequestDTO && $frame->agentIndex === 'room'));
        self::assertCount(1, $asks());
        $remaining = $holds->getParkedCount();
        self::assertSame($turn === 'page first' || $turn === 'signal first' ? 2 : 1, $remaining);
        $now = hrtime(true) / 1e9;
        new ReflectionProperty(ClusterPlacement::class, 'tickNow')->setValue($placement, $now);
        $dispatcher = SignalDispatcherFixture::owner($master);
        if ($firstVisit === 'global') {
            $placement->noteNodeOnline('other', $now);
        } elseif ($firstVisit === 'progress') {
            $wake = new ReflectionProperty(WorkerServer::class, 'agentHoldWake')->getValue($this->server);
            $wake('policy:room');
        }
        if ($turn === 'outcome after stop') {
            $mesh->releaseRtWritesAnswered();
        }
        $mesh->completeRequest($asks()[0], new PeerRequestOutcome(DeliveryOutcome::Unknown));
        $timers = new ReflectionProperty(SignalDispatcher::class, 'placementSignalTimers');
        $timer = $timers->getValue($dispatcher)['policy:room'];
        self::assertSame($now + 5.0, $timer->getDeadline());
        if ($turn !== 'outcome after stop') {
            $mesh->releaseRtWritesAnswered();
        }
        self::assertFalse($placement->hasPendingLocalStop('policy:room'));
        self::assertCount(1, $asks());
        if ($firstVisit !== null) {
            self::assertSame(AgentLocationKind::Here, $placement->locate('policy', 'room')->kind);
            self::assertNull($placement->localPlacementId('policy:room'));
            self::assertFalse($master->isSignalAgentStarted('policy:room'));
            self::assertFalse($master->isAgentStartUnderWay($this->server, 'policy:room'));
            self::assertFalse($this->server->hasPendingAgentOutcomes());
            $state = $dispatcher->signalDispatchState();
            $key = $firstVisit === 'global' ? 'placement:all' : 'progress:agent:policy:room';
            $probe = $state->agentDiscoveries[$key]();
            unset($state->agentDiscoveries[$key]);
            foreach ($probe as $_) {
            }
            self::assertArrayHasKey('placement:agent:policy:room', $state->agentDiscoveries);
            self::assertCount(1, $asks());
            self::assertSame($now + 5.0, $placement->onDemandRetryAt('policy:room'));
            self::assertSame($now + 5.0, $timer->getDeadline());
            self::assertTrue($original->isParked() && $original->parked->awaitingPlacement);
        }
        $master->dispatch();
        self::assertFalse($this->server->hasPendingAgentOutcomes());
        self::assertSame($remaining, $holds->getParkedCount());
        self::assertSame($original, $holds->get($original->id));
        self::assertTrue($original->isParked() && $original->parked->awaitingPlacement);
        if ($turn === 'outcome after stop') {
            self::assertCount(1, $asks());
            self::assertSame($now + 5.0, $placement->onDemandRetryAt('policy:room'));
            self::assertSame($now + 5.0, $timer->getDeadline());
            return;
        }
        self::assertCount(2, $asks());
        self::assertNull($placement->onDemandRetryAt('policy:room'));
        self::assertNull($timer->getDeadline());
        self::assertArrayNotHasKey('policy:room', $timers->getValue($dispatcher));
    }

    #[TestWith(['IPC first', true])]
    #[TestWith(['page first', true])]
    #[TestWith(['IPC first', false])]
    #[TestWith(['page first', false])]
    #[TestWith(['IPC first', true, 'start'])]
    #[TestWith(['page first', true, 'start'])]
    #[TestWith(['IPC first', false, 'start'])]
    #[TestWith(['page first', false, 'start'])]
    #[TestWith(['IPC first', false, 'new local order'])]
    #[TestWith(['page first', false, 'node online'])]
    #[TestWith(['IPC first', false, 'unknown again'])]
    public function testThePageUsesTheLastStopFactBeforeTheIpcHeadHasAPlacementWait(
        string $turn, bool $outcomeFirst, string $afterSelection = 'retry',
    ): void {
        [$master, $placement, $mesh] = $this->startManagedPolicy(follower: true);
        $order = new PlacementId('leader', 7, 2);
        PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('policy', 'room', $order));
        $this->arrive(new WorkerAgentStartedDTO('policy:room', 'policy', 'room'));
        $record = new PlacementRecord('policy', 'room', 'follower', PlacementState::Started, placementId: $order, workerStarted: true);
        PlacementTopicsFixture::receiveView($placement, 'leader',
            new PlacementView('leader', ['follower' => [new PeerPlacedAgentEntry('policy', 'room')]],
            new PlacementSnapshot('leader', 7, 1, [$record])));
        if ($afterSelection === 'node online') {
            $placement->requirePlacement('policy', 'room');
            $mesh->answerRequest($mesh->sent[array_key_last($mesh->sent)][1], PeerPlacementVerdictDTO::placed('policy', 'room', 'follower'));
            $mesh->sent = [];
        }
        $master->dispatch();
        $master->sendToAgent('policy', 'room', 'A', new SystemSignalDTO('A'));
        $this->roster->queueLastWorkerWrite();
        $write = Hilos::$sr->getNextQueuedSignal()->data;
        $mesh->holdRtWritesAnswered = true;
        $this->closeExitedWorker($this->client, $this->peer, $this->process);
        $master->dispatch();
        RtSyncStreamSettle::settle($write, true);
        $master->dispatch();
        self::assertTrue($placement->hasPendingLocalStop('policy:room'));
        self::assertSame(AgentLocationKind::Here, $placement->locate('policy', 'room')->kind);
        self::assertNull($placement->localPlacementId('policy:room'));
        self::assertFalse($master->isSignalAgentStarted('policy:room'));
        self::assertFalse($master->isAgentStartUnderWay($this->server, 'policy:room'));
        $asks = static fn (): array => array_values(array_filter(array_column($mesh->sent, 1),
            static fn ($frame) => $frame instanceof PeerPlacementRequestDTO && $frame->agentIndex === 'room'));
        self::assertSame([], $asks());
        $page = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName('room'), new WebSocketPageSubscribeSignalDTO('tab', 'room'));
        $master->deliverSignalToAgent('policy', 'room', $page);
        $master->dispatch();
        self::assertCount(1, $asks());
        $holds = $master->agentSignalHolds();
        self::assertSame(1, $holds->getParkedCount());
        $hold = $holds->get($holds->getWatermark());
        self::assertSame($page, $hold->parked->signal);
        self::assertTrue($hold->parked->awaitingPlacement);
        $recoveries = new ReflectionProperty(WorkerServer::class, 'agentRecoveries');
        $fifo = $recoveries->getValue($this->server)['policy:room'];
        $head = $fifo->head();
        self::assertSame('A', $head->signal->signalName->getName());
        self::assertSame(130000, $head->deadlineAtMs);
        $this->server->signalTimeMs = 129000;
        $now = hrtime(true) / 1e9;
        $clock = new ReflectionProperty(ClusterPlacement::class, 'tickNow');
        $clock->setValue($placement, $now);
        $work = [];
        $this->server->setDeliveryCleanup(new DeliveryCleanup(static function (Generator $effect) use (&$work): void {
            $work[] = $effect;
        }));
        self::assertNull($fifo->placementWakeSeen);
        if (!$outcomeFirst) {
            $mesh->releaseRtWritesAnswered();
        }
        $mesh->completeRequest($asks()[0], new PeerRequestOutcome(DeliveryOutcome::Unknown));
        $timers = new ReflectionProperty(SignalDispatcher::class, 'placementSignalTimers');
        $dispatcher = SignalDispatcherFixture::owner($master);
        $timer = $timers->getValue($dispatcher)['policy:room'];
        self::assertSame($now + 5.0, $timer->getDeadline());
        if ($outcomeFirst) {
            $this->drainDeliveryCleanup($work);
            self::assertNull($fifo->placementWakeSeen, 'The peer barrier precedes IPC enrollment in placement');
            $mesh->releaseRtWritesAnswered();
        }
        self::assertFalse($placement->hasPendingLocalStop('policy:room'));
        self::assertSame(AgentLocationKind::Here, $placement->locate('policy', 'room')->kind);
        self::assertNull($fifo->addressedPlacementFact);
        self::assertNotEmpty($work);
        if ($turn === 'IPC first') {
            $this->drainDeliveryCleanup($work);
            self::assertNotNull($fifo->placementWakeSeen);
            self::assertCount(1, $asks(), 'The IPC head had no placement wait when the stop was published');
            self::assertSame($now + 5.0, $placement->onDemandRetryAt('policy:room'));
        }
        if ($afterSelection !== 'start' || !$outcomeFirst) {
            $master->dispatch();
            if ($turn === 'page first') {
                self::assertNull($fifo->placementWakeSeen, 'Only the page has visited the stop fact');
                self::assertCount($outcomeFirst ? 2 : 1, $asks());
            }
            $this->drainDeliveryCleanup($work);
            $this->server->setDeliveryCleanup($dispatcher->workerDeliveryCleanup());
            $master->dispatch();
            self::assertCount($outcomeFirst ? 2 : 1, $asks());
            self::assertSame($outcomeFirst ? null : $now + 5.0, $placement->onDemandRetryAt('policy:room'));
            self::assertSame($outcomeFirst ? null : $now + 5.0, $timer->getDeadline());
            self::assertSame($outcomeFirst ? null : $timer, $timers->getValue($dispatcher)['policy:room'] ?? null);
            self::assertSame(1, $holds->getParkedCount());
            self::assertSame($hold, $holds->get($hold->id));
            self::assertTrue($hold->isParked() && $hold->parked->awaitingPlacement);
            self::assertSame($head, $fifo->head());
            self::assertSame(130000, $fifo->head()->deadlineAtMs);
            self::assertSame([], $this->server->outcomes);
            if ($outcomeFirst) {
                return;
            }

            $this->server->signalTimeMs = $head->deadlineAtMs;
            $clock->setValue($placement, $now + 1.0);
            $fifo->timer->armAt(0.0);
            $this->pump();
            $master->dispatch();
            self::assertSame([[1, 'A', 'policy:room', 'not_delivered', null]], $this->server->outcomes);
            self::assertArrayNotHasKey('policy:room', $recoveries->getValue($this->server));
            self::assertSame(AgentLocationKind::Here, $placement->locate('policy', 'room')->kind);
            self::assertFalse($master->isSignalAgentStarted('policy:room'));
            self::assertFalse($master->isAgentStartUnderWay($this->server, 'policy:room'));
            self::assertFalse($this->server->awaitsSignalPlacement('policy:room'));
            self::assertSame($hold, $holds->get($hold->id));
            self::assertTrue($hold->isParked() && $hold->parked->awaitingPlacement);
            self::assertSame($now + 5.0, $timer->getDeadline());
            self::assertCount(1, $asks());

            if ($afterSelection === 'node online') {
                $placement->noteNodeOnline('other', $now + 1.0);
            } else {
                $clock->setValue($placement, $now + 5.0);
                $timer->armAt(0.0);
                $this->pump();
            }
            if ($afterSelection === 'new local order') {
                $state = $dispatcher->signalDispatchState();
                $key = 'progress:agent:policy:room';
                $state->agentProbe = $state->agentDiscoveries[$key]();
                unset($state->agentDiscoveries[$key]);
                $state->agentProbe->next();
                $newOrder = new PlacementId('leader', 7, 3);
                $record = new PlacementRecord('policy', 'room', 'follower', PlacementState::Placing, placementId: $newOrder);
                PlacementTopicsFixture::receiveView($placement, 'leader',
                    new PlacementView('leader', ['follower' => [new PeerPlacedAgentEntry('policy', 'room')]],
                    new PlacementSnapshot('leader', 7, 2, [$record])));
                $master->dispatch();
                self::assertCount(1, $asks());
                self::assertSame($hold, $holds->get($hold->id));
                self::assertTrue($hold->isParked() && $hold->parked->awaitingPlacementOrder);
                self::assertNull($timer->getDeadline());
                return;
            }
            if ($afterSelection !== 'start') {
                $master->dispatch();
                self::assertCount(2, $asks());
                self::assertNull($timer->getDeadline());
                self::assertArrayNotHasKey('policy:room', $timers->getValue($dispatcher));
                self::assertSame(1, $holds->getParkedCount());
                self::assertSame($hold, $holds->get($hold->id));
                self::assertTrue($hold->parked->awaitingPlacement);
                self::assertSame($page, $hold->parked->signal);
                self::assertSame([[1, 'A', 'policy:room', 'not_delivered', null]], $this->server->outcomes);
                $hints = new ReflectionProperty(ClusterPlacement::class, 'placementHints');
                if ($afterSelection === 'unknown again') {
                    $mesh->completeRequest($asks()[1], new PeerRequestOutcome(DeliveryOutcome::Unknown));
                } else {
                    $mesh->answerRequest($asks()[1], PeerPlacementVerdictDTO::placed('policy', 'room', 'follower'));
                    self::assertArrayHasKey('policy:room', $hints->getValue($placement));
                }
                $other = new PlacementRecord('policy', 'other', 'leader', PlacementState::Started,
                    placementId: new PlacementId('leader', 7, 3), workerStarted: true);
                $snapshot = new PlacementSnapshot('leader', 7, 2, [$record, $other]);
                PlacementTopicsFixture::receiveView($placement, 'leader', new PlacementView('leader', [
                    'follower' => [new PeerPlacedAgentEntry('policy', 'room')], 'leader' => [new PeerPlacedAgentEntry('policy', 'other')],
                ], $snapshot));
                self::assertSame($snapshot, $placement->placementSnapshot());
                self::assertArrayNotHasKey('policy:room', $hints->getValue($placement));
                self::assertSame(AgentLocationKind::Here, $placement->locate('policy', 'room')->kind);
                self::assertFalse($master->isAgentStartUnderWay($this->server, 'policy:room'));
                self::assertFalse($master->isSignalAgentStarted('policy:room'));
                $master->dispatch();
                self::assertCount(2, $asks());
                if ($afterSelection === 'unknown again') {
                    self::assertTrue($hold->isParked() && $hold->parked->awaitingPlacement);
                    $retry = $timers->getValue($dispatcher)['policy:room'];
                    self::assertSame($now + 10.0, $retry->getDeadline());
                    $clock->setValue($placement, $now + 10.0);
                    $retry->armAt(0.0);
                    $this->pump();
                    $master->dispatch();
                    self::assertCount(3, $asks());
                    self::assertTrue($hold->isParked() && $hold->parked->awaitingPlacement);
                } else {
                    self::assertTrue($hold->isParked() && $hold->parked->awaitingPlacementOrder);
                }
                self::assertSame($hold, $holds->get($hold->id));
                self::assertSame($page, $hold->parked->signal);
                self::assertNull($placement->onDemandRetryAt('policy:room'));
                self::assertArrayNotHasKey('policy:room', $timers->getValue($dispatcher));
                self::assertSame([[1, 'A', 'policy:room', 'not_delivered', null]], $this->server->outcomes);
                return;
            }
        }

        $state = $dispatcher->signalDispatchState();
        $key = $outcomeFirst ? 'placement:agent:policy:room' : 'progress:agent:policy:room';
        $state->agentProbe = $state->agentDiscoveries[$key]();
        unset($state->agentDiscoveries[$key]);
        $state->agentProbe->next();
        if ($outcomeFirst) {
            self::assertNotNull($hold->placementDiscovery?->get());
        }
        self::assertTrue($hold->isParked() && $hold->parked->awaitingPlacement);
        $this->pump();
        [$worker, $peer] = $this->registerWorker();
        try {
            PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('policy', 'room', new PlacementId('leader', 7, 3)));
            self::assertSame(AgentLocationKind::Here, $placement->locate('policy', 'room')->kind);
            self::assertTrue($master->isAgentStartUnderWay($this->server, 'policy:room'));
            $master->dispatch();
            $this->drainDeliveryCleanup($work);
            $this->server->setDeliveryCleanup($dispatcher->workerDeliveryCleanup());
            self::assertCount(1, $asks());
            self::assertSame($now + 5.0, $placement->onDemandRetryAt('policy:room'));
            self::assertSame($hold, $holds->get($hold->id));
            self::assertSame($page, $hold->parked->signal);
            self::assertFalse($hold->parked->awaitingPlacement);
            self::assertNull($timer->getDeadline());
            if ($outcomeFirst) {
                self::assertSame($head, $fifo->head());
                self::assertSame(130000, $head->deadlineAtMs);
            } else {
                self::assertArrayNotHasKey('policy:room', $recoveries->getValue($this->server));
            }
            $worker->write();
            $start = socket_read($peer, 8192);
            self::assertStringContainsString(AgentStartDTO::MESSAGE_TYPE, $start);
            self::assertStringNotContainsString(DaemonAgentMessageDTO::MESSAGE_TYPE, $start);

            socket_write($peer, (new WorkerAgentStartedDTO('policy:room', 'policy', 'room'))->toJson() . "\n");
            $worker->read();
            $master->dispatch();
            $worker->write();
            $frames = array_map(WorkerDTO::factoryWorkerDTO(...), explode("\n", trim(socket_read($peer, 8192))));
            $pages = array_values(array_filter($frames, static fn ($frame) => $frame instanceof DaemonAgentMessageDTO
                && $frame->signal->signalType->getType() === SignalTypeConstants::PAGE_SUBSCRIBE));
            self::assertCount(1, $pages);
            self::assertSame($page->toArray(), $pages[0]->signal->toArray());
            self::assertSame(0, $holds->getParkedCount());
            self::assertCount(1, $asks());
        } finally {
            $worker->close();
            socket_close($peer);
        }
    }

    public function testCanceledSubscriptionLeavesTheStartedWorkerOpenForDirectAdmission(): void
    {
        [$master] = $this->startManagedPolicy(follower: true);
        $page = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName('replica'), new WebSocketPageSubscribeSignalDTO('tab', 'replica'));
        $master->deliverSignalToAgent('node_replica', null, $page);
        $master->dispatch();
        $holds = $master->agentSignalHolds();
        self::assertSame(1, $holds->getParkedCount());
        $this->arrive(new WorkerAgentStartedDTO('node_replica', 'node_replica'));
        self::assertTrue($this->roster->isAgentStarted('node_replica'));
        $original = $holds->getWatermark();
        $cleanup = $holds->cancelConnection('tab');
        $master->sendToAgent('node_replica', null, 'C', new SystemSignalDTO('C'));
        self::assertSame($original, $holds->getWatermark());
        [$replacement, $peer] = $this->replaceHostedWorker();
        try {
            foreach ($cleanup as $_) {
            }
            $this->pump();
            $master->dispatch();
            self::assertSame($replacement, $this->roster->getAgent('node_replica')?->getWorkerClient());
            socket_write($peer, (new WorkerAgentStartedDTO('node_replica', 'node_replica'))->toJson() . "\n");
            $replacement->read();
            $master->dispatch();
            $replacement->write();
            $frames = array_values(array_filter(array_map(WorkerDTO::factoryWorkerDTO(...),
                explode("\n", trim(socket_read($peer, 8192)))), static fn ($frame) => $frame instanceof DaemonAgentMessageDTO));
            self::assertCount(1, $frames);
            self::assertSame('C', $frames[0]->signal->signalName->getName());
            self::assertSame(1, $frames[0]->deliveryId);
            self::assertSame(130000, $frames[0]->deadlineAtMs);
            self::assertSame([], $this->server->outcomes);
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testLossBeforeDirectDiscoveryKeepsTheOriginalPredecessorDecision(bool $liveMiddle): void
    {
        [$master] = $this->startManagedPolicy(follower: true);
        $this->server->requestStart('node_replica');
        $this->arrive(new WorkerAgentStartedDTO('node_replica', 'node_replica'));
        $this->client->write();
        socket_read($this->peer, 8192);
        $holds = $master->agentSignalHolds();
        for ($i = 0; $i < 130; ++$i) {
            $key = $i === 64 ? 'middle' : 'closed-' . ($i % 3);
            $page = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                new SignalName('page'), new WebSocketPageSubscribeSignalDTO($key, 'page'));
            $hold = $holds->add(new ParkedAgentSignal($page, 'node_replica', 0.0, false));
            if ($i === 64) {
                $holds->release($hold->id);
            }
        }
        $cleanups = [];
        for ($i = 0; $i < 3; ++$i) {
            $cleanups[] = $holds->cancelConnection('closed-' . $i);
        }
        if (!$liveMiddle) {
            $cleanups[] = $holds->cancelConnection('middle');
        }
        $master->sendToAgent('node_replica', null, 'C', new SystemSignalDTO('C'));
        if ($liveMiddle) {
            $cleanups[] = $holds->cancelConnection('middle');
        }
        $master->sendToAgent('node_replica', null, 'unconfirmed', new SilentWorkerProgress('middle'));
        ++$this->server->signalTimeMs;
        $master->sendToAgent('node_replica', null, 'D', new SystemSignalDTO('D'));
        $master->sendToAgent('policy', null, 'independent', new SystemSignalDTO('independent'));
        $this->client->write();
        $healthy = WorkerDTO::factoryWorkerDTO(trim(socket_read($this->peer, 8192)));
        self::assertSame('independent', $healthy->signal->signalName->getName());
        $this->arrive(new WorkerAgentSignalOutcomeDTO($healthy->deliveryId, DeliveryOutcome::Done));
        [$replacement, $peer] = $this->replaceHostedWorker();
        try {
            foreach ($cleanups as $cleanup) {
                iterator_to_array($cleanup);
            }
            for ($i = 0; $i < 24; ++$i) {
                $master->dispatch();
            }
            $this->pump();
            self::assertSame($replacement, $this->roster->getAgent('node_replica')?->getWorkerClient());
            socket_write($peer, (new WorkerAgentStartedDTO('node_replica', 'node_replica'))->toJson() . "\n");
            $replacement->read();
            for ($i = 0; $i < 6; ++$i) {
                $master->dispatch();
                $replacement->write();
            }
            $frames = array_values(array_filter(array_map(WorkerDTO::factoryWorkerDTO(...),
                explode("\n", trim(socket_read($peer, 8192)))), static fn ($frame) => $frame instanceof DaemonAgentMessageDTO));
            self::assertSame($liveMiddle ? [] : ['C', 'D'], array_map(static fn ($frame) => $frame->signal->signalName->getName(), $frames));
            self::assertSame($liveMiddle ? [] : [1, 2], array_column($frames, 'deliveryId'));
            self::assertSame($liveMiddle ? [] : [130000, 130001], array_column($frames, 'deadlineAtMs'));
            self::assertSame($liveMiddle ? ['C', 'D'] : [], $master->startRefusals);
            self::assertSame([[$healthy->deliveryId, 'independent', 'policy', 'done', null]], $this->server->outcomes);
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    #[TestWith(['RT'])]
    #[TestWith(['RT in gap'])]
    #[TestWith(['zero write in gap'])]
    #[TestWith(['zero write'])]
    #[TestWith(['next head'])]
    public function testANewLeaderCanReadoptTheSameWorkerWithOutstandingSignals(string $turn): void
    {
        [$master, $placement, $mesh] = $this->startManagedPolicy(follower: true);
        $order = $placement->confirmedLocalWorkerOrder('policy');
        $record = new PlacementRecord('policy', null, 'follower', PlacementState::Started, placementId: $order, workerStarted: true);
        $entries = ['follower' => [new PeerPlacedAgentEntry('policy', null)]];
        PlacementTopicsFixture::receiveView($placement, 'leader',
            new PlacementView('leader', $entries, new PlacementSnapshot('leader', 7, 1, [$record])));
        $this->client->write();
        socket_read($this->peer, 8192);
        if (str_starts_with($turn, 'RT')) {
            $this->client->setRtSyncStreamWake(static function (): void {});
            $this->client->rtSyncStream()->send(new RtSyncCreatedSignalData('notes', 'one', ['text' => 'hello']));
        }
        $master->sendToAgent('policy', null, 'A', new SystemSignalDTO('A'));
        $master->sendToAgent('policy', null, 'B', new SystemSignalDTO('B'));
        $received = [];
        if ($turn === 'next head') {
            $this->client->write();
            $received[] = WorkerDTO::factoryWorkerDTO(trim(socket_read($this->peer, 8192)));
        } elseif (str_starts_with($turn, 'zero write')) {
            self::assertTrue(socket_set_option($this->client->getSocket(), SOL_SOCKET, SO_SNDBUF, 4096));
            $filler = new PlainSocketTransport($this->client->getSocket());
            $bytes = str_repeat('f', 65536);
            $filled = 0;
            while (($written = $filler->write($bytes)) > 0) {
                $filled += $written;
            }
            $this->client->write();
            self::assertSame(0, $this->client->lastWrite);
            while ($filled > 0) {
                $chunk = socket_read($this->peer, $filled);
                self::assertIsString($chunk);
                $filled -= strlen($chunk);
            }
        }
        $mesh->linked[] = 'next';
        $this->observeMaster('next', 8);
        PlacementTopicsFixture::recognize($placement, 'next', 8);
        self::assertNull($placement->confirmedLocalWorkerOrder('policy'));
        if (str_ends_with($turn, 'in gap')) {
            $this->client->rtSyncStream()->releaseWaiting();
            $this->client->write();
            self::assertFalse(socket_read($this->peer, 8192));
        }
        $master->dispatch();
        if ($turn !== 'next head') {
            $master->sendToAgent('policy', null, 'C', new SystemSignalDTO('C'));
            Hilos::$sr->queueSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName('routed-policy'), new AgentSignalData(new SystemSignalDTO('D')));
            $master->dispatch();
            $master->deliverSignalToAgent('policy', null, new SignalDTO(new SignalSource(SignalSource::DAEMON),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName('local'), new AgentSignalData(new SystemSignalDTO('E'))));
            $master->dispatch();
            self::assertSame(3, $master->agentSignalHolds()->getParkedCount());
            self::assertSame(2, new ReflectionProperty(WorkerServer::class, 'agentDeliverySequence')->getValue($this->server));
        } else {
            self::assertSame(0, $master->agentSignalHolds()->getParkedCount());
        }
        self::assertSame([], $this->server->outcomes);
        ++$this->server->signalTimeMs;
        PlacementTopicsFixture::receiveView($placement, 'next', new PlacementView('next', $entries, new PlacementSnapshot('next', 8, 1, [$record])));
        self::assertTrue($order->equals($placement->confirmedLocalWorkerOrder('policy')));
        $master->dispatch();
        for ($i = 0; $i < 12; ++$i) {
            $master->dispatch();
            $this->client->rtSyncStream()->releaseWaiting();
            $this->client->write();
            $bytes = socket_read($this->peer, 8192);
            if (is_string($bytes) && $bytes !== '') {
                foreach (explode("\n", trim($bytes)) as $line) {
                    $frame = WorkerDTO::factoryWorkerDTO($line);
                    if ($frame instanceof DaemonAgentMessageDTO) {
                        $received[] = $frame;
                    }
                }
            }
        }
        $fresh = $turn !== 'next head';
        self::assertSame($fresh ? ['A', 'B', 'C', 'routed-policy', 'local'] : ['A', 'B'],
            array_map(static fn ($frame) => $frame->signal->signalName->getName(), $received));
        self::assertSame($fresh ? [1, 2, 3, 4, 5] : [1, 2], array_column($received, 'deliveryId'));
        self::assertSame($fresh ? [130000, 130000, 130001, 130001, 130001] : [130000, 130000], array_column($received, 'deadlineAtMs'));
        self::assertSame([], array_filter(array_column($mesh->sent, 1), static fn ($frame) => $frame instanceof PeerPlacementRequestDTO));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testANewerRemotePlacementWaitsForItsWorkerBeforeEndingTheLocalFifo(bool $headHasChannel): void
    {
        [$master, $placement] = $this->startManagedPolicy(follower: true);
        $master->sendToAgent('policy', null, 'A', new SystemSignalDTO('A'));
        if (!$headHasChannel) {
            $master->sendToAgent('policy', null, 'B', new SystemSignalDTO('B'));
            $this->client->write();
        }
        $entries = ['other' => [new PeerPlacedAgentEntry('policy', null)]];
        $order = new PlacementId('leader', 7, 2);
        foreach ([PlacementState::Placing, PlacementState::Started] as $revision => $state) {
            $record = new PlacementRecord('policy', null, 'other', $state, placementId: $order, workerStarted: false);
            PlacementTopicsFixture::receiveView($placement, 'leader', new PlacementView('leader', $entries,
                new PlacementSnapshot('leader', 7, $revision + 1, [$record])));
            $master->dispatch();
            $this->client->write();
            self::assertTrue($this->server->hasPendingAgentOutcomes());
            self::assertSame([], $this->server->outcomes);
        }
        $record = new PlacementRecord('policy', null, 'other', PlacementState::Started, placementId: $order, workerStarted: true);
        PlacementTopicsFixture::receiveView($placement, 'leader',
            new PlacementView('leader', $entries, new PlacementSnapshot('leader', 7, 3, [$record])));
        $master->dispatch();
        self::assertSame([[$headHasChannel ? 1 : 2, $headHasChannel ? 'A' : 'B', 'policy', 'not_delivered', null]], $this->server->outcomes);
    }

    /**
     * @param bool $ordinaryFirst Whether an ordinary request is already open when the IPC FIFO gets its turn
     * @return array{SilentWorkerDeliveryMaster, ClusterPlacement, FakePlacementMesh, SilentWorkerClient, Socket, Closure(): array}
     */
    private function openRoomPlacementForIpc(bool $ordinaryFirst = false): array
    {
        [$master, $placement, $mesh] = $this->startManagedPolicy(follower: true);
        PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('policy', 'room', new PlacementId('leader', 7, 2)));
        $this->arrive(new WorkerAgentStartedDTO('policy:room', 'policy', 'room'));
        $master->sendToAgent('policy', 'room', 'A', new SystemSignalDTO('A'));
        self::assertTrue($this->server->hasPendingAgentOutcomes());
        $mesh->holdRtWritesAnswered = true;
        [$replacement, $peer] = $this->replaceHostedWorker();
        try {
            $master->dispatch();
            $mesh->online[] = 'next';
            $placement->onBecameLeader(1000.0, 8);
            $mesh->releaseRtWritesAnswered();
            $master->dispatch();
            self::assertSame(0, $master->agentSignalHolds()->getParkedCount());
            self::assertNull($placement->onDemandRetryAt('policy:room'));
            $placement->onLostLeadership();
            $mesh->linked[] = 'next';
            $this->observeMaster('next', 9);
            PlacementTopicsFixture::recognize($placement, 'next', 9);
            $asks = static fn (): array => array_values(array_filter($mesh->sent,
                static fn ($sent) => $sent[1] instanceof PeerPlacementRequestDTO && $sent[1]->agentIndex === 'room'));
            self::assertSame([], $asks());
            if ($ordinaryFirst) {
                $placement->requirePlacement('policy', 'room');
            }
            $master->dispatch();
            self::assertCount(1, $asks());
            self::assertSame('next', $asks()[0][0]);
            self::assertSame(9, $asks()[0][1]->authorityTerm);
            return [$master, $placement, $mesh, $replacement, $peer, $asks];
        } catch (Throwable $failure) {
            $replacement->close();
            socket_close($peer);
            throw $failure;
        }
    }

    /**
     * @param bool $placed Whether the original unwritten head reaches a worker after the retry
     * @param bool $recoverWhileProtected Whether IPC recovery gets its due turn while the peer refusal still owns the pause
     * @param ?string $headEnds Terminal event for the head as the peer refusal is published
     */
    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([true, true])]
    #[TestWith([false, true, 'deadline'])]
    #[TestWith([false, true, 'revoked'])]
    public function testFailedHoldTimerRegistrationStillWakesTheIpcHeadForItsOwnDeadline(
        bool $placed, bool $recoverWhileProtected = false, ?string $headEnds = null,
    ): void
    {
        [$master, $placement, $mesh, $replacement, $peer, $asks] = $this->openRoomPlacementForIpc();
        try {
            $retryDelay = 5.0;
            $now = hrtime(true) / 1e9 - ($recoverWhileProtected ? $retryDelay : 0.0);
            $clock = new ReflectionProperty($placement, 'tickNow');
            $clock->setValue($placement, $now);
            $outcomes = [];
            $observeRefusal = null;
            $reply = new PeerRequestReply(static function (PeerRequestOutcome $outcome) use (&$outcomes, &$observeRefusal): void {
                $outcomes[] = $outcome;
                $observeRefusal?->__invoke();
            });
            $reply->defer();
            $master->deliverSignalToAgent('policy', 'room', new SignalDTO(new SignalSource(SignalSource::AGENT),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName('note'), new AgentSignalData(new SystemSignalDTO('note'))),
                peerReply: $reply);
            $reply->returned();
            $master->dispatch();
            self::assertTrue($master->agentSignalHolds()->awaitsPeerPlacement('policy:room'));
            $timer = $this->loop->createTimer(static function (): void {});
            $timer->close();
            new ReflectionProperty(SignalDispatcher::class, 'placementSignalTimers')
                ->setValue(SignalDispatcherFixture::owner($master), ['policy:room' => $timer]);
            $recovery = new ReflectionProperty(WorkerServer::class, 'agentRecoveries')->getValue($this->server)['policy:room'];
            $head = $recovery->head();
            self::assertSame(1, $head->deliveryId);
            self::assertSame(130000, $head->deadlineAtMs);
            self::assertFalse($recovery->scheduled);
            $mesh->completeRequest($asks()[0][1], new PeerRequestOutcome(DeliveryOutcome::Unknown));
            self::assertTrue($recovery->scheduled);
            $pause = $placement->onDemandPause('policy:room');
            self::assertNotNull($pause);
            self::assertSame($now + $retryDelay, $pause->at);
            $beforeRetry = [];
            if ($recoverWhileProtected) {
                self::assertTrue($pause->awaitsPeerRefusals());
                self::assertSame(1, $master->agentSignalHolds()->getParkedCount());
                $observeRefusal = function () use (&$beforeRetry, $recovery, $pause, $asks, $head, $headEnds): void {
                    $beforeRetry = [$recovery->scheduled, $recovery->head(), $recovery->timer->getDeadline(),
                        $pause->awaitsPeerRefusals(), count($asks())];
                    if ($headEnds === 'deadline') {
                        $this->server->signalTimeMs = $head->deadlineAtMs;
                    } elseif ($headEnds === 'revoked') {
                        $this->server->refuseAgentRecovery('policy:room');
                    }
                };
            } else {
                $master->dispatch();
                self::assertFalse($recovery->scheduled);
                self::assertSame($head, $recovery->head());
                self::assertSame($pause->at, $recovery->timer->getDeadline());
                self::assertSame([], $this->server->outcomes);
            }
            $clock->setValue($placement, $pause->at);
            $recovery->timer->armAt(0.0);
            $this->loop->tick();
            $master->dispatch();
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed)], $outcomes);
            if ($recoverWhileProtected) {
                self::assertCount(5, $beforeRetry);
                [$scheduled, $waitingHead, $armedAt, $protected, $askCount] = $beforeRetry;
                self::assertFalse($scheduled);
                self::assertSame($head, $waitingHead);
                self::assertGreaterThan($pause->at, $armedAt);
                self::assertTrue($protected);
                self::assertSame(1, $askCount);
                self::assertSame(0, $master->agentSignalHolds()->getParkedCount());
            }
            if ($headEnds !== null) {
                self::assertCount(1, $asks());
                self::assertSame([[1, 'A', 'policy:room', 'not_delivered', null]], $this->server->outcomes);
                self::assertFalse($this->server->hasPendingAgentOutcomes());
                return;
            }
            self::assertCount(2, $asks());
            if (!$placed) {
                $mesh->answerRequest($asks()[1][1], PeerPlacementVerdictDTO::notPlaced('policy', 'room', PlacementState::Unplaced, 'no host'));
                $master->dispatch();
                self::assertSame([[1, 'A', 'policy:room', 'not_delivered', null]], $this->server->outcomes);
                return;
            }
            [$leader, $ask] = $asks()[1];
            $order = new PlacementId($leader, $ask->authorityTerm, 1);
            PlaceRequestFixture::receive($placement, $leader, new PeerPlaceAgentDTO('policy', 'room', $order));
            $replacement->write();
            socket_read($peer, 8192);
            socket_write($peer, (new WorkerAgentStartedDTO('policy:room', 'policy', 'room'))->toJson() . "\n");
            $replacement->read();
            $master->dispatch();
            $replacement->writeLimit = 1;
            $replacement->write();
            $firstByte = socket_read($peer, 8192);
            self::assertSame('{', $firstByte);
            $this->server->signalTimeMs = $head->deadlineAtMs;
            $this->server->refuseAgentRecovery('policy:room');
            $replacement->writeLimit = null;
            $replacement->write();
            $frame = WorkerDTO::factoryWorkerDTO($firstByte . trim(socket_read($peer, 8192)));
            self::assertInstanceOf(DaemonAgentMessageDTO::class, $frame);
            self::assertSame('policy:room', $frame->agentId);
            self::assertSame('A', $frame->signal->signalName->getName());
            self::assertSame(1, $frame->deliveryId);
            self::assertSame(130000, $frame->deadlineAtMs);
            self::assertSame([], $this->server->outcomes);
            socket_write($peer, (new WorkerAgentSignalOutcomeDTO(1, DeliveryOutcome::Done))->toJson() . "\n");
            $replacement->read();
            $master->dispatch();
            self::assertSame([[1, 'A', 'policy:room', 'done', null]], $this->server->outcomes);
            self::assertCount(2, $asks());
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    /**
     * @param bool $release Whether the placement decision comes from reparking the released peer hold
     * @param bool $overlap Whether a second refusal covers the same original hold before a later peer arrives
     */
    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([false, true])]
    public function testTheReturningIpcRefusalCoversTheOriginalWait(bool $release, bool $overlap = false): void
    {
        [$master, $placement, $mesh, $replacement, $peer, $asks] = $this->openRoomPlacementForIpc();
        try {
            $outcomes = [];
            $reply = new PeerRequestReply(static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                $outcomes[] = $outcome;
            });
            $reply->defer();
            $master->deliverSignalToAgent('policy', 'room', new SignalDTO(new SignalSource(SignalSource::AGENT),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName('note'), new AgentSignalData(new SystemSignalDTO('note'))),
                peerReply: $reply);
            $reply->returned();
            $master->dispatch();
            $dispatcher = SignalDispatcherFixture::owner($master);
            $holds = $master->agentSignalHolds();
            $id = $holds->getWatermark();
            self::assertTrue($holds->get($id)->isParked());
            $dispatcher->queueSignalEffect(static function (): Generator { yield; }, null);
            $refused = PeerPlacementVerdictDTO::notPlaced('policy', 'room', PlacementState::Unplaced, 'no host');
            $mesh->answerRequest($asks()[0][1], $refused);
            if ($overlap) {
                $placement->requirePlacement('policy', 'room');
                $mesh->answerRequest($asks()[1][1], $refused);
            }
            $requests = $overlap ? 3 : 2;
            $placement->requirePlacement('policy', 'room');
            $mesh->answerRequest($asks()[$requests - 1][1], PeerPlacementVerdictDTO::placed('policy', 'room', 'other'));
            $state = $dispatcher->signalDispatchState();
            if ($release) {
                $holds->release($id);
                new ReflectionMethod(SignalDispatcher::class, 'advanceReleasedSignal')->invoke($dispatcher, $this->server, null);
                $cursor = $state->released;
                for ($step = 0; $step < 64 && $cursor->hasWork() && !$holds->get($id)->isParked(); ++$step) {
                    $dispatcher->runSignalPortion($cursor, 1);
                }
                self::assertNotNull($cursor->reparkPlacementAsk);
            } else {
                $probe = $state->agentDiscoveries['placement:agent:policy:room']();
                unset($state->agentDiscoveries['placement:agent:policy:room']);
                $probe->rewind();
                $probe->next(); // Select the original hold.
                $probe->next(); // The IPC guard cannot use the unconfirmed remote hint.
                if ($overlap) {
                    $probe->next(); // The second accepted refusal also yields its own portion.
                }
                self::assertTrue($probe->valid());
            }
            self::assertCount($requests, $asks());
            PlacementTopicsFixture::receiveView($placement, 'next', new PlacementView('next', [], new PlacementSnapshot('next', 9, 1, [])));
            if ($release) {
                $dispatcher->runSignalPortion($cursor, 64);
            } else {
                while ($probe->valid()) {
                    $probe->next();
                }
            }
            self::assertCount($requests, $asks(), 'The IPC verdict owns this hold again before the ask');
            self::assertSame([], $outcomes);
            $later = [];
            if ($overlap) {
                $neighbor = new PeerRequestReply(static function (PeerRequestOutcome $outcome) use (&$later): void {
                    $later[] = $outcome;
                });
                $neighbor->defer();
                $master->deliverSignalToAgent('policy', 'room', new SignalDTO(new SignalSource(SignalSource::AGENT),
                    new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName('later'), new AgentSignalData(new SystemSignalDTO('later'))),
                    peerReply: $neighbor);
                $neighbor->returned();
                $dispatcher->runSignalPortion($state->effects[array_key_last($state->effects)], 64);
                self::assertTrue($holds->get($holds->getWatermark())->isParked());
                self::assertGreaterThan($id, $holds->getWatermark());
                ++$requests;
            }
            $master->dispatch();
            $noAgent = new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent);
            self::assertEquals([$noAgent], $outcomes);
            self::assertSame([], $later);
            if ($overlap) {
                self::assertSame(1, $holds->getParkedCount());
                $mesh->answerRequest($asks()[$requests - 1][1], $refused);
                $master->dispatch();
                self::assertEquals([$noAgent], $later);
                self::assertEquals([$noAgent], $outcomes);
            }
            self::assertFalse($holds->hasAgentCandidates('policy:room'));
            self::assertCount($requests, $asks());
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    public function testOvertakenSharedStartedWakesTheOriginalIpcDelivery(): void
    {
        [$master, $placement, $mesh, $replacement, $peer, $asks] = $this->openRoomPlacementForIpc(ordinaryFirst: true);
        try {
            $localOrder = new PlacementId('leader', 7, 2);
            $older = new PlacementRecord('policy', 'room', 'other', PlacementState::Started,
                placementId: new PlacementId('leader', 7, 1), workerStarted: true);
            PlacementTopicsFixture::receiveView($placement, 'next',
                new PlacementView('next', ['other' => [new PeerPlacedAgentEntry('policy', 'room')]],
                new PlacementSnapshot('next', 9, 1, [$older])));
            $master->dispatch();
            self::assertCount(1, $asks());
            self::assertSame([], $this->server->outcomes);

            $mesh->answerRequest($asks()[0][1], PeerPlacementVerdictDTO::placed('policy', 'room', 'next'));
            self::assertSame('other', $placement->locate('policy', 'room')->nodeId);
            self::assertFalse($placement->awaitsAnnouncedSignalStart('policy:room', $localOrder));
            $master->dispatch();
            self::assertCount(2, $asks());
            [$leader, $ask] = $asks()[1];
            self::assertSame('next', $leader);
            self::assertSame(9, $ask->authorityTerm);
            self::assertSame([], $this->server->outcomes);

            $order = new PlacementId($leader, $ask->authorityTerm, 1);
            PlaceRequestFixture::receive($placement, $leader, new PeerPlaceAgentDTO('policy', 'room', $order));
            $replacement->write();
            self::assertStringContainsString(AgentStartDTO::MESSAGE_TYPE, socket_read($peer, 8192));
            socket_write($peer, (new WorkerAgentStartedDTO('policy:room', 'policy', 'room'))->toJson() . "\n");
            $replacement->read();
            self::assertTrue($order->equals($placement->confirmedLocalWorkerOrder('policy:room')));
            $master->dispatch();
            $replacement->write();
            $frame = WorkerDTO::factoryWorkerDTO(trim(socket_read($peer, 8192)));
            self::assertInstanceOf(DaemonAgentMessageDTO::class, $frame);
            self::assertSame('policy:room', $frame->agentId);
            self::assertSame('A', $frame->signal->signalName->getName());
            self::assertSame(1, $frame->deliveryId);
            self::assertSame(130000, $frame->deadlineAtMs);
            socket_write($peer, (new WorkerAgentSignalOutcomeDTO($frame->deliveryId, DeliveryOutcome::Done))->toJson() . "\n");
            $replacement->read();
            $master->dispatch();
            self::assertSame([[1, 'A', 'policy:room', 'done', null]], $this->server->outcomes);
            self::assertFalse($this->server->hasPendingAgentOutcomes());
            self::assertCount(2, $asks());
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    /** @param int $ordinaryRefusals How many consecutive earlier effects finish while discovery is suspended */
    #[TestWith([1])]
    #[TestWith([3])]
    public function testDiscoveryKeepsTheIpcRefusalAfterEarlierEffectsFinish(int $ordinaryRefusals): void
    {
        [$master, $placement, $mesh, $replacement, $peer, $asks] = $this->openRoomPlacementForIpc(ordinaryFirst: true);
        try {
            $dispatcher = SignalDispatcherFixture::owner($master);
            $state = $dispatcher->signalDispatchState();
            $holds = $master->agentSignalHolds();
            $signal = new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName('note'), new AgentSignalData(new SystemSignalDTO('note')));
            $master->parkSignalAgent(null, $signal, 'policy:room', awaitingPlacement: true);
            $oldId = $holds->getWatermark();
            $work = [];
            $this->server->setDeliveryCleanup(new DeliveryCleanup(static function (Generator $effect) use (&$work): void {
                $work[] = $effect;
            }));
            $refused = PeerPlacementVerdictDTO::notPlaced('policy', 'room', PlacementState::Unplaced, 'no host');
            $older = [];
            for ($i = 0; $i < $ordinaryRefusals; ++$i) {
                $placement->requirePlacement('policy', 'room');
                $mesh->answerRequest($asks()[$i][1], $refused);
                $older[] = $state->effects[array_key_last($state->effects)];
            }
            // Supersede the ordinary verdicts. The FIFO can now request placement on its own worker order.
            $placed = PeerPlacementVerdictDTO::placed('policy', 'room', 'other');
            $placement->requirePlacement('policy', 'room');
            $mesh->answerRequest($asks()[$ordinaryRefusals][1], $placed);
            PlacementTopicsFixture::receiveView($placement, 'next', new PlacementView('next', [], new PlacementSnapshot('next', 9, 1, [])));
            $this->drainDeliveryCleanup($work);
            self::assertCount($ordinaryRefusals + 2, $asks());

            $outcomes = [];
            $reply = new PeerRequestReply(static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                $outcomes[] = $outcome;
            });
            $reply->defer();
            $master->deliverSignalToAgent('policy', 'room', $signal, peerReply: $reply);
            $reply->returned();
            $dispatcher->runSignalPortion($state->effects[array_key_last($state->effects)], 64);
            $id = $holds->getWatermark();
            self::assertGreaterThan($oldId, $id);
            $holds->settle($oldId);
            $mesh->answerRequest($asks()[$ordinaryRefusals + 1][1], $refused);
            $placement->requirePlacement('policy', 'room');
            $mesh->answerRequest($asks()[$ordinaryRefusals + 2][1], $placed);
            PlacementTopicsFixture::receiveView($placement, 'next', new PlacementView('next', [], new PlacementSnapshot('next', 9, 2, [])));

            $probe = $state->agentDiscoveries['placement:agent:policy:room']();
            unset($state->agentDiscoveries['placement:agent:policy:room']);
            $probe->rewind();
            $probe->next(); // Select the remaining hold.
            $probe->next(); // Its ID exceeds the first ordinary receipt's cutoff.
            self::assertTrue($probe->valid());
            $basis = $placement->placementRefusalBasis('policy:room');
            foreach ($older as $effect) {
                $dispatcher->runSignalPortion($effect, 64);
                self::assertFalse($effect->hasWork());
            }
            self::assertSame($basis, $placement->placementRefusalBasis('policy:room'));
            self::assertCount($ordinaryRefusals + 3, $asks());
            self::assertTrue($holds->get($id)->isParked());
            while ($probe->valid()) {
                $probe->next();
            }
            self::assertCount($ordinaryRefusals + 3, $asks(), 'The IPC refusal still owns the original hold');
            self::assertSame([], $outcomes);
            $this->drainDeliveryCleanup($work);
            $master->dispatch();
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent)], $outcomes);
            self::assertFalse($holds->hasAgentCandidates('policy:room'));
            self::assertCount($ordinaryRefusals + 3, $asks());
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    /** @param bool $secondAnswered Whether the later ordinary verdict is accepted before the FIFO runs */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnIpcHeadKeepsItsAcceptedPlacementRefusal(bool $secondAnswered): void
    {
        [$master, $placement, $mesh, $replacement, $peer, $asks] = $this->openRoomPlacementForIpc();
        try {
            $refusal = PeerPlacementVerdictDTO::notPlaced('policy', 'room', PlacementState::Unplaced, 'no host');
            $mesh->answerRequest($asks()[0][1], $refusal);
            $decision = new DirectSignalDecision(null);
            $decision->finish(false);
            $this->server->reserveDirectSignal('policy:room', new SignalDTO(new SignalSource(SignalSource::DAEMON),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName('later'),
                new AgentSignalData(new SystemSignalDTO('later'))), $decision);
            $neighbor = new DirectSignalDecision(null);
            $neighbor->finish(false);
            $this->server->reserveDirectSignal('policy:next-room', new SignalDTO(new SignalSource(SignalSource::DAEMON),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName('neighbor'),
                new AgentSignalData(new SystemSignalDTO('hello'))), $neighbor);
            $placement->requirePlacement('policy', 'room');
            self::assertCount(2, $asks());
            if ($secondAnswered) {
                $mesh->answerRequest($asks()[1][1], $refusal);
            }
            // Only the IPC request can judge the original admission ahead of this worker view.
            $older = new PlacementRecord('policy', 'room', 'other', PlacementState::Started,
                placementId: new PlacementId('leader', 6, 1), workerStarted: true);
            foreach ([1, 2] as $revision) {
                PlacementTopicsFixture::receiveView($placement, 'next',
                    new PlacementView('next', ['other' => [new PeerPlacedAgentEntry('policy', 'room')]],
                    new PlacementSnapshot('next', 9, $revision, [$older])));
            }
            $master->dispatch();
            self::assertSame([[1, 'A', 'policy:room', 'not_delivered', null]], $this->server->outcomes);
            self::assertTrue($this->server->hasPendingAgentOutcomes());
            if (!$secondAnswered) {
                $mesh->answerRequest($asks()[1][1], $refusal);
                $master->dispatch();
            }
            self::assertCount(3, $asks());
            $neighbors = array_values(array_filter(array_column($mesh->sent, 1),
                static fn ($frame) => $frame instanceof PeerPlacementRequestDTO && $frame->agentIndex === 'next-room'));
            self::assertCount(1, $neighbors);
            $mesh->answerRequest($neighbors[0], PeerPlacementVerdictDTO::notPlaced('policy', 'next-room', PlacementState::Unplaced, 'no host'));
            $master->dispatch();
            $settled = [[1, 'A', 'policy:room', 'not_delivered', null], [3, 'neighbor', 'policy:next-room', 'not_delivered', null]];
            self::assertSame($settled, $this->server->outcomes);
            $mesh->answerRequest($asks()[2][1], $refusal);
            $master->dispatch();
            self::assertSame([...$settled, [2, 'later', 'policy:room', 'not_delivered', null]], $this->server->outcomes);
            self::assertFalse($this->server->hasPendingAgentOutcomes());
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    public function testAnUnsentIpcPlacementRequestLeavesTheStartupPeerWaitDue(): void
    {
        [$master, $placement, $mesh, $replacement, $peer, $asks] = $this->openRoomPlacementForIpc();
        try {
            $clock = new ReflectionProperty($placement, 'tickNow');
            $clock->setValue($placement, 10.0);
            $mesh->completeRequest($asks()[0][1], new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            $outcomes = [];
            $reply = new PeerRequestReply(static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                $outcomes[] = $outcome;
            });
            $reply->defer();
            $master->deliverSignalToAgent('policy', 'room', new SignalDTO(new SignalSource(SignalSource::AGENT),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName('note'), new AgentSignalData(new SystemSignalDTO('note'))),
                peerReply: $reply);
            $reply->returned();
            $master->dispatch();
            self::assertSame(1, $master->agentSignalHolds()->getParkedCount());
            $clock->setValue($placement, 15.0);
            $mesh->failNextRequest = true;
            $this->server->wakeAgentRecovery('policy:room');
            $master->dispatch();
            self::assertFalse($mesh->failNextRequest);
            self::assertSame([[1, 'A', 'policy:room', 'not_delivered', null]], $this->server->outcomes);
            self::assertSame([], $outcomes);
            self::assertSame(20.0, $placement->onDemandRetryAt('policy:room'));

            $clock->setValue($placement, 20.0);
            $this->loop->tick();
            $master->dispatch();
            self::assertCount(2, $asks());
            $mesh->answerRequest($asks()[1][1], PeerPlacementVerdictDTO::notPlaced('policy', 'room', PlacementState::Unplaced, 'no host'));
            $master->dispatch();
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent)], $outcomes);
            self::assertFalse($master->agentSignalHolds()->hasAgentCandidates('policy:room'));
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    #[TestWith(['address fact'])]
    #[TestWith(['authority fact'])]
    #[TestWith(['retry timer'])]
    #[TestWith(['fact before current outcome'])]
    #[TestWith(['facts around current outcome'])]
    #[TestWith(['old outcome before visit'])]
    #[TestWith(['old outcome after visit'])]
    public function testIpcAloneAsksTheNewLeaderAfterTheLocalRebuildEnds(string $wake): void
    {
        [$master, $placement, $mesh, $replacement, $peer, $asks] = $this->openRoomPlacementForIpc();
        try {
            $first = $asks()[0][1];
            PlacementTopicsFixture::receiveView($placement, 'next', new PlacementView('next', [], new PlacementSnapshot('next', 9, 1, [])));
            if ($wake !== 'fact before current outcome' && $wake !== 'facts around current outcome') {
                $master->dispatch();
            }
            self::assertCount(1, $asks(), 'A placement fact preserves an open request to this authority');
            $clock = new ReflectionProperty(ClusterPlacement::class, 'tickNow');
            $now = hrtime(true) / 1e9;
            $clock->setValue($placement, $now);
            $unknown = new PeerRequestOutcome(DeliveryOutcome::Unknown);
            if ($wake === 'old outcome before visit' || $wake === 'old outcome after visit') {
                $this->observeMaster('leader', 10);
                PlacementTopicsFixture::recognize($placement, 'leader', 10);
                if ($wake === 'old outcome after visit') {
                    $master->dispatch();
                    self::assertCount(2, $asks());
                }
                $mesh->completeRequest($first, $unknown);
                self::assertNull($placement->onDemandRetryAt('policy:room'));
            } elseif ($wake === 'facts around current outcome') {
                $mesh->completeRequest($first, $unknown);
                self::assertSame($now + 5.0, $placement->onDemandRetryAt('policy:room'));
                $this->observeMaster('leader', 10);
                PlacementTopicsFixture::recognize($placement, 'leader', 10);
            } else {
                $mesh->completeRequest($first, $unknown);
                $master->dispatch();
                self::assertSame($now + 5.0, $placement->onDemandRetryAt('policy:room'));
                $recoveries = new ReflectionProperty(WorkerServer::class, 'agentRecoveries')->getValue($this->server);
                $timer = $recoveries['policy:room']->timer;
                self::assertSame($now + 5.0, $timer->getDeadline());
                $this->server->wakeAgentRecovery('policy:room');
                $master->dispatch();
                self::assertCount(1, $asks(), 'An ordinary visit preserves the pause');
                if ($wake === 'address fact') {
                    $record = new PlacementRecord('policy', 'room', 'follower', PlacementState::Stopped,
                        placementId: new PlacementId('leader', 7, 2));
                    PlacementTopicsFixture::receiveView($placement, 'next',
                        new PlacementView('next', [], new PlacementSnapshot('next', 9, 2, [$record])));
                } elseif ($wake === 'retry timer' || $wake === 'fact before current outcome') {
                    $clock->setValue($placement, $now + 5.0);
                    $timer->armAt(0.0);
                    $this->loop->tick();
                } else {
                    $this->observeMaster('leader', 10);
                    PlacementTopicsFixture::recognize($placement, 'leader', 10);
                }
            }
            $master->dispatch();
            self::assertCount(2, $asks());
            self::assertNull($placement->onDemandRetryAt('policy:room'));
            [$leader, $second] = $asks()[1];
            $sameAuthority = in_array($wake, ['retry timer', 'address fact', 'fact before current outcome'], true);
            self::assertSame($sameAuthority ? 'next' : 'leader', $leader);
            self::assertSame($sameAuthority ? 9 : 10, $second->authorityTerm);
            $order = new PlacementId($leader, $second->authorityTerm, 1);
            PlaceRequestFixture::receive($placement, $leader, new PeerPlaceAgentDTO('policy', 'room', $order));
            socket_write($peer, (new WorkerAgentStartedDTO('policy:room', 'policy', 'room'))->toJson() . "\n");
            $replacement->read();
            $master->dispatch();
            $replacement->write();
            $frames = array_values(array_filter(array_map(WorkerDTO::factoryWorkerDTO(...),
                explode("\n", trim(socket_read($peer, 8192)))), static fn ($frame) => $frame instanceof DaemonAgentMessageDTO));
            self::assertCount(1, $frames);
            self::assertSame(1, $frames[0]->deliveryId);
            self::assertSame(130000, $frames[0]->deadlineAtMs);
            self::assertSame([], $this->server->outcomes);
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    #[TestWith(['fact after outcome'])]
    #[TestWith(['outcome after facts'])]
    #[TestWith(['new term after outcome'])]
    #[TestWith(['shared startup hold'])]
    #[TestWith(['fact after outcome', false, true])]
    #[TestWith(['fact after outcome', true, false])]
    #[TestWith(['fact after outcome', true, true])]
    #[TestWith(['outcome after facts', true, true])]
    public function testPlacementFactOrderAtTheSelectedIpcFifo(string $turn, bool $firstAddressed = false, bool $secondAddressed = false): void
    {
        [$master, $placement, $mesh, $replacement, $peer, $asks] = $this->openRoomPlacementForIpc();
        try {
            $first = $asks()[0][1];
            PlacementTopicsFixture::receiveView($placement, 'next', new PlacementView('next', [], new PlacementSnapshot('next', 9, 1, [])));
            if ($turn === 'shared startup hold') {
                $signal = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                    new SignalName('B'), new AgentSignalData(new SystemSignalDTO('B')));
                $master->parkSignalAgent(null, $signal, 'policy:room', awaitingPlacement: true);
            }
            $master->dispatch();
            self::assertCount(1, $asks());
            self::assertSame($turn === 'shared startup hold' ? 1 : 0, $master->agentSignalHolds()->getParkedCount());
            $now = hrtime(true) / 1e9;
            new ReflectionProperty(ClusterPlacement::class, 'tickNow')->setValue($placement, $now);
            $this->server->signalTimeMs = 129000;
            $work = [];
            $this->server->setDeliveryCleanup(new DeliveryCleanup(static function (Generator $effect) use (&$work): void {
                $work[] = $effect;
            }));
            $fact = static function (bool $addressed) use ($master, $placement, $now): void {
                if ($addressed) {
                    $master->noteSignalPlacementFact('policy:room');
                } else {
                    $placement->noteNodeOnline('other', $now);
                }
            };
            $fact($firstAddressed);
            if (!$firstAddressed) {
                self::assertCount(1, $work);
                $selection = array_shift($work);
                $selection->next();
            }
            self::assertCount(1, $work, 'The selected FIFO has one scheduled visit');
            $visit = array_shift($work);

            $pause = $turn === 'outcome after facts' || $turn === 'shared startup hold';
            if ($pause) {
                $fact($secondAddressed);
            }
            $mesh->completeRequest($first, new PeerRequestOutcome(DeliveryOutcome::Unknown));
            self::assertSame($now + 5.0, $placement->onDemandRetryAt('policy:room'));
            if ($turn === 'new term after outcome') {
                $this->observeMaster('leader', 10);
                PlacementTopicsFixture::recognize($placement, 'leader', 10);
            } elseif (!$pause) {
                $fact($secondAddressed);
            }
            self::assertCount(1, $asks());
            self::assertSame($now + 5.0, $placement->onDemandRetryAt('policy:room'));
            if ($firstAddressed && !$secondAddressed) {
                self::assertCount(1, $work);
                $selection = array_shift($work);
                $selection->next();
            }
            self::assertSame([], $work, 'The same FIFO already has a visit');
            foreach ($visit as $_) {
            }
            $master->dispatch();
            if ($pause) {
                self::assertCount(1, $asks());
                self::assertSame($now + 5.0, $placement->onDemandRetryAt('policy:room'));
                self::assertSame($turn === 'shared startup hold' ? 1 : 0, $master->agentSignalHolds()->getParkedCount());
                if ($turn === 'shared startup hold') {
                    $timers = new ReflectionProperty(SignalDispatcher::class, 'placementSignalTimers');
                    $timer = $timers->getValue(SignalDispatcherFixture::owner($master))['policy:room'];
                    self::assertSame($now + 5.0, $timer->getDeadline());
                }
                $placement->noteNodeOnline('other', $now);
            }
            $this->drainDeliveryCleanup($work);
            if ($turn === 'shared startup hold') {
                self::assertNull($timer->getDeadline(), 'The IPC retry retired the shared startup deadline');
            }
            $master->dispatch();
            self::assertCount(2, $asks());
            [$leader, $second] = $asks()[1];
            self::assertSame($turn === 'new term after outcome' ? 'leader' : 'next', $leader);
            self::assertSame($turn === 'new term after outcome' ? 10 : 9, $second->authorityTerm);
            self::assertNull($placement->onDemandRetryAt('policy:room'));
            $placement->noteNodeOnline('other', $now);
            $this->drainDeliveryCleanup($work);
            $master->dispatch();
            self::assertCount(2, $asks());

            $this->server->setDeliveryCleanup(SignalDispatcherFixture::owner($master)->workerDeliveryCleanup());
            $order = new PlacementId($leader, $second->authorityTerm, 1);
            PlaceRequestFixture::receive($placement, $leader, new PeerPlaceAgentDTO('policy', 'room', $order));
            socket_write($peer, (new WorkerAgentStartedDTO('policy:room', 'policy', 'room'))->toJson() . "\n");
            $replacement->read();
            self::assertArrayNotHasKey('policy:room', new ReflectionProperty(WorkerServer::class, 'agentAdmissions')->getValue($this->server));
            $master->dispatch();
            $replacement->write();
            $messages = array_filter(array_map(WorkerDTO::factoryWorkerDTO(...), explode("\n", trim(socket_read($peer, 8192)))),
                static fn ($frame) => $frame instanceof DaemonAgentMessageDTO && $frame->signal->signalName->getName() === 'A');
            self::assertSame([1], array_column($messages, 'deliveryId'));
            self::assertSame([130000], array_column($messages, 'deadlineAtMs'));
            self::assertSame([], $this->server->outcomes);
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    #[TestWith(['deadline'])]
    #[TestWith(['canceled'])]
    public function testAnAddressedFactCannotRetryForAFinishedIpcFifo(string $ending): void
    {
        [$master, $placement, $mesh, $replacement, $peer, $asks] = $this->openRoomPlacementForIpc();
        try {
            $now = hrtime(true) / 1e9;
            new ReflectionProperty(ClusterPlacement::class, 'tickNow')->setValue($placement, $now);
            $work = [];
            $this->server->setDeliveryCleanup(new DeliveryCleanup(static function (Generator $effect) use (&$work): void {
                $work[] = $effect;
            }));
            $mesh->completeRequest($asks()[0][1], new PeerRequestOutcome(DeliveryOutcome::Unknown));
            self::assertCount(1, $work);
            $this->server->signalTimeMs = $ending === 'deadline' ? 130000 : 129000;
            $master->noteSignalPlacementFact('policy:room');
            if ($ending === 'canceled') {
                $this->server->refuseAgentRecovery('policy:room');
            }
            self::assertCount(1, $work);
            self::assertSame([], $this->server->outcomes);
            $this->drainDeliveryCleanup($work);
            self::assertSame([[1, 'A', 'policy:room', 'not_delivered', null]], $this->server->outcomes);
            self::assertFalse($this->server->hasPendingAgentOutcomes());
            self::assertSame($now + 5.0, $placement->onDemandRetryAt('policy:room'));

            $decision = new DirectSignalDecision(null);
            $decision->finish(false);
            $this->server->reserveDirectSignal('policy:room', new SignalDTO(new SignalSource(SignalSource::DAEMON),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName('B'), new AgentSignalData(new SystemSignalDTO('B'))), $decision);
            $this->drainDeliveryCleanup($work);
            self::assertTrue($this->server->hasPendingAgentOutcomes());
            self::assertCount(1, $asks());
            self::assertSame($now + 5.0, $placement->onDemandRetryAt('policy:room'));
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    /** @param list<Generator> $work Guarded IPC effects, including work enqueued during a visit */
    private function drainDeliveryCleanup(array &$work): void
    {
        while ($work !== []) {
            foreach (array_shift($work) as $_) {
            }
        }
    }

    /** A parked subscription gets its first placement request on the membership change itself. */
    public function testMembershipWakesAParkedSubscriptionBeforeItsPlacementRetry(): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, SilentWorkerTestHilos::class);
        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('master');
            $network->addNode('slave', NodeRole::Slave, router: Hilos::$sr);
            $network->within('slave', function () use ($network): void {
                Hilos::$cluster->registerPlacementExecutor($this->server);
                $slave = $network->server('slave');
                new ReflectionMethod($slave, 'onStart')->invoke($slave);
                $pipe = $network->link('master', 'slave');
                $network->run();

                $manager = $this->deliveryMaster();
                $placement = Hilos::$cluster->placement();
                $now = hrtime(true) / 1e9;
                new ReflectionProperty($placement, 'tickNow')->setValue($placement, $now);
                Hilos::$sr->queueSignal(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                    new SignalName('policy-page'), new WebSocketPageSubscribeSignalDTO('tab', 'policy-page'));
                $manager->dispatch();
                self::assertSame(1, $manager->agentSignalHolds()->getParkedCount());
                self::assertSame($now + 5.0, $placement->onDemandRetryAt('policy'));

                $master = $network->server('master');
                $network->within('master', static fn () => $master->publishLeadership(3, true));
                $network->run();
                $manager->dispatch();
                $network->run();
                $frames = array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('slave'));
                $asks = array_values(array_filter($frames, static fn (PeerDTO $frame): bool => $frame instanceof PeerPlacementRequestDTO));
                self::assertCount(1, $asks);
                self::assertSame('policy', $asks[0]->agentType);
                self::assertSame(3, $asks[0]->authorityTerm);
            });
        } finally {
            $network->close();
        }
    }

    public function testPageSubscribeAsksForTheStartedFollowerBeforeItsFirstView(): void
    {
        [$master, , $mesh] = $this->startManagedPolicy(follower: true);
        $page = 'policy-page';
        Hilos::$sr->queueSignal(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName($page), new WebSocketPageSubscribeSignalDTO('tab', $page));
        $master->dispatch();
        $asks = array_values(array_filter(array_column($mesh->sent, 1), static fn ($frame) => $frame instanceof PeerPlacementRequestDTO));
        self::assertCount(1, $asks);
        self::assertSame(1, $master->agentSignalHolds()->getParkedCount());
        $timers = new ReflectionProperty(SignalDispatcher::class, 'placementSignalTimers');
        self::assertArrayNotHasKey('policy', $timers->getValue(SignalDispatcherFixture::owner($master)));
        $mesh->answerRequest($asks[0], PeerPlacementVerdictDTO::placed('policy', null, 'follower'));
        $master->dispatch();
        $this->client->write();
        $frames = array_values(array_filter(array_map(WorkerDTO::factoryWorkerDTO(...),
            explode("\n", trim(socket_read($this->peer, 8192)))), static fn ($frame) => $frame instanceof DaemonAgentMessageDTO));
        self::assertCount(1, $frames);
        self::assertSame(SignalTypeConstants::PAGE_SUBSCRIBE, $frames[0]->signal->signalType->getType());
        self::assertSame('policy', $frames[0]->agentId);
        self::assertSame($asks, array_values(array_filter(array_column($mesh->sent, 1),
            static fn ($frame) => $frame instanceof PeerPlacementRequestDTO)));
        self::assertSame([], $timers->getValue(SignalDispatcherFixture::owner($master)));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testOnlyNewDemandCanAskAgainAfterAnIndexedStartLosesItsWorker(bool $fresh): void
    {
        [$master, $placement, $mesh] = $this->startManagedPolicy(follower: true);
        $this->server->requestStart('node_replica');
        $this->arrive(new WorkerAgentStartedDTO('node_replica', 'node_replica'));
        for ($i = 0; $i < 160; ++$i) {
            $this->sendNote('independent', 'node_replica');
        }
        $this->client->write();
        $old = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('old'), new AgentSignalData(new SystemSignalDTO('old')));
        $master->deliverSignalToAgent('policy', 'room', $old);
        $asks = static fn (): array => array_values(array_filter(array_column($mesh->sent, 1),
            static fn ($frame) => $frame instanceof PeerPlacementRequestDTO && $frame->agentIndex === 'room'));
        self::assertCount(1, $asks());
        self::assertTrue($master->agentSignalHolds()->awaitsPlacement('policy:room'));
        [$second, $peer] = $this->replaceHostedWorker();
        try {
            $mesh->holdRtWritesAnswered = true;
            $mesh->answerRequest($asks()[0], PeerPlacementVerdictDTO::placed('policy', 'room', 'follower'));
            PlacementTopicsFixture::receiveView($placement, 'leader', new PlacementView('leader', [], new PlacementSnapshot('leader', 7, 1, [])));
            PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('policy', 'room', new PlacementId('leader', 7, 2)));
            self::assertNotNull($this->roster->getAgent('policy:room'));
            self::assertFalse($this->roster->isAgentStarted('policy:room'));
            $this->roster->queueLastWorkerWrite();
            $write = Hilos::$sr->getNextQueuedSignal()->data;
            $this->closeExitedWorker($second, $peer, $this->server->children[1]);
            if ($fresh) {
                $master->sendToAgent('policy', 'room', 'fresh', new SystemSignalDTO('fresh'));
            }
            $master->dispatch();
            self::assertCount(1, $asks());
            RtSyncStreamSettle::settle($write, true);
            $master->dispatch();
            self::assertCount(1, $asks());
            self::assertSame([], $master->startRefusals);
            self::assertGreaterThan(0, count($this->server->outcomes));
            self::assertLessThan(160, count($this->server->outcomes));
            $mesh->releaseRtWritesAnswered();
            for ($i = 0; $i < 12; ++$i) {
                $master->dispatch();
            }
            self::assertCount($fresh ? 2 : 1, $asks());
            self::assertSame(['old'], $master->startRefusals);
            self::assertSame($fresh ? 1 : 0, $master->agentSignalHolds()->getParkedCount());
        } finally {
            $second->close();
            socket_close($peer);
        }
    }

    public function testTheLossAndItsSynchronousCapacityVerdictSpendOnlyGuardedSteps(): void
    {
        [$master, $placement, $mesh] = $this->startManagedPolicy();
        $dispatcher = SignalDispatcherFixture::owner($master);
        $mesh->holdRtWritesAnswered = true;
        for ($i = 0; $i < 96; ++$i) {
            $this->sendNote('A', 'policy');
        }
        $this->roster->handleSourceInterest(new WorkerSourceInterestDTO([], ['notes'], 1), 1);
        $master->sendToAgent('node_replica', null, 'held at EOF', new SystemSignalDTO('hello'));
        self::assertSame(1, $master->agentSignalHolds()->getParkedCount());
        $master->dispatch();
        $steps = $dispatcher->steps;
        [$replacement, $peer] = $this->replaceHostedWorker();
        try {
            self::assertSame($steps, $dispatcher->steps, 'EOF only schedules reader, lifecycle and IPC work');
            self::assertSame(1, $master->agentSignalHolds()->getParkedCount());
            $master->dispatch();
            self::assertSame(0, $master->agentSignalHolds()->getParkedCount());
            self::assertSame([], $this->server->outcomes);
            $mesh->capabilities['leader'] = ['slots=0'];
            $steps = $dispatcher->steps;
            $mesh->releaseRtWritesAnswered();
            self::assertSame($steps, $dispatcher->steps);
            $state = $dispatcher->signalDispatchState();
            $stopOwner = new PrefixMetadataWorkerServer();
            $state->stop = $dispatcher->newSignalDispatchPrefix($stopOwner, $stopOwner->pendingStopDispatch());
            $state->browsers = $dispatcher->newSignalDispatchPrefix();
            $observations = [];
            $master->atVerdict = static function (Closure $publish) use (&$observations, $dispatcher, $state): void {
                $before = $dispatcher->steps;
                $publish();
                $child = $state->effects[array_key_last($state->effects)];
                $observations[] = [$dispatcher->steps - $before, $child->stopPrefixId, $child->browserPrefixId];
                self::assertNotNull($child->effectCohortId);
            };
            $master->dispatch();
            self::assertSame([[0, $state->stop->id, $state->browsers->id]], $observations);
            self::assertLessThanOrEqual(64, $dispatcher->steps - $steps);
            self::assertNotEmpty($this->server->outcomes);
            self::assertLessThan(64, count($this->server->outcomes));
            for ($i = 0; $i < 12 && (!$state->stop->complete || !$state->browsers->complete); ++$i) {
                $master->dispatch();
            }
            self::assertSame(range(1, 96), array_column($this->server->outcomes, 0));
            self::assertSame(array_fill(0, 96, 'not_delivered'), array_column($this->server->outcomes, 3));
            self::assertNull($placement->localPlacementId('policy'));
            self::assertFalse($this->server->hasPendingAgentOutcomes());
            self::assertSame([], $state->effectCohortCounts);
            self::assertTrue($state->stop->complete);
            self::assertTrue($state->browsers->complete);
        } finally {
            $master->atVerdict = null;
            $replacement->close();
            socket_close($peer);
        }
    }

    /** @param bool $recovering Whether the address is held by the recovery FIFO or by the IPC admission index */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testATerminalPredecessorReleasesTheLaterPlacementGuard(bool $recovering): void
    {
        if ($recovering) {
            $queue = new WorkerAgentRecovery();
            $signal = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName('note'), new AgentSignalData(new SystemSignalDTO('hello')));
            $add = static fn (int $id) => $queue->add(new DaemonAgentMessageDTO('hosted', $signal, deliveryId: $id, deadlineAtMs: 130_000));
        } else {
            $queue = new WorkerAgentAdmissions();
            $channel = new WorkerAgentDeliveries($this->server);
            $add = static fn (int $id) => $queue->add($id, $channel);
        }
        $add(1);
        $queue->refuseThrough(1, null);
        $add(2);
        $guard = $this->client->isRegistered(...);
        $observed = WeakReference::create($guard);
        $queue->refuseThrough(2, $guard);
        unset($guard);
        $add(3);
        self::assertNotNull($observed->get());
        self::assertTrue($queue->refuses(2));
        $queue->remove(2);
        self::assertNull($observed->get());
        self::assertTrue($queue->refuses(1));
        self::assertFalse($queue->refuses(3));
        $queue->remove(1);
        if ($recovering) {
            self::assertSame(3, $queue->head()->deliveryId);
        } else {
            self::assertFalse($queue->precedes(3));
            self::assertSame($channel, $queue->channel(3));
        }
    }

    public function testADeferredVerdictOnlyRefusesAdmissionsThroughItsOriginalCutoff(): void
    {
        $master = $this->deliveryMaster();
        $this->server->requestStart('hosted');
        $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $this->sendNote('A');
        $this->sendNote('B');
        [$replacement, $peer] = $this->replaceHostedWorker();
        try {
            $master->dispatch();
            socket_write($peer, (new WorkerAgentStartedDTO('hosted', 'hosted'))->toJson() . "\n");
            $replacement->read();
            $master->dispatch();
            $master->onAgentNotPlaced('hosted', null, 'unplaced', current: static fn (): bool => true);
            $this->sendNote('C');
            self::assertSame([], $this->server->outcomes);
            $master->dispatch();
            while ($replacement->hasPendingWrite()) {
                $replacement->write();
            }
            $frames = array_values(array_filter(array_map(WorkerDTO::factoryWorkerDTO(...),
                explode("\n", trim(socket_read($peer, 8192)))), static fn ($frame) => $frame instanceof DaemonAgentMessageDTO));
            self::assertCount(1, $frames);
            self::assertSame('C', $frames[0]->signal->signalName->getName());
            self::assertSame(3, $frames[0]->deliveryId);
            self::assertSame([[1, 'A', 'hosted', 'not_delivered', null], [2, 'B', 'hosted', 'not_delivered', null]], $this->server->outcomes);
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    /** @return array{SilentWorkerDeliveryMaster, ClusterPlacement, FakePlacementMesh} Live verdict sink and the original managed worker */
    private function startManagedPolicy(bool $follower = false): array
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, SilentWorkerTestHilos::class);
        $node = $follower ? 'follower' : 'leader';
        $mesh = new FakePlacementMesh([$node => ['slots=10']], linked: $follower ? ['leader'] : [], online: [$node]);
        $placement = new ClusterPlacement($node, $mesh, $this->server);
        PlacementTopicsFixture::forPlacement($placement);
        Hilos::$cluster = new ClusterContext();
        if ($follower) {
            $this->observeMaster('leader', 7);
        } else {
            Hilos::$cluster->registerLeadership(new StandaloneLeadership());
        }
        Hilos::$cluster->registerPlacement($placement);
        Hilos::$cluster->registerWorkerPlacement($placement);
        $master = $this->deliveryMaster();
        Hilos::$cluster->registerPlacementVerdictSink($master);
        if ($follower) {
            PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('policy', null, new PlacementId('leader', 7, 1)));
        } else {
            $placement->onBecameLeader(1000.0, 7);
            $placement->placeAgentOnNode('policy', null, 'leader');
        }
        $this->arrive(new WorkerAgentStartedDTO('policy', 'policy'));
        $master->dispatch();
        self::assertNotNull($placement->confirmedLocalWorkerOrder('policy'));
        return [$master, $placement, $mesh];
    }

    public function testAnUnencodableCalculationHasOneOutcomeBeforeItsRtTurn(): void
    {
        $this->server->requestStart('hosted');
        $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $this->client->write();
        socket_read($this->peer, 8192);
        $this->client->setRtSyncStreamWake(static function (): void {});
        $this->client->rtSyncStream()->send(new RtSyncCreatedSignalData('notes', 'one', ['text' => 'hello']));
        $payload = $this->createStub(SignalDataInterface::class);
        $payload->method('toArray')->willReturn(['estimate' => exp(1000)]);
        $this->sendNote('estimate', payload: $payload);
        self::assertSame([[1, 'estimate', 'hosted', 'not_delivered', null]], $this->server->outcomes);
        self::assertSame([], new ReflectionProperty(WorkerClient::class, 'waitingInTurn')->getValue($this->client));
        $this->client->rtSyncStream()->releaseWaiting();
        self::assertFalse($this->client->hasPendingWrite());
        self::assertSame([], new ReflectionProperty(WorkerServer::class, 'agentAdmissions')->getValue($this->server));
        $this->server->dropClient($this->client);
        self::assertSame([[1, 'estimate', 'hosted', 'not_delivered', null]], $this->server->outcomes);
        self::assertFalse($this->server->hasPendingAgentOutcomes());
    }

    public function testAnOrdinaryRouterDeliveryPassesAnIndependentTailOfUnknownOutcomes(): void
    {
        $master = $this->deliveryMaster();
        $this->server->requestStart('hosted');
        $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        for ($i = 0; $i < 80; ++$i) {
            $this->sendNote('started');
        }
        $this->client->write();
        [$second, $secondPeer] = $this->replaceHostedWorker();
        try {
            $this->server->requestStart('other');
            socket_write($secondPeer, (new WorkerAgentStartedDTO('other', 'other'))->toJson() . "\n");
            $second->read();
            for ($i = 0; $i < 80; ++$i) {
                $this->sendNote('started', 'other');
            }
            $second->write();
            $this->closeExitedWorker($second, $secondPeer, $this->server->children[1]);
        } finally {
            $second->close();
            socket_close($secondPeer);
        }
        $this->pump();
        [$healthy, $peer] = $this->registerWorker();
        try {
            $this->server->requestStart('healthy');
            socket_write($peer, (new WorkerAgentStartedDTO('healthy', 'healthy'))->toJson() . "\n");
            $healthy->read();
            Hilos::$sr->queueSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName('independent'), new AgentSignalData(new SystemSignalDTO('hello')));
            $master->dispatch();
            $healthy->write();
            $signals = array_values(array_filter(array_map(WorkerDTO::factoryWorkerDTO(...), explode("\n", trim(socket_read($peer, 8192)))),
                static fn ($frame) => $frame instanceof DaemonAgentMessageDTO));
            self::assertCount(1, $signals);
            self::assertSame('independent', $signals[0]->signal->signalName->getName());
            self::assertSame('healthy', $signals[0]->agentId);
            self::assertNotEmpty($this->server->outcomes);
            self::assertLessThan(160, count($this->server->outcomes));
            for ($portion = 0; $portion < 8 && $this->server->hasPendingAgentOutcomes(); ++$portion) {
                $master->dispatch();
            }
            self::assertFalse($this->server->hasPendingAgentOutcomes());
            self::assertSame(array_fill(0, 160, 'unknown'), array_column($this->server->outcomes, 3));
        } finally {
            $healthy->close();
            socket_close($peer);
        }
    }

    /** @return iterable<string, array{string}> Fact that releases the first retry or cues its deadline check */
    public static function recoveryWakes(): iterable
    {
        yield 'first byte' => ['write'];
        yield 'head timer' => ['timer'];
        yield 'placement change' => ['placement'];
    }

    #[DataProvider('recoveryWakes')]
    public function testOnlyGuardedDispatchPacksTheNextRecoveryHead(string $fact): void
    {
        $master = $this->deliveryMaster();
        $this->server->requestStart('hosted');
        $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $this->sendNote('A');
        ++$this->server->signalTimeMs;
        $packed = 0;
        $payload = $this->createStub(SignalDataInterface::class);
        $payload->method('toArray')->willReturnCallback(static function () use (&$packed): array {
            ++$packed;
            return [];
        });
        $this->sendNote('B', payload: $payload);
        [$second, $peer] = $this->replaceHostedWorker();
        try {
            $master->dispatch();
            $second->write();
            socket_read($peer, 8192);
            socket_write($peer, (new WorkerAgentStartedDTO('hosted', 'hosted'))->toJson() . "\n");
            $second->read();
            $master->dispatch();
            self::assertTrue($second->hasPendingWrite());
            self::assertSame(1, $packed);
            $this->pump();
            self::assertFalse($this->loop->hasReadyWork());
            if ($fact === 'write') {
                $second->writeLimit = 1;
                $second->write();
                self::assertSame('{', socket_read($peer, 8192));
            } else {
                $this->server->signalTimeMs = 130000;
                if ($fact === 'timer') {
                    $recoveries = new ReflectionProperty(WorkerServer::class, 'agentRecoveries')->getValue($this->server);
                    $recoveries['hosted']->timer->armAt(0.0);
                    $this->loop->tick();
                } else {
                    $master->noteSignalPlacementFact('hosted');
                }
            }
            self::assertTrue($this->loop->hasReadyWork());
            self::assertSame([], $this->server->outcomes);
            self::assertSame(1, $packed);
            $master->dispatch();
            self::assertSame(2, $packed);
            self::assertSame($fact === 'write' ? [] : [[1, 'A', 'hosted', 'not_delivered', null]], $this->server->outcomes);
            $master->dispatch();
            self::assertSame(2, $packed);
        } finally {
            $second->close();
            socket_close($peer);
        }
    }

    public function testPackingAFailedRetryLeavesNoLineForTheRtTurnOrTheNextClose(): void
    {
        $this->server->requestStart('hosted');
        $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $available = true;
        $payload = $this->createStub(SignalDataInterface::class);
        $payload->method('toArray')->willReturnCallback(static function () use (&$available): array {
            if (!$available) {
                throw new LogicException('Fixture value unavailable');
            }
            return [];
        });
        $this->sendNote('retry', payload: $payload);
        [$replacement, $peer] = $this->replaceHostedWorker();
        try {
            $this->pump();
            $replacement->setRtSyncStreamWake(static function (): void {});
            $replacement->rtSyncStream()->send(new RtSyncCreatedSignalData('notes', 'one', ['text' => 'hello']));
            $available = false;
            socket_write($peer, (new WorkerAgentStartedDTO('hosted', 'hosted'))->toJson() . "\n");
            $replacement->read();
            self::assertSame([[1, 'retry', 'hosted', 'not_delivered', null]], $this->server->outcomes);
            $replacement->rtSyncStream()->releaseWaiting();
            $replacement->write();
            self::assertStringNotContainsString('daemon_agent_message', socket_read($peer, 8192));
            $this->server->dropClient($replacement);
            self::assertFalse($this->server->hasPendingAgentOutcomes());
            self::assertCount(1, $this->server->outcomes);
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    public function testFinalWorkerLossReportsTheFollowingSendAfterAnOutcomeSinkThrows(): void
    {
        $master = $this->deliveryMaster();
        $this->server->requestStart('healthy');
        $this->arrive(new WorkerAgentStartedDTO('healthy', 'healthy'));
        $master->dispatch();
        $this->client->write();
        socket_read($this->peer, 8192);
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT, 'hosted', '3'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('independent'), new AgentSignalData(new SystemSignalDTO('note')));
        $this->arrive(new WorkerAgentMessageDTO('hosted:3', $signal, 37), new WorkerAgentMessageDTO('hosted:3', $signal, 38));
        self::assertCount(2, $this->readAgentMessages($master, 2));
        $cause = new LogicException('First outcome notification failed');
        $publish = new ReflectionProperty(WorkerServer::class, 'agentSignalOutcomeSink')->getValue($this->server);
        $this->server->setAgentSignalOutcomeSink(static function (
            DeliveryOutcome $outcome, ?DeliveryRefusal $refusal, string $address, string $name, string $sender, LocalAgentSignalSend $send,
        ) use ($publish, $cause): void {
            $publish($outcome, $refusal, $address, $name, $sender, $send, null);
            if ($send->sendId === 37) {
                throw $cause;
            }
        });
        ob_start();
        try {
            new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($master);
            self::fail('The master must propagate the original notification failure');
        } catch (LogicException $failure) {
            self::assertSame($cause, $failure);
        } finally {
            $output = ob_get_clean();
        }
        foreach ([37, 38] as $id) {
            self::assertSame(1, substr_count($output, "[sendId={$id}] [agentId=hosted:3] Signal independent to healthy: unknown"));
        }
        self::assertFalse($this->server->hasPendingAgentOutcomes());
    }

    public function testShutdownRetainsTheLastWorkerOutcomesAcrossDispatchPortions(): void
    {
        $this->server->requestStart('hosted');
        $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        for ($i = 0; $i < 70; ++$i) {
            $this->sendNote('started');
        }
        $this->client->write();
        $this->sendNote('unwritten');
        $work = [];
        $this->server->setDeliveryCleanup(new DeliveryCleanup(static function (Generator $effect) use (&$work): void {
            $work[] = $effect;
        }));
        $this->server->prepareShutdown();
        $this->process->running = false;
        ($this->process->observeChild)();
        socket_shutdown($this->peer, 1);
        $this->client->read();
        $this->server->dropClient($this->client);
        $this->pump();
        self::assertTrue($this->server->isReadyToShutdown());
        self::assertTrue($this->server->hasPendingAgentOutcomes());
        $losses = array_shift($work);
        $losses->rewind();
        for ($i = 0; $i < 64; ++$i) {
            $losses->next();
        }
        self::assertCount(64, $this->server->outcomes);
        self::assertTrue($this->server->hasPendingAgentOutcomes());
        while ($losses->valid()) {
            $losses->next();
        }
        while ($work !== []) {
            foreach (array_shift($work) as $_) {
            }
        }
        self::assertSame([...array_fill(0, 70, 'unknown'), 'not_delivered'], array_column($this->server->outcomes, 3));
        self::assertSame(range(1, 71), array_column($this->server->outcomes, 0));
        self::assertFalse($this->server->hasPendingAgentOutcomes());
    }

    /** @return iterable<string, array{string}> Terminal facts before the replacement reports its start */
    public static function unsuccessfulReplacements(): iterable
    {
        yield 'original deadline' => ['deadline'];
        yield 'failed start' => ['refused'];
        yield 'worker lost during start' => ['loss'];
    }

    #[DataProvider('unsuccessfulReplacements')]
    public function testAnUnwrittenDeliveryEndsOnceWhenTheReplacementCannotTakeIt(string $ending): void
    {
        $this->server->requestStart('hosted');
        $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $this->sendNote('A');
        [$replacement, $peer] = $this->replaceHostedWorker();
        try {
            $this->pump();
            self::assertSame($replacement, $this->roster->getAgent('hosted')?->getWorkerClient());
            self::assertFalse($this->roster->isAgentStarted('hosted'));
            self::assertSame([], $this->server->outcomes);
            if ($ending === 'deadline') {
                $this->server->signalTimeMs = 130000;
                $recoveries = new ReflectionProperty(WorkerServer::class, 'agentRecoveries')->getValue($this->server);
                $recoveries['hosted']->timer->armAt(0.0);
                $this->pump();
                self::assertSame([[1, 'A', 'hosted', 'not_delivered', null]], $this->server->outcomes);
                socket_write($peer, (new WorkerAgentStartedDTO('hosted', 'hosted'))->toJson() . "\n");
                $replacement->read();
            } elseif ($ending === 'refused') {
                socket_write($peer, (new WorkerAgentStartFailedDTO('hosted', 'hosted', reason: 'unavailable'))->toJson() . "\n");
                $replacement->read();
            } else {
                $this->server->dropClient($replacement);
            }
            self::assertSame([[1, 'A', 'hosted', 'not_delivered', null]], $this->server->outcomes);
            $this->server->wakeAgentRecovery('hosted');
            self::assertCount(1, $this->server->outcomes);
            if ($ending !== 'loss') {
                $replacement->write();
                self::assertStringNotContainsString('daemon_agent_message', socket_read($peer, 8192));
            }
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    public function testLossOfAStartingReplacementRefusesEvenTheUnvisitedPrefix(): void
    {
        $this->server->requestStart('hosted');
        $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $this->sendNote('A');
        $this->sendNote('B');
        $work = [];
        $this->server->setDeliveryCleanup(new DeliveryCleanup(static function (Generator $effect) use (&$work): void {
            $work[] = $effect;
        }));
        [$replacement, $peer] = $this->replaceHostedWorker();
        try {
            $this->server->requestStart('hosted');
            $this->server->dropClient($replacement);
            self::assertSame([], $this->server->outcomes);
            while ($work !== []) {
                foreach (array_shift($work) as $_) {
                }
            }
            self::assertSame([
                [1, 'A', 'hosted', 'not_delivered', null], [2, 'B', 'hosted', 'not_delivered', null],
            ], $this->server->outcomes);
            self::assertFalse($this->roster->hasAgent('hosted'));
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    public function testAWorkerLinkAloneDoesNotAdmitAConfirmedEnvelope(): void
    {
        $this->server->requestStart('hosted');
        $this->sendNote('before');
        $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $this->sendNote('after');
        $this->client->write();
        $messages = array_filter(array_map(WorkerDTO::factoryWorkerDTO(...), explode("\n", trim(socket_read($this->peer, 8192)))),
            static fn ($frame) => $frame instanceof DaemonAgentMessageDTO);
        self::assertSame([null, 1], array_column($messages, 'deliveryId'));
        self::assertSame([null, 130000], array_column($messages, 'deadlineAtMs'));
    }

    /** @return iterable<string, array{bool}> Whether the head goes through the guarded recovery FIFO */
    public static function unwrittenAdmissionPaths(): iterable
    {
        yield 'direct IPC' => [false];
        yield 'recovery FIFO' => [true];
    }

    /** @param bool $recovery Whether the first signal needs the recovery write guard */
    #[DataProvider('unwrittenAdmissionPaths')]
    public function testFullIpcAddressAdmitsAnotherSignalAsSoonAsItsHeadWritesOneByte(bool $recovery): void
    {
        $master = $this->deliveryMaster();
        $sender = new LocalSignalRefusalTestSender($this->server, $this->roster);
        $this->server->requestStart('hosted');
        $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $this->client->write();
        socket_read($this->peer, 8192);
        $this->client->writeLimit = 0;
        $this->sendNote('note-1', writePermitted: $recovery ? static fn (): bool => true : null);
        for ($i = 2; $i <= 1000; $i++) {
            $this->sendNote('note-' . $i);
        }
        $this->client->write();
        $this->sendNote('excess', sender: $sender);

        self::assertSame(['excess'], array_column($sender->frames(), 'signalName'));
        self::assertSame(['hold_full'], array_map(static fn ($frame) => $frame->toArray()['reason'], $sender->frames()));
        self::assertSame([], $this->server->outcomes);

        $this->client->writeLimit = 1;
        $this->client->write();
        self::assertSame(1, $this->client->lastWrite);
        $this->sendNote('after-first-byte', sender: $sender);
        self::assertCount(1, $sender->frames());

        $this->client->writeLimit = null;
        $messages = $this->readAgentMessages($master, 1001);
        self::assertSame(range(1, 1001), array_column($messages, 'deliveryId'));
        self::assertSame(
            [...array_map(static fn (int $id): string => 'note-' . $id, range(1, 1000)), 'after-first-byte'],
            array_map(static fn (DaemonAgentMessageDTO $message): string => $message->signal->signalName->getName(), $messages),
        );
    }

    public function testStartupHoldsMoveToAFullRecoveryAddressWithoutTakingAnotherPlace(): void
    {
        $master = $this->deliveryMaster();
        $sender = new LocalSignalRefusalTestSender($this->server, $this->roster);
        $this->server->requestStart('hosted');
        $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $this->client->write();
        socket_read($this->peer, 8192);
        $this->client->writeLimit = 0;
        $this->sendNote('note-1', writePermitted: static fn (): bool => true);
        for ($i = 2; $i <= 600; $i++) {
            $this->sendNote('note-' . $i);
        }
        for ($i = 601; $i <= 1000; $i++) {
            $name = 'note-' . $i;
            $signal = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName($name), new AgentSignalData(new SystemSignalDTO($name)));
            self::assertSame(AgentDeliveryOutcome::Held, $master->parkSignalAgent(null, $signal, 'hosted'));
        }
        $excess = new SignalDTO(
            new SignalSource(SignalSource::AGENT, LocalSignalRefusalTestSender::TYPE, LocalSignalRefusalTestSender::INDEX),
            new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('excess-before-transfer'),
            new AgentSignalData(new SystemSignalDTO('excess')), localSend: $sender->newSend(),
        );
        self::assertSame(AgentDeliveryOutcome::HoldFull, $master->parkSignalAgent(null, $excess, 'hosted'));
        self::assertSame(['excess-before-transfer'], array_column($sender->frames(), 'signalName'));

        $master->onAgentStarted('hosted');
        for ($portion = 0; $portion < 1000 && $master->agentSignalHolds()->hasAgentCandidates('hosted'); $portion++) {
            $master->dispatch();
        }
        self::assertFalse($master->agentSignalHolds()->hasAgentCandidates('hosted'));
        $this->sendNote('excess-after-transfer', sender: $sender);
        self::assertSame(['excess-before-transfer', 'excess-after-transfer'], array_column($sender->frames(), 'signalName'));
        self::assertSame(['hold_full', 'hold_full'], array_map(static fn ($frame) => $frame->toArray()['reason'], $sender->frames()));

        $this->client->writeLimit = null;
        $messages = $this->readAgentMessages($master, 1000);
        self::assertSame(range(1, 1000), array_column($messages, 'deliveryId'));
        self::assertSame(
            array_map(static fn (int $id): string => 'note-' . $id, range(1, 1000)),
            array_map(static fn (DaemonAgentMessageDTO $message): string => $message->signal->signalName->getName(), $messages),
        );
    }

    public function testTheProtectedResumeCloseReachesTheWorkerAtAFullAddress(): void
    {
        $master = $this->deliveryMaster();
        $this->startNoteHost();
        $this->server->stopAgentsForProtectedMode('restorer', null);
        $this->pump();
        self::assertTrue($this->server->awaitsProtectedModeResume('hosted', null));
        $this->client->write();
        $stop = WorkerDTO::factoryWorkerDTO(trim(socket_read($this->peer, 8192)));
        self::assertInstanceOf(AgentStopDTO::class, $stop);
        self::assertNotNull($stop->stopId);
        $this->arrive(WorkerAgentStoppedDTO::forOrder('hosted', $stop->stopId));

        $holds = $master->agentSignalHolds();
        $slots = [];
        for ($count = 0; $count < AgentSignalHolds::MAX_HELD_PER_AGENT; ++$count) {
            $slots[] = $holds->reserveSlot('hosted');
        }
        $close = new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::CONNECTION_CLOSE),
            new SignalName(SignalTypeConstants::CONNECTION_CLOSE),
            new WebSocketCloseSignalDTO('browser'),
        );
        $dispatch = new SignalDispatch($close, static function (): Generator { yield; });
        self::assertSame(AgentDeliveryOutcome::Held, $master->deliverSignalAgent($dispatch, $this->server, null,
            new AgentDestination('hosted'), $close));
        self::assertSame(1, $holds->getParkedCount());

        $this->server->resumeAgentsForProtectedMode();
        $this->pump();
        $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $messages = $this->readAgentMessages($master, 1);
        self::assertCount(1, $messages);
        self::assertSame('hosted', $messages[0]->agentId);
        self::assertSame(SignalTypeConstants::CONNECTION_CLOSE, $messages[0]->signal->signalType->getType());
        self::assertInstanceOf(WebSocketCloseSignalDTO::class, $messages[0]->signal->data);
        self::assertSame('browser', $messages[0]->signal->data->acceptKey);
        self::assertTrue($holds->isFull('hosted'));
        $slots[0]->release();
        self::assertFalse($holds->isFull('hosted'));
    }

    /**
     * @param SilentWorkerDeliveryMaster $master Advances the next recovery head after a write
     * @param int $count Number of agent messages expected from the worker transport
     * @return list<DaemonAgentMessageDTO> Agent messages in first-byte order
     */
    private function readAgentMessages(SilentWorkerDeliveryMaster $master, int $count): array
    {
        $bytes = '';
        $lines = 0;
        for ($turn = 0; $turn <= $count && $lines < $count; $turn++) {
            $master->dispatch();
            $this->client->write();
            while (($chunk = socket_read($this->peer, 8192)) !== false && $chunk !== '') {
                $bytes .= $chunk;
                $lines += substr_count($chunk, "\n");
            }
        }
        return array_values(array_filter(
            array_map(WorkerDTO::factoryWorkerDTO(...), explode("\n", rtrim($bytes, "\n"))),
            static fn ($frame): bool => $frame instanceof DaemonAgentMessageDTO,
        ));
    }

    /**
     * @param string $name Signal admitted through the ordinary local worker selection
     * @param string $agentId Local singleton address
     * @param ?SignalDataInterface $payload Optional fixture payload
     * @param ?LocalSignalRefusalTestSender $sender Originating worker and agent
     * @param ?Closure(): bool $writePermitted Optional admission through the recovery FIFO
     */
    private function sendNote(
        string $name, string $agentId = 'hosted', ?SignalDataInterface $payload = null,
        ?LocalSignalRefusalTestSender $sender = null, ?Closure $writePermitted = null,
    ): void {
        $signal = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName($name), new AgentSignalData($payload ?? new SystemSignalDTO($name)));
        $this->server->sendSignalToAgent($agentId, null,
            new DaemonAgentMessageDTO($agentId, $signal, writePermitted: $writePermitted,
                senderAgentId: $sender === null ? null : LocalSignalRefusalTestSender::ID, localSend: $sender?->newSend()));
    }

    /** @return SilentWorkerDeliveryMaster Master dispatching the real router and registered worker transport */
    private function deliveryMaster(): SilentWorkerDeliveryMaster
    {
        return $this->master = new SilentWorkerDeliveryMaster($this->roster, $this->loop, $this->server);
    }

    /** @return array{SilentWorkerClient, Socket} Next generation registered in the same process slot */
    private function replaceHostedWorker(): array
    {
        $this->closeExitedWorker($this->client, $this->peer, $this->process);
        $this->pump();
        return $this->registerWorker();
    }

    /**
     * @param SilentWorkerClient $client Channel of the departed worker
     * @param Socket $peer Worker side of the channel
     * @param SilentWorkerProcess $child Process incarnation whose exit is observed first
     */
    private function closeExitedWorker(SilentWorkerClient $client, Socket $peer, SilentWorkerProcess $child): void
    {
        $child->running = false;
        ($child->observeChild)();
        socket_shutdown($peer, 1);
        $client->read();
        $this->server->dropClient($client);
    }

    /**
     * @param int $id Original master assignment
     * @param string $payload Body written to the worker
     * @return DaemonAgentMessageDTO Addressed signal with a fixed deadline
     */
    private function agentDelivery(int $id, string $payload = 'body', ?LocalSignalRefusalTestSender $sender = null): DaemonAgentMessageDTO
    {
        return new DaemonAgentMessageDTO('hosted', new SignalDTO(
            new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('note'), new AgentSignalData(new SystemSignalDTO($payload)),
        ), deliveryId: $id, deadlineAtMs: 200000, senderAgentId: $sender === null ? null : LocalSignalRefusalTestSender::ID,
            localSend: $sender?->newSend());
    }

    public function testObservedExitWithAnOpenProcessHandleLeavesAStartForTheReplacement(): void
    {
        $this->tickAt(110);
        $this->process->running = false;
        $this->process->drainingOutput = true;
        $this->tickAt(160);
        self::assertTrue($this->process->isInFlight());
        $observations = $this->process->statusReads;
        $this->server->requestStart('waiting');
        self::assertTrue($this->server->isAgentAwaitingWorker('waiting'));
        self::assertSame($observations, $this->process->statusReads);
        $this->arrive(new WorkerAgentStoppedDTO('final-report'));
        self::assertSame(['final-report'], $this->roster->stopped);
        $this->process->drainingOutput = false;
        socket_shutdown($this->peer, 1);
        $this->client->read();
        $this->server->dropClient($this->client);
        $this->pump();
        [$replacement, $peer] = $this->registerWorker();
        try {
            $this->pump();
            self::assertSame($replacement, $this->roster->getAgent('waiting')?->getWorkerClient());
            self::assertSame(1, $this->server->workerRestarts24h());
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    public function testDepartingRegularWorkerWithoutAPoolMinimumPromisesNoSeat(): void
    {
        new ReflectionProperty(WorkerServer::class, 'minRegular')->setValue($this->server, 0);
        $this->tickAt(110);
        $this->tickAt(160);
        $this->server->dropClient($this->client);
        try {
            $this->server->requestStart('no_seat');
            self::fail('A departing worker cannot promise a seat');
        } catch (NoSuitableWorkerException) {
            self::assertFalse($this->server->isAgentAwaitingWorker('no_seat'));
        }
        $this->client->now = 165;
        ($this->process->observeChild)();
        $this->pump();
        self::assertCount(1, $this->server->children);
        self::assertSame(0, $this->server->workerRestarts24h());
    }

    public function testEofAndShutdownAfterTermKeepTheOriginalEscalation(): void
    {
        $base = $this->startNativeClock();
        $this->tickAt($base + 10);
        ob_start();
        try {
            $this->tickAt($base + 65);
        } finally {
            $log = ob_get_clean();
        }
        self::assertStringContainsString('silent for 65s past its allowance (no declaration)', $log);
        socket_shutdown($this->peer, 1);
        $this->client->read();
        self::assertTrue($this->client->shouldClose());
        $this->server->dropClient($this->client);
        $this->server->prepareShutdown();
        self::assertSame(['TERM'], $this->process->signals);
        $this->client->now = $base + 70;
        $this->pump();
        self::assertSame(['TERM', 'KILL'], $this->process->signals);
        self::assertFalse($this->server->isReadyToShutdown());
        $this->process->running = false;
        ($this->process->observeChild)();
        self::assertTrue($this->server->isReadyToShutdown());
    }

    #[DataProvider('graceExitObservers')]
    public function testAnExitDuringGraceCancelsTheOldKillBeforeTheIndexIsReused(bool $processFirst): void
    {
        $this->tickAt(110);
        $this->tickAt(160);
        $oldWake = $this->process->observeChild;
        $participant = ReHydrateRound::workerParticipant(1);
        $this->roster->openReHydrateRound(null, null, null, [$participant], 300);
        socket_write($this->peer, (new WorkerAgentStoppedDTO('final-report'))->toJson() . "\n");
        socket_shutdown($this->peer, 1);
        $this->process->running = false;
        if ($processFirst) {
            $oldWake();
        }
        $this->tickAt(165);
        self::assertFalse($this->client->shouldClose());
        self::assertNull($this->client->silenceWatch()->killAt());
        self::assertCount(1, $this->server->children);
        self::assertNull($this->roster->pollReHydrateVerdict(165));
        $this->client->read();
        self::assertSame(['final-report'], $this->roster->stopped);
        self::assertTrue($this->client->shouldClose());
        $this->server->dropClient($this->client);
        self::assertTrue($this->roster->pollReHydrateVerdict(165)->complete);
        $this->pump();
        $this->client->now = 180;
        $oldWake();
        $this->server->killSilentWorker($this->client);
        self::assertSame(['TERM'], $this->process->signals);
        self::assertSame([], $this->server->children[1]->signals);
    }

    /** @return iterable<string, array{bool}> */
    public static function graceExitObservers(): iterable
    {
        yield 'process event first' => [true];
        yield 'kill deadline first' => [false];
    }

    public function testAProcessGetsItsFullGraceFromTheActualTerm(): void
    {
        $this->process->onTerm = function (): void {
            $this->client->now += 10;
        };
        $this->tickAt(110);
        $this->tickAt(160);
        $this->tickAt(174.99);
        self::assertSame(['TERM'], $this->process->signals);
        $this->tickAt(175);
        self::assertSame(['TERM', 'KILL'], $this->process->signals);
    }

    public function testOrdinaryShutdownOwnsAWorkerThatHasNotBeenCondemned(): void
    {
        $this->tickAt(110);
        $this->server->prepareShutdown();
        $this->tickAt(160);
        $this->tickAt(165);
        self::assertSame(['shutdown'], $this->process->signals);
        self::assertFalse($this->client->silenceWatch()->isStopping());
    }

    public function testAWorkerThatOutlivesItsClosedLinkIsStoppedAndReplaced(): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, SilentWorkerTestHilos::class);
        $base = $this->startNativeClock();
        $this->server->requestStart('node_replica');
        $this->server->dropClient($this->client);
        self::assertSame(['TERM'], $this->process->signals);
        self::assertCount(1, $this->server->children);
        self::assertTrue($this->server->isAgentAwaitingWorker('node_replica'));
        $this->client->now = $base + 4.99;
        $this->pump();
        self::assertSame(['TERM'], $this->process->signals);
        self::assertCount(1, $this->server->children);
        $this->client->now = $base + 5;
        ob_start();
        try {
            $this->pump();
        } finally {
            $log = ob_get_clean();
        }
        self::assertSame(['TERM', 'KILL'], $this->process->signals);
        self::assertStringContainsString('Worker #1 [type=regular] outlived its closed link by 5s; SIGKILL', $log);
        self::assertCount(2, $this->server->children);
        self::assertSame(1, $this->server->workerRestarts24h());
        [$replacement, $peer] = $this->registerWorker();
        try {
            $this->pump();
            $replacement->write();
            self::assertStringContainsString((new AgentStartDTO('node_replica', startSequence: 2))->toJson() . "\n", socket_read($peer, 8192));
            self::assertSame($replacement, $this->roster->getAgent('node_replica')?->getWorkerClient());
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    public function testAWorkerLeavingWithinTheGraceOfItsClosedLinkIsNotKilled(): void
    {
        $base = $this->startNativeClock();
        ob_start();
        try {
            $this->server->dropClient($this->client);
            $signalsAtClose = $this->process->signals;
            $this->client->now = $base + 2;
            $this->process->running = false;
            ($this->process->observeChild)();
            $this->pump();
            $childrenAfterExit = count($this->server->children);
            $this->client->now = $base + 5;
            $this->pump();
        } finally {
            $log = ob_get_clean();
        }
        self::assertSame(['TERM'], $signalsAtClose);
        self::assertSame(2, $childrenAfterExit);
        self::assertSame(['TERM'], $this->process->signals);
        self::assertStringNotContainsString('outlived', $log);
        self::assertSame([], $this->server->children[1]->signals);
    }

    public function testAStoppingNodeKeepsTheLinkClosureFromSendingTerm(): void
    {
        $this->server->prepareShutdown();
        $this->server->dropClient($this->client);
        $this->pump();
        self::assertSame(['shutdown'], $this->process->signals);
        self::assertFalse($this->client->silenceWatch()->isStopping());
    }

    public function testLateMasterGivesAnExpiredDeclarationAFreshSilenceWindow(): void
    {
        $this->arrive(new WorkerLongOperationDTO('agent', 'copy', 20));
        $this->tickAt(110);
        $this->tickAt(185.01);
        self::assertSame([], $this->process->signals);
        self::assertSame(120.0, $this->client->busy()->untilMonotonic);
        $this->tickAt(245);
        self::assertSame([], $this->process->signals);
        $this->tickAt(245.02);
        self::assertSame(['TERM'], $this->process->signals);
    }

    public function testBusyRegularQueuesAStartAndAFreshFrameReleasesIt(): void
    {
        $this->arrive(new WorkerLongOperationDTO('agent', 'copy', 1e308));
        $revision = $this->server->rosterRevision();
        $this->tickAt(110);
        $this->tickAt(110 + 86400);
        $this->tickAt(111 + 86400);
        self::assertSame(8_640_000_000_000_000, $this->client->busy()->untilEpochMs);
        self::assertSame([], $this->process->signals);
        $this->server->requestStart('waiting');
        $this->pump();
        self::assertTrue($this->server->isAgentAwaitingWorker('waiting'));
        self::assertNull($this->server->placedWorkerId('waiting', null));
        socket_write($this->peer, '{"type":"worker_pong"}');
        $this->client->read();
        self::assertSame($revision, $this->server->rosterRevision());
        socket_write($this->peer, "\n");
        $this->client->read();
        $this->pump();
        self::assertNull($this->client->busy());
        self::assertGreaterThan($revision, $this->server->rosterRevision());
        self::assertSame(1, $this->server->placedWorkerId('waiting', null));
        self::assertCount(1, $this->server->children);
    }

    /** The worker reads a stop of either agent only after the operation one of them declared. */
    public function testEveryAgentOfABusyWorkerIsBusyUntilItsNextFrame(): void
    {
        $this->startNoteHost();
        $this->server->requestStart('other');
        self::assertNull($this->server->busyUntilMs('hosted', null));
        $busy = $this->declareNoteWorkerBusy(10, 'other');

        self::assertSame($busy->untilEpochMs, $this->server->busyUntilMs('hosted', null));
        self::assertSame($busy->untilEpochMs, $this->server->busyUntilMs('other', null));

        $this->arrive(new WorkerPongDTO());
        self::assertNull($this->server->busyUntilMs('hosted', null));
    }

    /** The only worker is busy, and an agent still waiting for one has nothing to wait out. */
    public function testAnAgentWithoutAWorkerIsNotBusy(): void
    {
        $this->arrive(new WorkerLongOperationDTO('agent', 'copy', 20));
        $this->server->requestStart('waiting');
        $this->pump();
        self::assertTrue($this->server->isAgentAwaitingWorker('waiting'));

        self::assertNull($this->server->busyUntilMs('waiting', null));
        self::assertNull($this->server->busyUntilMs('never-started', null));
    }

    #[TestWith(['started'])]
    #[TestWith(['startup hold'])]
    #[TestWith(['direct predecessor'])]
    #[TestWith(['busy'])]
    #[TestWith(['RT then busy'])]
    public function testMixedDirectSignalsKeepAddressOrderThroughTheFirstByte(string $wait): void
    {
        $master = $this->deliveryMaster();
        if ($wait === 'startup hold') {
            $this->server->requestStart('hosted');
            $this->client->write();
            socket_read($this->peer, 8192);
        } else {
            $this->startNoteHost();
        }
        if ($wait === 'direct predecessor') {
            $holds = $master->agentSignalHolds();
            foreach (['left', 'right'] as $tab) {
                $page = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                    new SignalName('page'), new WebSocketPageSubscribeSignalDTO($tab, 'page'));
                $holds->add(new ParkedAgentSignal($page, 'hosted', 0.0, false));
            }
            // Both holds are logically canceled while their entries still need a predecessor walk.
            $left = $holds->cancelConnection('left');
            $right = $holds->cancelConnection('right');
        }
        if ($wait === 'RT then busy') {
            $this->client->setRtSyncStreamWake(static function (): void {});
            $this->client->rtSyncStream()->send(new RtSyncCreatedSignalData('notes', 'one', ['text' => 'hello']));
        }
        $this->client->epochUs = 100_000_000;
        if ($wait === 'busy') {
            $this->declareNoteWorkerBusy(10);
        }

        $master->sendToAgent('hosted', null, 'first', new SystemSignalDTO('first'));
        $master->sendToAgent('hosted', null, 'progress', new SilentWorkerProgress('progress'));
        $master->sendToAgent('hosted', null, 'last', new SystemSignalDTO('last'));
        if ($wait === 'direct predecessor') {
            iterator_to_array($left);
            iterator_to_array($right);
        }
        $master->dispatch();
        if ($wait === 'startup hold') {
            self::assertSame(3, $master->agentSignalHolds()->getParkedCount());
            $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        }
        if ($wait === 'RT then busy') {
            $this->declareNoteWorkerBusy(10);
            $this->client->rtSyncStream()->pump(new RtWorkBudget());
            $this->client->write();
            self::assertInstanceOf(WorkerRtSyncStreamDTO::class, WorkerDTO::factoryWorkerDTO(trim(socket_read($this->peer, 8192))));
        }
        if ($wait === 'busy' || $wait === 'RT then busy') {
            self::assertFalse($this->client->hasPendingWrite());
            $this->arrive(new WorkerPongDTO());
        }

        $messages = $this->readAgentMessages($master, 3);
        self::assertSame(['first', 'progress', 'last'], array_map(static fn ($message) => $message->signal->signalName->getName(), $messages));
        self::assertSame([1, null, 2], array_column($messages, 'deliveryId'));
        self::assertSame([130000, null, 130000], array_column($messages, 'deadlineAtMs'));
        self::assertSame('unconfirmed', $messages[1]->signal->meta['delivery']);
        self::assertArrayNotHasKey('deliveryId', $messages[1]->toArray());
        self::assertArrayNotHasKey('deadlineAtMs', $messages[1]->toArray());
        $this->arrive(new WorkerAgentSignalOutcomeDTO(1, DeliveryOutcome::Done));
        $this->arrive(new WorkerAgentSignalOutcomeDTO(2, DeliveryOutcome::Done));
        $this->closeExitedWorker($this->client, $this->peer, $this->process);
        $master->dispatch();
        self::assertSame([[1, 'first', 'hosted', 'done', null], [2, 'last', 'hosted', 'done', null]], $this->server->outcomes);
    }

    #[TestWith(['before admission'])]
    #[TestWith(['before first byte'])]
    public function testAnUnconfirmedWriteRechecksPermissionAndReleasesItsFollower(string $revoked): void
    {
        $master = $this->deliveryMaster();
        $this->startNoteHost();
        $sender = new LocalSignalRefusalTestSender($this->server, $this->roster);
        $permitted = $revoked !== 'before admission';
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT, LocalSignalRefusalTestSender::TYPE, LocalSignalRefusalTestSender::INDEX),
            new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName('progress'),
            new AgentSignalData(new SilentWorkerProgress('progress')), ['delivery' => 'unconfirmed']);
        $this->client->setRtSyncStreamWake(static function (): void {});
        $this->client->rtSyncStream()->send(new RtSyncCreatedSignalData('notes', 'one', ['text' => 'hello']));
        $this->server->sendSignalToAgent('hosted', null, new DaemonAgentMessageDTO(
            'hosted', $signal, writePermitted: static function () use (&$permitted): bool {
                return $permitted;
            },
            senderAgentId: LocalSignalRefusalTestSender::ID, localSend: $sender->newSend(),
        ));
        $this->sendNote('last', sender: $sender);
        $permitted = true;
        $this->client->rtSyncStream()->pump(new RtWorkBudget());
        $permitted = $revoked === 'before admission';
        $messages = $this->readAgentMessages($master, 2);
        self::assertSame(['last'], array_map(static fn ($message) => $message->signal->signalName->getName(), $messages));
        self::assertSame([1], array_column($messages, 'deliveryId'));
        self::assertSame([], $sender->frames());
    }

    public function testBusySiblingKeepsSignalsInOrderUntilTheNextCompleteFrame(): void
    {
        $master = $this->deliveryMaster();
        $this->startNoteHost();
        $this->server->requestStart('other');
        $this->arrive(new WorkerAgentStartedDTO('other', 'other'));
        self::assertSame($this->client, $this->roster->getAgent('other')?->getWorkerClient());
        $this->client->write();
        socket_read($this->peer, 8192);
        $busy = $this->declareNoteWorkerBusy(10, 'other');
        $this->server->signalTimeMs = $busy->untilEpochMs - 5_000;
        $deadline = $this->server->signalTimeMs + 30_000;
        $this->sendNote('first');
        ++$this->server->signalTimeMs;
        $this->sendNote('second');
        $master->dispatch();
        self::assertFalse($this->client->hasPendingWrite());
        $heldByAgent = new ReflectionProperty($master->agentSignalHolds(), 'heldByAgent');
        self::assertSame(['hosted' => 2], $heldByAgent->getValue($master->agentSignalHolds()));

        $this->server->signalTimeMs = $busy->untilEpochMs;
        socket_write($this->peer, (new WorkerPongDTO())->toJson());
        $this->client->read();
        $master->dispatch();
        self::assertSame($busy, $this->client->busy());
        self::assertFalse($this->client->hasPendingWrite());

        socket_write($this->peer, "\n");
        $this->client->read();
        $messages = $this->readAgentMessages($master, 2);
        self::assertSame([1, 2], array_column($messages, 'deliveryId'));
        self::assertSame([$deadline, $deadline + 1], array_column($messages, 'deadlineAtMs'));
        self::assertSame(['first', 'second'], array_map(static fn ($message) => $message->signal->signalName->getName(), $messages));
        self::assertSame([], $heldByAgent->getValue($master->agentSignalHolds()));
    }

    /**
     * @param int $receivedAtUs Receipt time on the master in Unix microseconds
     * @param float $allowanceSeconds Duration declared by the worker
     * @param int $untilMs Expected end in epoch milliseconds
     */
    #[TestWith([150_900_000, 30.25, 181_150])]
    #[TestWith([150_900_000, 30.25 + 2 ** -48, 181_150])]
    #[TestWith([1_767_225_600_149_500, 30.0015, 1_767_225_630_151])]
    public function testTheDeclaredUntilAtOrAfterTheDeadlineRefusesTheOriginalSender(int $receivedAtUs, float $allowanceSeconds, int $untilMs): void
    {
        $master = $this->deliveryMaster();
        $sender = new LocalSignalRefusalTestSender($this->server, $this->roster);
        $this->startNoteHost();
        $this->client->epochUs = $receivedAtUs;
        $busy = $this->declareNoteWorkerBusy($allowanceSeconds);
        self::assertSame($untilMs, $busy->untilEpochMs);
        $this->server->signalTimeMs = $untilMs - 30_001;
        $this->sendNote('after-deadline', sender: $sender);
        ++$this->server->signalTimeMs;
        $this->sendNote('at-deadline', sender: $sender);
        $master->dispatch();

        self::assertFalse($this->client->hasPendingWrite());
        self::assertFalse($this->server->hasPendingAgentOutcomes());
        self::assertSame([], $this->server->outcomes);
        $frames = array_map(static fn ($frame) => $frame->toArray(), $sender->frames());
        self::assertSame(['after-deadline', 'at-deadline'], array_column($frames, 'signalName'));
        foreach ($frames as $index => $frame) {
            self::assertSame([
                'type' => WorkerConstants::MESSAGE_DAEMON_AGENT_SIGNAL_OUTCOME,
                'agentId' => LocalSignalRefusalTestSender::ID,
                'sendId' => $index + 1,
                'signalName' => $frame['signalName'],
                'addressee' => 'hosted',
                'outcome' => 'refused',
                'reason' => 'busy',
                'until' => $untilMs,
            ], $frame);
        }
        self::assertFalse(socket_read($this->peer, 8192));
    }

    /** @param bool $behindRt Whether RT, instead of an unwritable socket, is holding the first byte */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testTheDirectDeadlineSettlesWithoutTheNextRtOrSocketEvent(bool $behindRt): void
    {
        $master = $this->deliveryMaster();
        $this->startNoteHost();
        if ($behindRt) {
            $this->client->setRtSyncStreamWake(static function (): void {});
            $this->client->rtSyncStream()->send(new RtSyncCreatedSignalData('notes', 'one', ['text' => 'hello']));
        } else {
            self::assertTrue(socket_set_option($this->client->getSocket(), SOL_SOCKET, SO_SNDBUF, 4096));
            $filler = new PlainSocketTransport($this->client->getSocket());
            while ($filler->write(str_repeat('f', 65536)) > 0) {
            }
        }
        $this->sendNote('waiting');
        if (!$behindRt) {
            $this->client->write();
            self::assertSame(0, $this->client->lastWrite);
        }
        $heldByAgent = new ReflectionProperty($master->agentSignalHolds(), 'heldByAgent');
        self::assertSame(['hosted' => 1], $heldByAgent->getValue($master->agentSignalHolds()));
        $timers = new ReflectionProperty(WorkerServer::class, 'directSignalTimers')->getValue($this->server);
        self::assertCount(1, $timers);
        foreach ($timers as $message => $timer) {
            self::assertSame(130_000, $message->deadlineAtMs);
            $this->server->signalTimeMs = 130_000;
            $timer->armAt(0.0);
        }
        $this->pump();
        self::assertSame([[1, 'waiting', 'hosted', 'not_delivered', null]], $this->server->outcomes);
        self::assertSame([], $heldByAgent->getValue($master->agentSignalHolds()));
        self::assertCount(0, $timers);

        if ($behindRt) {
            $this->client->rtSyncStream()->pump(new RtWorkBudget());
        } else {
            while (($chunk = socket_read($this->peer, 8192)) !== false && $chunk !== '') {
            }
        }
        $this->client->write();
        $this->pump();
        self::assertCount(1, $this->server->outcomes);
        while (($bytes = socket_read($this->peer, 8192)) !== false && $bytes !== '') {
            self::assertStringNotContainsString('waiting', $bytes);
        }
    }

    public function testANewDeclarationRefusesAnAlreadyWaitingHead(): void
    {
        $master = $this->deliveryMaster();
        $sender = new LocalSignalRefusalTestSender($this->server, $this->roster);
        $this->startNoteHost();
        $busy = $this->declareNoteWorkerBusy(10);
        $this->server->signalTimeMs = $busy->untilEpochMs - 5_000;
        $this->sendNote('wait', sender: $sender);
        $master->dispatch();
        self::assertSame([], $sender->frames());
        self::assertFalse($this->client->hasPendingWrite());

        $replacement = $this->declareNoteWorkerBusy(120.125);
        $master->dispatch();
        $frame = $sender->frames()[0]->toArray();
        self::assertSame('wait', $frame['signalName']);
        self::assertSame('busy', $frame['reason']);
        self::assertSame($replacement->untilEpochMs, $frame['until']);
        $this->arrive(new WorkerPongDTO());
        $master->dispatch();
        self::assertCount(1, $sender->frames());
        self::assertFalse($this->client->hasPendingWrite());
        self::assertFalse($this->server->hasPendingAgentOutcomes());
    }

    #[TestWith([true, false, false])]
    #[TestWith([false, false, false])]
    #[TestWith([true, true, false])]
    #[TestWith([false, true, false])]
    #[TestWith([false, false, true])]
    #[TestWith([true, true, true])]
    public function testBusyIsRecheckedBeforeTheFirstByte(bool $behindRt, bool $guarded, bool $refused): void
    {
        $master = $this->deliveryMaster();
        $sender = new LocalSignalRefusalTestSender($this->server, $this->roster);
        $this->startNoteHost();
        $this->server->signalTimeMs = 1_800_000_000_151;
        $deadline = $this->server->signalTimeMs + 30_000;
        if ($behindRt) {
            $this->client->setRtSyncStreamWake(static function (): void {});
            $this->client->rtSyncStream()->send(new RtSyncCreatedSignalData('notes', 'one', ['text' => 'hello']));
        }
        $this->sendNote('first', sender: $sender, writePermitted: $guarded ? static fn (): bool => true : null);
        $this->sendNote('second', sender: $sender);
        if (!$behindRt) {
            self::assertTrue(socket_set_option($this->client->getSocket(), SOL_SOCKET, SO_SNDBUF, 4096));
            $filler = new PlainSocketTransport($this->client->getSocket());
            while ($filler->write(str_repeat('f', 65536)) > 0) {
            }
            $this->client->write();
            self::assertSame(0, $this->client->lastWrite);
            while (($chunk = socket_read($this->peer, 8192)) !== false && $chunk !== '') {
                self::assertSame(str_repeat('f', strlen($chunk)), $chunk);
            }
        }

        $this->server->signalTimeMs = 1_800_000_000_900;
        $this->client->epochUs = 1_800_000_000_900_600;
        // The shorter declaration ends about a tenth of a microsecond before the deadline.
        $declared = $this->declareNoteWorkerBusy($refused ? 120.125 : 29.2503999);
        if ($behindRt) {
            $this->client->rtSyncStream()->pump(new RtWorkBudget());
        }
        while ($this->client->hasPendingWrite()) {
            $this->client->write();
        }
        $master->dispatch();
        self::assertFalse($this->client->hasPendingWrite());
        if (!$refused) {
            self::assertSame([], $sender->frames());
            self::assertSame($deadline, $declared->untilEpochMs);
        }
        $heldByAgent = new ReflectionProperty($master->agentSignalHolds(), 'heldByAgent');
        self::assertSame($refused ? [] : ['hosted' => 2], $heldByAgent->getValue($master->agentSignalHolds()));
        if ($behindRt) {
            $frames = array_map(WorkerDTO::factoryWorkerDTO(...), explode("\n", trim(socket_read($this->peer, 8192))));
            self::assertNotEmpty($frames);
            foreach ($frames as $frame) {
                self::assertInstanceOf(WorkerRtSyncStreamDTO::class, $frame);
            }
        } else {
            self::assertFalse(socket_read($this->peer, 8192));
        }
        self::assertSame([], $this->server->outcomes);

        ++$this->server->signalTimeMs;
        $this->arrive(new WorkerPongDTO());
        if ($refused) {
            $master->dispatch();
            $frames = array_map(static fn ($frame) => $frame->toArray(), $sender->frames());
            self::assertSame(['first', 'second'], array_column($frames, 'signalName'));
            self::assertSame(['busy', 'busy'], array_column($frames, 'reason'));
            self::assertSame([$declared->untilEpochMs, $declared->untilEpochMs], array_column($frames, 'until'));
            self::assertFalse($this->client->hasPendingWrite());
            return;
        }
        self::assertSame([], $sender->frames());
        $messages = $this->readAgentMessages($master, 2);
        self::assertSame([1, 2], array_column($messages, 'deliveryId'));
        self::assertSame([$deadline, $deadline], array_column($messages, 'deadlineAtMs'));
        self::assertSame(['first', 'second'], array_map(static fn ($message) => $message->signal->signalName->getName(), $messages));
        self::assertSame([], $sender->frames());
        self::assertSame([], $heldByAgent->getValue($master->agentSignalHolds()));
    }

    public function testTheFirstByteKeepsItsDeliveryWhenBusyRefusesTheNextLine(): void
    {
        $master = $this->deliveryMaster();
        $sender = new LocalSignalRefusalTestSender($this->server, $this->roster);
        $this->startNoteHost();
        $busy = $this->declareNoteWorkerBusy(5);
        $this->server->signalTimeMs = $busy->untilEpochMs;
        $this->arrive(new WorkerPongDTO());
        $this->sendNote('started', sender: $sender);
        $this->sendNote('unwritten', sender: $sender);
        $this->client->writeLimit = 1;
        $this->client->write();
        $firstByte = socket_read($this->peer, 8192);
        self::assertSame('{', $firstByte);
        self::assertCount(1, new ReflectionProperty(WorkerServer::class, 'directSignalTimers')->getValue($this->server));

        $declared = $this->declareNoteWorkerBusy(120.125);
        $this->client->writeLimit = null;
        while ($this->client->hasPendingWrite()) {
            $this->client->write();
        }
        $message = WorkerDTO::factoryWorkerDTO($firstByte . trim(socket_read($this->peer, 8192)));
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $message);
        self::assertSame('started', $message->signal->signalName->getName());
        self::assertSame(1, $message->deliveryId);
        $this->arrive(new WorkerAgentSignalOutcomeDTO(1, DeliveryOutcome::Done));
        $master->dispatch();
        self::assertSame([[1, 'started', 'hosted', 'done', null]], $this->server->outcomes);
        $frames = array_map(static fn ($frame) => $frame->toArray(), $sender->frames());
        self::assertSame(['unwritten'], array_column($frames, 'signalName'));
        self::assertSame(['busy'], array_column($frames, 'reason'));
        self::assertSame([$declared->untilEpochMs], array_column($frames, 'until'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testANumberedFollowerKeepsItsOutcomeWhileTheUnconfirmedHeadWaits(bool $longBusy): void
    {
        $master = $this->deliveryMaster();
        $sender = new LocalSignalRefusalTestSender($this->server, $this->roster);
        $this->startNoteHost();
        $this->client->epochUs = 100_000_000;
        $busy = $this->declareNoteWorkerBusy($longBusy ? 40 : 10);
        $master->sendToAgent('hosted', null, 'progress', new SilentWorkerProgress('progress'));
        $this->sendNote('waiting', sender: $sender);
        $master->dispatch();
        if (!$longBusy) {
            self::assertSame([], $sender->frames());
            $this->server->signalTimeMs += 30_000;
            $recoveries = new ReflectionProperty(WorkerServer::class, 'agentRecoveries')->getValue($this->server);
            $recoveries['hosted']->timer->armAt(0.0);
            $this->pump();
            $master->dispatch();
        }
        $expected = $longBusy ? DeliveryOutcome::Refused : DeliveryOutcome::NotDelivered;
        self::assertSame([$expected], array_column($sender->frames(), 'outcome'));
        if ($longBusy) {
            self::assertSame('busy', $sender->frames()[0]->toArray()['reason']);
            self::assertSame($busy->untilEpochMs, $sender->frames()[0]->toArray()['until']);
        }
        self::assertFalse($this->client->hasPendingWrite());
        $this->arrive(new WorkerPongDTO());
        $messages = $this->readAgentMessages($master, 1);
        self::assertSame(['progress'], array_map(static fn ($message) => $message->signal->signalName->getName(), $messages));
        self::assertNull($messages[0]->deliveryId);
    }

    public function testAnUnwrittenBusySignalEndsAtItsOriginalDeadline(): void
    {
        $master = $this->deliveryMaster();
        $sender = new LocalSignalRefusalTestSender($this->server, $this->roster);
        $this->startNoteHost();
        $busy = $this->declareNoteWorkerBusy(10);
        $this->server->signalTimeMs = $busy->untilEpochMs - 5_000;
        $this->sendNote('waiting', sender: $sender);
        $master->dispatch();
        self::assertTrue($this->server->hasPendingAgentOutcomes());
        self::assertFalse($this->client->hasPendingWrite());
        $this->server->signalTimeMs += 30_000;
        $recoveries = new ReflectionProperty(WorkerServer::class, 'agentRecoveries')->getValue($this->server);
        $recoveries['hosted']->timer->armAt(0.0);
        $this->pump();
        $master->dispatch();
        self::assertSame([[1, 'waiting', 'hosted', 'not_delivered', null]], $this->server->outcomes);
        $this->arrive(new WorkerPongDTO());
        $master->dispatch();
        self::assertFalse($this->client->hasPendingWrite());
        self::assertFalse($this->server->hasPendingAgentOutcomes());
        self::assertSame([DeliveryOutcome::NotDelivered], array_column($sender->frames(), 'outcome'));
        self::assertCount(1, $this->server->outcomes);
    }

    public function testUnwrittenSignalsWaitingForBusyFollowTheReplacementInOrder(): void
    {
        $master = $this->deliveryMaster();
        $this->startNoteHost();
        $busy = $this->declareNoteWorkerBusy(10);
        $this->server->signalTimeMs = $busy->untilEpochMs - 5_000;
        $deadline = $this->server->signalTimeMs + 30_000;
        $master->sendToAgent('hosted', null, 'waiting', new SystemSignalDTO('waiting'));
        $master->sendToAgent('hosted', null, 'progress', new SilentWorkerProgress('progress'));
        $master->sendToAgent('hosted', null, 'following', new SystemSignalDTO('following'));
        $master->dispatch();
        self::assertFalse($this->client->hasPendingWrite());
        [$replacement, $peer] = $this->replaceHostedWorker();
        try {
            $master->dispatch();
            $this->pump();
            self::assertSame($replacement, $this->roster->getAgent('hosted')?->getWorkerClient());
            socket_write($peer, (new WorkerAgentStartedDTO('hosted', 'hosted'))->toJson() . "\n");
            $replacement->read();
            ++$this->server->signalTimeMs;
            $this->sendNote('new');
            for ($turn = 0; $turn < 4; ++$turn) {
                $master->dispatch();
                $replacement->write();
            }
            $messages = array_filter(
                array_map(WorkerDTO::factoryWorkerDTO(...), explode("\n", trim(socket_read($peer, 8192)))),
                static fn ($frame): bool => $frame instanceof DaemonAgentMessageDTO,
            );
            self::assertSame(['waiting', 'following', 'new'], array_values(array_map(
                static fn ($message) => $message->signal->signalName->getName(), $messages,
            )));
            self::assertSame([1, 2, 3], array_column($messages, 'deliveryId'));
            self::assertSame([$deadline, $deadline, $deadline + 1], array_column($messages, 'deadlineAtMs'));
            self::assertSame([], $this->server->outcomes);
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    public function testAConditionalDirectPositionWaitsWithItsOriginalDeadline(): void
    {
        [$master] = $this->startManagedPolicy(follower: true);
        $page = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName('replica'), new WebSocketPageSubscribeSignalDTO('tab', 'replica'));
        $master->deliverSignalToAgent('node_replica', null, $page);
        $master->dispatch();
        $this->arrive(new WorkerAgentStartedDTO('node_replica', 'node_replica'));
        $this->client->write();
        socket_read($this->peer, 8192);
        $busy = $this->declareNoteWorkerBusy(10);
        $this->server->signalTimeMs = $busy->untilEpochMs - 5_000;
        $deadline = $this->server->signalTimeMs + 30_000;
        $cleanup = $master->agentSignalHolds()->cancelConnection('tab');
        $master->sendToAgent('node_replica', null, 'direct', new SystemSignalDTO('direct'));
        iterator_to_array($cleanup);
        ++$this->server->signalTimeMs;
        $master->dispatch();
        self::assertFalse($this->client->hasPendingWrite());
        $this->arrive(new WorkerPongDTO());
        $messages = $this->readAgentMessages($master, 1);
        self::assertCount(1, $messages);
        self::assertSame('direct', $messages[0]->signal->signalName->getName());
        self::assertSame(1, $messages[0]->deliveryId);
        self::assertSame($deadline, $messages[0]->deadlineAtMs);
    }

    private function startNoteHost(): void
    {
        $this->server->requestStart('hosted');
        $this->arrive(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $this->client->write();
        socket_read($this->peer, 8192);
    }

    /**
     * @param float $seconds Allowance declared through the worker IPC
     * @param string $agentId Agent that declared the operation
     * @return WorkerBusy Declaration used to align the controlled delivery clock
     */
    private function declareNoteWorkerBusy(float $seconds, string $agentId = 'hosted'): WorkerBusy
    {
        $this->arrive(new WorkerLongOperationDTO($agentId, 'copy', $seconds));
        $busy = $this->client->busy();
        self::assertNotNull($busy);
        return $busy;
    }

    public function testHeldFrameCountsOnceAndReplayingItLeavesTheNewestDeclarationInPlace(): void
    {
        $this->client->setRtSyncStreamWake(static function (): void {});
        $stream = new RtSyncStreamChannel(function (RtSyncStreamFrame $frame): void {
            $this->arrive(new WorkerRtSyncStreamDTO($frame));
        }, static function (): void {});
        $stream->send(new RtSyncCreatedSignalData('notes', 'one', ['text' => 'hello']));
        self::assertTrue($this->client->rtSyncStream()->isReading());
        $this->arrive(new WorkerLongOperationDTO('agent', 'first', 100));
        $this->client->noteOrderSent(WorkerConstants::MESSAGE_DB_RE_READ);
        $this->arrive(new WorkerAgentStoppedDTO('held'));
        self::assertNull($this->client->busy());
        self::assertNull($this->client->silenceWatch()->lastOrder());
        self::assertSame([], $this->roster->stopped);
        $this->arrive(new WorkerLongOperationDTO('agent', 'second', 200), new WorkerLongOperationDTO('agent', 'third', 300));
        $busy = $this->client->busy();
        self::assertSame('third', $busy->what);
        $this->client->noteOrderSent(WorkerConstants::MESSAGE_DB_REHYDRATE);
        $this->client->now = 105;
        $channel = $this->client->rtSyncStream();
        for ($i = 0; $i < 32 && $channel->isReading(); ++$i) {
            $channel->pump(new RtWorkBudget());
        }
        self::assertFalse($channel->isReading());
        $this->client->read();
        self::assertSame(['held'], $this->roster->stopped);
        self::assertSame($busy, $this->client->busy());
        self::assertSame(WorkerConstants::MESSAGE_DB_REHYDRATE, $this->client->silenceWatch()->lastOrder());
        self::assertSame(110.0, $this->client->silenceWatch()->pingAt());
        $this->arrive(new WorkerPongDTO());
        self::assertNull($this->client->busy());
    }

    /** @return array{SilentWorkerClient, Socket} Registered connection and the worker end of its socket */
    private function registerWorker(): array
    {
        [$client, $peer] = $this->openWorker();
        socket_write($peer, $this->server->children[array_key_last($this->server->children)]->registration->toJson() . "\n");
        $client->read();
        return [$client, $peer];
    }

    /** @return array{SilentWorkerClient, Socket} Accepted connection before the master has read its registration */
    private function openWorker(): array
    {
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        [$socket, $peer] = $pair;
        socket_set_nonblock($socket);
        socket_set_nonblock($peer);
        $client = new SilentWorkerClient($socket, $this->roster, $this->server);
        $this->server->acceptWorker($client);
        return [$client, $peer];
    }

    /** @return float Origin that puts every simulated native deadline in the monotonic past */
    private function startNativeClock(): float
    {
        $this->client->now = floor(hrtime(true) / 1e9) - 200;
        $this->arrive(new WorkerPongDTO());
        return $this->client->now;
    }

    private function arrive(WorkerDTO ...$frames): void
    {
        foreach ($frames as $frame) {
            socket_write($this->peer, $frame->toJson() . "\n");
        }
        $this->client->read();
    }

    private function tickAt(float $now): void
    {
        $this->client->now = $now;
        $this->client->onTick();
    }

    private function pump(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            $this->loop->tick();
        }
    }
}

abstract class SilentWorkerTestHilos extends Hilos
{
    public static function getCommandAgentRoutes(): array
    {
        return ['fixture:echo' => 'hosted'];
    }

    public static function getHttpAgentRoutes(): array
    {
        return ['GET' => ['/fixture' => 'hosted']];
    }

    public const array AGENTS = [
        'node_replica' => [AgentRegistryKey::SCOPE => AgentScope::NODE],
        'policy' => [AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY],
    ];

    public static function getPageRoutes(): array
    {
        return ['policy-page' => 'policy'];
    }

    public static function getAgentSignalRoutes(): array
    {
        return ['independent' => 'healthy', 'routed-policy' => 'policy', 'indexed-note' => 'healthy', 'node-note' => 'healthy'];
    }

    public static function getAgentSignalIndexFields(): array
    {
        return ['indexed-note' => 'room', 'node-note' => 'room'];
    }

    public static function getAgentSignalNodeFields(): array
    {
        return ['node-note' => 'node'];
    }
}

final class SilentWorkerDeliveryMaster extends DaemonManager
{
    /** @var ?Closure(Closure): void Observes the actual synchronous placement callback around the master's sink */
    public ?Closure $atVerdict = null;

    /** @var list<string> Original signals receiving the master's ordinary start refusal */
    public array $startRefusals = [];

    /** @var list<string> Original signals receiving the master's placement refusal */
    public array $unreachable = [];

    /** @var list<string> Connections whose subscriptions received a placement refusal */
    public array $unreachableTabs = [];

    /** @var ?Closure(SignalDTO): void Runs after predecessor discovery and before the addressed delivery */
    public ?Closure $beforeAgentDelivery = null;

    /** @var ?Closure(): void Runs after the destination has accepted the attempt */
    public ?Closure $afterAgentDelivery = null;

    /** @var ?Closure(): void Runs as the indexed hold returns to local worker selection */
    public ?Closure $afterSignalPark = null;

    /** @var ?Throwable One accounting failure after the dispatch portion releases its signal */
    public ?Throwable $dispatchAccountingFailure = null;

    public ?AgentSignalMesh $mesh = null;

    /**
     * @param SilentWorkerRoster $roster The worker server's live roster
     * @param ?EventLoop $loop Native loop for dispatch wakes and head deadlines, absent for manual dispatch
     * @param SilentWorkerServer $server IPC transport whose reads and writes the fixture advances explicitly
     * @param ?SignalRouter $router Existing FIFO selected at master creation
     */
    public function __construct(private readonly SilentWorkerRoster $roster, ?EventLoop $loop, SilentWorkerServer $server,
        private readonly ?SignalRouter $router = null)
    {
        parent::__construct();
        if ($loop !== null) {
            $this->eventLoop = $loop;
        }
        $this->registerServer($server);
        $server->setClientSocketAttacher(static function (): void {});
        if ($loop !== null) {
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this);
        }
    }

    /** @var list<Throwable> Original failures reported by either worker connection guard */
    public array $connectionFailures = [];

    protected function onContainedFailure(ContainedFailure $failure): void
    {
        $this->connectionFailures[] = $failure->failure;
    }

    public function dispatch(): void
    {
        new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this);
    }

    public function afterSignalDispatch(): void
    {
        parent::afterSignalDispatch();
        if ($this->dispatchAccountingFailure !== null) {
            $failure = $this->dispatchAccountingFailure;
            $this->dispatchAccountingFailure = null;
            throw $failure;
        }
    }

    public function onAgentNotPlaced(
        string $agentType, ?string $agentIndex, string $reason, ?PlacementRecovery $recovery = null, ?Closure $current = null,
    ): void {
        $publish = fn () => parent::onAgentNotPlaced($agentType, $agentIndex, $reason, $recovery, $current);
        if ($this->atVerdict === null) {
            $publish();
        } else {
            ($this->atVerdict)($publish);
        }
    }

    public function deliverSignalAgent(
        SignalDispatch $dispatch, WorkerServer $workers, ?AgentSignalMesh $mesh,
        AgentAddressedDestination $destination, SignalDTO $signal,
    ): AgentDeliveryOutcome
    {
        $this->beforeAgentDelivery?->__invoke($signal);
        $outcome = parent::deliverSignalAgent($dispatch, $workers, $this->mesh ?? $mesh, $destination, $signal);
        $this->afterAgentDelivery?->__invoke();
        return $outcome;
    }

    public function parkSignalAgent(
        ?SignalDispatch $dispatch, SignalDTO $signal, string $agentId, bool $awaitingPlacement = false, bool $localOnly = false,
        bool $awaitingResume = false, bool $awaitingPlacementOrder = false,
    ): AgentDeliveryOutcome {
        $outcome = parent::parkSignalAgent($dispatch, $signal, $agentId, $awaitingPlacement, $localOnly, $awaitingResume, $awaitingPlacementOrder);
        $this->afterSignalPark?->__invoke();
        return $outcome;
    }

    protected function answerUnreachableSubscription(SignalDTO $signal): void
    {
        $this->unreachable[] = $signal->signalName->getName();
        if ($signal->data instanceof WebSocketPageSubscribeSignalDTO) {
            $this->unreachableTabs[] = $signal->data->acceptKey;
        }
        parent::answerUnreachableSubscription($signal);
    }

    protected function answerStartRefusedSubscription(SignalDTO $signal): void
    {
        $this->startRefusals[] = $signal->signalName->getName();
        parent::answerStartRefusedSubscription($signal);
    }

    protected function createSignalDispatcher(): SignalDispatcher
    {
        return new class($this) extends SignalDispatcher {
            public int $steps = 0;

            public function runSignalPortion(SignalDispatch $dispatch, int $steps): void
            {
                $this->steps += $steps;
                parent::runSignalPortion($dispatch, $steps);
            }
        };
    }

    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return $this->roster;
    }

    protected function createSignalRouter(): SignalRouter
    {
        return $this->router ?? new class extends SignalRouter {
            protected function hilosClass(): string
            {
                return SilentWorkerTestHilos::class;
            }
        };
    }
}

final class SilentWorkerProgress extends SystemSignalDTO implements UnconfirmedSignalData
{
}

final class SilentWorkerClient extends WorkerClient
{
    public float $now = 100.0;
    public ?int $epochUs = null;
    public ?int $writeLimit = null;
    public ?int $lastWrite = null;

    protected function onTransportWrite(int $written, int $retained): void
    {
        parent::onTransportWrite($written, $retained);
        $this->lastWrite = $written;
    }

    protected function bytesToWrite(): string
    {
        return substr(parent::bytesToWrite(), 0, $this->writeLimit);
    }

    public function pulseNow(): float
    {
        return $this->now;
    }

    /** @return int Controlled wall-clock reading in Unix microseconds, or the system reading if unset */
    protected function pulseEpochUs(): int
    {
        return $this->epochUs ?? parent::pulseEpochUs();
    }
}

final class SilentWorkerRoster extends AgentManagerDaemon
{
    public array $stopped = [];

    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        return new class extends AbstractAgentDaemon {
            public function requiresMonopolisticProcess(): bool
            {
                return false;
            }
        };
    }

    /** Leaves one preceding write with the real roster barrier until the fixture consumes its dispatch carrier. */
    public function queueLastWorkerWrite(): void
    {
        parent::handleWorkerRtSyncStream(
            RtSyncStreamOperation::fromSignalData(new RtSyncCreatedSignalData('notes', 'one', ['text' => 'hello']), 1),
            static function (): void {},
        );
    }

    public function handleWorkerRtSyncStream(RtSyncStreamOperation $operation, Closure $settled, ?SignalDispatch $origin = null): void
    {
        $settled(true, $origin);
    }

    public function handleAgentStopped(WorkerAgentStoppedDTO $dto): void
    {
        $this->stopped[] = $dto->agentId;
        parent::handleAgentStopped($dto);
    }
}

final class SilentWorkerServer extends WorkerServer
{
    /** @var list<SilentWorkerProcess> */
    public array $children = [];

    /** @var list<array{int, string, string, string, ?string}> */
    public array $outcomes = [];

    /** @var list<DaemonAgentMessageDTO> */
    public array $unwritten = [];

    public bool $captureUnwritten = false;
    public int $signalTimeMs = 100000;

    /** @var ?Closure(bool): void Observes the worker delivery door before and after admission */
    public ?Closure $atSignalAdmission = null;

    public function sendSignalToAgent(
        string $agentType, ?string $agentIndex, DaemonAgentMessageDTO $messageDto, ?AgentStartSink $immediateStartSink = null,
    ): void {
        $this->atSignalAdmission?->__invoke(false);
        parent::sendSignalToAgent($agentType, $agentIndex, $messageDto, $immediateStartSink);
        $this->atSignalAdmission?->__invoke(true);
    }

    protected function agentSignalTimeMs(): int
    {
        return $this->signalTimeMs;
    }

    /**
     * @param WorkerAgentDelivery $delivery Settled obligation recorded by the test server
     * @param DeliveryOutcome $outcome Final verdict recorded as its string value
     * @param ?DeliveryRefusal $refusal Refusal reason recorded as its string value when present
     */
    public function finishAgentDelivery(WorkerAgentDelivery $delivery, DeliveryOutcome $outcome, ?DeliveryRefusal $refusal = null): void
    {
        parent::finishAgentDelivery($delivery, $outcome, $refusal);
        $this->outcomes[] = [$delivery->deliveryId, $delivery->signalName, $delivery->agentId, $outcome->value, $refusal?->reason->value];
    }

    protected function recoverUnwrittenAgentDelivery(DaemonAgentMessageDTO $message): void
    {
        if ($this->captureUnwritten) {
            $this->unwritten[] = $message;
            return;
        }
        parent::recoverUnwrittenAgentDelivery($message);
    }

    public function requestStart(string $agentType): void
    {
        $this->startAgent($agentType);
    }

    public function acceptWorker(WorkerClient $client): void
    {
        $this->addClient($client);
    }

    public function launchChild(bool $monopolistic): SilentWorkerProcess
    {
        $this->startWorker($monopolistic);
        return $this->children[array_key_last($this->children)];
    }

    protected function createWorkerProcess(int $workerIndex, bool $isMonopolistic, int $launch): Process
    {
        $child = new SilentWorkerProcess(new WorkerRegisterDTO($workerIndex, $isMonopolistic, $launch));
        $this->children[] = $child;
        return $child;
    }

    protected function onStart(): void
    {
    }

    protected function publishProtectedModeAgentDiagnostics(): void
    {
    }
}

final class SilentWorkerProcess extends Process
{
    public bool $running = true;
    public int $statusReads = 0;
    public bool $drainingOutput = false;
    public bool $failRead = false;
    public array $signals = [];
    public int $retiredObservations = 0;
    public Closure $observeChild;
    public ?Closure $onTerm = null;

    public function __construct(public readonly WorkerRegisterDTO $registration)
    {
    }

    public function attachEventLoop(EventLoop $loop, callable $onReady): void
    {
        $this->observeChild = $onReady(...);
        parent::attachEventLoop($loop, $onReady);
    }

    public function getStatus(): array
    {
        ++$this->statusReads;
        if (!$this->running) {
            new ReflectionProperty(Process::class, 'exitObserved')->setValue($this, true);
        }
        return [self::STATUS_RUNNING => $this->running];
    }

    public function isInFlight(): bool
    {
        return $this->running || $this->drainingOutput;
    }

    public function stopFromStatus(array $status): void
    {
        $this->recordSignal($status, 'TERM');
        $this->onTerm?->__invoke();
    }

    public function killFromStatus(array $status): void
    {
        $this->recordSignal($status, 'KILL');
    }

    private function recordSignal(array $status, string $signal): void
    {
        if ($status[self::STATUS_RUNNING]) {
            $this->signals[] = $signal;
        }
    }

    public function stop(?float $shutdownTimeout = null): void
    {
        $this->signals[] = 'shutdown';
    }

    public function tick(): void
    {
        if ($this->failRead) {
            throw new FailedToReadStdOutException('Worker output pipe failed');
        }
    }

    public function halt(): void
    {
        ++$this->retiredObservations;
    }

    public function __destruct()
    {
        $this->detachEventLoop();
    }
}
