<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Generator;
use Hilos\Cluster\ClientSignalSink;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\Topic\ConnectionsApplied;
use Hilos\Cluster\Peer\Topic\ConnectionsOrder;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerNetwork;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerPipe;
use Closure;
use Hilos\Core\Daemon\ConnectionOrderWrite;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Daemon\PendingPageDelivery;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Hilos\Tests\Unit\Cluster\Peer\PeerWaiterScenario;
use PHPUnit\Framework\Attributes\TestWith;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessConnectionsMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tests\Unit\ProtectedMode\ClusterProtectedModeTestRtContext;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * A remote page access announcement reaches every worker once and stops there (HIL-1306).
 */
final class DaemonManagerPeerPageAccessReassessTest extends TestCase
{
    protected function tearDown(): void
    {
        Hilos::$sr = null;

        parent::tearDown();
    }

    /** @param ConnectionsOrderKind $kind Remote reassessment criterion to deliver to each worker */
    #[TestWith([ConnectionsOrderKind::ReassessUser])]
    #[TestWith([ConnectionsOrderKind::ReassessConnection])]
    public function testAReassessmentOrderIsWrittenToEveryWorkerWithoutAnEcho(ConnectionsOrderKind $kind): void
    {
        $daemon = new PeerPageAccessReassessTestManager();
        $workers = $daemon->addWorkers();
        $orders = $kind === ConnectionsOrderKind::ReassessUser
            ? [new ConnectionsOrder(1, 'node-a', 'local-start', $kind, userId: 41)]
            : [
                new ConnectionsOrder(1, 'node-a', 'local-start', $kind, acceptKey: 'ak-1'),
                new ConnectionsOrder(2, 'node-a', 'local-start', $kind, acceptKey: 'ak-2'),
            ];

        foreach ($orders as $order) {
            $source = new ConnectionsApplied('node-b', 'remote-start', $order->id);
            foreach ([ConnectionOrderResult::Deferred, ConnectionOrderResult::Applied] as $expected) {
                $delivery = $daemon->applyConnectionOrder($order, $source, static fn (): bool => true);
                foreach ($delivery as $_) {
                }
                self::assertSame($expected, $delivery->getReturn());
            }
        }

        foreach ($workers->framesPerWorker() as $frames) {
            self::assertCount(count($orders), $frames);
            foreach ($frames as $index => $line) {
                $frame = WorkerDTO::factoryWorkerDTO($line);
                if ($kind === ConnectionsOrderKind::ReassessUser) {
                    self::assertInstanceOf(WorkerPageAccessReassessMessageDTO::class, $frame);
                    self::assertSame(41, $frame->userId);
                } else {
                    self::assertInstanceOf(WorkerPageAccessReassessConnectionsMessageDTO::class, $frame);
                    self::assertSame([$orders[$index]->acceptKey], $frame->acceptKeys);
                }
            }
        }
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testTheOrderWaitsForEveryOriginalIpcToAcceptTheDelimiter(): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('node-a');
            $network->within('node-a', function (): void {
                $daemon = new PeerPageAccessReassessTestManager();
                $workers = new PeerPageAccessReassessTestWorkerServer();
                $daemon->registerServer($workers);
                $line = (new WorkerPageAccessReassessConnectionsMessageDTO(['tab-a']))->toJson() . "\n";
                $first = new ScriptedPeerPipe('node-a', 'first-worker');
                $second = new ScriptedPeerPipe('node-a', 'second-worker', strlen($line) - 1);
                $one = $workers->attachScriptedWorker($first, 1, $daemon->getAgentManagerDaemon());
                $two = $workers->attachScriptedWorker($second, 2, $daemon->getAgentManagerDaemon());
                $order = new ConnectionsOrder(1, 'node-a', 'local-start', ConnectionsOrderKind::ReassessConnection, 'tab-a');
                $source = new ConnectionsApplied('node-b', 'remote-start', $order->id);

                $attempt = static function () use ($daemon, $order, $source): ConnectionOrderResult {
                    $delivery = $daemon->applyConnectionOrder($order, $source, static fn (): bool => true);
                    foreach ($delivery as $_) {
                    }
                    return $delivery->getReturn();
                };
                $this->assertSame(ConnectionOrderResult::Deferred, $attempt());
                $one->write();
                $two->write();
                $this->assertSame($line, $first->acceptorEnd()->read(strlen($line)));
                $this->assertSame(substr($line, 0, -1), $second->acceptorEnd()->read(strlen($line)));

                $late = new ScriptedPeerPipe('node-a', 'late-worker');
                $three = $workers->attachScriptedWorker($late, 3, $daemon->getAgentManagerDaemon());
                $this->assertSame(ConnectionOrderResult::Deferred, $attempt());
                $this->assertFalse($one->hasPendingWrite());
                $this->assertFalse($three->hasPendingWrite());
                $this->assertSame([], $second->acceptorEnd()->deliveredFrames);

                $two->write();
                $this->assertSame("\n", $second->acceptorEnd()->read(strlen($line)));
                $this->assertSame(ConnectionOrderResult::Applied, $attempt());
                $this->assertSame([rtrim($line, "\n")], $first->acceptorEnd()->deliveredFrames);
                $this->assertSame($first->acceptorEnd()->deliveredFrames, $second->acceptorEnd()->deliveredFrames);
            });
        } finally {
            $network->close();
        }
    }

    #[TestWith([false], 'window opens while RT still owns the IPC turn')]
    #[TestWith([true], 'window opens after the RT turn but before the first byte')]
    public function testAnOrdinaryOrderWaitsForTheWindowBudgetWhenItsFirstByteIsStillQueued(bool $releaseEarly): void
    {
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        $rt = new ClusterProtectedModeTestRtContext();
        $rt->mountFeatureRuntime([]);
        $rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::create());
        RtTruthSourceRegistry::registerDaemon(ProtectedModeRuntime::RT_ITEM);
        try {
            $network->addNode('node-a', rt: $rt);
            $network->within('node-a', static function () use ($loop, $releaseEarly): void {
                $daemon = new PeerPageAccessReassessTestManager();
                $workers = new PeerPageAccessReassessTestWorkerServer();
                $daemon->registerServer($workers);
                $work = $workers->circleWork();
                $work->bind($loop);
                $pipe = new ScriptedPeerPipe('node-a', 'worker');
                $worker = $workers->attachScriptedWorker($pipe, 1, $daemon->getAgentManagerDaemon());
                $worker->attachEventLoop($loop, $worker->write(...));
                try {
                    $released = false;
                    $pump = static function (RtSyncStreamChannel $stream) use (&$released): void {
                        if ($released) {
                            while ($stream->pump(new RtWorkBudget())) {
                            }
                        }
                    };
                    $worker->setRtSyncStreamWake($pump);
                    $stream = $worker->rtSyncStream();
                    $stream->send(new RtSyncCreatedSignalData('orders', 'earlier', ['rank' => 1]));

                    $order = new ConnectionsOrder(1, 'node-a', 'local-start', ConnectionsOrderKind::ReassessConnection, 'tab-a');
                    $source = new ConnectionsApplied('node-b', 'remote-start', $order->id);
                    $attempt = static function () use ($daemon, $order, $source): ConnectionOrderResult {
                        $delivery = $daemon->applyConnectionOrder($order, $source, static fn (): bool => true);
                        foreach ($delivery as $_) {
                        }
                        return $delivery->getReturn();
                    };
                    self::assertSame(ConnectionOrderResult::Deferred, $attempt());
                    self::assertFalse($worker->hasPendingWrite());
                    $released = true;
                    if ($releaseEarly) {
                        $pump($stream);
                    }

                    Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerificationWindow(new ProtectedModeQuiesceData(
                        'manual_maintenance', 'index', null, 'node-a', 'operator-session', 'freeze-window',
                    ), null);
                    $budget = $work->transportBudget();
                    self::assertNotNull($budget->takeExact($budget->availableBytes()));
                    if (!$releaseEarly) {
                        $pump($stream);
                    }
                    $worker->write();
                    $reader = $pipe->acceptorEnd();
                    $earlier = $reader->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES);
                    self::assertInstanceOf(WorkerRtSyncStreamDTO::class, WorkerDTO::factoryWorkerDTO(rtrim($earlier, "\n")));
                    $worker->write();
                    self::assertSame('', $reader->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES));

                    $line = (new WorkerPageAccessReassessConnectionsMessageDTO(['tab-a']))->toJson() . "\n";
                    $bytes = '';
                    for ($turn = 0; $turn < 8 && strlen($bytes) < strlen($line); ++$turn) {
                        $loop->tick();
                        $bytes .= $reader->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES);
                    }
                    self::assertSame($line, $bytes);
                    self::assertSame(ConnectionOrderResult::Applied, $attempt());
                    self::assertFalse($work->hasWork());

                    // Settling the order releases the delivery's last reference to the original line.
                    $budget = $work->transportBudget();
                    self::assertNotNull($budget->takeExact($budget->availableBytes()));
                    unset($attempt, $order);
                    self::assertTrue($work->hasWork());
                    for ($turn = 0; $turn < 8 && $work->hasWork(); ++$turn) {
                        $loop->tick();
                    }
                    self::assertFalse($work->hasWork());
                } finally {
                    $worker->close();
                    $work->bind(null);
                }
            });
        } finally {
            RtTruthSourceRegistry::unregisterDaemon(ProtectedModeRuntime::RT_ITEM);
            $loop->close();
            $network->close();
        }
    }

    public function testAnEmptyWorkerRosterCompletesAfterCheckingTheLocalPort(): void
    {
        $daemon = new PeerPageAccessReassessTestManager();
        $order = new ConnectionsOrder(1, 'node-a', 'local-start', ConnectionsOrderKind::ReassessUser, userId: 41);
        $source = new ConnectionsApplied('node-b', 'remote-start', $order->id);
        $attempt = static function () use ($daemon, $order, $source): ConnectionOrderResult {
            $delivery = $daemon->applyConnectionOrder($order, $source, static fn (): bool => true);
            foreach ($delivery as $_) {
            }
            return $delivery->getReturn();
        };

        $this->assertSame(ConnectionOrderResult::Deferred, $attempt());
        $daemon->registerServer(new PeerPageAccessReassessTestWorkerServer());
        $this->assertSame(ConnectionOrderResult::Applied, $attempt());
    }

    #[TestWith([PageHandoffIdentity::GRANTED])]
    #[TestWith([PageHandoffIdentity::REFUSED])]
    #[TestWith([PageHandoffIdentity::PROBE])]
    public function testOnlyAnUnwrittenGrantRefusesTheOriginalHandoff(string $proof): void
    {
        $manager = new PeerPageAccessReassessTestManager();
        $manager->registerServer(new PeerPageAccessReassessTestWorkerServer());
        PeerWaiterScenario::run($manager, function (PeerWaiterScenario $peer) use ($manager, $proof): void {
            $identity = new PageHandoffIdentity('connections', 7, null);
            $pending = new PendingPageDelivery('ak', 'room', 'handoff', [], 'reader', 'b', handoff: true, identity: $identity);
            $dispatcher = SignalDispatcherFixture::owner($manager);
            $dispatcher->recordPendingPageDelivery($pending);
            $pages = $dispatcher->pendingPageIndex();
            $sourceId = $pages->sourceId($pending);
            self::assertNotNull($sourceId);

            $peer->network->addNode('browser');
            $peer->network->link('browser', 'a');
            $peer->network->run();
            $locations = new ClusterClientLocation('a');
            $locations->applySnapshot('browser', ['ak']);
            Hilos::$cluster->registerClientLocation($locations);
            $receiver = $this->createMock(ClientSignalSink::class);
            $receiver->expects(self::exactly($proof === PageHandoffIdentity::GRANTED ? 1 : 0))
                ->method('deliverSignalToClient')->willReturnCallback(static function (
                    string $acceptKey, SignalDTO $signal,
                ) use ($identity): void {
                    self::assertSame('ak', $acceptKey);
                    self::assertSame(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $signal->signalName->getName());
                    self::assertSame('handoff', $signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID]);
                    self::assertSame('handoff', $signal->meta[PageHandoffIdentity::META_TERMINAL_REFUSAL]);
                    self::assertEquals($identity, PageHandoffIdentity::fromMeta($signal->meta));
                });
            $peer->network->within('browser', static fn () => Hilos::$cluster->registerClientSignalSink($receiver));

            $request = new WebSocketPageSubscribeSignalDTO('ak', 'room', deliveryId: 'handoff');
            $probe = $proof === PageHandoffIdentity::PROBE;
            $peer->cut();
            $peer->send(new SignalDTO(
                new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_UNSUBSCRIBE), new SignalName('room'),
                new WebSocketPageUnsubscribeSignalDTO('ak'), [WebSocketPageSubscribeSignalDTO::DELIVERY_ID => 'handoff'],
            ));
            $peer->send(new SignalDTO(
                new SignalSource($probe ? SignalSource::AGENT : SignalSource::DAEMON),
                new SignalType($probe ? SignalTypeConstants::WS_USER : SignalTypeConstants::PAGE_ACCESS_REASSESS),
                new SignalName($probe ? SignalTypeConstants::PAGE_ACCESS_REASSESS : 'room'),
                $probe ? new WebSocketSignalData($request, targetAcceptKey: 'ak') : $request,
                [...$identity->toMeta(), PageHandoffIdentity::META_PROOF => $proof],
            ));
            $peer->end();
            $peer->network->run();
            self::assertSame($pending, $pages->candidate($sourceId));
            self::assertFalse($pending->awaitsRecovery);
            self::assertSame($proof === PageHandoffIdentity::GRANTED, $pages->hasNodeRefusal($sourceId));
            if ($proof === PageHandoffIdentity::GRANTED) {
                self::assertSame(1, Hilos::$sr->getQueuedSignalCount());
                new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($manager);
                $peer->network->run();
                self::assertFalse($pages->hasNodeRefusal($sourceId));
            }
            self::assertSame($proof === PageHandoffIdentity::GRANTED, $pending->awaitsRecovery);
            self::assertSame($pending, $pages->candidate($sourceId));
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        });
    }
}

