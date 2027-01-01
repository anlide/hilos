<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket\WebSocket;

use Hilos\Auth\SecondFactor\DTO\SecondFactorStateSignalData;
use Hilos\Auth\SecondFactor\SecondFactorGroup;
use Hilos\Core\Group\DTO\GroupJoinSignalData;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Unit\Cluster\Peer\PeerWaiterScenario;
use Hilos\Tests\Unit\PageTranslationTestHilos;
use Hilos\Tests\Unit\PerInstanceNodePage;
use Hilos\Tests\Unit\PerInstanceTestDbContext;
use Hilos\Tests\Unit\PerInstanceTestRouter;
use Hilos\Tests\Unit\RosterConnection;
use Hilos\Tests\Unit\RosterRtContext;
use Hilos\Tests\Unit\SessionViewConnection;
use Hilos\Tests\Unit\SessionViewConnections;
use Hilos\Tests\Unit\SessionViewStates;
use Closure;
use Generator;
use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\ClientSignalSink;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecovery;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Daemon\AgentDeliveryOutcome;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Daemon\ParkedAgentSignal;
use Hilos\Core\Daemon\CommandSignalCancellation;
use Hilos\Core\Daemon\BrowserDeliveryTarget;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Daemon\SignalDispatcher;
use Hilos\Core\Daemon\SignalDispatchPhase;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\DTO\PageMovedSignalData;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\DTO\PageResubscribeSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Page\Exception\PageForbiddenException;
use Hilos\Core\Router\Destination\WebSocketDestination;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\Destination\RemoteAgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\GroupSubscription;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\LocalClientSignalBatch;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\SubscriptionRegistry;
use Hilos\Core\Router\TableViewportSubscription;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Table\DTO\TableWindowSignalData;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Environment\EnvAccessor;
use Hilos\Files\Upload\UploadMemoryMaster;
use Hilos\Hilos;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\ProtectedMode\DTO\ProtectedModeStateSignalData;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\State\Item\HilosConnection as StateHilosConnection;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Client\Interface\WebSocketClientInterface;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Socket\WebSocket\Delivery\DeliveryFrame;
use Hilos\Socket\WebSocket\Delivery\DeliverySettingsMirror;
use Hilos\Socket\WebSocket\Delivery\TranslationDelivery;
use Hilos\Socket\WebSocket\DTO\DeliveryCompleteSignalData;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\WorkerDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Socket;
use WeakReference;

require_once __DIR__ . '/WebSocketClientDeliveryTest.php';
require_once __DIR__ . '/../../SignalRouterPerInstancePageRoutingTest.php';
require_once __DIR__ . '/../../ConnectionRosterReconcilerTest.php';
require_once __DIR__ . '/../../PageTranslationSocket.php';

/** The same immutable prepared frame must reach every recipient on every master delivery door. */
final class DaemonManagerDeliveryTest extends TestCase
{
    private ?EnvAccessor $previousEnv;
    private ?SignalRouter $previousRouter;
    /** @var list<array{DeliveryTestClient, Socket}> Real browser connections */
    private array $connections = [];
    private DeliveryTestManager $manager;
    private DeliveryTestServer $server;

