<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Generator;
use Hilos\Cluster\ClientSignalSink;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\Topic\ConnectionsApplied;
use Hilos\Cluster\Peer\Topic\ConnectionsChange;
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
use Hilos\Core\Page\DTO\PageAccessReassessConnectionsSignalData;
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
use Hilos\Cluster\Peer\Topic\ConnectionsPageRelease;
use Hilos\Core\Daemon\PeerPageOpening;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use Hilos\Socket\Client\WorkerRestartPageMirrors;
use Hilos\Socket\Server\AwaitingStopReportStart;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\AgentStopDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartFailedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStoppedDTO;
use WeakReference;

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

    /**
     * The last byte of the line on the slower original worker, and no repeat of the order, brings the applied record to its publisher.
     */
    public function testTheOrderWaitsForEveryOriginalIpcToAcceptTheDelimiter(): void
    {
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        $daemon = null;
        try {
            $network->addNode('node-b');
            $network->addNode('node-a', router: new SignalRouter());
            $workers = new PeerPageAccessReassessTestWorkerServer();
            $daemon = $network->within('node-a', static fn (): DaemonManager => new PeerPageAccessReassessTestManager());
            $agents = $daemon->getAgentManagerDaemon();
            $network->within('node-a', static function () use ($network, $loop, $daemon, $workers, $agents): void {
                new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($workers, $agents);
                $daemon->registerServer($workers);
                $network->registerMaster('node-a', $daemon);
                new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
                new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
            });
            foreach (['node-b', 'node-a'] as $node) {
                $network->within($node, static fn () => Hilos::$cluster->registerClientConnections(new ClusterClientLocation($node)));
            }
            $network->within('node-a', static fn () => Hilos::$cluster->registerClientSignalSink($daemon));
            $settle = static function () use ($network, $daemon): void {
                $network->within('node-a', static function () use ($daemon): void {
                    $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
                    for ($portion = 0; $portion < 32; $portion++) {
                        $dispatch->invoke($daemon);
                    }
                });
                $network->run();
            };
            $link = $network->link('node-b', 'node-a');
            $network->run();
            $settle();

            $line = (new WorkerPageAccessReassessConnectionsMessageDTO(['tab-a']))->toJson() . "\n";
            $first = new ScriptedPeerPipe('node-a', 'first-worker');
            $second = new ScriptedPeerPipe('node-a', 'second-worker', strlen($line) - 1);
            [$one, $two] = $network->within('node-a', static fn (): array => [
                $workers->attachScriptedWorker($first, 1, $agents),
                $workers->attachScriptedWorker($second, 2, $agents),
            ]);
            $this->assertFalse($one->hasPendingWrite());
            $this->assertFalse($two->hasPendingWrite());

            $issuer = $network->server('node-b');
            $network->within('node-b', static fn () => $issuer->broadcastPageAccessReassess(new SignalDTO(
                new SignalSource(SignalSource::DAEMON),
                new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS),
                new SignalName(SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS),
                new PageAccessReassessConnectionsSignalData(['tab-a']),
            )));
            $network->run();
            $settle();
            $network->within('node-a', static function () use ($one, $two): void {
                $one->write();
                $two->write();
            });
            $this->assertSame($line, $first->acceptorEnd()->read(strlen($line)));
            $this->assertSame(substr($line, 0, -1), $second->acceptorEnd()->read(strlen($line)));

            $late = new ScriptedPeerPipe('node-a', 'late-worker');
            $three = $network->within('node-a', static fn (): WorkerClient => $workers->attachScriptedWorker($late, 3, $agents));
            $settle();
            $orders = array_merge(...array_column($this->connectionChanges($link, 'node-b'), 'putOrders'));
            $this->assertCount(1, $orders);
            $this->assertSame([], array_merge(...array_column($this->connectionChanges($link, 'node-a'), 'putApplied')));
            $this->assertFalse($one->hasPendingWrite());
            $this->assertFalse($three->hasPendingWrite());
            $this->assertSame([], $second->acceptorEnd()->deliveredFrames);

            $network->within('node-a', $two->write(...));
            $this->assertSame("\n", $second->acceptorEnd()->read(strlen($line)));
            $settle();
            $this->assertEquals(
                [new ConnectionsApplied('node-b', $issuer->localStart(), $orders[0]->id)],
                array_merge(...array_column($this->connectionChanges($link, 'node-a'), 'putApplied')),
            );
            $this->assertFalse($one->hasPendingWrite());
            $this->assertFalse($two->hasPendingWrite());
            $this->assertFalse($three->hasPendingWrite());
            $this->assertSame([rtrim($line, "\n")], $first->acceptorEnd()->deliveredFrames);
            $this->assertSame($first->acceptorEnd()->deliveredFrames, $second->acceptorEnd()->deliveredFrames);
        } finally {
            try {
                if ($daemon !== null) {
                    $network->within('node-a', static function () use ($daemon): void {
                        new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($daemon);
                    });
                }
            } finally {
                $loop->close();
                $network->close();
            }
        }
    }

    #[TestWith(['delimiter'], 'the original IPC has only accepted a prefix')]
    #[TestWith(['lost IPC'], 'the original IPC disappears after accepting a prefix')]
    #[TestWith(['restart'], 'restart retains the mirror on the original IPC')]
    #[TestWith(['refusal'], 'a new observation retries an order refused before its first byte')]
    #[TestWith(['named turn'], 'the release names its agent while waiting behind RT')]
    #[TestWith(['ordinary retirement'], 'an ordinary release retires its opening only after the IPC delimiter')]
    #[TestWith(['socket close'], 'an addressed close retires its opening only after the IPC delimiter')]
    public function testPageReleaseWaitsForItsOriginalWorkerIpc(string $interleave): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('node-a');
            $network->within('node-a', function () use ($interleave): void {
                $daemon = new PeerPageAccessReassessTestManager();
                $agents = $daemon->getAgentManagerDaemon();
                $workers = new PeerPageAccessReassessTestWorkerServer();
                new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($workers, $agents);
                $daemon->registerServer($workers);

                $acceptKey = 'tab-a';
                $agentId = $agents->buildAgentId('owner', '7');
                $opening = new ConnectionsPageRelease($agentId, 'activity', 'old-opening');
                $order = new ConnectionsOrder(1, 'node-a', 'local-start', ConnectionsOrderKind::ReleasePage, $acceptKey, pageRelease: $opening);
                $source = new ConnectionsApplied('node-b', 'remote-start', $order->id);
                $line = (new DaemonAgentMessageDTO($agentId, new SignalDTO(
                    new SignalSource(SignalSource::WEBSOCKET),
                    new SignalType(SignalTypeConstants::PAGE_UNSUBSCRIBE),
                    new SignalName($opening->page),
                    new WebSocketPageUnsubscribeSignalDTO(acceptKey: $acceptKey),
                    [WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $opening->deliveryId],
                )))->toJson() . "\n";
                if ($interleave === 'socket close') {
                    $line = (new DaemonAgentMessageDTO($agentId, new SignalDTO(
                        new SignalSource(SignalSource::WEBSOCKET),
                        new SignalType(SignalTypeConstants::CONNECTION_CLOSE),
                        new SignalName(SignalTypeConstants::CONNECTION_CLOSE),
                        new WebSocketCloseSignalDTO($acceptKey),
                    )))->toJson() . "\n";
                }
                $primary = new ScriptedPeerPipe('node-a', 'original-worker', strlen($line) - 1);
                $neighbor = new ScriptedPeerPipe('node-a', 'neighbor-worker');
                $first = $workers->attachScriptedWorker($primary, 1, $agents);
                $other = $workers->attachScriptedWorker($neighbor, 2, $agents);
                $first->rememberPeerPageOpening(new PeerPageOpening(
                    new SignalSource(SignalSource::WEBSOCKET), $source->originNodeId, $source->originStart, $acceptKey,
                    $agentId, $opening->page, $opening->deliveryId, admission: null, identityRouted: false,
                ));

                $currentWorker = $interleave === 'restart' ? $other : $first;
                $agent = $this->createStub(AgentDaemonInterface::class);
                $agent->method('hasWorkerClient')->willReturn(true);
                $agent->method('getWorkerClient')->willReturnCallback(static function () use (&$currentWorker): WorkerClient {
                    return $currentWorker;
                });
                $agents->addAgent($agentId, $agent, $interleave === 'restart' ? 2 : 1, false);
                if ($interleave === 'restart') {
                    new ReflectionProperty(WorkerClient::class, 'restartPageMirrors')->setValue($first, [
                        $agentId => new WorkerRestartPageMirrors(1, null),
                    ]);
                    new ReflectionProperty(WorkerServer::class, 'agentsAwaitingStopReport')->setValue($workers, [
                        $agentId => new AwaitingStopReportStart($agentId, 'owner', '7', true, null, 1, $first),
                    ]);
                }

                $attempt = static function (Closure $current) use ($daemon, $order, $source): ConnectionOrderResult {
                    $delivery = $daemon->applyConnectionOrder($order, $source, $current);
                    foreach ($delivery as $_) {
                    }
                    return $delivery->getReturn();
                };
                $originalCurrent = true;
                $originalGuard = static function () use (&$originalCurrent): bool { return $originalCurrent; };
                $current = static fn (): bool => true;
                if (in_array($interleave, ['ordinary retirement', 'socket close'], true)) {
                    $frame = WorkerDTO::factoryWorkerDTO(rtrim($line, "\n"));
                    self::assertInstanceOf(DaemonAgentMessageDTO::class, $frame);
                    $first->sendPageRetirementInTurn($frame, rtrim($line, "\n"), null);
                    $first->write();
                    self::assertSame(substr($line, 0, -1), $primary->acceptorEnd()->read(strlen($line)));
                    self::assertTrue($first->hasPeerPageOpening($order, $source));
                    $first->write();
                    self::assertSame("\n", $primary->acceptorEnd()->read(strlen($line)));
                    self::assertFalse($first->hasPeerPageOpening($order, $source));
                    $currentWorker = $other;
                    self::assertSame(ConnectionOrderResult::Absent, $attempt($current));
                    self::assertFalse($other->hasPendingWrite());
                    self::assertSame([], $neighbor->acceptorEnd()->deliveredFrames);
                    return;
                }
                $turnReady = false;
                if ($interleave === 'named turn') {
                    $stream = $first->rtSyncStream();
                    $stream->reserveFreezeTurn(static function () use (&$turnReady): bool { return $turnReady; }, $current);
                }
                self::assertSame(ConnectionOrderResult::Deferred, $attempt($originalGuard));
                if ($interleave === 'named turn') {
                    self::assertFalse($first->hasPendingWrite());
                    self::assertSame([$agentId => 1], new ReflectionProperty(WorkerClient::class, 'waitingInTurn')->getValue($first));
                    $turnReady = true;
                    while ($stream->pump(new RtWorkBudget())) {
                    }
                }
                if ($interleave === 'refusal') {
                    $originalCurrent = false;
                    $first->write();
                    self::assertSame([], $primary->acceptorEnd()->deliveredFrames);
                    self::assertSame(ConnectionOrderResult::Deferred, $attempt($current));
                }
                $first->write();
                self::assertSame(substr($line, 0, -1), $primary->acceptorEnd()->read(strlen($line)));
                self::assertSame([], $primary->acceptorEnd()->deliveredFrames);
                self::assertFalse($other->hasPendingWrite());

                $currentWorker = $other;
                $originalCurrent = false;
                self::assertSame(ConnectionOrderResult::Deferred, $attempt($current));
                if ($interleave === 'lost IPC') {
                    $first->markShouldClose();
                    self::assertSame(ConnectionOrderResult::Deferred, $attempt($current));
                    $first->close();
                    self::assertNull($first->getSocket());
                    self::assertSame(ConnectionOrderResult::Absent, $attempt($current));
                } else {
                    self::assertTrue($first->hasPeerPageOpening($order, $source));
                    $first->write();
                    self::assertSame("\n", $primary->acceptorEnd()->read(strlen($line)));
                    self::assertFalse($first->hasPeerPageOpening($order, $source));
                    self::assertSame(ConnectionOrderResult::Deferred, $attempt($originalGuard));
                    self::assertSame(ConnectionOrderResult::Applied, $attempt($current));
                    self::assertSame(ConnectionOrderResult::Applied, $attempt($current));
                    self::assertFalse($first->hasPendingWrite());
                    [$bytes] = $primary->acceptorEnd()->deliveredFrames;
                    self::assertSame([rtrim($line, "\n")], $primary->acceptorEnd()->deliveredFrames);
                    $frame = WorkerDTO::factoryWorkerDTO($bytes);
                    self::assertInstanceOf(DaemonAgentMessageDTO::class, $frame);
                    self::assertSame($agentId, $frame->agentId);
                    self::assertNull($frame->deliveryId);
                    self::assertSame(SignalSource::WEBSOCKET, $frame->signal->signalSource->getSource());
                    self::assertSame(SignalTypeConstants::PAGE_UNSUBSCRIBE, $frame->signal->signalType->getType());
                    self::assertSame($opening->page, $frame->signal->signalName->getName());
                    self::assertInstanceOf(WebSocketPageUnsubscribeSignalDTO::class, $frame->signal->data);
                    self::assertSame($acceptKey, $frame->signal->data->acceptKey);
                    self::assertSame($opening->deliveryId, $frame->signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID]);

                    $appliedOrder = WeakReference::create($order);
                    unset($attempt, $order);
                    self::assertNull($appliedOrder->get());
                }
                self::assertFalse($other->hasPendingWrite());
                self::assertSame([], $neighbor->acceptorEnd()->deliveredFrames);
            });
        } finally {
            $network->close();
        }
    }

    /**
     * @param string $interleave How the original restart mirror settles
     * @param bool $identityRouted Whether the worker can retire the token during lifecycle settlement
     */
    #[TestWith(['moved'], 'restart is seated on a different worker')]
    #[TestWith(['discard pending'], 'release arrives before the discard delimiter')]
    #[TestWith(['started release'], 'discard follows a release that has already started')]
    #[TestWith(['canceled'], 'a canceled restart is followed by a new opening on the same IPC')]
    #[TestWith(['failed'], 'restart fails on the original worker')]
    #[TestWith(['queued release'], 'start fails before a queued release starts writing')]
    #[TestWith(['partial release'], 'start fails after a queued release starts writing')]
    #[TestWith(['stop before failed start'], 'ordinary stop follows start before the release has written')]
    #[TestWith(['stop after release prefix'], 'ordinary stop follows start after the first release byte')]
    #[TestWith(['resumed'], 'a successful restart on the same worker retains its opening')]
    #[TestWith(['omitted key'], 'a successful start retained only the key it was sent')]
    #[TestWith(['omitted key before stop'], 'the start report confirms the omitted key before the ordinary stop report')]
    #[TestWith(['omitted key during release'], 'a release prefix outlives the omitted key confirmed by the start report')]
    #[TestWith(['self stop'], 'the old agent stopped on its own before handling the requested keep')]
    #[TestWith(['socket gone'], 'the publisher closes the socket after handing off the release')]
    #[TestWith(['socket gone after prefix'], 'the publisher closes the socket after the release prefix')]
    #[TestWith(['moved', false], 'discard leaves the ordinary opening on the original IPC')]
    #[TestWith(['failed', false], 'failed start leaves the ordinary opening on the original IPC')]
    #[TestWith(['self stop', false], 'self stop leaves the ordinary opening on the original IPC')]
    #[TestWith(['omitted key before stop', false], 'ordinary STOP after START leaves the ordinary opening on the original IPC')]
    public function testPageReleaseFollowsTheOriginalWorkerRestartMirror(string $interleave, bool $identityRouted = true): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('node-a');
            $network->within('node-a', function () use ($interleave, $identityRouted): void {
                $daemon = new PeerPageAccessReassessTestManager();
                $agents = $daemon->getAgentManagerDaemon();
                $workers = new PeerPageAccessReassessTestWorkerServer();
                new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($workers, $agents);
                $daemon->registerServer($workers);

                $agentId = $agents->buildAgentId('owner', '7');
                $opening = new PeerPageOpening(new SignalSource(SignalSource::WEBSOCKET), 'node-b', 'remote-start',
                    'tab-a', $agentId, 'activity', 'old-opening', admission: null, identityRouted: $identityRouted);
                $release = new ConnectionsPageRelease($agentId, $opening->page, $opening->deliveryId);
                $order = new ConnectionsOrder(1, 'node-a', 'local-start', ConnectionsOrderKind::ReleasePage,
                    $opening->acceptKey, pageRelease: $release);
                $source = new ConnectionsApplied($opening->originNode, $opening->originStart, $order->id);
                $unsubscribe = (new DaemonAgentMessageDTO($agentId, new SignalDTO(
                    new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_UNSUBSCRIBE),
                    new SignalName($opening->page), new WebSocketPageUnsubscribeSignalDTO($opening->acceptKey),
                    [WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $opening->deliveryId],
                )))->toJson();
                $discard = new AgentStopDTO($agentId, AgentStopDTO::DISCARD_RESTART_MIRRORS);
                $partialRelease = in_array($interleave, ['partial release', 'stop after release prefix', 'omitted key during release'], true);
                $omittedKey = in_array($interleave, ['omitted key', 'omitted key before stop', 'omitted key during release'], true);
                $ordinaryStop = in_array($interleave, ['stop before failed start', 'stop after release prefix', 'omitted key before stop'], true);
                $socketGone = str_starts_with($interleave, 'socket gone');
                $writesRelease = $partialRelease || $interleave === 'started release' || $socketGone || !$identityRouted;
                $capacity = strlen($writesRelease ? $unsubscribe : $discard->toJson());
                $primary = new ScriptedPeerPipe('node-a', 'original-worker', $capacity);
                $neighbor = new ScriptedPeerPipe('node-a', 'neighbor-worker');
                $first = $workers->attachScriptedWorker($primary, 1, $agents);
                $other = $workers->attachScriptedWorker($neighbor, 2, $agents);
                $reader = $primary->acceptorEnd();
                $drain = static function () use ($first, $reader): array {
                    while ($first->hasPendingWrite()) {
                        $first->write();
                        self::assertNotSame('', $reader->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES));
                    }
                    return $reader->deliveredFrames;
                };
                $releaseCurrent = true;
                $attempt = static function () use ($daemon, $order, $source, &$releaseCurrent): ConnectionOrderResult {
                    $delivery = $daemon->applyConnectionOrder($order, $source, static function () use (&$releaseCurrent): bool {
                        return $releaseCurrent;
                    });
                    foreach ($delivery as $_) {
                    }
                    return $delivery->getReturn();
                };
                $agent = $this->createStub(AgentDaemonInterface::class);
                $agent->method('hasWorkerClient')->willReturn(true);
                $agent->method('getWorkerClient')->willReturn($first);
                $agents->addAgent($agentId, $agent, 1, false);

                $bystander = new PeerPageOpening(new SignalSource(SignalSource::WEBSOCKET), $opening->originNode, $opening->originStart,
                    'tab-b', $omittedKey ? $agentId : $agents->buildAgentId('owner', '8'), $opening->page, 'neighbor-opening',
                    admission: null, identityRouted: true);
                $bystanderOrder = new ConnectionsOrder(2, 'node-a', 'local-start', ConnectionsOrderKind::ReleasePage, $bystander->acceptKey,
                    pageRelease: new ConnectionsPageRelease($bystander->agentId, $bystander->page, $bystander->deliveryId));
                $frames = [$this->sendRestartTestOpening($first, $opening), $this->sendRestartTestOpening($first, $bystander)];
                self::assertSame($frames, $drain());

                $first->sendAgentStop('owner', '7', keepPageMirrors: true);
                $agents->removeAgent($agentId);
                $keep = new AgentStopDTO($agentId, AgentStopDTO::KEEP_RESTART_MIRRORS, 1);
                $frames[] = $keep->toJson();
                self::assertSame($frames, $drain());
                if ($interleave === 'canceled') {
                    $first->discardRestartPageMirrors($agentId);
                }
                self::assertSame($first, $workers->pageReleaseWorker($order, $source));
                if ($interleave === 'self stop') {
                    $this->receiveRestartTestReport($first, $primary, new WorkerAgentStoppedDTO($agentId));
                    if ($identityRouted) {
                        self::assertSame(ConnectionOrderResult::Absent, $attempt());
                    } else {
                        self::assertSame($first, $workers->pageReleaseWorker($order, $source));
                    }

                    $agents->addAgent($agentId, $agent, 1, false);
                    $first->sendAgentStart('owner', '7');
                    $frames[] = (new AgentStartDTO($agentId))->toJson();
                    $replacement = new PeerPageOpening(new SignalSource(SignalSource::WEBSOCKET), $opening->originNode,
                        $opening->originStart, $opening->acceptKey, $agentId, $opening->page, 'new-opening', admission: null, identityRouted: true);
                    $replacementOrder = new ConnectionsOrder(3, 'node-a', 'local-start', ConnectionsOrderKind::ReleasePage,
                        $replacement->acceptKey, pageRelease: new ConnectionsPageRelease($agentId, $replacement->page, $replacement->deliveryId));
                    $frames[] = $this->sendRestartTestOpening($first, $replacement);
                    self::assertSame($frames, $drain());
                    $this->receiveRestartTestReport($first, $primary, WorkerAgentStoppedDTO::forOrder($agentId, 1));
                    self::assertSame([$agentId], $first->unansweredStarts());
                    self::assertSame($first, $workers->pageReleaseWorker($replacementOrder, $source));
                } else {
                    $this->receiveRestartTestReport($first, $primary, WorkerAgentStoppedDTO::forOrder($agentId, 1));
                    self::assertFalse($first->awaitsStopReport($agentId));
                    self::assertSame($first, $workers->pageReleaseWorker($order, $source));
                }

                if ($socketGone) {
                    self::assertSame(ConnectionOrderResult::Deferred, $attempt());
                    if ($interleave === 'socket gone after prefix') {
                        $first->write();
                        self::assertSame($unsubscribe, $reader->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES));
                        self::assertSame($first, $workers->pageReleaseWorker($order, $source));
                    }
                    $releaseCurrent = false;
                    $daemon->recoverPeerPageReturns($opening->originNode, [$opening->acceptKey]);
                    (new ReflectionMethod(DaemonManager::class, 'dispatchSignals'))->invoke($daemon);
                    self::assertSame($first, $workers->pageReleaseWorker($order, $source));
                    self::assertSame(ConnectionOrderResult::Deferred, $attempt());
                    $frames[] = $unsubscribe;
                    self::assertSame($frames, $drain());
                    $releaseCurrent = true;
                } elseif ($omittedKey || $ordinaryStop || $partialRelease || in_array($interleave, ['failed', 'queued release', 'resumed'], true)) {
                    $agents->addAgent($agentId, $agent, 1, false);
                    $liveKeys = [$omittedKey ? $bystander->acceptKey : $opening->acceptKey];
                    $first->sendAgentStart('owner', '7', $liveKeys);
                    $frames[] = (new AgentStartDTO($agentId, $liveKeys))->toJson();
                    self::assertSame($frames, $drain());
                    if ($interleave === 'resumed') {
                        $this->receiveRestartTestReport($first, $primary, new WorkerAgentStartedDTO($agentId, 'owner', '7'));
                        self::assertFalse($first->keepsRestartPageMirrors($agentId));
                        self::assertSame($first, $workers->pageReleaseWorker($order, $source));
                        self::assertSame(ConnectionOrderResult::Deferred, $attempt());
                        $frames[] = $unsubscribe;
                        self::assertSame($frames, $drain());
                        self::assertSame(ConnectionOrderResult::Applied, $attempt());
                        return;
                    }
                    if ($partialRelease || in_array($interleave, ['queued release', 'stop before failed start'], true)) {
                        self::assertSame(ConnectionOrderResult::Deferred, $attempt());
                        self::assertTrue($first->hasPendingWrite());
                    }
                    if ($partialRelease) {
                        $first->write();
                        self::assertSame($unsubscribe, $reader->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES));
                        $frames[] = $unsubscribe;
                    }
                    if ($ordinaryStop) {
                        (new ReflectionProperty(WorkerClient::class, 'isRegistered'))->setValue($first, true);
                        $workers->revokePlacement('owner', '7');
                        self::assertTrue($first->awaitsStopReport($agentId));
                        self::assertFalse($first->keepsRestartPageMirrors($agentId));
                        $frames[] = (new AgentStopDTO($agentId, stopId: 2))->toJson();
                    }
                    if ($omittedKey) {
                        if ($ordinaryStop) {
                            self::assertSame($frames, $drain());
                        }
                        $this->receiveRestartTestReport($first, $primary, new WorkerAgentStartedDTO($agentId, 'owner', '7'));
                        self::assertSame($identityRouted ? null : $first, $workers->pageReleaseWorker($order, $source));
                        if (!$identityRouted) {
                            $this->receiveRestartTestReport($first, $primary, WorkerAgentStoppedDTO::forOrder($agentId, 2));
                            self::assertNull($workers->pageReleaseWorker($bystanderOrder, $source));
                        }
                        if ($partialRelease) {
                            self::assertSame(ConnectionOrderResult::Deferred, $attempt());
                            self::assertSame($frames, $drain());
                        }
                    } else {
                        $this->receiveRestartTestReport($first, $primary, new WorkerAgentStartFailedDTO($agentId, 'owner', '7', 'unavailable'));
                        self::assertFalse($agents->hasAgent($agentId));
                        self::assertFalse($first->awaitsStopReport($agentId));
                        self::assertSame($identityRouted ? null : $first, $workers->pageReleaseWorker($order, $source));
                        if ($partialRelease) {
                            self::assertSame(ConnectionOrderResult::Deferred, $attempt());
                        } elseif ($identityRouted) {
                            self::assertSame(ConnectionOrderResult::Absent, $attempt());
                        }
                        if ($interleave === 'queued release') {
                            $first->write();
                            self::assertSame('', $reader->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES));
                        }
                        self::assertSame($frames, $drain());
                    }
                } elseif ($interleave === 'canceled') {
                    $first->write();
                    self::assertSame($discard->toJson(), $reader->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES));
                    self::assertSame($first, $workers->pageReleaseWorker($order, $source));
                    $first->sendAgentStart('owner', '7');
                    $newOpening = new PeerPageOpening(new SignalSource(SignalSource::WEBSOCKET), $opening->originNode,
                        $opening->originStart, $opening->acceptKey, $agentId, $opening->page, 'new-opening', admission: null, identityRouted: true);
                    $newRequest = $this->sendRestartTestOpening($first, $newOpening);
                    $first->write();
                    $bytes = $reader->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES);
                    $startLine = (new AgentStartDTO($agentId))->toJson();
                    self::assertStringStartsWith("\n" . $startLine . "\n" . $newRequest[0], $bytes);
                    $newOrder = new ConnectionsOrder(3, 'node-a', 'local-start', ConnectionsOrderKind::ReleasePage, $opening->acceptKey,
                        pageRelease: new ConnectionsPageRelease($agentId, $newOpening->page, $newOpening->deliveryId));
                    self::assertSame($first, $workers->pageReleaseWorker($newOrder, $source));
                    array_push($frames, $discard->toJson(), $startLine, $newRequest);
                    self::assertSame($frames, $drain());
                } elseif ($interleave !== 'self stop') {
                    if ($interleave === 'started release') {
                        self::assertSame(ConnectionOrderResult::Deferred, $attempt());
                        $first->write();
                        self::assertSame($unsubscribe, $reader->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES));
                        self::assertSame(ConnectionOrderResult::Deferred, $attempt());
                        $frames[] = $unsubscribe;
                    }
                    $replacement = $this->createStub(AgentDaemonInterface::class);
                    $replacement->method('hasWorkerClient')->willReturn(true);
                    $replacement->method('getWorkerClient')->willReturn($other);
                    $agents->addAgent($agentId, $replacement, 2, false);
                    $awaiting = new AwaitingStopReportStart($agentId, 'owner', '7', true, null, 1, $first);
                    foreach (['agentsAwaitingStopReport', 'stopReportPending'] as $property) {
                        new ReflectionProperty(WorkerServer::class, $property)->setValue($workers, [$agentId => $awaiting]);
                    }
                    new ReflectionProperty(WorkerServer::class, 'stopReportWaiters')->setValue($workers, [
                        spl_object_id($first) => [$agentId => $awaiting],
                    ]);
                    new ReflectionMethod(WorkerServer::class, 'advanceAgentsAwaitingStopReport')->invoke($workers);
                    if ($interleave !== 'started release' && $identityRouted) {
                        $first->write();
                        self::assertSame($discard->toJson(), $reader->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES));
                        self::assertSame($first, $workers->pageReleaseWorker($order, $source));
                        if ($interleave === 'discard pending') {
                            self::assertSame(ConnectionOrderResult::Deferred, $attempt());
                        }
                        $first->write();
                        self::assertSame("\n", $reader->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES));
                    }
                    $frames[] = $discard->toJson();
                    self::assertSame($frames, $drain());
                }

                if (!$identityRouted) {
                    self::assertSame($first, $workers->pageReleaseWorker($order, $source));
                    self::assertSame(ConnectionOrderResult::Deferred, $attempt());
                    $frames[] = $unsubscribe;
                    self::assertSame($frames, $drain());
                }
                $expected = $writesRelease ? ConnectionOrderResult::Applied : ConnectionOrderResult::Absent;
                self::assertSame($expected, $attempt());
                self::assertNull($workers->pageReleaseWorker($order, $source));
                $bystanderWorker = $identityRouted || !$ordinaryStop ? $first : null;
                self::assertSame($bystanderWorker, $workers->pageReleaseWorker($bystanderOrder, $source));
                if ($interleave === 'omitted key before stop' && $identityRouted) {
                    $this->receiveRestartTestReport($first, $primary, WorkerAgentStoppedDTO::forOrder($agentId, 2));
                    self::assertNull($workers->pageReleaseWorker($bystanderOrder, $source));
                }
                self::assertFalse($first->hasPendingWrite());
                self::assertFalse($other->hasPendingWrite());
                self::assertSame($frames, $reader->deliveredFrames);
                self::assertSame([], $neighbor->acceptorEnd()->deliveredFrames);
            });
        } finally {
            $network->close();
        }
    }

    /**
     * @param ScriptedPeerPipe $pipe Link between the two nodes
     * @param string $publisher Node whose publications to read
     * @return list<ConnectionsChange> Browser connections deltas delivered by the publisher
     */
    private function connectionChanges(ScriptedPeerPipe $pipe, string $publisher): array
    {
        $changes = [];
        foreach ($pipe->deliveredFrames($publisher) as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerTopicChangeDTO && $frame->change instanceof ConnectionsChange) {
                $changes[] = $frame->change;
            }
        }

        return $changes;
    }

    /**
     * @param WorkerClient $worker Original worker IPC
     * @param PeerPageOpening $opening Opening recorded on acceptance of its first byte
     * @return string Serialized subscribe frame, without the delimiter
     */
    private function sendRestartTestOpening(WorkerClient $worker, PeerPageOpening $opening): string
    {
        $line = (new DaemonAgentMessageDTO($opening->agentId, new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName($opening->page),
            new WebSocketPageSubscribeSignalDTO($opening->acceptKey, $opening->page, deliveryId: $opening->deliveryId),
        )))->toJson();
        $worker->sendInTurn($line, $opening->agentId, onStarted: static fn () => $worker->rememberPeerPageOpening($opening));
        return $line;
    }

    /**
     * @param WorkerClient $worker Master side of the original IPC
     * @param ScriptedPeerPipe $pipe Duplex IPC, limited in both directions
     * @param WorkerDTO $report Lifecycle report from the worker side
     */
    private function receiveRestartTestReport(WorkerClient $worker, ScriptedPeerPipe $pipe, WorkerDTO $report): void
    {
        $line = $report->toJson() . "\n";
        for ($offset = 0; $offset < strlen($line); $offset += $written) {
            $written = $pipe->acceptorEnd()->write(substr($line, $offset));
            self::assertGreaterThan(0, $written);
            $worker->read();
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