/**
 * Daemon with two socketless worker links.
 */
final class PeerPageAccessReassessTestManager extends DaemonManager
{
    /**
     * @return PeerPageAccessReassessTestWorkerServer Registered worker server
     */
    public function addWorkers(): PeerPageAccessReassessTestWorkerServer
    {
        $server = new PeerPageAccessReassessTestWorkerServer();
        $server->addWorker();
        $server->addWorker();
        $this->registerServer($server);

        return $server;
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new PeerPageAccessReassessTestAgentManagerDaemon();
    }
}

/**
 * No agent starts in the peer receipt tests.
 */
final class PeerPageAccessReassessTestAgentManagerDaemon extends AgentManagerDaemon
{
    /**
     * @param string $agentType Agent type to start
     * @param ?string $agentIndex Agent index to start
     * @return AgentDaemonInterface Never returned
     * @throws AgentDaemonCreationFailedException Always
     */
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        throw new AgentDaemonCreationFailedException('the peer receipt test starts no agent');
    }
}

/**
 * Worker pool that records each outgoing frame.
 */
final class PeerPageAccessReassessTestWorkerServer extends WorkerServer
{
    public int $candidateVisits = 0;

    public function __construct()
    {
    }

    public function addWorker(): void
    {
        $client = new PeerPageAccessReassessTestWorkerClient();
        $client->setWorkerIndex(count($this->clients));
        $this->addClient($client);
    }