    protected function setUp(): void
    {
        $this->previousEnv = Hilos::$env;
        $this->previousRouter = Hilos::$sr;
        Hilos::$env = new EnvAccessor();
        $this->manager = new DeliveryTestManager();
        $this->server = new DeliveryTestServer();
        $this->manager->registerServer($this->server);
        $this->manager->registerServer(new DeliveryTestWorkerServer());
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as [$client, $peer]) {
            $client->close();
            socket_close($peer);
        }
        Hilos::$env = $this->previousEnv;
        Hilos::$sr = $this->previousRouter;
    }

    /** @return iterable<string, array{string, bool}> Local dispatch and forwarded fan-out for every addressing form */
    public static function fanouts(): iterable
    {
        foreach ([SignalTypeConstants::WS_ALL_CONNECTED, SignalTypeConstants::WS_ALL,
            SignalTypeConstants::WS_GROUP, SignalTypeConstants::WS_SESSION, SignalTypeConstants::WS_USER] as $type) {
            yield $type . '-local' => [$type, false];
            yield $type . '-forwarded' => [$type, true];
        }
    }

    #[DataProvider('fanouts')]
    public function testOnePreparationIsReusedWithAddressingFilters(string $type, bool $forwarded): void
    {
        $first = $this->connect('session-a', 'g');
        $second = $this->connect('session-a', 'g');
        $excluded = $this->connect('session-b', 'g');
        $outsider = $this->connect(null, 'other');
        $payload = new DeliveryTestPayload();
        $signal = new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType($type),
            new SignalName('delivery_marker'),
            new WebSocketSignalData(
                data: $payload,
                targetAcceptKey: $first->acceptKey,
                targetSessionTokenHash: 'session-a',
                targetGroup: 'g',
                excludeAcceptKey: $excluded->acceptKey,
            ),
        );
        if ($forwarded) {
            $this->manager->deliverFanoutToClients('peer', $signal);
        } else {
            Hilos::$sr->queueSignal($signal->signalSource, $signal->signalType, $signal->signalName, $signal->data);
        }
        new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->manager);
        self::assertSame(1, $payload->encodes);
        self::assertSame(1, $this->manager->encodes);
        self::assertCount(1, $first->prepared);
        if ($type === SignalTypeConstants::WS_USER) {
            self::assertSame([], $second->prepared);
        } else {
            self::assertCount(1, $second->prepared);
            self::assertSame($first->prepared[0], $second->prepared[0]);
        }
        self::assertSame([], $excluded->prepared);
        self::assertCount(in_array($type, [SignalTypeConstants::WS_ALL_CONNECTED, SignalTypeConstants::WS_ALL], true) ? 1 : 0, $outsider->prepared);
        self::assertSame('{"type":"delivery_marker","data":{"value":42}}', $first->prepared[0]->json);
        foreach ($this->connections as [$client, $peer]) {
            $client->write();
            $transport = new PlainSocketTransport($peer);
            $bytes = $transport->read(4096);
            if ($client->prepared === []) {
                self::assertSame('', $bytes);
                self::assertFalse($transport->isEndOfStream());
            } else {
                self::assertStringContainsString($first->prepared[0]->json, $bytes);
            }
        }
    }

    public function testRemoteAddressedDeliveryUsesThePreparedBoundary(): void
    {
        $client = $this->connect(null, 'g');
        $payload = new DeliveryTestPayload();
        $this->manager->deliverSignalToClient($client->acceptKey, new SignalDTO(
            new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName('delivery_marker'), new WebSocketSignalData($payload, targetAcceptKey: $client->acceptKey),
        ));
        self::assertSame(1, $payload->encodes);
        self::assertSame(1, $this->manager->encodes);
        self::assertCount(1, $client->prepared);
        self::assertTrue($client->hasPendingWrite());
    }

    /** @return iterable<string, array{string}> Local and serialized addressed receive paths */
    public static function completionPaths(): iterable
    {
        yield 'local' => ['local'];
        yield 'worker' => ['worker'];
        yield 'peer' => ['peer'];
    }

    /** @param string $path Master dispatch or serialized worker/peer delivery */
    #[DataProvider('completionPaths')]
    public function testAnOrdinaryPageKeepsItsWindowAuthorityAfterCompletion(string $path): void
    {
        $client = $this->connect(null, 'g');
        $browser = new PlainSocketTransport($this->connections[0][1]);
        $page = 'p';
        $client->acceptJson('{"type":"page_subscribe","page":"p"}');
        $first = Hilos::$sr->getNextQueuedSignal()->data;
        Hilos::$sr->subscribeToPage($page, $first);
        $this->complete($path, $client->acceptKey, $first->deliveryId);
        $oldWindow = $this->scopedWindow($first, 10);
        $this->deliver($path, $oldWindow);

        $client->acceptJson('{"type":"page_subscribe","page":"p"}');
        $current = Hilos::$sr->getNextQueuedSignal()->data;
        Hilos::$sr->subscribeToPage($page, $current);
        $client->sendFrame('{"type":"page_response","data":{"page":"p","payload":{"refusedWindows":{"t":{"errorCode":"internal_error"}}}}}');
        $this->complete($path, $client->acceptKey, $current->deliveryId);
        $this->deliver($path, $oldWindow);
        $this->deliver($path, $this->scopedWindow($current, 20));
        $client->write();
        $bytes = $browser->read(4096);

        self::assertIsString($bytes);
        self::assertStringContainsString('signal_batch', $bytes);
        self::assertStringContainsString('refusedWindows', $bytes);
        self::assertStringContainsString('"limit":20', $bytes);
        self::assertStringNotContainsString('"limit":10', $bytes);
        self::assertStringNotContainsString('deliveryId', $bytes);
        self::assertStringNotContainsString('requestId', $bytes);
        self::assertCount(3, $client->prepared);
    }

    /**
     * @param WebSocketPageSubscribeSignalDTO $request Ordinary subscription received by the socket
     * @param int $limit Size of this subscription's recovered window
     * @return SignalDTO Addressed recovery from the page owner
     */
    private function scopedWindow(WebSocketPageSubscribeSignalDTO $request, int $limit): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::WORKER), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalTypeConstants::TABLE_WINDOW),
            new WebSocketSignalData(
                new TableWindowSignalData($request->page, 't', [], 0, true, $limit, false, false, null),
                targetAcceptKey: $request->acceptKey,
            ),
            [WebSocketPageSubscribeSignalDTO::PAGE => $request->page, WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $request->deliveryId],
        );
    }

    /** @param string $path Master dispatch or serialized worker/peer delivery */
    #[DataProvider('completionPaths')]
    public function testSessionAnswerDoesNotDelayTheBrowsersFirstPageSubscribe(string $path): void
    {
        $client = $this->connect(null, 'g');
        $other = $this->connect(null, 'g');
        $browser = new PlainSocketTransport($this->connections[0][1]);
        $otherBrowser = new PlainSocketTransport($this->connections[1][1]);
        foreach ([$client, $other] as $socket) {
            $socket->sendFrame('{"type":"hilos_session_toasts","data":{}}');
            $socket->write();
            $socket->now = 100;
            $socket->sendFrame('{"type":"guest_identity","data":{}}');
        }
        self::assertIsString($browser->read(4096));
        self::assertIsString($otherBrowser->read(4096));

        // The sessions holder answers first; the project's identity arrives in a later
        // worker message. The browser cannot send page_subscribe until it receives this.
        $this->deliver($path, new SignalDTO(
            new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName('project_session_answer'),
            new WebSocketSignalData(new HandshakeResponseSignalData(), targetAcceptKey: $client->acceptKey),
        ));
        $client->write();
        $other->write();
        $bytes = $browser->read(4096);
        self::assertIsString($bytes, 'The session answer must leave before the 1000 ms cadence deadline.');
        self::assertStringContainsString('signal_batch', $bytes);
        self::assertStringContainsString('guest_identity', $bytes);
        self::assertStringContainsString('project_session_answer', $bytes);
        self::assertSame('', $otherBrowser->read(4096));
        self::assertFalse($otherBrowser->isEndOfStream());

        // A late session answer starts grace at the answer, not at the socket's opening.
        $client->now = 1099;
        $client->sendFrame('{"type":"late_session_state","data":{}}');
        $client->write();
        self::assertIsString($browser->read(4096));
        $client->now = 1100;
        $client->sendFrame('{"type":"background_state","data":{}}');
        $client->write();
        self::assertSame('', $browser->read(4096));
        self::assertFalse($browser->isEndOfStream());

        // Once session-gated navigation can leave the browser, even a master refusal
        // completes immediately with accumulated state rather than adding another window.
        $client->acceptJson('{"type":"page_subscribe","page":"unserved"}');
        new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->manager);
        $client->write();
        $bytes = $browser->read(4096);
        self::assertIsString($bytes);
        self::assertStringContainsString('background_state', $bytes);
        self::assertStringContainsString('subscription_page_error', $bytes);
        self::assertStringNotContainsString('hilos_delivery_complete', $bytes);
    }

    /** @param string $path Master dispatch or serialized worker/peer delivery */
    #[DataProvider('completionPaths')]
    public function testSessionAnswerCannotReleaseAnIncompletePageSubscription(string $path): void
    {
        $client = $this->connect(null, 'g');
        $client->acceptJson('{"type":"page_subscribe","page":"p"}');
        $token = Hilos::$sr->getNextQueuedSignal()->data->deliveryId;
        $client->sendFrame('{"type":"page_response","data":{"page":"p","payload":{}}}');
        $this->deliver($path, new SignalDTO(
            new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName('project_session_answer'),
            new WebSocketSignalData(new HandshakeResponseSignalData(), targetAcceptKey: $client->acceptKey),
        ));
        $client->write();
        $browser = new PlainSocketTransport($this->connections[0][1]);
        self::assertSame('', $browser->read(4096));
        self::assertFalse($browser->isEndOfStream());
        $client->sendFrame('{"type":"table_facet_counts","data":{}}');
        $this->complete($path, $client->acceptKey, $token);
        $client->write();
        $bytes = $browser->read(4096);
        self::assertIsString($bytes);
        self::assertStringContainsString('page_response', $bytes);
        self::assertStringContainsString('project_session_answer', $bytes);
        self::assertStringContainsString('table_facet_counts', $bytes);
        self::assertStringNotContainsString('hilos_delivery_complete', $bytes);
    }

    #[DataProvider('completionPaths')]
    public function testCompletionReleasesOnlyItsMatchingQueueBeforeEncoding(string $path): void
    {
        $client = $this->connect(null, 'g');
        $other = $this->connect(null, 'g');
        $client->acceptJson('{"type":"page_subscribe","page":"p"}');
        $current = Hilos::$sr->getNextQueuedSignal()->data->deliveryId;
        $other->acceptJson('{"type":"page_subscribe","page":"p"}');
        Hilos::$sr->getNextQueuedSignal();
        $queue = new ReflectionProperty(WebSocketClient::class, 'deliveryQueue')->getValue($client);
        $otherQueue = new ReflectionProperty(WebSocketClient::class, 'deliveryQueue')->getValue($other);
        $client->sendFrame('{"type":"page_response","data":{"page":"p","payload":{}}}');
        $client->sendFrame('{"type":"table_facet_counts","data":{}}');
        $client->write();
        self::assertTrue($queue->isHeld());
        $browser = new PlainSocketTransport($this->connections[0][1]);
        self::assertSame('', $browser->read(4096));
        self::assertFalse($browser->isEndOfStream());

        $this->complete($path, $client->acceptKey, 'old');
        self::assertTrue($queue->isHeld());
        $client->write();
        $browser = new PlainSocketTransport($this->connections[0][1]);
        self::assertSame('', $browser->read(4096));
        self::assertFalse($browser->isEndOfStream());
        $client->now = 500;
        $this->complete($path, $client->acceptKey, $current);
        self::assertFalse($queue->isHeld());
        self::assertTrue($otherQueue->isHeld());
        self::assertSame(0, $this->manager->encodes, 'A completion never reaches the browser encoder.');
        self::assertCount(2, $client->prepared);
        $client->write();
        $bytes = new PlainSocketTransport($this->connections[0][1])->read(4096);
        self::assertIsString($bytes);
        self::assertStringContainsString('signal_batch', $bytes);
        self::assertStringContainsString('page_response', $bytes);
        self::assertStringContainsString('table_facet_counts', $bytes);
        self::assertStringNotContainsString('hilos_delivery_complete', $bytes);
        self::assertStringNotContainsString($current, $bytes);
        $client->now = 700;
        $this->complete($path, $client->acceptKey, $current);
        self::assertSame(0, $this->manager->encodes);
        $client->now = 1500;
        $client->sendFrame('past original grace');
        $client->write();
        self::assertSame('past original grace', substr(new PlainSocketTransport($this->connections[0][1])->read(4096), 2));
        // The quiet gap above is a full window; a second frame inside that window must wait.
        $client->now = 1600;
        $this->complete($path, $client->acceptKey, $current);
        $client->sendFrame('duplicate cannot reopen grace');
        $client->write();
        $browser = new PlainSocketTransport($this->connections[0][1]);
        self::assertSame('', $browser->read(4096));
        self::assertFalse($browser->isEndOfStream());
    }

    public function testMasterEarlyRefusalCompletesOnlyAfterItsQueuedError(): void
    {
        $client = $this->connect(null, 'g');
        $client->acceptJson('{"type":"page_subscribe","page":"unserved"}');
        $queue = new ReflectionProperty(WebSocketClient::class, 'deliveryQueue')->getValue($client);
        new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->manager);
        self::assertFalse($queue->isHeld());
        self::assertSame(1, $this->manager->encodes);
        self::assertCount(1, $client->prepared);
        $client->write();
        $bytes = new PlainSocketTransport($this->connections[0][1])->read(4096);
        self::assertIsString($bytes);
        self::assertStringContainsString('subscription_page_error', $bytes);
        self::assertStringNotContainsString('signal_batch', $bytes);
        self::assertStringNotContainsString('hilos_delivery_complete', $bytes);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testPeerRefusalFollowsTheAttemptAdmittedByTheSocket(bool $replaced): void
    {
        $client = $this->connect(null, 'g');
        PeerWaiterScenario::run($this->manager, function (PeerWaiterScenario $peer) use ($client, $replaced): void {
            $peer->cut();
            $client->acceptJson('{"type":"page_subscribe","page":"p","params":{"id":1}}');
            $request = Hilos::$sr->getNextQueuedSignal();
            Hilos::$sr->subscribeToPage('p', $request->data);
            self::assertSame(AgentDeliveryOutcome::Delivered, $this->manager->deliverSignalAgent(
                SignalDispatcherFixture::direct($request), new DeliveryTestWorkerServer(), $peer->server,
                new RemoteAgentDestination('b', 'reader'), $request,
            ));
            if ($replaced) {
                $client->acceptJson('{"type":"page_subscribe","page":"p","params":{"id":2}}');
                $next = Hilos::$sr->getNextQueuedSignal();
                self::assertSame(['id' => 1], Hilos::$sr->pageSubscription($client->acceptKey)->params);
            }
            $peer->end();
            $peer->network->run();
            new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->manager);
            if ($replaced) {
                self::assertTrue($client->isDeliveryPending('p', $next->data->deliveryId));
            }
            $this->assertBrowserRefusal($client, !$replaced);
        });
    }

    #[TestWith(['current'])]
    #[TestWith(['registered'])]
    #[TestWith(['socket'])]
    #[TestWith(['buffered'])]
    public function testPageRefusalAfterNodeRerouteFollowsTheBrowserAttempt(string $replacement): void
    {
        Hilos::$sr = new PerInstanceTestRouter();
        $client = $this->connect(null, 'g');
        PeerWaiterScenario::run($this->manager, function (PeerWaiterScenario $peer) use ($client, $replacement): void {
            $page = PerInstanceNodePage::PAGE;
            $subscribe = static fn (string $node): string => json_encode([
                'type' => SignalTypeConstants::PAGE_SUBSCRIBE, 'page' => $page, 'params' => ['nodeId' => $node],
            ], JSON_THROW_ON_ERROR);
            $client->acceptJson($subscribe('b'));
            $request = Hilos::$sr->getNextQueuedSignal()->data;
            Hilos::$sr->subscribeToPage($page, $request);
            Hilos::$sr->bindPageAgent($client->acceptKey, $page, PerInstanceNodePage::SUBSCRIPTION_AGENT_TYPE, null, 'former');
            $client->completeDelivery($page, $request->deliveryId);
            $pages = SignalDispatcherFixture::owner($this->manager)->pendingPageIndex();
            $reroute = new ReflectionMethod(DaemonManager::class, 'nodePageReroute')->invoke(
                $this->manager, SignalDispatcherFixture::direct(), Hilos::$sr, 'b', Hilos::$sr->nodePageCandidates('b'),
                $pages->sourceWatermark(), $pages->captureRegistrationAddresses(),
            );
            iterator_to_array($reroute);
            $registration = Hilos::$sr->pageSubscription($client->acceptKey);
            self::assertSame('b', $registration->agentNode);
            self::assertNull($registration->deliveryId);
            self::assertSame($request->deliveryId, $registration->socketDeliveryId);
            self::assertNull($pages->last($client->acceptKey));
            $control = json_encode([
                'type' => SignalConstants::PAGE_RESUBSCRIBE,
                'data' => ['page' => $page, 'params' => ['nodeId' => 'b']],
            ], JSON_THROW_ON_ERROR);
            $client->write();
            $browser = new PlainSocketTransport($this->connections[0][1]);
            $bytes = $browser->read(4096);
            self::assertStringEndsWith($control, $bytes);
            self::assertSame(WebSocketClient::frameHeaderBytes(strlen($control)) + strlen($control), strlen($bytes));
            $client->prepared = [];

            $peer->fillWindows();
            $client->acceptJson($subscribe('b'));
            $attempt = $client->pendingPageSubscribe();
            self::assertNotNull($attempt);
            self::assertNotSame($request->deliveryId, $attempt->deliveryId);
            new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->manager);
            $peer->end(true);
            $registration = Hilos::$sr->pageSubscription($client->acceptKey);
            self::assertSame('b', $registration->agentNode);
            self::assertSame($attempt->deliveryId, $registration->socketDeliveryId);
            $peer->network->run();
            $error = Hilos::$sr->getNextQueuedSignal();
            self::assertSame(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $error?->signalName->getName());
            self::assertSame($client->acceptKey, $error->data->targetAcceptKey);
            self::assertSame($attempt->deliveryId, $error->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID]);
            $dispatch = $this->createDispatch($error);
            while ($dispatch->physical === null) {
                self::assertTrue($dispatch->hasWork());
                $this->advanceDispatch($dispatch, 1);
            }
            self::assertSame([], $client->prepared);
            $replace = static function (string $node, bool $register) use ($client, $subscribe, $page, $registration): string {
                $client->acceptJson($subscribe($node));
                $next = Hilos::$sr->getNextQueuedSignal()->data;
                self::assertSame($registration, Hilos::$sr->pageSubscription($client->acceptKey));
                if ($register) {
                    Hilos::$sr->subscribeToPage($page, $next);
                    Hilos::$sr->bindPageAgent($client->acceptKey, $page, PerInstanceNodePage::SUBSCRIPTION_AGENT_TYPE, null, $node);
                    self::assertSame($node, Hilos::$sr->pageSubscription($client->acceptKey)->agentNode);
                    self::assertSame($next->deliveryId, Hilos::$sr->pageSubscription($client->acceptKey)->socketDeliveryId);
                }
                return $next->deliveryId;
            };
            $nextDeliveryId = match ($replacement) {
                'registered' => $replace('b', true),
                'socket' => $replace('b', false),
                default => null,
            };
            $currentRegistration = Hilos::$sr->pageSubscription($client->acceptKey);
            while ($dispatch->hasWork()) {
                $this->advanceDispatch($dispatch, 1);
            }
            new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->manager);
            if ($replacement === 'buffered') {
                self::assertCount(1, $client->prepared);
                new ReflectionMethod(WebSocketClient::class, 'drainDelivery')->invoke($client);
                self::assertGreaterThan(0, $client->transportBytes());
                $nextDeliveryId = $replace('b', false);
                $currentRegistration = Hilos::$sr->pageSubscription($client->acceptKey);
                $client->write();
                self::assertSame('', $browser->read(4096));
            } else {
                $this->assertBrowserRefusal($client, $replacement === 'current');
            }
            self::assertSame($currentRegistration, Hilos::$sr->pageSubscription($client->acceptKey));
            self::assertFalse($client->isDeliveryPending($page, $attempt->deliveryId));
            if ($nextDeliveryId !== null) {
                self::assertTrue($client->isDeliveryPending($page, $nextDeliveryId));
            }
        });
    }

    #[TestWith([false, false, 'pending'])]
    #[TestWith([false, true, 'pending'])]
    #[TestWith([false, false, 'replaced'])]
    #[TestWith([false, false, 'completed'])]
    #[TestWith([true, false, 'pending'])]
    #[TestWith([true, true, 'replaced'])]
    #[TestWith([false, false, 'offered'])]
    public function testUndeliveredRecoveryRelayReturnsToTheBrowserOwner(bool $update, bool $overflow, string $attempt): void
    {
        $client = $this->connect(null, 'g');
        $client->acceptJson('{"type":"page_subscribe","page":"p"}');
        $request = Hilos::$sr->getNextQueuedSignal();
        Hilos::$sr->subscribeToPage('p', $request->data);
        if ($update) {
            $client->completeDelivery('p', $request->data->deliveryId);
            $client->acceptJson('{"type":"page_update_subscription","page":"p","params":{"id":1}}');
            $request = Hilos::$sr->getNextQueuedSignal();
        }
        $browserRouter = Hilos::$sr;
        $relay = new DeliveryTestManager();
        $workers = new DeliveryTestWorkerServer();
        $relay->registerServer($workers);
        PeerWaiterScenario::run($relay, function (PeerWaiterScenario $peer) use (
            $browserRouter, $relay, $workers, $client, $request, $update, $overflow, $attempt,
        ): void {
            $peer->network->addNode('browser', router: $browserRouter);
            $returned = [];
            $returnSink = $this->createMock(ClientSignalSink::class);
            $returnSink->method('deliverSignalToClient')->willReturnCallback(function (
                string $acceptKey, SignalDTO $signal, ?string $pageRecoveryDeliveryId,
            ) use (&$returned): void {
                $returned[] = $signal;
                $this->manager->deliverSignalToClient($acceptKey, $signal, $pageRecoveryDeliveryId);
            });
            $peer->network->within('browser', static fn () => Hilos::$cluster->registerClientSignalSink($returnSink));
            $peer->network->link('browser', 'a');
            $peer->network->run();
            $locations = new ClusterClientLocation('a');
            $locations->applySnapshot('browser', [$client->acceptKey]);
            Hilos::$cluster->registerClientLocation($locations);
            $receiver = $this->createMock(AgentSignalSink::class);
            $admission = null;
            $receiver->expects(self::once())->method('deliverSignalToAgent')->willReturnCallback(
                static function (string $type, ?string $index, SignalDTO $signal) use ($relay, $workers, $peer, &$admission): void {
                    $dispatch = SignalDispatcherFixture::direct($signal);
                    $dispatch->release = new ParkedAgentSignal($signal, $type, 0.0, false, localOnly: true,
                        recovery: new PlacementRecovery(new PlacementId('a', 1, 1)));
                    $admission = $relay->deliverSignalAgent(
                        $dispatch, $workers, $peer->server, new RemoteAgentDestination('b', $type, $index), $signal,
                    );
                },
            );
            Hilos::$cluster->registerAgentSignalSink($receiver);
            if ($overflow) {
                $peer->fillWindows();
            } else {
                $peer->cut();
            }
            $peer->network->within('browser', function () use ($peer, $request, $workers): void {
                self::assertSame(AgentDeliveryOutcome::Delivered, $this->manager->deliverSignalAgent(
                    SignalDispatcherFixture::direct($request), $workers, $peer->network->server('browser'),
                    new RemoteAgentDestination('a', 'reader'), $request,
                ));
            });
            $peer->network->run();
            self::assertSame(AgentDeliveryOutcome::Delivered, $admission);
            $pages = SignalDispatcherFixture::owner($relay)->pendingPageIndex();
            $pending = $pages->get($client->acceptKey, $request->data->deliveryId);
            self::assertNotNull($pending);
            $sourceId = $pages->sourceId($pending);
            self::assertNotNull($sourceId);
            self::assertSame($overflow ? PeerSessionEndReason::ResendBufferFull : null, $peer->session->endReason());
            if ($attempt === 'offered') {
                $host = $this->createMock(AgentSignalSink::class);
                $host->expects(self::once())->method('deliverSignalToAgent')->willReturnCallback(static function (
                    string $type, ?string $index, SignalDTO $signal,
                ) use ($request): void {
                    self::assertSame($request->data->deliveryId, $signal->data->deliveryId);
                });
                $peer->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($host));
                $peer->network->link('a', 'b');
                $peer->network->run();
                self::assertNull($pages->candidate($sourceId));
                self::assertSame([], $returned);
                self::assertTrue($client->isDeliveryPending('p', $request->data->deliveryId));
                return;
            }
            if (!$overflow) {
                $peer->end();
            }
            if ($attempt === 'replaced') {
                $next = $peer->network->within('browser', static function () use ($client): SignalDTO {
                    $client->acceptJson('{"type":"page_subscribe","page":"p","params":{"id":2}}');
                    return Hilos::$sr->getNextQueuedSignal();
                });
            } elseif ($attempt === 'completed') {
                $client->completeDelivery('p', $request->data->deliveryId);
            }
            $peer->network->run();
            self::assertSame($pending, $pages->candidate($sourceId), 'The unwritten position has returned to the original relay source');
            self::assertTrue($pages->hasNodeRefusal($sourceId));
            self::assertSame([], $returned);
            if (!$update) {
                $error = Hilos::$sr->getNextQueuedSignal();
                self::assertSame(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $error?->signalName->getName());
                $dispatcher = SignalDispatcherFixture::owner($relay);
                $dispatch = $dispatcher->createSignalDispatch($error, false, $workers, null, null, null, $peer->server);
                while ($dispatch->hasWork()) {
                    $dispatcher->runSignalPortion($dispatch, 1);
                }
                $peer->network->run();
                self::assertCount(1, $returned);
                self::assertSame(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $returned[0]->signalName->getName());
                self::assertSame($pending, $pages->candidate($sourceId), 'An admitted error still owes the original completion');
                if ($attempt === 'pending') {
                    self::assertTrue($client->isDeliveryPending('p', $request->data->deliveryId));
                }
            }
            new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($relay);
            $peer->network->run();
            self::assertCount($update ? 1 : 2, $returned);
            $completion = $returned[$update ? 0 : 1];
            self::assertSame(SignalConstants::DELIVERY_COMPLETE, $completion->signalName->getName());
            self::assertSame($request->data->deliveryId, $completion->data->data->deliveryId);
            self::assertNull($pages->candidate($sourceId));
            self::assertFalse($client->isDeliveryPending('p', $request->data->deliveryId));
            self::assertNull(SignalDispatcherFixture::owner($this->manager)->pendingPageIndex()->get($client->acceptKey, $request->data->deliveryId));
            if ($attempt === 'replaced') {
                self::assertTrue($client->isDeliveryPending('p', $next->data->deliveryId));
            }
            $this->assertBrowserRefusal($client, !$update && $attempt === 'pending');
        });
    }

    private function assertBrowserRefusal(DeliveryTestClient $client, bool $expected): void
    {
        self::assertCount($expected ? 1 : 0, $client->prepared);
        $client->write();
        $bytes = new PlainSocketTransport($this->connections[0][1])->read(4096);
        if ($expected) {
            self::assertStringContainsString(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $bytes);
            self::assertStringContainsString('"errorCode":"node_unreachable"', $bytes);
            self::assertStringContainsString('"httpCode":' . HttpConstants::HTTP_SERVICE_UNAVAILABLE, $bytes);
            self::assertStringNotContainsString('deliveryId', $bytes);
        } else {
            self::assertSame('', $bytes);
        }
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, bool}> Structural recovery identities */
    public static function recoveryParams(): iterable
    {
        yield 'same nested maps in another order' => [
            ['id' => 1, 'options' => ['a' => true, 'b' => [1, '2']]],
            ['options' => ['b' => [1, '2'], 'a' => true], 'id' => 1], true,
        ];
        yield 'new id' => [['id' => 2], ['id' => 1], false];
        yield 'integer and string' => [['id' => 1], ['id' => '1'], false];
        yield 'integer and boolean' => [['id' => 1], ['id' => true], false];
        yield 'boolean and null' => [['id' => false], ['id' => null], false];
        yield 'null and absent' => [['id' => null], [], false];
        yield 'array order' => [['id' => [1, 2]], ['id' => [2, 1]], false];
        yield 'array and map' => [['id' => [1, 2]], ['id' => ['a' => 1, 'b' => 2]], false];
        yield 'nested scalar types' => [['id' => ['value' => 1]], ['id' => ['value' => '1']], false];
        yield 'no params' => [[], [], true];
    }

    /**
     * @param array<string, mixed> $current Accepted subscription params
     * @param array<string, mixed> $recovery Delayed control params
     * @param bool $matching Whether recovery names the current subscription
     */
    #[DataProvider('recoveryParams')]
    public function testRecoveryCancelsOnlyTheCurrentStructuralIdentity(array $current, array $recovery, bool $matching): void
    {
        $client = $this->connect(null, 'g');
        $client->acceptJson(json_encode(['type' => 'page_subscribe', 'page' => 'p', 'params' => $current], JSON_THROW_ON_ERROR));
        $request = Hilos::$sr->getNextQueuedSignal();
        Hilos::$sr->subscribeToPage('p', $request->data);
        new ReflectionMethod(DaemonManager::class, 'acceptPageDeliveryControl')->invoke(
            $this->manager, SignalDispatcherFixture::direct(), new SignalDTO(
                new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_USER),
                new SignalName(SignalConstants::PAGE_RESUBSCRIBE),
                new WebSocketSignalData(new PageResubscribeSignalData('p', $recovery), targetAcceptKey: $client->acceptKey),
            ));
        self::assertSame(!$matching, $client->isDeliveryPending('p', $request->data->deliveryId));
    }

    #[DataProvider('completionPaths')]
    public function testCompletionWithoutATrackedQueueNeverReachesBrowserBytes(string $path): void
    {
        $client = $this->connect(null, 'g');
        $this->complete($path, $client->acceptKey, 'absent');
        self::assertSame(0, $this->manager->encodes);
        self::assertSame([], $client->prepared);
        $client->write();
        $browser = new PlainSocketTransport($this->connections[0][1]);
        self::assertSame('', $browser->read(4096));
        self::assertFalse($browser->isEndOfStream());
    }

    private function complete(string $path, string $acceptKey, string $token): void
    {
        $signal = new SignalDTO(
            new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::DELIVERY_COMPLETE),
            new WebSocketSignalData(new DeliveryCompleteSignalData('p', $token), targetAcceptKey: $acceptKey),
        );
        $this->deliver($path, $signal);
    }

    /**
     * @param string $path Local dispatch, worker IPC, or addressed peer transport
     * @param SignalDTO $signal Prepared worker signal before transport serialization
     */
    private function deliver(string $path, SignalDTO $signal): void
    {
        $acceptKey = $signal->data->targetAcceptKey;
        if ($path === 'worker') {
            $frame = new WorkerAgentMessageDTO('owner', $signal);
            $restored = WorkerDTO::factoryWorkerDTO($frame->toJson());
            self::assertInstanceOf(WorkerAgentMessageDTO::class, $restored);
            $signal = $restored->signal;
        } elseif ($path === 'peer') {
            $frame = new PeerClientSignalDTO('owner-node', 'socket-node', $acceptKey, $signal);
            $restored = PeerDTO::fromWire($frame->toJson());
            self::assertInstanceOf(PeerClientSignalDTO::class, $restored);
            $this->manager->deliverSignalToClient($acceptKey, $restored->signal);
            return;
        }
        Hilos::$sr->queueSignalEnvelope($signal);
        new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->manager);
    }

    public function testAcceptConnectionPassesTheRegisteredLiveMirrorToTheClient(): void
    {
        $server = new DeliveryTestServer();
        $mirror = new DeliverySettingsMirror();
        $server->setDeliverySettingsMirror($mirror);
        self::assertTrue($server->start());
        self::assertTrue(socket_getsockname($server->getSocket(), $address, $port));
        $browser = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        self::assertNotFalse($browser);
        try {
            self::assertTrue(socket_connect($browser, $address, $port));
            $client = $server->acceptConnection();
            self::assertInstanceOf(DeliveryTestClient::class, $client);
            self::assertSame($mirror, new ReflectionProperty(WebSocketClient::class, 'deliverySettingsMirror')->getValue($client));
            $server->dropClient($client);
        } finally {
            socket_close($browser);
            $server->stop();
        }
    }

    public function testSessionCursorVisitsOnlyIndexedCandidatesInConnectionOrder(): void
    {
        for ($index = 0; $index < 65; $index++) {
            $this->connect('other-session', 'g');
        }
        $target = $this->connect('target-session', 'g');
        $last = $this->connect('target-session', 'g');
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_SESSION),
            new SignalName('marker'), new WebSocketSignalData(new SignalData(), targetSessionTokenHash: 'target-session'));
        $frame = DeliveryFrame::fromJson('{"type":"marker","data":{}}');
        $dispatch = new SignalDispatch($signal, fn(SignalDispatch $dispatch): Generator =>
            new ReflectionMethod(DaemonManager::class, 'clientFrameDelivery')->invoke(
                $this->manager, $dispatch, $this->server, $frame, null, 'target-session',
            ));
        $dispatch->runPortion(1);
        self::assertSame([$frame], $target->prepared);
        self::assertSame([], $last->prepared);
        $future = $this->connect('target-session', 'g');
        $dispatch->runPortion(1);
        self::assertSame([$frame], $last->prepared);
        $dispatch->runPortion(64);
        self::assertFalse($dispatch->hasWork());
        self::assertSame([$frame], $target->prepared);
        self::assertSame([], $future->prepared);
        foreach (array_slice($this->connections, 0, 65) as [$client]) {
            self::assertSame([], $client->prepared);
        }
        self::assertSame(0, $this->server->rosterCaptures);
    }

    public function testClientCursorRetainsSnapshotAndRejectsDepartedOrReplacedSockets(): void
    {
        $first = $this->connect(null, 'g');
        $departed = $this->connect(null, 'g');
        $last = $this->connect(null, 'g');
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
            new SignalName('marker'), new WebSocketSignalData(new SignalData()));
        $frame = DeliveryFrame::fromJson('{"type":"marker","data":{}}');
        $dispatch = new SignalDispatch($signal, fn(SignalDispatch $dispatch) =>
            new ReflectionMethod(DaemonManager::class, 'clientFrameDelivery')->invoke($this->manager, $dispatch, $this->server, $frame));
        $dispatch->runPortion(1);
        self::assertSame([$frame], $first->prepared);
        $this->server->removeClient($departed);
        $replacement = $this->connect(null, 'g');
        $replacement->acceptKey = $departed->acceptKey;
        $dispatch->runPortion(1);
        self::assertSame([], $departed->prepared);
        self::assertSame([], $replacement->prepared);
        $dispatch->runPortion(1);
        self::assertSame([$frame], $last->prepared);
        $dispatch->runPortion(64);
        self::assertFalse($dispatch->hasWork());
        self::assertSame([], $replacement->prepared);
        self::assertSame([$frame], $first->prepared);
    }

    public function testAddressedLookupAndSessionCollectionBothAvoidTheUnrelatedRoster(): void
    {
        for ($index = 0; $index < 65; $index++) {
            $this->connect('other', 'g');
        }
        $target = $this->connect('target', 'g');
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName('marker'), new WebSocketSignalData(new SignalData(), targetAcceptKey: $target->acceptKey));
        $lookup = new ReflectionMethod(DaemonManager::class, 'clientLookup')->invoke(
            $this->manager, SignalDispatcherFixture::direct(), $this->server, $target->acceptKey);
        $keys = new ReflectionMethod(DaemonManager::class, 'sessionAcceptKeyCandidates')->invoke($this->manager, $this->server, 'target');
        $lookupDispatch = new SignalDispatch($signal, static fn() => $lookup);
        $keysDispatch = new SignalDispatch($signal, static fn() => $keys);
        $lookupDispatch->runPortion(1);
        $keysDispatch->runPortion(1);
        self::assertFalse($lookupDispatch->hasWork());
        self::assertSame($target, $lookup->getReturn()?->getClient());
        self::assertSame(0, $this->server->rosterCaptures, 'Both addressing forms use their scalar indexes');
        self::assertTrue($keysDispatch->hasWork());
        $this->connect('target', 'g');
        $keysDispatch->runPortion(64);
        self::assertFalse($lookupDispatch->hasWork());
        self::assertFalse($keysDispatch->hasWork());
        self::assertSame($target, $lookup->getReturn()?->getClient());
        self::assertSame([$target->acceptKey], $keys->getReturn());
    }

    public function testSessionIndexMergesLateHandshakesWithoutChangingTransportOrderOrCutoff(): void
    {
        $first = $this->connect('target', 'g');
        $handshaking = $this->connect(null, 'g');
        $handshaking->acceptKey = '';
        $last = $this->connect('target', 'g');
        $clients = $this->server->sessionClientCandidates('target');
        self::assertSame($first, $clients->current());
        new ReflectionProperty(WebSocketClient::class, 'sessionTokenHashValue')->setValue($handshaking, 'target');
        $handshaking->acceptKey = 'late-handshake';
        $this->connect('target', 'g');
        $clients->next();
        self::assertSame($handshaking, $clients->current());
        $clients->next();
        self::assertSame($last, $clients->current());
        $clients->next();
        self::assertFalse($clients->valid());
        self::assertSame(0, $this->server->rosterCaptures);
    }

    public function testSessionIndexCanFindItsFirstMemberInAnOriginalUnfinishedHandshake(): void
    {
        $handshaking = $this->connect(null, 'g');
        $handshaking->acceptKey = '';
        $clients = $this->server->sessionClientCandidates('target');
        new ReflectionProperty(WebSocketClient::class, 'sessionTokenHashValue')->setValue($handshaking, 'target');
        $handshaking->acceptKey = 'first-member';
        self::assertSame([$handshaking], iterator_to_array($clients, false));
        $empty = $this->server->sessionClientCandidates('absent');
        $this->connect('absent', 'g');
        self::assertSame([], iterator_to_array($empty, false));
        self::assertSame(0, $this->server->rosterCaptures);
    }

    public function testSessionCursorDoesNotKeepDepartedPayloadsOrAnObsoleteSessionBucket(): void
    {
        $original = $this->connect('target', 'g');
        $clients = $this->server->sessionClientCandidates('target');
        $reference = WeakReference::create($original);
        $this->server->removeClient($original);
        $original->close();
        [, $peer] = array_pop($this->connections);
        socket_close($peer);
        unset($original);
        self::assertNull($reference->get(), 'An unadvanced session cursor must retain only scalar positions');
        self::assertSame([], new ReflectionProperty(WebSocketServer::class, 'sessionClients')->getValue($this->server));
        $this->connect('target', 'g');
        self::assertSame([], iterator_to_array($clients, false));
    }

    public function testIndexedTargetRejectsRekeyDepartureAndSameKeyReplacement(): void
    {
        $client = $this->connect(null, 'g');
        $key = $client->acceptKey;
        $target = $this->server->clientTarget($key);
        self::assertSame($client, $target?->getClient());
        $client->acceptKey = 'other-key';
        self::assertNull($this->server->clientTarget($key));
        self::assertNull($target->getClient());
        self::assertSame($client, $this->server->clientTarget('other-key')?->getClient());
        $client->acceptKey = $key;
        self::assertNull($target->getClient(), 'Returning to an old key creates a new address incarnation');
        $current = $this->server->clientTarget($key);
        $replacement = $this->connect(null, 'g');
        $replacement->acceptKey = $key;
        self::assertNull($current->getClient());
        self::assertSame($replacement, $this->server->clientTarget($key)?->getClient());
        $this->server->removeClient($client);
        self::assertSame($replacement, $this->server->clientTarget($key)?->getClient());
        $current = $this->server->clientTarget($key);
        $this->server->removeClient($replacement);
        self::assertNull($current->getClient());
        self::assertNull($this->server->clientTarget($key));
        $this->server->attach($replacement);
        self::assertNull($current->getClient());
        self::assertSame($replacement, $this->server->clientTarget($key)?->getClient());
        $replacement->markShouldClose();
        self::assertNull($this->server->clientTarget($key));
        self::assertSame(0, $this->server->rosterCaptures);
    }

    public function testIndexedLookupCapturesBeforeYieldAndCannotFindALaterReplacement(): void
    {
        $client = $this->connect(null, 'g');
        $lookup = new ReflectionMethod(DaemonManager::class, 'clientLookup')->invoke(
            $this->manager, SignalDispatcherFixture::direct(), $this->server, $client->acceptKey);
        $this->server->removeClient($client);
        $replacement = $this->connect(null, 'g');
        $replacement->acceptKey = $client->acceptKey;
        foreach ($lookup as $_) {
        }
        self::assertNull($lookup->getReturn());
        self::assertSame($replacement, $this->server->clientTarget($client->acceptKey)?->getClient());
        self::assertSame(0, $this->server->rosterCaptures);
    }

    public function testEmptyMaintenanceReservationsBelongToDelivery(): void
    {
        $steps = 0;
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL),
            new SignalName('marker'), new WebSocketSignalData(new SignalData()));
        $dispatch = new SignalDispatch($signal, static function () use (&$steps): Generator {
            yield;
            for ($index = 0; $index < 200; $index++) {
                $steps++;
                yield;
            }
        });
        $state = SignalDispatcherFixture::owner($this->manager)->signalDispatchState();
        $state->active = $dispatch;
        new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->manager);
        self::assertSame(64, $steps);
        self::assertTrue($dispatch->hasWork());
    }

    public function testProtectedBroadcastRetainsOneFifoObligationAndEncodesOnceAcrossPortions(): void
    {
        $clients = [];
        for ($index = 0; $index < 130; $index++) {
            $clients[] = $this->connect(null, 'g');
        }
        Hilos::$sr->queueSignal(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
            new SignalName('before'), new WebSocketSignalData(new SignalData()));
        $state = new ProtectedModeStateSignalData(active: true);
        $reference = WeakReference::create($state);
        $this->manager->notifyProtectedModeState($state, null, null);
        unset($state);
        Hilos::$sr->queueSignal(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
            new SignalName('after'), new WebSocketSignalData(new SignalData()));
        self::assertSame(3, Hilos::$sr->getQueuedSignalCount(), 'Admission cannot expand the transport roster synchronously');
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        for ($portion = 0; $portion < 32 && count($clients[0]->prepared) < 2; $portion++) {
            $dispatch->invoke($this->manager);
        }
        self::assertCount(2, $clients[0]->prepared);
        self::assertCount(1, $clients[129]->prepared, 'The later physical recipients remain retained');
        self::assertNotNull($reference->get(), 'The original batch still owns its actual payload');
        $future = $this->connect(null, 'g');
        for ($portion = 0; $portion < 64 && new ReflectionMethod(DaemonManager::class, 'hasRunnableSignalDispatch')
            ->invoke($this->manager); $portion++) {
            $dispatch->invoke($this->manager);
        }
        self::assertNull($reference->get(), 'Completed physical delivery releases its original payload without GC');
        self::assertSame(3, $this->manager->encodes);
        foreach ($clients as $client) {
            self::assertSame(['before', SignalTypeConstants::PROTECTED_MODE, 'after'], array_map(
                static fn(DeliveryFrame $frame): string => json_decode($frame->json, true)['type'], $client->prepared,
            ));
            self::assertSame($clients[0]->prepared[1], $client->prepared[1]);
        }
        self::assertCount(1, $future->prepared);
        self::assertSame('after', json_decode($future->prepared[0]->json, true)['type']);
        self::assertSame(2, $this->server->rosterCaptures, 'Only the two ordinary all-connected broadcasts use that entrance');
    }

    /**
     * The state the node announces to an open tab, prepared for that tab by the ordinary path of the real broadcast,
     * leaves as the frames of the wire contract sample: the lift with every word null, the lock-out with the title and
     * message it is given, and the admitted verifier's banner. The portioned encoder is not reached: this harness gives
     * its worker server no transport loop, and none of these states carries text longer than one portion.
     */
    public function testAnnouncesTheProtectedModeFramesOfItsWireContractSample(): void
    {
        $client = $this->connect(null, 'g');
        $announce = function (WireContractCase $case, ProtectedModeStateSignalData $state) use ($client): void {
            $sent = count($client->prepared);
            $this->manager->notifyProtectedModeState($state, null, null);
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
            for ($portion = 0; $portion < 32 && count($client->prepared) === $sent; $portion++) {
                $dispatch->invoke($this->manager);
            }
            self::assertCount($sent + 1, $client->prepared, 'The open tab is told the state once');
            $case->assertSent($client->prepared[$sent]->json);
        };

        WireContract::read('frame/protected_mode.json')->prove([
            'lifted' => fn(WireContractCase $case) => $announce($case, new ProtectedModeStateSignalData(active: false)),
            'locked-out' => fn(WireContractCase $case) => $announce($case, new ProtectedModeStateSignalData(
                active: true, operation: 'restore', title: 'Restoring a backup', message: 'Back shortly.',
            )),
            'admitted' => fn(WireContractCase $case) => $announce($case, new ProtectedModeStateSignalData(
                active: false, operation: 'restore', acceptsPass: true, passIssued: true,
                bannerMessage: 'You are checking a restored backup.',
            )),
        ]);
    }

    public function testFinalBrowserPrefixIncludesTheWholeProtectedBatchAndNotLaterNotifications(): void
    {
        $clients = [];
        for ($index = 0; $index < 130; $index++) {
            $clients[] = $this->connect(null, 'g');
        }
        $this->manager->notifyProtectedModeState(new ProtectedModeStateSignalData(active: true), null, null);
        new ReflectionProperty(DaemonManager::class, 'shutdownStartTime')->setValue($this->manager, microtime(true));
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        $release = new ReflectionMethod(DaemonManager::class, 'releaseBrowsersOnceWorkersLeft');
        $released = new ReflectionProperty(DaemonManager::class, 'browsersReleased');
        $dispatch->invoke($this->manager);
        $release->invoke($this->manager);
        self::assertFalse($released->getValue($this->manager));
        self::assertSame([], $clients[129]->prepared);
        for ($portion = 0; $portion < 32 && !$released->getValue($this->manager); $portion++) {
            $this->manager->notifyProtectedModeState(new ProtectedModeStateSignalData(active: false), null, null);
            $dispatch->invoke($this->manager);
            $release->invoke($this->manager);
        }
        self::assertTrue($released->getValue($this->manager));
        self::assertTrue(Hilos::$sr->hasQueuedSignals(), 'Later batches cannot extend the captured complete prefix');
        foreach ($clients as $client) {
            self::assertNotEmpty($client->prepared);
            self::assertTrue(json_decode($client->prepared[0]->json, true)['data']['active']);
            $client->write();
            self::assertTrue($client->shouldClose());
        }
    }

    /** @param bool $stop Whether worker-stop accounting owns the lifecycle effect */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testCapturedChildNotificationFinishesOnItsMasterAfterTakeover(bool $stop): void
    {
        $clients = [];
        for ($index = 0; $index < 130; $index++) {
            $clients[] = $this->connect(null, 'g');
        }
        $router = Hilos::$sr;
        $owner = SignalDispatcherFixture::owner($this->manager);
        $effect = $owner->queueSignalEffect(function (): Generator {
            yield;
            $this->manager->notifyProtectedModeState(new ProtectedModeStateSignalData(active: true), null, null);
        }, null);
        $workers = $this->createMock(WorkerServer::class);
        $workers->method('pendingStopDispatch')->willReturn($stop ? 1 : null);
        $workers->method('isReadyToShutdown')->willReturn(true);
        $workers->expects($stop ? self::once() : self::never())->method('completeStopDispatch')->with(1, []);
        $owner->captureSignalDispatchPrefixes($workers, !$stop);
        $state = $owner->retainedState();
        $prefix = $stop ? $state->stop : $state->browsers;
        $owner->advanceInitialSignalEffect($effect);
        self::assertSame([], $state->effects);
        self::assertSame(1, $router->getQueuedSignalCount());

        $replacement = new DeliveryTestManager();
        $replacement->registerServer(new DeliveryTestWorkerServer());
        Hilos::initSignalRouter($router);
        $replacement->getAgentManagerDaemon()->bindSignalDispatcher(SignalDispatcherFixture::owner($replacement), $router);
        $router->queueSignal(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
            new SignalName('later'), new WebSocketSignalData(new SignalData()));
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        $dispatch->invoke($replacement);
        $dispatch->invoke($this->manager);
        self::assertFalse($prefix->complete);
        self::assertNotNull($state->active);
        self::assertSame($prefix->id, $stop ? $state->active->stopPrefixId : $state->active->browserPrefixId);
        self::assertCount(1, $clients[0]->prepared);
        self::assertSame([], $clients[129]->prepared);
        for ($portion = 0; $portion < 32 && !$prefix->complete; $portion++) {
            $dispatch->invoke($this->manager);
        }
        self::assertTrue($prefix->complete);
        foreach ($clients as $client) {
            self::assertCount(1, $client->prepared);
            self::assertSame($clients[0]->prepared[0], $client->prepared[0]);
        }
        self::assertSame(1, $router->getQueuedSignalCount());
        $dispatch->invoke($replacement);
        self::assertFalse($router->hasQueuedSignals());
    }

    /**
     * @param bool $stop Whether worker-stop accounting captured the parent
     * @param bool $switchRouter Whether the child is queued on a different physical FIFO
     * @param bool $batch Whether the child is a local cohort
     * @param bool $again Whether another assignment follows the child's enqueue
     */
    #[TestWith([false, false, true, true])]
    #[TestWith([true, true, false, true])]
    #[TestWith([true, false, false, false])]
    #[TestWith([false, true, true, false])]
    public function testContinuedEffectCapturesItsChildOnTheReceivingFifo(bool $stop, bool $switchRouter, bool $batch, bool $again): void
    {
        $clients = [];
        for ($index = 0; $index < 130; $index++) {
            $clients[] = $this->connect(null, 'g');
        }
        $owner = SignalDispatcherFixture::owner($this->manager);
        $effect = $owner->queueSignalEffect(function () use ($batch): Generator {
            yield;
            yield;
            if ($batch) {
                $this->manager->notifyProtectedModeState(new ProtectedModeStateSignalData(active: true), null, null);
            } else {
                Hilos::$sr->queueSignal(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
                    new SignalName('child'), new WebSocketSignalData(new SignalData()));
            }
        }, null);
        $workers = $this->createMock(WorkerServer::class);
        $workers->method('pendingStopDispatch')->willReturn($stop ? 1 : null);
        $workers->expects($stop ? self::once() : self::never())->method('completeStopDispatch')->with(1, []);
        $workers->method('isReadyToShutdown')->willReturn(true);
        $owner->captureSignalDispatchPrefixes($workers, !$stop);
        $prefix = $stop ? $owner->retainedState()->stop : $owner->retainedState()->browsers;
        $owner->runSignalPortion($effect, 1);
        $router = $switchRouter ? new SignalRouter() : Hilos::$sr;
        $reader = $this->assignDeliveryReader($router);
        $router->queueLocalClientSignals($this->server->localClientSignals(new SignalName('before'), new SignalData(), static fn(): bool => true));
        $owner->advanceInitialSignalEffect($effect);
        $this->manager->notifyProtectedModeState(new ProtectedModeStateSignalData(active: false), null, null);
        if ($again) {
            $reader = $this->assignDeliveryReader($router);
        }
        $drain = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        $drain->invoke($this->manager);
        self::assertFalse($prefix->complete);
        for ($pass = 0; $pass < 64 && count($clients[0]->prepared) < 2; $pass++) {
            $drain->invoke($reader);
            $drain->invoke($this->manager);
        }
        self::assertCount(2, $clients[0]->prepared);
        self::assertCount(1, $clients[129]->prepared);
        self::assertSame('before', json_decode($clients[129]->prepared[0]->json, true)['type']);
        self::assertFalse($prefix->complete);
        for ($pass = 0; $pass < 64 && !$prefix->complete; $pass++) {
            $drain->invoke($reader);
            $drain->invoke($this->manager);
        }
        self::assertTrue($prefix->complete);
        self::assertCount(2, $clients[129]->prepared, 'The independent last cohort still owes its final recipient');
        self::assertSame($batch ? SignalTypeConstants::PROTECTED_MODE : 'child', json_decode($clients[129]->prepared[1]->json, true)['type']);
    }

    /**
     * @param string $capture Exact progress of the two physical lifetimes at capture
     * @param bool $batch Whether the child uses the local batch enqueue
     * @param bool $retire Whether the reader finishes the parent's raw intake before capturing
     */
    #[TestWith(['parent active', false])]
    #[TestWith(['child queued', true])]
    #[TestWith(['child active', false])]
    #[TestWith(['child complete', true])]
    #[TestWith(['child queued', true, true])]
    #[TestWith(['child active', false, true])]
    #[TestWith(['child complete', true, true])]
    public function testLateCaptureFollowsAChildAlreadyQueuedOnAnotherFifo(string $capture, bool $batch, bool $retire = false): void
    {
        $recipient = $this->connect(null, 'g');
        $parentRouter = Hilos::$sr;
        $childRouter = new SignalRouter();
        $owner = SignalDispatcherFixture::owner($this->manager);
        $childReader = $this->assignDeliveryReader($childRouter);
        $childOwner = SignalDispatcherFixture::owner($childReader);
        $workers = new DeliveryTestWorkerServer();
        $admit = new ReflectionMethod(SignalDispatcher::class, 'admitSignalInput');
        $parentRouter->queueLocalClientSignals($this->server->localClientSignals(new SignalName('parent'), new SignalData(),
            function () use ($batch, $childRouter): bool {
                if ($batch) {
                    $childRouter->queueLocalClientSignals($this->server->localClientSignals(new SignalName('child'), new SignalData(),
                        static fn(): bool => true));
                } else {
                    $childRouter->queueSignal(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
                        new SignalName('child'), new WebSocketSignalData(new SignalData()));
                }
                return false;
            }));
        $parent = $admit->invoke($owner, $owner->retainedState()->intake, $workers, $this->server, null, null, null);
        for ($step = 0; $step < 64 && !$childRouter->hasQueuedSignals(); $step++) {
            $owner->runSignalPortion($parent, 1);
        }
        self::assertSame(1, $childRouter->getQueuedSignalCount());
        self::assertTrue($parent->hasWork());
        $child = null;
        $childRouter->queueLocalClientSignals($this->server->localClientSignals(new SignalName('independent'), new SignalData(),
            static fn(): bool => true));
        if ($capture !== 'parent active') {
            $owner->runSignalPortion($parent, 64);
            self::assertFalse($parent->hasWork());
        }
        if ($capture === 'child active' || $capture === 'child complete') {
            $child = $admit->invoke($childOwner, $childOwner->retainedState()->intake, $workers, $this->server, null, null, null);
            $childOwner->runSignalPortion($child, $capture === 'child active' ? 1 : 64);
            self::assertSame($capture === 'child active', $child->hasWork());
        }

        $reader = $this->assignDeliveryReader($parentRouter);
        $other = SignalDispatcherFixture::owner($reader);
        if ($retire) {
            $next = new SignalRouter();
            Hilos::initSignalRouter($next);
            $reader->getAgentManagerDaemon()->bindSignalDispatcher($other, $next);
            $other->dispatch($workers, $this->server, null, null, null, false);
            self::assertSame([], $other->retainedState()->retired);
        }
        $workers = $this->createMock(WorkerServer::class);
        $workers->method('pendingStopDispatch')->willReturn(1);
        $workers->method('isReadyToShutdown')->willReturn(true);
        $workers->expects(self::once())->method('completeStopDispatch')->with(1, []);
        $other->captureSignalDispatchPrefixes($workers, true);
        $owner->runSignalPortion($parent, 64);
        $other->dispatch($workers, null, null, null, null, true);
        foreach ([$other->retainedState()->stop, $other->retainedState()->browsers] as $prefix) {
            self::assertSame($capture === 'child complete', $prefix->complete);
            self::assertFalse($prefix->includesChild($childRouter, 2));
        }
        if ($child === null) {
            $child = $admit->invoke($childOwner, $childOwner->retainedState()->intake, $workers, $this->server, null, null, null);
            $other->dispatch($workers, null, null, null, null, true);
            self::assertFalse($other->retainedState()->stop->complete);
            self::assertFalse($other->retainedState()->browsers->complete);
        }
        $childOwner->runSignalPortion($child, 64);
        $other->dispatch($workers, null, null, null, null, true);
        self::assertTrue($other->retainedState()->stop->complete);
        self::assertTrue($other->retainedState()->browsers->complete);
        self::assertSame(1, $childRouter->getQueuedSignalCount());
        self::assertCount(1, $recipient->prepared);
        self::assertSame('child', json_decode($recipient->prepared[0]->json, true)['type']);
    }

    /**
     * @param string $capture When the second master captures its physical boundary
     * @param string $terminal How the original ordinary lifetime ends
     */
    #[TestWith(['queued', 'complete'])]
    #[TestWith(['active', 'complete'])]
    #[TestWith(['none', 'complete'])]
    #[TestWith(['active', 'executor leaves'])]
    #[TestWith(['queued', 'observer leaves'])]
    #[TestWith(['queued', 'failed'])]
    public function testSharedFifoWaitsForPhysicalSettlement(string $capture, string $terminal): void
    {
        $clients = [];
        for ($index = 0; $index < 130; $index++) {
            $clients[] = $this->connect(null, 'g');
        }
        $router = Hilos::$sr;
        $failure = new RuntimeException('original cohort failed');
        $router->queueLocalClientSignals($this->server->localClientSignals(new SignalName('first'), new SignalData(),
            static function (WebSocketClient $client) use ($terminal, $clients, $failure): bool {
                if ($terminal === 'failed' && $client === $clients[129]) {
                    throw $failure;
                }
                return true;
            }));
        $owner = SignalDispatcherFixture::owner($this->manager);
        $owner->captureSignalDispatchPrefixes(new DeliveryTestWorkerServer(), true);
        $prefix = $owner->retainedState()->browsers;
        $reader = $this->assignDeliveryReader($router);
        $other = SignalDispatcherFixture::owner($reader);
        $workers = $this->createMock(WorkerServer::class);
        $workers->method('pendingStopDispatch')->willReturn(1);
        $workers->expects(in_array($terminal, ['failed', 'observer leaves'], true) || $capture === 'none' ? self::never() : self::once())
            ->method('completeStopDispatch')->with(1, []);
        if ($capture === 'queued') {
            $other->captureSignalDispatchPrefixes($workers, false);
        }
        $drain = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        $drain->invoke($this->manager);
        self::assertCount(1, $clients[0]->prepared);
        self::assertSame([], $clients[129]->prepared);
        if ($capture === 'active') {
            $other->captureSignalDispatchPrefixes($workers, false);
        }
        $observed = $other->retainedState()->stop;
        $router->queueLocalClientSignals($this->server->localClientSignals(new SignalName('second'), new SignalData(), static fn(): bool => true));
        for ($pass = 0; $pass < 16; $pass++) {
            $drain->invoke($reader);
        }
        self::assertSame(1, $router->getQueuedSignalCount());
        self::assertCount(1, $clients[0]->prepared);
        self::assertSame([], $clients[129]->prepared);
        self::assertFalse($observed?->complete ?? false);
        if ($capture === 'none') {
            $independent = new SignalRouter();
            Hilos::initSignalRouter($independent);
            $reader->getAgentManagerDaemon()->bindSignalDispatcher($other, $independent);
            $separate = new DeliveryTestServer();
            $recipient = $this->connect(null, 'g');
            $separate->attach($recipient);
            $independent->queueLocalClientSignals($separate->localClientSignals(new SignalName('independent'), new SignalData(),
                static fn(): bool => true));
            $drain->invoke($reader);
            self::assertCount(1, $recipient->prepared, 'The same reader can serve a second FIFO while its retired head is blocked');
            self::assertSame(1, $router->getQueuedSignalCount());
            Hilos::initSignalRouter($router);
        }
        if ($terminal === 'executor leaves') {
            $owner->discardState();
            self::assertTrue($prefix->failed);
        } else {
            if ($terminal === 'observer leaves') {
                $other->discardState();
                self::assertTrue($observed->failed);
            }
            $caught = null;
            for ($pass = 0; $pass < 64 && !$prefix->complete && !$prefix->failed; $pass++) {
                try {
                    $drain->invoke($this->manager);
                } catch (RuntimeException $error) {
                    $caught = $error;
                }
            }
            self::assertSame($terminal === 'failed' ? $failure : null, $caught);
            self::assertSame($terminal === 'failed', $prefix->failed);
            self::assertSame($terminal !== 'failed', $prefix->complete);
        }
        if ($terminal === 'observer leaves') {
            self::assertCount(1, $clients[129]->prepared);
            return;
        }
        self::assertSame(1, $router->getQueuedSignalCount(), 'The later cohort stayed outside the original capture');
        for ($pass = 0; $pass < 64; $pass++) {
            $drain->invoke($reader);
        }
        self::assertSame($capture !== 'none' && $terminal !== 'failed', $observed?->complete ?? false);
        self::assertSame($terminal === 'failed', $observed?->failed ?? false);
        self::assertSame(['first', 'second'], array_map(static fn(DeliveryFrame $frame): string => json_decode($frame->json, true)['type'],
            $clients[0]->prepared));
        self::assertSame(in_array($terminal, ['executor leaves', 'failed'], true) ? ['second'] : ['first', 'second'],
            array_map(static fn(DeliveryFrame $frame): string => json_decode($frame->json, true)['type'], $clients[129]->prepared));
    }

    /** @param bool $fail Whether the shared physical delivery fails at its last recipient */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testForeignTerminalWakesAnObserverWhileAnotherFifoCanDeliver(bool $fail): void
    {
        $clients = [];
        for ($index = 0; $index < 130; $index++) {
            $clients[] = $this->connect(null, 'g');
        }
        $router = Hilos::$sr;
        $failure = new RuntimeException('last recipient failed');
        $router->queueLocalClientSignals($this->server->localClientSignals(new SignalName('first'), new SignalData(),
            static function (WebSocketClient $client) use ($fail, $clients, $failure): bool {
                if ($fail && $client === $clients[129]) {
                    throw $failure;
                }
                return true;
            }));
        $owner = SignalDispatcherFixture::owner($this->manager);
        $owner->captureSignalDispatchPrefixes(new DeliveryTestWorkerServer(), true);
        $drain = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        $drain->invoke($this->manager);
        $reader = $this->assignDeliveryReader($router);
        $other = SignalDispatcherFixture::owner($reader);
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($reader, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($reader);
        try {
            $other->captureSignalDispatchPrefixes(new DeliveryTestWorkerServer(), true);
            $observed = $other->retainedState()->browsers;
            $drain->invoke($reader);
            self::assertFalse($observed->complete);
            self::assertFalse($loop->hasReadyWork());
            $independent = new DeliveryTestManager();
            $separate = new DeliveryTestServer();
            $recipient = $this->connect(null, 'g');
            $separate->attach($recipient);
            Hilos::$sr->queueLocalClientSignals($separate->localClientSignals(new SignalName('independent'), new SignalData(),
                static fn(): bool => true));
            $drain->invoke($independent);
            self::assertCount(1, $recipient->prepared);
            self::assertSame([], $clients[129]->prepared);
            self::assertFalse($loop->hasReadyWork());

            Hilos::initSignalRouter($router);
            $caught = null;
            for ($pass = 0; $pass < 64 && $owner->retainedState()->active !== null; $pass++) {
                try {
                    $drain->invoke($this->manager);
                } catch (RuntimeException $error) {
                    $caught = $error;
                }
            }
            self::assertSame($fail ? $failure : null, $caught);
            self::assertTrue($loop->hasReadyWork(), 'Settlement alone cues the waiting master on an empty FIFO');
            $loop->tick();
            $drain->invoke($reader);
            self::assertSame($fail, $observed->failed);
            self::assertSame(!$fail, $observed->complete);
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($reader);
            $loop->close();
        }
    }

    /**
     * @param bool $workerless Whether the first reader serves only browser batches
     * @param bool $switch Whether the first reader also moves to another empty FIFO
     */
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function testDrainedAssignmentWakesItsOwnReleaseWithoutNewInput(bool $workerless, bool $switch): void
    {
        $client = $this->connect(null, 'g');
        $original = new DeliveryTestManager();
        $owner = SignalDispatcherFixture::owner($original);
        $fifo = Hilos::$sr;
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($original, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($original);
        try {
            $workers = $workerless ? null : new DeliveryTestWorkerServer();
            $owner->dispatch($workers, $this->server, null, null, null, false);
            $state = $owner->retainedState();
            $intake = $state->intake;
            $fifo->queueLocalClientSignals($this->server->localClientSignals(new SignalName('batch'), new SignalData(), static fn (): bool => true));
            self::assertSame(1, $fifo->getQueuedSignalCount());
            $other = $this->assignDeliveryReader($fifo);
            if ($switch) {
                $owner->assignSignalRouter(new SignalRouter());
            }
            $reader = SignalDispatcherFixture::owner($other);
            $reader->captureSignalDispatchPrefixes(null, true);
            $owner->wakeRemainder($workers);
            self::assertFalse($loop->hasReadyWork(), 'This reader sleeps while the other reader owns the browser head');
            $reader->dispatch(null, $this->server, null, null, null, true);
            self::assertCount(1, $client->prepared);
            self::assertFalse($fifo->hasQueuedSignals());
            self::assertTrue($loop->hasReadyWork());
            $loop->tick();
            self::assertTrue($owner->hasRunnableSignalDispatch($workers));
            $owner->dispatch($workers, $this->server, null, null, null, false);
            self::assertFalse($owner->hasRunnableSignalDispatch($workers));
            self::assertNotSame($intake, $state->intake);
            self::assertSame([], $state->retired);
            self::assertSame([], $state->priorInputs);
            $claims = new ReflectionProperty($fifo, 'intakeDispatchers')->getValue($fifo);
            self::assertFalse(isset($claims[$intake]));
            self::assertTrue(isset($claims[$reader->retainedState()->intake]));
            $index = $fifo->dispatchOrigins();
            self::assertFalse(isset(new ReflectionProperty($index, 'readers')->getValue($index)[$state]));
            if ($workerless && $switch) {
                $next = $state->intake->router;
                $next->queueSignal(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
                    new SignalName('later'), new WebSocketSignalData(new SignalData()));
                self::assertFalse($owner->hasRunnableSignalDispatch(null));
                $owner->dispatch(null, $this->server, null, null, null, false);
                self::assertSame(1, $next->getQueuedSignalCount());
            }
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($original);
            $loop->close();
        }
    }

    /** @param bool $fail Whether the old workerless master loses its claim before it reads the batch */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testWorkerlessBrowserPrefixFinishesOrWakesTheNextReaderAtTheSameHead(bool $fail): void
    {
        $client = $this->connect(null, 'g');
        $original = new DeliveryTestManager();
        $original->registerServer($this->server);
        $fifo = Hilos::$sr;
        $owner = SignalDispatcherFixture::owner($original);
        $loop = new EventLoop();
        $otherLoop = new EventLoop();
        $attach = new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop');
        $detach = new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop');
        $drain = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($original, $loop);
        $attach->invoke($original);
        $original->notifyProtectedModeState(new ProtectedModeStateSignalData(active: true), null, null);
        $failure = new RuntimeException('workerless prefix failed');
        if ($fail) {
            $effect = $owner->queueSignalEffect(static function () use ($failure): Generator {
                yield;
                throw $failure;
            }, null);
        }
        $owner->captureSignalDispatchPrefixes(null, true);
        $prefix = $owner->retainedState()->browsers;
        $reader = $this->assignDeliveryReader($fifo);
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($reader, $otherLoop);
        $attach->invoke($reader);
        try {
            $drain->invoke($reader);
            self::assertSame(1, $fifo->getQueuedSignalCount());
            self::assertSame([], $client->prepared);
            self::assertFalse($otherLoop->hasReadyWork());
            if ($fail) {
                try {
                    $owner->advanceInitialSignalEffect($effect);
                    self::fail('The failed source must reach its guard');
                } catch (RuntimeException $error) {
                    self::assertSame($failure, $error);
                }
                self::assertSame(1, $fifo->getQueuedSignalCount());
                self::assertTrue($otherLoop->hasReadyWork());
                $otherLoop->tick();
                $drain->invoke($reader);
            } else {
                for ($pass = 0; $pass < 16 && !$prefix->complete; $pass++) {
                    self::assertTrue($loop->hasReadyWork());
                    $loop->tick();
                    $drain->invoke($original);
                }
            }
            self::assertSame($fail, $prefix->failed);
            self::assertSame(!$fail, $prefix->complete);
            self::assertCount(1, $client->prepared);
            self::assertFalse($fifo->hasQueuedSignals());
        } finally {
            $detach->invoke($reader);
            $detach->invoke($original);
            $otherLoop->close();
            $loop->close();
        }
    }

    /** @param bool $fail Whether the captured continuation throws or is canceled before producing its child */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testTerminalParentDoesNotProduceItsRemainingChildAfterAssignment(bool $fail): void
    {
        $owner = SignalDispatcherFixture::owner($this->manager);
        $failure = new RuntimeException('parent failed');
        $effect = $owner->queueSignalEffect(function () use ($failure, $fail): Generator {
            yield;
            yield;
            if ($fail) {
                throw $failure;
            }
            $this->manager->notifyProtectedModeState(new ProtectedModeStateSignalData(active: true), null, null);
        }, null);
        $owner->captureSignalDispatchPrefixes(new DeliveryTestWorkerServer(), true);
        $prefix = $owner->retainedState()->browsers;
        $owner->runSignalPortion($effect, 1);
        $reader = $this->assignDeliveryReader(Hilos::$sr);
        if (!$fail) {
            $effect->cancel();
        }
        $caught = null;
        try {
            $owner->advanceInitialSignalEffect($effect);
        } catch (RuntimeException $error) {
            $caught = $error;
        }
        self::assertSame($fail ? $failure : null, $caught);
        new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->manager);
        self::assertSame($fail, $prefix->failed);
        self::assertSame(!$fail, $prefix->complete);
        self::assertFalse(Hilos::$sr->hasQueuedSignals());
        self::assertSame(0, $reader->encodes);
    }

    public function testALaterLocalBatchFailureCannotFailTheCapturedBrowserPrefix(): void
    {
        $clients = [];
        for ($index = 0; $index < 130; $index++) {
            $clients[] = $this->connect(null, 'g');
        }
        $this->manager->notifyProtectedModeState(new ProtectedModeStateSignalData(active: true), null, null);
        new ReflectionProperty(DaemonManager::class, 'shutdownStartTime')->setValue($this->manager, microtime(true));
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        $release = new ReflectionMethod(DaemonManager::class, 'releaseBrowsersOnceWorkersLeft');
        $dispatch->invoke($this->manager);
        $state = SignalDispatcherFixture::owner($this->manager)->signalDispatchState();
        $prefix = $state->browsers;
        self::assertFalse($prefix->complete);
        $failure = new RuntimeException('later local batch failed');
        $targets = static function () use ($failure): Generator {
            yield null;
            throw $failure;
        };
        Hilos::$sr->queueLocalClientSignals(new LocalClientSignalBatch(new SignalName('later'), new SignalData(), $targets(),
            static fn(int $slot): ?BrowserDeliveryTarget => null));
        $failures = [];
        for ($portion = 0; $portion < 64 && (!$prefix->complete || $failures === []); $portion++) {
            try {
                $dispatch->invoke($this->manager);
            } catch (RuntimeException $actual) {
                $failures[] = $actual;
            }
            $release->invoke($this->manager);
        }
        self::assertSame([$failure], $failures);
        self::assertFalse($prefix->failed);
        self::assertTrue($prefix->complete);
        self::assertTrue(new ReflectionProperty(DaemonManager::class, 'browsersReleased')->getValue($this->manager));
        foreach ($clients as $client) {
            self::assertCount(1, $client->prepared);
            self::assertTrue(json_decode($client->prepared[0]->json, true)['data']['active']);
        }
    }

    public function testAnUnconsumedLocalBatchCannotKeepItsOriginalServerOrRosterAlive(): void
    {
        $server = new DeliveryTestServer();
        $client = $this->connect(null, 'g');
        $server->attach($client);
        $batch = $server->localClientSignals(new SignalName('marker'), new SignalData(), static fn(): bool => true);
        $reference = WeakReference::create($server);
        unset($server);
        self::assertNull($reference->get(), 'A queued scalar cohort must not retain its former transport owner');
        self::assertNull($batch->consumeTarget());
        self::assertFalse($batch->isComplete());
        self::assertNull($batch->consumeTarget());
        self::assertTrue($batch->isComplete());
        self::assertSame([], $client->prepared);
    }

    public function testProtectedAdmissionRejectsRekeyedAndReplacementTransportsBeforeTheirVisit(): void
    {
        $rekeyed = $this->connect('target', 'g');
        $departed = $this->connect('target', 'g');
        $survivor = $this->connect('target', 'g');
        $this->manager->notifyProtectedModeSessionState(new ProtectedModeStateSignalData(active: true), 'target');
        $originalKey = $rekeyed->acceptKey;
        $rekeyed->acceptKey = 'changed';
        $rekeyed->acceptKey = $originalKey;
        $this->server->removeClient($departed);
        $replacement = $this->connect('target', 'g');
        $replacement->acceptKey = $departed->acceptKey;
        for ($portion = 0; $portion < 8; $portion++) {
            new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->manager);
        }
        self::assertSame([], $rekeyed->prepared);
        self::assertSame([], $departed->prepared);
        self::assertSame([], $replacement->prepared);
        self::assertCount(1, $survivor->prepared);
        self::assertSame(SignalTypeConstants::PROTECTED_MODE, json_decode($survivor->prepared[0]->json, true)['type']);
        self::assertSame(0, $this->server->rosterCaptures);
    }

    public function testBudgetedBroadcastLoadReturnsToNativeIoAndDueOwners(): void
    {
        $clients = [];
        for ($index = 0; $index < 256; $index++) {
            $clients[] = $this->connect(null, 'g');
        }
        for ($broadcast = 0; $broadcast < 8; $broadcast++) {
            Hilos::$sr->queueSignal(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL),
                new SignalName('marker-' . $broadcast), new WebSocketSignalData(new DeliveryTestPayload()));
        }
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->manager, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->manager);
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        $reads = 0;
        $due = 0;
        $loop->registerRead($pair[0], static function () use ($pair, &$reads): void {
            self::assertSame('x', socket_read($pair[0], 1));
            $reads++;
        });
        $timer = $loop->createTimer(static function () use (&$due): void {
            $due++;
        });
        $runnable = new ReflectionMethod(DaemonManager::class, 'hasRunnableSignalDispatch');
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
        $iterations = 0;
        try {
            while ($runnable->invoke($this->manager)) {
                self::assertLessThan(512, $iterations, 'The finite WS_ALL cohort must keep progressing');
                socket_write($pair[1], 'x');
                $timer->armAt(0.0);
                $loop->tick();
                self::assertSame($iterations + 1, $reads);
                self::assertSame($iterations + 1, $due);
                $dispatch->invoke($this->manager);
                $iterations++;
            }
            self::assertGreaterThan(1, $iterations, 'The load must yield between guarded dispatch budgets');
            self::assertSame($iterations, $reads);
            self::assertSame($iterations, $due);
            self::assertSame(8, $this->manager->encodes);
            self::assertSame(0, $this->server->rosterCaptures, 'WS_ALL addresses every original member through the index');
            foreach ($clients as $client) {
                self::assertCount(8, $client->prepared);
                foreach ($client->prepared as $index => $frame) {
                    self::assertSame($clients[0]->prepared[$index], $frame);
                    self::assertSame('marker-' . $index, json_decode($frame->json, true)['type']);
                }
            }
        } finally {
            $timer->close();
            $loop->unregister($pair[0]);
            socket_close($pair[0]);
            socket_close($pair[1]);
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->manager);
            $loop->close();
        }
    }

    /**
     * Agents stopping and starting by the dozen release far more between two master rounds than a
     * round's retirement share retires, and the backlog took the master past its memory limit. A
     * round retires a bounded portion of what lies beyond the bound first, also when its own signal
     * work outlasts its deadline and it gets one share; the excess keeps the dispatch cued, and the
     * rounds bring the shared queue down to the bound. The rest stays with the share and keeps the
     * dispatch cued.
     */
    public function testAMasterRoundRetiresABurstBeyondTheBoundBeforeItsShare(): void
    {
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->manager, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->manager);
        $arena = RtRowArena::process();
        try {
            $burst = [];
            for ($agent = 0; $agent < RtRowArena::SHARED_BACKLOG_RELEASES + 1024; $agent++) {
                $burst[] = RtRowValues::fromNative(['agent' => $agent, 'state' => 'frozen']);
            }
            foreach ($burst as $values) {
                $values->release();
            }
            $burst = [];
            self::assertGreaterThanOrEqual(RtRowArena::SHARED_BACKLOG_RELEASES + 1024, $arena->retention()->pendingReleases);

            $round = false;
            $held = false;
            SignalDispatcherFixture::queue($this->manager,
                static function () use (&$round, &$held): Generator {
                    while (!$round) {
                        yield;
                    }
                    // Longer than the round's 2 ms budget: the round ends after its first share.
                    usleep(3000);
                    $held = true;
                });
            self::assertFalse($held, 'The effect waits for the round');
            $round = true;
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            $pages = $arena->retention()->pages;
            $dispatch->invoke($this->manager);

            self::assertTrue($held, 'The round\'s own signal work outlasted its deadline');
            $retired = $pages - $arena->retention()->pages;
            self::assertGreaterThan(0, $retired, 'The round retired a portion of the burst');
            self::assertLessThanOrEqual(RtRowArena::EXCESS_RETIREMENT_STEPS + RtWorkBudget::DEFAULT_STEPS, $retired,
                'The round spent no more than its excess retirement and its share');
            for ($rounds = 1; $arena->retention()->pendingReleases > RtRowArena::SHARED_BACKLOG_RELEASES; $rounds++) {
                self::assertLessThan(64, $rounds, 'The rounds bring the queue down to its bound');
                self::assertTrue($loop->hasReadyWork(), 'The excess keeps the dispatch cued');
                $dispatch->invoke($this->manager);
            }
            self::assertTrue($arena->hasPendingRetirement(), 'The rest is left to the share');
            self::assertTrue($loop->hasReadyWork(), 'The rest keeps the dispatch cued');
        } finally {
            while ($arena->hasPendingRetirement()) {
                $arena->advanceRetirement(new RtWorkBudget());
            }
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->manager);
            $loop->close();
        }
    }

    /** @return iterable<string, array{bool}> The ordinary router and one-hop receiving paths */
    public static function dispatchOrigins(): iterable
    {
        yield 'ordinary' => [false];
        yield 'forwarded' => [true];
    }

    /** @param bool $forwarded Whether the signal was received as a one-hop peer fan-out */
    #[DataProvider('dispatchOrigins')]
    public function testActualSignalLifetimeKeepsOnePreparedFrameAcrossPhysicalPortions(bool $forwarded): void
    {
        $clients = [];
        for ($index = 0; $index < 130; $index++) {
            $clients[] = $this->connect(null, 'g');
        }
        $payload = new DeliveryTestPayload();
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
            new SignalName('delivery_marker'), new WebSocketSignalData($payload));
        $dispatch = $forwarded
            ? new ReflectionMethod(SignalDispatcher::class, 'createClientFanoutDispatch')->invoke(
            new ReflectionMethod(DaemonManager::class, 'signalDispatcher')->invoke($this->manager),
            $signal, $this->server)
            : $this->createDispatch($signal);
        $this->advanceDispatch($dispatch, 64);
        $delivered = count(array_filter($clients, static fn(DeliveryTestClient $client): bool => $client->prepared !== []));
        self::assertGreaterThan(0, $delivered);
        self::assertLessThanOrEqual(64, $delivered);
        self::assertSame(SignalDispatchPhase::Destinations, $dispatch->phase);
        while ($dispatch->hasWork()) {
            $this->advanceDispatch($dispatch, 64);
        }
        foreach ($clients as $client) {
            self::assertCount(1, $client->prepared);
            self::assertSame($clients[0]->prepared[0], $client->prepared[0]);
        }
        self::assertSame(1, $this->manager->encodes);
        self::assertSame(1, $payload->encodes);
        self::assertSame(SignalDispatchPhase::Complete, $dispatch->phase);
        self::assertNull($dispatch->frame);
        self::assertNull($dispatch->destinations);
        self::assertNull($dispatch->physical);
    }

    public function testGroupRejoinDuringThePhysicalLookupCannotReceiveTheOldSignal(): void
    {
        for ($index = 0; $index < 65; $index++) {
            $this->connect(null, 'other');
        }
        $target = $this->connect(null, 'g');
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_GROUP),
            new SignalName('delivery_marker'), new WebSocketSignalData(new DeliveryTestPayload(), targetGroup: 'g'));
        $dispatch = $this->createDispatch($signal);
        while ($dispatch->physical === null) {
            self::assertTrue($dispatch->hasWork());
            $this->advanceDispatch($dispatch, 1);
        }
        self::assertTrue(Hilos::$sr->isCurrentClientDestination($dispatch->destinations->current()));
        $this->advanceDispatch($dispatch, 1);
        self::assertSame([], $target->prepared);
        Hilos::$sr->unsubscribeFromGroup('g', new WebSocketGroupUnsubscribeSignalDTO($target->acceptKey, 'g'));
        Hilos::$sr->subscribeToGroup('g', new WebSocketGroupSubscribeSignalDTO($target->acceptKey, 'g'), membershipGeneration: 0);
        self::assertFalse(Hilos::$sr->isCurrentClientDestination($dispatch->destinations->current()));
        while ($dispatch->hasWork()) {
            $this->advanceDispatch($dispatch, 64);
        }
        self::assertSame([], $target->prepared);
        self::assertEquals([new WebSocketDestination($target->acceptKey)], Hilos::$sr->localClientDestinations($signal));
    }

    public function testInterleavedAddressedOperationsKeepTheirOriginalSocketIncarnations(): void
    {
        $original = $this->connect(null, 'g');
        $first = $this->createDispatch(new SignalDTO(
            new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName('first'), new WebSocketSignalData(new SignalData(), targetAcceptKey: $original->acceptKey),
        ));
        for ($portion = 0; $portion < 64 && $first->phase !== SignalDispatchPhase::Destinations; $portion++) {
            $this->advanceDispatch($first, 1);
        }
        self::assertSame(SignalDispatchPhase::Destinations, $first->phase);
        self::assertSame([], $original->prepared);

        $this->server->removeClient($original);
        $replacement = $this->connect(null, 'g');
        $replacement->acceptKey = $original->acceptKey;
        $second = $this->createDispatch(new SignalDTO(
            new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName('second'), new WebSocketSignalData(new SignalData(), targetAcceptKey: $replacement->acceptKey),
        ));
        // The encoder is an existing synchronous hook. Resume the original physical work
        // inside the second operation without installing the first one's legacy scratch.
        $this->manager->onEncode = static function () use ($first): void {
            for ($portion = 0; $portion < 64 && $first->hasWork(); $portion++) {
                $first->runPortion(1);
            }
        };
        for ($portion = 0; $portion < 64 && $second->hasWork(); $portion++) {
            $this->advanceDispatch($second, 1);
        }

        self::assertFalse($first->hasWork());
        self::assertFalse($second->hasWork());
        self::assertSame([], $original->prepared);
        self::assertCount(1, $replacement->prepared);
        self::assertSame('{"type":"second","data":[]}', $replacement->prepared[0]->json);
        self::assertSame(2, $this->manager->encodes);
    }

    public function testConnectionCloseKeepsItsSubscriptionUntilTheTerminalPhaseFinishes(): void
    {
        $client = $this->connect(null, 'g');
        $original = Hilos::$sr->pageSubscription($client->acceptKey);
        $dispatch = $this->createDispatch(new SignalDTO(new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::CONNECTION_CLOSE), new SignalName(SignalTypeConstants::CONNECTION_CLOSE),
            new WebSocketCloseSignalDTO($client->acceptKey)));
        while ($dispatch->phase !== SignalDispatchPhase::Terminal) {
            self::assertTrue($dispatch->hasWork());
            $this->advanceDispatch($dispatch, 1);
            self::assertSame($original, Hilos::$sr->pageSubscription($client->acceptKey));
        }
        while ($dispatch->hasWork()) {
            $this->advanceDispatch($dispatch, 1);
        }
        self::assertNull(Hilos::$sr->pageSubscription($client->acceptKey));
        self::assertSame([], Hilos::$sr->localClientDestinations(new SignalDTO(new SignalSource(SignalSource::AGENT),
            new SignalType(SignalTypeConstants::WS_GROUP), new SignalName('marker'),
            new WebSocketSignalData(new SignalData(), targetGroup: 'g'))));
    }

    public function testANewBrowserNavigationCancelsTheActualSignalBetweenItsPortions(): void
    {
        $client = $this->connect(null, 'g');
        $original = Hilos::$sr->pageSubscription($client->acceptKey);
        $client->acceptJson('{"type":"page_subscribe","page":"p"}');
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalTypeConstants::PAGE_SUBSCRIBE, $signal->signalType->getType());
        $dispatch = $this->createDispatch($signal);
        while ($dispatch->phase === SignalDispatchPhase::Admission) {
            self::assertTrue($dispatch->hasWork());
            $this->advanceDispatch($dispatch, 1);
        }
        self::assertSame(SignalDispatchPhase::Preparation, $dispatch->phase);
        $client->acceptJson('{"type":"page_subscribe","page":"other"}');
        $this->advanceDispatch($dispatch, 64);
        self::assertSame(SignalDispatchPhase::Canceled, $dispatch->phase);
        self::assertFalse($dispatch->hasWork());
        self::assertSame($original, Hilos::$sr->pageSubscription($client->acceptKey));
        self::assertSame('other', $client->pendingPageSubscribe()?->page);
        self::assertSame([], $client->prepared);
    }

    public function testPendingCancellationHidesItsOriginalPageBeforePortionedReleaseAndPreservesOtherPendingPages(): void
    {
        for ($index = 0; $index < 260; $index++) {
            $this->trackPending($index < 130 ? 'live-' . $index : 'cancel-pending', 'p', 'pending-' . $index, ['id' => 1]);
        }
        $this->trackPending('cancel-pending', 'q', 'other-page', ['id' => 2]);
        $this->trackPending('cancel-pending', 'p', 'last-p', ['id' => 3]);
        $last = WeakReference::create(new ReflectionProperty(SignalDispatcher::class, 'pendingPageDeliveries')
            ->getValue(SignalDispatcherFixture::owner($this->manager))['cancel-pending']['last-p']);
        SignalDispatcherFixture::queue($this->manager, static function (): Generator {
            yield;
            for ($step = 0; $step < 1024; $step++) {
                yield;
            }
        });
        new ReflectionMethod(DaemonManager::class, 'cancelPendingPageDeliveries')->invoke(
            $this->manager, SignalDispatcherFixture::direct(), 'cancel-pending', 'p');
        self::assertNotNull($last->get(), 'Pending payload release must wait for its bounded physical step');
        $abandoned = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION),
            new SignalName('p'), new WebSocketPageUpdateSubscriptionSignalDTO('cancel-pending', 'p', deliveryId: 'last-p'));
        self::assertTrue(new ReflectionMethod(DaemonManager::class, 'isAbandonedPageDelivery')->invoke(
            $this->manager, SignalDispatcherFixture::direct(), $abandoned, true));
        $current = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::PAGE_RESUBSCRIBE),
            new WebSocketSignalData(new PageResubscribeSignalData('q', ['id' => 2]), targetAcceptKey: 'cancel-pending'));
        self::assertFalse(new ReflectionMethod(DaemonManager::class, 'isStalePageRecovery')->invoke(
            $this->manager, SignalDispatcherFixture::direct(), $current));
        $this->trackPending('cancel-pending', 'p', 'future', ['id' => 4]);
        for ($portion = 0; $portion < 128; $portion++) {
            new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->manager);
        }
        self::assertNull($last->get());
        $ledger = new ReflectionProperty(SignalDispatcher::class, 'pendingPageDeliveries')->getValue(SignalDispatcherFixture::owner($this->manager));
        self::assertCount(131, $ledger);
        self::assertSame(['other-page', 'future'], array_keys($ledger['cancel-pending']));
        self::assertSame(['id' => 4], $ledger['cancel-pending']['future']->params);
    }

    public function testAnUnadvancedRecoveryCursorCannotPinAPhysicallyCanceledPendingPayload(): void
    {
        $this->trackPending('cancel-pending', 'p', 'old', ['id' => 1]);
        $reference = WeakReference::create(new ReflectionProperty(SignalDispatcher::class, 'pendingPageDeliveries')
            ->getValue(SignalDispatcherFixture::owner($this->manager))['cancel-pending']['old']);
        $recovery = new ReflectionMethod(DaemonManager::class, 'pendingPageRecovery')->invoke(
            $this->manager, SignalDispatcherFixture::direct(), ['pending_owner']);
        $recovery->current();
        new ReflectionMethod(DaemonManager::class, 'cancelPendingPageDeliveries')->invoke(
            $this->manager, SignalDispatcherFixture::direct(), 'cancel-pending');
        self::assertNull($reference->get(), 'A scalar recovery cohort must not retain a completed original record');
        self::assertTrue($recovery->valid());
        while ($recovery->valid()) {
            $recovery->next();
        }
        self::assertFalse(Hilos::$sr->hasQueuedSignals());
    }

    /** @param bool $forwarded Whether the receiving peer entry must queue without delivering */
    #[DataProvider('dispatchOrigins')]
    public function testActualMasterRetainsItsPhysicalRemainderAndWakesOnlyTheGuardedPhase(bool $forwarded): void
    {
        $clients = [];
        for ($index = 0; $index < 130; $index++) {
            $clients[] = $this->connect(null, 'g');
        }
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->manager, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->manager);
        try {
            $payload = new DeliveryTestPayload();
            $signal = new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
                new SignalName('delivery_marker'), new WebSocketSignalData($payload));
            if ($forwarded) {
                $this->manager->deliverFanoutToClients('peer', $signal);
            } else {
                Hilos::$sr->queueSignal($signal->signalSource, $signal->signalType, $signal->signalName, $signal->data);
            }
            self::assertTrue($loop->hasReadyWork());
            $loop->tick();
            self::assertSame(0, $payload->encodes, 'Native ready callbacks must not deliver');
            new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->manager);
            $sent = count(array_filter($clients, static fn(DeliveryTestClient $client): bool => $client->prepared !== []));
            self::assertGreaterThan(0, $sent);
            self::assertLessThanOrEqual(64, $sent);
            self::assertSame([], $clients[129]->prepared);
            self::assertTrue($loop->hasReadyWork());
            $loop->tick();
            self::assertSame($sent, count(array_filter($clients, static fn(DeliveryTestClient $client): bool => $client->prepared !== [])));
            for ($portion = 0; $portion < 16; $portion++) {
                new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->manager);
            }
            self::assertFalse($loop->hasReadyWork());
            foreach ($clients as $client) {
                self::assertCount(1, $client->prepared);
                self::assertSame($clients[0]->prepared[0], $client->prepared[0]);
            }
            self::assertSame(1, $payload->encodes);
            self::assertSame(1, $this->manager->encodes);
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->manager);
            $loop->close();
        }
    }

    public function testAnOldManagerDetachLeavesTheReplacementManagersQueueCueAlive(): void
    {
        $router = Hilos::$sr;
        $oldLoop = new EventLoop();
        $newLoop = new EventLoop();
        $attach = new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop');
        $detach = new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop');
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->manager, $oldLoop);
        $attach->invoke($this->manager);
        $replacement = new DeliveryTestManager();
        Hilos::$sr = $router;
        $replacement->getAgentManagerDaemon()->bindSignalDispatcher(SignalDispatcherFixture::owner($replacement), $router);
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($replacement, $newLoop);
        $attach->invoke($replacement);
        try {
            $detach->invoke($this->manager);
            $payload = new DeliveryTestPayload();
            $router->queueSignal(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
                new SignalName('replacement'), new WebSocketSignalData($payload));
            self::assertFalse($oldLoop->hasReadyWork());
            self::assertTrue($newLoop->hasReadyWork());
            $newLoop->tick();
            self::assertSame(0, $payload->encodes);
            self::assertSame(1, $router->getQueuedSignalCount());
            $detach->invoke($this->manager);
            $router->queueSignal(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
                new SignalName('later'), new WebSocketSignalData($payload));
            self::assertTrue($newLoop->hasReadyWork());
            self::assertSame(2, $router->getQueuedSignalCount());
        } finally {
            $detach->invoke($replacement);
            $oldLoop->close();
            $newLoop->close();
        }
    }

    public function testFacadeReplacementAndLoopRebindPreserveTheExactRetainedDelivery(): void
    {
        $clients = [];
        for ($index = 0; $index < 130; $index++) {
            $clients[] = $this->connect(null, 'g');
        }
        $loop = new EventLoop();
        $attach = new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop');
        $detach = new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop');
        $drain = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->manager, $loop);
        $attach->invoke($this->manager);
        $original = Hilos::$sr;
        try {
            foreach (['first', 'second'] as $name) {
                $original->queueSignal(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
                    new SignalName($name), new WebSocketSignalData(new SignalData()));
            }
            $drain->invoke($this->manager);
            self::assertCount(1, $clients[0]->prepared);
            self::assertSame([], $clients[129]->prepared);
            $retained = SignalDispatcherFixture::owner($this->manager)->retainedState()->active;
            self::assertNotNull($retained);
            Hilos::$sr = new SignalRouter();
            $drain->invoke($this->manager);
            self::assertSame(Hilos::$sr,
                new ReflectionProperty(SignalDispatcher::class, 'signalDispatchRouter')->getValue(SignalDispatcherFixture::owner($this->manager)));
            $detach->invoke($this->manager);
            self::assertFalse($loop->hasReadyWork());
            $attach->invoke($this->manager);
            self::assertTrue($loop->hasReadyWork());
            self::assertSame($retained, SignalDispatcherFixture::owner($this->manager)->retainedState()->active);
            Hilos::$sr->queueSignal(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
                new SignalName('third'), new WebSocketSignalData(new SignalData()));
            for ($portion = 0; $portion < 64; $portion++) {
                $drain->invoke($this->manager);
            }
            foreach ($clients as $client) {
                self::assertSame(['first', 'second', 'third'], array_map(
                    static fn(DeliveryFrame $frame): string => json_decode($frame->json, true)['type'], $client->prepared,
                ));
            }
            self::assertFalse($loop->hasReadyWork());
            $original->queueSignal(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
                new SignalName('detached'), new WebSocketSignalData(new SignalData()));
            self::assertFalse($loop->hasReadyWork(), 'A retired router no longer owns the native cue');
            Hilos::$sr->queueSignal(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
                new SignalName('active'), new WebSocketSignalData(new SignalData()));
            self::assertTrue($loop->hasReadyWork());
        } finally {
            $detach->invoke($this->manager);
            $loop->close();
        }
    }

    /** @param bool $forwarded Whether the final captured lifetime arrived over a peer */
    #[DataProvider('dispatchOrigins')]
    public function testFinalBrowserPrefixWaitsForPhysicalDeliveryWithoutASecondWorkerWave(bool $forwarded): void
    {
        $clients = [];
        for ($index = 0; $index < 130; $index++) {
            $clients[] = $this->connect(null, 'g');
        }
        $workers = new ReflectionMethod(DaemonManager::class, 'findWorkerServer')->invoke($this->manager);
        self::assertTrue($workers->isReadyToShutdown());
        self::assertNull($workers->pendingStopDispatch());
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
            new SignalName('final_browser_marker'), new WebSocketSignalData(new SignalData(['final' => true])));
        if ($forwarded) {
            $this->manager->deliverFanoutToClients('peer', $signal);
        } else {
            Hilos::$sr->queueSignal($signal->signalSource, $signal->signalType, $signal->signalName, $signal->data);
        }
        new ReflectionProperty(DaemonManager::class, 'shutdownStartTime')->setValue($this->manager, microtime(true));
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        $release = new ReflectionMethod(DaemonManager::class, 'releaseBrowsersOnceWorkersLeft');
        $released = new ReflectionProperty(DaemonManager::class, 'browsersReleased');
        $dispatch->invoke($this->manager);
        $release->invoke($this->manager);
        self::assertFalse($released->getValue($this->manager));
        self::assertSame([], $clients[129]->prepared);
        for ($portion = 0; $portion < 16 && !$released->getValue($this->manager); $portion++) {
            for ($index = 0; $index < 10; $index++) {
                Hilos::$sr->queueSignal(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
                    new SignalName('later_browser_marker'), new WebSocketSignalData(new SignalData()));
            }
            $dispatch->invoke($this->manager);
            $release->invoke($this->manager);
        }
        self::assertTrue($released->getValue($this->manager));
        self::assertTrue(Hilos::$sr->hasQueuedSignals(), 'Later intake cannot extend the captured browser boundary');
        foreach ($clients as $client) {
            self::assertNotEmpty($client->prepared);
            self::assertSame('{"type":"final_browser_marker","data":{"final":true}}', $client->prepared[0]->json);
            $client->write();
            self::assertTrue($client->shouldClose(), 'closeOnceWritten follows the complete physical prefix');
        }
    }

    /** @return iterable<string, array{string}> Ways an incomplete packet loses its original lifetime */
    public static function discardedPackets(): iterable
    {
        yield 'page cancellation' => ['cancel'];
        yield 'subscription replacement' => ['replace'];
        yield 'socket close' => ['close'];
    }

    /** @param string $ending Operation retiring the original packet */
    #[DataProvider('discardedPackets')]
    public function testDiscardedPacketsReleaseActualFramesInGuardedPortions(string $ending): void
    {
        $client = $this->connect(null, 'g');
        $client->acceptJson('{"type":"page_subscribe","page":"p"}');
        $original = $client->pendingPageSubscribe();
        self::assertSame($original, Hilos::$sr->getNextQueuedSignal()->data);
        $references = [];
        for ($index = 0; $index < 260; $index++) {
            $frame = DeliveryFrame::fromJson('{"type":"toast","data":{"old":' . $index . '}}');
            $references[] = WeakReference::create($frame);
            $client->sendDeliveryFrame($frame);
        }
        unset($frame);
        $client->prepared = [];
        match ($ending) {
            'cancel' => $client->cancelDeliveries('p'),
            'replace' => $client->acceptJson('{"type":"page_subscribe","page":"p"}'),
            'close' => $client->close(),
        };
        $queue = new ReflectionProperty(WebSocketClient::class, 'deliveryQueue')->getValue($client);
        self::assertFalse($client->isDeliveryPending('p', $original->deliveryId));
        self::assertFalse($queue->hasFrames());
        self::assertSame(0, $queue->getPendingBytes());
        self::assertNotNull($references[0]->get(), 'The admission must leave physical release to bounded guarded effects');
        if ($ending !== 'close') {
            if ($ending === 'cancel') {
                $client->acceptJson('{"type":"page_subscribe","page":"p"}');
            }
            $replacement = $client->pendingPageSubscribe();
            self::assertSame($replacement, Hilos::$sr->getNextQueuedSignal()->data);
            $client->sendFrame('{"type":"toast","data":{"new":true}}');
            $client->completeDelivery('p', $original->deliveryId);
            self::assertTrue($queue->isHeld(), 'An old completion cannot release the replacement packet');
        }
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        for ($portion = 0; $portion < 64; $portion++) {
            $dispatch->invoke($this->manager);
        }
        foreach ($references as $reference) {
            self::assertNull($reference->get(), 'Actual frame release needs neither GC nor the disappearance of the socket');
        }
        if ($ending !== 'close') {
            self::assertTrue($queue->isHeld());
            $client->completeDelivery('p', $replacement->deliveryId);
            self::assertSame(['{"type":"toast","data":{"new":true}}'], $queue->drain(0));
        }
    }

    /** @return iterable<string, array{string}> Indexed page invalidation and whole-socket endings */
    public static function discardedRequests(): iterable
    {
        yield 'one page' => ['page'];
        yield 'all pages' => ['all'];
        yield 'socket close' => ['close'];
    }

    /** @param string $ending Original request cohort being abandoned */
    #[DataProvider('discardedRequests')]
    public function testRequestCancellationReleasesOnlyItsOriginalIndexedCohort(string $ending): void
    {
        $client = $this->connect(null, 'g');
        $references = [];
        $tokens = [];
        for ($index = 0; $index < 260; $index++) {
            $page = $index % 2 === 0 ? 'p' : 'other';
            $client->acceptJson('{"type":"page_update_subscription","page":"' . $page . '"}');
            $request = Hilos::$sr->getNextQueuedSignal()->data;
            $references[] = WeakReference::create($request);
            $tokens[] = [$page, $request->deliveryId];
        }
        unset($request);
        match ($ending) {
            'page' => $client->cancelDeliveries('p'),
            'all' => $client->cancelDeliveries(),
            'close' => $client->close(),
        };
        foreach ($tokens as [$page, $token]) {
            self::assertSame($ending === 'page' && $page === 'other', $client->isDeliveryPending($page, $token));
        }
        self::assertNotNull($references[0]->get(), 'Immediate invalidation cannot destroy the entire original request roster');
        if ($ending !== 'close') {
            $client->acceptJson('{"type":"page_update_subscription","page":"p"}');
            $future = Hilos::$sr->getNextQueuedSignal()->data;
        }
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        for ($portion = 0; $portion < 64; $portion++) {
            $dispatch->invoke($this->manager);
        }
        foreach ($references as $index => $reference) {
            if ($ending === 'page' && $index % 2 !== 0) {
                self::assertNotNull($reference->get());
            } else {
                self::assertNull($reference->get(), 'Actual request payloads must leave without GC');
            }
        }
        if ($ending !== 'close') {
            self::assertTrue($client->isDeliveryPending('p', $future->deliveryId), 'Cleanup cannot touch a newer same-page lifetime');
            $client->completeDelivery('p', $tokens[0][1]);
            self::assertTrue($client->isDeliveryPending('p', $future->deliveryId));
        }
    }

    /** @return iterable<string, array{string}> Independent page and group state endings */
    public static function discardedSubscriptionState(): iterable
    {
        yield 'page only' => ['page'];
        yield 'groups only' => ['groups'];
        yield 'connection' => ['all'];
    }

    /** @param string $ending Subscription state whose exact original payloads must leave */
    #[DataProvider('discardedSubscriptionState')]
    public function testSubscriptionCleanupDetachesNestedStateBeforeReleasingOriginalPayloads(string $ending): void
    {
        $client = $this->connect(null, 'g');
        $key = $client->acceptKey;
        $viewports = [];
        for ($index = 0; $index < 260; $index++) {
            $viewport = new TableViewportSubscription('table-' . $index);
            $viewports[] = WeakReference::create($viewport);
            Hilos::$sr->setTableViewport($key, $viewport);
            Hilos::$sr->subscribeToGroup('group-' . $index, new WebSocketGroupSubscribeSignalDTO($key, 'group-' . $index), membershipGeneration: 0);
        }
        unset($viewport);
        $registry = new ReflectionProperty(SignalRouter::class, 'subscriptions')->getValue(Hilos::$sr);
        $memberships = new ReflectionProperty(SubscriptionRegistry::class, 'groups')->getValue($registry)[$key];
        $groups = [];
        foreach ($memberships as $name => $membership) {
            $groups[$name] = WeakReference::create($membership);
        }
        unset($memberships, $membership);
        match ($ending) {
            'page' => Hilos::$sr->unsubscribeFromPage('p', new WebSocketPageUnsubscribeSignalDTO($key)),
            'groups' => Hilos::$sr->unsubscribeFromAllGroups($key),
            'all' => Hilos::$sr->unsubscribeFromAll($key),
        };
        self::assertCount($ending === 'groups' ? 260 : 0, Hilos::$sr->getTableViewports($key));
        self::assertSame($ending === 'page' ? 'group-0' : null, Hilos::$sr->groupSubscriptionName($key, 'group-0'));
        if ($ending !== 'groups') {
            self::assertNotNull($viewports[0]->get(), 'Page invalidation must not synchronously destroy every table window');
            Hilos::$sr->subscribeToPage('p', new WebSocketPageSubscribeSignalDTO($key, 'p'));
            $replacement = new TableViewportSubscription('table-0');
            Hilos::$sr->setTableViewport($key, $replacement);
        }
        if ($ending !== 'page') {
            self::assertNotNull($groups['group-0']->get(), 'Leaving every group must release payloads in guarded portions');
            Hilos::$sr->subscribeToGroup('group-0', new WebSocketGroupSubscribeSignalDTO($key, 'group-0'), membershipGeneration: 0);
        }
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        for ($portion = 0; $portion < 64; $portion++) {
            $dispatch->invoke($this->manager);
        }
        foreach ($viewports as $viewport) {
            if ($ending === 'groups') {
                self::assertNotNull($viewport->get());
            } else {
                self::assertNull($viewport->get());
            }
        }
        foreach ($groups as $group) {
            if ($ending === 'page') {
                self::assertNotNull($group->get());
            } else {
                self::assertNull($group->get());
            }
        }
        if ($ending !== 'groups') {
            self::assertSame($replacement, Hilos::$sr->getTableViewport($key, 'table-0'));
        }
        self::assertSame('group-0', Hilos::$sr->groupSubscriptionName($key, 'group-0'));
    }

    /** @return iterable<string, array{bool, bool, bool}|array{bool, bool, bool, bool}> Original lifetimes under later ready work */
    public static function effectFairnessEntrances(): iterable
    {
        yield 'local input' => [false, true, false];
        yield 'peer with workers' => [true, true, false];
        yield 'peer without workers' => [true, false, false];
        yield 'local input past later failure' => [false, true, true];
        yield 'peer with workers past later failure' => [true, true, true];
        yield 'peer without workers past later failure' => [true, false, true];
        yield 'local input past later cancellations' => [false, true, false, true];
        yield 'peer with workers past later cancellations' => [true, true, false, true];
        yield 'peer without workers past later cancellations' => [true, false, false, true];
        yield 'local input past later cancellations and failure' => [false, true, true, true];
        yield 'peer with workers past later cancellations and failure' => [true, true, true, true];
        yield 'peer without workers past later cancellations and failure' => [true, false, true, true];
    }

    /**
     * @param bool $forwarded Whether the original raw arrives through the one-hop entrance
     * @param bool $workers Whether the node also has a worker server
     * @param bool $failLater Whether an unrelated later prerequisite fails under the same guard
     * @param bool $cancellations Whether later ready cancellations arrive faster than the whole portion budget
     */
    #[DataProvider('effectFairnessEntrances')]
    public function testFiniteSourcePrerequisitesAndRawPrefixFinishWhileLaterEffectsKeepArriving(
        bool $forwarded, bool $workers, bool $failLater, bool $cancellations = false,
    ): void
    {
        $clients = [];
        for ($index = 0; $index < 40; $index++) {
            $clients[] = $this->connect(null, 'g');
        }
        if (!$workers) {
            new ReflectionProperty(DaemonManager::class, 'servers')->setValue($this->manager, [$this->server]);
        }
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->manager, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->manager);
        $memory = new UploadMemoryMaster('effect-fairness');
        $memory->setTestLimit(1);
        new ReflectionProperty(DaemonManager::class, 'uploadMemory')->setValue($this->manager, $memory);
        $raw = null;
        $memory->enqueueTest('local', 'probe', null, 1,
            function ($delivery, SignalDTO $signal) use ($forwarded, &$raw): void {
                $raw = WeakReference::create($signal->data);
                $outgoing = new SignalDTO(new SignalSource(SignalSource::AGENT),
                    new SignalType(SignalTypeConstants::WS_ALL_CONNECTED), new SignalName('raw_probe'), new WebSocketSignalData($signal->data));
                if ($forwarded) {
                    $this->manager->deliverFanoutToClients('peer', $outgoing);
                } else {
                    Hilos::$sr->queueSignal($outgoing->signalSource, $outgoing->signalType, $outgoing->signalName, $outgoing->data);
                }
            });
        $queue = SignalDispatcherFixture::queue(...);
        $journal = [];
        $queue($this->manager, function (SignalDispatch $dispatch) use ($queue, &$journal): Generator {
            yield;
            for ($step = 0; $step < 100; $step++) {
                yield;
            }
            $journal[] = 'parent';
            $queue($this->manager, static function () use (&$journal): Generator {
                yield;
                for ($step = 0; $step < 130; $step++) {
                    yield;
                }
                $journal[] = 'child';
                yield;
            }, $dispatch);
            yield;
        });
        $state = SignalDispatcherFixture::owner($this->manager)->signalDispatchState();
        $state->browsers = new ReflectionMethod(DaemonManager::class, 'newSignalDispatchPrefix')->invoke($this->manager);
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        $due = 0;
        $native = $loop->createReadyWork(static function () use (&$due): void { $due++; });
        $failure = $failLater ? new RuntimeException('unrelated later source failed') : null;
        $failures = [];
        try {
            for ($portion = 0; $portion < 128 && !$state->browsers->complete; $portion++) {
                $native->markReady();
                $loop->tick();
                self::assertSame($portion + 1, $due);
                $queue($this->manager, function () use ($queue, $portion, $failure, &$journal): Generator {
                    yield;
                    for ($step = 0; $step < 130; $step++) {
                        yield;
                    }
                    $journal[] = 'later-' . $portion;
                    if ($portion === 0 && $failure !== null) {
                        throw $failure;
                    }
                    $queue($this->manager, static function (): Generator {
                        yield;
                        for ($step = 0; $step < 130; $step++) {
                            yield;
                        }
                    });
                    yield;
                });
                if ($cancellations) {
                    for ($later = 0; $later < 70; $later++) {
                        $id = ++$state->commandCancellationSequence;
                        $cancellation = new CommandSignalCancellation($id, 'later-' . $id);
                        $cancellation->holdsComplete = true;
                        $state->commandCancellations[$id] = $cancellation;
                    }
                    unset($cancellation);
                }
                try {
                    $dispatch->invoke($this->manager);
                } catch (RuntimeException $actual) {
                    self::assertSame($failure, $actual);
                    $failures[] = $actual;
                    self::assertFalse($state->browsers->failed, 'A later source prerequisite cannot fail the independent original prefix');
                }
                if ($clients[0]->prepared !== []) {
                    self::assertContains('child', $journal, 'A descendant prerequisite behind a later FIFO head must finish before delivery');
                }
            }
            self::assertTrue($state->browsers->complete, 'A continuing later producer must not starve the original finite prefix');
            self::assertSame($failLater ? [$failure] : [], $failures);
            self::assertFalse($state->browsers->failed);
            self::assertNotEmpty($state->effects, 'Fairness must be observed before the later producer stops');
            if ($cancellations) {
                self::assertNotEmpty($state->commandCancellations, 'Later cancellation debt is still arriving at original settlement');
            }
            self::assertNull($raw->get(), 'The actual original raw must die without an explicit GC pass');
            self::assertSame(0, $memory->inspect()['usedBytes'], 'The real manager afterDispatch settles the original raw receipt');
            self::assertSame('parent', $journal[0]);
            self::assertLessThan(array_search('child', $journal, true), array_search('later-0', $journal, true),
                'A required child never overtakes the source operation already queued ahead of it');
            foreach ($this->connections as [$client, $peer]) {
                self::assertCount(1, $client->prepared);
                self::assertSame('raw_probe', json_decode($client->prepared[0]->json, true)['type']);
                $client->write();
                self::assertStringContainsString($client->prepared[0]->json, new PlainSocketTransport($peer)->read(4096));
                self::assertSame('', new PlainSocketTransport($peer)->read(4096), 'The physical journal has no duplicate delivery');
            }
        } finally {
            $native->close();
            new ReflectionMethod(DaemonManager::class, 'discardSignalDispatch')->invoke($this->manager);
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->manager);
            $loop->close();
        }
    }

    public function testRealMasterAccountingReleasesTheCompletedRawWhileAnotherRawIsStillActive(): void
    {
        for ($index = 0; $index < 130; $index++) {
            $this->connect(null, 'g');
        }
        $memory = new UploadMemoryMaster('master-portions');
        $memory->setTestLimit(2);
        new ReflectionProperty(DaemonManager::class, 'uploadMemory')->setValue($this->manager, $memory);
        $references = [];
        for ($index = 0; $index < 2; $index++) {
            $memory->enqueueTest('local', 'probe', null, 1, static function ($delivery, SignalDTO $signal) use (&$references): void {
                $references[] = WeakReference::create($signal->data);
                // Real retained physical fan-out owns the raw payload, rather than a missing-address roster search.
                Hilos::$sr->queueSignal(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
                    new SignalName('raw_probe'), new WebSocketSignalData($signal->data));
            });
        }
        self::assertSame(2, $memory->inspect()['usedBytes']);
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        $dispatch->invoke($this->manager);
        self::assertNotNull($references[0]->get());
        self::assertNotNull($references[1]->get());
        self::assertSame(2, $memory->inspect()['usedBytes']);
        for ($portion = 0; $portion < 16 && $references[0]->get() !== null; $portion++) {
            $dispatch->invoke($this->manager);
        }
        self::assertNull($references[0]->get());
        self::assertNotNull($references[1]->get());
        self::assertSame(1, $memory->inspect()['usedBytes'], 'The actual manager finally-accounting sees settlement before the next raw finishes');
        for ($portion = 0; $portion < 16; $portion++) {
            $dispatch->invoke($this->manager);
        }
        self::assertNull($references[1]->get());
        self::assertSame(0, $memory->inspect()['usedBytes']);
    }

    /** @param string $ending How an ordinary page admission ends before its deferred effect runs */
    #[TestWith(['refusal'])]
    #[TestWith(['unsubscribe'])]
    #[TestWith(['replacement'])]
    public function testEndingAPageAdmissionCancelsItsDeferredGroupEffect(string $ending): void
    {
        $router = new SignalRouter();
        $key = 'tab';
        $page = 'ordinary';
        $firstId = 'opening-1';
        $nextId = $ending === 'refusal' ? $firstId : 'opening-2';
        $router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO($key, $page, deliveryId: $firstId));
        $effects = [];
        $answer = static function (string $openingId, string $label) use ($router, $key, $page, &$effects): TranslationDelivery {
            $effect = $router->guardPageScopedGroupEffect($key, $page, $openingId, static function () use (&$effects, $label): void {
                $effects[] = $label;
            });
            self::assertNotNull($effect);
            return new TranslationDelivery(1, static fn (bool $wake): ConnectionOrderResult => ConnectionOrderResult::Applied,
                null, null, $effect);
        };
        $before = $answer($firstId, 'before release');

        if ($ending === 'refusal') {
            $router->leavePageScopedLocalGroup($key, $page, $firstId);
            self::assertSame($firstId, $router->pageSubscription($key)->openingToken());
        } else {
            if ($ending === 'unsubscribe') {
                $router->unsubscribeFromPage($page, new WebSocketPageUnsubscribeSignalDTO($key, $page));
                self::assertNull($router->pageSubscription($key));
                $before->admitProfile();
                self::assertSame([], $effects);
            }
            $router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO($key, $page, deliveryId: $nextId));
        }

        $after = $answer($nextId, 'current');
        if ($nextId !== $firstId) {
            $router->leavePageScopedLocalGroup($key, $page, $firstId);
        }
        $before->admitProfile();
        self::assertSame([], $effects);
        $after->admitProfile();
        $after->admitProfile();
        self::assertSame(['current'], $effects);
    }

    /** @param bool $replace Whether the person leaves the profile before the connection copy catches up */
    #[TestWith([false], 'current opening')]
    #[TestWith([true], 'replaced while waiting')]
    public function testPageScopedSecondFactorReceivesLiveUpdatesAfterCopyConfirmation(bool $replace): void
    {
        $this->withPageScopedProfileRuntime(function () use ($replace): void {
            $app = new ReflectionProperty(Hilos::class, 'appClass');
            $previous = Hilos::appClass();
            try {
                $app->setValue(null, PageTranslationTestHilos::class);
                [$client, $browser] = $this->connectProfileBrowser(42, 'other_family');
                $key = $client->acceptKey;
                Hilos::$rt = new class extends RtContext {
                    /** Mount session-stage rows so the profile and language refer to the same person. */
                    public function configure(): void
                    {
                        $this->_stateCollections['tabs'] = SessionViewStates::init();
                        $this->setRepresent('tabs', SessionViewConnections::class);
                    }
                };
                Hilos::$rt->configure();
                $row = SessionViewConnection::create($key, 42, sessionId: 101);
                $row->applyDiff(['translationRevision' => 2, 'translationGeneration' => $row->membershipGeneration]);
                Hilos::$rt->sessionConnectionsSource()->add($row);
                $page = HilosPageConstants::HILOS_PROFILE_SECURITY;
                $opening = $this->openProfilePage($client, $page);
                $identity = PageHandoffIdentity::current($key);
                self::assertEquals(new PageHandoffIdentity('tabs', 42, 101), $identity);
                $payload = new PagePayload(data: [
                    AbstractHilosProfileSectionPage::SECOND_FACTOR_SECTION => $this->secondFactorSectionPayload(8),
                ]);
                $answer = $this->pageResponseSignal($key, $page, $payload, $opening->deliveryId, $identity, 2);
                $this->manager->rtCopyConfirmation()->awaitPeers(true);
                $this->deliver('worker', $answer);
                $this->completePageDelivery($key, $page, $opening->deliveryId);
                $client->write();
                self::assertTrue($client->hasPendingWrite());
                self::assertSame('', $this->readBrowserBytes($browser));
                self::assertSame([], $this->secondFactorDestinations(42));
                if ($replace) {
                    $this->openProfilePage($client, 'other');
                }

                $this->manager->rtCopyConfirmation()->announce(['tabs'], [], null);
                $this->manager->noteSignalWorkerFact(null);
                $this->drainMasterSignals();
                $client->write();
                $bytes = $this->readBrowserBytes($browser);
                if ($replace) {
                    self::assertSame('', $bytes);
                    self::assertSame([], $this->secondFactorDestinations(42));
                    self::assertFalse($client->hasPendingWrite());
                    return;
                }
                self::assertStringContainsString('"translationOpening":1', $bytes);
                self::assertStringContainsString('"translationRevision":2', $bytes);
                self::assertStringContainsString('"backupCodesLeft":8', $bytes);
                $this->dispatchSignalEnvelope($this->secondFactorStateSignal(42, 7));
                $client->write();
                $update = $this->readBrowserBytes($browser);
                self::assertSame(1, substr_count($update, HilosSignalConstants::HILOS_SECOND_FACTOR_STATE));
                self::assertStringContainsString('"backupCodesLeft":7', $update);
                self::assertNotNull($this->secondFactorGroupSubscription(42, $key));
                $this->openProfilePage($client, 'other');
                self::assertSame([], $this->secondFactorDestinations(42));
            } finally {
                $app->setValue(null, $previous);
            }
        });
    }

    public function testPageScopedSecondFactorBindsTwoConnectionsAndReleasesOnlyOnReplacementOrUnsubscribe(): void
    {
        $this->withPageScopedProfileRuntime(function (RosterRtContext $runtime): void {
            $userId = 42;
            $otherGroup = 'other_family';
            $securityPage = HilosPageConstants::HILOS_PROFILE_SECURITY;
            $this->manager->rtCopyConfirmation()->awaitPeers(true);
            $this->manager->rtCopyConfirmation()->announce([$runtime::connections], [], null);

            [$first, $firstBrowser] = $this->connectProfileBrowser($userId, $otherGroup);
            [$second, $secondBrowser] = $this->connectProfileBrowser($userId, $otherGroup);

            $firstSubscribe = $this->openProfilePage($first, $securityPage, ['userId' => 999]);
            $secondSubscribe = $this->openProfilePage($second, $securityPage, ['userId' => 999]);

            // A partial page_response without secondFactor and a full response missing DELIVERY_ID
            // must neither activate membership nor substitute the socket's current token.
            $this->deliver('worker', $this->pageResponseSignal(
                $first->acceptKey,
                $securityPage,
                new PagePayload(data: ['userId' => 888, 'partial' => true]),
                $firstSubscribe->deliveryId,
            ));
            self::assertSame([], $this->secondFactorDestinations($userId));

            $fullPayload = new PagePayload(data: [
                'userId' => 888,
                AbstractHilosProfileSectionPage::SECOND_FACTOR_SECTION => $this->secondFactorSectionPayload(backupCodesLeft: 8),
            ]);
            $this->deliverFromWorkerIngress($this->pageResponseSignal($first->acceptKey, $securityPage, $fullPayload, null));
            self::assertSame([], $this->secondFactorDestinations($userId));
            $first->write();
            $this->readBrowserBytes($firstBrowser);

            $this->deliver('worker', $this->pageResponseSignal($first->acceptKey, $securityPage, $fullPayload, $firstSubscribe->deliveryId));
            $this->completePageDelivery($first->acceptKey, $securityPage, $firstSubscribe->deliveryId);
            $this->deliver('worker', $this->pageResponseSignal($second->acceptKey, $securityPage, $fullPayload, $secondSubscribe->deliveryId));
            $this->completePageDelivery($second->acceptKey, $securityPage, $secondSubscribe->deliveryId);

            $first->write();
            $second->write();
            self::assertStringContainsString(SignalTypeConstants::PAGE_RESPONSE, $this->readBrowserBytes($firstBrowser));
            self::assertStringContainsString(SignalTypeConstants::PAGE_RESPONSE, $this->readBrowserBytes($secondBrowser));

            self::assertSame([], $this->secondFactorDestinations(888));
            self::assertSame([], $this->secondFactorDestinations(999));
            $firstSubscription = $this->secondFactorGroupSubscription($userId, $first->acceptKey);
            $secondSubscription = $this->secondFactorGroupSubscription($userId, $second->acceptKey);
            self::assertNotNull($firstSubscription);
            self::assertNotNull($secondSubscription);

            // A tokenless worker refusal on a profile page must not adopt the socket's
            // current opening token or release live membership.
            $this->deliverFromWorkerIngress($this->pageSubscriptionErrorSignal($first->acceptKey, $securityPage, null));
            self::assertSame($firstSubscription, $this->secondFactorGroupSubscription($userId, $first->acceptKey));
            $first->write();
            $this->readBrowserBytes($firstBrowser);

            // A duplicate full answer in the same opening keeps the live membership instance intact.
            $this->deliver('worker', $this->pageResponseSignal($first->acceptKey, $securityPage, $fullPayload, $firstSubscribe->deliveryId));
            self::assertSame($firstSubscription, $this->secondFactorGroupSubscription($userId, $first->acceptKey));
            $first->write();
            self::assertStringContainsString(SignalTypeConstants::PAGE_RESPONSE, $this->readBrowserBytes($firstBrowser));

            $this->dispatchSignalEnvelope($this->secondFactorStateSignal($userId, backupCodesLeft: 7));
            $first->write();
            $second->write();
            $firstBytes = $this->readBrowserBytes($firstBrowser);
            $secondBytes = $this->readBrowserBytes($secondBrowser);
            self::assertStringContainsString(HilosSignalConstants::HILOS_SECOND_FACTOR_STATE, $firstBytes);
            self::assertStringContainsString('"backupCodesLeft":7', $firstBytes);
            self::assertStringContainsString(HilosSignalConstants::HILOS_SECOND_FACTOR_STATE, $secondBytes);
            self::assertStringContainsString('"backupCodesLeft":7', $secondBytes);

            // Replacing the page on the first connection releases only its second-factor group;
            // a non-profile page carrying a secondFactor key must not re-bind it.
            $replaceSubscribe = $this->openProfilePage($first, 'other');
            $this->deliver('worker', $this->pageResponseSignal($first->acceptKey, 'other', $fullPayload, $replaceSubscribe->deliveryId));
            $this->completePageDelivery($first->acceptKey, 'other', $replaceSubscribe->deliveryId);
            $first->write();
            self::assertStringContainsString(SignalTypeConstants::PAGE_RESPONSE, $this->readBrowserBytes($firstBrowser));

            self::assertNull($this->secondFactorGroupSubscription($userId, $first->acceptKey));
            self::assertSame($secondSubscription, $this->secondFactorGroupSubscription($userId, $second->acceptKey));

            $this->dispatchSignalEnvelope($this->secondFactorStateSignal($userId, backupCodesLeft: 6));
            $first->write();
            $second->write();
            self::assertSame('', $this->readBrowserBytes($firstBrowser));
            self::assertStringContainsString('"backupCodesLeft":6', $this->readBrowserBytes($secondBrowser));

            $this->dispatchSignalEnvelope($this->otherGroupSignal($otherGroup, 'still-live-after-replace'));
            $first->write();
            $second->write();
            self::assertStringContainsString('still-live-after-replace', $this->readBrowserBytes($firstBrowser));
            self::assertStringContainsString('still-live-after-replace', $this->readBrowserBytes($secondBrowser));

            // Explicit page_unsubscribe on the second connection removes only its second-factor group.
            $second->acceptJson(json_encode([
                'type' => SignalTypeConstants::PAGE_UNSUBSCRIBE,
                'page' => $securityPage,
            ], JSON_THROW_ON_ERROR));
            $this->drainMasterSignals();

            self::assertSame([], $this->secondFactorDestinations($userId));
            $this->dispatchSignalEnvelope($this->secondFactorStateSignal($userId, backupCodesLeft: 5));
            $first->write();
            $second->write();
            self::assertSame('', $this->readBrowserBytes($firstBrowser));
            self::assertSame('', $this->readBrowserBytes($secondBrowser));

            $this->dispatchSignalEnvelope($this->otherGroupSignal($otherGroup, 'still-live-after-unsubscribe'));
            $first->write();
            $second->write();
            self::assertStringContainsString('still-live-after-unsubscribe', $this->readBrowserBytes($firstBrowser));
            self::assertStringContainsString('still-live-after-unsubscribe', $this->readBrowserBytes($secondBrowser));

            // Another profile section carries its exact opening deliveryId and identity,
            // refuses tokenless worker ingress without adopting the master's current token, and
            // explicit unsubscribe releases only its page-scoped group.
            $indexedPage = HilosPageConstants::HILOS_PROFILE;
            $indexedSubscribe = $this->openProfilePage($second, $indexedPage);
            self::assertSame($indexedSubscribe->deliveryId, Hilos::$sr->pageSubscription($second->acceptKey)?->deliveryId);
            $this->deliverFromWorkerIngress($this->pageResponseSignal($second->acceptKey, $indexedPage, $fullPayload, null));
            self::assertSame([], $this->secondFactorDestinations($userId));
            $second->write();
            $this->readBrowserBytes($secondBrowser);

            $identity = PageHandoffIdentity::current($second->acceptKey);
            self::assertNotNull($identity);
            $this->deliver('worker', $this->pageResponseSignal(
                $second->acceptKey,
                $indexedPage,
                $fullPayload,
                $indexedSubscribe->deliveryId,
                $identity,
            ));
            $this->completePageDelivery($second->acceptKey, $indexedPage, $indexedSubscribe->deliveryId);
            $second->write();
            self::assertStringContainsString(SignalTypeConstants::PAGE_RESPONSE, $this->readBrowserBytes($secondBrowser));
            $indexedSubscription = $this->secondFactorGroupSubscription($userId, $second->acceptKey);
            self::assertNotNull($indexedSubscription);

            $this->deliverFromWorkerIngress($this->pageSubscriptionErrorSignal($second->acceptKey, $indexedPage, null));
            self::assertSame($indexedSubscription, $this->secondFactorGroupSubscription($userId, $second->acceptKey));
            $second->write();
            $this->readBrowserBytes($secondBrowser);

            $second->acceptJson(json_encode([
                'type' => SignalTypeConstants::PAGE_UNSUBSCRIBE,
                'page' => $indexedPage,
            ], JSON_THROW_ON_ERROR));
            $this->drainMasterSignals();
            self::assertSame([], $this->secondFactorDestinations($userId));

            // Connection close releases both the active page-scoped second-factor group and other families.
            $reopenForClose = $this->openProfilePage($second, $securityPage);
            $this->deliver('worker', $this->pageResponseSignal(
                $second->acceptKey,
                $securityPage,
                $fullPayload,
                $reopenForClose->deliveryId,
            ));
            $this->completePageDelivery($second->acceptKey, $securityPage, $reopenForClose->deliveryId);
            $second->write();
            self::assertStringContainsString(SignalTypeConstants::PAGE_RESPONSE, $this->readBrowserBytes($secondBrowser));
            self::assertNotNull($this->secondFactorGroupSubscription($userId, $second->acceptKey));

            $second->close();
            $this->server->removeClient($second);
            $this->dispatchSignalEnvelope(new SignalDTO(
                new SignalSource(SignalSource::WEBSOCKET),
                new SignalType(SignalTypeConstants::CONNECTION_CLOSE),
                new SignalName(SignalTypeConstants::CONNECTION_CLOSE),
                new WebSocketCloseSignalDTO($second->acceptKey),
            ));
            self::assertSame([], $this->secondFactorDestinations($userId));
            $otherDestinations = Hilos::$sr->localClientDestinations($this->otherGroupSignal($otherGroup, 'still-live-after-close'));
            self::assertCount(1, $otherDestinations);
            self::assertInstanceOf(WebSocketDestination::class, $otherDestinations[0]);
            self::assertSame($first->acceptKey, $otherDestinations[0]->acceptKey);
            $this->dispatchSignalEnvelope($this->otherGroupSignal($otherGroup, 'still-live-after-close'));
            $first->write();
            self::assertStringContainsString('still-live-after-close', $this->readBrowserBytes($firstBrowser));
            self::assertSame('', $this->readBrowserBytes($secondBrowser));
        });
    }

    public function testPageScopedSecondFactorDropsStaleFramesAcrossQuickReopenAndKeepsOpeningOnParamUpdate(): void
    {
        $this->withPageScopedProfileRuntime(function (RosterRtContext $runtime): void {
            $userId = 42;
            $securityPage = HilosPageConstants::HILOS_PROFILE_SECURITY;
            $this->manager->rtCopyConfirmation()->awaitPeers(true);
            $this->manager->rtCopyConfirmation()->announce([$runtime::connections], [], null);

            [$client, $clientBrowser] = $this->connectProfileBrowser($userId, 'other_family');
            [$sibling, $siblingBrowser] = $this->connectProfileBrowser($userId, 'other_family');

            $openingA = $this->openProfilePage($client, $securityPage, ['tab' => 'a']);
            $siblingOpening = $this->openProfilePage($sibling, $securityPage);
            $fullPayload = new PagePayload(data: [
                AbstractHilosProfileSectionPage::SECOND_FACTOR_SECTION => $this->secondFactorSectionPayload(backupCodesLeft: 9),
            ]);

            $this->deliver('worker', $this->pageResponseSignal($client->acceptKey, $securityPage, $fullPayload, $openingA->deliveryId));
            $this->completePageDelivery($client->acceptKey, $securityPage, $openingA->deliveryId);
            $this->deliver('worker', $this->pageResponseSignal($sibling->acceptKey, $securityPage, $fullPayload, $siblingOpening->deliveryId));
            $this->completePageDelivery($sibling->acceptKey, $securityPage, $siblingOpening->deliveryId);
            $client->write();
            $sibling->write();
            self::assertStringContainsString(SignalTypeConstants::PAGE_RESPONSE, $this->readBrowserBytes($clientBrowser));
            self::assertStringContainsString(SignalTypeConstants::PAGE_RESPONSE, $this->readBrowserBytes($siblingBrowser));

            $openingASubscription = $this->secondFactorGroupSubscription($userId, $client->acceptKey);
            $siblingSubscription = $this->secondFactorGroupSubscription($userId, $sibling->acceptKey);
            self::assertNotNull($openingASubscription);
            self::assertNotNull($siblingSubscription);

            // An ordinary parameter update preserves the same opening token and live group membership.
            $client->acceptJson(json_encode([
                'type' => SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION,
                'page' => $securityPage,
                'params' => ['tab' => 'b'],
            ], JSON_THROW_ON_ERROR));
            $updateSignal = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($updateSignal);
            $this->applyPageSubscriptionUpdate($updateSignal);

            self::assertSame($openingA->deliveryId, Hilos::$sr->pageSubscription($client->acceptKey)?->openingToken());
            self::assertSame(['tab' => 'b'], Hilos::$sr->pageSubscription($client->acceptKey)?->params);
            self::assertSame($openingASubscription, $this->secondFactorGroupSubscription($userId, $client->acceptKey));

            $this->dispatchSignalEnvelope($this->secondFactorStateSignal($userId, backupCodesLeft: 8));
            $client->write();
            $sibling->write();
            self::assertStringContainsString('"backupCodesLeft":8', $this->readBrowserBytes($clientBrowser));
            self::assertStringContainsString('"backupCodesLeft":8', $this->readBrowserBytes($siblingBrowser));

            // Queue one group update on the socket before its first byte and capture a second
            // mid-dispatch during the physical lookup, then leave and quickly reopen the same section.
            $preparedBeforeStale = count($client->prepared);
            $this->dispatchSignalEnvelope($this->secondFactorStateSignal($userId, backupCodesLeft: 7));
            self::assertCount($preparedBeforeStale + 1, $client->prepared);
            self::assertStringContainsString('"backupCodesLeft":7', $client->prepared[$preparedBeforeStale]->json);
            $sibling->write();
            self::assertStringContainsString('"backupCodesLeft":7', $this->readBrowserBytes($siblingBrowser));

            $staleInFlight = $this->createDispatch($this->secondFactorStateSignal($userId, backupCodesLeft: 6));
            while ($staleInFlight->physical === null) {
                self::assertTrue($staleInFlight->hasWork());
                $this->advanceDispatch($staleInFlight, 1);
            }
            $client->acceptJson(json_encode([
                'type' => SignalTypeConstants::PAGE_UNSUBSCRIBE,
                'page' => $securityPage,
            ], JSON_THROW_ON_ERROR));
            $this->drainMasterSignals();

            $openingB = $this->openProfilePage($client, $securityPage);
            self::assertNotSame($openingA->deliveryId, $openingB->deliveryId);
            $this->deliver('worker', $this->pageResponseSignal($client->acceptKey, $securityPage, $fullPayload, $openingB->deliveryId));
            $this->completePageDelivery($client->acceptKey, $securityPage, $openingB->deliveryId);

            $openingBSubscription = $this->secondFactorGroupSubscription($userId, $client->acceptKey);
            self::assertNotNull($openingBSubscription);
            self::assertNotSame($openingASubscription, $openingBSubscription);

            while ($staleInFlight->hasWork()) {
                $this->advanceDispatch($staleInFlight, 64);
            }
            $client->write();
            $sibling->write();
            $reopenBytes = $this->readBrowserBytes($clientBrowser);
            self::assertStringContainsString(SignalTypeConstants::PAGE_RESPONSE, $reopenBytes);
            self::assertStringNotContainsString('"backupCodesLeft":7', $reopenBytes);
            self::assertStringNotContainsString('"backupCodesLeft":6', $reopenBytes);
            self::assertStringContainsString('"backupCodesLeft":6', $this->readBrowserBytes($siblingBrowser));

            // A late refusal, master start refusal, or direct leave for the superseded opening cannot
            // adopt opening B's token, reach the socket, or disturb opening B or the sibling tab.
            $this->deliver('worker', $this->pageSubscriptionErrorSignal($client->acceptKey, $securityPage, $openingA->deliveryId));
            new ReflectionMethod(DaemonManager::class, 'answerStartRefusedSubscription')->invoke(
                $this->manager,
                new SignalDTO(
                    new SignalSource(SignalSource::WEBSOCKET),
                    new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                    new SignalName($securityPage),
                    $openingA,
                ),
            );
            $this->drainMasterSignals();
            $client->write();
            self::assertSame('', $this->readBrowserBytes($clientBrowser));
            Hilos::$sr->leavePageScopedLocalGroup($client->acceptKey, $securityPage, $openingA->deliveryId);
            self::assertSame($openingBSubscription, $this->secondFactorGroupSubscription($userId, $client->acceptKey));
            self::assertSame($siblingSubscription, $this->secondFactorGroupSubscription($userId, $sibling->acceptKey));

            $this->dispatchSignalEnvelope($this->secondFactorStateSignal($userId, backupCodesLeft: 4));
            $client->write();
            $sibling->write();
            self::assertStringContainsString('"backupCodesLeft":4', $this->readBrowserBytes($clientBrowser));
            self::assertStringContainsString('"backupCodesLeft":4', $this->readBrowserBytes($siblingBrowser));
        });
    }

    public function testPageScopedSecondFactorRejectsUnconfirmedOrEndedResponsesRestoresAfterRefusalAndEnforcesGenerationCutoff(): void
    {
        $this->withPageScopedProfileRuntime(function (RosterRtContext $runtime, DeliveryTestProfileBrowser $browser): void {
            $userId = 42;
            $nextUserId = 99;
            $securityPage = HilosPageConstants::HILOS_PROFILE_SECURITY;
            $fullPayload = new PagePayload(data: [
                AbstractHilosProfileSectionPage::SECOND_FACTOR_SECTION => $this->secondFactorSectionPayload(backupCodesLeft: 9),
            ]);
            $confirmation = $this->manager->rtCopyConfirmation();
            $confirmation->awaitPeers(true);

            [$client, $clientBrowser] = $this->connectProfileBrowser($userId, 'other_family');
            $opening = $this->openProfilePage($client, $securityPage);

            // Unconfirmed RT copy, pending browser identity, stale row, mismatched handoff identity,
            // and subscription errors must not create group membership.
            $this->deliver('worker', $this->pageResponseSignal($client->acceptKey, $securityPage, $fullPayload, $opening->deliveryId));
            self::assertSame([], $this->secondFactorDestinations($userId));

            $confirmation->announce([$runtime::connections], [], null);
            $browser->pending[$client->acceptKey] = true;
            $this->deliver('worker', $this->pageResponseSignal($client->acceptKey, $securityPage, $fullPayload, $opening->deliveryId));
            self::assertSame([], $this->secondFactorDestinations($userId));
            unset($browser->pending[$client->acceptKey]);

            RtStaleness::mark($runtime::connections, [$client->acceptKey], 1.0);
            $this->deliver('worker', $this->pageResponseSignal($client->acceptKey, $securityPage, $fullPayload, $opening->deliveryId));
            self::assertSame([], $this->secondFactorDestinations($userId));
            RtStaleness::clear($runtime::connections, [$client->acceptKey]);

            $wrongIdentity = new PageHandoffIdentity($runtime::connections, $nextUserId, null);
            $this->deliver('worker', $this->pageResponseSignal(
                $client->acceptKey,
                $securityPage,
                $fullPayload,
                $opening->deliveryId,
                $wrongIdentity,
            ));
            self::assertSame([], $this->secondFactorDestinations($userId));

            $this->deliver('worker', $this->pageSubscriptionErrorSignal($client->acceptKey, $securityPage, $opening->deliveryId));
            self::assertSame([], $this->secondFactorDestinations($userId));

            // An anonymous connection row in confirmed RT must not bind a second-factor group.
            [$guestClient, $guestBrowser] = $this->connectProfileBrowser(null, 'other_family');
            $guestOpening = $this->openProfilePage($guestClient, $securityPage);
            $this->deliver('worker', $this->pageResponseSignal(
                $guestClient->acceptKey,
                $securityPage,
                $fullPayload,
                $guestOpening->deliveryId,
            ));
            $this->completePageDelivery($guestClient->acceptKey, $securityPage, $guestOpening->deliveryId);
            $guestClient->write();
            self::assertStringContainsString(SignalTypeConstants::PAGE_RESPONSE, $this->readBrowserBytes($guestBrowser));
            self::assertNull(Hilos::$sr->groupSubscriptionName($guestClient->acceptKey, SecondFactorGroup::NAME));
            self::assertSame([], $this->secondFactorDestinations($userId));

            // A socket whose admission already returns Ended must not bind membership.
            [$expiredClient, $expiredBrowser] = $this->connectProfileBrowser($userId, 'other_family');
            $expiredOpening = $this->openProfilePage($expiredClient, $securityPage);
            $expiredClient->expirePageDelivery($securityPage, $expiredOpening->deliveryId, null);
            $this->deliver('worker', $this->pageResponseSignal(
                $expiredClient->acceptKey,
                $securityPage,
                $fullPayload,
                $expiredOpening->deliveryId,
            ));
            self::assertSame([], $this->secondFactorDestinations($userId));
            $expiredClient->write();
            self::assertSame('', $this->readBrowserBytes($expiredBrowser));

            // Confirmed RT and an admitted full response establish membership and deliver updates.
            $this->deliver('worker', $this->pageResponseSignal($client->acceptKey, $securityPage, $fullPayload, $opening->deliveryId));
            $this->completePageDelivery($client->acceptKey, $securityPage, $opening->deliveryId);
            $client->write();
            self::assertStringContainsString(SignalTypeConstants::PAGE_RESPONSE, $this->readBrowserBytes($clientBrowser));

            $this->dispatchSignalEnvelope($this->secondFactorStateSignal($userId, backupCodesLeft: 8));
            $client->write();
            self::assertStringContainsString('"backupCodesLeft":8', $this->readBrowserBytes($clientBrowser));

            // A confirmed refusal for the exact opening drops a queued update before its first byte;
            // a repeated refusal is idempotent and suppresses new updates until recovery.
            $preparedBeforeRefusal = count($client->prepared);
            $this->dispatchSignalEnvelope($this->secondFactorStateSignal($userId, backupCodesLeft: 7));
            self::assertCount($preparedBeforeRefusal + 1, $client->prepared);
            self::assertStringContainsString('"backupCodesLeft":7', $client->prepared[$preparedBeforeRefusal]->json);

            $this->deliver('worker', $this->pageSubscriptionErrorSignal($client->acceptKey, $securityPage, $opening->deliveryId));
            self::assertSame([], $this->secondFactorDestinations($userId));
            $client->write();
            $refusalBytes = $this->readBrowserBytes($clientBrowser);
            self::assertStringContainsString(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $refusalBytes);
            self::assertStringNotContainsString('"backupCodesLeft":7', $refusalBytes);

            $this->deliver('worker', $this->pageSubscriptionErrorSignal($client->acceptKey, $securityPage, $opening->deliveryId));
            self::assertSame([], $this->secondFactorDestinations($userId));
            $client->write();
            self::assertStringContainsString(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $this->readBrowserBytes($clientBrowser));

            $this->dispatchSignalEnvelope($this->secondFactorStateSignal($userId, backupCodesLeft: 6));
            $client->write();
            self::assertSame('', $this->readBrowserBytes($clientBrowser));

            // A valid full response on recovery with the same opening token restores updates.
            $this->deliver('worker', $this->pageResponseSignal($client->acceptKey, $securityPage, $fullPayload, $opening->deliveryId));
            $client->write();
            self::assertStringContainsString(SignalTypeConstants::PAGE_RESPONSE, $this->readBrowserBytes($clientBrowser));
            self::assertNotNull($this->secondFactorGroupSubscription($userId, $client->acceptKey));

            $this->dispatchSignalEnvelope($this->secondFactorStateSignal($userId, backupCodesLeft: 5));
            $client->write();
            self::assertStringContainsString('"backupCodesLeft":5', $this->readBrowserBytes($clientBrowser));

            // A confirmed page_moved for the same opening also releases membership, and recovery restores it.
            $this->deliver('worker', new SignalDTO(
                new SignalSource(SignalSource::WORKER),
                new SignalType(SignalTypeConstants::WS_USER),
                new SignalName(SignalConstants::PAGE_MOVED),
                new WebSocketSignalData(
                    new PageMovedSignalData($securityPage, [], 'other', []),
                    targetAcceptKey: $client->acceptKey,
                ),
                [
                    WebSocketPageSubscribeSignalDTO::PAGE => $securityPage,
                    WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $opening->deliveryId,
                ],
            ));
            self::assertSame([], $this->secondFactorDestinations($userId));
            $client->write();
            self::assertStringContainsString(SignalConstants::PAGE_MOVED, $this->readBrowserBytes($clientBrowser));

            $this->deliver('worker', $this->pageResponseSignal($client->acceptKey, $securityPage, $fullPayload, $opening->deliveryId));
            $client->write();
            self::assertStringContainsString(SignalTypeConstants::PAGE_RESPONSE, $this->readBrowserBytes($clientBrowser));
            self::assertNotNull($this->secondFactorGroupSubscription($userId, $client->acceptKey));

            // A master start refusal for the active opening carries its exact delivery token
            // and releases membership until recovery restores it.
            new ReflectionMethod(DaemonManager::class, 'answerStartRefusedSubscription')->invoke(
                $this->manager,
                new SignalDTO(
                    new SignalSource(SignalSource::WEBSOCKET),
                    new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                    new SignalName($securityPage),
                    $opening,
                ),
            );
            $this->drainMasterSignals();
            self::assertSame([], $this->secondFactorDestinations($userId));
            $client->write();
            self::assertStringContainsString(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $this->readBrowserBytes($clientBrowser));

            $this->deliver('worker', $this->pageResponseSignal($client->acceptKey, $securityPage, $fullPayload, $opening->deliveryId));
            $client->write();
            self::assertStringContainsString(SignalTypeConstants::PAGE_RESPONSE, $this->readBrowserBytes($clientBrowser));
            self::assertNotNull($this->secondFactorGroupSubscription($userId, $client->acceptKey));

            // Person change and generation cutoff independently cut off old-generation queued frames
            // and refuse stale generation re-entry while allowing the confirmed next generation.
            $preparedBeforeCutoff = count($client->prepared);
            $this->dispatchSignalEnvelope($this->secondFactorStateSignal($userId, backupCodesLeft: 4));
            self::assertCount($preparedBeforeCutoff + 1, $client->prepared);

            $nextGeneration = StateHilosConnection::INITIAL_MEMBERSHIP_GENERATION + 1;
            $runtime->connectionsSource()->get($client->acceptKey)->applyDiff([
                StateHilosConnection::userId => $nextUserId,
                StateHilosConnection::membershipGeneration => $nextGeneration,
            ]);
            $target = $this->server->clientTarget($client->acceptKey);
            self::assertNotNull($target);
            $this->manager->applyLocalGroupLeaveThrough($target, StateHilosConnection::INITIAL_MEMBERSHIP_GENERATION);

            $client->write();
            self::assertSame('', $this->readBrowserBytes($clientBrowser));
            self::assertSame([], $this->secondFactorDestinations($userId));

            Hilos::$sr->subscribePageScopedLocalGroup(
                $target,
                SecondFactorGroup::forUser($userId),
                StateHilosConnection::INITIAL_MEMBERSHIP_GENERATION,
                $securityPage,
                $opening->deliveryId,
            );
            self::assertSame([], $this->secondFactorDestinations($userId));

            $this->deliver('worker', $this->pageResponseSignal($client->acceptKey, $securityPage, $fullPayload, $opening->deliveryId));
            $client->write();
            self::assertStringContainsString(SignalTypeConstants::PAGE_RESPONSE, $this->readBrowserBytes($clientBrowser));
            self::assertSame([], $this->secondFactorDestinations($userId));
            self::assertNotNull($this->secondFactorGroupSubscription($nextUserId, $client->acceptKey));

            $this->dispatchSignalEnvelope($this->secondFactorStateSignal($nextUserId, backupCodesLeft: 3));
            $this->dispatchSignalEnvelope($this->secondFactorStateSignal($userId, backupCodesLeft: 2));
            $client->write();
            $nextUserBytes = $this->readBrowserBytes($clientBrowser);
            self::assertStringContainsString('"backupCodesLeft":3', $nextUserBytes);
            self::assertStringNotContainsString('"backupCodesLeft":2', $nextUserBytes);
        });
    }

    /** The person's agent answers from another node: its refusal releases the group, its next whole answer binds it again. */
    public function testPageScopedSecondFactorFollowsTheAnswersOfAnAgentOnAnotherNode(): void
    {
        $this->withPageScopedProfileRuntime(function (RosterRtContext $runtime): void {
            $userId = 42;
            $securityPage = HilosPageConstants::HILOS_PROFILE_SECURITY;
            $this->manager->rtCopyConfirmation()->awaitPeers(true);
            $this->manager->rtCopyConfirmation()->announce([$runtime::connections], [], null);
            [$client] = $this->connectProfileBrowser($userId, 'other_family');
            $opening = $this->openProfilePage($client, $securityPage);
            $whole = $this->pageResponseSignal($client->acceptKey, $securityPage, new PagePayload(data: [
                AbstractHilosProfileSectionPage::SECOND_FACTOR_SECTION => $this->secondFactorSectionPayload(backupCodesLeft: 9),
            ]), $opening->deliveryId);

            $this->deliver('peer', $whole);
            self::assertNotNull($this->secondFactorGroupSubscription($userId, $client->acceptKey));

            $this->deliver('peer', $this->pageSubscriptionErrorSignal($client->acceptKey, $securityPage, $opening->deliveryId));
            self::assertNull($this->secondFactorGroupSubscription($userId, $client->acceptKey));

            $this->deliver('peer', $whole);
            self::assertNotNull($this->secondFactorGroupSubscription($userId, $client->acceptKey));
        });
    }

    /** The worker keeps the second-factor group of a section at a shared agent: no answer binds it, no refusal releases it. */
    public function testAProfilePageAtASharedAgentLeavesTheSecondFactorGroupToItsWorker(): void
    {
        $this->withPageScopedProfileRuntime(function (RosterRtContext $runtime): void {
            $userId = 42;
            $sharedPage = HilosPageConstants::HILOS_PROFILE_SIGN_IN;
            $this->manager->rtCopyConfirmation()->awaitPeers(true);
            $this->manager->rtCopyConfirmation()->announce([$runtime::connections], [], null);
            [$client, $clientBrowser] = $this->connectProfileBrowser($userId, 'other_family');

            $opening = $this->openProfilePage($client, $sharedPage);
            $this->deliver('worker', $this->pageResponseSignal(
                $client->acceptKey,
                $sharedPage,
                new PagePayload(data: [
                    AbstractHilosProfileSectionPage::SECOND_FACTOR_SECTION => $this->secondFactorSectionPayload(backupCodesLeft: 9),
                ]),
                $opening->deliveryId,
            ));
            $this->completePageDelivery($client->acceptKey, $sharedPage, $opening->deliveryId);
            $client->write();
            self::assertStringContainsString(SignalTypeConstants::PAGE_RESPONSE, $this->readBrowserBytes($clientBrowser));
            self::assertSame([], $this->secondFactorDestinations($userId));

            $group = SecondFactorGroup::forUser($userId);
            $target = $this->server->clientTarget($client->acceptKey);
            self::assertNotNull($target);
            $this->manager->applyLocalGroupJoin($target, new GroupJoinSignalData(
                $group,
                $client->acceptKey,
                membershipGeneration: StateHilosConnection::INITIAL_MEMBERSHIP_GENERATION,
            ));
            $workerJoin = $this->secondFactorGroupSubscription($userId, $client->acceptKey);
            self::assertNotNull($workerJoin);
            $this->deliver('worker', $this->pageSubscriptionErrorSignal($client->acceptKey, $sharedPage, $opening->deliveryId));
            $client->write();
            self::assertStringContainsString(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $this->readBrowserBytes($clientBrowser));
            self::assertSame($workerJoin, $this->secondFactorGroupSubscription($userId, $client->acceptKey));
        });
    }

    /** @param SignalRouter $router Physical input explicitly assigned to a fresh master */
    private function assignDeliveryReader(SignalRouter $router): DeliveryTestManager
    {
        $manager = new DeliveryTestManager();
        $manager->registerServer(new DeliveryTestWorkerServer());
        $manager->registerServer($this->server);
        Hilos::initSignalRouter($router);
        $manager->getAgentManagerDaemon()->bindSignalDispatcher(SignalDispatcherFixture::owner($manager), $router);
        return $manager;
    }

    /**
     * @param string $acceptKey Pending connection
     * @param string $page Pending page
     * @param string $deliveryId Exact attempt token
     * @param array<string, mixed> $params Original recovery parameters
     */
    private function trackPending(string $acceptKey, string $page, string $deliveryId, array $params): void
    {
        new ReflectionMethod(DaemonManager::class, 'trackPageDelivery')->invoke($this->manager, SignalDispatcherFixture::direct(),
            new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION),
                new SignalName($page), new WebSocketPageUpdateSubscriptionSignalDTO($acceptKey, $page, $params, deliveryId: $deliveryId)),
            new AgentDestination('pending_owner'));
    }

    /**
     * @param SignalDTO $signal Original envelope
     * @return SignalDispatch Actual production phase and physical continuation
     */
    private function createDispatch(SignalDTO $signal): SignalDispatch
    {
        return new ReflectionMethod(DaemonManager::class, 'signalDispatcher')->invoke($this->manager)->createSignalDispatch($signal, false,
            new ReflectionMethod(DaemonManager::class, 'findWorkerServer')->invoke($this->manager),
            $this->server, null, null, null);
    }

    /**
     * @param SignalDispatch $dispatch Actual production lifetime
     * @param int $steps Allowed bounded steps
     */
    private function advanceDispatch(SignalDispatch $dispatch, int $steps): void
    {
        new ReflectionMethod(DaemonManager::class, 'signalDispatcher')->invoke($this->manager)->runSignalPortion($dispatch, $steps);
    }

    private function connect(?string $session, string $group): DeliveryTestClient
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        socket_set_nonblock($pair[0]);
        socket_set_nonblock($pair[1]);
        $client = new DeliveryTestClient($pair[0]);
        new ReflectionProperty(WebSocketClient::class, 'sessionTokenHashValue')->setValue($client, $session);
        $this->connections[] = [$client, $pair[1]];
        $this->server->attach($client);
        Hilos::$sr->subscribeToPage('p', new WebSocketPageSubscribeSignalDTO($client->acceptKey, 'p'));
        Hilos::$sr->subscribeToGroup($group, new WebSocketGroupSubscribeSignalDTO($client->acceptKey, $group), membershipGeneration: 0);

        return $client;
    }

    /**
     * Mounts the page-scoped profile router, RT connection roster, and browser identity context for one test.
     *
     * @param Closure(RosterRtContext, DeliveryTestProfileBrowser): void $scenario Test body using the mounted globals
     */
    private function withPageScopedProfileRuntime(Closure $scenario): void
    {
        $previousRt = Hilos::$rt;
        $previousBrowser = Hilos::$browser;
        $previousRouter = Hilos::$sr;
        $runtime = new RosterRtContext();
        $runtime->configure();
        $browser = new DeliveryTestProfileBrowser();
        $router = new DeliveryTestProfileRouter();
        Hilos::$rt = $runtime;
        Hilos::$browser = $browser;
        Hilos::initSignalRouter($router);
        $router->setSubscriptionCleanup($this->manager->deliveryCleanup());
        $workerServer = new ReflectionMethod(DaemonManager::class, 'findWorkerServer')->invoke($this->manager);
        if ($workerServer instanceof WorkerServer) {
            new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue(
                $workerServer,
                $this->manager->getAgentManagerDaemon(),
            );
        }
        $this->manager->getAgentManagerDaemon()->bindSignalDispatcher(SignalDispatcherFixture::owner($this->manager), $router);

        try {
            $scenario($runtime, $browser);
        } finally {
            RtStaleness::reset();
            Hilos::$rt = $previousRt;
            Hilos::$browser = $previousBrowser;
            Hilos::$sr = $previousRouter;
        }
    }

    /**
     * Attaches a real socket pair, records its RT connection row, and joins one independent group family.
     *
     * @param ?int $userId Authenticated user id stored in the connection roster, or null for a guest
     * @param string $otherGroup Independent group family kept alongside the page-scoped group
     * @return array{DeliveryTestClient, PlainSocketTransport} Client socket and browser-side transport reader
     */
    private function connectProfileBrowser(?int $userId, string $otherGroup): array
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        socket_set_nonblock($pair[0]);
        socket_set_nonblock($pair[1]);
        $client = new DeliveryTestClient($pair[0]);
        $this->connections[] = [$client, $pair[1]];
        $this->server->attach($client);
        Hilos::$rt->connectionsSource()->add(RosterConnection::create($client->acceptKey, $userId));
        Hilos::$sr->subscribeToGroup(
            $otherGroup,
            new WebSocketGroupSubscribeSignalDTO($client->acceptKey, $otherGroup),
            membershipGeneration: StateHilosConnection::INITIAL_MEMBERSHIP_GENERATION,
        );

        return [$client, new PlainSocketTransport($pair[1])];
    }

    /**
     * Drives a browser page_subscribe through the socket parser and master subscription update.
     *
     * @param DeliveryTestClient $client Subscribing socket
     * @param string $page Target page key
     * @param array<string, mixed> $params Optional route parameters
     * @return WebSocketPageSubscribeSignalDTO Parsed subscribe signal carrying its socket-minted delivery id
     */
    private function openProfilePage(
        DeliveryTestClient $client,
        string $page,
        array $params = [],
    ): WebSocketPageSubscribeSignalDTO {
        $frame = ['type' => SignalTypeConstants::PAGE_SUBSCRIBE, 'page' => $page];
        if ($params !== []) {
            $frame['params'] = $params;
        }
        $client->acceptJson(json_encode($frame, JSON_THROW_ON_ERROR));
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $signal->data);
        $this->applyPageSubscriptionUpdate($signal);

        return $signal->data;
    }

    /**
     * Applies one page subscription signal through DaemonManager::updateSubscriptions().
     *
     * @param SignalDTO $signal Queued page_subscribe or page_update_subscription signal
     */
    private function applyPageSubscriptionUpdate(SignalDTO $signal): void
    {
        new ReflectionMethod(DaemonManager::class, 'updateSubscriptions')->invoke(
            $this->manager,
            SignalDispatcherFixture::direct($signal),
            $signal,
        );
    }

    /**
     * Queues and fully drains one signal through the master's dispatch loop.
     *
     * @param SignalDTO $signal Envelope to dispatch
     */
    private function dispatchSignalEnvelope(SignalDTO $signal): void
    {
        Hilos::$sr->queueSignalEnvelope($signal);
        $this->drainMasterSignals();
    }

    /**
     * Runs master dispatch portions until no queued or in-flight signal remains.
     */
    private function drainMasterSignals(): void
    {
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        $hasRunnable = new ReflectionMethod(DaemonManager::class, 'hasRunnableSignalDispatch');
        for ($portion = 0; $portion < 64; $portion++) {
            $dispatch->invoke($this->manager);
            if (!$hasRunnable->invoke($this->manager) && !Hilos::$sr->hasQueuedSignals()) {
                return;
            }
        }
        self::fail('Master signal dispatch did not settle within 64 portions');
    }

    /**
     * Completes a pending page delivery on the exact opening token via worker IPC serialization.
     *
     * @param string $acceptKey Target browser socket
     * @param string $page Completed page key
     * @param string $deliveryId Exact opening token
     */
    private function completePageDelivery(string $acceptKey, string $page, string $deliveryId): void
    {
        $this->deliver('worker', new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::DELIVERY_COMPLETE),
            new WebSocketSignalData(new DeliveryCompleteSignalData($page, $deliveryId), targetAcceptKey: $acceptKey),
        ));
    }

    /**
     * Builds a page_response envelope with explicit opening metadata.
     *
     * @param string $acceptKey Target browser socket
     * @param string $page Page key echoed on the response
     * @param PagePayload $payload Page response payload
     * @param ?string $deliveryId Exact opening token, or null to omit DELIVERY_ID
     * @param ?PageHandoffIdentity $identity Optional handoff identity metadata
     * @param ?int $revision Accepted language decision on the worker
     * @return SignalDTO Page response signal
     */
    private function pageResponseSignal(
        string $acceptKey,
        string $page,
        PagePayload $payload,
        ?string $deliveryId,
        ?PageHandoffIdentity $identity = null,
        ?int $revision = null,
    ): SignalDTO {
        $meta = [WebSocketPageSubscribeSignalDTO::PAGE => $page];
        if ($deliveryId !== null) {
            $meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] = $deliveryId;
        }
        if ($identity !== null) {
            $meta = [...$meta, ...$identity->toMeta()];
        }

        return new SignalDTO(
            new SignalSource(SignalSource::WORKER),
            new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalTypeConstants::PAGE_RESPONSE),
            new WebSocketSignalData(new PageResponseSignalData($page, $payload, translationRevision: $revision), targetAcceptKey: $acceptKey),
            $meta,
        );
    }

    /**
     * Routes a worker IPC signal through SignalRouter::queueWorkerSignal() and drains master dispatch.
     *
     * @param SignalDTO $signal Worker-emitted envelope to roundtrip through WorkerAgentMessageDTO
     */
    private function deliverFromWorkerIngress(SignalDTO $signal): void
    {
        $restored = WorkerDTO::factoryWorkerDTO((new WorkerAgentMessageDTO('owner', $signal))->toJson());
        self::assertInstanceOf(WorkerAgentMessageDTO::class, $restored);
        Hilos::$sr->queueWorkerSignal($restored->signal, null);
        $this->drainMasterSignals();
    }

    /**
     * Builds a subscription_page_error envelope with optional opening token metadata.
     *
     * @param string $acceptKey Target browser socket
     * @param string $page Refused page key
     * @param ?string $deliveryId Exact opening token, or null to omit DELIVERY_ID
     * @return SignalDTO Refusal signal
     */
    private function pageSubscriptionErrorSignal(string $acceptKey, string $page, ?string $deliveryId): SignalDTO
    {
        $meta = [WebSocketPageSubscribeSignalDTO::PAGE => $page];
        if ($deliveryId !== null) {
            $meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] = $deliveryId;
        }

        return new SignalDTO(
            new SignalSource(SignalSource::WORKER),
            new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::SUBSCRIPTION_PAGE_ERROR),
            new WebSocketSignalData(
                PageSubscriptionErrorSignalData::forStatus(
                    $page,
                    HttpConstants::HTTP_FORBIDDEN,
                    PageForbiddenException::ERROR_CODE,
                ),
                targetAcceptKey: $acceptKey,
            ),
            $meta,
        );
    }

    /**
     * Builds a valid second-factor section array for a full profile page_response.
     *
     * @param int $backupCodesLeft Distinguishable backup code count
     * @return array<string, mixed> Wire shape of the secondFactor section
     */
    private function secondFactorSectionPayload(int $backupCodesLeft): array
    {
        return $this->secondFactorStateDto($backupCodesLeft)->toArray();
    }

    /**
     * Builds a WS_GROUP hilos_second_factor_state broadcast for one person.
     *
     * @param int $userId Person whose second-factor group is targeted
     * @param int $backupCodesLeft Distinguishable backup code count
     * @return SignalDTO Group broadcast signal
     */
    private function secondFactorStateSignal(int $userId, int $backupCodesLeft): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType(SignalTypeConstants::WS_GROUP),
            new SignalName(HilosSignalConstants::HILOS_SECOND_FACTOR_STATE),
            new WebSocketSignalData(
                $this->secondFactorStateDto($backupCodesLeft),
                targetGroup: SecondFactorGroup::forUser($userId),
            ),
        );
    }

    /**
     * Builds a SecondFactorStateSignalData fixture with a distinguishable backup code count.
     *
     * @param int $backupCodesLeft Unused backup code count
     * @return SecondFactorStateSignalData Wire DTO
     */
    private function secondFactorStateDto(int $backupCodesLeft): SecondFactorStateSignalData
    {
        return new SecondFactorStateSignalData(
            enabled: true,
            authenticators: [],
            backupCodesLeft: $backupCodesLeft,
            backupCodesTotal: 10,
            required: false,
            resetWait: [
                SecondFactorStateSignalData::days => 7,
                SecondFactorStateSignalData::pendingDays => null,
                SecondFactorStateSignalData::pendingFrom => null,
                SecondFactorStateSignalData::defaultDays => 7,
                SecondFactorStateSignalData::minDays => 1,
                SecondFactorStateSignalData::maxDays => 30,
            ],
            reset: null,
        );
    }

    /**
     * Builds a WS_GROUP signal for an independent non-second-factor group family.
     *
     * @param string $group Independent group name
     * @param string $marker Distinguishable marker text
     * @return SignalDTO Group signal
     */
    private function otherGroupSignal(string $group, string $marker): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType(SignalTypeConstants::WS_GROUP),
            new SignalName('other_group_update'),
            new WebSocketSignalData(new SignalData(['marker' => $marker]), targetGroup: $group),
        );
    }

    /**
     * Resolves live local WebSocket destinations for one person's second-factor group.
     *
     * @param int $userId Person whose group is inspected
     * @return list<WebSocketDestination> Current live destinations
     */
    private function secondFactorDestinations(int $userId): array
    {
        $destinations = Hilos::$sr->localClientDestinations($this->secondFactorStateSignal($userId, backupCodesLeft: 0));
        $result = [];
        foreach ($destinations as $destination) {
            if ($destination instanceof WebSocketDestination) {
                $result[] = $destination;
            }
        }

        return $result;
    }

    /**
     * Returns the live GroupSubscription object bound for one connection on a person's second-factor group.
     *
     * @param int $userId Person whose group is inspected
     * @param string $acceptKey Target socket accept key
     * @return ?GroupSubscription Live subscription object, or null when absent
     */
    private function secondFactorGroupSubscription(int $userId, string $acceptKey): ?GroupSubscription
    {
        foreach ($this->secondFactorDestinations($userId) as $destination) {
            if ($destination->acceptKey === $acceptKey && $destination->subscription instanceof GroupSubscription) {
                return $destination->subscription;
            }
        }

        return null;
    }

    /**
     * Reads every byte currently available on the browser end of a socket pair.
     *
     * @param PlainSocketTransport $browser Browser-side transport reader
     * @return string Concatenated raw WebSocket frame bytes
     */
    private function readBrowserBytes(PlainSocketTransport $browser): string
    {
        $bytes = '';
        while (($chunk = $browser->read(65536)) !== false && $chunk !== '') {
            $bytes .= $chunk;
        }

        return $bytes;
    }
}

