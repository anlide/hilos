<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Generator;
use Hilos\Cluster\ClientSignalSink;
use Hilos\Cluster\Connections\ClusterClientLocation;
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
use Hilos\Core\Page\DTO\PageAccessReassessSessionSignalData;
use Hilos\Core\Page\DTO\PageAccessReassessUserSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Hilos;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Client\WorkerWindowFrame;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessConnectionsMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessMessageDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Utils\Logger;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * A remote page access announcement reaches every worker once and stops there (HIL-1306).
 */
final class DaemonManagerPeerPageAccessReassessTest extends TestCase
{
    private string $logFile = '';

    protected function setUp(): void
    {
        $this->logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-peer-reassess-');
        Logger::setLogFile($this->logFile);
    }

    protected function tearDown(): void
    {
        Logger::resetLogFile();
        unlink($this->logFile);
        Hilos::$sr = null;

        parent::tearDown();
    }

    public function testAByUserAnnouncementIsWrittenToEveryWorkerWithoutAnEcho(): void
    {
        $daemon = new PeerPageAccessReassessTestManager();
        $workers = $daemon->addWorkers();

        $daemon->deliverPageAccessReassess('node-b', $this->signal(
            SignalTypeConstants::PAGE_ACCESS_REASSESS_USER,
            new PageAccessReassessUserSignalData(41),
        ));

        foreach ($workers->framesPerWorker() as $frames) {
            $this->assertCount(1, $frames);
            $frame = WorkerDTO::factoryWorkerDTO($frames[0]);
            $this->assertInstanceOf(WorkerPageAccessReassessMessageDTO::class, $frame);
            $this->assertSame(41, $frame->userId);
        }
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testAByConnectionAnnouncementIsWrittenToEveryWorkerWithoutAnEcho(): void
    {
        $daemon = new PeerPageAccessReassessTestManager();
        $workers = $daemon->addWorkers();

        $daemon->deliverPageAccessReassess('node-b', $this->signal(
            SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS,
            new PageAccessReassessConnectionsSignalData(['ak-1', 'ak-2']),
        ));

        foreach ($workers->framesPerWorker() as $frames) {
            $this->assertCount(1, $frames);
            $frame = WorkerDTO::factoryWorkerDTO($frames[0]);
            $this->assertInstanceOf(WorkerPageAccessReassessConnectionsMessageDTO::class, $frame);
            $this->assertSame(['ak-1', 'ak-2'], $frame->acceptKeys);
        }
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testTheReceivedReassessmentRetainsTheOriginalSlotsAtZeroBudget(): void
    {
        $daemon = new PeerPageAccessReassessTestManager();
        $workers = $daemon->addWorkers();
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
        $work = $workers->circleWork();
        $work->bind($loop);
        try {
            $budget = $work->transportBudget();
            self::assertTrue($work->reserveTransport($budget->availableBytes()));
            $workers->candidateVisits = 0;
            $daemon->deliverPageAccessReassess('node-b', $this->signal(
                SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, new PageAccessReassessConnectionsSignalData(['original']),
            ));
            self::assertSame(0, $workers->candidateVisits);
            self::assertSame([[], []], $workers->framesPerWorker());
            $workers->addWorker();

            $dispatchSignals = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
            for ($dispatch = 0; $dispatch < 16; ++$dispatch) {
                $loop->tick();
                $dispatchSignals->invoke($daemon);
            }
            $line = (new WorkerPageAccessReassessConnectionsMessageDTO(['original']))->toJson();
            self::assertSame([[$line], [$line], []], $workers->framesPerWorker());
            self::assertSame(2, $workers->candidateVisits);
        } finally {
            $work->bind(null);
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($daemon);
            $loop->close();
        }
    }

    public function testABySessionOrUnrelatedAnnouncementIsRefused(): void
    {
        $daemon = new PeerPageAccessReassessTestManager();
        $workers = $daemon->addWorkers();

        $daemon->deliverPageAccessReassess('node-b', $this->signal(
            SignalTypeConstants::PAGE_ACCESS_REASSESS_SESSION,
            new PageAccessReassessSessionSignalData('session-hash'),
        ));
        $daemon->deliverPageAccessReassess('node-b', $this->signal('unrelated', new SignalData([])));
        $daemon->deliverPageAccessReassess('node-b', $this->signal(
            SignalTypeConstants::PAGE_ACCESS_REASSESS_USER,
            new SignalData(['userId' => 41]),
        ));

        $this->assertSame([[], []], $workers->framesPerWorker());
        $this->assertSame(3, substr_count((string)file_get_contents($this->logFile),
            'only a by-user or by-connection announcement is fanned out'));
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testANodeWithoutWorkerServerDropsTheAnnouncement(): void
    {
        $daemon = new PeerPageAccessReassessTestManager();

        $daemon->deliverPageAccessReassess('node-b', $this->signal(
            SignalTypeConstants::PAGE_ACCESS_REASSESS_USER,
            new PageAccessReassessUserSignalData(41),
        ));

        $this->assertSame('', (string)file_get_contents($this->logFile));
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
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

    /**
     * @param string $type Carried signal type
     * @param SignalDataInterface $data Carried payload
     * @return SignalDTO Signal a peer frame carried
     */
    private function signal(string $type, SignalDataInterface $data): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::DAEMON),
            new SignalType($type),
            new SignalName($type === SignalTypeConstants::PAGE_ACCESS_REASSESS_USER
                ? SignalConstants::PAGE_ACCESS_REASSESS_USER
                : $type),
            $data,
        );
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

    public function clientCandidates(): Generator
    {
        return $this->recordCandidates(parent::clientCandidates());
    }

    /**
     * @param Generator<int, ?WorkerClient> $candidates Original captured roster
     * @return Generator<int, ?WorkerClient> Exact visits by the accepted effect
     */
    private function recordCandidates(Generator $candidates): Generator
    {
        foreach ($candidates as $slot => $client) {
            ++$this->candidateVisits;
            yield $slot => $client;
        }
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
     */
    public function send(string $message): void
    {
        $this->frames[] = $message;
    }

    public function sendReceivedReassessmentInTurn(WorkerWindowFrame $line): void
    {
        $message = '';
        for ($index = 0; ($piece = $line->piece($index)) !== null; ++$index) {
            $message .= $piece;
        }
        $this->frames[] = rtrim($message, "\n");
    }
}