    public function attachScriptedWorker(ScriptedPeerPipe $pipe, int $index, AgentManagerDaemon $agents): WorkerClient
    {
        $end = $pipe->dialerEnd();
        $client = new WorkerClient($end, $agents, $this);
        new ReflectionProperty(AbstractClient::class, 'transport')->setValue($client, $end);
        $client->setWorkerIndex($index);
        $this->addClient($client);
        return $client;
    }

    /**
     * @return list<list<string>> Frames by worker
     */
    public function framesPerWorker(): array
    {
        $frames = [];
        foreach ($this->clients as $client) {
            $frames[] = $client->frames;
        }

        return $frames;
    }

    protected function onStart(): void
    {
    }
}

/**
 * Socketless worker connection that records sent frames.
 */
final class PeerPageAccessReassessTestWorkerClient extends WorkerClient
{
    /** @var list<string> Sent worker frames */
    public array $frames = [];

    public function __construct()
    {
    }

    /**
     * @param string $message Frame sent to this worker
     * @param ?Closure(): bool $inTurn Whether the order is still current
     * @return ConnectionOrderWrite Result of the write to this recording connection
     */
    public function sendConnectionOrder(string $message, ?Closure $inTurn = null): ConnectionOrderWrite
    {
        $receipt = new ConnectionOrderWrite();
        if ($inTurn === null || $inTurn()) {
            $this->frames[] = $message;
            $receipt->complete();
        } else {
            $receipt->refuse();
        }
        return $receipt;
    }
}