final class DeliveryTestPayload extends SignalData
{
    public int $encodes = 0;

    public function toArray(): array
    {
        $this->encodes++;

        return ['value' => 42];
    }
}

final class DeliveryTestServer extends WebSocketServer
{
    public int $rosterCaptures = 0;

    public function __construct()
    {
        parent::__construct('127.0.0.1', 0);
    }

    public function attach(WebSocketClient $client): void
    {
        $this->addClient($client);
    }

    /** @return Generator<int, ?WebSocketClientInterface> Original roster, counting eager captures */
    public function clientCandidates(): Generator
    {
        $this->rosterCaptures++;
        return parent::clientCandidates();
    }

    protected function onStart(): void
    {
    }

    protected function onCreateClient($socket): WebSocketClientInterface
    {
        return new DeliveryTestClient($socket);
    }
}

final class DeliveryTestWorkerServer extends WorkerServer
{
    public function __construct()
    {
    }

    protected function onStart(): void
    {
    }
}

final class DeliveryTestManager extends DaemonManager
{
    public int $encodes = 0;

    /** @var ?Closure(): void One reentrant continuation at the existing encoder hook */
    public ?Closure $onEncode = null;

    /**
     * @param SignalDTO $signal Original envelope
     * @return ?string Encoded frame after the optional one-shot continuation
     */
    protected function encodeSignalFrame(SignalDTO $signal): ?string
    {
        $this->encodes++;
        $onEncode = $this->onEncode;
        $this->onEncode = null;
        $onEncode?->__invoke();

        return parent::encodeSignalFrame($signal);
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new DeliveryTestAgentManager();
    }
}

final class DeliveryTestAgentManager extends AgentManagerDaemon
{
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        throw new AgentDaemonCreationFailedException('no agents in transport tests');
    }
}

final class DeliveryTestProfileSecurityPage extends AbstractHilosProfileSectionPage
{
}

/** A profile section its project left at a shared agent. */
final class DeliveryTestSharedProfilePage extends AbstractHilosProfileSectionPage
{
    public const array SUBSCRIPTION_AGENT_INDEX = [];
}

final class DeliveryTestIdentityProfilePage extends AbstractHilosProfileSectionPage
{
}

final class DeliveryTestOtherPage extends AbstractPage
{
}

final class DeliveryTestProfileHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_PROFILE_SECURITY => DeliveryTestProfileSecurityPage::class,
        HilosPageConstants::HILOS_PROFILE => DeliveryTestIdentityProfilePage::class,
        HilosPageConstants::HILOS_PROFILE_SIGN_IN => DeliveryTestSharedProfilePage::class,
        'other' => DeliveryTestOtherPage::class,
    ];

    protected static function createDb(): HilosDbContext
    {
        return new PerInstanceTestDbContext();
    }
}

final class DeliveryTestProfileRouter extends SignalRouter
{
    protected function hilosClass(): string
    {
        return DeliveryTestProfileHilos::class;
    }
}

final class DeliveryTestProfileBrowser extends BrowserContext
{
    /** @var array<string, true> Connections temporarily reporting pending browser identity */
    public array $pending = [];

    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        if (isset($this->pending[$acceptKey])) {
            return ConnectionIdentity::pending();
        }
        $connection = Hilos::$rt?->connectionsRegistry()[$acceptKey] ?? null;

        return $connection === null ? ConnectionIdentity::pending() : ConnectionIdentity::resolved($connection->userId);
    }
}
