<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Tests\Unit\Cluster\Placement\PlacementTopicsFixture;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use Hilos\Core\Daemon\PendingPageIndex;
use Hilos\Core\Daemon\SignalDispatcher;
use Hilos\Core\Daemon\AgentDeliveryOutcome;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Hilos\Tests\Unit\PerInstanceFallbackAgent;
use Hilos\Cluster\AgentSignalMesh;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Connections\ClusterAcceptKey;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\ConsensusMesh;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\NullLeadershipObserver;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerDbSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicResyncDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestSession;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionPlan;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PageMirrorBasis;
use Hilos\Cluster\WorkerPlacement;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Action\ActionReply;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Agent\Exception\NoSuitableWorkerException;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Browser\Config\BrowserGuardKey;
use Hilos\Core\Browser\Config\BrowserPageBindings;
use Hilos\Core\Browser\Config\BrowserPageConfig;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Core\Daemon\ActionRequestSource;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\AgentSignalHolds;
use Hilos\Core\Daemon\BrowserDeliveryAdmission;
use Hilos\Core\Daemon\BrowserDeliveryTarget;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Daemon\PageSubscriptionContext;
use Hilos\Core\Daemon\ParkedAgentSignal;
use Hilos\Core\Daemon\PeerActionRequestSource;
use Hilos\Core\Daemon\PendingPageDelivery;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Group\DTO\GroupJoinSignalData;
use Hilos\Core\Group\GroupMembership;
use Hilos\Core\Http\RequestQueryParams;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\AbstractPageFactory;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\Config\PageAgentIndexRoute;
use Hilos\Core\Page\Config\PageAgentIndexSource;
use Hilos\Core\Page\DTO\PageMovedSignalData;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Page\DTO\PageResubscribeSignalData;
use Hilos\Core\Page\Exception\PageForbiddenException;
use Hilos\Core\Page\Exception\PageInternalErrorException;
use Hilos\Core\Page\Exception\PageMovedException;
use Hilos\Core\Page\Exception\PageResourceNotFoundException;
use Hilos\Core\Page\Exception\PageUnauthorizedException;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageDeliveryReleaser;
use Hilos\Core\Page\PageErrorMessages;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageResource;
use Hilos\Core\Page\PageResourceAnswer;
use Hilos\Core\Page\PageResender;
use Hilos\Core\Page\PageResendOutcome;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\Destination\AgentAddressedDestination;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\Destination\RemoteAgentDestination;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\DTO\UnknownActionPayloadDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\TableViewportSubscription;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\Table\Definition\SelfSnapshotTable;
use Hilos\Core\Table\Definition\TableDefinition;
use Hilos\Core\Table\DTO\TableFacetCountDTO;
use Hilos\Core\Table\DTO\TableFacetCountsSignalData;
use Hilos\Core\Table\DTO\TableProgressDTO;
use Hilos\Core\Table\TableProgressScope;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableRowMutationDTO;
use Hilos\Core\Table\DTO\TableSnapshotDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\Table\TableFacetTally;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Object\Item\Object_;
use Hilos\Database\Object\Objects;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Runtime\RtSnapshot;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\RtSyncApplicator;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Snapshot\RtSnapshotStatus;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Snapshot\RtWorkDriver;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamSnapshot;
use Hilos\Runtime\State\Item\HilosConnection as StateHilosConnection;
use Hilos\Runtime\State\Item\HilosSessionConnection as StateHilosSessionConnection;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Socket\AbstractSocket;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Client\Interface\WebSocketClientInterface;
use Hilos\Socket\Server\AbstractServer;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Socket\Transport\SocketTransportInterface;
use Hilos\Socket\Transport\SocketWriteRetention;
use Hilos\Socket\WebSocket\Delivery\DeliveryFrame;
use Hilos\Socket\WebSocket\Delivery\DeliveryPacket;
use Hilos\Socket\WebSocket\Delivery\DeliverySettingsMirror;
use Hilos\Socket\WebSocket\Delivery\PageOpeningRecovery;
use Hilos\Socket\WebSocket\Delivery\RelayedPageRecovery;
use Hilos\Socket\WebSocket\DTO\DeliveryCompleteSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableRenderedSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableViewportSignalDTO;
use Hilos\Socket\WebSocket\Liveness\WebSocketLiveness;
use Hilos\Socket\WebSocket\Liveness\WebSocketLivenessConfig;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\AgentStopDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartFailedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStoppedDTO;
use Hilos\Socket\Worker\DTO\WorkerDbInterestReadyMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncUpdatedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupJoinDTO;
use Hilos\Socket\Worker\DTO\WorkerRegisterDTO;
use Hilos\Socket\Worker\DTO\WorkerRegisteredDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Socket\Worker\DaemonConnectionState;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tests\Unit\Cluster\Placement\SnapshotTestLeadership;
use Hilos\Tests\Unit\PerInstanceAuthenticatedIdentityPage;
use Hilos\Tests\Unit\PerInstanceIdentityTestAgent;
use Hilos\Tests\Unit\PerInstanceIdentityTestWorker;
use Hilos\Tests\Unit\PerInstancePublicIdentityPage;
use Hilos\Tests\Unit\PerInstanceRosterIdentityBrowser;
use Hilos\Tests\Unit\RosterConnection;
use Hilos\Tests\Unit\RosterRtContext;
use Hilos\Tests\Unit\SessionViewConnection;
use Hilos\Tests\Unit\SessionViewConnections;
use Hilos\Tests\Unit\SessionViewStates;
use Hilos\Tests\Unit\Socket\MutualTlsFixture;
use Hilos\Tests\Unit\Socket\TlsTestExchange;
use Hilos\Utils\Logger;
use Closure;
use Generator;
use JsonSerializable;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Socket;
use SplQueue;
use Throwable;
use WeakReference;
use Hilos\Tests\Unit\Cluster\Placement\PlaceRequestFixture;

require_once dirname(__DIR__) . '/Unit/Cluster/Placement/ClusterPlacementSnapshotTest.php';
require_once dirname(__DIR__) . '/Unit/DaemonManagerPerInstanceSubscriptionTest.php';
require_once dirname(__DIR__) . '/Unit/HilosConnectionsViewTest.php';

/**
 * One-process transport integration: real queue, socket bytes, final page handler and typed IPC.
 * No database or rollback scope is used. The split before completion is shorter than a stand
 * tick, so this test controls that boundary; real process/cluster coverage runs on the stand.
 */
final class WebSocketDeliveryIntegrationTest extends TestCase
{
    private ?EnvAccessor $previousEnv;
    private ?SignalRouter $previousRouter;
    private ?BrowserContext $previousBrowser;
    private ?TableContext $previousTables;
    private ?RtContext $previousRuntime;
    private DeliveryFlowMaster $master;
    private DeliveryFlowServer $server;
    private DeliveryFlowWorkerServer $worker;
    private DeliveryFlowFactory $factory;
    private DeliveryFlowBrowser $browser;
    private PageSignalRouter $pages;
    /** @var list<array{DeliveryFlowClient, Socket}> Accepted socket pairs */
    private array $connections = [];

    protected function setUp(): void
    {
        $this->previousEnv = Hilos::$env;
        $this->previousRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        $this->previousTables = Hilos::$table;
        $this->previousRuntime = Hilos::$rt;
        Hilos::$env = new EnvAccessor();
        $this->master = new DeliveryFlowMaster();
        $this->server = new DeliveryFlowServer();
        $this->worker = new DeliveryFlowWorkerServer($this->master->getAgentManagerDaemon());
        $this->master->registerServer($this->server);
        $this->master->registerServer($this->worker);
        $this->browser = new DeliveryFlowBrowser();
        Hilos::$browser = $this->browser;
        $this->factory = new DeliveryFlowFactory(new DeliveryFlowAgent());
        $this->pages = new PageSignalRouter($this->factory, new ActionRouteConfig());
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as [$client, $peer]) {
            SourceInterestRegistry::releaseConsumer(SourceConsumer::page($client->acceptKey));
            $client->close();
            socket_close($peer);
        }
        SourceInterestRegistry::readsWhatItMounts();
        Hilos::$browser = $this->previousBrowser;
        Hilos::$table = $this->previousTables;
        Hilos::$rt = $this->previousRuntime;
        Hilos::$env = $this->previousEnv;
        Hilos::$sr = $this->previousRouter;
    }

    /** @return iterable<string, array{bool}> Worker output locally and after a peer hop */
    public static function paths(): iterable
    {
        yield 'worker' => [false];
        yield 'worker and peer' => [true];
    }

    #[DataProvider('paths')]
    public function testInitialPacketWaitsAcrossReadsAndTheWholeWindowForCompletion(bool $peer): void
    {
        [$client, $socket] = $this->connect();
        $request = $this->subscribe($client);
        self::assertNotSame('forged', $request->data->deliveryId);
        self::assertTrue($client->isDeliveryPending('delivery', $request->data->deliveryId));
        $this->handle($request);
        $signals = $this->takeSignals();
        self::assertSame(['own_state', 'page_response', 'table_facet_counts', 'after_response', 'hilos_delivery_complete'],
            array_map(static fn (SignalDTO $signal): string => $signal->signalName->getName(), $signals));
        foreach (array_slice($signals, 0, -1) as $signal) {
            $this->deliver($signal, $client, $peer);
            $client->write();
            self::assertSame([], $this->read($socket));
        }
        $client->now = 10_000;
        $client->write();
        self::assertSame([], $this->read($socket), 'Neither an IPC read boundary nor the window ends the hold.');
        $this->deliver($signals[4], $client, $peer);
        $client->write();
        $frames = $this->read($socket);
        self::assertCount(1, $frames, 'One physical WebSocket message carries the whole initial answer.');
        self::assertSame('signal_batch', $frames[0]['type']);
        self::assertSame(['own_state', 'page_response', 'table_facet_counts', 'after_response'],
            array_column($frames[0]['data']['frames'], 'type'));
        self::assertFalse($client->isDeliveryPending('delivery', $request->data->deliveryId));
        self::assertSame([], $this->pending());
    }

    /** @return iterable<string, array{bool, bool, bool}> Real typed transport and identity parking paths */
    public static function restoredWindowPaths(): iterable
    {
        yield 'worker' => [false, false, false];
        yield 'worker and peer' => [true, false, false];
        yield 'master identity parking' => [true, true, false];
        yield 'page router identity parking' => [true, false, true];
    }

    /**
     * @param bool $peer Whether request and response cross peer serialization
     * @param bool $masterParking Whether identity resolution parks the request at the master
     * @param bool $pageParking Whether identity resolution parks it in the page router
     */
    #[DataProvider('restoredWindowPaths')]
    public function testRestoredWindowCommitsFacetsWithOnePhysicalAnswer(
        bool $peer,
        bool $masterParking,
        bool $pageParking,
    ): void {
        [$client, $socket] = $this->connect();
        $browser = new DeliveryRestoredWindowBrowser();
        Hilos::$browser = $browser;
        Hilos::$rt = $masterParking ? null : $this->handoffRuntime($client->acceptKey);
        $table = new DeliveryRestoredWindowTable($client->acceptKey);
        Hilos::$table = new DeliveryRestoredWindowTables($table);
        Hilos::$table->configure();
        $descriptor = [
            'limit' => 1,
            'pageIndex' => 1,
            'filter' => ['search' => 'match', 'class' => 'agent'],
            'sort' => [['field' => 'id', 'direction' => 'desc']],
            'facets' => ['class' => ['daemon', 'agent', 'worker']],
            'rendered' => ['id', 'class', 'label'],
        ];
        $browser->identity = $masterParking ? ConnectionIdentity::pending() : ConnectionIdentity::resolved(null);
        $client->acceptJson(json_encode([
            'type' => 'page_subscribe', 'page' => 'identity', 'acceptKey' => 'forged', 'deliveryId' => 'forged',
            'tableWindows' => ['hilosLogKeys' => $descriptor],
        ], JSON_THROW_ON_ERROR));
        $this->master->drain();
        if ($masterParking) {
            self::assertSame([], $this->worker->requests);
            self::assertNull($table->firstQuery);
            $client->now = 10_000;
            $client->write();
            self::assertSame([], $this->read($socket));
            $browser->identity = ConnectionIdentity::resolved(null);
            Hilos::$rt = $this->handoffRuntime($client->acceptKey);
            new ReflectionMethod(SignalDispatcher::class, 'queueIdentityDiscovery')
                ->invoke(SignalDispatcherFixture::owner($this->master), $client->acceptKey);
            $this->master->drain();
        }
        self::assertCount(1, $this->worker->requests);
        $request = array_pop($this->worker->requests)->signal;
        if ($peer) {
            $forwarded = PeerDTO::fromWire(new PeerSignalDTO('socket', 'remote', 'owner', null, $request)->toJson());
            self::assertInstanceOf(PeerSignalDTO::class, $forwarded);
            $request = $forwarded->signal;
        }
        self::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $request->data);
        self::assertSame($client->acceptKey, $request->data->acceptKey);
        self::assertSame($client->acceptKey . ':1', $request->data->deliveryId);
        self::assertSame(['hilosLogKeys' => $descriptor], array_map(
            static fn(TableWindowDescriptorDTO $window): array => $window->toArray(), $request->data->tableWindows));
        $browser->identity = $pageParking ? ConnectionIdentity::pending() : ConnectionIdentity::resolved(null);
        if ($pageParking) {
            $this->handle($request);
            self::assertSame([], $this->takeSignals());
            self::assertNull($table->firstQuery);
            $client->now = 10_000;
            $client->write();
            self::assertSame([], $this->read($socket));
            $browser->identity = ConnectionIdentity::resolved(null);
            $this->withConfirmedPageAnswer($request, $this->pages->releasePendingFrames(...));
        } else {
            $this->withConfirmedPageAnswer($request, fn () => $this->handle($request));
        }
        self::assertSame([], $table->facetsAtFirstQuery);
        self::assertNotNull($table->firstQuery);
        self::assertSame('match', $table->firstQuery->search);
        self::assertSame($descriptor['filter'], $table->firstQuery->filter);
        self::assertSame($descriptor['sort'], $table->firstQuery->sort?->toArray());
        self::assertSame(1, $table->firstQuery->limit);
        self::assertSame(1, $table->firstQuery->pageIndex);
        $signals = $this->takeSignals();
        // The window's counts are committed as the answer leaves the worker.
        self::assertSame($descriptor['facets'], Hilos::$sr->getTableFacets($client->acceptKey, 'hilosLogKeys'));
        self::assertSame(['own_state', 'page_response', 'table_facet_counts', 'group_join', 'after_response', 'hilos_delivery_complete'],
            array_map(static fn (SignalDTO $signal): string => $signal->signalName->getName(), $signals));
        foreach (array_slice($signals, 0, -1) as $signal) {
            $this->deliver($signal, $client, $peer);
            $client->write();
            self::assertSame([], $this->read($socket));
        }
        $client->now = 20_000;
        $client->write();
        self::assertSame([], $this->read($socket));
        self::assertTrue($client->isDeliveryPending('identity', $request->data->deliveryId));
        $this->deliver($signals[5], $client, $peer);
        $client->write();
        $frames = $this->read($socket);
        self::assertCount(1, $frames);
        self::assertSame('signal_batch', $frames[0]['type']);
        $inner = $frames[0]['data']['frames'];
        self::assertSame(['own_state', 'page_response', 'table_facet_counts', 'after_response'], array_column($inner, 'type'));
        $window = $inner[1]['data']['payload']['windows']['hilosLogKeys'];
        self::assertSame(1, $window['limit']);
        self::assertSame($descriptor['sort'], $window['sort']);
        self::assertSame(['b'], array_column($window['rows'], 'rowKey'));
        self::assertSame(2, $window['totalCount']);
        self::assertSame('hilosLogKeys', $inner[2]['data']['tableKey']);
        self::assertSame([
            'class' => ['any' => ['count' => 4, 'exact' => true], 'options' => [
                'daemon' => ['count' => 1, 'exact' => true],
                'agent' => ['count' => 2, 'exact' => true],
                'worker' => ['count' => 1, 'exact' => true],
            ]],
        ], $inner[2]['data']['facets']);
        self::assertFalse($client->isDeliveryPending('identity', $request->data->deliveryId));
        self::assertSame([], $this->pending());
    }

    /** @return iterable<string, array{Throwable, int}> Actual page refusals */
    public static function refusals(): iterable
    {
        yield '401' => [new PageUnauthorizedException(), 401];
        yield '403' => [new PageForbiddenException(), 403];
        yield '404' => [new PageResourceNotFoundException(), 404];
        yield '500' => [new PageInternalErrorException(), 500];
    }

    #[DataProvider('refusals')]
    public function testRefusalAlsoWaitsForItsInternalBoundary(Throwable $failure, int $status): void
    {
        [$client, $socket] = $this->connect();
        $this->factory->page()->failure = $failure;
        $request = $this->subscribe($client);
        $this->handle($request);
        $signals = $this->takeSignals();
        self::assertCount(2, $signals);
        $this->deliver($signals[0], $client);
        $client->now = 10_000;
        $client->write();
        self::assertSame([], $this->read($socket));
        $this->deliver($signals[1], $client);
        $client->write();
        self::assertSame([['type' => 'subscription_page_error', 'data' => $signals[0]->data->data->toArray()]], $this->read($socket));
        self::assertSame($status, $signals[0]->data->data->httpCode);
        self::assertSame([], $this->pending());
    }

    public function testAcceptedRequestsToastsSessionsAndRepliesCannotBreakTheHold(): void
    {
        [$client, $socket] = $this->connect();
        $request = $this->subscribe($client);
        $client->acceptJson('{"type":"page_update_subscription","page":"delivery"}');
        $update = Hilos::$sr->getNextQueuedSignal();
        foreach (['toast', 'hilos_session_state', 'action_success', 'table_window'] as $type) {
            $client->sendFrame(json_encode(['type' => $type, 'data' => [], 'requestId' => 'r'], JSON_THROW_ON_ERROR));
        }
        $client->now = 10_000;
        $client->completeDelivery('delivery', $update->data->deliveryId);
        $client->write();
        self::assertSame([], $this->read($socket));
        $this->handle($request);
        foreach ($this->takeSignals() as $signal) {
            $this->deliver($signal, $client);
        }
        $client->write();
        $frames = $this->read($socket);
        self::assertCount(1, $frames);
        self::assertSame(['toast', 'hilos_session_state', 'action_success', 'table_window',
            'own_state', 'page_response', 'table_facet_counts', 'after_response'], array_column($frames[0]['data']['frames'], 'type'));
    }

    public function testOldOrWrongPageCompletionAndOldUnsubscribeCannotReleaseTheNewAttempt(): void
    {
        [$client, $socket] = $this->connect();
        $old = $this->subscribe($client);
        $client->sendFrame('{"type":"own_state","data":{"old":true}}');
        $new = $this->subscribe($client, 'other');
        $client->acceptJson('{"type":"page_unsubscribe","page":"delivery"}');
        Hilos::$sr->getNextQueuedSignal();
        $client->completeDelivery('delivery', $old->data->deliveryId);
        $client->completeDelivery('delivery', $new->data->deliveryId);
        $client->sendFrame('{"type":"own_state","data":{"new":true}}');
        $client->now = 10_000;
        $client->write();
        self::assertSame([], $this->read($socket));
        $this->deliver(new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::DELIVERY_COMPLETE),
            new WebSocketSignalData(new DeliveryCompleteSignalData('other', $new->data->deliveryId), targetAcceptKey: $client->acceptKey)), $client);
        $client->write();
        self::assertSame([['type' => 'own_state', 'data' => ['new' => true]]], $this->read($socket));
        self::assertSame([], $this->pending());
    }

    public function testDelayedUpdateDoesNotHoldAndUsesTheCurrentMirrorForReplyGrace(): void
    {
        [$client, $socket] = $this->connect();
        $mirror = new DeliverySettingsMirror();
        $client->setDeliverySettingsMirror($mirror);
        $client->acceptJson('{"type":"page_update_subscription","page":"delivery"}');
        $update = Hilos::$sr->getNextQueuedSignal();
        $client->sendFrame('{"type":"toast","data":1}');
        $client->write();
        self::assertSame([['type' => 'toast', 'data' => 1]], $this->read($socket));
        $client->now = 5000;
        $mirror->onDeliverySettings(new ReflectionClass(WorkerClient::class)->newInstanceWithoutConstructor(), 200);
        $client->completeDelivery('delivery', $update->data->deliveryId);
        $client->sendFrame('{"type":"toast","data":2}');
        $client->write();
        self::assertCount(1, $this->read($socket));
        $client->now = 5199;
        $client->sendFrame('{"type":"toast","data":3}');
        $client->write();
        self::assertCount(1, $this->read($socket));
        $client->now = 5200;
        $client->completeDelivery('delivery', $update->data->deliveryId);
        $client->sendFrame('{"type":"toast","data":4}');
        $client->write();
        self::assertSame([], $this->read($socket));
        $client->now = 5399;
        $client->write();
        self::assertSame([['type' => 'toast', 'data' => 4]], $this->read($socket));
    }

    #[DataProvider('paths')]
    public function testUpdateHandlerOutputAndCompletionCrossTheActualTypedTransport(bool $peer): void
    {
        [$client, $socket] = $this->connect();
        $this->handle($this->subscribe($client));
        foreach ($this->takeSignals() as $signal) {
            $this->deliver($signal, $client, $peer);
        }
        $client->write();
        self::assertCount(1, $this->read($socket));
        $client->now = 5000;
        $client->acceptJson('{"type":"page_update_subscription","page":"delivery"}');
        $this->master->drain();
        $request = array_pop($this->worker->requests)->signal;
        self::assertInstanceOf(WebSocketPageUpdateSubscriptionSignalDTO::class, $request->data);
        $this->handle($request);
        $signals = $this->takeSignals();
        self::assertCount(5, $signals);
        foreach (array_slice($signals, 0, -1) as $signal) {
            $this->deliver($signal, $client, $peer);
        }
        $client->write();
        self::assertCount(1, $this->read($socket), 'An update tracks completion without holding application delivery.');
        self::assertTrue($client->isDeliveryPending('delivery', $request->data->deliveryId));
        $client->now = 10_000;
        $this->deliver($signals[4], $client, $peer);
        self::assertFalse($client->isDeliveryPending('delivery', $request->data->deliveryId));
        self::assertSame([], $this->pending());
        $client->write();
        self::assertSame([], $this->read($socket));
        $client->sendFrame('{"type":"toast","data":1}');
        $client->write();
        self::assertCount(1, $this->read($socket));
    }

    public function testMasterIdentityParkingHasNoFictitiousOwnerAndKeepsTheBrowserHold(): void
    {
        [$client, $socket] = $this->connect();
        Hilos::$rt = null;
        $this->browser->identity = ConnectionIdentity::pending();
        $client->acceptJson('{"type":"page_subscribe","page":"identity"}');
        $this->master->drain();
        self::assertSame([], $this->worker->requests);
        self::assertSame([], $this->pending());
        self::assertCount(1, new ReflectionProperty(SignalDispatcher::class, 'parkedSignals')
            ->getValue(SignalDispatcherFixture::owner($this->master)));
        $client->sendFrame('{"type":"toast","data":1}');
        $client->now = 10_000;
        $client->write();
        self::assertSame([], $this->read($socket));
        $this->browser->identity = ConnectionIdentity::resolved(null);
        new ReflectionMethod(SignalDispatcher::class, 'queueIdentityDiscovery')
            ->invoke(SignalDispatcherFixture::owner($this->master), $client->acceptKey);
        $this->master->drain();
        self::assertSame([], $this->worker->requests);
        self::assertSame([], $this->pending());
        Hilos::$rt = $this->handoffRuntime($client->acceptKey);
        $this->master->drain();
        self::assertCount(1, $this->worker->requests);
        $request = array_pop($this->worker->requests)->signal;
        self::assertTrue($client->isDeliveryPending('identity', $request->data->deliveryId));
        self::assertCount(1, $this->pending()[$client->acceptKey]);
        $this->withConfirmedPageAnswer($request, fn () => $this->handle($request));
        foreach ($this->takeSignals() as $signal) {
            $this->deliver($signal, $client);
        }
        $client->write();
        $frames = $this->read($socket);
        self::assertCount(1, $frames);
        self::assertSame(['toast', 'own_state', 'page_response', 'table_facet_counts', 'after_response'],
            array_column($frames[0]['data']['frames'], 'type'));
        self::assertSame([], $this->pending());
    }

    public function testIdentityParkingSurvivesTheWindowUntilTheActualHandlerRuns(): void
    {
        [$client, $socket] = $this->connect();
        $request = $this->subscribe($client);
        $this->browser->identity = ConnectionIdentity::pending();
        $this->handle($request);
        self::assertSame([], $this->takeSignals());
        $client->now = 10_000;
        $client->write();
        self::assertSame([], $this->read($socket));
        $this->pages->releasePendingFrames();
        self::assertSame([], $this->takeSignals());
        $this->browser->identity = ConnectionIdentity::resolved(null);
        $this->pages->releasePendingFrames();
        foreach ($this->takeSignals() as $signal) {
            $this->deliver($signal, $client);
        }
        $client->write();
        self::assertCount(1, $this->read($socket));
        self::assertSame([], $this->pending());
    }

    public function testSourceParkingInTheWorkerDoesNotCompleteTheSocketHoldBeforeResume(): void
    {
        [$client, $socket] = $this->connect();
        $request = $this->subscribe($client);
        $router = Hilos::$sr;
        $worker = new DeliveryFlowWorker($this->pages);
        Hilos::$sr = $router;
        SourceInterestRegistry::readsWhatIsDelivered();
        $consumer = SourceConsumer::page($client->acceptKey);
        SourceInterestRegistry::register(SourceChange::KIND_RT, 'deliverySource', $consumer);
        new ReflectionMethod(WorkerManager::class, 'waitForSources')->invoke($worker, $consumer, [SourceChange::KIND_RT => ['deliverySource']]);
        $worker->handleDaemonMessage(WorkerDTO::factoryWorkerDTO(new DaemonAgentMessageDTO('owner', $request)->toJson()));
        $worker->pass();
        self::assertSame([], $this->takeSignals());
        $client->now = 10_000;
        $client->write();
        self::assertSame([], $this->read($socket));
        self::assertTrue($client->isDeliveryPending('delivery', $request->data->deliveryId));
        SourceInterestRegistry::markReady(SourceChange::KIND_RT, 'deliverySource');
        $worker->pass();
        $signals = $this->takeSignals();
        self::assertSame(['rt_staleness', 'own_state', 'page_response', 'table_facet_counts', 'after_response', 'hilos_delivery_complete'],
            array_map(static fn (SignalDTO $signal): string => $signal->signalName->getName(), $signals));
        foreach ($signals as $signal) {
            $this->deliver($signal, $client);
        }
        $client->write();
        self::assertCount(1, $this->read($socket));
    }

    /** @return iterable<string, array{string}> Refusals before a worker handles the request */
    public static function earlyRefusals(): iterable
    {
        foreach (['unserved', 'unreachable', 'start'] as $page) {
            yield $page => [$page];
        }
    }

    #[DataProvider('earlyRefusals')]
    public function testMasterRefusalCompletesTheAcceptedBrowserToken(string $page): void
    {
        [$client, $socket] = $this->connect();
        $this->worker->refuse = $page === 'start';
        $client->acceptJson(json_encode(['type' => 'page_subscribe', 'page' => $page], JSON_THROW_ON_ERROR));
        $this->master->drain();
        $client->write();
        $frames = $this->read($socket);
        self::assertCount(1, $frames);
        self::assertSame('subscription_page_error', $frames[0]['type']);
        self::assertSame($page, $frames[0]['data']['page']);
        self::assertSame($page === 'unserved' ? 404 : 503, $frames[0]['data']['httpCode']);
        self::assertSame([], $this->pending());
        $client->sendFrame('{"type":"toast","data":1}');
        $client->write();
        self::assertCount(1, $this->read($socket), 'The refusal completion opens response grace.');
    }

    /** @return iterable<string, array{string}> Real master hooks while an attempt is pending */
    public static function losses(): iterable
    {
        foreach (['worker', 'stop', 'link', 'node left'] as $event) {
            yield $event => [$event];
        }
    }

    #[DataProvider('losses')]
    public function testLossCancelsOnlyItsPendingSocketAndDoesNotRepeat(string $event): void
    {
        [$client, $socket] = $this->connect();
        [$other, $otherSocket] = $this->connect();
        $request = $this->subscribe($client);
        $completed = $this->subscribe($other);
        $this->handle($completed);
        foreach ($this->takeSignals() as $signal) {
            $this->deliver($signal, $other);
        }
        $other->write();
        self::assertCount(1, $this->read($otherSocket));
        if (in_array($event, ['link', 'node left'], true)) {
            $this->master->route($request, new RemoteAgentDestination('remote', 'owner'), $this->worker);
        }
        self::assertCount(1, $this->pending()[$client->acceptKey]);
        $client->sendFrame('{"type":"own_state","data":{"incomplete":true}}');
        $fire = function () use ($event): void {
            match ($event) {
                'worker' => $this->master->reportAgentsLostWithWorker(3, false, ['owner']),
                'stop' => $this->master->onAgentStopped('owner'),
                'link' => $this->master->noteNodeUnreachable('remote', microtime(true)),
                'node left' => $this->master->onNodeLeft($this->remoteNode()),
            };
        };
        $fire();
        $fire();
        self::assertFalse($client->isDeliveryPending('delivery', $request->data->deliveryId));
        $this->master->drain();
        self::assertSame([], $this->pending());
        $client->now = $other->now = 10_000;
        $client->write();
        $other->write();
        self::assertSame([['type' => 'page_resubscribe', 'data' => ['page' => 'delivery', 'params' => []]]], $this->read($socket));
        self::assertSame([], $this->read($otherSocket));
        $client->completeDelivery('delivery', $request->data->deliveryId);
        $client->write();
        self::assertSame([], $this->read($socket));
    }

    #[DataProvider('paths')]
    public function testParkedStartFailureIsOneTerminalRefusalFollowedByItsCompletion(bool $peer): void
    {
        [$client, $socket] = $this->connect();
        $client->acceptJson('{"type":"page_subscribe","page":"delivery","params":{"id":1}}');
        $request = Hilos::$sr->getNextQueuedSignal();
        $socketRouter = Hilos::$sr;
        $serving = $this->master;
        $worker = $this->worker;
        if ($peer) {
            Hilos::$sr->queueSignal($request->signalSource, $request->signalType, $request->signalName, $request->data);
            $this->master->drain();
            $serving = new DeliveryFlowMaster();
            $worker = new DeliveryFlowWorkerServer();
            $serving->registerServer($worker);
        }
        $agents = new ReflectionProperty(DaemonManager::class, 'agentManagerDaemon')->getValue($serving);
        $agents->started = false;
        $worker->awaiting = true;
        if ($peer) {
            $forwarded = PeerDTO::fromWire(new PeerSignalDTO('socket', 'remote', 'owner', null, $request)->toJson());
            self::assertInstanceOf(PeerSignalDTO::class, $forwarded);
            $serving->deliverSignalToAgent('owner', null, $forwarded->signal);
        } else {
            Hilos::$sr->queueSignal($request->signalSource, $request->signalType, $request->signalName, $request->data);
            $serving->drain();
        }
        self::assertFalse($agents->isAgentStarted('owner'));
        self::assertSame([], $worker->requests);
        $parked = $this->heldAgentFrames($serving);
        self::assertCount(1, $parked);
        self::assertSame($request->data->deliveryId, $parked[0]->signal->data->deliveryId);
        self::assertCount(1, new ReflectionProperty(SignalDispatcher::class, 'pendingPageDeliveries')
            ->getValue(SignalDispatcherFixture::owner($serving)));
        $starts = $worker->startRequests;
        $client->now = 10_000;
        $client->write();
        self::assertSame([], $this->read($socket));
        $report = WorkerDTO::factoryWorkerDTO(new WorkerAgentStartFailedDTO('owner', 'owner', null, 'onStart refused')->toJson());
        self::assertInstanceOf(WorkerAgentStartFailedDTO::class, $report);
        $agents->handleAgentStartFailed($report);
        $signals = $this->takeSignals();
        self::assertSame(['subscription_page_error', 'hilos_delivery_complete'],
            array_map(static fn (SignalDTO $signal): string => $signal->signalName->getName(), $signals));
        self::assertSame('agent_unavailable', $signals[0]->data->data->errorCode);
        self::assertSame(503, $signals[0]->data->data->httpCode);
        self::assertSame('delivery', $signals[1]->data->data->page);
        self::assertSame($request->data->deliveryId, $signals[1]->data->data->deliveryId);
        if ($peer) {
            $signals = $this->forwardFromServing($serving, $signals, $client->acceptKey);
            self::assertSame(['subscription_page_error', 'hilos_delivery_complete'],
                array_map(static fn (SignalDTO $signal): string => $signal->signalName->getName(), $signals));
            self::assertSame([],
                new ReflectionProperty(SignalDispatcher::class, 'pendingPageDeliveries')->getValue(SignalDispatcherFixture::owner($serving)));
        }
        Hilos::$sr = $socketRouter;
        $this->deliver($signals[0], $client, $peer);
        $client->write();
        self::assertSame([], $this->read($socket), 'The refusal still waits for its service boundary.');
        $this->deliver($signals[1], $client, $peer);
        $client->write();
        $frames = $this->read($socket);
        self::assertCount(1, $frames);
        self::assertSame('subscription_page_error', $frames[0]['type']);
        self::assertSame(503, $frames[0]['data']['httpCode']);
        self::assertSame('agent_unavailable', $frames[0]['data']['errorCode']);
        self::assertFalse($client->isDeliveryPending('delivery', $request->data->deliveryId));
        self::assertSame([], $this->pending());
        self::assertSame([], $this->heldAgentFrames($serving));
        self::assertSame([], $this->heldAgentFrames($serving, released: true));
        self::assertSame([], new ReflectionProperty(SignalDispatcher::class, 'parkedSignals')->getValue(SignalDispatcherFixture::owner($serving)));
        $this->deliver($signals[1], $client, $peer);
        $serving->onAgentStartFailed('owner', 'late duplicate');
        $serving->drain();
        $this->master->drain();
        self::assertSame([], $worker->requests, 'The refusal must not cause another start or dispatch.');
        self::assertSame($starts, $worker->startRequests);
        $client->write();
        self::assertSame([], $this->read($socket));
    }

    public function testParkedUpdateFailureCompletesOnlyItsTokenWithoutASubscribeError(): void
    {
        [$client, $socket] = $this->connect();
        [$other, $otherSocket] = $this->connect();
        $initial = $this->subscribe($client);
        $this->handle($initial);
        foreach ($this->takeSignals() as $signal) {
            $this->deliver($signal, $client);
        }
        $client->write();
        self::assertCount(1, $this->read($socket));
        $held = $this->subscribe($other);
        $agents = new ReflectionProperty(DaemonManager::class, 'agentManagerDaemon')->getValue($this->master);
        $agents->started = false;
        $this->worker->awaiting = true;
        $client->acceptJson('{"type":"page_update_subscription","page":"delivery"}');
        $update = Hilos::$sr->getNextQueuedSignal();
        Hilos::$sr->queueSignal($update->signalSource, $update->signalType, $update->signalName, $update->data);
        $this->master->drain();
        self::assertCount(1, $this->heldAgentFrames());
        $this->master->onAgentStartFailed('owner', 'update owner refused');
        $signals = $this->takeSignals();
        self::assertSame(['hilos_delivery_complete'],
            array_map(static fn (SignalDTO $signal): string => $signal->signalName->getName(), $signals));
        self::assertSame($update->data->deliveryId, $signals[0]->data->data->deliveryId);
        $client->acceptJson('{"type":"page_subscribe","page":"delivery","params":{"id":2}}');
        $new = $client->pendingPageSubscribe();
        self::assertNotNull($new);
        $this->deliver($signals[0], $client);
        self::assertFalse($client->isDeliveryPending('delivery', $update->data->deliveryId));
        self::assertTrue($client->isDeliveryPending('delivery', $new->deliveryId));
        self::assertTrue($other->isDeliveryPending('delivery', $held->data->deliveryId));
        $client->write();
        $other->now = 10_000;
        $other->write();
        self::assertSame([], $this->read($socket));
        self::assertSame([], $this->read($otherSocket));
    }

    #[DataProvider('paths')]
    public function testStaleRecoveryPreservesTheNewAttemptAndItsWholePhysicalAnswer(bool $peer): void
    {
        [$client, $socket] = $this->connect();
        [$other, $otherSocket] = $this->connect();
        $old = $this->subscribe($client, params: ['id' => 1]);
        $new = $this->subscribe($client, params: ['id' => 2]);
        $unrelated = $this->subscribe($other);
        $this->handle($new);
        $signals = $this->takeSignals();
        foreach (array_slice($signals, 0, -1) as $signal) {
            $this->deliver($signal, $client, $peer);
        }
        $ledger = $this->pending();
        $control = $this->recovery($client, ['id' => 1]);
        if ($peer) {
            $socketRouter = Hilos::$sr;
            $serving = new DeliveryFlowMaster();
            $serving->registerServer(new DeliveryFlowWorkerServer());
            foreach ([$old, $new] as $request) {
                $forwarded = PeerDTO::fromWire(new PeerSignalDTO('socket', 'remote', 'owner', null, $request)->toJson());
                self::assertInstanceOf(PeerSignalDTO::class, $forwarded);
                $serving->deliverSignalToAgent('owner', null, $forwarded->signal);
            }
            $servingLedger = new ReflectionProperty(SignalDispatcher::class, 'pendingPageDeliveries');
            $before = $servingLedger->getValue(SignalDispatcherFixture::owner($serving));
            Hilos::$sr->queueSignal($control->signalSource, $control->signalType, $control->signalName, $control->data);
            $serving->drain();
            self::assertSame($before, $servingLedger->getValue(SignalDispatcherFixture::owner($serving)));
            Hilos::$sr = $socketRouter;
            $this->deliver($control, $client, peer: true);
        } else {
            Hilos::$sr->queueSignal($control->signalSource, $control->signalType, $control->signalName, $control->data);
            $this->master->drain();
        }
        self::assertSame($ledger, $this->pending());
        self::assertTrue($client->isDeliveryPending('delivery', $new->data->deliveryId));
        self::assertTrue($other->isDeliveryPending('delivery', $unrelated->data->deliveryId));
        $client->now = 10_000;
        new ReflectionMethod(WebSocketClient::class, 'drainDelivery')->invoke($client, true);
        $client->write();
        $other->write();
        self::assertSame([], $this->read($socket));
        self::assertSame([], $this->read($otherSocket));
        $this->deliver(new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::DELIVERY_COMPLETE),
            new WebSocketSignalData(new DeliveryCompleteSignalData('delivery', $old->data->deliveryId), targetAcceptKey: $client->acceptKey)),
            $client, $peer);
        self::assertSame($ledger, $this->pending());
        $client->write();
        self::assertSame([], $this->read($socket));
        $this->deliver($signals[count($signals) - 1], $client, $peer);
        $client->write();
        $frames = $this->read($socket);
        self::assertCount(1, $frames);
        self::assertSame('signal_batch', $frames[0]['type']);
        self::assertSame(['own_state', 'page_response', 'table_facet_counts', 'after_response'], array_column($frames[0]['data']['frames'], 'type'));
        self::assertArrayNotHasKey($client->acceptKey, $this->pending());
        self::assertArrayHasKey($other->acceptKey, $this->pending());
    }

    public function testQueuedOldRecoveryCannotCancelANewParsedSubscribeBeforeDispatch(): void
    {
        [$client, $socket] = $this->connect();
        $old = $this->subscribe($client, params: ['id' => 1]);
        $control = $this->recovery($client, ['id' => 1]);
        Hilos::$sr->queueSignal($control->signalSource, $control->signalType, $control->signalName, $control->data);
        $client->acceptJson('{"type":"page_subscribe","page":"delivery","params":{"id":2}}');
        $this->worker->requests = [];
        $this->master->drain();
        self::assertCount(1, $this->worker->requests);
        $new = $this->worker->requests[0]->signal;
        self::assertNotSame($old->data->deliveryId, $new->data->deliveryId);
        self::assertSame(['id' => 2], $new->data->params);
        self::assertTrue($client->isDeliveryPending('delivery', $new->data->deliveryId));
        $client->now = 10_000;
        $client->write();
        self::assertSame([], $this->read($socket));
    }

    /** @return iterable<string, array{string}> Socket changes before the owner receives an action */
    public static function actionProofDeliveries(): iterable
    {
        yield 'unchanged subscription' => ['current'];
        yield 'ordinary action without proof' => ['ordinary'];
        yield 'subscribe parsed before dispatch' => ['subscribe'];
        yield 'unsubscribe parsed in the physical continuation' => ['unsubscribe'];
        yield 'subscribe parsed before a held action is released' => ['held'];
        yield 'replacement socket before a held action is released' => ['held replacement'];
        yield 'pending at intake and complete at send' => ['initially pending'];
    }

    #[DataProvider('actionProofDeliveries')]
    public function testActionProofKeepsOnlyItsOriginalCurrentSubscriptionStamp(string $change): void
    {
        $previousRt = Hilos::$rt;
        $previousBrowser = Hilos::$browser;
        [$client] = $this->connect();
        Hilos::$browser = new PerInstanceRosterIdentityBrowser();
        Hilos::$rt = $this->sessionHandoffRuntime($client->acceptKey, 102);
        try {
            $request = $this->subscribe($client, params: ['id' => 1]);
            $deliveryId = $request->data->deliveryId;
            $identity = PageHandoffIdentity::current($client->acceptKey);
            self::assertNotNull($identity);
            $client->bindPageDeliveryIdentity($deliveryId, $identity);
            if ($change !== 'initially pending') {
                $client->completeDelivery('delivery', $deliveryId);
            }

            $proof = $change === 'ordinary' ? null : str_repeat('a', 64);
            $client->acceptJson(json_encode([
                'type' => SignalTypeConstants::ACTION,
                'action' => DeliveryFlowClient::PROOF_ACTION,
                'pageSubscriptionProof' => $proof,
                'requestId' => 'proof-action',
                'data' => ['id' => 1],
            ], JSON_THROW_ON_ERROR));

            if ($change === 'initially pending') {
                $client->completeDelivery('delivery', $deliveryId);
            } elseif ($change === 'subscribe') {
                $client->acceptJson('{"type":"page_subscribe","page":"delivery","params":{"id":2}}');
                self::assertSame(['id' => 1], Hilos::$sr->pageSubscription($client->acceptKey)?->params);
            } elseif ($change === 'unsubscribe') {
                $dispatcher = SignalDispatcherFixture::owner($this->master);
                $dispatch = $dispatcher->createSignalDispatch(Hilos::$sr->getNextQueuedSignal(), false,
                    $this->worker, $this->server, null, null, null);
                while ($dispatch->hasWork() && $dispatch->physical === null) {
                    $dispatcher->runSignalPortion($dispatch, 1);
                }
                self::assertNotNull($dispatch->physical);
                self::assertSame($client, $dispatch->clientTarget?->getClient());
                self::assertSame([], $this->worker->requests);
                $client->acceptJson('{"type":"page_unsubscribe","page":"delivery"}');
                self::assertSame(['id' => 1], Hilos::$sr->pageSubscription($client->acceptKey)?->params);
                $dispatcher->runSignalPortion($dispatch, 64);
            } elseif ($change === 'held' || $change === 'held replacement') {
                $agents = $this->master->getAgentManagerDaemon();
                $agents->started = false;
                $this->worker->awaiting = true;
                $this->master->drain();
                self::assertSame([], $this->worker->requests);
                $held = $this->heldAgentFrames();
                self::assertCount(1, $held);
                self::assertSame($deliveryId, $held[0]->signal->data->pageSubscriptionDeliveryId);

                if ($change === 'held replacement') {
                    $this->server->dropClient($client);
                    [$replacement] = $this->connect($client->acceptKey);
                    self::assertSame($replacement, $this->server->clientTarget($client->acceptKey)?->getClient());
                } else {
                    $client->acceptJson('{"type":"page_subscribe","page":"delivery","params":{"id":2}}');
                }
                $agents->started = true;
                $this->worker->awaiting = false;
                $this->master->onAgentStarted('owner');
            }

            $this->master->drain();
            $actions = array_values(array_filter($this->worker->requests,
                static fn (DaemonAgentMessageDTO $message): bool => $message->signal->data instanceof WebSocketActionSignalDTO));
            if ($change === 'held replacement') {
                self::assertSame([], $actions);
                return;
            }
            self::assertCount(1, $actions);
            $action = $actions[0]->signal->data;
            self::assertSame('proof-action', $action->requestId);
            self::assertSame(['id' => 1], $action->data);
            self::assertSame($proof, $action->pageSubscriptionProof);
            self::assertSame($change === 'current' ? $deliveryId : null, $action->pageSubscriptionDeliveryId);
        } finally {
            Hilos::$rt = $previousRt;
            Hilos::$browser = $previousBrowser;
        }
    }

    /** @param string $failure Stage at which the action's local route ends */
    #[TestWith(['no route'])]
    #[TestWith(['immediate start'])]
    #[TestWith(['held start'])]
    #[TestWith(['full hold queue'])]
    #[TestWith(['worker admission'])]
    public function testLocalActionRefusalAnswersOnlyItsOriginalSocket(string $failure): void
    {
        [$client, $socket] = $this->connect();
        [$neighbor, $neighborSocket] = $this->connect();
        $agents = $this->master->getAgentManagerDaemon();
        $slots = [];
        if ($failure !== 'no route') {
            $subscription = $this->subscribe($client);
            $client->completeDelivery($subscription->data->page, $subscription->data->deliveryId);
            $agents->started = $failure === 'worker admission';
            $this->worker->refuseStart = $failure === 'immediate start';
            $this->worker->awaiting = in_array($failure, ['held start', 'full hold queue'], true);
            $this->worker->useWorkerAdmission = $failure === 'worker admission';
        }
        if ($failure === 'full hold queue') {
            $holds = $this->master->agentSignalHolds();
            for ($slot = 0; $slot < AgentSignalHolds::MAX_HELD_PER_AGENT; $slot++) {
                $slots[] = $holds->reserveSlot(DeliveryFlowAgent::AGENT_TYPE);
            }
        }

        $this->acceptProofAction($client, 'local-refusal');
        $this->master->drain();
        if ($failure === 'held start') {
            self::assertCount(1, $this->heldAgentFrames());
            $client->write();
            self::assertSame([], $this->read($socket));
            $this->worker->awaiting = false;
            $this->master->onAgentStartFailed(DeliveryFlowAgent::AGENT_TYPE, 'The fixture could not start the agent');
            $this->master->drain();
        }
        foreach ($slots as $slot) {
            $slot->finish();
        }
        self::assertSame([], $this->heldAgentFrames());
        self::assertSame([], $this->worker->requests);
        $client->write();
        $neighbor->write();
        self::assertSame([[
            'type' => SignalConstants::ACTION_ERROR,
            'data' => [
                'action' => DeliveryFlowClient::PROOF_ACTION,
                'reason' => 'Сейчас это действие недоступно, попробуйте позже',
                'requestId' => 'local-refusal',
            ],
            'outcome' => 'fail',
            'requestId' => 'local-refusal',
        ]], $this->read($socket));
        self::assertSame([], $this->read($neighborSocket));

        $agents->started = true;
        $this->worker->refuseStart = false;
        $this->worker->awaiting = false;
        $this->worker->useWorkerAdmission = false;
        if ($failure === 'no route') {
            $subscription = $this->subscribe($client);
            $client->completeDelivery($subscription->data->page, $subscription->data->deliveryId);
        }
        $this->acceptProofAction($client, 'next-action');
        $this->master->drain();
        self::assertCount(1, $this->worker->requests);
        $action = $this->worker->requests[0]->signal->data;
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $action);
        self::assertSame('next-action', $action->requestId);
        new ActionReply(new DeliveryFlowAgent())->sendSuccess($action->acceptKey, $action->action, $action->requestId, null);
        $this->master->drain();
        $client->write();
        $neighbor->write();
        self::assertSame([[
            'type' => SignalConstants::ACTION_SUCCESS,
            'data' => ['action' => DeliveryFlowClient::PROOF_ACTION, 'requestId' => 'next-action'],
            'outcome' => 'success',
            'requestId' => 'next-action',
        ]], $this->read($socket));
        self::assertSame([], $this->read($neighborSocket));
    }

    #[TestWith([true, false], 'project callback and first-hop refusal')]
    #[TestWith([false, false], 'additional destinations and first-hop refusal')]
    #[TestWith([true, true], 'project callback and refusal on the receiving node')]
    #[TestWith([false, true], 'additional destinations and refusal on the receiving node')]
    public function testOneOfTwoActionDestinationsCanRefuseWithoutEndingTheRequest(bool $callback, bool $receivingNode): void
    {
        $router = $callback ? new DeliveryFlowRouter() : new DeliveryFlowContributingRouter();
        Hilos::$sr = $router;
        [$client, $socket] = $this->connect(ClusterAcceptKey::compose('socket', str_repeat('a', ClusterAcceptKey::RANDOM_LENGTH)));
        $subscription = $this->subscribe($client);
        $client->completeDelivery($subscription->data->page, $subscription->data->deliveryId);
        $router->actionDestinations = [new RemoteAgentDestination('remote', 'owner'), new AgentDestination('owner')];
        if (!$callback) {
            $router->actionDestinations = [
                ...array_fill(0, 130, new RemoteAgentDestination('remote', 'owner')),
                ...$router->actionDestinations,
            ];
        }
        $cluster = Hilos::$cluster;
        $links = [];
        try {
            if ($receivingNode) {
                [$socketPeer, $outgoing, $sent] = $links[] = $this->connectPeer('socket', 'remote', logicalSession: true);
                $this->master->registerServer($socketPeer);
            }
            $requestId = 'both-destinations';
            $this->acceptProofAction($client, $requestId);
            $this->master->drain();
            self::assertSame(1, $router->actionRouteCalls);
            self::assertCount(1, $this->worker->requests);
            $action = $this->worker->requests[0]->signal->data;
            self::assertInstanceOf(WebSocketActionSignalDTO::class, $action);
            self::assertSame($requestId, $action->requestId);
            if ($receivingNode) {
                [$forwarded] = $this->takePeerFrames($outgoing, $sent, 1);
                self::assertInstanceOf(PeerSignalDTO::class, $forwarded);
                self::assertArrayNotHasKey('actionRefusalAllowed', $forwarded->toArray());
                [$remotePeer, $incoming, $returned] = $links[] = $this->connectPeer('remote', 'socket', logicalSession: true);
                $remote = new DeliveryFlowMaster();
                $remote->registerServer($remotePeer);
                Hilos::$cluster = new ClusterContext();
                Hilos::$cluster->registerClientLocation(new ClusterClientLocation('remote'));
                Hilos::$cluster->registerAgentSignalSink($remote);
                $remotePeer->onSignalReceived($incoming, $forwarded);
                $remote->drain();
                $incoming->write();
                self::assertSame('', $this->readBytes($returned));
                Hilos::$sr = $router;
                Hilos::$cluster = $cluster;
            }
            $client->write();
            self::assertSame([], $this->read($socket));
            new ActionReply(new DeliveryFlowAgent())->sendSuccess($action->acceptKey, $action->action, $action->requestId, null);
            $this->master->drain();
            $client->write();
            self::assertSame([[
                'type' => SignalConstants::ACTION_SUCCESS,
                'data' => ['action' => DeliveryFlowClient::PROOF_ACTION, 'requestId' => $requestId],
                'outcome' => 'success',
                'requestId' => $requestId,
            ]], $this->read($socket));
        } finally {
            Hilos::$cluster = $cluster;
            foreach ($links as [, $link, $reader]) {
                $link->close();
                socket_close($reader);
            }
        }
    }

    public function testAdditionalDestinationsCountOneDeduplicatedActionAddress(): void
    {
        Hilos::$sr = $router = new DeliveryFlowContributingRouter();
        [$client, $socket] = $this->connect();
        $subscription = $this->subscribe($client);
        $client->completeDelivery($subscription->data->page, $subscription->data->deliveryId);
        $router->actionDestinations = [
            new RemoteAgentDestination('remote', 'owner'),
            ...array_fill(0, 129, new RemoteAgentDestination('remote', 'owner')),
        ];

        $this->acceptProofAction($client, 'one-address');
        new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->master);
        self::assertSame(1, $router->actionRouteCalls);
        $client->write();
        self::assertSame([], $this->read($socket));

        $this->master->drain();
        $client->write();

        self::assertSame(1, $router->actionRouteCalls);
        self::assertSame([$this->transportActionError('one-address')], $this->read($socket));
    }

    /**
     * @param bool $handedOff Whether the ACTION leaves the RT turn before the IPC closes
     * @param bool $written Whether the IPC writer sends the bytes before it closes
     */
    #[TestWith([false, false], 'waiting behind RT')]
    #[TestWith([true, false], 'handed to the IPC writer before a physical write')]
    #[TestWith([true, true], 'written to IPC')]
    public function testWorkerActionRefusalStopsAtTheWriteTurn(bool $handedOff, bool $written): void
    {
        [$client, $socket] = $this->connect();
        [$neighbor, $neighborSocket] = $this->connect();
        $subscription = $this->subscribe($client);
        $client->completeDelivery($subscription->data->page, $subscription->data->deliveryId);
        [$link, $reader] = $this->connectSharedWorker($this->worker, $this->master->getAgentManagerDaemon(), new DeliveryFlowAgent());
        $this->worker->useWorkerAdmission = true;
        $stream = new RtSyncStreamChannel(static function (): void {}, static function (): void {}, static function (): void {});
        new ReflectionProperty(WorkerClient::class, 'rtSyncStream')->setValue($link, $stream);
        $waiting = new ReflectionProperty(WorkerClient::class, 'waitingInTurn');
        $requestId = 'worker-turn-action';
        try {
            $stream->send(new RtSyncCreatedSignalData(
                DeliveryFlowSessionRuntime::connections, $client->acceptKey, [StateHilosConnection::userId => 1],
            ));
            $this->acceptProofAction($client, $requestId);
            $this->master->drain();
            self::assertSame([DeliveryFlowAgent::AGENT_TYPE => 1], $waiting->getValue($link));
            self::assertFalse($link->hasPendingWrite());
            $client->write();
            self::assertSame([], $this->read($socket));

            if ($handedOff) {
                while ($stream->pump(new RtWorkBudget())) {
                }
                self::assertSame([], $waiting->getValue($link));
                self::assertTrue($link->hasPendingWrite());
                self::assertSame('', $this->readBytes($reader));
            }
            if ($written) {
                $link->write();
                $message = WorkerDTO::factoryWorkerDTO(trim($this->readBytes($reader)));
                self::assertInstanceOf(DaemonAgentMessageDTO::class, $message);
                self::assertSame($requestId, $message->signal->data->requestId);
            }
            $this->worker->dropClient($link);
            $this->master->drain();
            if (!$handedOff) {
                self::assertSame('', $this->readBytes($reader));
            }
            $client->write();
            $neighbor->write();
            self::assertSame($handedOff ? [] : [$this->transportActionError($requestId)], $this->read($socket));
            self::assertSame([], $this->read($neighborSocket));
        } finally {
            $link->close();
            socket_close($reader);
        }
    }

    public function testHeldActionRefusalDoesNotFollowAClosedSocket(): void
    {
        [$client] = $this->connect();
        $subscription = $this->subscribe($client);
        $client->completeDelivery($subscription->data->page, $subscription->data->deliveryId);
        $this->master->getAgentManagerDaemon()->started = false;
        $this->worker->awaiting = true;
        $this->acceptProofAction($client, 'before-reconnect');
        $this->master->drain();
        self::assertCount(1, $this->heldAgentFrames());

        $this->server->dropClient($client);
        [$replacement, $socket] = $this->connect();
        $this->worker->awaiting = false;
        $this->master->onAgentStartFailed(DeliveryFlowAgent::AGENT_TYPE, 'The fixture could not start the agent');
        $this->master->drain();
        $replacement->write();
        self::assertSame([], $this->read($socket));
        self::assertSame([], $this->heldAgentFrames());
    }

    public function testUnroutedActionWithoutRequestIdHasNoTransportReply(): void
    {
        [$client, $socket] = $this->connect();
        $client->acceptJson(json_encode([
            'type' => SignalTypeConstants::ACTION,
            'action' => DeliveryFlowClient::PROOF_ACTION,
        ], JSON_THROW_ON_ERROR));
        $this->master->drain();
        $client->write();
        self::assertSame([], $this->read($socket));
    }

    /**
     * @param DeliveryFlowClient $client Socket sending the fixture's registered action
     * @param string $requestId Browser correlation for this dispatch
     */
    private function acceptProofAction(DeliveryFlowClient $client, string $requestId): void
    {
        $client->acceptJson(json_encode([
            'type' => SignalTypeConstants::ACTION,
            'action' => DeliveryFlowClient::PROOF_ACTION,
            'requestId' => $requestId,
        ], JSON_THROW_ON_ERROR));
    }

    #[TestWith([false], 'confirmed at send')]
    #[TestWith([true], 'unsubscribed during the peer walk')]
    public function testActionProofIsCheckedBeforeThePeerQueueTakesOwnership(bool $unsubscribe): void
    {
        $previousRt = Hilos::$rt;
        $previousBrowser = Hilos::$browser;
        $router = Hilos::$sr;
        [$client] = $this->connect();
        [$peer, $link, $reader] = $this->connectPeer('socket', 'remote');
        Hilos::$browser = new PerInstanceRosterIdentityBrowser();
        Hilos::$rt = $this->sessionHandoffRuntime($client->acceptKey, 102);
        try {
            $request = $this->subscribe($client, params: ['id' => 1]);
            $deliveryId = $request->data->deliveryId;
            $identity = PageHandoffIdentity::current($client->acceptKey);
            self::assertNotNull($identity);
            $client->bindPageDeliveryIdentity($deliveryId, $identity);
            $client->completeDelivery('delivery', $deliveryId);
            $router->bindPageAgent($client->acceptKey, 'delivery', 'owner', null, 'remote');

            $proof = str_repeat('a', 64);
            $client->acceptJson(json_encode([
                'type' => SignalTypeConstants::ACTION,
                'action' => DeliveryFlowClient::PROOF_ACTION,
                'pageSubscriptionProof' => $proof,
                'requestId' => 'peer-proof-action',
            ], JSON_THROW_ON_ERROR));
            $dispatcher = SignalDispatcherFixture::owner($this->master);
            $dispatch = $dispatcher->createSignalDispatch($router->getNextQueuedSignal(), false, $this->worker, $this->server, null, null, $peer);
            while ($dispatch->hasWork() && $dispatch->physical === null) {
                $dispatcher->runSignalPortion($dispatch, 1);
            }
            self::assertNotNull($dispatch->physical);
            // Stop after the addressed peer lookup and before it invokes the send callback.
            $dispatcher->runSignalPortion($dispatch, 3);
            self::assertFalse($link->hasPendingWrite());
            if ($unsubscribe) {
                $client->acceptJson('{"type":"page_unsubscribe","page":"delivery"}');
            }
            $dispatcher->runSignalPortion($dispatch, 64);
            self::assertSame([], $this->worker->requests);

            [$forwarded] = $this->takePeerFrames($link, $reader, 1);
            self::assertInstanceOf(PeerSignalDTO::class, $forwarded);
            $serving = new DeliveryFlowMaster();
            $worker = new DeliveryFlowWorkerServer($serving->getAgentManagerDaemon());
            $serving->registerServer($worker);
            $serving->deliverSignalToAgent('owner', null, $forwarded->signal);
            self::assertCount(1, $worker->requests);
            $action = $worker->requests[0]->signal->data;
            self::assertInstanceOf(WebSocketActionSignalDTO::class, $action);
            self::assertSame('peer-proof-action', $action->requestId);
            self::assertSame($proof, $action->pageSubscriptionProof);
            self::assertSame($unsubscribe ? null : $deliveryId, $action->pageSubscriptionDeliveryId);
        } finally {
            Hilos::$sr = $router;
            Hilos::$rt = $previousRt;
            Hilos::$browser = $previousBrowser;
            $link->close();
            socket_close($reader);
        }
    }

    /** @param string $stage Progress of the outgoing action when its route ends */
    #[TestWith(['rejected'])]
    #[TestWith(['numbered'])]
    #[TestWith(['before offer with open RT'])]
    #[TestWith(['waiting behind RT'])]
    #[TestWith(['offered'])]
    #[TestWith(['reopened behind RT'])]
    #[TestWith(['reopened after offer'])]
    #[TestWith(['released between writers'])]
    #[TestWith(['writer failed after offer'])]
    public function testPeerActionRefusalStopsAtTheFirstWriterOffer(string $stage): void
    {
        [$client, $socket] = $this->connect(ClusterAcceptKey::compose('socket', str_repeat('a', ClusterAcceptKey::RANDOM_LENGTH)));
        [$neighbor, $neighborSocket] = $this->connect(ClusterAcceptKey::compose('socket', str_repeat('b', ClusterAcceptKey::RANDOM_LENGTH)));
        $subscription = $this->subscribe($client);
        $client->completeDelivery($subscription->data->page, $subscription->data->deliveryId);
        $destination = $stage === 'rejected' ? 'absent' : 'remote';
        Hilos::$sr->bindPageAgent($client->acceptKey, 'delivery', 'owner', null, $destination);

        [$peer, $link, $reader] = $this->connectPeer('socket', 'remote');
        [$remote, $incomingLink, $incomingSocket] = $this->connectPeer('remote', 'socket');
        $this->master->registerServer($peer);
        $peer->setRtSyncStreamWake(static function (): void {});
        $remote->setRtSyncStreamWake(static function (): void {});
        $cluster = Hilos::$cluster;
        $pair = [[$link, $reader], [$incomingLink, $incomingSocket]];
        try {
            $held = $this->installPeerSession($peer, $link, 'remote');
            $session = $held->session;
            $incoming = $this->installPeerSession($remote, $incomingLink, 'socket');
            $after = in_array($stage, ['rejected', 'numbered', 'offered'], true) ? 0 : 1;
            if ($after === 1) {
                $this->stagePeerActionRtPrefix($held, $link, $reader, $incomingLink, $incomingSocket, $client->acceptKey);
            }
            $beforeOffer = in_array($stage, ['numbered', 'before offer with open RT', 'reopened behind RT'], true);
            if ($stage === 'numbered') {
                $link->close();
                self::assertNull($held->writer());
            } elseif ($beforeOffer) {
                new ReflectionProperty(PeerLink::class, 'writeSteps')->setValue($link, 0);
            } elseif ($stage === 'writer failed after offer') {
                $this->failPeerActionOffer($session, PeerSignalDTO::class, handoff: true);
            }
            $requestId = 'peer-action';
            $this->acceptProofAction($client, $requestId);
            $this->master->drain();
            self::assertSame($stage === 'rejected' ? 0 : 1, $session->counters()->sent);
            self::assertSame($beforeOffer || $stage === 'rejected' ? 0 : 1, $session->writtenThrough());

            $client->write();
            $failure = [$this->transportActionError($requestId)];
            self::assertSame($stage === 'rejected' ? $failure : [], $this->read($socket));

            $sink = $this->createMock(AgentSignalSink::class);
            $delivered = [];
            $released = in_array($stage, ['reopened after offer', 'released between writers'], true);
            $sink->expects($released || $stage === 'offered' ? self::once() : self::never())
                ->method('deliverSignalToAgent')
                ->willReturnCallback(static function (string $type, ?string $index, SignalDTO $signal) use (&$delivered): void {
                    $delivered[] = [$type, $index, $signal->data->acceptKey, $signal->data->requestId];
                });
            Hilos::$cluster = new ClusterContext();
            Hilos::$cluster->registerAgentSignalSink($sink);
            if (in_array($stage, ['reopened behind RT', 'writer failed after offer'], true)) {
                if ($stage === 'writer failed after offer') {
                    self::assertNull($held->writer());
                } else {
                    $link->close();
                }
                [, $link, $reader] = $this->connectPeer('socket', 'remote', $peer);
                $pair[] = [$link, $reader];
                self::assertTrue($held->attachTo($link, 0));
                self::assertSame($held, $link->nodeSession());
                $beforeOffer = false;
            }
            if (!$beforeOffer && $stage !== 'rejected') {
                $line = $this->takePeerActionLine($link, $reader, $after, $client->acceptKey, $requestId, 1);
                $this->feedPeerWire($incomingLink, $incomingSocket, $line . "\n");
                self::assertSame(1, $session->writtenThrough());
                self::assertSame(1, $incoming->session->receivedThrough());
                self::assertSame(0, $incoming->rtSyncStream()->incomingCompletedThrough());
                $expectedDelivery = [['owner', null, $client->acceptKey, $requestId]];
                self::assertSame($stage === 'offered' ? $expectedDelivery : [], $delivered);
                self::assertFalse($session->hasReceipt(1));
                $receipt = PeerTestSession::drainWriter($incomingLink, $incomingSocket);
                self::assertInstanceOf(PeerSessionAckDTO::class, PeerDTO::fromWire(trim($receipt)));

                if ($stage === 'reopened after offer') {
                    $link->close();
                    $incomingLink->close();
                    [, $link, $reader] = $this->connectPeer('socket', 'remote', $peer);
                    [, $incomingLink, $incomingSocket] = $this->connectPeer('remote', 'socket', $remote);
                    $pair[] = [$link, $reader];
                    $pair[] = [$incomingLink, $incomingSocket];
                    new ReflectionProperty(PeerLink::class, 'writeSteps')->setValue($link, 0);
                    self::assertTrue($held->attachTo($link, 0));
                    self::assertTrue($incoming->attachTo($incomingLink, 0));
                    self::assertSame($incoming, $incomingLink->nodeSession());
                    self::assertSame(0, $session->counters()->resent);
                    $link->write();
                    self::assertSame($line, $this->takePeerActionLine($link, $reader, $after, $client->acceptKey, $requestId, 1));
                    self::assertSame(1, $session->counters()->resent);
                    $this->feedPeerWire($incomingLink, $incomingSocket, $line . "\n");
                    self::assertSame(1, $incoming->session->receivedThrough());
                    self::assertSame(0, $incoming->rtSyncStream()->incomingCompletedThrough());
                }
                $this->feedPeerWire($link, $reader, $receipt);
                self::assertTrue($session->hasReceipt(1));
                if ($stage === 'released between writers') {
                    $incomingLink->close();
                    self::assertNull($incoming->writer());
                }
                if ($released) {
                    $this->finishPeerActionRtPrefix($remote, $incoming);
                    self::assertSame($expectedDelivery, $delivered);
                }
            } else {
                self::assertSame(0, $incoming->session->receivedThrough());
            }

            Hilos::$cluster = $cluster;
            $session->end(PeerSessionEndReason::Silence);
            $peer->onTick();
            $this->master->drain();
            $client->write();
            $neighbor->write();
            self::assertSame($beforeOffer ? $failure : [], $this->read($socket));
            self::assertSame([], $this->read($neighborSocket));
            self::assertSame([], $this->worker->requests);
        } finally {
            Hilos::$cluster = $cluster;
            foreach ($pair as [$link, $reader]) {
                $link->close();
                socket_close($reader);
            }
        }
    }

    /** The first writer's offer still governs refusal when the session ends before replay. */
    public function testPeerActionSessionEndBeforeReplaySendsNoTransportRefusal(): void
    {
        [$client, $socket] = $this->connect(ClusterAcceptKey::compose('socket', str_repeat('a', ClusterAcceptKey::RANDOM_LENGTH)));
        [$neighbor, $neighborSocket] = $this->connect(ClusterAcceptKey::compose('socket', str_repeat('b', ClusterAcceptKey::RANDOM_LENGTH)));
        $subscription = $this->subscribe($client);
        $client->completeDelivery($subscription->data->page, $subscription->data->deliveryId);
        Hilos::$sr->bindPageAgent($client->acceptKey, DeliveryFlowPage::PAGE, 'owner', null, 'remote');

        [$peer, $link, $reader] = $this->connectPeer('socket', 'remote');
        $this->master->registerServer($peer);
        $links = [[$link, $reader]];
        try {
            $held = $this->installPeerSession($peer, $link, 'remote');
            $session = $held->session;
            $requestId = 'peer-action-before-replay';
            $this->acceptProofAction($client, $requestId);
            $this->master->drain();
            self::assertSame(1, $session->writtenThrough());
            $this->takePeerActionLine($link, $reader, 0, $client->acceptKey, $requestId, 1);
            self::assertFalse($session->hasReceipt(1));

            $link->close();
            self::assertNull($held->writer());
            [, $replacement, $replacementReader] = $this->connectPeer('socket', 'remote', $peer);
            $links[] = [$replacement, $replacementReader];
            // Hold the replacement's write turn until the session ends.
            new ReflectionProperty(PeerLink::class, 'writeSteps')->setValue($replacement, 0);
            self::assertTrue($held->attachTo($replacement, 0));
            self::assertSame($held, $replacement->nodeSession());
            self::assertSame($replacement, $held->writer());
            self::assertTrue($replacement->hasPendingWrite());
            self::assertSame(0, $session->counters()->resent);

            $session->end(PeerSessionEndReason::Silence);
            $peer->onTick();
            $this->master->drain();
            self::assertSame(PeerSessionEndReason::Silence, $session->endReason());
            self::assertFalse($session->hasReceipt(1));
            self::assertSame(0, $session->counters()->resent);
            $client->write();
            $neighbor->write();
            self::assertSame([], $this->read($socket));
            self::assertSame([], $this->read($neighborSocket));
            self::assertSame([], $this->worker->requests);
        } finally {
            foreach ($links as [$link, $reader]) {
                $link->close();
                socket_close($reader);
            }
        }
    }

    /**
     * @param PeerServer $server Server owning the session cleanup work
     * @param PeerLink $link Authenticated test transport
     * @param string $nodeId Address of the other endpoint
     * @param string $id Negotiated id of this generation
     * @return PeerNodeSession Session with the server's control and RT cleanup owners
     */
    private function installPeerSession(PeerServer $server, PeerLink $link, string $nodeId, string $id = '0000000000000001'): PeerNodeSession
    {
        $plan = PeerSessionPlan::fresh($id);
        self::assertTrue(new ReflectionMethod(PeerServer::class, 'applySession')->invoke($server, $link, $nodeId, 'start', $plan));
        $session = $link->nodeSession();
        self::assertNotNull($session);
        return $session;
    }

    /**
     * @param PeerNodeSession $sender Session taking the RT position ahead of an action
     * @param PeerLink $writer Sender's writer
     * @param Socket $output Socket draining the writer
     * @param PeerLink $reader Receiving peer which leaves RT work open
     * @param Socket $input Socket feeding that reader
     * @param string $acceptKey Connection row used in the ordinary RT write
     */
    private function stagePeerActionRtPrefix(
        PeerNodeSession $sender, PeerLink $writer, Socket $output, PeerLink $reader, Socket $input, string $acceptKey,
    ): void {
        $stream = $sender->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData(
            DeliveryFlowSessionRuntime::connections, $acceptKey, [StateHilosConnection::userId => 1],
        ), $reader->remoteIdentity()->nodeId);
        while ($stream->pump(new RtWorkBudget())) {
        }
        $this->feedPeerWire($reader, $input, PeerTestSession::drainWriter($writer, $output));
        $incoming = $reader->nodeSession()->rtSyncStream();
        self::assertTrue($incoming->isReading());
        self::assertSame(0, $incoming->incomingCompletedThrough());
    }

    /**
     * @param PeerServer $reader Receiving master which owns the action hold
     * @param PeerNodeSession $session Exact session with the still-open RT position
     */
    private function finishPeerActionRtPrefix(PeerServer $reader, PeerNodeSession $session): void
    {
        $stream = $session->rtSyncStream();
        while ($stream->pump(new RtWorkBudget())) {
        }
        self::assertSame(1, $stream->incomingCompletedThrough());
        $reader->onTick();
    }

    /**
     * @param PeerLink $reader Actual peer parser for the receiving session
     * @param Socket $input Socket feeding that parser
     * @param string $bytes Original serialized peer frames
     */
    private function feedPeerWire(PeerLink $reader, Socket $input, string $bytes): void
    {
        self::assertNotSame('', $bytes);
        self::assertSame(strlen($bytes), socket_write($input, $bytes));
        $reader->read();
    }

    /**
     * @param PeerLink $link Writer carrying the original action
     * @param Socket $socket Peer socket draining the wire
     * @param int $after Preceding RT position
     * @param string $acceptKey Original browser address
     * @param string $requestId Original browser correlation
     * @param int $sequence Position taken on this hop
     * @param bool $relay Whether placement forwarded the action
     * @param bool $refusal Whether the original route granted the right to refuse
     * @return string Original action wire line with its transport coordinates
     */
    private function takePeerActionLine(
        PeerLink $link, Socket $socket, int $after, string $acceptKey, string $requestId, int $sequence, bool $relay = false, bool $refusal = true,
    ): string {
        $lines = explode("\n", trim(PeerTestSession::drainWriter($link, $socket)));
        $actions = array_values(array_filter($lines, static fn (string $line): bool => PeerDTO::fromWire($line) instanceof PeerSignalDTO));
        self::assertCount(1, $actions);
        [$line] = $actions;
        $wire = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($sequence, $wire[PeerSessionWire::FIELD_SEQUENCE]);
        self::assertSame($after, $wire[PeerSessionWire::FIELD_AFTER]);
        $frame = PeerDTO::fromWire($line);
        self::assertSame($relay, $frame->placementRecoveryRelay);
        self::assertSame($refusal, $frame->actionRefusalAllowed);
        self::assertSame($acceptKey, $frame->signal->data->acceptKey);
        self::assertSame($requestId, $frame->signal->data->requestId);
        return $line;
    }

    /**
     * @param PeerSession $session Session whose output port fails during admission
     * @param class-string<PeerDTO> $type Frame whose first offer reaches the failing port
     * @param bool $handoff Whether the writer takes the frame before the port reports failure
     */
    private function failPeerActionOffer(PeerSession $session, string $type, bool $handoff): void
    {
        $port = new ReflectionProperty(PeerSession::class, 'offer');
        $offer = $port->getValue($session);
        $port->setValue($session, static function (
            PeerSession $session, int $first, int $last, int $bytes, bool $paced, ?PeerPayloadSpan $span,
        ) use ($port, $offer, $type, $handoff): void {
            if ($span === null || !PeerDTO::fromWire($span->payload(0)) instanceof $type) {
                $offer($session, $first, $last, $bytes, $paced, $span);
                return;
            }
            $port->setValue($session, $offer);
            if ($handoff) {
                $offer($session, $first, $last, $bytes, $paced, $span);
            }
            throw new InvalidArgumentException('Action output port failed');
        });
    }

    /** @param string $failure Stage at which the receiving node proves non-delivery */
    #[TestWith(['no worker transport'])]
    #[TestWith(['immediate start'])]
    #[TestWith(['held start'])]
    #[TestWith(['hold moved'])]
    #[TestWith(['worker admission'])]
    #[TestWith(['origin session ended'])]
    public function testPeerActionRefusalReturnsToTheOriginalSocket(string $failure): void
    {
        [$client, $socket] = $this->connect(ClusterAcceptKey::compose('socket', str_repeat('a', ClusterAcceptKey::RANDOM_LENGTH)));
        [$neighbor, $neighborSocket] = $this->connect(ClusterAcceptKey::compose('socket', str_repeat('b', ClusterAcceptKey::RANDOM_LENGTH)));
        $subscription = $this->subscribe($client);
        $client->completeDelivery($subscription->data->page, $subscription->data->deliveryId);
        $router = Hilos::$sr;
        $cluster = Hilos::$cluster;
        [$socketPeer, $socketLink, $outgoing] = $this->connectPeer('socket', 'remote', logicalSession: true);
        [$servingPeer, $servingLink, $incoming] = $this->connectPeer('remote', 'socket', logicalSession: true);
        $replacement = null;
        $replacementReader = null;
        try {
            $this->master->registerServer($socketPeer);
            $router->bindPageAgent($client->acceptKey, 'delivery', 'owner', null, 'remote');
            $this->acceptProofAction($client, 'peer-refusal');
            $this->master->drain();
            [$forwarded] = $this->takePeerFrames($socketLink, $outgoing, 1);
            self::assertInstanceOf(PeerSignalDTO::class, $forwarded);
            self::assertTrue($forwarded->actionRefusalAllowed);
            self::assertSame([], $this->worker->requests);

            $serving = new DeliveryFlowMaster();
            $serving->registerServer($servingPeer);
            $agents = $serving->getAgentManagerDaemon();
            self::assertInstanceOf(DeliveryFlowAgentManagerDaemon::class, $agents);
            $worker = new DeliveryFlowWorkerServer($agents);
            if ($failure !== 'no worker transport') {
                $agents->started = $failure === 'worker admission';
                $worker->refuseStart = $failure === 'immediate start';
                $worker->awaiting = in_array($failure, ['held start', 'hold moved', 'origin session ended'], true);
                $worker->useWorkerAdmission = $failure === 'worker admission';
                $serving->registerServer($worker);
            }
            Hilos::$cluster = new ClusterContext();
            Hilos::$cluster->registerClientLocation(new ClusterClientLocation('remote'));
            Hilos::$cluster->registerAgentSignalSink($serving);
            $servingPeer->onSignalReceived($servingLink, $forwarded);
            $serving->drain();
            if ($worker->awaiting) {
                self::assertCount(1, $this->heldAgentFrames($serving));
                self::assertFalse($servingLink->hasPendingWrite());
                $worker->awaiting = false;
                if ($failure === 'origin session ended') {
                    $servingLink->nodeSession()->session->end(PeerSessionEndReason::Left);
                    [, $replacement, $replacementReader] = $this->connectPeer('remote', 'socket', $servingPeer, logicalSession: true);
                }
                if ($failure === 'hold moved') {
                    $placement = $this->createStub(WorkerPlacement::class);
                    $placement->method('locate')->willReturn(AgentLocation::onNode('another'));
                    Hilos::$cluster->registerWorkerPlacement($placement);
                    $serving->onAgentStarted('owner');
                } else {
                    $serving->onAgentStartFailed('owner', 'The fixture could not start the agent');
                }
                $serving->drain();
            }
            self::assertSame([], $this->heldAgentFrames($serving));
            self::assertSame([], $worker->requests);
            if ($replacement !== null) {
                $replacement->write();
                self::assertSame('', new PlainSocketTransport($replacementReader)->read(65536));
                $client->write();
                $neighbor->write();
                self::assertSame([], $this->read($socket));
                self::assertSame([], $this->read($neighborSocket));
                return;
            }
            [$returned] = $this->takePeerFrames($servingLink, $incoming, 1);
            self::assertInstanceOf(PeerClientSignalDTO::class, $returned);
            self::assertSame($client->acceptKey, $returned->acceptKey);

            Hilos::$sr = $router;
            Hilos::$cluster = new ClusterContext();
            Hilos::$cluster->registerClientSignalSink($this->master);
            $socketPeer->onClientSignalReceived($socketLink, $returned);
            $this->master->drain();
            $client->write();
            $neighbor->write();
            self::assertSame([[
                'type' => SignalConstants::ACTION_ERROR,
                'data' => [
                    'action' => DeliveryFlowClient::PROOF_ACTION,
                    'reason' => 'Сейчас это действие недоступно, попробуйте позже',
                    'requestId' => 'peer-refusal',
                ],
                'outcome' => 'fail',
                'requestId' => 'peer-refusal',
            ]], $this->read($socket));
            self::assertSame([], $this->read($neighborSocket));
        } finally {
            Hilos::$sr = $router;
            Hilos::$cluster = $cluster;
            $replacement?->close();
            if ($replacementReader !== null) {
                socket_close($replacementReader);
            }
            $socketLink->close();
            $servingLink->close();
            socket_close($outgoing);
            socket_close($incoming);
        }
    }

    /** @param string $stage Outgoing relay position when its destination session ends */
    #[TestWith(['before offer with open RT'])]
    #[TestWith(['numbered'])]
    #[TestWith(['offered'])]
    #[TestWith(['relay writer failed after offer'])]
    #[TestWith(['origin session ended'])]
    #[TestWith(['origin writer closed'])]
    #[TestWith(['origin writer replaced'])]
    #[TestWith(['full return window'])]
    #[TestWith(['return writer failed before offer'])]
    #[TestWith(['legacy peer'])]
    public function testHeldActionRelayRefusalStopsAtTheFirstWriterOffer(string $stage): void
    {
        [$client, $socket] = $this->connect(ClusterAcceptKey::compose('socket', str_repeat('a', ClusterAcceptKey::RANDOM_LENGTH)));
        [$neighbor, $neighborSocket] = $this->connect(ClusterAcceptKey::compose('socket', str_repeat('b', ClusterAcceptKey::RANDOM_LENGTH)));
        $subscription = $this->subscribe($client);
        $client->completeDelivery($subscription->data->page, $subscription->data->deliveryId);
        $router = Hilos::$sr;
        $cluster = Hilos::$cluster;
        [$socketPeer, $socketLink, $outgoing] = $this->connectPeer('socket', 'relay', logicalSession: true);
        [$relayPeer, $originLink, $returns] = $this->connectPeer('relay', 'socket');
        [, $nextLink, $nextReader] = $this->connectPeer('relay', 'remote', $relayPeer);
        [$remote, $remoteLink, $remoteSocket] = $this->connectPeer('remote', 'relay', logicalSession: true);
        $pairs = [[$socketLink, $outgoing], [$originLink, $returns], [$nextLink, $nextReader], [$remoteLink, $remoteSocket]];
        $requestId = 'relayed-action';
        try {
            $this->master->registerServer($socketPeer);
            $socketPeer->setRtSyncStreamWake(static function (): void {});
            $relayPeer->setRtSyncStreamWake(static function (): void {});
            $remote->setRtSyncStreamWake(static function (): void {});
            $router->bindPageAgent($client->acceptKey, 'delivery', 'owner', null, 'relay');
            $sender = $socketLink->nodeSession();
            $origin = $this->installPeerSession($relayPeer, $originLink, 'socket');
            $this->stagePeerActionRtPrefix($sender, $socketLink, $outgoing, $originLink, $returns, $client->acceptKey);
            $this->acceptProofAction($client, $requestId);
            $this->master->drain();
            self::assertSame(1, $sender->session->writtenThrough());
            $line = $this->takePeerActionLine($socketLink, $outgoing, 1, $client->acceptKey, $requestId, 1);

            $relay = new DeliveryFlowMaster();
            $relay->registerServer(new DeliveryFlowWorkerServer());
            $relay->registerServer($relayPeer);
            $target = $this->installPeerSession($relayPeer, $nextLink, 'remote');
            $placement = $this->beginRelayRecovery();
            Hilos::$cluster->registerClientLocation(new ClusterClientLocation('relay'));
            Hilos::$cluster->registerAgentSignalSink($relay);
            if ($stage === 'legacy peer') {
                $wire = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                unset($wire[PeerSignalDTO::FIELD_ACTION_REFUSAL_ALLOWED]);
                $line = json_encode($wire, JSON_THROW_ON_ERROR);
            }
            $this->feedPeerWire($originLink, $returns, $line . "\n");
            self::assertSame(1, $origin->session->receivedThrough());
            self::assertSame(0, $origin->rtSyncStream()->incomingCompletedThrough());
            self::assertFalse($sender->session->hasReceipt(1));
            $this->feedPeerWire($socketLink, $outgoing, PeerTestSession::drainWriter($originLink, $returns));
            self::assertTrue($sender->session->hasReceipt(1));
            $relay->drain();
            self::assertSame([], $this->heldAgentFrames($relay));

            $originLink->close();
            self::assertNull($origin->writer());
            [, $originLink, $returns] = $this->connectPeer('relay', 'socket', $relayPeer);
            $pairs[] = [$originLink, $returns];
            self::assertTrue($origin->attachTo($originLink, 0));
            $this->finishPeerActionRtPrefix($relayPeer, $origin);
            $relay->drain();
            $parked = $this->heldAgentFrames($relay);
            self::assertCount(1, $parked);
            $source = $parked[0]->signal->signalSource;
            self::assertInstanceOf(PeerActionRequestSource::class, $source);
            self::assertSame($stage !== 'legacy peer', $source->refusalAllowed);
            self::assertSame($stage === 'legacy peer' ? null : $origin, $source->origin);
            self::assertSame($requestId, $parked[0]->signal->data->requestId);
            self::assertSame($client->acceptKey, $parked[0]->signal->data->acceptKey);
            PeerTestSession::drainWriter($originLink, $returns);
            while ($origin->rtSyncStream()->pump(new RtWorkBudget())) {
            }
            PeerTestSession::drainWriter($originLink, $returns);
            self::assertFalse($origin->rtSyncStream()->hasPendingAnswer());

            $offered = in_array($stage, ['offered', 'relay writer failed after offer'], true);
            $this->stagePeerActionRtPrefix($target, $nextLink, $nextReader, $remoteLink, $remoteSocket, $client->acceptKey);
            if ($stage === 'numbered') {
                $nextLink->close();
                self::assertNull($target->writer());
            } elseif (!$offered) {
                new ReflectionProperty(PeerLink::class, 'writeSteps')->setValue($nextLink, 0);
            } elseif ($stage === 'relay writer failed after offer') {
                $this->failPeerActionOffer($target->session, PeerSignalDTO::class, handoff: true);
            }
            $order = new PlacementId('socket', 1, 2);
            $record = new PlacementRecord('owner', null, 'remote', PlacementState::Started, placementId: $order, workerStarted: true);
            PlacementTopicsFixture::receiveView($placement, 'socket', new PlacementView(
                'socket', ['remote' => [new PeerPlacedAgentEntry('owner', null)]], new PlacementSnapshot('socket', 1, 2, [$record]),
            ));
            $relay->drain();
            self::assertSame([], $this->heldAgentFrames($relay));
            self::assertSame(1, $target->session->counters()->sent);
            self::assertSame($offered ? 1 : 0, $target->session->writtenThrough());
            self::assertFalse($originLink->hasPendingWrite());
            self::assertFalse($origin->hasKnownActionRefusal());
            if ($offered) {
                if ($stage === 'relay writer failed after offer') {
                    self::assertNull($target->writer());
                    [, $nextLink, $nextReader] = $this->connectPeer('relay', 'remote', $relayPeer);
                    $pairs[] = [$nextLink, $nextReader];
                    self::assertTrue($target->attachTo($nextLink, 0));
                    self::assertSame($target, $nextLink->nodeSession());
                }
                $line = $this->takePeerActionLine($nextLink, $nextReader, 1, $client->acceptKey, $requestId, 1, relay: true);
                $relayCluster = Hilos::$cluster;
                $sink = $this->createMock(AgentSignalSink::class);
                $sink->expects(self::never())->method('deliverSignalToAgent');
                Hilos::$cluster = new ClusterContext();
                Hilos::$cluster->registerAgentSignalSink($sink);
                try {
                    $this->feedPeerWire($remoteLink, $remoteSocket, $line . "\n");
                } finally {
                    Hilos::$cluster = $relayCluster;
                }
                self::assertSame(1, $remoteLink->nodeSession()->session->receivedThrough());
                self::assertSame(0, $remoteLink->nodeSession()->rtSyncStream()->incomingCompletedThrough());
                self::assertFalse($target->session->hasReceipt(1));
            }

            $nextLink->close();
            self::assertNull($target->writer());
            self::assertNull($target->session->endReason());
            self::assertSame($offered ? 1 : 0, $target->session->writtenThrough());
            $relayPeer->prepareShutdown();
            $relayPeer->onTick();
            self::assertSame([], $this->takePeerClientSignalLines($originLink, $returns));
            self::assertFalse($originLink->hasPendingWrite());
            self::assertFalse($origin->rtSyncStream()->hasPendingAnswer());
            self::assertTrue($relayPeer->isReadyToShutdown());
            if ($origin->session->writtenThrough() > 0) {
                $origin->session->receive(PeerSessionEnvelope::acknowledgement($origin->session->writtenThrough()));
            }
            if ($stage === 'full return window') {
                // This fixture drives partial writes and drains the socket directly.
                $originLink->detachEventLoop();
                $this->fillRelayReturnWindow($relayPeer, $originLink, $returns);
            }
            for ($step = 0; $step < PeerCleanup::STEPS_PER_TURN; ++$step) {
                $relayPeer->discardPeerData(static fn (): bool => false);
            }
            $returnPosition = $origin->session->nextPosition();
            $target->session->end(PeerSessionEndReason::Silence);
            $relayPeer->onTick();
            $owed = !$offered && $stage !== 'legacy peer';
            self::assertSame([], $this->takePeerClientSignalLines($originLink, $returns));
            self::assertSame($owed, $origin->hasKnownActionRefusal());
            if ($owed) {
                self::assertFalse($relayPeer->isReadyToShutdown());
            }

            if ($stage === 'origin session ended') {
                $origin->session->end(PeerSessionEndReason::Left);
                self::assertTrue($relayPeer->isReadyToShutdown());
                [, $originLink, $returns] = $this->connectPeer('relay', 'socket', $relayPeer);
                $pairs[] = [$originLink, $returns];
                self::assertNotSame($origin, $this->installPeerSession($relayPeer, $originLink, 'socket', '0000000000000002'));
            }
            if ($stage === 'origin writer closed' || $stage === 'origin writer replaced') {
                $originLink->close();
                self::assertNull($origin->writer());
                self::assertTrue($relayPeer->isReadyToShutdown());
                if ($stage === 'origin writer replaced') {
                    [, $originLink, $returns] = $this->connectPeer('relay', 'socket', $relayPeer);
                    $pairs[] = [$originLink, $returns];
                    self::assertTrue($origin->attachTo($originLink, $origin->session->writtenThrough()));
                    self::assertSame($origin, $originLink->nodeSession());
                    self::assertTrue($origin->hasKnownActionRefusal());
                    self::assertFalse($relayPeer->isReadyToShutdown());
                }
            }

            $refused = $owed && !in_array($stage, ['origin session ended', 'origin writer closed'], true);
            $relayPeer->onTick();
            if ($stage !== 'origin writer closed') {
                self::assertSame([], $this->takePeerClientSignalLines($originLink, $returns));
            }
            if ($refused) {
                self::assertTrue($origin->hasKnownActionRefusal());
            }
            self::assertSame(!$refused, $relayPeer->isReadyToShutdown());
            if ($stage === 'return writer failed before offer') {
                $this->failPeerActionOffer($origin->session, PeerClientSignalDTO::class, handoff: false);
            }
            $relay->drain();

            if ($stage === 'full return window') {
                self::assertSame($returnPosition + 1, $origin->session->nextPosition());
                self::assertSame($returnPosition - 1, $origin->session->admittedThrough());
                self::assertSame($returnPosition - 1, $origin->session->writtenThrough());
                self::assertFalse($originLink->hasPendingWrite());
                self::assertTrue($origin->hasKnownActionRefusal());
                self::assertFalse($relayPeer->isReadyToShutdown());
                $origin->session->receive(PeerSessionEnvelope::acknowledgement($returnPosition - 1));
            }
            if ($stage === 'return writer failed before offer') {
                self::assertNull($origin->writer());
                self::assertSame($returnPosition + 1, $origin->session->nextPosition());
                self::assertSame($returnPosition - 1, $origin->session->writtenThrough());
                self::assertTrue($relayPeer->isReadyToShutdown());
                [, $originLink, $returns] = $this->connectPeer('relay', 'socket', $relayPeer);
                $pairs[] = [$originLink, $returns];
                new ReflectionProperty(PeerLink::class, 'writeSteps')->setValue($originLink, 0);
                self::assertTrue($origin->attachTo($originLink, $returnPosition - 1));
                self::assertTrue($origin->hasKnownActionRefusal());
                self::assertFalse($relayPeer->isReadyToShutdown());
                $originLink->write();
            }

            $actionReplies = $stage === 'origin writer closed' ? [] : $this->takePeerClientSignalLines($originLink, $returns);
            self::assertCount($refused ? 1 : 0, $actionReplies);
            if ($origin->writer() !== null) {
                self::assertFalse($origin->hasKnownActionRefusal());
            }
            self::assertTrue($relayPeer->isReadyToShutdown());
            if ($refused) {
                [$line] = $actionReplies;
                self::assertSame($returnPosition, json_decode($line, true, flags: JSON_THROW_ON_ERROR)[PeerSessionWire::FIELD_SEQUENCE]);
                self::assertSame($returnPosition, $origin->session->writtenThrough());
                $returned = PeerDTO::fromWire($line);
                self::assertSame($client->acceptKey, $returned->acceptKey);
                Hilos::$cluster = new ClusterContext();
                Hilos::$cluster->registerClientSignalSink($this->master);
                $socketPeer->onClientSignalReceived($socketLink, $returned);
            }
            Hilos::$sr = $router;
            $this->master->drain();
            $client->write();
            $neighbor->write();
            self::assertSame($refused ? [$this->transportActionError($requestId)] : [], $this->read($socket));
            self::assertSame([], $this->read($neighborSocket));
        } finally {
            Hilos::$sr = $router;
            Hilos::$cluster = $cluster;
            foreach ($pairs as [$link, $reader]) {
                $link->close();
                socket_close($reader);
            }
        }
    }

    /**
     * @param PeerLink $link Relay's writer to the original socket node
     * @param Socket $reader Socket draining replies and independent transport traffic
     * @return list<string> Serialized browser frames with their original peer positions
     */
    private function takePeerClientSignalLines(PeerLink $link, Socket $reader): array
    {
        $bytes = PeerTestSession::drainWriter($link, $reader);
        $frames = $bytes === '' ? [] : explode("\n", trim($bytes));
        return array_values(array_filter(
            $frames, static fn (string $line): bool => PeerDTO::fromWire($line) instanceof PeerClientSignalDTO,
        ));
    }

    /**
     * @param PeerServer $relay Sender of the control frames
     * @param PeerLink $link Original session's physical writer
     * @param Socket $reader Receiver that drains the bytes before acknowledging them
     */
    private function fillRelayReturnWindow(PeerServer $relay, PeerLink $link, Socket $reader): void
    {
        $nodeSession = $link->nodeSession();
        $session = $nodeSession->session;
        if ($session->writtenThrough() > 0) {
            $session->receive(PeerSessionEnvelope::acknowledgement($session->writtenThrough()));
        }
        $fact = static fn (string $value): PeerDbSyncDTO => new PeerDbSyncDTO('relay', SignalTypeConstants::DB_SYNC_UPDATED, new SignalDTO(
            new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::DB_SYNC_UPDATED),
            new SignalName(SignalConstants::DB_SYNC_UPDATED), new DbSyncUpdatedSignalData('products', '1', ['description' => $value]),
        ));
        $parts = 128;
        $size = intdiv(PeerSession::RESEND_LIMIT_BYTES, $parts);
        $empty = $fact('');
        $packedEmpty = PeerSessionWire::packAfter($empty->toJson(), $empty->frameDelivery(), $nodeSession->outgoingRtRevision());
        $frame = $fact(str_repeat('x', $size - strlen($packedEmpty)));
        $first = $session->nextPosition();
        for ($position = 0; $position < $parts; ++$position) {
            self::assertTrue($relay->sendToNode('socket', $frame));
            $bytes = '';
            while ($link->hasPendingWrite()) {
                $link->write();
                $chunk = $this->readBytes($reader);
                self::assertNotSame('', $chunk);
                $bytes .= $chunk;
            }
            self::assertSame($first + $position, $session->writtenThrough());
            $lines = explode("\n", trim($bytes));
            self::assertCount(1, $lines);
            self::assertInstanceOf(PeerDbSyncDTO::class, PeerDTO::fromWire($lines[0]));
        }
        self::assertSame($session->counters()->sent, $session->writtenThrough());
    }

    /**
     * @param string $requestId Browser correlation carried by the transport refusal
     * @return array<string, mixed> Complete browser envelope for an undelivered action
     */
    private function transportActionError(string $requestId, string $action = DeliveryFlowClient::PROOF_ACTION): array
    {
        return [
            'type' => SignalConstants::ACTION_ERROR,
            'data' => [
                'action' => $action,
                'reason' => 'Сейчас это действие недоступно, попробуйте позже',
                'requestId' => $requestId,
            ],
            'outcome' => 'fail',
            'requestId' => $requestId,
        ];
    }

    /** @return iterable<string, array{bool}> The new request on either side of a start report */
    public static function startQueueStates(): iterable
    {
        yield 'parked' => [false];
        yield 'released' => [true];
    }

    #[DataProvider('startQueueStates')]
    public function testStalePeerRecoveryCannotRemoveTheNewStartQueueRequest(bool $released): void
    {
        [$client] = $this->connect();
        $this->subscribe($client, params: ['id' => 1]);
        $agents = new ReflectionProperty(DaemonManager::class, 'agentManagerDaemon')->getValue($this->master);
        $agents->started = false;
        $this->worker->awaiting = true;
        $client->acceptJson('{"type":"page_subscribe","page":"delivery","params":{"id":2}}');
        $this->master->drain();
        if ($released) {
            $this->master->onAgentStarted('owner');
        }
        $queue = $this->heldAgentFrames(released: $released);
        self::assertCount(1, $queue);
        $ledger = $this->pending();
        $this->deliver($this->recovery($client, ['id' => 1]), $client, peer: true);
        self::assertSame($queue, $this->heldAgentFrames(released: $released));
        self::assertSame($ledger, $this->pending());
        if (!$released) {
            $this->master->onAgentStarted('owner');
        }
        $agents->started = true;
        $this->worker->requests = [];
        $this->master->drain();
        self::assertCount(1, $this->worker->requests);
        self::assertSame($queue[0]->signal->data->deliveryId, $this->worker->requests[0]->signal->data->deliveryId);
    }

    #[DataProvider('paths')]
    public function testMatchingRecoveryDiscardsItsBufferBeforeControlAndAllowsTheSameSocketToSubscribe(bool $peer): void
    {
        [$client, $socket] = $this->connect();
        $request = $this->subscribe($client, params: ['id' => 1, 'options' => ['a' => true, 'b' => [1, '2']]]);
        $client->sendFrame('{"type":"own_state","data":{"incomplete":true}}');
        $control = $this->recovery($client, ['options' => ['b' => [1, '2'], 'a' => true], 'id' => 1]);
        if ($peer) {
            $this->deliver($control, $client, peer: true);
        } else {
            Hilos::$sr->queueSignal($control->signalSource, $control->signalType, $control->signalName, $control->data);
            $this->master->drain();
        }
        self::assertFalse($client->isDeliveryPending('delivery', $request->data->deliveryId));
        self::assertSame([], $this->pending());
        $client->write();
        $frames = $this->read($socket);
        self::assertCount(1, $frames);
        self::assertSame('page_resubscribe', $frames[0]['type']);
        $new = $this->subscribe($client, params: $request->data->params);
        $this->handle($new);
        foreach ($this->takeSignals() as $signal) {
            $this->deliver($signal, $client, $peer);
        }
        $client->write();
        self::assertCount(1, $this->read($socket));
        self::assertSame([], $this->pending());
    }

    #[DataProvider('paths')]
    public function testRecoveryStillReachesCompletedAndSyntheticPagesWithoutAPendingToken(bool $peer): void
    {
        [$client, $socket] = $this->connect();
        $request = $this->subscribe($client, params: ['id' => 1]);
        $this->handle($request);
        foreach ($this->takeSignals() as $signal) {
            $this->deliver($signal, $client, $peer);
        }
        $client->write();
        self::assertCount(1, $this->read($socket));
        self::assertSame([], $this->pending());
        $this->deliver($this->recovery($client, ['id' => 1]), $client, $peer);
        $client->write();
        self::assertSame([['type' => 'page_resubscribe', 'data' => ['page' => 'delivery', 'params' => ['id' => 1]]]], $this->read($socket));
        [$synthetic, $syntheticSocket] = $this->connect();
        $this->deliver($this->recovery($synthetic, []), $synthetic, $peer);
        $synthetic->write();
        self::assertSame([['type' => 'page_resubscribe', 'data' => ['page' => 'delivery', 'params' => []]]], $this->read($syntheticSocket));
    }

    /** @param array<string, mixed> $params Recovery identity */
    private function recovery(DeliveryFlowClient $client, array $params): SignalDTO
    {
        return new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::PAGE_RESUBSCRIBE),
            new WebSocketSignalData(new PageResubscribeSignalData('delivery', $params), targetAcceptKey: $client->acceptKey));
    }

    /**
     * @param DeliveryFlowClient $client Socket parsing an ordinary update
     * @param string $filter Refinement applied by the local router before dispatch
     * @return SignalDTO Prepared update whose completion can still be controlled
     */
    private function prepareRelayRefinement(DeliveryFlowClient $client, string $filter): SignalDTO
    {
        $request = $this->acceptUpdate($client, ['filter' => $filter]);
        foreach ($this->master->prepareSignalDispatch(
            SignalDispatcherFixture::direct($request), false, $this->worker, $this->server, null,
        ) as $_) {
        }

        return $request;
    }

    /**
     * @param DeliveryFlowClient $client Socket with an answered opening
     * @param Socket $socket Browser's end of the writer
     * @param DeliveryFlowRouter $router Socket master's live registration
     * @param ?Closure(): void $beforeStop Socket work to admit before the worker stop arrives
     * @return PeerNodeSession Session supporting the packed browser-only control
     */
    private function packOrdinaryWorkerStop(
        DeliveryFlowClient $client, Socket $socket, DeliveryFlowRouter $router, ?Closure $beforeStop = null,
    ): PeerNodeSession {
        [$socketPeer, $outgoing, $sent] = $this->connectPeer('socket', 'stop', logicalSession: true);
        [$stopPeer, $returning, $returns] = $this->connectPeer('stop', 'socket', logicalSession: true);
        $cluster = Hilos::$cluster;
        try {
            $socketCluster = Hilos::$cluster = new ClusterContext();
            $socketCluster->registerClientSignalSink($this->master);
            $this->master->registerServer($socketPeer);
            $request = $this->prepareRelayRefinement($client, 'before-stop');
            $deliveryId = $request->data->deliveryId;
            $this->master->route($request, new RemoteAgentDestination('stop', 'owner'), $this->worker, $socketPeer);
            $admission = $client->pageReturnAdmission($deliveryId);
            self::assertNotNull($admission);

            $serving = new DeliveryFlowMaster();
            $worker = new DeliveryFlowWorkerServer();
            $serving->registerServer($worker);
            $serving->registerServer($stopPeer);
            Hilos::$cluster = new ClusterContext();
            $this->registerPagePeer(Hilos::$cluster, $serving, 'stop', $client->acceptKey);
            $this->feedPeerWire($returning, $returns, PeerTestSession::drainWriter($outgoing, $sent));
            $serving->drain();
            self::assertCount(1, $worker->requests);
            $serving->onAgentStopped('owner');
            $serving->drain();
            $lines = $this->takePeerClientSignalLines($returning, $returns);
            self::assertCount(1, $lines);
            $stop = PeerDTO::fromWire($lines[0]);
            self::assertInstanceOf(PeerClientSignalDTO::class, $stop);
            self::assertSame($admission->peer->id, $stop->pageAdmissionId);
            self::assertNull($stop->pageRecoveryDeliveryId);

            Hilos::$sr = $router;
            Hilos::$cluster = $socketCluster;
            $beforeStop?->__invoke();
            $this->feedPeerWire($outgoing, $sent, $lines[0] . "\n");
            $this->master->drain();
            self::assertFalse($client->isDeliveryPending('delivery', $deliveryId));
            $client->holdBrowserWrite = true;
            $client->write();
            $client->holdBrowserWrite = false;
            self::assertTrue($client->hasPendingWrite());
            self::assertSame([], $this->read($socket));

            return $admission->peer->session;
        } finally {
            Hilos::$sr = $router;
            Hilos::$cluster = $cluster;
            $outgoing->close();
            $returning->close();
            socket_close($sent);
            socket_close($returns);
        }
    }

    /** @return iterable<string, array{bool, bool, bool, bool, 4?: string}> Socket intent and queue capacity when the relay is released */
    public static function relayLinkOutcomes(): iterable
    {
        yield 'relay queue refuses admission' => [false, false, false, true];
        yield 'current attempt returns to the socket' => [false, false, false, false];
        yield 'residual relay before a local identity change' => [false, false, false, false, 'identity'];
        yield 'local veto after residual relay enqueue' => [false, false, false, false, 'queued veto'];
        yield 'local veto after residual relay packing' => [false, false, false, false, 'packed veto'];
        yield 'local veto before residual relay loses authority' => [false, false, false, false, 'veto then identity'];
        yield 'local veto while residual relay waits for completion' => [false, false, false, false, 'waiting veto'];
        yield 'waiting residual relay loses authority after veto' => [false, false, false, false, 'waiting veto then identity'];
        yield 'first residual relay waits for accepted refinement' => [false, false, false, false, 'first refine'];
        yield 'first residual relay waits for vetoed refinement' => [false, false, false, false, 'first veto'];
        yield 'first residual relay is discarded on reopen' => [false, false, false, false, 'first reopen'];
        yield 'residual relay takes over a packed worker stop' => [false, false, false, false, 'worker stop'];
        yield 'older residual relay supports a packed stop with a completed refinement' => [false, false, false, false, 'older relay'];
        yield 'older residual relay follows a completed refinement without a control' => [false, false, false, false, 'obsolete relay'];
        yield 'residual relay follows a local veto' => [false, false, false, false, 'early veto'];
        yield 'residual relay arrives while a newer local verdict is pending' => [false, false, false, false, 'pending verdict'];
        yield 'local loss waits for the proof-only relay' => [false, false, false, false, 'loss first'];
        yield 'proof-only relay precedes local loss' => [false, false, false, false, 'relay first'];
        yield 'outbound link lost after completion' => [true, false, false, false];
        yield 'earlier leave has reached the successor' => [false, true, false, false];
        yield 'earlier leave followed by a new attempt' => [false, true, true, false];
    }

    /**
     * @param bool $loseLink Whether to report the loss of only the relay-to-serving link
     * @param bool $leave Whether the old page's unsubscribe reaches the successor before the relay
     * @param bool $reenter Whether the same socket opens the same page with a new token
     * @param bool $full Whether the local relay has exhausted its waiting window
     * @param ?string $browserIntent Local update verdict or identity change before the browser writer
     */
    #[DataProvider('relayLinkOutcomes')]
    public function testRecoveryRelaySettlesItsOwnSubscriptionWhenItsPeerQueueAcceptsIt(
        bool $loseLink,
        bool $leave,
        bool $reenter,
        bool $full,
        ?string $browserIntent = null,
    ): void
    {
        $workerStop = in_array($browserIntent, ['worker stop', 'older relay'], true);
        [$client, $socket] = $this->connect($workerStop
            ? ClusterAcceptKey::compose('socket', str_repeat('a', ClusterAcceptKey::RANDOM_LENGTH)) : null);
        $acceptKey = $client->acceptKey;
        $socketRouter = Hilos::$sr;
        $previousCluster = Hilos::$cluster;
        $waitsForCompletion = in_array($browserIntent, ['waiting veto', 'waiting veto then identity'], true);
        $vetoBeforeRelay = $browserIntent === 'early veto';
        $verdictPending = $browserIntent === 'pending verdict';
        $refinementCompleted = in_array($browserIntent, ['older relay', 'obsolete relay'], true);
        $localLoss = in_array($browserIntent, ['loss first', 'relay first'], true);
        $firstRefinement = in_array($browserIntent, ['first refine', 'first veto', 'first reopen'], true);
        $veto = $waitsForCompletion || in_array($browserIntent, ['queued veto', 'packed veto', 'veto then identity'], true);
        $identityChanges = in_array($browserIntent, ['identity', 'veto then identity', 'waiting veto then identity'], true);
        $initialParams = $firstRefinement ? ['id' => 23, 'filter' => 'all'] : ['id' => 23];
        $request = $this->subscribe($client, params: $initialParams);
        $older = null;
        $stopSession = null;
        if ($veto || $workerStop || $vetoBeforeRelay || $verdictPending || $refinementCompleted) {
            $this->deliver($this->addressedPageReply($request->data, false, 'opened'), $client);
            $this->deliver($this->ordinaryPeerPageCompletion($acceptKey, $request->data->deliveryId), $client);
            $client->write();
            self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($this->unpackActionPageFrames($this->read($socket)), 'type'));
            if ($waitsForCompletion) {
                $older = $this->prepareRelayRefinement($client, 'older');
                $this->master->route($older, new RemoteAgentDestination('relay', 'owner'), $this->worker);
            } elseif ($workerStop) {
                $stopSession = $this->packOrdinaryWorkerStop($client, $socket, $socketRouter);
            }
            $request = $this->prepareRelayRefinement($client, 'current');
        }
        $deliveryId = $request->data->deliveryId;
        $this->master->route($request, new RemoteAgentDestination('relay', 'owner'), $this->worker);
        $relay = new DeliveryFlowMaster();
        $relayRouter = Hilos::$sr;
        $relay->registerServer(new DeliveryFlowWorkerServer());
        [$peer, $link, $reader] = $this->connectPeer('relay', 'remote');
        [$successorPeer, $successorLink, $successorReader] = $this->connectPeer('remote', 'socket');
        try {
            $relay->registerServer($peer);
            $placement = $this->beginRelayRecovery();
            $firstHop = PeerDTO::fromWire(new PeerSignalDTO('socket', 'relay', 'owner', null, $request)->toJson());
            self::assertInstanceOf(PeerSignalDTO::class, $firstHop);
            Hilos::$cluster->registerAgentSignalSink($relay);
            $peer->onSignalReceived($link, $firstHop);
            $relay->drain();
            $relayOwner = SignalDispatcherFixture::owner($relay);
            $relayIndex = $relayOwner->pendingPageIndex();
            self::assertNull($relayIndex->get($acceptKey, $deliveryId)->nodeId);
            self::assertCount(1, $this->heldAgentFrames($relay));
            $other = new PendingPageDelivery($acceptKey, 'delivery', 'another-attempt', ['id' => 24], 'owner', 'socket');
            $relayOwner->recordPendingPageDelivery($other);

            $relayCluster = Hilos::$cluster;
            $serving = new DeliveryFlowMaster();
            $servingRouter = Hilos::$sr;
            $servingWorker = new DeliveryFlowWorkerServer();
            $serving->registerServer($servingWorker);
            $serving->registerServer($successorPeer);
            $servingCluster = new ClusterContext();
            $locations = new ClusterClientLocation('remote');
            $locations->applySnapshot('socket', [$acceptKey]);
            $servingCluster->registerClientLocation($locations);
            $servingCluster->registerAgentSignalSink($serving);
            $current = null;
            if ($leave) {
                Hilos::$sr = $socketRouter;
                Hilos::$cluster = $previousCluster;
                $client->acceptJson('{"type":"page_unsubscribe","page":"delivery"}');
                $unsubscribe = Hilos::$sr->getNextQueuedSignal();
                self::assertSame(SignalTypeConstants::PAGE_UNSUBSCRIBE, $unsubscribe->signalType->getType());
                Hilos::$sr->queueSignal($unsubscribe->signalSource, $unsubscribe->signalType, $unsubscribe->signalName, $unsubscribe->data);
                $this->master->drain();
                self::assertFalse($client->isDeliveryPending('delivery', $deliveryId));
                Hilos::$sr = $servingRouter;
                Hilos::$cluster = $servingCluster;
                $departed = PeerDTO::fromWire(new PeerSignalDTO('socket', 'remote', 'owner', null, $unsubscribe)->toJson());
                self::assertInstanceOf(PeerSignalDTO::class, $departed);
                $successorPeer->onSignalReceived($successorLink, $departed);
                $serving->drain();
                self::assertCount(1, $servingWorker->requests);
                self::assertSame(SignalTypeConstants::PAGE_UNSUBSCRIBE, array_pop($servingWorker->requests)->signal->signalType->getType());
                if ($reenter) {
                    Hilos::$sr = $socketRouter;
                    Hilos::$cluster = $previousCluster;
                    $current = $this->subscribe($client, params: ['id' => 23]);
                    self::assertNotSame($deliveryId, $current->data->deliveryId);
                }
            }

            Hilos::$sr = $relayRouter;
            Hilos::$cluster = $relayCluster;
            $order = new PlacementId('socket', 1, 2);
            $records = [new PlacementRecord('owner', null, 'remote', PlacementState::Started, placementId: $order, workerStarted: true)];
            $addresses = ['remote' => [new PeerPlacedAgentEntry('owner', null)]];
            if ($full) {
                $relay->onUnreachableSubscription = static function () use ($relayIndex, $acceptKey, $deliveryId, &$refused): void {
                    $refused = $relayIndex->get($acceptKey, $deliveryId);
                };
                $held = $this->installPeerSession($peer, $link, 'remote');
                $payload = str_pad($firstHop->toJson(), PeerSession::RESEND_LIMIT_BYTES, ' ');
                $held->session->send($payload);
                $held->session->send($payload);
                $link->sendFrame(new PeerTopicResyncDTO(PeerTopicName::HostedAgents));
                self::assertSame(PeerSessionEndReason::ResendBufferFull, $held->session->endReason());
            }
            PlacementTopicsFixture::receiveView(
                $placement, 'socket', new PlacementView('socket', $addresses, new PlacementSnapshot('socket', 1, 2, $records)),
            );
            $relay->drain();
            if ($full) {
                self::assertSame($deliveryId, $refused?->deliveryId, 'The local relay owns its attempt when dispatch handles the refusal');
                self::assertNull($relayIndex->get($acceptKey, $deliveryId), 'Ordinary refusal completion settles the attempt');
                self::assertSame($other, $relayIndex->get($acceptKey, $other->deliveryId));
                return;
            }
            [$forwarded] = $this->takePeerFrames($link, $reader, 1);
            self::assertInstanceOf(PeerSignalDTO::class, $forwarded);
            self::assertTrue($forwarded->placementRecoveryRelay);
            self::assertSame('remote', $forwarded->targetNodeId);
            self::assertSame($acceptKey, $forwarded->signal->data->acceptKey);
            self::assertSame($deliveryId, $forwarded->signal->data->deliveryId);
            self::assertSame($other, $relayIndex->get($acceptKey, $other->deliveryId));
            if (!$loseLink) {
                self::assertNull($relayIndex->get($acceptKey, $deliveryId));
            }
            if (!$leave) {
                self::assertSame('relay', $this->pending()[$acceptKey][$deliveryId]->nodeId);
                self::assertTrue($client->isDeliveryPending('delivery', $deliveryId));
            }
            PlacementTopicsFixture::receiveView(
                $placement, 'socket', new PlacementView('socket', $addresses, new PlacementSnapshot('socket', 1, 3, $records)),
            );
            $relay->drain();
            self::assertFalse($link->hasPendingWrite());

            Hilos::$sr = $servingRouter;
            Hilos::$cluster = $servingCluster;
            $successorPeer->onSignalReceived($successorLink, $forwarded);
            $serving->drain();
            self::assertSame([], $servingWorker->requests, 'An old relay must never reach the page handler');
            $servingIndex = SignalDispatcherFixture::owner($serving)->pendingPageIndex();
            self::assertNull($servingIndex->get($acceptKey, $deliveryId));
            [$recovery] = $this->takePeerFrames($successorLink, $successorReader, 1);
            self::assertInstanceOf(PeerClientSignalDTO::class, $recovery);
            self::assertSame('socket', $recovery->targetNodeId);
            self::assertSame($deliveryId, $recovery->pageRecoveryDeliveryId);

            Hilos::$sr = $socketRouter;
            Hilos::$cluster = $previousCluster;
            $params = match (true) {
                $refinementCompleted => ['id' => 23, 'filter' => 'applied'],
                $veto || $workerStop || $vetoBeforeRelay || $verdictPending || $localLoss || $browserIntent === 'first refine'
                    => ['id' => 23, 'filter' => 'current'],
                default => $initialParams,
            };
            $frames = $leave || $browserIntent === 'obsolete relay'
                ? [] : [['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => ['page' => 'delivery', 'params' => $params]]];
            $checkAction = !$leave && !$loseLink;
            $app = new ReflectionProperty(Hilos::class, 'appClass');
            $previousApp = Hilos::appClass();
            try {
                if ($checkAction) {
                    $app->setValue(null, DeliveryFlowActionHilos::class);
                }
                if ($workerStop) {
                    $beforeRelay = $this->parsePageRecoveryAction($client, 'after-worker-stop');
                    self::assertInstanceOf(ActionRequestSource::class, $beforeRelay->signalSource);
                    self::assertSame($deliveryId, $beforeRelay->signalSource->pageDelivery?->deliveryId);
                    self::assertNull($beforeRelay->signalSource->pageDelivery->returningAgent());
                }
                if ($localLoss) {
                    $lost = $this->prepareRelayRefinement($client, 'current');
                    $this->master->route($lost, new RemoteAgentDestination('lost', 'owner'), $this->worker);
                    if ($browserIntent === 'loss first') {
                        $this->master->noteNodeUnreachable('lost', microtime(true));
                        $this->master->drain();
                        self::assertFalse($client->isDeliveryPending('delivery', $lost->data->deliveryId));
                        self::assertTrue($client->isDeliveryPending('delivery', $deliveryId));
                        $client->write();
                        self::assertSame([], $this->read($socket));
                    }
                }
                if ($vetoBeforeRelay || $verdictPending) {
                    $socketRouter->deliveryPageUsesInstanceParam = true;
                    $refused = $this->acceptUpdate($client, ['id' => 24]);
                    if ($vetoBeforeRelay) {
                        $socketRouter->queueSignalEnvelope($refused);
                        $this->master->drain();
                        self::assertFalse($client->isDeliveryPending('delivery', $refused->data->deliveryId));
                    }
                }
                if ($vetoBeforeRelay || $refinementCompleted) {
                    $captured = $this->parsePageRecoveryAction($client, 'before-residual-return');
                    self::assertInstanceOf(ActionRequestSource::class, $captured->signalSource);
                    self::assertSame($deliveryId, $captured->signalSource->pageDelivery?->deliveryId);
                }
                if ($refinementCompleted) {
                    $next = $this->prepareRelayRefinement($client, 'applied');
                    $this->master->route($next, new RemoteAgentDestination('relay', 'owner'), $this->worker);
                    $this->deliver($this->ordinaryPeerPageCompletion($acceptKey, $next->data->deliveryId), $client);
                    self::assertFalse($client->isDeliveryPending('delivery', $next->data->deliveryId));
                }
                $this->master->deliverSignalToClient($acceptKey, $recovery->signal, $recovery->pageRecoveryDeliveryId);
                $this->master->drain();
                if ($browserIntent === 'relay first') {
                    self::assertFalse($client->isDeliveryPending('delivery', $deliveryId));
                    self::assertTrue($client->isDeliveryPending('delivery', $lost->data->deliveryId));
                    $client->write();
                    self::assertSame([], $this->read($socket));
                    $this->master->noteNodeUnreachable('lost', microtime(true));
                    $this->master->drain();
                    self::assertFalse($client->isDeliveryPending('delivery', $lost->data->deliveryId));
                }
                if ($verdictPending) {
                    $client->write();
                    self::assertSame([], $this->read($socket));
                    $socketRouter->queueSignalEnvelope($refused);
                    $this->master->drain();
                    self::assertFalse($client->isDeliveryPending('delivery', $refused->data->deliveryId));
                }
                if ($vetoBeforeRelay || $verdictPending) {
                    $socketRouter->deliveryPageUsesInstanceParam = false;
                    self::assertSame($params, $socketRouter->pageSubscription($acceptKey)->params);
                }
                if ($veto) {
                    self::assertFalse($client->isDeliveryPending('delivery', $deliveryId));
                    if ($older !== null) {
                        self::assertTrue($client->isDeliveryPending('delivery', $older->data->deliveryId));
                    } elseif ($browserIntent !== 'queued veto') {
                        $client->holdBrowserWrite = true;
                        $client->write();
                        $client->holdBrowserWrite = false;
                        self::assertTrue($client->hasPendingWrite());
                    }
                    $socketRouter->deliveryPageUsesInstanceParam = true;
                    $refused = $this->acceptUpdate($client, ['id' => 24]);
                    $client->write();
                    self::assertSame([], $this->read($socket));
                    $socketRouter->queueSignalEnvelope($refused);
                    $this->master->drain();
                    $socketRouter->deliveryPageUsesInstanceParam = false;
                    self::assertFalse($client->isDeliveryPending('delivery', $refused->data->deliveryId));
                    self::assertSame($params, $socketRouter->pageSubscription($acceptKey)->params);
                }
                if ($firstRefinement) {
                    self::assertFalse($client->isDeliveryPending('delivery', $deliveryId));
                    $client->holdBrowserWrite = true;
                    $client->write();
                    $client->holdBrowserWrite = false;
                    self::assertTrue($client->hasPendingWrite());
                    self::assertNull($client->pageOpeningId('delivery'));
                    if ($browserIntent === 'first reopen') {
                        $client->acceptJson('{"type":"page_unsubscribe","page":"delivery"}');
                        $this->master->drain();
                        $freshOpening = $this->subscribe($client, params: ['id' => 23, 'filter' => 'fresh']);
                        $this->deliver($this->addressedPageReply($freshOpening->data, false, 'reopened'), $client);
                        $this->deliver($this->ordinaryPeerPageCompletion($acceptKey, $freshOpening->data->deliveryId), $client);
                        $client->write();
                        self::assertSame(
                            [SignalTypeConstants::PAGE_RESPONSE], array_column($this->unpackActionPageFrames($this->read($socket)), 'type'),
                        );
                        $fresh = $this->parsePageRecoveryAction($client, 'after-reopen');
                        self::assertNotInstanceOf(ActionRequestSource::class, $fresh->signalSource);
                        self::assertSame([], $this->pending());
                        return;
                    }
                    $vetoesFirstRefinement = $browserIntent === 'first veto';
                    $socketRouter->deliveryPageUsesInstanceParam = $vetoesFirstRefinement;
                    $refinement = $this->acceptUpdate($client, $vetoesFirstRefinement ? ['id' => 24] : ['filter' => 'current']);
                    $client->write();
                    self::assertSame([], $this->read($socket), 'The packed control must wait for the local registry verdict');
                    $socketRouter->queueSignalEnvelope($refinement);
                    $this->master->drain();
                    $socketRouter->deliveryPageUsesInstanceParam = false;
                    self::assertSame($params, $socketRouter->pageSubscription($acceptKey)->params);
                    if (!$vetoesFirstRefinement) {
                        self::assertTrue($client->isDeliveryPending('delivery', $refinement->data->deliveryId));
                        self::assertCount(1, $this->worker->requests);
                        self::assertSame($refinement->data->deliveryId, array_pop($this->worker->requests)->signal->data->deliveryId);
                        $this->deliver($this->ordinaryPeerPageCompletion($acceptKey, $refinement->data->deliveryId), $client);
                    }
                    self::assertFalse($client->isDeliveryPending('delivery', $refinement->data->deliveryId));
                }
                if ($stopSession !== null) {
                    self::assertNull($stopSession->session->endReason());
                    $stopSession->session->end(PeerSessionEndReason::Left);
                    $this->master->retirePeerPageReturns($stopSession);
                    self::assertFalse($client->isDeliveryPending('delivery', $deliveryId));
                }
                if ($identityChanges) {
                    $captured = $this->parsePageRecoveryAction($client, 'before-identity-change');
                    self::assertInstanceOf(ActionRequestSource::class, $captured->signalSource);
                    self::assertSame($deliveryId, $captured->signalSource->pageDelivery?->deliveryId);
                    $this->browser->identity = ConnectionIdentity::resolved(41);
                    if ($older !== null) {
                        $this->deliver($this->ordinaryPeerPageCompletion($acceptKey, $older->data->deliveryId), $client);
                        $this->master->drain();
                        self::assertFalse($client->isDeliveryPending('delivery', $older->data->deliveryId));
                    }
                    $fresh = $this->parsePageRecoveryAction($client, 'after-identity-change');
                    $socketRouter->queueSignalEnvelope($captured);
                    if ($veto) {
                        $socketRouter->queueSignalEnvelope($fresh);
                    }
                    $this->master->drain();
                    $client->write();
                    self::assertSame([
                        [$this->transportActionError('before-identity-change', DeliveryFlowPage::CHANGE)],
                        null,
                    ], [
                        $this->unpackActionPageFrames($this->read($socket)),
                        $fresh->signalSource instanceof ActionRequestSource ? $fresh->signalSource->pageDelivery : null,
                    ]);
                    return;
                }
                if ($older !== null) {
                    $client->write();
                    self::assertSame([], $this->read($socket));
                    $this->deliver($this->ordinaryPeerPageCompletion($acceptKey, $older->data->deliveryId), $client);
                    $this->master->drain();
                    self::assertFalse($client->isDeliveryPending('delivery', $older->data->deliveryId));
                }
                if ($checkAction) {
                    $action = $this->parsePageRecoveryAction($client, 'after-residual-return');
                    $freshDelivery = $action->signalSource instanceof ActionRequestSource ? $action->signalSource->pageDelivery : null;
                    self::assertSame([
                        $browserIntent === 'obsolete relay' ? null : $deliveryId,
                        isset($captured) ? 'owner' : null,
                    ], [$freshDelivery?->deliveryId, ($captured ?? null)?->signalSource->pageDelivery?->returningAgent()]);
                    if (isset($captured)) {
                        $socketRouter->queueSignalEnvelope($captured);
                        $frames[] = $this->transportActionError('before-residual-return', DeliveryFlowPage::CHANGE);
                    }
                    if ($freshDelivery !== null) {
                        $socketRouter->queueSignalEnvelope($action);
                        $frames[] = $this->transportActionError('after-residual-return', DeliveryFlowPage::CHANGE);
                    }
                    $this->master->drain();
                    self::assertSame([], $this->worker->requests);
                }
            } finally {
                $app->setValue(null, $previousApp);
            }
            $client->write();
            self::assertSame($frames, $this->unpackActionPageFrames($this->read($socket)));
            self::assertFalse($client->isDeliveryPending('delivery', $deliveryId));
            if ($veto || $workerStop || $firstRefinement || $vetoBeforeRelay || $verdictPending || $refinementCompleted || $localLoss) {
                self::assertSame([], $this->pending());
                return;
            }
            if ($leave && !$reenter) {
                self::assertSame([], $this->pending());
                return;
            }
            $current ??= $this->subscribe($client, params: ['id' => 23]);
            $currentId = $current->data->deliveryId;
            self::assertNotSame($deliveryId, $currentId);
            self::assertTrue($client->isDeliveryPending('delivery', $currentId));

            Hilos::$sr = $servingRouter;
            Hilos::$cluster = $servingCluster;
            $serving->deliverSignalToAgent('owner', null, $current);
            self::assertCount(1, $servingWorker->requests);
            self::assertNotNull($servingIndex->get($acceptKey, $currentId));
            $this->handle($servingWorker->requests[0]->signal);
            $outbound = $this->takeSignals();
            foreach ($outbound as $signal) {
                Hilos::$sr->queueSignal($signal->signalSource, $signal->signalType, $signal->signalName, $signal->data);
            }
            $serving->drain();
            $signals = $this->takePeerFrames($successorLink, $successorReader, count($outbound));
            $completion = $signals[array_key_last($signals)];
            self::assertInstanceOf(PeerClientSignalDTO::class, $completion);
            self::assertSame(SignalConstants::DELIVERY_COMPLETE, $completion->signal->signalName->getName());
            self::assertSame($currentId, $completion->signal->data->data->deliveryId);
            self::assertNull($servingIndex->get($acceptKey, $currentId));
            Hilos::$sr = $socketRouter;
            Hilos::$cluster = $previousCluster;
            foreach ($signals as $frame) {
                self::assertInstanceOf(PeerClientSignalDTO::class, $frame);
                $this->master->deliverSignalToClient($acceptKey, $frame->signal, $frame->pageRecoveryDeliveryId);
            }
            $client->write();
            $frames = $this->read($socket);
            self::assertCount(1, $frames);
            self::assertSame(['own_state', 'page_response', 'table_facet_counts', 'after_response'],
                array_column($frames[0]['data']['frames'], 'type'));
            self::assertFalse($client->isDeliveryPending('delivery', $currentId));
            self::assertSame([], $this->pending());

            if ($loseLink) {
                Hilos::$sr = $relayRouter;
                Hilos::$cluster = $relayCluster;
                $link->close();
                $relay->noteNodeUnreachable('remote', microtime(true));
                self::assertSame([], $this->takeSignals(), 'The completed relay must not ask the origin to subscribe again');
                self::assertSame($other, $relayIndex->get($acceptKey, $other->deliveryId));
            }
        } finally {
            $link->close();
            socket_close($reader);
            $successorLink->close();
            socket_close($successorReader);
            Hilos::$cluster = $previousCluster;
            Hilos::$sr = $socketRouter;
        }
    }

    public function testRefreezeCompletesTheOlderRemoteUpdateBeforeYoungerCompletionAndHostLoss(): void
    {
        [$client, $socket] = $this->connect();
        $initial = $this->subscribe($client, params: ['id' => 23]);
        $this->handle($initial);
        foreach ($this->takeSignals() as $signal) {
            $this->deliver($signal, $client);
        }
        $client->write();
        self::assertCount(1, $this->read($socket));
        $updates = [];
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $client->acceptJson('{"type":"page_update_subscription","page":"delivery","params":{"id":23}}');
            $update = Hilos::$sr->getNextQueuedSignal();
            self::assertInstanceOf(WebSocketPageUpdateSubscriptionSignalDTO::class, $update?->data);
            $this->master->route($update, new RemoteAgentDestination('relay', 'owner'), $this->worker);
            $updates[] = $update;
        }
        [$old, $young] = $updates;
        $socketRouter = Hilos::$sr;
        $socketCluster = Hilos::$cluster;
        $relay = new DeliveryFlowMaster();
        $relay->registerServer(new DeliveryFlowWorkerServer());
        [$peer, $link, $reader] = $this->connectPeer('relay', 'socket');
        try {
            $relay->registerServer($peer);
            $this->beginRelayRecovery();
            $locations = new ClusterClientLocation('relay');
            $locations->applySnapshot('socket', [$client->acceptKey]);
            Hilos::$cluster->registerClientLocation($locations);
            $owner = SignalDispatcherFixture::owner($relay);
            $owner->recordPendingPageDelivery(new PendingPageDelivery(
                $client->acceptKey, 'delivery', $old->data->deliveryId, $old->data->params, 'owner', null,
            ));
            $index = $owner->pendingPageIndex();
            $relay->deliverSignalToAgent('owner', null, $young);
            self::assertCount(1, $this->heldAgentFrames($relay));
            self::assertNotNull($index->get($client->acceptKey, $young->data->deliveryId));

            $relay->onAgentStopped('owner');
            $relay->drain();
            self::assertTrue($link->hasPendingWrite(), 'The socket master is owed the older update completion');
            [$completion] = $this->takePeerFrames($link, $reader, 1);
            self::assertInstanceOf(PeerClientSignalDTO::class, $completion);
            self::assertSame(SignalConstants::DELIVERY_COMPLETE, $completion->signal->signalName->getName());
            self::assertSame($old->data->deliveryId, $completion->signal->data->data->deliveryId);
            self::assertNull($index->get($client->acceptKey, $old->data->deliveryId));
            self::assertNotNull($index->get($client->acceptKey, $young->data->deliveryId));

            Hilos::$sr = $socketRouter;
            Hilos::$cluster = $socketCluster;
            $this->deliver($completion->signal, $client, peer: true);
            self::assertFalse($client->isDeliveryPending('delivery', $old->data->deliveryId));
            self::assertTrue($client->isDeliveryPending('delivery', $young->data->deliveryId));

            $this->handle($young);
            foreach ($this->takeSignals() as $signal) {
                $this->deliver($signal, $client, peer: true);
            }
            self::assertFalse($client->isDeliveryPending('delivery', $young->data->deliveryId));
            $client->write();
            $this->read($socket);
            $this->master->noteNodeUnreachable('relay', microtime(true));
            $this->master->drain();
            $client->write();
            self::assertSame([], $this->read($socket));
            self::assertSame([], $this->pending());
        } finally {
            $link->close();
            socket_close($reader);
            Hilos::$sr = $socketRouter;
            Hilos::$cluster = $socketCluster;
        }
    }

    /** @return iterable<string, array{bool, bool, ?string, ?string, 4?: ?string, 5?: string}> Arrival order and opening lifetime */
    public static function ordinaryPageReturnArrivals(): iterable
    {
        yield 'patch before replacement confirmation' => [false, false, null, null];
        yield 'patch after replacement confirmation' => [true, false, null, null];
        yield 'decimal patch after older completion' => [true, true, 'before', null];
        yield 'decimal patch before older completion' => [false, true, 'after', null];
        yield 'decimal patch after leaving' => [true, true, null, 'leave'];
        yield 'decimal patch after reopening the same page' => [false, true, null, 'reopen'];
        yield 'patch between candidate and worker start' => [false, false, null, null, 'candidate'];
        yield 'candidate goes unplaced before the next start' => [false, false, null, null, 'unplaced'];
        yield 'returned attempt sees a newer worker on its original node' => [false, false, null, null, 'back to relay'];
        yield 'same confirmed successor after mirror reconnect' => [false, false, null, null, 'mirror reconnect'];
        yield 'leaves while waiting for worker start' => [false, false, null, 'leave', 'candidate'];
        yield 'reopens while waiting for worker start' => [false, false, null, 'reopen', 'candidate'];
        yield 'session ends while waiting for worker start' => [false, false, null, 'session ended', 'candidate'];
        yield 'first subscribe returns after update completion' => [true, false, null, null, 'update first'];
        yield 'first subscribe returns before update completion' => [true, false, null, null, 'return first'];
        yield 'full answer held without completion' => [true, false, null, null, 'answered opening'];
        yield 'actions around first subscribe return' => [true, false, null, null, 'actions'];
        yield 'another update before control is written' => [true, false, null, null, 'refine control'];
        yield 'another update after control is packed' => [true, false, null, 'packed', 'refine control'];
        yield 'update return keeps its opening through another update' => [true, false, null, 'packed', 'refine update control'];
        yield 'same peer session with a replaced socket writer' => [true, false, null, 'replaced writer', 'refine update control'];
        yield 'instance update refused after control is packed' => [true, false, null, 'packed veto', 'refine update control'];
        yield 'return awaits a pending update that is refused' => [true, false, null, 'waiting veto', 'refine update control'];
        yield 'legacy return uses the accepted refinement' => [false, false, null, 'packed', 'legacy return'];
        yield 'legacy return keeps the address after a local veto' => [false, false, null, 'packed veto', 'legacy return'];
        yield 'ordinary stop joins a packed return before the first session ends' => [true, false, null, 'packed', 'ordinary stop'];
        yield 'ordinary stop follows a discarded return' => [true, false, null, 'discarded', 'ordinary stop'];
        yield 'completed refinement precedes the older placement return' => [true, false, null, null, 'completed refinement'];
        yield 'local veto precedes the exact ordinary return' => [true, false, null, 'early veto', 'veto before return'];
        yield 'local veto leaves a newer update awaiting its verdict' => [true, false, null, 'veto chain', 'veto before return'];
        yield 'ordinary stop after completion and local veto' => [true, false, null, null, 'stop after veto'];
        yield 'same-session worker stop follows a FIFO return' => [true, false, null, null, 'same-session stop'];
        yield 'first browser byte precedes the exact FIFO wake' => [true, false, null, 'partial write', 'waiting FIFO'];
        yield 'browser TLS retention precedes the exact FIFO wake' => [true, false, null, 'retained write', 'waiting FIFO'];
        yield 'FIFO first arrives after a browser byte' => [true, false, null, 'partial write', 'late FIFO'];
        yield 'FIFO first arrives after browser TLS retention' => [true, false, null, 'retained write', 'late FIFO'];
        yield 'FIFO follows the first subscribe control after a browser byte' => [true, false, null, 'partial write', 'late opening FIFO'];
        yield 'FIFO follows the first subscribe control after TLS retention' => [true, false, null, 'retained write', 'late opening FIFO'];
        yield 'action parsed after the first subscribe control byte' => [true, false, null, 'partial write', 'late opening FIFO', 'late'];
        yield 'action parsed after first subscribe control retention' => [true, false, null, 'retained write', 'late opening FIFO', 'late'];
        yield 'parsed action dispatched after first subscribe control byte' => [true, false, null, 'partial write', 'late opening FIFO', 'queued'];
        yield 'queued action dispatched after first control retention' => [true, false, null, 'retained write', 'late opening FIFO', 'queued'];
        yield 'action after first control with only a candidate' => [true, false, null, 'partial write', 'late opening FIFO', 'candidate'];
        yield 'action after first control and update completion' => [true, false, null, 'retained write', 'late opening FIFO', 'completed'];
        yield 'FIFO wakes after the first subscribe control starts' => [true, false, null, 'partial write', 'waiting opening FIFO'];
        yield 'FIFO follows a local loss control after a browser byte' => [true, false, null, 'partial write', 'late loss FIFO'];
        yield 'FIFO follows a local loss control after TLS retention' => [true, false, null, 'retained write', 'late loss FIFO'];
        yield 'second return owns a packed update control' => [true, false, null, 'packed', 'second return'];
        yield 'second return can replace a control after a zero write' => [true, false, null, 'zero write', 'second return'];
        yield 'second return arrives after a plain prefix' => [true, false, null, 'partial write', 'second return'];
        yield 'second return arrives after TLS retention' => [true, false, null, 'retained write', 'second return'];
        yield 'update returns before the first subscribe' => [true, false, null, null, 'second before subscribe'];
        yield 'update returns after the first subscribe' => [true, false, null, null, 'second after subscribe'];
        yield 'identity changes before control is written' => [true, false, null, 'identity changed', 'refine control'];
        yield 'leaves before control is written' => [true, false, null, 'leave', 'refine control'];
        yield 'reopens before control is written' => [true, false, null, 'reopen', 'refine control'];
        yield 'FIFO joins published POLICY recovery before the writer' => [true, false, null, null, 'policy return'];
        yield 'FIFO joins published POLICY recovery after the writer' => [true, false, null, null, 'policy return after write'];
        yield 'FIFO cannot affect a new opening after published POLICY recovery' => [true, false, null, null, 'policy return after reopen'];
    }

    /**
     * @param bool $placementFirst Whether the socket master learns the new order before the return
     * @param bool $decimal Whether browser JSON carries an integral decimal
     * @param ?string $olderCompletion When the older worker completion reaches the socket
     * @param ?string $browserIntent Change to the original opening or session before recovery
     * @param ?string $stage Candidate without a start or completion of an update to the first subscribe
     * @param ?string $openingAction Action admission around the writer of the first subscribe's control
     */
    #[DataProvider('ordinaryPageReturnArrivals')]
    public function testOrdinaryPageReturnAfterPlacementRecovery(
        bool $placementFirst, bool $decimal, ?string $olderCompletion, ?string $browserIntent, ?string $stage = null, ?string $openingAction = null,
    ): void {
        $startsWrite = in_array($browserIntent, ['partial write', 'retained write'], true);
        $offersControl = $startsWrite || $browserIntent === 'zero write';
        $transport = $offersControl
            ? $this->createMockForIntersectionOfInterfaces([SocketTransportInterface::class, SocketWriteRetention::class]) : null;
        [$client, $socket] = $this->connect(ClusterAcceptKey::compose('socket', str_repeat('a', ClusterAcceptKey::RANDOM_LENGTH)), $transport);
        $openingFifo = in_array($stage, ['late opening FIFO', 'waiting opening FIFO'], true);
        $lateLossFifo = $stage === 'late loss FIFO';
        $lateFifo = in_array($stage, ['late FIFO', 'late opening FIFO', 'late loss FIFO'], true);
        $policyReturn = in_array($stage, ['policy return', 'policy return after write', 'policy return after reopen'], true);
        $observeControlWrite = !$lateFifo || $openingFifo;
        $firstOffer = null;
        if ($transport !== null) {
            $retained = 0;
            $retains = $browserIntent === 'retained write';
            $zeroWrite = $browserIntent === 'zero write';
            $native = $client->getSocket();
            $transport->method('close')->willReturnCallback(static fn () => socket_close($native));
            $transport->method('pendingWriteBytes')->willReturnCallback(static function () use (&$retained): int {
                return $retained;
            });
            $transport->method('write')->willReturnCallback(static function (string $bytes) use (
                $native, $retains, $zeroWrite, &$retained, &$firstOffer, &$observeControlWrite,
            ): int {
                if ($observeControlWrite && $firstOffer === null) {
                    $firstOffer = $bytes;
                    if ($retains) {
                        $retained = strlen($bytes);
                        return 0;
                    }
                    return $zeroWrite ? 0 : socket_write($native, $bytes, 1);
                }
                if ($retained > 0) {
                    self::assertStringStartsWith($firstOffer, $bytes);
                    $retained = 0;
                }
                return socket_write($native, $bytes);
            });
            $browserIntent = null;
        }
        $acceptKey = $client->acceptKey;
        $twoSubscribeReturns = in_array($stage, ['second before subscribe', 'second after subscribe'], true);
        $firstSubscribe = $twoSubscribeReturns || $openingFifo
            || in_array($stage, ['update first', 'return first', 'answered opening', 'actions', 'refine control'], true);
        $waitsForPlacement = in_array($stage, ['candidate', 'unplaced', 'back to relay', 'mirror reconnect'], true);
        $legacyReturn = $stage === 'legacy return';
        $ordinaryStop = $stage === 'ordinary stop';
        $completedRefinement = $stage === 'completed refinement';
        $earlyVeto = $stage === 'veto before return';
        $sameSessionStop = $stage === 'same-session stop';
        $waitingFifo = $stage === 'waiting FIFO' || $stage === 'waiting opening FIFO';
        $stopAfterVeto = $stage === 'stop after veto';
        $firstStop = $waitingFifo || $lateFifo || $stopAfterVeto;
        $refinesControl = $legacyReturn || $ordinaryStop || in_array($stage, ['refine control', 'refine update control', 'second return'], true);
        $vetoesUpdate = in_array($browserIntent, ['packed veto', 'waiting veto'], true);
        $actionsAroundBasisChange = $stage === 'second return' && !$offersControl;
        if (!$firstSubscribe) {
            $opening = $this->subscribe($client, params: ['id' => 23, 'filter' => 'all']);
            if ($completedRefinement || $lateFifo) {
                $this->deliver($this->addressedPageReply($opening->data, false, 'opened'), $client);
            }
            $this->deliver($this->ordinaryPeerPageCompletion($acceptKey, $opening->data->deliveryId), $client);
            if ($completedRefinement || $lateFifo) {
                $client->write();
                self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($this->unpackActionPageFrames($this->read($socket)), 'type'));
                $observeControlWrite = true;
            }
        }
        $router = Hilos::$sr;
        $previousCluster = Hilos::$cluster;

        [$socketPeer, $socketToRelay, $outgoing] = $this->connectPeer('socket', 'relay', logicalSession: true);
        [$relayPeer, $relayToSocket, $returns] = $this->connectPeer('relay', 'socket', logicalSession: true);
        [, $socketToSuccessor, $retryOutput] = $this->connectPeer('socket', 'remote', $socketPeer, logicalSession: true);
        [$successorPeer, $successorToSocket, $retryInput] = $this->connectPeer('remote', 'socket', logicalSession: true);
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        try {
            $app->setValue(null, $stage === 'actions' || $actionsAroundBasisChange || $legacyReturn || $ordinaryStop || $completedRefinement
                || $earlyVeto || $sameSessionStop || $waitingFifo || $lateFifo || $policyReturn
                ? DeliveryFlowActionHilos::class : DeliveryFlowPlacementHilos::class);
            $this->master->registerServer($socketPeer);
            if (!$firstSubscribe) {
                $router->bindPageAgent($acceptKey, 'delivery', 'owner', null, 'relay');
            }
            $socketCluster = new ClusterContext();
            Hilos::$cluster = $socketCluster;
            $socketCluster->registerLeadership(new SnapshotTestLeadership('socket', 1));
            $socketCluster->registerClientSignalSink($this->master);
            $executor = $this->createStub(PlacementExecutor::class);
            $mesh = $this->createStub(PlacementMesh::class);
            if ($openingAction !== null) {
                $executor->method('placementProfile')->willReturn(ResourceProfile::none());
                $executor->method('executePlacement')->willReturn(1);
                $executor->method('placedWorkerId')->willReturn(1);
                $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
            }
            $socketPlacement = new ClusterPlacement('socket', $mesh, $executor);
            $socketCluster->registerPlacement($socketPlacement);
            if ($legacyReturn || $ordinaryStop || $completedRefinement || $sameSessionStop || $waitingFifo || $lateFifo || $policyReturn) {
                $socketCluster->registerWorkerPlacement($socketPlacement);
            }
            $previous = $this->confirmOrdinaryPageWorker($socketPlacement, 'relay', 1);
            self::assertTrue($previous->equals($socketPlacement->confirmedWorkerOrder('owner', 'relay')));
            $publishStart = null;
            if ($policyReturn) {
                $view = PlacementTopicsFixture::forPlacement($socketPlacement);
                $socketPeer->registerHostedAgentsTopic($socketPlacement);
                new ReflectionProperty(PeerServer::class, 'placement')->setValue($socketPeer, $socketPlacement);
                new ReflectionMethod(DaemonManager::class, 'bindPageMirrorReader')->invoke($this->master);
                $publishStart = static function (string $node, PlacementId $order, string $generation) use ($socketPeer): void {
                    $copy = new ReflectionMethod(PeerServer::class, 'placementTopicSession')->invoke(
                        $socketPeer, $socketPeer->pageDeliverySession($node), PeerTopicName::HostedAgents,
                    );
                    $entry = new PeerPlacedAgentEntry('owner', null, $order, PlacementState::Started, true, $generation);
                    $copy->receive(new PeerTopicSnapshotDTO(PeerTopicName::HostedAgents, $copy->copyVersion() + 1,
                        new HostedAgentsPicture([$entry], null)));
                };
                $publishStart('relay', $previous, str_repeat('a', 32));
            }

            $relay = new DeliveryFlowMaster();
            $relayRouter = Hilos::$sr;
            $relayWorker = new DeliveryFlowWorkerServer();
            $relay->registerServer($relayWorker);
            $relay->registerServer($relayPeer);
            $relayCluster = new ClusterContext();
            $this->registerPagePeer($relayCluster, $relay, 'relay', $acceptKey);

            $successor = new DeliveryFlowMaster();
            $successorRouter = Hilos::$sr;
            $successorWorker = new DeliveryFlowWorkerServer();
            $successor->registerServer($successorWorker);
            $successor->registerServer($successorPeer);
            if ($stage === 'second return' || $twoSubscribeReturns || $ordinaryStop || $waitingFifo || $lateFifo) {
                $successorPlacement = $this->beginRelayRecovery(
                    localWorker: $ordinaryStop || $openingAction === 'completed' ? 1 : null,
                    nodeId: 'remote', sequence: $ordinaryStop ? 1 : 2,
                );
                if ($ordinaryStop) {
                    $order = new PlacementId('socket', 1, 2);
                    PlaceRequestFixture::receive($successorPlacement, 'socket', new PeerPlaceAgentDTO('owner', null, $order));
                    $this->confirmOrdinaryPageWorker($successorPlacement, 'remote', 2);
                    $successorPlacement->noteAgentStarted('owner', null, placementId: $order);
                    $successor->drain();
                }
                $successorCluster = Hilos::$cluster;
            } else {
                $successorCluster = new ClusterContext();
            }
            $this->registerPagePeer($successorCluster, $successor, 'remote', $acceptKey);
            $successorCluster->registerClientSignalSink($successor);

            Hilos::$sr = $router;
            Hilos::$cluster = $socketCluster;
            $older = $olderCompletion === null ? null : $this->acceptUpdate($client, ['filter' => 'older']);
            if ($older !== null) {
                $router->updatePageSubscription('delivery', $older->data);
                $this->master->route($older, new RemoteAgentDestination('relay', 'owner'), $this->worker, $socketPeer);
                $bytes = PeerTestSession::drainWriter($socketToRelay, $outgoing);
                Hilos::$sr = $relayRouter;
                Hilos::$cluster = $relayCluster;
                $this->feedPeerWire($relayToSocket, $returns, $bytes);
                $relay->drain();
                self::assertCount(1, $relayWorker->requests);
            }

            Hilos::$sr = $relayRouter;
            Hilos::$cluster = $relayCluster;
            if (!$firstStop) {
                $relayPlacement = $this->beginRelayRecovery();
                $relayCluster = Hilos::$cluster;
                $this->registerPagePeer($relayCluster, $relay, 'relay', $acceptKey);
            }

            Hilos::$sr = $router;
            Hilos::$cluster = $socketCluster;
            $client->acceptJson(match (true) {
                $firstSubscribe => '{"type":"page_subscribe","page":"delivery","params":{"id":23,"filter":"all"}}',
                $decimal => '{"type":"page_update_subscription","page":"delivery","params":{"filter":23.0}}',
                default => '{"type":"page_update_subscription","page":"delivery","params":{"filter":"current"}}',
            });
            $request = $router->getNextQueuedSignal();
            if ($firstSubscribe) {
                self::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $request?->data);
                $router->subscribeToPage('delivery', $request->data);
                $router->bindPageAgent($acceptKey, 'delivery', 'owner', null, 'relay');
            } else {
                self::assertInstanceOf(WebSocketPageUpdateSubscriptionSignalDTO::class, $request?->data);
                self::assertSame(['filter' => $decimal ? 23.0 : 'current'], $request->data->params);
            }
            $deliveryId = $request->data->deliveryId;
            if ($policyReturn) {
                // Establish the opening's earlier basis before the first reader portion.
                $proof = $socketPlacement->currentPageMirrorProof(new AgentId('owner'));
                self::assertNotNull($proof);
                $router->pageSubscription($acceptKey)->rememberMirrorBasis(
                    new PageMirrorBasis($proof->address, $proof->nodeId, $proof->order, $proof->generation),
                );
                $this->advancePolicyRecovery();
                self::assertNull($client->pageOpeningRecovery('delivery'));
            }
            if ($firstSubscribe) {
                $this->master->route($request, new RemoteAgentDestination('relay', 'owner'), $this->worker, $socketPeer);
            } else {
                $this->routeOrdinaryPageRefinement($router, $request, 'relay');
            }
            $admission = $client->pageReturnAdmission($deliveryId);
            self::assertNotNull($admission);
            if ($policyReturn) {
                self::assertSame('relay', $this->pending()[$acceptKey][$deliveryId]->mirrorProof?->nodeId);
            }
            $bytes = PeerTestSession::drainWriter($socketToRelay, $outgoing);

            Hilos::$sr = $relayRouter;
            Hilos::$cluster = $relayCluster;
            $this->feedPeerWire($relayToSocket, $returns, $bytes);
            $relay->drain();
            self::assertCount($firstStop ? 0 : 1, $this->heldAgentFrames($relay));
            self::assertCount($older === null && !$firstStop ? 0 : 1, $relayWorker->requests);

            $queueCompletion = function () use ($relay, $acceptKey, $older, $relayToSocket, $returns): string {
                $completion = $this->ordinaryPeerPageCompletion($acceptKey, $older->data->deliveryId);
                Hilos::$sr->queueSignalEnvelope($completion);
                $relay->drain();
                [$line] = $this->takePeerClientSignalLines($relayToSocket, $returns);
                return $line . "\n";
            };
            $completionWire = $olderCompletion === 'before' ? $queueCompletion() : null;
            $answerWire = null;
            if ($stage === 'answered opening') {
                $relayRouter->queueSignalEnvelope($this->addressedPageReply($request->data, false, 'current opening'));
                $relay->drain();
                $answerWire = PeerTestSession::drainWriter($relayToSocket, $returns);
            }
            if ($stopAfterVeto) {
                $relayRouter->queueSignalEnvelope($this->ordinaryPeerPageCompletion($acceptKey, $deliveryId));
                $relay->drain();
                $completionWire = PeerTestSession::drainWriter($relayToSocket, $returns);
            }
            if ($firstStop) {
                $relay->onAgentStopped('owner');
            } else {
                $this->confirmOrdinaryPageWorker($relayPlacement, $stage === 'unplaced' ? 'intermediate' : 'remote', 2);
            }
            $relay->drain();
            self::assertSame([], $this->heldAgentFrames($relay));
            $lines = $this->takePeerClientSignalLines($relayToSocket, $returns);
            self::assertCount(1, $lines);
            $return = PeerDTO::fromWire($lines[0]);
            self::assertInstanceOf(PeerClientSignalDTO::class, $return);
            self::assertSame($admission->peer->id, $return->pageAdmissionId);
            self::assertSame($firstStop ? null : $deliveryId, $return->pageRecoveryDeliveryId);
            self::assertSame($firstSubscribe ? ['id' => 23, 'filter' => 'all'] : ['filter' => $decimal ? 23 : 'current'],
                $return->signal->data->data->params);
            $recoveryWire = $lines[0] . "\n";
            if ($legacyReturn) {
                $frame = json_decode($recoveryWire, true, flags: JSON_THROW_ON_ERROR);
                unset($frame[PeerClientSignalDTO::FIELD_PAGE_RECOVERY_DELIVERY_ID]);
                $recoveryWire = json_encode($frame, JSON_THROW_ON_ERROR) . "\n";
            }
            if ($olderCompletion === 'after') {
                $completionWire = $queueCompletion();
            }

            Hilos::$sr = $router;
            Hilos::$cluster = $socketCluster;
            if (($placementFirst || $waitsForPlacement) && !$firstStop && !$policyReturn) {
                $this->confirmOrdinaryPageWorker($socketPlacement, $stage === 'unplaced' ? 'intermediate' : 'remote', 2,
                    workerStarted: $placementFirst || $stage === 'mirror reconnect');
            }
            if ($policyReturn) {
                $nextOrder = new PlacementId('socket', 1, 2);
                $view->view('socket', new PlacementView('socket', ['remote' => [new PeerPlacedAgentEntry('owner', null)]],
                    new PlacementSnapshot('socket', 1, 2, [
                        new PlacementRecord('owner', null, 'remote', PlacementState::Started, placementId: $nextOrder, workerStarted: true),
                    ])));
                new ReflectionMethod(ClusterPlacement::class, 'confirmPlacementTopicView')->invoke($socketPlacement);
                $publishStart('remote', $nextOrder, str_repeat('b', 32));
                self::assertSame('remote', $socketPlacement->currentPageMirrorProof(new AgentId('owner'))?->nodeId);
                $this->advancePolicyRecovery();
                self::assertNotNull($client->pageOpeningRecovery('delivery')?->policy);
                self::assertFalse($client->isDeliveryPending('delivery', $deliveryId));
                $control = ['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => [
                    'page' => 'delivery', 'params' => ['id' => 23, 'filter' => 'current'],
                ]];
                if ($stage !== 'policy return') {
                    $client->write();
                    self::assertSame([$control], $this->unpackActionPageFrames($this->read($socket)));
                }
                if ($stage === 'policy return after reopen') {
                    $client->acceptJson(json_encode(['type' => SignalTypeConstants::PAGE_SUBSCRIBE, ...$control['data']], JSON_THROW_ON_ERROR));
                    $reopened = $router->getNextQueuedSignal();
                    self::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $reopened?->data);
                }
                $this->feedPeerWire($socketToRelay, $outgoing, $recoveryWire);
                $this->master->drain();
                if ($stage === 'policy return after reopen') {
                    self::assertTrue($client->isDeliveryPending('delivery', $reopened->data->deliveryId));
                    self::assertNull($client->pageOpeningRecovery('delivery')?->currentAction());
                    $client->write();
                    self::assertSame([], $this->read($socket));
                    return;
                }
                $action = $this->parsePageRecoveryAction($client, 'action-after-policy-return');
                self::assertInstanceOf(ActionRequestSource::class, $action->signalSource);
                self::assertSame($deliveryId, $action->signalSource->pageDelivery?->deliveryId);
                $router->queueSignalEnvelope($action);
                $this->master->drain();
                $client->write();
                $refusal = $this->transportActionError('action-after-policy-return', DeliveryFlowPage::CHANGE);
                self::assertSame($stage === 'policy return' ? [$control, $refusal] : [$refusal],
                    $this->unpackActionPageFrames($this->read($socket)));
                self::assertSame('', PeerTestSession::drainWriter($socketToSuccessor, $retryOutput));
                return;
            }
            if ($stage === 'mirror reconnect') {
                $topics = PlacementTopicsFixture::forPlacement($socketPlacement);
                $topics->retire('socket');
                $socketPlacement->onMembershipLeadershipChanged();
                self::assertNull($socketPlacement->confirmedWorkerOrder('owner', 'remote'));
            }
            $updateCompletion = null;
            if ($completedRefinement) {
                $client->acceptJson(json_encode(['type' => SignalTypeConstants::ACTION, 'action' => DeliveryFlowPage::CHANGE,
                    'requestId' => 'before-newer-update'], JSON_THROW_ON_ERROR));
                $captured = $router->getNextQueuedSignal();
                self::assertInstanceOf(ActionRequestSource::class, $captured?->signalSource);
                self::assertSame($deliveryId, $captured->signalSource->pageDelivery?->deliveryId);
            }
            if (($firstSubscribe && !$openingFifo) || $completedRefinement) {
                $update = $this->acceptUpdate($client, ['filter' => $completedRefinement ? 'applied' : 'current']);
                $this->routeOrdinaryPageRefinement($router, $update, 'remote');
                $bytes = PeerTestSession::drainWriter($socketToSuccessor, $retryOutput);

                Hilos::$sr = $successorRouter;
                Hilos::$cluster = $successorCluster;
                $this->feedPeerWire($successorToSocket, $retryInput, $bytes);
                $successor->drain();
                if ($twoSubscribeReturns) {
                    self::assertSame([], $successorWorker->requests);
                    self::assertCount(1, $this->heldAgentFrames($successor));
                    $this->confirmOrdinaryPageWorker($successorPlacement, 'socket', 3);
                    $successor->drain();
                } else {
                    self::assertCount(1, $successorWorker->requests);
                    $this->handle(array_pop($successorWorker->requests)->signal);
                    $successor->drain();
                }
                $lines = $this->takePeerClientSignalLines($successorToSocket, $retryInput);
                self::assertCount(1, $lines);
                $completion = PeerDTO::fromWire($lines[0]);
                self::assertInstanceOf(PeerClientSignalDTO::class, $completion);
                if ($twoSubscribeReturns) {
                    self::assertSame(SignalConstants::PAGE_RESUBSCRIBE, $completion->signal->signalName->getName());
                    self::assertSame($update->data->deliveryId, $completion->pageRecoveryDeliveryId);
                } else {
                    self::assertSame(SignalConstants::DELIVERY_COMPLETE, $completion->signal->signalName->getName());
                    self::assertSame($update->data->deliveryId, $completion->signal->data->data->deliveryId);
                }
                $updateCompletion = $lines[0] . "\n";

                Hilos::$sr = $router;
                Hilos::$cluster = $socketCluster;
                if (!in_array($stage, ['return first', 'actions', 'second after subscribe'], true)) {
                    $this->feedPeerWire($socketToSuccessor, $retryOutput, $updateCompletion);
                    $this->master->drain();
                    self::assertFalse($client->isDeliveryPending('delivery', $update->data->deliveryId));
                }
            }
            if ($stopAfterVeto) {
                $this->feedPeerWire($socketToRelay, $outgoing, $completionWire);
                $this->master->drain();
                self::assertFalse($client->isDeliveryPending('delivery', $deliveryId));
            }
            if ($earlyVeto || $stopAfterVeto) {
                $router->deliveryPageUsesInstanceParam = true;
                $veto = $this->acceptUpdate($client, ['id' => 24]);
                $later = $browserIntent === 'veto chain' ? $this->acceptUpdate($client, ['id' => 25]) : null;
                $router->queueSignalEnvelope($veto);
                $this->master->drain();
                self::assertFalse($client->isDeliveryPending('delivery', $veto->data->deliveryId));
                if ($later === null && !$stopAfterVeto) {
                    $captured = $this->parsePageRecoveryAction($client, 'after-local-veto');
                    self::assertInstanceOf(ActionRequestSource::class, $captured->signalSource);
                    self::assertSame($deliveryId, $captured->signalSource->pageDelivery?->deliveryId);
                }
            }
            if ($stage === 'actions') {
                $client->acceptJson(json_encode(['type' => SignalTypeConstants::ACTION, 'action' => DeliveryFlowPage::CHANGE,
                    'requestId' => 'parsed-before-return'], JSON_THROW_ON_ERROR));
                $parsed = $router->getNextQueuedSignal();
                self::assertInstanceOf(WebSocketActionSignalDTO::class, $parsed?->data);
            }
            if ($answerWire !== null) {
                $this->feedPeerWire($socketToRelay, $outgoing, $answerWire);
                $this->master->drain();
                self::assertTrue($client->hasPendingWrite());
                self::assertTrue($client->isDeliveryPending('delivery', $deliveryId));
                $client->write();
                self::assertSame([], $this->read($socket));
            }
            if (!$waitsForPlacement && !$refinesControl && !$earlyVeto && $browserIntent !== null) {
                $client->acceptJson('{"type":"page_unsubscribe","page":"delivery"}');
                $this->master->drain();
                if ($browserIntent === 'reopen') {
                    $client->acceptJson('{"type":"page_subscribe","page":"delivery","params":{"id":23,"filter":23.0}}');
                    $this->master->drain();
                    $reopened = array_pop($this->worker->requests)->signal;
                }
            }
            if ($olderCompletion === 'before') {
                $this->feedPeerWire($socketToRelay, $outgoing, $completionWire);
                $client->refuseRecoveryAdmission = true;
            }
            if ($browserIntent === 'waiting veto') {
                $refused = $this->acceptUpdate($client, ['id' => 24]);
            }
            if ($lateLossFifo) {
                $this->master->noteNodeUnreachable('relay', microtime(true));
            } else {
                $this->feedPeerWire($socketToRelay, $outgoing, $recoveryWire);
            }
            $this->master->drain();
            if ($earlyVeto || $stopAfterVeto) {
                if ($later !== null) {
                    self::assertTrue($client->isDeliveryPending('delivery', $later->data->deliveryId));
                    $client->write();
                    self::assertSame([], $this->read($socket));
                    $router->queueSignalEnvelope($later);
                } elseif (!$stopAfterVeto) {
                    $router->queueSignalEnvelope($captured);
                }
                $this->master->drain();
                $client->write();
                $frames = [['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => [
                    'page' => 'delivery', 'params' => ['id' => 23, 'filter' => 'current'],
                ]]];
                if ($later === null && !$stopAfterVeto) {
                    $frames[] = $this->transportActionError('after-local-veto', DeliveryFlowPage::CHANGE);
                }
                self::assertSame($frames, $this->unpackActionPageFrames($this->read($socket)));
                self::assertSame([], $this->pending());
                return;
            }
            if ($completedRefinement) {
                self::assertFalse($client->isDeliveryPending('delivery', $deliveryId));
                self::assertNull($client->pageReturnAdmission($deliveryId));
                self::assertSame('owner', $captured->signalSource->pageDelivery->returningAgent());
                $router->queueSignalEnvelope($captured);
                $client->acceptJson(json_encode(['type' => SignalTypeConstants::ACTION, 'action' => DeliveryFlowPage::CHANGE,
                    'requestId' => 'after-newer-update'], JSON_THROW_ON_ERROR));
                $this->master->drain();

                $publication = DeliveryFrame::fromJson('{"type":"toast","data":"current opening"}');
                self::assertSame(BrowserDeliveryAdmission::Accepted,
                    $client->admitDeliveryFrame($publication->withPageScope($client->pageOpeningId('delivery'))));
                $client->write();
                self::assertSame([
                    $this->transportActionError('before-newer-update', DeliveryFlowPage::CHANGE),
                    ['type' => 'toast', 'data' => 'current opening'],
                ], $this->unpackActionPageFrames($this->read($socket)));
                $action = $this->takePeerPageAction($socketToSuccessor, $retryOutput);
                self::assertSame('after-newer-update', $action->signal->data->requestId);
                self::assertNull($action->actionPageDeliveryId);
                self::assertSame([], $this->pending());
                return;
            }
            if ($waitsForPlacement) {
                self::assertTrue($client->isDeliveryPending('delivery', $deliveryId));
                $client->write();
                self::assertSame([], $this->read($socket));
                $this->feedPeerWire($socketToRelay, $outgoing, $recoveryWire);
                if ($browserIntent === 'session ended') {
                    $admission->peer->session->session->end(PeerSessionEndReason::Left);
                    $this->master->retirePeerPageReturns($admission->peer->session);
                } elseif ($browserIntent !== null) {
                    $client->acceptJson('{"type":"page_unsubscribe","page":"delivery"}');
                    $this->master->drain();
                    if ($browserIntent === 'reopen') {
                        $reopened = $this->subscribe($client, params: ['id' => 23, 'filter' => 'fresh']);
                    }
                }
                if ($stage === 'unplaced') {
                    $record = new PlacementRecord('owner', null, null, PlacementState::Unplaced, placementId: new PlacementId('socket', 1, 2));
                    PlacementTopicsFixture::receiveView($socketPlacement, 'socket', new PlacementView(
                        'socket', [], new PlacementSnapshot('socket', 1, 3, [$record]),
                    ));
                    $this->master->drain();
                    self::assertTrue($client->isDeliveryPending('delivery', $deliveryId));
                    $client->write();
                    self::assertSame([], $this->read($socket));
                }
                $this->confirmOrdinaryPageWorker(
                    $socketPlacement,
                    $stage === 'back to relay' ? 'relay' : 'remote',
                    in_array($stage, ['unplaced', 'back to relay'], true) ? 3 : 2,
                    revision: $stage === 'mirror reconnect' ? 2 : 4,
                );
                $this->master->drain();
            } elseif (in_array($stage, ['return first', 'actions', 'second after subscribe'], true)) {
                self::assertTrue($client->isDeliveryPending('delivery', $update->data->deliveryId));
                $client->write();
                self::assertSame([], $this->read($socket));
                if ($stage === 'actions') {
                    $router->queueSignalEnvelope($parsed);
                    $client->acceptJson(json_encode(['type' => SignalTypeConstants::ACTION, 'action' => DeliveryFlowPage::CHANGE,
                        'requestId' => 'parsed-after-return'], JSON_THROW_ON_ERROR));
                    $this->master->drain();
                    self::assertSame('', PeerTestSession::drainWriter($socketToSuccessor, $retryOutput));
                    self::assertSame([], $this->worker->requests);
                }
                $this->feedPeerWire($socketToSuccessor, $retryOutput, $updateCompletion);
                $this->master->drain();
            }
            if ($olderCompletion === 'after') {
                $this->feedPeerWire($socketToRelay, $outgoing, $recoveryWire);
                $this->master->drain();
            }
            if ($olderCompletion === 'after') {
                $this->confirmOrdinaryPageWorker($socketPlacement, 'remote', 2);
                self::assertTrue($client->isDeliveryPending('delivery', $older->data->deliveryId));
                $client->write();
                self::assertSame([], $this->read($socket));
                self::assertFalse($client->isDeliveryPending('delivery', $deliveryId));
                $this->feedPeerWire($socketToRelay, $outgoing, $completionWire);
                $this->master->drain();
            }
            if ($sameSessionStop || $waitingFifo || $lateFifo) {
                $client->holdBrowserWrite = true;
                $client->write();
                $client->holdBrowserWrite = false;
                self::assertTrue($client->hasPendingWrite());
                self::assertSame([], $this->read($socket));

                $nextOrder = $this->confirmOrdinaryPageWorker($socketPlacement, $sameSessionStop ? 'relay' : 'remote', $sameSessionStop ? 3 : 2);
                $next = $this->acceptUpdate($client, ['filter' => 'refined-before-writer']);
                $this->routeOrdinaryPageRefinement($router, $next, $sameSessionStop ? 'relay' : 'remote');
                $nextId = $next->data->deliveryId;
                $nextAdmission = $client->pageReturnAdmission($nextId);
                $completionWire = null;
                if ($sameSessionStop) {
                    self::assertSame($admission->peer->session, $client->pageReturnAdmission($nextId)?->peer->session);
                    $bytes = PeerTestSession::drainWriter($socketToRelay, $outgoing);
                    Hilos::$sr = $relayRouter;
                    Hilos::$cluster = $relayCluster;
                    PlaceRequestFixture::receive($relayPlacement, 'socket', new PeerPlaceAgentDTO('owner', null, $nextOrder));
                    $this->confirmOrdinaryPageWorker($relayPlacement, 'relay', 3);
                    $relayPlacement->noteAgentStarted('owner', null, placementId: $nextOrder);
                    $relay->drain();
                    $this->feedPeerWire($relayToSocket, $returns, $bytes);
                    $relay->drain();
                    self::assertCount(1, $relayWorker->requests);
                    $relay->onAgentStopped('owner');
                    $relay->drain();
                    $lines = $this->takePeerClientSignalLines($relayToSocket, $returns);
                    $fifoId = $deliveryId;
                } else {
                    $bytes = PeerTestSession::drainWriter($socketToSuccessor, $retryOutput);
                    Hilos::$sr = $successorRouter;
                    Hilos::$cluster = $successorCluster;
                    $this->feedPeerWire($successorToSocket, $retryInput, $bytes);
                    $successor->drain();
                    self::assertCount(1, $this->heldAgentFrames($successor));
                    if ($openingAction === 'completed') {
                        $successorPlacement->noteAgentStarted('owner', null, placementId: $nextOrder);
                        $successor->drain();
                        self::assertCount(1, $successorWorker->requests);
                        $successorRouter->queueSignalEnvelope($this->ordinaryPeerPageCompletion($acceptKey, $nextId));
                        $successor->drain();
                        $completionWire = PeerTestSession::drainWriter($successorToSocket, $retryInput);
                    }
                    $this->confirmOrdinaryPageWorker($successorPlacement, 'socket', 3);
                    $successor->drain();
                    $lines = $this->takePeerClientSignalLines($successorToSocket, $retryInput);
                    $fifoId = $nextId;
                }
                self::assertCount($completionWire === null ? 1 : 0, $lines);
                if ($completionWire === null) {
                    $nextReturn = PeerDTO::fromWire($lines[0]);
                    self::assertInstanceOf(PeerClientSignalDTO::class, $nextReturn);
                    self::assertNotNull($nextReturn->pageAdmissionId);
                    self::assertSame($sameSessionStop ? null : $nextId, $nextReturn->pageRecoveryDeliveryId);
                }

                Hilos::$sr = $router;
                Hilos::$cluster = $socketCluster;
                if ($waitingFifo || $lateFifo) {
                    $localOrder = $this->confirmOrdinaryPageWorker(
                        $socketPlacement, 'socket', 3, workerStarted: $lateFifo && $openingAction === null,
                    );
                    if ($openingAction !== null && $openingAction !== 'candidate') {
                        PlaceRequestFixture::receive($socketPlacement, 'socket', new PeerPlaceAgentDTO('owner', null, $localOrder));
                        $socketPlacement->noteAgentStarted('owner', null, placementId: $localOrder);
                        self::assertTrue($localOrder->equals($socketPlacement->confirmedLocalWorkerOrder('owner')));
                    }
                }
                $earlyAction = $openingAction === 'queued' ? $this->parsePageRecoveryAction($client, 'before-fifo') : null;
                if ($lateFifo) {
                    self::assertTrue($client->isDeliveryPending('delivery', $nextId));
                    $client->write();
                    self::assertNotNull($firstOffer);
                }
                if ($openingAction !== null) {
                    self::assertNull($client->pageOpeningId('delivery'));
                    if ($completionWire !== null) {
                        $this->feedPeerWire($socketToSuccessor, $retryOutput, $completionWire);
                        $this->master->drain();
                        self::assertFalse($client->isDeliveryPending('delivery', $nextId));
                    }
                    $earlyAction ??= $this->parsePageRecoveryAction($client, 'before-fifo');
                    $router->queueSignalEnvelope($earlyAction);
                    $this->master->drain();
                    $ordinary = $openingAction === 'candidate' || $openingAction === 'completed';
                    self::assertSame($ordinary ? ['before-fifo'] : [], array_map(
                        static fn (DaemonAgentMessageDTO $message): ?string => $message->signal->data->requestId, $this->worker->requests,
                    ), 'The first local worker admission must respect the exact pending return');
                    self::assertSame($openingAction === 'candidate', $client->isDeliveryPending('delivery', $nextId));
                    if ($openingAction !== 'completed') {
                        $this->feedPeerWire($socketToSuccessor, $retryOutput, $lines[0] . "\n");
                        $this->master->drain();
                    }
                    $client->write();
                    $expected = [['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => [
                        'page' => 'delivery', 'params' => ['id' => 23, 'filter' => 'refined-before-writer'],
                    ]]];
                    if (!$ordinary) {
                        $expected[] = $this->transportActionError('before-fifo', DeliveryFlowPage::CHANGE);
                    }
                    self::assertSame($expected, $this->unpackActionPageFrames($this->read($socket)));
                    self::assertSame([], $this->read($socket));
                    return;
                }
                $this->feedPeerWire(
                    $sameSessionStop ? $socketToRelay : $socketToSuccessor,
                    $sameSessionStop ? $outgoing : $retryOutput,
                    $lines[0] . "\n",
                );
                $this->master->drain();
                self::assertSame($waitingFifo, $client->isDeliveryPending('delivery', $nextId));
                if ($lateFifo) {
                    PeerTestSession::drainWriter($socketToSuccessor, $retryOutput); // Acknowledge the received return.
                    $action = $this->parsePageRecoveryAction($client, 'after-late-fifo');
                    self::assertInstanceOf(ActionRequestSource::class, $action->signalSource);
                    self::assertSame($nextId, $action->signalSource->pageDelivery?->deliveryId);
                    if ($openingFifo) {
                        self::assertNull($client->pageOpeningId('delivery'));
                        $proofSession = $nextAdmission?->peer->session;
                        self::assertNotNull($proofSession);
                        $proofSession->session->end(PeerSessionEndReason::Left);
                        $this->master->retirePeerPageReturns($proofSession);
                        $fresh = $this->parsePageRecoveryAction($client, 'after-fifo-session-ended');
                        self::assertNotInstanceOf(ActionRequestSource::class, $fresh->signalSource);
                    }
                    $router->queueSignalEnvelope($action);
                    $this->master->drain();
                    self::assertSame([], $this->worker->requests);
                    self::assertSame('', PeerTestSession::drainWriter($socketToSuccessor, $retryOutput));
                    $client->write();
                    self::assertSame([
                        ['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => [
                            'page' => 'delivery', 'params' => ['id' => 23, 'filter' => 'refined-before-writer'],
                        ]],
                        $this->transportActionError('after-late-fifo', DeliveryFlowPage::CHANGE),
                    ], $this->unpackActionPageFrames($this->read($socket)));
                    self::assertSame([], $this->pending());
                    return;
                }
                if ($waitingFifo) {
                    $client->write();
                    self::assertNotNull($firstOffer);
                }
                $before = $this->parsePageRecoveryAction($client, 'before-fifo-wake');
                self::assertInstanceOf(ActionRequestSource::class, $before->signalSource);
                self::assertSame($fifoId, $before->signalSource->pageDelivery?->deliveryId);
                self::assertSame('owner', $before->signalSource->pageDelivery->returningAgent());
                if ($waitingFifo) {
                    if ($openingFifo) {
                        self::assertNull($client->pageOpeningId('delivery'));
                    }
                    $this->confirmOrdinaryPageWorker($socketPlacement, 'socket', 3, revision: 4);
                    $this->master->drain();
                    self::assertFalse($client->isDeliveryPending('delivery', $nextId));
                } else {
                    $client->write();
                }
                $after = $this->parsePageRecoveryAction($client, 'after-fifo-wake');
                self::assertInstanceOf(ActionRequestSource::class, $after->signalSource);
                self::assertSame($before->signalSource->pageDelivery, $after->signalSource->pageDelivery);
                if ($sameSessionStop) {
                    $admission->peer->session->session->end(PeerSessionEndReason::Left);
                    $this->master->retirePeerPageReturns($admission->peer->session);
                    $fresh = $this->parsePageRecoveryAction($client, 'after-original-session-ended');
                    self::assertNotInstanceOf(ActionRequestSource::class, $fresh->signalSource);
                }
                $router->queueSignalEnvelope($before);
                $router->queueSignalEnvelope($after);
                $this->master->drain();
                $client->write();
                self::assertSame([
                    ['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => [
                        'page' => 'delivery', 'params' => ['id' => 23, 'filter' => 'refined-before-writer'],
                    ]],
                    $this->transportActionError('before-fifo-wake', DeliveryFlowPage::CHANGE),
                    $this->transportActionError('after-fifo-wake', DeliveryFlowPage::CHANGE),
                ], $this->unpackActionPageFrames($this->read($socket)));
                self::assertSame([], $this->pending());
                return;
            }
            if ($refinesControl) {
                if (in_array($browserIntent, ['packed', 'packed veto', 'replaced writer', 'discarded'], true)) {
                    $client->holdBrowserWrite = true;
                    $client->write();
                    self::assertSame([], $this->read($socket));
                    self::assertTrue($client->hasPendingWrite());
                    $client->holdBrowserWrite = false;
                    if ($browserIntent === 'replaced writer') {
                        $socketToRelay->close();
                        socket_close($outgoing);
                        [, $socketToRelay, $outgoing] = $this->connectPeer('socket', 'relay', $socketPeer);
                        self::assertTrue($admission->peer->session->attachTo($socketToRelay, 0));
                    }
                    if ($ordinaryStop) {
                        $client->acceptJson(json_encode(['type' => SignalTypeConstants::ACTION, 'action' => DeliveryFlowPage::CHANGE,
                            'requestId' => 'captured-by-first-return'], JSON_THROW_ON_ERROR));
                        $captured = $router->getNextQueuedSignal();
                        self::assertInstanceOf(ActionRequestSource::class, $captured?->signalSource);
                        self::assertSame($deliveryId, $captured->signalSource->pageDelivery?->deliveryId);
                        if ($browserIntent === 'discarded') {
                            $admission->peer->session->session->end(PeerSessionEndReason::Left);
                            $this->master->retirePeerPageReturns($admission->peer->session);
                            $client->write();
                            self::assertSame([], $this->read($socket));
                        }
                    }
                    $browserIntent = null;
                }
                if ($vetoesUpdate) {
                    $router->deliveryPageUsesInstanceParam = true;
                    $refused ??= $this->acceptUpdate($client, ['id' => 24]);
                    $client->write();
                    self::assertSame([], $this->read($socket));
                    $router->queueSignalEnvelope($refused);
                    $this->master->drain();
                    $browserIntent = null;
                    self::assertFalse($client->isDeliveryPending('delivery', $refused->data->deliveryId));
                    self::assertSame(['id' => 23, 'filter' => 'current'], $router->pageSubscription($acceptKey)->params);
                    $router->deliveryPageUsesInstanceParam = false;
                } else {
                    if ($offersControl) {
                        $client->write();
                        self::assertNotNull($firstOffer);
                        $client->sendFrame('{"type":"toast","data":"after the control"}');
                    }
                    $refined = $this->acceptUpdate($client, ['filter' => 'refined-before-writer']);
                    if (!$offersControl) {
                        $client->write();
                        self::assertSame([], $this->read($socket));
                    }
                    $this->routeOrdinaryPageRefinement($router, $refined, 'remote');
                    $bytes = PeerTestSession::drainWriter($socketToSuccessor, $retryOutput);
                    Hilos::$sr = $successorRouter;
                    Hilos::$cluster = $successorCluster;
                    $this->feedPeerWire($successorToSocket, $retryInput, $bytes);
                    $successor->drain();
                    if ($stage === 'second return') {
                        self::assertSame([], $successorWorker->requests);
                        self::assertCount(1, $this->heldAgentFrames($successor));
                        $this->confirmOrdinaryPageWorker($successorPlacement, 'socket', 3);
                        $successor->drain();
                    } elseif ($ordinaryStop) {
                        self::assertCount(1, $successorWorker->requests);
                        $successor->onAgentStopped('owner');
                        $successor->drain();
                    } else {
                        self::assertCount(1, $successorWorker->requests);
                        $this->handle(array_pop($successorWorker->requests)->signal);
                        $successor->drain();
                    }
                    if ($ordinaryStop) {
                        $stopLines = $this->takePeerClientSignalLines($successorToSocket, $retryInput);
                        self::assertCount(1, $stopLines);
                        $stop = PeerDTO::fromWire($stopLines[0]);
                        self::assertInstanceOf(PeerClientSignalDTO::class, $stop);
                        self::assertSame(SignalConstants::PAGE_RESUBSCRIBE, $stop->signal->signalName->getName());
                        self::assertNotNull($stop->pageAdmissionId);
                        self::assertNull($stop->pageRecoveryDeliveryId);
                        $bytes = $stopLines[0] . "\n";
                    } else {
                        $bytes = PeerTestSession::drainWriter($successorToSocket, $retryInput);
                    }
                    Hilos::$sr = $router;
                    Hilos::$cluster = $socketCluster;
                    $this->feedPeerWire($socketToSuccessor, $retryOutput, $bytes);
                    $this->master->drain();
                    self::assertFalse($client->isDeliveryPending('delivery', $refined->data->deliveryId));
                    if ($stage === 'second return') {
                        if ($actionsAroundBasisChange) {
                            $client->acceptJson(json_encode(['type' => SignalTypeConstants::ACTION, 'action' => DeliveryFlowPage::CHANGE,
                                'requestId' => 'first-basis'], JSON_THROW_ON_ERROR));
                            $this->master->drain();
                        }
                        $admission->peer->session->session->end(PeerSessionEndReason::Left);
                        $this->master->retirePeerPageReturns($admission->peer->session);
                        if ($actionsAroundBasisChange) {
                            $client->acceptJson(json_encode(['type' => SignalTypeConstants::ACTION, 'action' => DeliveryFlowPage::CHANGE,
                                'requestId' => 'second-basis'], JSON_THROW_ON_ERROR));
                            $this->master->drain();
                            $outbound = PeerTestSession::drainWriter($socketToSuccessor, $retryOutput);
                            foreach (explode("\n", trim($outbound)) as $line) {
                                if ($line !== '') {
                                    self::assertNotInstanceOf(PeerSignalDTO::class, PeerDTO::fromWire($line));
                                }
                            }
                            self::assertSame([], $this->worker->requests);
                        }
                    }
                    if ($ordinaryStop && $admission->peer->session->session->endReason() === null) {
                        $admission->peer->session->session->end(PeerSessionEndReason::Left);
                        $this->master->retirePeerPageReturns($admission->peer->session);
                    }
                    if ($browserIntent === 'identity changed') {
                        $this->browser->identity = ConnectionIdentity::resolved(41);
                    } elseif ($browserIntent !== null) {
                        $client->acceptJson('{"type":"page_unsubscribe","page":"delivery"}');
                        $this->master->drain();
                        if ($browserIntent === 'reopen') {
                            $reopened = $this->subscribe($client, params: ['id' => 23, 'filter' => 'fresh']);
                        }
                    }
                }
            }
            if ($twoSubscribeReturns) {
                $client->holdBrowserWrite = true;
                $client->write();
                $client->holdBrowserWrite = false;
                $admission->peer->session->session->end(PeerSessionEndReason::Left);
                $this->master->retirePeerPageReturns($admission->peer->session);
            }
            if ($browserIntent !== 'session ended') {
                self::assertFalse($client->isDeliveryPending('delivery', $deliveryId));
            }
            self::assertFalse($client->refuseRecoveryAdmission);
            $client->write();
            if ($offersControl) {
                $client->write();
            }
            $frames = $this->read($socket);
            if ($browserIntent !== 'session ended') {
                self::assertNull($client->pageReturnAdmission($deliveryId));
                $this->feedPeerWire($socketToRelay, $outgoing, $recoveryWire);
                $this->master->drain();
                $client->write();
                self::assertSame([], $this->read($socket));
            }
            if (!$placementFirst && !$waitsForPlacement && $olderCompletion !== 'after' && !$legacyReturn) {
                $this->confirmOrdinaryPageWorker($socketPlacement, 'remote', 2);
            }
            if ($browserIntent !== null) {
                self::assertSame([], $frames);
                if (isset($reopened)) {
                    self::assertTrue($client->isDeliveryPending('delivery', $reopened->data->deliveryId));
                }
                return;
            }

            $fullParams = [
                'id' => 23,
                'filter' => $refinesControl && !$vetoesUpdate && !$startsWrite ? 'refined-before-writer' : ($decimal ? 23 : 'current'),
            ];
            $control = ['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => ['page' => 'delivery', 'params' => $fullParams]];
            if ($stage === 'actions') {
                self::assertSame([
                    $this->transportActionError('parsed-before-return', DeliveryFlowPage::CHANGE),
                    $this->transportActionError('parsed-after-return', DeliveryFlowPage::CHANGE),
                    $control,
                ], $this->unpackActionPageFrames($frames));
            } elseif ($actionsAroundBasisChange) {
                self::assertSame([
                    $control,
                    $this->transportActionError('first-basis', DeliveryFlowPage::CHANGE),
                    $this->transportActionError('second-basis', DeliveryFlowPage::CHANGE),
                ], $this->unpackActionPageFrames($frames));
            } elseif ($offersControl) {
                self::assertSame([$control, ['type' => 'toast', 'data' => 'after the control']], $this->unpackActionPageFrames($frames));
            } else {
                self::assertSame([$control], $frames);
            }
            self::assertSame([], $this->pending());
            if ($legacyReturn || $ordinaryStop) {
                if ($ordinaryStop) {
                    $router->queueSignalEnvelope($captured);
                }
                $client->acceptJson(json_encode(['type' => SignalTypeConstants::ACTION, 'action' => DeliveryFlowPage::CHANGE,
                    'requestId' => 'after-ordinary-return'], JSON_THROW_ON_ERROR));
                $this->master->drain();
                $client->write();
                self::assertSame($ordinaryStop ? [$this->transportActionError('captured-by-first-return', DeliveryFlowPage::CHANGE)] : [],
                    $this->unpackActionPageFrames($this->read($socket)));
                $action = $ordinaryStop ? $this->takePeerPageAction($socketToSuccessor, $retryOutput)
                    : $this->takePeerPageAction($socketToRelay, $outgoing);
                self::assertSame('after-ordinary-return', $action->signal->data->requestId);
                self::assertNull($action->actionPageDeliveryId);
                return;
            }
            if ($firstSubscribe) {
                self::assertNull($client->pageOpeningId('delivery'));
            }
            if ($stage === 'second return' || $twoSubscribeReturns) {
                return;
            }

            $client->acceptJson(json_encode(['type' => 'page_subscribe', 'page' => 'delivery', 'params' => $control['data']['params']],
                JSON_THROW_ON_ERROR));
            $retry = $router->getNextQueuedSignal();
            self::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $retry?->data);
            $router->subscribeToPage('delivery', $retry->data);
            $router->bindPageAgent($acceptKey, 'delivery', 'owner', null, 'remote');
            $this->master->route($retry, new RemoteAgentDestination('remote', 'owner'), $this->worker, $socketPeer);
            $bytes = PeerTestSession::drainWriter($socketToSuccessor, $retryOutput);
            Hilos::$sr = $successorRouter;
            Hilos::$cluster = $successorCluster;
            $this->feedPeerWire($successorToSocket, $retryInput, $bytes);
            $successor->drain();
            self::assertCount(1, $successorWorker->requests);
            self::assertSame($fullParams, $successorWorker->requests[0]->signal->data->params);
            self::assertNotSame($deliveryId, $successorWorker->requests[0]->signal->data->deliveryId);
        } finally {
            if ($policyReturn) {
                new ReflectionMethod(DaemonManager::class, 'detachPageMirrorReader')->invoke($this->master);
            }
            foreach ([[$socketToRelay, $outgoing], [$relayToSocket, $returns], [$socketToSuccessor, $retryOutput],
                [$successorToSocket, $retryInput]] as [$link, $reader]) {
                $link->close();
                socket_close($reader);
            }
            Hilos::$cluster = $previousCluster;
            Hilos::$sr = $router;
            $app->setValue(null, $previousApp);
        }
    }

    /**
     * @param DeliveryFlowClient $client Socket parsing the action in browser order
     * @param string $requestId Original browser correlation
     * @return SignalDTO Action captured before its first dispatch
     */
    private function parsePageRecoveryAction(DeliveryFlowClient $client, string $requestId): SignalDTO
    {
        $client->acceptJson(json_encode([
            'type' => SignalTypeConstants::ACTION, 'action' => DeliveryFlowPage::CHANGE, 'requestId' => $requestId,
        ], JSON_THROW_ON_ERROR));
        $action = Hilos::$sr->getNextQueuedSignal();
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $action?->data);

        return $action;
    }

    /**
     * @param DeliveryFlowRouter $router Socket master's registry and routing fixture
     * @param SignalDTO $update Update parsed from the browser
     * @param string $nodeId Serving peer chosen for this revision
     */
    private function routeOrdinaryPageRefinement(DeliveryFlowRouter $router, SignalDTO $update, string $nodeId): void
    {
        $router->deliveryUpdateDestination = new RemoteAgentDestination($nodeId, 'owner');
        try {
            $router->queueSignalEnvelope($update);
            $this->master->drain();
        } finally {
            $router->deliveryUpdateDestination = null;
        }
    }

    /**
     * @param PeerLink $link Socket master's peer writer
     * @param Socket $reader Receiver of the peer wire
     * @return PeerSignalDTO The one forwarded action among transport acknowledgments
     */
    private function takePeerPageAction(PeerLink $link, Socket $reader): PeerSignalDTO
    {
        $wire = PeerTestSession::drainWriter($link, $reader);
        $frames = $wire === '' ? [] : array_map(PeerDTO::fromWire(...), explode("\n", trim($wire)));
        $actions = array_values(array_filter($frames, static fn (PeerDTO $frame): bool => $frame instanceof PeerSignalDTO
            && $frame->signal->data instanceof WebSocketActionSignalDTO));
        self::assertCount(1, $actions);
        return $actions[0];
    }

    /** @param string $stage Delivery boundary at which the action follows the page request */
    #[TestWith(['fifo'])]
    #[TestWith(['update fifo'])]
    #[TestWith(['refusal before placement proof'])]
    #[TestWith(['policy restart on relay'])]
    #[TestWith(['worker already received action'])]
    #[TestWith(['legacy peer'])]
    #[TestWith(['late at relay'])]
    #[TestWith(['writer replaced'])]
    #[TestWith(['session ended'])]
    #[TestWith(['starts on relay'])]
    #[TestWith(['socket sees return first'])]
    #[TestWith(['socket sees placement first'])]
    #[TestWith(['old return before confirmation'])]
    #[TestWith(['old return after confirmation'])]
    #[TestWith(['socket loses last return basis'])]
    #[TestWith(['socket loses return during update'])]
    #[TestWith(['local replacement report'])]
    #[TestWith(['route candidate without worker proof'])]
    #[TestWith(['resubscribes before action dispatch'])]
    #[TestWith(['no request id'])]
    public function testPageActionCannotOvertakeItsOrdinaryPageReturn(string $stage): void
    {
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $app->setValue(null, DeliveryFlowActionHilos::class);
        $this->pages = new PageSignalRouter($this->factory, new ActionRouteConfig(DeliveryFlowActionHilos::getPageActionRoutes()));
        $router = Hilos::$sr;
        $previousCluster = Hilos::$cluster;
        [$client, $socket] = $this->connect(ClusterAcceptKey::compose('socket', str_repeat('a', ClusterAcceptKey::RANDOM_LENGTH)));
        [$neighbor, $neighborSocket] = $this->connect(ClusterAcceptKey::compose('socket', str_repeat('b', ClusterAcceptKey::RANDOM_LENGTH)));
        [$socketPeer, $toRelay, $outgoing] = $this->connectPeer('socket', 'relay', logicalSession: true);
        [$relayPeer, $toSocket, $returns] = $this->connectPeer('relay', 'socket', logicalSession: $stage !== 'session ended');
        [, $direct, $directOutput] = $this->connectPeer('socket', 'remote', $socketPeer, logicalSession: true);
        [$remotePeer, $fromSocket, $directInput] = $this->connectPeer('remote', 'socket', logicalSession: true);
        [, $relayed, $relayOutput] = $this->connectPeer('relay', 'remote', $relayPeer, logicalSession: true);
        [, $fromRelay, $relayInput] = $this->connectPeer('remote', 'relay', $remotePeer, logicalSession: true);
        $links = [[$toRelay, $outgoing], [$toSocket, $returns], [$direct, $directOutput], [$fromSocket, $directInput],
            [$relayed, $relayOutput], [$fromRelay, $relayInput]];
        $workerAlreadyReceivedAction = $stage === 'worker already received action';
        $losesBasis = in_array($stage, ['socket loses last return basis', 'socket loses return during update'], true);
        $sendAction = static function (DeliveryFlowClient $tab, ?string $requestId, string $action = DeliveryFlowPage::CHANGE): void {
            $tab->acceptJson(json_encode(array_filter([
                'type' => SignalTypeConstants::ACTION, 'action' => $action, 'requestId' => $requestId,
            ], static fn (?string $value): bool => $value !== null), JSON_THROW_ON_ERROR));
        };
        try {
            if ($stage === 'update fifo') {
                Hilos::$cluster = null;
                $opening = $this->subscribe($client, params: ['id' => 23, 'filter' => 'all']);
                $this->deliver($this->ordinaryPeerPageCompletion($client->acceptKey, $opening->data->deliveryId), $client);
            }
            $this->master->registerServer($socketPeer);
            $socketCluster = new ClusterContext();
            Hilos::$cluster = $socketCluster;
            $socketCluster->registerLeadership(new SnapshotTestLeadership('socket', 1));
            $socketCluster->registerClientSignalSink($this->master);
            $executor = $this->createStub(PlacementExecutor::class);
            $executor->method('placementProfile')->willReturn(ResourceProfile::none());
            $executor->method('executePlacement')->willReturn(1);
            $executor->method('placedWorkerId')->willReturn(1);
            $mesh = $this->createStub(PlacementMesh::class);
            $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
            $socketPlacement = new ClusterPlacement('socket', $mesh, $executor);
            $socketCluster->registerPlacement($socketPlacement);
            $socketCluster->registerWorkerPlacement($socketPlacement);
            $this->confirmOrdinaryPageWorker(
                $socketPlacement, 'relay', $stage === 'policy restart on relay' || $workerAlreadyReceivedAction ? 2 : 1,
            );

            $relay = new DeliveryFlowMaster();
            $relayRouter = Hilos::$sr;
            $relayWorker = new DeliveryFlowWorkerServer($workerAlreadyReceivedAction ? $relay->getAgentManagerDaemon() : null);
            $relay->registerServer($relayWorker);
            $relay->registerServer($relayPeer);
            $localStart = $workerAlreadyReceivedAction || in_array($stage, ['starts on relay', 'policy restart on relay'], true);
            $relayPlacement = $this->beginRelayRecovery(localWorker: $localStart ? 1 : null);
            $relayCluster = Hilos::$cluster;
            $this->registerPagePeer($relayCluster, $relay, 'relay', $client->acceptKey);
            $relayCluster->registerClientSignalSink($relay);
            $origin = $stage === 'session ended'
                ? $this->installPeerSession($relayPeer, $toSocket, 'socket') : $toSocket->nodeSession();
            self::assertNotNull($origin);

            $remote = new DeliveryFlowMaster();
            $remoteRouter = Hilos::$sr;
            $remoteWorker = new DeliveryFlowWorkerServer();
            $remote->registerServer($remoteWorker);
            $remote->registerServer($remotePeer);
            $remoteCluster = new ClusterContext();
            $this->registerPagePeer($remoteCluster, $remote, 'remote', $client->acceptKey);

            Hilos::$sr = $router;
            Hilos::$cluster = $socketCluster;
            $client->acceptJson($stage === 'update fifo'
                ? '{"type":"page_update_subscription","page":"delivery","params":{"filter":"current"}}'
                : '{"type":"page_subscribe","page":"delivery","params":{"id":23}}');
            $this->master->drain();
            self::assertTrue($toRelay->hasPendingWrite());
            $behind = $workerAlreadyReceivedAction || in_array($stage, [
                'fifo', 'update fifo', 'legacy peer', 'writer replaced', 'session ended', 'starts on relay',
                'no request id', 'refusal before placement proof', 'old return before confirmation', 'old return after confirmation',
            ], true);
            if ($behind) {
                $sendAction($client, $stage === 'no request id' ? null : 'before-return');
                if ($stage === 'fifo') {
                    $sendAction($neighbor, 'neighbor');
                    $sendAction($client, 'agent', DeliveryFlowAgent::CHANGE);
                }
                $this->master->drain();
            }
            $wire = PeerTestSession::drainWriter($toRelay, $outgoing);
            $fields = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), explode("\n", trim($wire)));
            if ($behind) {
                self::assertSame($fields[0][PeerSignalDTO::FIELD_SIGNAL]['data']['deliveryId'], $fields[1]['actionPageDeliveryId']);
                self::assertArrayNotHasKey('actionPageDeliveryId', $fields[1][PeerSignalDTO::FIELD_SIGNAL]);
                self::assertArrayNotHasKey('actionPageDeliveryId', $fields[1][PeerSignalDTO::FIELD_SIGNAL]['data']);
            }
            if ($stage === 'fifo') {
                self::assertArrayNotHasKey('actionPageDeliveryId', $fields[2]);
                self::assertArrayNotHasKey('actionPageDeliveryId', $fields[3]);
            }
            if ($stage === 'legacy peer') {
                unset($fields[1]['actionPageDeliveryId']);
                $wire = implode("\n", array_map(static fn (array $frame): string => json_encode($frame, JSON_THROW_ON_ERROR), $fields)) . "\n";
            }
            Hilos::$sr = $relayRouter;
            Hilos::$cluster = $relayCluster;
            $this->feedPeerWire($toSocket, $returns, $wire);
            $relay->drain();
            self::assertCount($stage === 'fifo' ? 4 : ($behind ? 2 : 1), $this->heldAgentFrames($relay));
            self::assertSame([], $relayWorker->requests);
            if ($stage === 'writer replaced') {
                PeerTestSession::drainWriter($toSocket, $returns);
                $toSocket->close();
                [, $toSocket, $returns] = $this->connectPeer('relay', 'socket', $relayPeer);
                $links[] = [$toSocket, $returns];
                self::assertTrue($origin->attachTo($toSocket, 0));
            }
            if ($stage === 'session ended') {
                $origin->session->end(PeerSessionEndReason::Left);
                $relay->drain();
                self::assertSame([], $this->heldAgentFrames($relay));
                self::assertSame([], $this->pending($relay));
                self::assertFalse($origin->hasKnownActionRefusal());
                $this->confirmOrdinaryPageWorker($relayPlacement, 'remote', 2);
                $relay->drain();
                self::assertFalse($relayed->hasPendingWrite());
                self::assertSame([], $relayWorker->requests);
                return;
            }
            if ($localStart) {
                if ($workerAlreadyReceivedAction) {
                    [$workerLink, $workerReader] = $this->connectSharedWorker($relayWorker, $relay->getAgentManagerDaemon(), new DeliveryFlowAgent());
                    $relayWorker->useWorkerAdmission = true;
                }
                $order = new PlacementId('socket', 1, 2);
                PlaceRequestFixture::receive($relayPlacement, 'socket', new PeerPlaceAgentDTO('owner', null, $order));
                $this->confirmOrdinaryPageWorker($relayPlacement, 'relay', 2);
                $relayPlacement->noteAgentStarted('owner', null, placementId: $order);
                $relay->drain();
                self::assertSame([], $this->heldAgentFrames($relay));
                if ($workerAlreadyReceivedAction) {
                    $workerLink->write();
                    $workerFrames = explode("\n", trim($this->readBytes($workerReader)));
                    self::assertCount(2, $workerFrames);
                    $offered = WorkerDTO::factoryWorkerDTO($workerFrames[1]);
                    self::assertInstanceOf(DaemonAgentMessageDTO::class, $offered);
                    self::assertInstanceOf(WebSocketActionSignalDTO::class, $offered->signal->data);
                    self::assertSame('before-return', $offered->signal->data->requestId);
                    $this->confirmOrdinaryPageWorker($socketPlacement, 'remote', 3);
                    $relay->onAgentStopped('owner');
                    $relay->drain();

                    $wire = PeerTestSession::drainWriter($toSocket, $returns);
                    Hilos::$sr = $router;
                    Hilos::$cluster = $socketCluster;
                    $this->feedPeerWire($toRelay, $outgoing, $wire);
                    $this->master->drain();
                    $client->write();
                    self::assertSame([['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => ['page' => 'delivery', 'params' => ['id' => 23]]]],
                        $this->unpackActionPageFrames($this->read($socket)));
                    self::assertFalse($direct->hasPendingWrite());
                    self::assertFalse($relayed->hasPendingWrite());
                    return;
                }
                self::assertCount($behind ? 2 : 1, $relayWorker->requests);
                self::assertFalse($relayed->hasPendingWrite());
                self::assertSame([], $this->takePeerClientSignalLines($toSocket, $returns));
                if ($stage === 'starts on relay') {
                    self::assertSame('before-return', $relayWorker->requests[1]->signal->data->requestId);
                    return;
                }
                $relay->onAgentStopped('owner');
                $relay->drain();
                [$stopLine] = $this->takePeerClientSignalLines($toSocket, $returns);
                $stop = PeerDTO::fromWire($stopLine);
                self::assertInstanceOf(PeerClientSignalDTO::class, $stop);
                self::assertNotNull($stop->pageAdmissionId);
                self::assertNull($stop->pageRecoveryDeliveryId);
                $stopWire = $stopLine . "\n";
                Hilos::$sr = $router;
                Hilos::$cluster = $socketCluster;
                $this->feedPeerWire($toRelay, $outgoing, $stopWire);
                $this->master->drain();
                $sendAction($client, 'after-restart');
                $this->master->drain();
                $client->write();
                self::assertSame([['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => ['page' => 'delivery', 'params' => ['id' => 23]]]],
                    $this->unpackActionPageFrames($this->read($socket)));
                $nextWire = PeerTestSession::drainWriter($toRelay, $outgoing);
                Hilos::$sr = $relayRouter;
                Hilos::$cluster = $relayCluster;
                $relayPlacement->noteAgentStarted('owner', null, placementId: $order);
                $this->feedPeerWire($toSocket, $returns, $nextWire);
                $relay->drain();
                self::assertCount(2, $relayWorker->requests);
                self::assertSame('after-restart', $relayWorker->requests[1]->signal->data->requestId);
                return;
            }
            $this->confirmOrdinaryPageWorker($relayPlacement, 'remote', 2);
            $relay->drain();
            self::assertSame([], $this->heldAgentFrames($relay));
            if ($stage === 'late at relay') {
                Hilos::$sr = $router;
                Hilos::$cluster = $socketCluster;
                $sendAction($client, 'before-return');
                $this->master->drain();
                $late = PeerTestSession::drainWriter($toRelay, $outgoing);
                Hilos::$sr = $relayRouter;
                Hilos::$cluster = $relayCluster;
                $this->feedPeerWire($toSocket, $returns, $late);
                $relay->drain();
            }
            $forwarded = PeerTestSession::drainWriter($relayed, $relayOutput);
            if ($forwarded !== '') {
                foreach (explode("\n", trim($forwarded)) as $line) {
                    self::assertArrayNotHasKey('actionPageDeliveryId', json_decode($line, true, flags: JSON_THROW_ON_ERROR));
                }
                Hilos::$sr = $remoteRouter;
                Hilos::$cluster = $remoteCluster;
                $this->feedPeerWire($fromRelay, $relayInput, $forwarded);
                $remote->drain();
            }
            self::assertSame($stage === 'fifo' ? ['neighbor', 'agent'] : [],
                array_map(static fn (DaemonAgentMessageDTO $message): ?string => $message->signal->data->requestId, $remoteWorker->requests),
                'Only independent actions may reach the replacement worker after the return');
            $remoteWorker->requests = [];
            $wire = PeerTestSession::drainWriter($toSocket, $returns);
            if (in_array($stage, ['old return before confirmation', 'old return after confirmation'], true)) {
                $wire = implode("\n", array_map(static function (string $line): string {
                    $frame = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                    unset($frame[PeerClientSignalDTO::FIELD_PAGE_RECOVERY_DELIVERY_ID]);
                    return json_encode($frame, JSON_THROW_ON_ERROR);
                }, explode("\n", trim($wire)))) . "\n";
            }

            Hilos::$sr = $router;
            Hilos::$cluster = $socketCluster;
            if ($stage === 'local replacement report') {
                $order = $this->confirmOrdinaryPageWorker($socketPlacement, 'socket', 2, workerStarted: false);
                PlaceRequestFixture::receive($socketPlacement, 'socket', new PeerPlaceAgentDTO('owner', null, $order));
                self::assertNull($socketPlacement->confirmedLocalWorkerOrder('owner'));
                $socketPlacement->noteAgentStarted('owner', null, placementId: $order);
                self::assertTrue($order->equals($socketPlacement->confirmedLocalWorkerOrder('owner')));
                self::assertNull($socketPlacement->confirmedWorkerOrder('owner', 'socket'));

                $sendAction($client, 'before-return');
                $this->master->drain();
                self::assertSame([], $this->worker->requests, 'The first local worker admission must wait for the page to reopen');
                $this->feedPeerWire($toRelay, $outgoing, $wire);
                $this->master->drain();
                $client->write();
                self::assertSame([
                    ['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => ['page' => 'delivery', 'params' => ['id' => 23]]],
                    $this->transportActionError('before-return', DeliveryFlowPage::CHANGE),
                ], $this->unpackActionPageFrames($this->read($socket)));
                $client->acceptJson('{"type":"page_subscribe","page":"delivery","params":{"id":23}}');
                $this->master->drain();
                $sendAction($client, 'new-opening');
                $this->master->drain();
                self::assertCount(2, $this->worker->requests);
                self::assertSame('new-opening', $this->worker->requests[1]->signal->data->requestId);
                return;
            }
            $early = $stage === 'socket sees placement first';
            if ($stage === 'route candidate without worker proof') {
                $order = new PlacementId('socket', 1, 2);
                $record = new PlacementRecord('owner', null, 'remote', PlacementState::Started, placementId: $order, workerStarted: false);
                PlacementTopicsFixture::receiveView($socketPlacement, 'socket', new PlacementView(
                    'socket', ['remote' => [new PeerPlacedAgentEntry('owner', null)]], new PlacementSnapshot('socket', 1, 2, [$record]),
                ));
                $sendAction($client, 'unconfirmed-candidate');
                $this->master->drain();
                $candidateWire = PeerTestSession::drainWriter($direct, $directOutput);
                $ordinary = PeerDTO::fromWire(trim($candidateWire));
                self::assertInstanceOf(PeerSignalDTO::class, $ordinary);
                self::assertSame('unconfirmed-candidate', $ordinary->signal->data->requestId);
                self::assertNull($ordinary->actionPageDeliveryId);
                $client->write();
                self::assertSame([], $this->read($socket));
                Hilos::$sr = $remoteRouter;
                Hilos::$cluster = $remoteCluster;
                $this->feedPeerWire($fromSocket, $directInput, $candidateWire);
                $remote->drain();
                self::assertCount(1, $remoteWorker->requests);
                $remoteWorker->requests = [];
                Hilos::$sr = $router;
                Hilos::$cluster = $socketCluster;
                $this->confirmOrdinaryPageWorker($socketPlacement, 'remote', 3);
            }
            if ($early) {
                $this->confirmOrdinaryPageWorker($socketPlacement, 'remote', 2);
                $sendAction($client, 'before-return');
                $this->master->drain();
                self::assertFalse($direct->hasPendingWrite(), 'The replacement cannot overtake the exact page return');
            }
            if ($stage === 'old return after confirmation') {
                $this->confirmOrdinaryPageWorker($socketPlacement, 'remote', 2);
            }
            if ($stage === 'refusal before placement proof') {
                $this->confirmOrdinaryPageWorker($socketPlacement, 'remote', 2, workerStarted: false);
            }
            if ($stage === 'socket loses return during update') {
                $refinement = $this->acceptUpdate($client, ['filter' => 'current']);
                $sendAction($client, 'captured-before-expiry');
                $captured = $router->getNextQueuedSignal();
                self::assertInstanceOf(WebSocketActionSignalDTO::class, $captured?->data);
            }
            $this->feedPeerWire($toRelay, $outgoing, $wire);
            $this->master->drain();
            if ($stage === 'refusal before placement proof') {
                $client->write();
                self::assertSame([], $this->read($socket));
                self::assertNotNull($client->pendingPageSubscribe());
                self::assertTrue($client->hasReturnedPageOpening());
                $sendAction($client, 'while-awaiting-placement');
                $this->master->drain();
                foreach ([[$direct, $directOutput], [$toRelay, $outgoing]] as [$link, $reader]) {
                    $outbound = PeerTestSession::drainWriter($link, $reader);
                    foreach (explode("\n", trim($outbound)) as $line) {
                        if ($line !== '') {
                            self::assertNotInstanceOf(PeerSignalDTO::class, PeerDTO::fromWire($line));
                        }
                    }
                }
            }
            if (!$early && $stage !== 'route candidate without worker proof') {
                $this->confirmOrdinaryPageWorker($socketPlacement, 'remote', 2, revision: $stage === 'refusal before placement proof' ? 3 : null);
                $this->master->drain();
            }
            if ($losesBasis) {
                $client->holdBrowserWrite = true;
                $client->write();
                $client->holdBrowserWrite = false;
                if (!isset($captured)) {
                    $sendAction($client, 'captured-before-expiry');
                    $captured = $router->getNextQueuedSignal();
                    self::assertInstanceOf(WebSocketActionSignalDTO::class, $captured?->data);
                }
                $session = $toRelay->nodeSession();
                $session->session->end(PeerSessionEndReason::Left);
                $this->master->retirePeerPageReturns($session);
                $router->queueSignalEnvelope($captured);
            }
            $sendAction($client, 'after-return');
            if ($stage === 'old return before confirmation' || $losesBasis) {
                $this->master->drain();
                $action = PeerTestSession::drainWriter($direct, $directOutput);
                self::assertNotSame('', $action);
                if ($losesBasis) {
                    $frame = DeliveryFrame::fromJson('{"type":"toast","data":"live scoped publication"}');
                    self::assertSame(BrowserDeliveryAdmission::Accepted,
                        $client->admitDeliveryFrame($frame->withPageScope($client->pageOpeningId('delivery'))));
                }
                $client->write();
                $signals = $this->unpackActionPageFrames($this->read($socket));
                if ($losesBasis) {
                    self::assertSame([
                        $this->transportActionError('captured-before-expiry', DeliveryFlowPage::CHANGE),
                        ['type' => 'toast', 'data' => 'live scoped publication'],
                    ], $signals);
                } else {
                    self::assertEqualsCanonicalizing([
                        ['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => ['page' => 'delivery', 'params' => ['id' => 23]]],
                        $this->transportActionError('before-return', DeliveryFlowPage::CHANGE),
                    ], $signals);
                }
                Hilos::$sr = $remoteRouter;
                Hilos::$cluster = $remoteCluster;
                $this->feedPeerWire($fromSocket, $directInput, $action);
                $remote->drain();
                self::assertCount(1, $remoteWorker->requests);
                self::assertSame('after-return', $remoteWorker->requests[0]->signal->data->requestId);
                if (isset($refinement)) {
                    self::assertTrue($client->isDeliveryPending('delivery', $refinement->data->deliveryId));
                }
                return;
            }
            $reopened = $stage === 'resubscribes before action dispatch';
            if ($reopened) {
                $client->acceptJson('{"type":"page_subscribe","page":"delivery","params":{"id":23}}');
            }
            $this->master->drain();
            self::assertSame($reopened, $direct->hasPendingWrite());

            $client->write();
            $neighbor->write();
            $frames = $this->read($socket);
            self::assertSame([], $this->read($neighborSocket));
            $errors = [];
            if (($behind && $stage !== 'no request id') || $early || $stage === 'late at relay') {
                $errors[] = 'before-return';
            }
            if ($stage === 'refusal before placement proof') {
                $errors[] = 'while-awaiting-placement';
            }
            $errors[] = 'after-return';
            $params = $stage === 'update fifo' ? ['id' => 23, 'filter' => 'current'] : ['id' => 23];
            $browserFrames = $this->unpackActionPageFrames($frames);
            if (!$reopened) {
                $recoveries = array_values(array_filter(
                    $browserFrames, static fn (array $frame): bool => $frame['type'] === SignalConstants::PAGE_RESUBSCRIBE,
                ));
                self::assertSame([['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => ['page' => 'delivery', 'params' => $params]]], $recoveries);
            }
            $expected = array_map(fn (string $id): array => $this->transportActionError($id, DeliveryFlowPage::CHANGE), $errors);
            if (!$reopened) {
                self::assertSame($expected, array_values(array_filter(
                    $browserFrames, static fn (array $frame): bool => $frame['type'] === SignalConstants::ACTION_ERROR,
                )));
            }

            if (!$reopened) {
                $client->acceptJson(json_encode(['type' => 'page_subscribe', 'page' => 'delivery', 'params' => $params], JSON_THROW_ON_ERROR));
                $this->master->drain();
            }
            $retry = PeerTestSession::drainWriter($direct, $directOutput);
            Hilos::$sr = $remoteRouter;
            Hilos::$cluster = $remoteCluster;
            $this->feedPeerWire($fromSocket, $directInput, $retry);
            $remote->drain();
            self::assertCount(1, $remoteWorker->requests);
            $this->handle($remoteWorker->requests[0]->signal);
            $remote->drain();
            $answer = PeerTestSession::drainWriter($fromSocket, $directInput);
            Hilos::$sr = $router;
            Hilos::$cluster = $socketCluster;
            $this->feedPeerWire($direct, $directOutput, $answer);
            $this->master->drain();
            $client->write();
            $answerFrames = $this->unpackActionPageFrames($this->read($socket));
            self::assertContains(SignalTypeConstants::PAGE_RESPONSE, array_column($answerFrames, 'type'));
            if ($reopened) {
                $combined = [...$browserFrames, ...$answerFrames];
                self::assertSame($expected, array_values(array_filter(
                    $combined, static fn (array $frame): bool => $frame['type'] === SignalConstants::ACTION_ERROR,
                )));
                self::assertNotContains(SignalConstants::PAGE_RESUBSCRIBE, array_column($combined, 'type'));
            } else {
                self::assertNotContains(SignalConstants::ACTION_ERROR, array_column($answerFrames, 'type'));
            }

            $sendAction($client, 'new-opening');
            $this->master->drain();
            $action = PeerTestSession::drainWriter($direct, $directOutput);
            foreach (explode("\n", trim($action)) as $line) {
                self::assertArrayNotHasKey('actionPageDeliveryId', json_decode($line, true, flags: JSON_THROW_ON_ERROR));
            }
            Hilos::$sr = $remoteRouter;
            Hilos::$cluster = $remoteCluster;
            $this->feedPeerWire($fromSocket, $directInput, $action);
            $remote->drain();
            self::assertCount(2, $remoteWorker->requests);
            $command = $remoteWorker->requests[1]->signal->data;
            self::assertInstanceOf(WebSocketActionSignalDTO::class, $command);
            self::assertSame('new-opening', $command->requestId);
            self::assertSame([], $this->factory->page()->actionCalls);
            $this->pages->dispatchAction($command, SignalSource::WEBSOCKET);
            self::assertSame([$client->acceptKey], $this->factory->page()->actionCalls);
            $remote->drain();
            $reply = PeerTestSession::drainWriter($fromSocket, $directInput);
            Hilos::$sr = $router;
            Hilos::$cluster = $socketCluster;
            $this->feedPeerWire($direct, $directOutput, $reply);
            $this->master->drain();
            $client->write();
            $signals = $this->unpackActionPageFrames($this->read($socket));
            self::assertSame([SignalConstants::ACTION_SUCCESS], array_column($signals, 'type'));
            self::assertSame(['new-opening'], array_column($signals, 'requestId'));
        } finally {
            if (isset($workerLink, $workerReader)) {
                $workerLink->close();
                socket_close($workerReader);
            }
            Hilos::$cluster = $previousCluster;
            Hilos::$sr = $router;
            $app->setValue(null, $previousApp);
            foreach ($links as [$link, $reader]) {
                $link->close();
                socket_close($reader);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $frames Physical socket messages
     * @return list<array<string, mixed>> Browser signals within or outside a delivery packet
     */
    private function unpackActionPageFrames(array $frames): array
    {
        $signals = [];
        foreach ($frames as $frame) {
            array_push($signals, ...($frame['data']['frames'] ?? [$frame]));
        }
        return $signals;
    }

    /**
     * @param ClusterPlacement $placement Master observing the start
     * @param string $nodeId Confirmed worker's node
     * @param int $sequence Position of the placement
     * @param bool $workerStarted Whether the view includes the worker's start
     * @param ?int $revision New snapshot revision for a second view of the same order
     * @return PlacementId Order published for this worker
     */
    private function confirmOrdinaryPageWorker(
        ClusterPlacement $placement, string $nodeId, int $sequence, bool $workerStarted = true, ?int $revision = null,
    ): PlacementId {
        $order = new PlacementId('socket', 1, $sequence);
        $record = new PlacementRecord('owner', null, $nodeId, PlacementState::Started, placementId: $order, workerStarted: $workerStarted);
        PlacementTopicsFixture::receiveView($placement, 'socket', new PlacementView(
            'socket', [$nodeId => [new PeerPlacedAgentEntry('owner', null)]], new PlacementSnapshot('socket', 1, $revision ?? $sequence, [$record]),
        ));
        return $order;
    }

    /**
     * @param ClusterContext $cluster Context private to the receiver
     * @param DeliveryFlowMaster $master Receiver of addressed page signals
     * @param string $nodeId Receiver's node
     * @param string $acceptKey Browser advertised by the socket master
     */
    private function registerPagePeer(ClusterContext $cluster, DeliveryFlowMaster $master, string $nodeId, string $acceptKey): void
    {
        $cluster->registerAgentSignalSink($master);
        $locations = new ClusterClientLocation($nodeId);
        $locations->applySnapshot('socket', [$acceptKey]);
        $cluster->registerClientLocation($locations);
    }

    /** @return iterable<string, array{bool, ?bool}> Original operation and newer update's state on arrival */
    public static function terminalRecoveryArrivals(): iterable
    {
        yield 'only subscribe' => [false, null];
        yield 'only update' => [true, null];
        yield 'newer update after incomplete subscribe' => [false, false];
        yield 'newer update pending' => [true, false];
        yield 'newer update completed' => [true, true];
    }

    #[TestWith(['pending'])]
    #[TestWith(['completed'])]
    #[TestWith(['completed before stop'])]
    #[TestWith(['completed before worker loss'])]
    #[TestWith(['pending during leader worker loss'])]
    #[TestWith(['all completed before stop visit'])]
    #[TestWith(['all completed before worker loss visit'])]
    #[TestWith(['completed while stop was parked'])]
    #[TestWith(['socket master left while stop was parked'])]
    #[TestWith(['socket master changed writer while stop was parked'])]
    #[TestWith(['updated'])]
    #[TestWith(['pending update followed by a newer update'])]
    #[TestWith(['ended session'])]
    #[TestWith(['identity changed'])]
    #[TestWith(['identity lost and restored'])]
    #[TestWith(['identity held and thawed'])]
    #[TestWith(['other identity scope published'])]
    #[TestWith(['reopened'])]
    #[TestWith(['rebound'])]
    public function testPeerPageReturnUsesItsOriginalOpeningAfterTheRequestBoundary(string $change): void
    {
        [$client, $socket] = $this->connect();
        $opened = $this->subscribe($client, params: ['id' => 23]);
        $this->handle($opened);
        foreach ($this->takeSignals() as $signal) {
            $this->deliver($signal, $client);
        }
        $client->write();
        self::assertCount(1, $this->read($socket));

        $router = Hilos::$sr;
        $cluster = Hilos::$cluster;
        $runtime = Hilos::$rt;
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $leaderWorkerLoss = $change === 'pending during leader worker loss';
        if (in_array($change, ['identity held and thawed', 'other identity scope published'], true)) {
            Hilos::$rt = $this->restartHandoffRuntime($client->acceptKey);
            $this->browser->identity = ConnectionIdentity::resolved(7);
        }
        $allCompleted = in_array($change, ['all completed before stop visit', 'all completed before worker loss visit'], true);
        $early = $allCompleted || in_array($change, [
            'completed before stop', 'completed before worker loss', 'completed while stop was parked',
        ], true);
        $parked = in_array($change, [
            'completed while stop was parked', 'socket master left while stop was parked', 'socket master changed writer while stop was parked',
        ], true);
        $older = $early ? $this->acceptUpdate($client, ['filter' => 'older']) : null;
        $update = $this->acceptUpdate($client, ['filter' => 'current']);
        [$socketPeer, $socketLink, $outgoing] = $this->connectPeer('socket', 'remote', logicalSession: true);
        [$servingPeer, $servingLink, $incoming] = $this->connectPeer('remote', 'socket', logicalSession: true);
        $prepareUpdate = function (SignalDTO $signal) use ($socketPeer): void {
            $dispatch = SignalDispatcherFixture::direct($signal);
            foreach ($this->master->prepareSignalDispatch($dispatch, false, $this->worker, $this->server, $socketPeer) as $_) {
            }
        };
        $serving = null;
        $stopAttached = false;
        try {
            if ($leaderWorkerLoss) {
                $app->setValue(null, DeliveryFlowLeaderActionHilos::class);
            }
            if ($older !== null) {
                $prepareUpdate($older);
                $this->master->route($older, new RemoteAgentDestination('remote', 'owner'), $this->worker, $socketPeer);
                [$olderForwarded] = $this->takePeerFrames($socketLink, $outgoing, 1);
                self::assertInstanceOf(PeerSignalDTO::class, $olderForwarded);
            }
            $prepareUpdate($update);
            $this->master->route($update, new RemoteAgentDestination('remote', 'owner'), $this->worker, $socketPeer);
            $updateWire = null;
            if ($leaderWorkerLoss) {
                $updateWire = PeerTestSession::drainWriter($socketLink, $outgoing);
                $forwarded = PeerDTO::fromWire(trim($updateWire));
            } else {
                [$forwarded] = $this->takePeerFrames($socketLink, $outgoing, 1);
            }
            self::assertInstanceOf(PeerSignalDTO::class, $forwarded);
            self::assertNotNull($forwarded->pageAdmissionId);
            $serving = new DeliveryFlowMaster();
            $servingRouter = Hilos::$sr;
            $servingWorkers = new DeliveryFlowWorkerServer();
            $serving->registerServer($servingWorkers);
            $serving->registerServer($servingPeer);
            Hilos::$cluster = new ClusterContext();
            Hilos::$cluster->registerAgentSignalSink($serving);
            $locations = new ClusterClientLocation('remote');
            if (!$parked) {
                $locations->applySnapshot('socket', [$client->acceptKey]);
            }
            Hilos::$cluster->registerClientLocation($locations);
            if ($older !== null) {
                $servingPeer->onSignalReceived($servingLink, $olderForwarded);
            }
            if ($updateWire !== null) {
                $this->feedPeerWire($servingLink, $incoming, $updateWire);
                $serving->drain();
            } else {
                $servingPeer->onSignalReceived($servingLink, $forwarded);
            }
            $accepted = SignalDispatcherFixture::owner($serving)->pendingPageIndex()->get($client->acceptKey, $update->data->deliveryId);
            self::assertSame($forwarded->pageAdmissionId, $accepted?->pageAdmission?->id);
            self::assertSame($servingLink->nodeSession(), $accepted?->pageAdmission?->session);
            if ($parked) {
                $serving->onAgentStopped('owner');
                $serving->drain();
                self::assertFalse($servingLink->hasPendingWrite());
                if ($change === 'socket master left while stop was parked') {
                    $ended = $servingLink->nodeSession();
                    $ended->session->end(PeerSessionEndReason::Left);
                    $serving->retirePeerPageReturns($ended);
                    [, $replacement, $replacementReader] = $this->connectPeer('remote', 'socket', $servingPeer, logicalSession: true);
                    try {
                        $locations->applySnapshot('socket', [$client->acceptKey]);
                        $serving->recoverPeerPageReturns('socket');
                        $serving->drain();
                        self::assertNull(SignalDispatcherFixture::owner($serving)->pendingPageIndex()->last($client->acceptKey));
                        self::assertFalse($replacement->hasPendingWrite());
                    } finally {
                        $replacement->close();
                        socket_close($replacementReader);
                    }
                    return;
                }
                if ($change === 'socket master changed writer while stop was parked') {
                    $session = $servingLink->nodeSession();
                    [, $replacement, $replacementReader] = $this->connectPeer('remote', 'socket', $servingPeer);
                    $session->detachFrom($servingLink);
                    $servingLink->close();
                    socket_close($incoming);
                    $servingLink = $replacement;
                    $incoming = $replacementReader;
                    self::assertTrue($session->attachTo($servingLink, 0));
                    self::assertSame($session, $servingLink->nodeSession());
                    self::assertNull($session->rtReplicaLossAt);
                }
                $locations->applySnapshot('socket', [$client->acceptKey]);
            }
            if ($early) {
                if ($allCompleted) {
                    new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($serving);
                    $stopAttached = true;
                    if ($change === 'all completed before worker loss visit') {
                        $serving->reportAgentsLostWithWorker(4, false, ['owner']);
                    } else {
                        $serving->onAgentStopped('owner');
                    }
                    $pages = SignalDispatcherFixture::owner($serving)->pendingPageIndex();
                    self::assertNotNull($pages->get($client->acceptKey, $older->data->deliveryId));
                    self::assertNotNull($pages->get($client->acceptKey, $update->data->deliveryId));
                    foreach ([$older, $update] as $request) {
                        $completion = $this->ordinaryPeerPageCompletion($client->acceptKey, $request->data->deliveryId);
                        $dispatch = SignalDispatcherFixture::direct($completion);
                        foreach ($serving->prepareSignalDispatch($dispatch, false, $servingWorkers, null, $servingPeer) as $_) {
                        }
                        foreach (SignalDispatcherFixture::owner($serving)->terminalPageRecoveryDelivery(
                            $servingPeer, $dispatch->getSignal(), $client->acceptKey, null,
                        ) as $_) {
                        }
                    }
                } else {
                    Hilos::$sr->queueSignalEnvelope($this->ordinaryPeerPageCompletion($client->acceptKey, $update->data->deliveryId));
                    $serving->drain();
                }
                $completions = $this->takePeerFrames($servingLink, $incoming, $allCompleted ? 2 : 1);
                if ($allCompleted) {
                    $olderCompletion = array_shift($completions);
                    self::assertInstanceOf(PeerClientSignalDTO::class, $olderCompletion);
                    self::assertSame($older->data->deliveryId, $olderCompletion->signal->data->data->deliveryId);
                    self::assertNull(SignalDispatcherFixture::owner($serving)->pendingPageIndex()->last($client->acceptKey));
                }
                [$earlyCompletion] = $completions;
                self::assertInstanceOf(PeerClientSignalDTO::class, $earlyCompletion);
                self::assertSame($update->data->deliveryId, $earlyCompletion->signal->data->data->deliveryId);
            }
            match ($change) {
                'all completed before stop visit', 'all completed before worker loss visit' => null,
                'completed before worker loss', 'pending during leader worker loss' => $serving->reportAgentsLostWithWorker(4, false, ['owner']),
                'completed while stop was parked', 'socket master changed writer while stop was parked'
                    => $serving->recoverPeerPageReturns('socket'),
                default => $serving->onAgentStopped('owner'),
            };
            $serving->drain();
            $servingCluster = Hilos::$cluster;
            self::assertTrue($servingLink->hasPendingWrite(), 'The current serving registration still needs one stop control');
            $returnWire = null;
            if ($leaderWorkerLoss) {
                $lines = $this->takePeerClientSignalLines($servingLink, $incoming);
                self::assertCount(1, $lines);
                $returns = [PeerDTO::fromWire($lines[0])];
                $returnWire = $lines[0] . "\n";
            } else {
                $returns = $this->takePeerFrames($servingLink, $incoming, $older !== null && !$allCompleted ? 2 : 1);
            }
            if ($older !== null && !$allCompleted) {
                $olderCompletion = $returns[0];
                self::assertInstanceOf(PeerClientSignalDTO::class, $olderCompletion);
                self::assertSame($older->data->deliveryId, $olderCompletion->signal->data->data->deliveryId);
            }
            $return = $returns[array_key_last($returns)];
            self::assertInstanceOf(PeerClientSignalDTO::class, $return);
            self::assertSame($forwarded->pageAdmissionId, $return->pageAdmissionId);
            self::assertNull($return->pageRecoveryDeliveryId);
            self::assertSame(['filter' => 'current'], $return->signal->data->data->params);

            Hilos::$sr = $router;
            Hilos::$cluster = new ClusterContext();
            Hilos::$cluster->registerClientSignalSink($this->master);
            $deliveryId = $update->data->deliveryId;
            if ($early) {
                self::assertNotNull($client->pageReturnAdmission($older->data->deliveryId));
                $socketPeer->onClientSignalReceived($socketLink, $earlyCompletion);
                $socketPeer->onClientSignalReceived($socketLink, $olderCompletion);
                self::assertFalse($client->isDeliveryPending('delivery', $older->data->deliveryId));
                self::assertNull($client->pageReturnAdmission($older->data->deliveryId));
            } elseif (!$leaderWorkerLoss && !in_array($change, ['pending', 'pending update followed by a newer update'], true)) {
                $this->assertUpdateAnswer($client, $socket, $update);
            }
            $newer = null;
            if (in_array($change, ['updated', 'pending update followed by a newer update'], true)) {
                $newer = $this->acceptUpdate($client, ['filter' => 'next']);
                self::assertNotNull($client->pageReturnAdmission($deliveryId));
                $prepareUpdate($newer);
                if ($change === 'updated') {
                    self::assertNull($client->pageReturnAdmission($deliveryId));
                }
            } elseif ($change === 'reopened') {
                $newer = $this->subscribe($client, params: ['id' => 23, 'filter' => 'current']);
            } elseif ($change === 'rebound') {
                $router->bindPageAgent($client->acceptKey, 'delivery', 'owner', 'other');
                $router->bindPageAgent($client->acceptKey, 'delivery', 'owner', null);
            } elseif ($change === 'identity changed') {
                $this->browser->identity = ConnectionIdentity::resolved(41);
            } elseif ($change === 'identity lost and restored') {
                $this->browser->identity = ConnectionIdentity::pending();
                $client->notePageReturnIdentityChanged();
                $this->browser->identity = ConnectionIdentity::resolved(null);
            } elseif ($change === 'identity held and thawed') {
                $identity = PageHandoffIdentity::current($client->acceptKey);
                self::assertNotNull($identity);
                $hold = new ReflectionMethod(DaemonManager::class, 'markRtSyncStreamHold');
                $hold->invoke($this->master, null, $identity->collectionKey, [$client->acceptKey], 1000.0);
                self::assertNull(PageHandoffIdentity::current($client->acceptKey));
                $hold->invoke($this->master, null, $identity->collectionKey, [$client->acceptKey], null);
                self::assertEquals($identity, PageHandoffIdentity::current($client->acceptKey));
            } elseif ($change === 'other identity scope published') {
                $identity = PageHandoffIdentity::current($client->acceptKey);
                self::assertNotNull($identity);
                $this->publishOtherConnectionScope();
                self::assertEquals($identity, PageHandoffIdentity::current($client->acceptKey));
            }

            if ($change === 'ended session') {
                $socketLink->nodeSession()->session->end(PeerSessionEndReason::Left);
            }
            if ($returnWire !== null) {
                $this->feedPeerWire($socketLink, $outgoing, $returnWire);
            } else {
                $socketPeer->onClientSignalReceived($socketLink, $return);
            }
            $this->master->drain();
            $client->now += 5000;
            $client->write();
            $recover = $leaderWorkerLoss || $early || in_array($change, [
                'pending', 'completed', 'socket master changed writer while stop was parked', 'other identity scope published',
            ], true);
            self::assertSame($recover ? [[
                'type' => SignalConstants::PAGE_RESUBSCRIBE,
                'data' => ['page' => 'delivery', 'params' => ['id' => 23, 'filter' => 'current']],
            ]] : [], $this->read($socket));
            self::assertFalse($client->isDeliveryPending('delivery', $deliveryId));
            if ($leaderWorkerLoss) {
                $this->master->registerServer($socketPeer);
                Hilos::$cluster->registerLeadership(new SnapshotTestLeadership('remote', 1));
                Hilos::$cluster->registerWorkerPlacement(new ClusterPlacement(
                    'socket', $this->createStub(PlacementMesh::class), $this->createStub(PlacementExecutor::class),
                ));
                $client->acceptJson(json_encode([
                    'type' => SignalTypeConstants::ACTION, 'action' => DeliveryFlowPage::CHANGE, 'requestId' => 'after-worker-loss',
                ], JSON_THROW_ON_ERROR));
                $this->master->drain();
                self::assertTrue($socketLink->hasPendingWrite(), 'The same leader can still serve the action with its replacement worker');
                $bytes = PeerTestSession::drainWriter($socketLink, $outgoing);
                Hilos::$sr = $servingRouter;
                Hilos::$cluster = $servingCluster;
                $servingCluster->registerAgentSignalSink($serving);
                $servingWorkers->requests = [];
                $this->feedPeerWire($servingLink, $incoming, $bytes);
                $serving->drain();
                self::assertCount(1, $servingWorkers->requests);
                self::assertSame('after-worker-loss', $servingWorkers->requests[0]->signal->data->requestId);
            }
            if ($newer !== null) {
                self::assertTrue($client->isDeliveryPending('delivery', $newer->data->deliveryId));
            }
            if ($change === 'identity held and thawed') {
                $fresh = $this->acceptUpdate($client, ['filter' => 'confirmed again']);
                $router->updatePageSubscription('delivery', $fresh->data);
                $this->master->route($fresh, new RemoteAgentDestination('remote', 'owner'), $this->worker, $socketPeer);
                [$newAdmission] = $this->takePeerFrames($socketLink, $outgoing, 1);
                self::assertInstanceOf(PeerSignalDTO::class, $newAdmission);
                self::assertNotNull($newAdmission->pageAdmissionId);
                self::assertNotSame($forwarded->pageAdmissionId, $newAdmission->pageAdmissionId);
                self::assertTrue($client->pageReturnAdmission($fresh->data->deliveryId)->matchesIdentity($client->acceptKey));
            }
        } finally {
            if ($stopAttached) {
                new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($serving);
            }
            $servingLink->close();
            $socketLink->close();
            socket_close($incoming);
            socket_close($outgoing);
            Hilos::$sr = $router;
            Hilos::$cluster = $cluster;
            Hilos::$rt = $runtime;
            $app->setValue(null, $previousApp);
        }
    }

    /**
     * @param string $acceptKey Original browser address
     * @param string $deliveryId Original request completed by its serving agent
     * @param string $page Page of the completed request
     * @return SignalDTO Ordinary serving-worker completion
     */
    private function ordinaryPeerPageCompletion(string $acceptKey, string $deliveryId, string $page = 'delivery'): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::AGENT, 'owner'), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::DELIVERY_COMPLETE),
            new WebSocketSignalData(new DeliveryCompleteSignalData($page, $deliveryId), targetAcceptKey: $acceptKey),
        );
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    #[TestWith([false, false, 1])]
    #[TestWith([true, false, 2])]
    #[TestWith([true, false, 2, true])]
    #[TestWith([false, false, 0, false, true])]
    #[TestWith([true, false, 0, false, true])]
    #[TestWith([true, false, 1, false, false, true])]
    #[TestWith([false, false, 0, true, false, false, 'new writer'])]
    #[TestWith([false, false, 0, false, false, false, 'new session'])]
    public function testPeerRefusalKeepsItsPhaseAcrossMissingLocation(
        bool $synthetic, bool $reopen, int $refusedAdmissions = 0, bool $update = false, bool $holdFull = false, bool $publishScope = false,
        ?string $betweenPhases = null,
    ): void
    {
        [$client, $socket] = $this->connect();
        $opened = $this->subscribe($client, params: ['id' => 23]);
        if ($synthetic) {
            $this->handle($opened);
            foreach ($this->takeSignals() as $signal) {
                $this->deliver($signal, $client);
            }
            $client->write();
            self::assertCount(1, $this->read($socket));
        }

        $router = Hilos::$sr;
        $cluster = Hilos::$cluster;
        $runtime = Hilos::$rt;
        if ($publishScope) {
            Hilos::$rt = $this->restartHandoffRuntime($client->acceptKey);
            $this->browser->identity = ConnectionIdentity::resolved(7);
        }
        [$socketPeer, $socketLink, $outgoing] = $this->connectPeer('socket', 'remote', logicalSession: true);
        [$servingPeer, $servingLink, $incoming] = $this->connectPeer('remote', 'socket', logicalSession: true);
        try {
            $router->bindPageAgent($client->acceptKey, 'delivery', 'owner', null, 'remote');
            $request = $synthetic ? new SignalDTO($opened->signalSource, $opened->signalType, $opened->signalName,
                new WebSocketPageSubscribeSignalDTO($client->acceptKey, 'delivery', ['id' => 23])) : $opened;
            $this->master->route($request, new RemoteAgentDestination('remote', 'owner'), $this->worker, $socketPeer);
            [$forwarded] = $this->takePeerFrames($socketLink, $outgoing, 1);
            self::assertInstanceOf(PeerSignalDTO::class, $forwarded);
            self::assertNotNull($forwarded->pageAdmissionId);
            self::assertSame($request->data->deliveryId, $forwarded->signal->data->deliveryId);

            $serving = new DeliveryFlowMaster();
            $serving->registerServer($servingPeer);
            $slots = [];
            if ($holdFull) {
                $agents = $serving->getAgentManagerDaemon();
                self::assertInstanceOf(DeliveryFlowAgentManagerDaemon::class, $agents);
                $agents->started = false;
                $starting = new DeliveryFlowWorkerServer($agents);
                $starting->awaiting = true;
                $serving->registerServer($starting);
                $holds = SignalDispatcherFixture::owner($serving)->agentSignalHolds();
                for ($place = 0; $place < AgentSignalHolds::MAX_HELD_PER_AGENT; ++$place) {
                    $slots[] = $holds->reserveSlot('owner');
                }
            }
            Hilos::$cluster = new ClusterContext();
            Hilos::$cluster->registerAgentSignalSink($serving);
            $locations = new ClusterClientLocation('remote');
            Hilos::$cluster->registerClientLocation($locations);
            $servingPeer->onSignalReceived($servingLink, $forwarded);
            $serving->drain();
            self::assertFalse($servingLink->hasPendingWrite());

            $locations->applySnapshot('socket', [$client->acceptKey]);
            if ($betweenPhases !== null) {
                self::assertInstanceOf(DeliveryFlowRouter::class, Hilos::$sr);
                Hilos::$sr->beforeStandaloneCompletion = static fn () => $locations->applySnapshot('socket', []);
            }
            $serving->recoverPeerPageReturns('socket');
            $serving->drain();
            $returned = $this->takePeerFrames($servingLink, $incoming, $synthetic || $betweenPhases !== null ? 1 : 2);
            $refusal = $returned[0];
            self::assertInstanceOf(PeerClientSignalDTO::class, $refusal);
            self::assertSame($forwarded->pageAdmissionId, $refusal->pageAdmissionId);
            self::assertNull($refusal->pageRecoveryDeliveryId);
            if ($betweenPhases !== null) {
                self::assertNull($locations->nodeFor($client->acceptKey));
                $session = $servingLink->nodeSession();
                $newSession = $betweenPhases === 'new session';
                if ($newSession) {
                    $session->session->end(PeerSessionEndReason::Left);
                    $serving->retirePeerPageReturns($session);
                    $serving->drain();
                    $pages = SignalDispatcherFixture::owner($serving)->pendingPageIndex();
                    self::assertSame([], new ReflectionProperty(PendingPageIndex::class, 'recoveryEffects')->getValue($pages));
                    self::assertNull($pages->last($client->acceptKey));
                }
                [, $replacement, $reader] = $this->connectPeer('remote', 'socket', $servingPeer, logicalSession: $newSession);
                $session->detachFrom($servingLink);
                $servingLink->close();
                socket_close($incoming);
                $servingLink = $replacement;
                $incoming = $reader;
                if (!$newSession) {
                    self::assertTrue($session->attachTo($servingLink, $session->session->counters()->sent));
                }
                $locations->applySnapshot('socket', [$client->acceptKey]);
                $serving->recoverPeerPageReturns('socket');
                $serving->drain();
                if ($newSession) {
                    self::assertFalse($servingLink->hasPendingWrite());
                    Hilos::$sr = $router;
                    Hilos::$cluster = $cluster;
                    $openedAgain = $this->subscribe($client, params: ['id' => 23]);
                    $this->handle($openedAgain);
                    foreach ($this->takeSignals() as $signal) {
                        $this->deliver($signal, $client);
                    }
                    $client->write();
                    self::assertCount(1, $this->read($socket));
                    $next = $this->acceptUpdate($client, ['filter' => 'next']);
                    $this->assertUpdateAnswer($client, $socket, $next);
                    return;
                }
                $returned[] = $this->takePeerFrames($servingLink, $incoming, 1)[0];
                self::assertSame($session, $servingLink->nodeSession());
            }
            if ($holdFull) {
                self::assertSame(1, $starting->startRequests);
                self::assertSame([], $starting->requests);
                self::assertCount(AgentSignalHolds::MAX_HELD_PER_AGENT, $slots);
            }
            $serving->recoverPeerPageReturns('socket');
            $serving->drain();
            self::assertFalse($servingLink->hasPendingWrite());

            Hilos::$sr = $router;
            Hilos::$cluster = new ClusterContext();
            Hilos::$cluster->registerClientSignalSink($this->master);
            if ($reopen) {
                $this->subscribe($client, params: ['id' => 23]);
            }
            if ($update) {
                $newer = $this->acceptUpdate($client, ['filter' => 'next']);
                $router->updatePageSubscription('delivery', $newer->data);
            }
            $client->refusalLoop = new EventLoop();
            $client->refusalFault = $refusedAdmissions === 0 ? 'after enqueue' : null;
            $client->refusedFrameAdmissions = $refusedAdmissions;
            $socketPeer->onClientSignalReceived($socketLink, $refusal);
            if ($refusedAdmissions === 0) {
                $this->master->drain();
            }
            if ($publishScope) {
                $admission = $client->pageReturnAdmission(null, $forwarded->pageAdmissionId);
                self::assertTrue($admission->refusalPending);
                $this->publishOtherConnectionScope();
            }
            $client->now += 5000;
            if (!$synthetic) {
                $completion = $returned[1];
                self::assertInstanceOf(PeerClientSignalDTO::class, $completion);
                self::assertSame(SignalConstants::DELIVERY_COMPLETE, $completion->signal->signalName->getName());
                self::assertNull($completion->pageAdmissionId);
                self::assertTrue($client->isDeliveryPending('delivery', $opened->data->deliveryId));
                $client->write();
                self::assertSame([], $this->read($socket));
                $socketPeer->onClientSignalReceived($socketLink, $completion);
                if ($refusedAdmissions > 0) {
                    self::assertTrue($client->isDeliveryPending('delivery', $opened->data->deliveryId));
                    $this->master->drain();
                }
                self::assertFalse($client->isDeliveryPending('delivery', $opened->data->deliveryId));
            } elseif ($refusedAdmissions > 0) {
                $this->master->drain();
            }
            $client->write();
            self::assertSame($reopen ? [] : [SignalConstants::SUBSCRIPTION_PAGE_ERROR], array_column($this->read($socket), 'type'));
            if ($update) {
                self::assertTrue($client->isDeliveryPending('delivery', $newer->data->deliveryId));
                $this->assertUpdateAnswer($client, $socket, $newer);
            }
            $client->write();
            self::assertSame([], $this->read($socket));
        } finally {
            $servingLink->close();
            $socketLink->close();
            socket_close($incoming);
            socket_close($outgoing);
            Hilos::$sr = $router;
            Hilos::$cluster = $cluster;
            Hilos::$rt = $runtime;
        }
    }

    #[DataProvider('terminalRecoveryArrivals')]
    public function testTerminalPeerRecoverySettlesOnlyItsOriginalDelivery(bool $update, ?bool $newerCompleted): void
    {
        [$client, $socket] = $this->connect();
        $params = ['id' => 23, 'filter' => 'start'];
        $old = $this->subscribe($client, params: $params);
        if ($update) {
            $this->handle($old);
            foreach ($this->takeSignals() as $signal) {
                $this->deliver($signal, $client);
            }
            $client->write();
            self::assertCount(1, $this->read($socket));
            $old = $this->acceptUpdate($client, ['filter' => 'current']);
            Hilos::$sr->updatePageSubscription('delivery', $old->data);
            $params['filter'] = 'current';
        } else {
            $client->sendFrame('{"type":"own_state","data":{"incomplete":true}}');
        }
        $acceptKey = $client->acceptKey;
        $socketRouter = Hilos::$sr;
        $previousCluster = Hilos::$cluster;
        $this->master->route($old, new RemoteAgentDestination('remote', 'owner'), $this->worker);
        $serving = new DeliveryFlowMaster();
        $serving->registerServer(new DeliveryFlowWorkerServer());
        [$sendingPeer, $sendingLink, $reader] = $this->connectPeer('remote', 'socket');
        [$receivingPeer, $receivingLink, $incoming] = $this->connectPeer('socket', 'remote');
        try {
            $serving->registerServer($sendingPeer);
            Hilos::$cluster = new ClusterContext();
            $locations = new ClusterClientLocation('remote');
            $locations->applySnapshot('socket', [$acceptKey]);
            Hilos::$cluster->registerClientLocation($locations);
            $forwarded = PeerDTO::fromWire(new PeerSignalDTO('socket', 'remote', 'owner', null, $old)->toJson());
            self::assertInstanceOf(PeerSignalDTO::class, $forwarded);
            $serving->deliverSignalToAgent('owner', null, $forwarded->signal);
            $serving->onAgentStopped('owner');
            $serving->drain();
            self::assertNull(SignalDispatcherFixture::owner($serving)->pendingPageIndex()->get($acceptKey, $old->data->deliveryId));
            [$control] = $this->takePeerFrames($sendingLink, $reader, 1);
            self::assertInstanceOf(PeerClientSignalDTO::class, $control);
            self::assertSame(SignalConstants::PAGE_RESUBSCRIBE, $control->signal->signalName->getName());
            self::assertSame($old->data->deliveryId, $control->pageRecoveryDeliveryId);

            Hilos::$sr = $socketRouter;
            Hilos::$cluster = new ClusterContext();
            Hilos::$cluster->registerClientSignalSink($this->master);
            $new = null;
            if ($newerCompleted !== null) {
                $new = $this->acceptUpdate($client, $params);
                $this->master->route($new, new RemoteAgentDestination('remote', 'owner'), $this->worker);
                self::assertNotSame($old->data->deliveryId, $new->data->deliveryId);
                if ($newerCompleted) {
                    $this->assertUpdateAnswer($client, $socket, $new);
                }
            }
            self::assertTrue($client->isDeliveryPending('delivery', $old->data->deliveryId));
            $receivingPeer->onClientSignalReceived($receivingLink, $control);
            $this->master->drain();
            self::assertFalse($client->isDeliveryPending('delivery', $old->data->deliveryId));
            self::assertArrayNotHasKey($old->data->deliveryId, $this->pending()[$acceptKey] ?? []);
            $client->now += 5000;
            $client->write();
            self::assertSame($new === null ? [['type' => 'page_resubscribe', 'data' => ['page' => 'delivery', 'params' => $params]]] : [],
                $this->read($socket));

            if ($newerCompleted === false) {
                self::assertTrue($client->isDeliveryPending('delivery', $new->data->deliveryId));
                self::assertArrayHasKey($new->data->deliveryId, $this->pending()[$acceptKey]);
                $this->assertUpdateAnswer($client, $socket, $new);
            }
            $receivingPeer->onClientSignalReceived($receivingLink, $control);
            $this->master->drain();
            $client->now += 5000;
            $client->write();
            self::assertSame([], $this->read($socket));
            self::assertSame([], $this->pending());
        } finally {
            $sendingLink->close();
            $receivingLink->close();
            socket_close($reader);
            socket_close($incoming);
            Hilos::$sr = $socketRouter;
            Hilos::$cluster = $previousCluster;
        }
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false, true])]
    #[TestWith([false, true, true, true])]
    public function testRemoteAgentStopCompletesOlderUpdatesBeforeReturningOneWholeControl(
        bool $refuseFirst, bool $newer, bool $workerLost = false, bool $missingLocation = false,
    ): void {
        [$client, $socket] = $this->connect();
        $initial = $this->subscribe($client, params: ['id' => 23, 'filter' => 'start']);
        $socketPages = SignalDispatcherFixture::owner($this->master)->pendingPageIndex();
        $client->completeDelivery('delivery', $initial->data->deliveryId);
        $socketPages->remove($client->acceptKey, $initial->data->deliveryId);
        $socketRouter = Hilos::$sr;
        $socketCluster = Hilos::$cluster;
        $updates = [];
        foreach (['older', 'latest'] as $filter) {
            $request = $this->acceptUpdate($client, ['filter' => $filter]);
            Hilos::$sr->updatePageSubscription('delivery', $request->data);
            $this->master->route($request, new RemoteAgentDestination('remote', 'owner'), $this->worker);
            $updates[] = $request;
        }
        $serving = new DeliveryFlowMaster();
        $serving->registerServer(new DeliveryFlowWorkerServer());
        [$peer, $link, $reader] = $this->connectPeer('remote', 'socket');
        try {
            $serving->registerServer($peer);
            $pages = SignalDispatcherFixture::owner($serving)->pendingPageIndex();
            $tokens = [];
            foreach ($updates as $request) {
                $served = PeerDTO::fromWire(new PeerSignalDTO('socket', 'remote', 'owner', null, $request)->toJson());
                self::assertInstanceOf(PeerSignalDTO::class, $served);
                $serving->deliverSignalToAgent('owner', null, $served->signal);
                $tokens[] = $request->data->deliveryId;
            }
            Hilos::$cluster = new ClusterContext();
            $locations = new ClusterClientLocation('remote');
            if (!$missingLocation) {
                $locations->applySnapshot('socket', [$client->acceptKey]);
            }
            Hilos::$cluster->registerClientLocation($locations);
            $routes = new ReflectionProperty(PeerServer::class, 'activeLinks');
            if ($refuseFirst) {
                $routes->setValue($peer, []);
            }
            self::assertFalse($link->hasPendingWrite());
            if ($workerLost) {
                $serving->reportAgentsLostWithWorker(4, false, ['owner']);
            } else {
                $serving->onAgentStopped('owner');
            }
            $serving->drain();
            if ($refuseFirst || $missingLocation) {
                self::assertFalse($link->hasPendingWrite());
                foreach ($tokens as $token) {
                    self::assertNotNull($pages->get($client->acceptKey, $token));
                }
                $routes->setValue($peer, ['socket' => $link]);
                $serving->noteNodeReachable('socket');
                $serving->drain();
                if ($missingLocation) {
                    self::assertFalse($link->hasPendingWrite());
                    $locations->applySnapshot('socket', [$client->acceptKey]);
                    $serving->recoverPeerPageReturns('socket');
                    $serving->drain();
                }
            }
            [$completion, $control] = $this->takePeerFrames($link, $reader, 2);
            self::assertInstanceOf(PeerClientSignalDTO::class, $completion);
            self::assertInstanceOf(PeerClientSignalDTO::class, $control);
            self::assertSame(SignalConstants::DELIVERY_COMPLETE, $completion->signal->signalName->getName());
            self::assertSame($tokens[0], $completion->signal->data->data->deliveryId);
            self::assertSame(SignalConstants::PAGE_RESUBSCRIBE, $control->signal->signalName->getName());
            self::assertSame($tokens[1], $control->pageRecoveryDeliveryId);
            self::assertNull($pages->last($client->acceptKey));

            Hilos::$sr = $socketRouter;
            Hilos::$cluster = $socketCluster;
            if ($newer) {
                $this->clientUpdateOnNode($client, 'remote', ['filter' => 'fresh']);
                $fresh = $socketPages->last($client->acceptKey);
            }
            foreach ([$completion, $control] as $frame) {
                $this->master->deliverSignalToClient($frame->acceptKey, $frame->signal, $frame->pageRecoveryDeliveryId);
            }
            $this->master->drain();
            foreach ($tokens as $token) {
                self::assertFalse($client->isDeliveryPending('delivery', $token));
            }
            if ($newer) {
                self::assertTrue($client->isDeliveryPending('delivery', $fresh->deliveryId));
            }
            $client->write();
            self::assertSame($newer ? [] : [[
                'type' => SignalConstants::PAGE_RESUBSCRIBE,
                'data' => ['page' => 'delivery', 'params' => ['id' => 23, 'filter' => 'latest']],
            ]], $this->read($socket));
        } finally {
            $link->close();
            socket_close($reader);
            Hilos::$sr = $socketRouter;
            Hilos::$cluster = $socketCluster;
        }
    }

    public function testTerminalRecoveryWaitsForAnotherFreezeDuringAddressedPeerLookup(): void
    {
        [$client] = $this->connect();
        $request = $this->subscribe($client, params: ['id' => 23]);
        $socketRouter = Hilos::$sr;
        $socketCluster = Hilos::$cluster;
        $serving = new DeliveryFlowMaster();
        $serving->registerServer(new DeliveryFlowWorkerServer());
        [$peer, $link, $reader] = $this->connectPeer('relay', 'socket');
        try {
            $serving->registerServer($peer);
            Hilos::$cluster = new ClusterContext();
            $locations = new ClusterClientLocation('relay');
            $locations->applySnapshot('socket', [$client->acceptKey]);
            Hilos::$cluster->registerClientLocation($locations);
            $dispatcher = SignalDispatcherFixture::owner($serving);
            $pages = $dispatcher->pendingPageIndex();
            $attempt = new PendingPageDelivery($client->acceptKey, 'delivery', $request->data->deliveryId, $request->data->params, 'owner', 'remote');
            $dispatcher->recordPendingPageDelivery($attempt);
            $older = $pages->holdNodeRecovery('remote');
            $pages->releaseNodeRecovery('remote', $older);
            $recover = new ReflectionMethod(DaemonManager::class, 'terminalPageRecovery');
            $delivery = $recover->invoke($serving, SignalDispatcherFixture::direct(), $attempt, null);
            self::assertTrue($delivery->valid(), 'The real addressed delivery has captured the peer slot');
            $delivery->next();
            self::assertTrue($delivery->valid(), 'The peer lookup has yielded before its physical admission');
            $newer = $pages->holdNodeRecovery('remote');
            $candidates = $pages->recoveryCandidates(nodeId: 'remote');
            $delivery->next();
            self::assertFalse($delivery->valid());
            self::assertFalse($link->hasPendingWrite());
            self::assertSame($attempt, $pages->get($attempt->acceptKey, $attempt->deliveryId));

            $pages->releaseNodeRecovery('remote', $newer);
            $walk = new ReflectionMethod(DaemonManager::class, 'walkPendingPageRecovery');
            SignalDispatcherFixture::queue($serving, fn (SignalDispatch $dispatch): Generator =>
                $walk->invoke($serving, $dispatch, $candidates, false, true));
            $serving->drain();
            self::assertNull($pages->get($attempt->acceptKey, $attempt->deliveryId));
            [$control] = $this->takePeerFrames($link, $reader, 1);
            self::assertInstanceOf(PeerClientSignalDTO::class, $control);
            self::assertSame($attempt->deliveryId, $control->pageRecoveryDeliveryId);
            self::assertSame(SignalConstants::PAGE_RESUBSCRIBE, $control->signal->signalName->getName());
        } finally {
            $link->close();
            socket_close($reader);
            Hilos::$sr = $socketRouter;
            Hilos::$cluster = $socketCluster;
        }
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testRefusedPeerPageOutcomeReturnsToItsOriginalRelease(bool $update, bool $reachable): void
    {
        [$client, $socket] = $this->connect();
        $request = $this->subscribe($client);
        $socketRouter = Hilos::$sr;
        $socketCluster = Hilos::$cluster;
        if ($update) {
            $client->completeDelivery('delivery', $request->data->deliveryId);
            SignalDispatcherFixture::owner($this->master)->pendingPageIndex()->remove($client->acceptKey, $request->data->deliveryId);
            $request = $this->acceptUpdate($client, ['filter' => 'current']);
        }
        $serving = new DeliveryFlowMaster();
        $worker = new DeliveryFlowWorkerServer();
        $serving->registerServer($worker);
        [$peer, $link, $reader] = $this->connectPeer('relay', 'socket');
        try {
            if (!$reachable) {
                $serving->registerServer($peer);
            }
            Hilos::$cluster = new ClusterContext();
            $locations = new ClusterClientLocation('relay');
            $locations->applySnapshot('socket', [$client->acceptKey]);
            Hilos::$cluster->registerClientLocation($locations);
            $pages = SignalDispatcherFixture::owner($serving)->pendingPageIndex();
            $mesh = $this->createStub(AgentSignalMesh::class);
            $mesh->method('sendSignalToNode')->willReturn(false);
            $dispatch = SignalDispatcherFixture::direct($request);
            $target = new RemoteAgentDestination('remote', 'owner', null);
            $outcome = $serving->deliverSignalAgent($dispatch, $worker, $mesh, $target, $request);
            self::assertSame(AgentDeliveryOutcome::RemoteUnreachable, $outcome);
            $token = $request->data->deliveryId;
            $pending = $pages->get($client->acceptKey, $token);
            self::assertNotNull($pending);
            $serving->answerSignalAgentOutcome($dispatch, $request, $outcome, 'owner', false);

            $routes = new ReflectionProperty(PeerServer::class, 'activeLinks');
            $routes->setValue($peer, []);
            $serving->drain();
            self::assertFalse($link->hasPendingWrite());
            self::assertSame($pending, $pages->get($client->acceptKey, $token));

            $boundary = $pages->holdNodeRecovery('remote');
            $candidates = $pages->recoveryCandidates(nodeId: 'remote');
            $routes->setValue($peer, ['socket' => $link]);
            $serving->drain();
            self::assertFalse($link->hasPendingWrite());
            $pages->releaseNodeRecovery('remote', $boundary);
            if ($reachable) {
                $serving->registerServer($peer);
                $serving->noteNodeReachable('socket');
            } else {
                $walk = new ReflectionMethod(DaemonManager::class, 'walkPendingPageRecovery');
                SignalDispatcherFixture::queue($serving, fn (SignalDispatch $retry): Generator =>
                    $walk->invoke($serving, $retry, $candidates, false, true));
            }
            $serving->drain();

            self::assertNull($pages->get($client->acceptKey, $token));
            $returned = $this->takePeerFrames($link, $reader, $update ? 1 : 2);
            Hilos::$sr = $socketRouter;
            Hilos::$cluster = $socketCluster;
            foreach ($returned as $frame) {
                self::assertInstanceOf(PeerClientSignalDTO::class, $frame);
                $this->master->deliverSignalToClient($frame->acceptKey, $frame->signal, $frame->pageRecoveryDeliveryId);
            }
            $this->master->drain();
            $client->now += 5_000;
            $client->write();
            self::assertFalse($client->isDeliveryPending('delivery', $token));
            self::assertSame($update ? [] : [SignalConstants::SUBSCRIPTION_PAGE_ERROR], array_column($this->read($socket), 'type'));
        } finally {
            $link->close();
            socket_close($reader);
            Hilos::$sr = $socketRouter;
            Hilos::$cluster = $socketCluster;
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testOrdinaryRemoteCompletionRetainsItsLedgerUntilTheBrowserRouteAcceptsIt(bool $startRefused): void
    {
        [$client, $socket] = $this->connect();
        $request = $this->subscribe($client);
        $router = Hilos::$sr;
        $cluster = Hilos::$cluster;
        $serving = new DeliveryFlowMaster();
        $serving->registerServer(new DeliveryFlowWorkerServer());
        [$peer, $link, $reader] = $this->connectPeer('remote', 'socket');
        try {
            $serving->registerServer($peer);
            $serving->deliverSignalToAgent('owner', null, $request);
            Hilos::$cluster = new ClusterContext();
            $locations = new ClusterClientLocation('remote');
            $locations->applySnapshot('socket', [$client->acceptKey]);
            Hilos::$cluster->registerClientLocation($locations);
            $pages = SignalDispatcherFixture::owner($serving)->pendingPageIndex();
            $token = $request->data->deliveryId;
            $original = $pages->get($client->acceptKey, $token);
            self::assertNotNull($original);
            $routes = new ReflectionProperty(PeerServer::class, 'activeLinks');
            $routes->setValue($peer, []);
            if ($startRefused) {
                new ReflectionMethod(DaemonManager::class, 'answerStartRefusedSubscription')->invoke($serving, $request);
            } else {
                Hilos::$sr->queueSignalEnvelope(new SignalDTO(
                    new SignalSource(SignalSource::AGENT, 'owner'), new SignalType(SignalTypeConstants::WS_USER),
                    new SignalName(SignalConstants::DELIVERY_COMPLETE),
                    new WebSocketSignalData(new DeliveryCompleteSignalData('delivery', $token), targetAcceptKey: $client->acceptKey),
                ));
            }
            $serving->drain();
            self::assertSame($original, $pages->get($client->acceptKey, $token));
            self::assertFalse($link->hasPendingWrite());

            $routes->setValue($peer, ['socket' => $link]);
            $serving->noteNodeReachable('socket');
            $serving->drain();
            $frames = $this->takePeerFrames($link, $reader, $startRefused ? 2 : 1);
            if ($startRefused) {
                self::assertInstanceOf(PeerClientSignalDTO::class, $frames[0]);
                self::assertSame(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $frames[0]->signal->signalName->getName());
                self::assertSame($token, $frames[0]->signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID]);
            }
            $complete = $frames[array_key_last($frames)];
            self::assertInstanceOf(PeerClientSignalDTO::class, $complete);
            self::assertSame($token, $complete->signal->data->data->deliveryId);
            self::assertNull($pages->get($client->acceptKey, $token));
            $serving->noteNodeReachable('socket');
            $serving->drain();
            self::assertFalse($link->hasPendingWrite());

            Hilos::$sr = $router;
            Hilos::$cluster = $cluster;
            foreach ($frames as $frame) {
                $this->master->deliverSignalToClient($frame->acceptKey, $frame->signal);
            }
            self::assertFalse($client->isDeliveryPending('delivery', $token));
            $client->now += 5_000;
            $client->write();
            self::assertSame($startRefused ? [SignalConstants::SUBSCRIPTION_PAGE_ERROR] : [], array_column($this->read($socket), 'type'));
        } finally {
            $link->close();
            socket_close($reader);
            Hilos::$sr = $router;
            Hilos::$cluster = $cluster;
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testLocalWorkerLossRetainsTheRegistrationAfterItsLatestUpdateCompleted(bool $workerLost): void
    {
        [$client, $socket] = $this->connect();
        $initial = $this->subscribe($client, params: ['id' => 23, 'filter' => 'start']);
        $pages = SignalDispatcherFixture::owner($this->master)->pendingPageIndex();
        $client->completeDelivery('delivery', $initial->data->deliveryId);
        $pages->remove($client->acceptKey, $initial->data->deliveryId);
        $client->acceptJson('{"type":"page_update_subscription","page":"delivery","params":{"filter":"older"}}');
        $this->master->drain();
        $older = $pages->last($client->acceptKey);
        $client->acceptJson('{"type":"page_update_subscription","page":"delivery","params":{"filter":"latest"}}');
        $this->master->drain();
        $latest = $pages->last($client->acceptKey);
        self::assertNotSame($older, $latest);
        $client->completeDelivery('delivery', $latest->deliveryId);
        $pages->remove($client->acceptKey, $latest->deliveryId);
        if ($workerLost) {
            $this->master->reportAgentsLostWithWorker(4, false, ['owner']);
        } else {
            $this->master->onAgentStopped('owner');
        }
        $this->master->drain();
        self::assertFalse($client->isDeliveryPending('delivery', $older->deliveryId));
        self::assertNull($pages->last($client->acceptKey));
        $client->write();
        self::assertSame([[
            'type' => SignalConstants::PAGE_RESUBSCRIBE,
            'data' => ['page' => 'delivery', 'params' => ['id' => 23, 'filter' => 'latest']],
        ]], $this->read($socket));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAStopCursorDoesNotRetainOtherPageRegistrations(bool $workerLost): void
    {
        [$client] = $this->connect();
        $this->subscribe($client);
        $router = Hilos::$sr;
        for ($position = 0; $position < 8192; ++$position) {
            $acceptKey = 'other-' . $position;
            $router->subscribeToPage('delivery', new WebSocketPageSubscribeSignalDTO($acceptKey, 'delivery'));
        }
        $removed = WeakReference::create($router->pageSubscription('other-0'));
        if ($workerLost) {
            $this->master->reportAgentsLostWithWorker(4, false, ['owner']);
        } else {
            $this->master->onAgentStopped('owner');
        }

        $memory = memory_get_usage();
        $router->updatePageSubscription('delivery', new WebSocketPageUpdateSubscriptionSignalDTO('other-0', 'delivery', ['filter' => 'current']));
        self::assertLessThan(64 * 1024, memory_get_usage() - $memory);
        $router->unsubscribeFromPage('delivery', new WebSocketPageUnsubscribeSignalDTO('other-0', 'delivery'));
        self::assertNull($removed->get(), 'The pending walk does not keep an unrelated departed registration alive');
        $this->master->drain();
    }

    public function testAnOrdinaryFrameRechecksItsAddressAtThePeerSendBoundary(): void
    {
        $previousCluster = Hilos::$cluster;
        $previousApp = Hilos::appClass();
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $app->setValue(null, DeliveryFlowPlacementHilos::class);
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerLeadership(new SnapshotTestLeadership('leader', 7));
        $mesh = $this->createStub(PlacementMesh::class);
        $ask = null;
        $answer = null;
        $mesh->method('request')->willReturnCallback(static function (string $node, PeerDTO $frame, Closure $onOutcome) use (&$ask, &$answer): void {
            $ask = $frame;
            $answer = $onOutcome;
        });
        $placement = new ClusterPlacement('socket', $mesh, $this->createStub(PlacementExecutor::class));
        Hilos::$cluster->registerWorkerPlacement($placement);
        [$peer, $link, $reader] = $this->connectPeer('socket', 'old');
        try {
            PlacementTopicsFixture::recognize($placement, 'leader', 7);
            $placement->requirePlacement('owner', null);
            self::assertInstanceOf(PeerPlacementRequestDTO::class, $ask);
            $original = $ask;
            $placement->invalidateOnDemandAsk('owner');
            $placement->requirePlacement('owner', null);
            self::assertSame($original, $ask);
            self::assertNull($placement->onDemandRetryAt('owner'));
            $verdict = PeerPlacementVerdictDTO::placed('owner', null, 'old')->withAuthorityTerm(7);
            $answer(new PeerRequestOutcome(DeliveryOutcome::Done, reply: $verdict));
            $signal = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName('physical-address'), new SignalData());
            $destination = Hilos::$sr->placeAgentDestination(new AgentDestination('owner'));
            self::assertInstanceOf(RemoteAgentDestination::class, $destination);
            $delivery = SignalDispatcherFixture::owner($this->master)->agentDestinationDelivery(
                SignalDispatcherFixture::direct($signal), $this->worker, $peer, $destination, $signal,
            );
            $delivery->rewind();
            $delivery->next();
            $delivery->next();
            $delivery->next();
            self::assertTrue($delivery->valid());
            $address = new PlacementRecord('owner', null, 'socket', PlacementState::Started,
                placementId: new PlacementId('leader', 7, 1), workerStarted: true);
            PlacementTopicsFixture::receiveView($placement, 'leader', new PlacementView(
                'leader', ['socket' => [new PeerPlacedAgentEntry('owner', null)]], new PlacementSnapshot('leader', 7, 1, [$address]),
            ));
            while ($delivery->valid()) {
                $delivery->next();
            }
            self::assertFalse($link->hasPendingWrite());
            self::assertCount(1, $this->worker->requests);
            self::assertEquals($signal, $this->worker->requests[0]->signal);
        } finally {
            $link->close();
            socket_close($reader);
            $app->setValue(null, $previousApp);
            Hilos::$cluster = $previousCluster;
        }
    }

    /** @return iterable<string, array{bool}> Which existing terminal door answers the held handoff */
    public static function handoffRefusals(): iterable
    {
        yield 'start refused' => [false];
        yield 'placement refused' => [true];
    }

    #[DataProvider('handoffRefusals')]
    public function testTerminalHandoffRefusalRecoversWhenItsAgentReportsAStart(bool $notPlaced): void
    {
        $previousRt = Hilos::$rt;
        try {
            [$client, $socket] = $this->connect();
            $page = PerInstancePublicIdentityPage::PAGE;
            $type = PerInstancePublicIdentityPage::SUBSCRIPTION_AGENT_TYPE;
            Hilos::$browser = new PerInstanceRosterIdentityBrowser();
            Hilos::$rt = $this->handoffRuntime($client->acceptKey);
            $this->subscribe($client, $page);
            $agents = new ReflectionProperty(DaemonManager::class, 'agentManagerDaemon')->getValue($this->master);
            $agents->started = false;
            $this->worker->awaiting = true;
            $this->applyHandoffIdentity($this->master, $client->acceptKey);
            $this->master->drain();
            $pending = array_values($this->pending()[$client->acceptKey]);
            self::assertCount(1, $pending);
            self::assertTrue($pending[0]->handoff);
            self::assertSame($type . ':7', $pending[0]->agentId);
            $client->write();
            self::assertSame([], $this->read($socket));

            if ($notPlaced) {
                $this->master->onAgentNotPlaced($type, '7', 'placement refused');
            } else {
                $this->master->onAgentStartFailed($pending[0]->agentId, 'start refused');
            }
            $signals = $this->takeSignals();
            self::assertCount(1, $signals);
            $this->deliver($signals[0], $client, peer: true);
            $client->write();
            $error = $this->read($socket);
            self::assertSame([SignalConstants::SUBSCRIPTION_PAGE_ERROR], array_column($error, 'type'));
            self::assertSame($page, $error[0]['data']['page']);

            $this->master->onAgentStopped($pending[0]->agentId);
            $this->master->drain();
            $client->write();
            self::assertSame([], $this->read($socket), 'A stop does not make the address available.');
            self::assertTrue($client->isDeliveryPending($page, $pending[0]->deliveryId));
            self::assertTrue($client->isLatestPageDelivery($pending[0]->deliveryId));
            self::assertTrue(SignalDispatcherFixture::owner($this->master)->pendingPageIndex()
                ->get($client->acceptKey, $pending[0]->deliveryId)?->awaitsRecovery);
            $this->worker->awaiting = false;
            $agents->started = true;
            $this->master->onAgentStarted($pending[0]->agentId);
            $this->master->drain();
            self::assertFalse($client->isDeliveryPending($page, $pending[0]->deliveryId));
            $client->now += 5000;
            $client->write();
            self::assertSame([['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => ['page' => $page, 'params' => []]]],
                $this->read($socket));
            $new = $this->subscribe($client, $page);
            $this->deliver($signals[0], $client, peer: true);
            $client->write();
            self::assertSame([], $this->read($socket));
            self::assertTrue($client->isDeliveryPending($page, $new->data->deliveryId));
        } finally {
            Hilos::$rt = $previousRt;
        }
    }

    /** @return iterable<string, array{bool}> Whether a replacement arrives before the accepted control drains */
    public static function terminalRecoveryLifetimes(): iterable
    {
        yield 'current recovery' => [false];
        yield 'replaced by the same page and params' => [true];
    }

    #[DataProvider('terminalRecoveryLifetimes')]
    public function testTerminalRefusalRetriesWhenStartedWasAlreadyDelivered(bool $replaceBeforeDrain): void
    {
        $previousRt = Hilos::$rt;
        try {
            [$client, $socket] = $this->connect();
            $page = PerInstancePublicIdentityPage::PAGE;
            Hilos::$browser = new PerInstanceRosterIdentityBrowser();
            Hilos::$rt = $this->handoffRuntime($client->acceptKey);
            $this->subscribe($client, $page);
            $this->applyHandoffIdentity($this->master, $client->acceptKey);
            $this->master->drain();
            $handoff = array_pop($this->worker->requests)->signal;
            $pending = $this->pending()[$client->acceptKey][$handoff->data->deliveryId];

            // The socket learns that it can already re-subscribe while the terminal answer
            // produced on another host is still in flight.
            $this->master->onAgentStarted($pending->agentId);
            $this->master->drain();
            self::assertTrue($client->isDeliveryPending($page, $pending->deliveryId));
            self::assertFalse($pending->awaitsRecovery);

            $refusal = $this->addressedPageReply($handoff->data, true, 'unavailable');
            $refusal = new SignalDTO(
                new SignalSource(SignalSource::DAEMON),
                $refusal->signalType,
                $refusal->signalName,
                $refusal->data,
                [...$refusal->meta, ...PageHandoffIdentity::fromMeta($handoff->meta)->toMeta(),
                    PageHandoffIdentity::META_TERMINAL_REFUSAL => $pending->deliveryId],
            );
            $this->deliver($refusal, $client, peer: true);
            $this->master->drain();
            $this->deliver($refusal, $client, peer: true);
            $this->master->drain();
            self::assertFalse($client->isDeliveryPending($page, $pending->deliveryId));
            if ($replaceBeforeDrain) {
                $fresh = $this->subscribe($client, $page);
                $this->deliver($this->addressedPageReply($fresh->data, false, 'fresh'), $client);
                $client->completeDelivery($page, $fresh->data->deliveryId);
            }
            $client->now += 5000;
            $client->write();
            $frames = $this->read($socket);
            if ($replaceBeforeDrain) {
                self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($frames, 'type'));
                self::assertSame('fresh', $frames[0]['data']['payload']['data']['marker']);
            } else {
                self::assertSame([['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => ['page' => $page, 'params' => []]]], $frames);
            }
        } finally {
            Hilos::$rt = $previousRt;
        }
    }

    /** @return iterable<string, array{bool}> Replacement site in the real whole answer */
    public static function wholeReplacementSites(): iterable
    {
        yield 'success invalidated in before-response' => [false];
        yield 'projection throws after replacement' => [true];
    }

    #[DataProvider('wholeReplacementSites')]
    public function testRealWholeResendKeepsResourceAndDebtOnItsOriginalRecord(bool $throws): void
    {
        $masterRouter = Hilos::$sr;
        $worker = new DeliveryFlowWorker($this->pages, new class extends SignalRouter {
            public function pageAgentIndexRoute(string $page): ?PageAgentIndexRoute
            {
                return $page === DeliveryFlowPage::PAGE
                    ? new PageAgentIndexRoute(PageAgentIndexSource::SESSION_USER_OR_GUEST, null, DeliveryFlowAgent::AGENT_TYPE)
                    : parent::pageAgentIndexRoute($page);
            }
        });
        $router = Hilos::$sr;
        $page = DeliveryFlowPage::PAGE;
        $target = 'target';
        $neighbor = 'neighbor';
        $params = ['key' => 'same'];
        $resource = PageResource::db('fixture', 'old');
        $newResource = PageResource::db('fixture', 'new');
        $fixturePage = $this->factory->page();
        $fixturePage->resource = $resource;
        $fixturePage->beforeResponse = static function (): void {};
        $this->browser->sendWholeOnFact = true;
        $this->browser->bindPageResender($worker);
        try {
            foreach ([$target, $neighbor] as $key) {
                $router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO($key, $page, $params, deliveryId: $key . ':1'));
                $router->bindPageAgent($key, $page, DeliveryFlowAgent::AGENT_TYPE, null);
            }
            $fixturePage->projection = static function (string $acceptKey) use ($target): void {
                if ($acceptKey === $target) {
                    throw new PageInternalErrorException('first projection failed');
                }
            };
            $this->flushWholeFanOut();
            $this->assertWholeFanOutFrames([$target => SignalConstants::SUBSCRIPTION_PAGE_ERROR, $neighbor => SignalTypeConstants::PAGE_RESPONSE]);
            self::assertTrue($router->hasPageDeliveryFailure($target));
            self::assertSame($resource, $router->pageResource($neighbor));

            if ($throws) {
                $router->clearPageDeliveryFailure($target);
            }
            $replace = static function (string $acceptKey) use ($router, $target, $page, $params, $newResource, $throws): void {
                if ($acceptKey !== $target) {
                    return;
                }
                self::assertSame(DeliveryFlowAgent::AGENT_TYPE, ExecutionContext::currentAgentId());
                $router->unsubscribeFromPage($page, new WebSocketPageUnsubscribeSignalDTO($acceptKey));
                $router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO($acceptKey, $page, $params, deliveryId: 'target:2'));
                $router->bindPageAgent($acceptKey, $page, DeliveryFlowAgent::AGENT_TYPE, null);
                $router->bindPageResource($acceptKey, $newResource);
                if ($throws) {
                    throw new PageInternalErrorException('late projection failed');
                }
                $router->markPageDeliveryFailure($acceptKey);
            };
            $fixturePage->projection = $throws ? $replace : null;
            $fixturePage->beforeResponse = $throws ? static function (): void {} : $replace;

            $this->flushWholeFanOut();
            $this->assertWholeFanOutFrames([$neighbor => SignalTypeConstants::PAGE_RESPONSE]);
            self::assertSame('target:2', $router->pageSubscription($target)?->deliveryId);
            self::assertSame($newResource, $router->pageResource($target));
            self::assertSame(!$throws, $router->hasPageDeliveryFailure($target));

            $router->markPageDeliveryFailure($target);
            $fixturePage->beforeResponse = static function (): void {};
            $fixturePage->projection = null;
            $fixturePage->resource = $newResource;
            $this->browser->recordDatabaseBack();
            $this->browser->flushToSignalRouter();
            $this->assertWholeFanOutFrames([$target => SignalTypeConstants::PAGE_RESPONSE], 'target:2');
            self::assertFalse($router->hasPageDeliveryFailure($target));
            self::assertSame($newResource, $router->pageResource($target));
        } finally {
            Hilos::$sr = $masterRouter;
        }
    }

    /** @return iterable<string, array{string}> Project callback during whole assembly */
    public static function wholeReplacementCallbacks(): iterable
    {
        yield 'first query' => ['query'];
        yield 'second table' => ['second table'];
        yield 'progress of the only table' => ['progress'];
    }

    #[DataProvider('wholeReplacementCallbacks')]
    public function testRealWholeResendCommitsAReusedWindowOnlyForItsOriginalSubscription(string $callback): void
    {
        $masterRouter = Hilos::$sr;
        $worker = new DeliveryFlowWorker($this->pages);
        $router = Hilos::$sr;
        $page = DeliveryFlowPage::PAGE;
        $params = ['key' => 'same'];
        $tableKey = 'hilosLogKeys';
        $secondKey = 'secondWindow';
        $second = $callback === 'second table' ? new DeliveryRestoredWindowTable('target') : null;
        $browser = new DeliveryRestoredWindowBrowser($second !== null);
        Hilos::$browser = $browser;
        $this->factory->page()->beforeResponse = static function (): void {};
        $table = new DeliveryRestoredWindowTable('target');
        Hilos::$table = new DeliveryRestoredWindowTables($table, $second);
        Hilos::$table->configure();
        try {
            foreach (['target', 'neighbor'] as $key) {
                $router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO($key, $page, $params));
                $router->bindPageAgent($key, $page, DeliveryFlowAgent::AGENT_TYPE, null);
                foreach ($second === null ? [$tableKey] : [$tableKey, $secondKey] as $windowKey) {
                    $router->setTableViewport($key, new TableViewportSubscription(
                        $windowKey, sort: TableSortOrderDTO::fromWire([['field' => 'id', 'direction' => 'asc']]), limit: 2,
                    ));
                }
                self::assertSame(PageResendOutcome::Answered, $worker->resendPage($page, $key, $params));
            }
            $this->takeSignals();
            $target = $router->getTableViewport('target', $tableKey);
            $neighbor = $router->getTableViewport('neighbor', $tableKey);
            $first = $target->firstAnchor();
            $last = $target->lastAnchor();
            $anchors = $target->rowAnchors();
            self::assertNotNull($first);
            self::assertNotNull($last);
            self::assertSame(['a', 'b'], $target->rowIds());
            self::assertSame(5, $target->totalCount());

            $originalSecond = $router->getTableViewport('target', $secondKey);
            $router->oweTableWindow('target', $tableKey);
            if ($second !== null) {
                $router->oweTableWindow('target', $secondKey);
            }
            $replace = static function () use ($router, $page, $params): void {
                self::assertSame(DeliveryFlowAgent::AGENT_TYPE, ExecutionContext::currentAgentId());
                $router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO('target', $page, $params));
                $router->bindPageAgent('target', $page, DeliveryFlowAgent::AGENT_TYPE, null);
            };
            $staleRows = [['id' => 'c', 'class' => 'worker', 'label' => 'stale whole']];
            $table->duringQuery = static function () use ($callback, $replace, $staleRows): array {
                if ($callback === 'query') {
                    $replace();
                }
                return $staleRows;
            };
            if ($second !== null) {
                $second->duringQuery = static function () use ($replace, $staleRows): array {
                    $replace();
                    return $staleRows;
                };
            } elseif ($callback === 'progress') {
                $table->duringProgress = static function () use ($replace): array {
                    $replace();
                    return [];
                };
            }
            $original = $router->pageSubscription('target');
            self::assertNotSame(PageResendOutcome::Answered, $worker->resendPage($page, 'target', $params));
            self::assertNotSame($original, $router->pageSubscription('target'));
            self::assertSame($target, $router->getTableViewport('target', $tableKey));
            self::assertSame(['a', 'b'], $target->rowIds());
            self::assertSame(5, $target->totalCount());
            self::assertSame($first, $target->firstAnchor());
            self::assertSame($last, $target->lastAnchor());
            self::assertSame($anchors, $target->rowAnchors());
            self::assertTrue($router->isTableWindowOwed('target', $tableKey));
            if ($originalSecond !== null) {
                self::assertSame($originalSecond, $router->getTableViewport('target', $secondKey));
                self::assertSame(['a', 'b'], $originalSecond->rowIds());
                self::assertTrue($router->isTableWindowOwed('target', $secondKey));
            }
            self::assertSame([], $this->takeSignals());
            $router->clearTableWindowDebt('target', $tableKey);
            self::assertSame($neighbor, $router->getTableViewport('neighbor', $tableKey));
            self::assertSame(['a', 'b'], $neighbor->rowIds());

            $updated = new TableRowMutationDTO(
                TableMutationType::Update, 'a', $table->makeRow(['id' => 'a', 'class' => 'daemon', 'label' => 'live delta']),
            );
            foreach (['target', 'neighbor'] as $key) {
                $browser->publishTableMutations($page, $key, $tableKey, static fn (): array => [$updated]);
            }
            $browser->flushToSignalRouter();
            $deltas = [];
            foreach ($this->takeSignals() as $signal) {
                if ($signal->signalName->getName() === SignalTypeConstants::TABLE_VIEWPORT_DELTA) {
                    $deltas[] = $signal->data->targetAcceptKey;
                }
            }
            self::assertSame(['target', 'neighbor'], $deltas);

            $router->oweTableWindow('target', $tableKey);
            $table->duringQuery = null;
            $table->duringProgress = static fn (): array => [new TableProgressDTO(TableProgressScope::Table, 'running', null, 1, 3)];
            if ($second !== null) {
                $second->duringQuery = null;
            }
            self::assertSame(PageResendOutcome::Answered, $worker->resendPage($page, 'target', $params));
            $answers = array_values(array_filter($this->takeSignals(),
                static fn (SignalDTO $signal): bool => $signal->signalName->getName() === SignalTypeConstants::PAGE_RESPONSE));
            // The answer's window is committed as it leaves the worker.
            self::assertSame(['a', 'b'], $target->rowIds());
            self::assertSame(5, $target->totalCount());
            self::assertSame($first->toArray(), $target->firstAnchor()?->toArray());
            self::assertSame($last->toArray(), $target->lastAnchor()?->toArray());
            self::assertFalse($router->isTableWindowOwed('target', $tableKey));
            self::assertFalse($router->isTableWindowOwed('target', $secondKey));
            self::assertCount(1, $answers);
            self::assertSame('running', $answers[0]->data->data->payload->windows[$tableKey]['progress'][0]['progressKey']);
        } finally {
            Hilos::$sr = $masterRouter;
        }
    }

    /** @return iterable<string, array{string, bool}> Change after the real worker answer, or within its guard */
    public static function ordinaryFanOutContinuations(): iterable
    {
        yield 'whole and same agent bind' => ['bind', true];
        yield 'raw delete refusal and same agent bind' => ['raw', true];
        yield 'owed delete refusal and same agent bind' => ['owed refusal', true];
        yield 'new subscribe with equal params' => ['subscribe', false];
        yield 'merge with equal params' => ['merge', false];
        yield 'new serving address' => ['owner', false];
        yield 'round trip to the same serving address' => ['owner back', false];
        yield 'new session of the same user' => ['session', false];
        yield 'new opt-in record holding the same token and proof' => ['opt-in', false];
        yield 'different router' => ['router', false];
        yield 'same agent bind inside guard' => ['guard', false];
        yield 'same agent bind after a companion but inside assembly' => ['assembly', false];
        yield 'answer canceled while its facets are counted' => ['facets cancel', false];
        yield 'answer canceled in its after-hook' => ['after cancel', false];
        yield 'window the page wrote before assembly of an answer canceled later' => ['page window cancel', false];
        yield 'page_moved that does not leave' => ['move stays', false];
        yield 'table_viewport under the debt answers through one nested page' => ['nested viewport', true];
        yield 'table_viewport under the debt whose nested page is canceled' => ['nested viewport cancel', false];
        yield 'page debt set while the answer is in flight' => ['debt in flight', true];
        yield 'table_rendered of the same window while the answer is in flight' => ['rendered in flight', true];
        yield 'table_rendered of the window the page wrote before assembly while the answer is in flight' => ['page window rendered', true];
        yield 'table_rendered of a new window the page wrote before assembly while the answer is in flight' => ['page new window rendered', true];
        yield 'tab viewport while the answer is in flight' => ['viewport in flight', true];
        yield 'delivery failure while the answer is in flight' => ['failure in flight', true];
        yield 'delivery failure while the answer is in flight then canceled' => ['failure in flight cancel', false];
    }

    #[DataProvider('ordinaryFanOutContinuations')]
    public function testWorkerDrainKeepsAcceptedOutcomeOnOrdinaryRegistration(string $change, bool $delivered): void
    {
        $masterRouter = Hilos::$sr;
        $previousRt = Hilos::$rt;
        $router = new class($change === 'opt-in') extends SignalRouter {
            public int $answers = 0;

            /** @param bool $optIn Whether the fixture page routes to its session owner */
            public function __construct(private readonly bool $optIn)
            {
                parent::__construct();
            }

            /**
             * @param string $page Requested page
             * @return ?PageAgentIndexRoute Session-owner route for the opted-in fixture
             */
            public function pageAgentIndexRoute(string $page): ?PageAgentIndexRoute
            {
                return $this->optIn && $page === DeliveryFlowPage::PAGE
                    ? new PageAgentIndexRoute(PageAgentIndexSource::SESSION_USER_OR_GUEST, null, DeliveryFlowAgent::AGENT_TYPE)
                    : parent::pageAgentIndexRoute($page);
            }

            /**
             * @param WebSocketPageSubscribeSignalDTO|PageSubscriptionContext $authority Original answer authority
             * @param Closure $answer Dispatch to the serving page
             * @param ?PageHandoffIdentity $identity Certified identity when routed by owner
             * @return mixed Outcome from that dispatch
             */
            public function withPageAnswerAuthority(
                WebSocketPageSubscribeSignalDTO|PageSubscriptionContext $authority,
                Closure $answer,
                ?PageHandoffIdentity $identity = null,
            ): mixed {
                ++$this->answers;

                return parent::withPageAnswerAuthority(authority: $authority, answer: $answer, identity: $identity);
            }
        };
        $worker = new DeliveryFlowWorker($this->pages, $router);
        [$daemon, $reader] = $this->attachWorkerIpc($worker);
        $page = DeliveryFlowPage::PAGE;
        $key = 'target';
        $neighbor = 'neighbor';
        $params = ['key' => 'same'];
        $raw = $change === 'raw';
        $refusal = $raw || $change === 'owed refusal';
        // The rows below the first twelve also carry a second recipient, independent frames and the next fact.
        $nested = $change === 'nested viewport' || $change === 'nested viewport cancel';
        $failureInFlight = $change === 'failure in flight' || $change === 'failure in flight cancel';
        $canceled = in_array($change, ['facets cancel', 'after cancel', 'page window cancel', 'nested viewport cancel'], true);
        $pageWindow = $change === 'page window rendered' || $change === 'page new window rendered';
        $windowed = $canceled || $nested || $pageWindow || $failureInFlight || in_array($change, ['rendered in flight', 'viewport in flight'], true);
        $continued = $windowed || $change === 'move stays' || $change === 'debt in flight';
        $owedAfter = $refusal || !$delivered || $change === 'debt in flight' || $change === 'failure in flight';
        // The rows whose after-hook does not run, or whose queue no longer drains, send no group join.
        $joined = !in_array($change, ['raw', 'owed refusal', 'router', 'guard', 'assembly', 'facets cancel', 'move stays'], true);
        $events = [];
        $tableKey = 'hilosLogKeys';
        $browser = $windowed ? new DeliveryRestoredWindowBrowser() : $this->browser;
        $table = new DeliveryRestoredWindowTable($key);
        $sort = TableSortOrderDTO::fromWire([['field' => 'id', 'direction' => 'asc']]);
        $changedRows = [['id' => 'a', 'class' => 'daemon', 'label' => 'changed'], ['id' => 'b', 'class' => 'agent', 'label' => 'changed']];
        $tabWindow = static fn (int $limit): WebSocketTableViewportSignalDTO
            => new WebSocketTableViewportSignalDTO($key, $page, $tableKey, sort: $sort, limit: $limit);
        $queueIndependent = static function (string $name) use ($router, $key): void {
            $router->queueSignal(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_USER),
                new SignalName($name), new WebSocketSignalData(new SignalData(), targetAcceptKey: $key));
        };

        try {
            // The connection stands in the registry, so the group join of the fixture's after-hook is admitted.
            Hilos::$rt = $this->sessionHandoffRuntime($key, 101);
            $subscribe = static function (SignalRouter $router) use ($key, $page, $params, $change): void {
                $deliveryId = $change === 'opt-in' ? $key . ':1' : null;
                $router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO($key, $page, $params, deliveryId: $deliveryId));
                $router->bindPageAgent($key, $page, DeliveryFlowAgent::AGENT_TYPE, null);
                if ($deliveryId !== null) {
                    $router->pageSubscription($key)->admittedIdentity = PageHandoffIdentity::current($key);
                }
            };
            $subscribe($router);
            if ($change === 'opt-in') {
                self::assertSame($key . ':1', $router->pageSubscription($key)?->deliveryId);
                self::assertSame(101, $router->pageSubscription($key)?->admittedIdentity?->sessionId);
            }
            if ($continued) {
                $router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO($neighbor, $page, $params));
                $router->bindPageAgent($neighbor, $page, DeliveryFlowAgent::AGENT_TYPE, null);
            }
            $heldRows = [];
            if ($windowed) {
                // The window the tab holds: served whole once, before the page falls into debt.
                Hilos::$browser = $browser;
                $browser->bindHilosFacade(DeliveryRestoredWindowHilos::class);
                Hilos::$table = new DeliveryRestoredWindowTables($table);
                Hilos::$table->configure();
                $router->setTableViewport($key, new TableViewportSubscription($tableKey, sort: $sort, limit: 2));
                $router->setTableFacets($key, $tableKey, ['class' => ['daemon', 'agent']]);
                self::assertSame(PageResendOutcome::Answered, $worker->resendPage($page, $key, $params));
                foreach ($this->drainWorkerSignals($worker, $daemon, $reader) as $signal) {
                    if ($signal->data->data instanceof PageResponseSignalData) {
                        $heldRows = $signal->data->data->payload->windows[$tableKey]['rows'];
                    }
                }
                $router->answers = 0;
                // That answer recorded its viewer as it left; the one under test records its own.
                $this->factory->page()->audience = [];
                $router->oweTableWindow($key, $tableKey);
                $table->duringQuery = static fn (): array => $changedRows;
            }
            $held = $router->getTableViewport($key, $tableKey);
            $heldAnchors = [$held?->firstAnchor(), $held?->lastAnchor(), $held?->rowAnchors()];
            if ($windowed) {
                self::assertSame(['a', 'b'], $held->rowIds());
                self::assertCount(2, $heldRows);
            }
            if (!$raw) {
                $router->markPageDeliveryFailure($key);
            }
            $resource = PageResource::db('fixture', 'observed');
            $earlier = PageResource::db('fixture', 'earlier');
            if ($refusal) {
                $router->bindPageResource($key, $resource);
            } elseif ($change === 'bind') {
                $this->factory->page()->resource = $resource;
            } elseif ($change === 'move stays') {
                $router->bindPageResource($key, $resource->addressedBy('key', 'slug'));
                $this->browser->reportsMoveOnRecovery = true;
                $this->factory->page()->projection = static fn () => throw new PageMovedException($page, ['key' => 'moved']);
            } elseif ($continued) {
                $router->bindPageResource($key, $earlier);
                $this->factory->page()->resource = $resource;
                if ($failureInFlight) {
                    $this->factory->page()->onQueued = static function () use (&$events): void {
                        $events[] = 'on_queued';
                    };
                }
            }
            $bind = static function () use ($router, $key, $page): void {
                $router->bindPageAgent($key, $page, DeliveryFlowAgent::AGENT_TYPE, null);
            };
            if ($change === 'owed refusal') {
                $this->browser->duringAccess = static function (): void { throw new PageResourceNotFoundException(); };
            } elseif ($change === 'guard') {
                $this->browser->duringAccess = $bind;
            } elseif ($change === 'assembly') {
                $this->factory->page()->projection = $bind;
            } elseif ($change === 'facets cancel') {
                // The window query comes first; the queries after it count the options beside the window.
                $queries = 0;
                $table->duringQuery = static function () use (&$queries, $bind, $changedRows): array {
                    if (++$queries === 2) {
                        $bind();
                    }

                    return $changedRows;
                };
            } elseif ($canceled) {
                $this->factory->page()->afterResponse = $bind;
                if ($change === 'page window cancel') {
                    $this->factory->page()->beforeResponse = static function () use ($router, $key, $tableKey): void {
                        $router->setTableViewport($key, new TableViewportSubscription($tableKey, limit: 1));
                    };
                }
            } elseif ($change === 'page window rendered') {
                // The page writes the window the tab holds as its own before the answer is assembled.
                $this->factory->page()->beforeResponse = static function () use ($router, $key, $held): void {
                    $router->setTableViewport($key, $held);
                };
            } elseif ($change === 'page new window rendered') {
                // The page writes a new window of the same description before the answer is assembled.
                $this->factory->page()->beforeResponse = static function () use ($router, $key, $tableKey, $sort): void {
                    $router->setTableViewport($key, new TableViewportSubscription($tableKey, sort: $sort, limit: 2));
                };
            }

            $resender = $this->createMock(PageResender::class);
            $viewerBeforeExit = null;
            if ($raw) {
                $resender->expects(self::once())->method('refuseDeletedResource')->willReturnCallback(
                    static function (string $page, string $key) use ($worker, $router): PageResendOutcome {
                        $outcome = $worker->refuseDeletedResource($page, $key);
                        self::assertSame(PageResendOutcome::Refused, $outcome);
                        $router->bindPageAgent($key, $page, DeliveryFlowAgent::AGENT_TYPE, null);

                        return $outcome;
                    },
                );
            } else {
                $resends = 0;
                $resendCallback = function (string $page, string $key, array $params, bool $reportRefusal) use (
                    $worker, $router, $browser, $change, $refusal, $subscribe, $canceled, $tableKey, $tabWindow, &$resends, &$viewerBeforeExit,
                ): PageResendOutcome {
                    $outcome = $worker->resendPage($page, $key, $params, $reportRefusal);
                    if (++$resends === 2) {
                        self::assertSame(PageResendOutcome::Answered, $outcome, 'The next fact answers the owed page whole.');

                        return $outcome;
                    }
                    // What the after-hook recorded between staging its viewer and the exit of the answer.
                    $viewerBeforeExit = isset($this->factory->page()->audience[$key]);
                    if ($change === 'guard' || $change === 'assembly' || $canceled) {
                        self::assertSame(PageResendOutcome::Unserved, $outcome);

                        return $outcome;
                    }
                    self::assertSame(match (true) {
                        $refusal => PageResendOutcome::Refused,
                        $change === 'move stays' => PageResendOutcome::Moved,
                        default => PageResendOutcome::Answered,
                    }, $outcome);
                    // What reaches the worker between the answer and the drain of its queue.
                    match ($change) {
                        'subscribe', 'move stays' => $subscribe($router),
                        'merge' => $router->updatePageSubscription($page, new WebSocketPageUpdateSubscriptionSignalDTO($key, $page, $params)),
                        'owner', 'owner back' => $router->bindPageAgent($key, $page, DeliveryFlowAgent::AGENT_TYPE, 'new-owner'),
                        'router' => $subscribe(Hilos::$sr = new SignalRouter()),
                        'debt in flight' => $router->markPageDeliveryFailure($key),
                        'rendered in flight', 'page window rendered', 'page new window rendered' => $this->pages->dispatchTableRendered(
                            new WebSocketTableRenderedSignalDTO($key, $page, $tableKey, ['label']), SignalSource::WEBSOCKET, $page,
                        ),
                        'viewport in flight' => $this->pages->dispatchTableViewport($tabWindow(1), SignalSource::WEBSOCKET, $page),
                        'failure in flight', 'failure in flight cancel' => (function () use (
                            $browser, $tabWindow, $page, $change, $router, $key, $params,
                        ): void {
                            $browser->brokenGuard = true;
                            $this->pages->dispatchTableViewport($tabWindow(2), SignalSource::WEBSOCKET, $page);
                            $this->pages->dispatchTableViewport($tabWindow(2), SignalSource::WEBSOCKET, $page);
                            $browser->brokenGuard = false;
                            if ($change === 'failure in flight cancel') {
                                $router->updatePageSubscription($page, new WebSocketPageUpdateSubscriptionSignalDTO($key, $page, $params));
                            }
                        })(),
                        default => null,
                    };
                    if ($change === 'session') {
                        Hilos::$rt = $this->sessionHandoffRuntime($key, 102);
                    }
                    if (in_array($change, ['bind', 'owed refusal', 'owner back', 'session', 'opt-in'], true)) {
                        $proof = $router->pageSubscription($key)->admittedIdentity;
                        $router->bindPageAgent($key, $page, DeliveryFlowAgent::AGENT_TYPE, null);
                        $router->pageSubscription($key)->admittedIdentity = $proof;
                    }

                    return $outcome;
                };
                if ($failureInFlight) {
                    $resender = new class($worker, $resendCallback, $events) implements PageResender, PageDeliveryReleaser {
                        /**
                         * @param DeliveryFlowWorker $worker Worker serving the fixture page
                         * @param Closure(string, string, array<string, string>, bool): PageResendOutcome $resend Resend handler
                         * @param list<string> $events Recorded lifecycle events
                         */
                        public function __construct(
                            private readonly DeliveryFlowWorker $worker,
                            private readonly Closure $resend,
                            private array &$events,
                        ) {
                        }

                        /**
                         * @param string $page Page to re-send
                         * @param string $acceptKey Connection to answer
                         * @param array<string, string> $params Route params
                         * @param bool $reportRefusal Whether to report domain refusal
                         * @return PageResendOutcome Outcome of the resend attempt
                         */
                        public function resendPage(string $page, string $acceptKey, array $params, bool $reportRefusal = false): PageResendOutcome
                        {
                            return ($this->resend)($page, $acceptKey, $params, $reportRefusal);
                        }

                        /**
                         * @param string $page Page whose row was deleted
                         * @param string $acceptKey Connection to refuse
                         * @return PageResendOutcome Always unserved in this case
                         */
                        public function refuseDeletedResource(string $page, string $acceptKey): PageResendOutcome
                        {
                            return PageResendOutcome::Unserved;
                        }

                        /**
                         * @param string $page Page whose address changed
                         * @param string $acceptKey Connection to move
                         * @param array<string, string> $targetParams Target route params
                         * @return PageResendOutcome Always unserved in this case
                         */
                        public function moveRenamedResource(string $page, string $acceptKey, array $targetParams): PageResendOutcome
                        {
                            return PageResendOutcome::Unserved;
                        }

                        /**
                         * @param string $page Page whose delivery failed
                         * @param string $acceptKey Connection released after failure
                         */
                        public function releaseFailedPageDelivery(string $page, string $acceptKey): void
                        {
                            $this->events[] = 'release';
                            $this->worker->releaseFailedPageDelivery($page, $acceptKey);
                        }
                    };
                } else {
                    $resender->expects($continued && $owedAfter ? self::exactly(2) : self::once())
                        ->method('resendPage')
                        ->willReturnCallback($resendCallback);
                }
            }
            $browser->bindPageResender($resender);
            if ($continued) {
                $queueIndependent('independent_before');
                $browser->publishPageData($page, $neighbor, static fn () => new PagePayload(data: ['portion' => 'first']), []);
            }
            if ($refusal) {
                $this->browser->record(SourceChange::dbDeleted('fixture', 'observed'));
            } elseif ($change === 'move stays') {
                $this->browser->record(SourceChange::dbUpdated('fixture', 'observed', ['slug' => 'moved']));
            } elseif ($nested) {
                $this->pages->dispatchTableViewport($tabWindow(2), SignalSource::WEBSOCKET, $page);
            } else {
                $browser->publishPageData($page, $key, static fn () => new PagePayload(data: ['portion' => 'first']), []);
                if ($change === 'bind' || $change === 'guard') {
                    $browser->publishPageData($page, $key, static fn () => new PagePayload(data: ['portion' => 'second']), []);
                }
            }
            self::assertSame([], $browser->flushToSignalRouter());
            if ($continued) {
                $queueIndependent('independent_after');
            }
            if ($refusal) {
                self::assertNull($router->pageResource($key));
            }
            self::assertSame(1, $router->answers, 'The real worker dispatch uses the compatible router override.');
            if ($failureInFlight) {
                self::assertSame([], $events);
            }
            $replies = [];
            $names = [];
            $frames = [];
            $answerRows = [];
            $ipc = [];
            foreach ($this->drainWorkerFrames($worker, $daemon, $reader) as $frame) {
                if ($frame instanceof WorkerGroupJoinDTO) {
                    self::assertSame(DeliveryFlowPage::GROUP, $frame->data->group);
                    $ipc[] = [SignalTypeConstants::GROUP_JOIN, $frame->data->acceptKey];
                    continue;
                }
                if (!$frame instanceof WorkerAgentMessageDTO || !$frame->signal->data instanceof WebSocketSignalData) {
                    continue;
                }
                $signal = $frame->signal;
                $frames[] = $ipc[] = [$signal->signalName->getName(), $signal->data->targetAcceptKey];
                if ($signal->data->targetAcceptKey !== $key) {
                    continue;
                }
                $reply = $signal->data->data;
                $names[] = $signal->signalName->getName();
                if ($reply instanceof PageResponseSignalData) {
                    self::assertSame([], $reply->payload->data);
                    $answerRows = $reply->payload->windows[$tableKey]['rows'] ?? [];
                    $replies[] = $signal->signalName->getName();
                } elseif ($reply instanceof PageSubscriptionErrorSignalData) {
                    if ($change === 'failure in flight') {
                        self::assertSame(HttpConstants::HTTP_INTERNAL_ERROR, $reply->httpCode);
                        self::assertSame('internal_error', $reply->errorCode);
                    } else {
                        self::assertSame(HttpConstants::HTTP_NOT_FOUND, $reply->httpCode);
                    }
                    $replies[] = $signal->signalName->getName();
                }
            }
            $expectedReplies = match (true) {
                !$delivered => [],
                $refusal => [SignalConstants::SUBSCRIPTION_PAGE_ERROR],
                $change === 'failure in flight' => [SignalTypeConstants::PAGE_RESPONSE, SignalConstants::SUBSCRIPTION_PAGE_ERROR],
                default => [SignalTypeConstants::PAGE_RESPONSE],
            };
            self::assertSame($expectedReplies, $replies);
            if ($change === 'bind') {
                // The answer binds its resource as it leaves the worker.
                self::assertSame($resource, $router->pageResource($key));
                self::assertSame(['own_state', SignalTypeConstants::PAGE_RESPONSE, SignalTypeConstants::TABLE_FACET_COUNTS, 'after_response'],
                    $names);
            } elseif ($continued) {
                // The second recipient and the first one's independent frames keep their order around the answer.
                $expected = [['independent_before', $key], [SignalTypeConstants::PAGE_RESPONSE, $neighbor]];
                if ($delivered) {
                    // The counts beside a window the tab replaced in flight do not come from the earlier snapshot.
                    $counts = ($change === 'viewport in flight' || $change === 'failure in flight')
                        ? []
                        : [[SignalTypeConstants::TABLE_FACET_COUNTS, $key]];
                    // A page writing its window before assembly sends no state of its own there.
                    $ownState = $pageWindow ? [] : [['own_state', $key]];
                    $expected = [...$expected, ...$ownState, [SignalTypeConstants::PAGE_RESPONSE, $key], ...$counts,
                        ['after_response', $key]];
                }
                if ($change === 'nested viewport' || $change === 'viewport in flight') {
                    $expected[] = [SignalTypeConstants::TABLE_WINDOW, $key];
                }
                if ($change === 'viewport in flight') {
                    $expected[] = [SignalTypeConstants::TABLE_FACET_COUNTS, $key];
                }
                if ($change === 'failure in flight') {
                    $expected[] = [SignalConstants::SUBSCRIPTION_PAGE_ERROR, $key];
                }
                $expected[] = ['independent_after', $key];
                self::assertSame($expected, $frames);
            } elseif (!$delivered) {
                self::assertSame([], $names);
            }
            // The viewer the after-hook records lands as the answer's main frame leaves, never behind one that does not.
            if (!$raw) {
                self::assertFalse($viewerBeforeExit, 'The viewer waits for the answer to leave.');
            }
            self::assertSame($delivered && !$refusal, isset($this->factory->page()->audience[$key]));
            // The group join is no frame of the answer: it leaves in its place in the queue whether the answer leaves or not.
            $joins = array_keys($ipc, [SignalTypeConstants::GROUP_JOIN, $key], true);
            self::assertCount($joined ? 1 : 0, $joins);
            if (in_array('after_response', $names, true)) {
                self::assertSame(['after_response', $key], $ipc[$joins[0] + 1]);
            }
            if ($change === 'after cancel') {
                self::assertSame([['independent_before', $key], [SignalTypeConstants::PAGE_RESPONSE, $neighbor],
                    [SignalTypeConstants::GROUP_JOIN, $key], ['independent_after', $key]], $ipc);
            }
            if ($change === 'failure in flight') {
                self::assertSame(['on_queued', 'release'], $events);
                self::assertNull($router->pageDeliveryFailurePayer($key));
            } elseif ($change === 'failure in flight cancel') {
                self::assertSame([], $events);
            }
            // The page debt stands where it stood before the answer when the answer does not leave.
            self::assertSame($owedAfter, $router->hasPageDeliveryFailure($key));
            if (!$delivered && $change !== 'router') {
                // Standing again, not being paid by an answer that never left.
                self::assertNull($router->pageDeliveryFailurePayer($key));
            }
            if ($continued && $change !== 'move stays') {
                self::assertSame($delivered ? $resource : $earlier, $router->pageResource($key));
            }
            if ($windowed) {
                $window = $router->getTableViewport($key, $tableKey);
                self::assertSame(!$delivered, $router->isTableWindowOwed($key, $tableKey));
                if ($canceled && !$nested) {
                    // Nothing of a canceled answer is written: the window the tab holds stays as it was served.
                    self::assertSame($held, $window);
                    self::assertSame(['a', 'b'], $window->rowIds());
                    self::assertSame(5, $window->totalCount());
                    self::assertSame($heldAnchors, [$window->firstAnchor(), $window->lastAnchor(), $window->rowAnchors()]);
                    foreach ($heldRows as $row) {
                        self::assertTrue($window->matchesRow((string) $row['rowKey'], $row));
                    }
                } elseif ($change === 'rendered in flight' || $pageWindow) {
                    // The window data of the answer, with the fields the tab declared over the same window.
                    if ($change === 'page new window rendered') {
                        // The fields the tab declared over the window it held ride over the one the page wrote instead.
                        self::assertFalse($window->isSameWindow($held));
                    }
                    self::assertSame(['label'], $window->rendered);
                    self::assertSame(2, $window->totalCount());
                    self::assertCount(2, $answerRows);
                    foreach ($answerRows as $row) {
                        self::assertTrue($window->matchesRow((string) $row['rowKey'], $row));
                    }
                } elseif ($change === 'viewport in flight') {
                    // The tab's own newer window wins over the one the answer drafted.
                    self::assertSame(1, $window->limit);
                    self::assertSame(['a'], $window->rowIds());
                }
            }

            if ($continued) {
                $table->duringQuery = null;
                $this->factory->page()->projection = null;
                $this->factory->page()->beforeResponse = null;
                $this->factory->page()->afterResponse = null;
                $this->factory->page()->onQueued = null;
                foreach ([$neighbor, $key] as $acceptKey) {
                    $browser->publishPageData($page, $acceptKey, static fn () => new PagePayload(data: ['portion' => 'next']), []);
                }
                self::assertSame([], $browser->flushToSignalRouter());
                // An owed page takes the next fact whole; a paid one takes it as data.
                self::assertSame([[$neighbor, 'next'], [$key, $owedAfter ? null : 'next']],
                    $this->drainWorkerPageReplies($worker, $daemon, $reader));
                self::assertFalse($router->hasPageDeliveryFailure($key));
                if ($failureInFlight) {
                    self::assertSame(2, $resends);
                }
            }
        } finally {
            $daemon->close();
            socket_close($reader);
            Hilos::$rt = $previousRt;
            Hilos::$sr = $masterRouter;
        }
    }

    /**
     * @return iterable<string, array{
     *     string,
     *     string,
     *     bool,
     *     ?PageResendOutcome,
     *     list<array{string, string}>,
     *     bool,
     *     ?int,
     * }>
     */
    public static function companionFrameAdmissionCases(): iterable
    {
        $target = 'target';
        $other = 'other';
        $before = ['independent_before', $target];
        $during = ['independent_during', $other];
        $after = ['independent_after', $other];
        $fullFrames = [
            $before,
            ['own_state', $target],
            $during,
            [SignalTypeConstants::PAGE_RESPONSE, $target],
            [SignalTypeConstants::TABLE_FACET_COUNTS, $target],
            ['after_response', $target],
            $after,
        ];
        $coldFullFrames = [
            $before,
            [SignalTypeConstants::RT_STALENESS, $target],
            ['own_state', $target],
            $during,
            [SignalTypeConstants::PAGE_RESPONSE, $target],
            [SignalTypeConstants::TABLE_FACET_COUNTS, $target],
            ['after_response', $target],
            [SignalConstants::DELIVERY_COMPLETE, $target],
            $after,
        ];
        $coldErrorFrames = [
            $before,
            [SignalTypeConstants::RT_STALENESS, $target],
            $during,
            [SignalConstants::SUBSCRIPTION_PAGE_ERROR, $target],
            [SignalConstants::DELIVERY_COMPLETE, $target],
            $after,
        ];
        $coldMoveFrames = [
            $before,
            [SignalTypeConstants::RT_STALENESS, $target],
            $during,
            [SignalConstants::PAGE_MOVED, $target],
            [SignalConstants::DELIVERY_COMPLETE, $target],
            $after,
        ];
        $errorFrames = [
            $before,
            $during,
            [SignalConstants::SUBSCRIPTION_PAGE_ERROR, $target],
            $after,
        ];
        $moveFrames = [
            $before,
            $during,
            [SignalConstants::PAGE_MOVED, $target],
            $after,
        ];
        $silentFrames = [$before, $during, $after];

        yield 'cold subscribe: full answer keeps own_state before page_response in FIFO' => [
            'cold', 'ok', false, null, $coldFullFrames, false, null,
        ];
        yield 'cold subscribe: refusal after own_state drops companion and sends subscription_page_error' => [
            'cold', 'refusal', false, null, $coldErrorFrames, true, HttpConstants::HTTP_NOT_FOUND,
        ];
        yield 'cold subscribe: first internal failure after own_state drops companion and reports error once' => [
            'cold', 'runtime_error', false, null, $coldErrorFrames, true, HttpConstants::HTTP_INTERNAL_ERROR,
        ];
        yield 'cold subscribe: move after own_state drops companion and sends only page_moved' => [
            'cold', 'move', false, null, $coldMoveFrames, false, null,
        ];
        yield 'access reassess: full answer keeps own_state before page_response in FIFO' => [
            'reassess', 'ok', false, null, $fullFrames, false, null,
        ];
        yield 'access reassess: refusal after own_state drops companion and sends subscription_page_error' => [
            'reassess', 'refusal', false, null, $errorFrames, true, HttpConstants::HTTP_NOT_FOUND,
        ];
        yield 'access reassess: first internal failure after own_state drops companion and sends error once' => [
            'reassess', 'runtime_error', false, null, $errorFrames, true, HttpConstants::HTTP_INTERNAL_ERROR,
        ];
        yield 'access reassess: move after own_state drops companion and sends only page_moved' => [
            'reassess', 'move', false, null, $moveFrames, false, null,
        ];
        yield 'un-owed resend: first internal failure reports error once without own_state and silences repeat' => [
            'resend_first_failure', 'runtime_error', false, PageResendOutcome::Failed, $errorFrames, true, HttpConstants::HTTP_INTERNAL_ERROR,
        ];
        yield 'owed resend: silent runtime failure drops own_state and keeps debt' => [
            'resend_owed', 'runtime_error', true, PageResendOutcome::Failed, $silentFrames, true, null,
        ];
        yield 'owed resend: silent internal subscription failure drops own_state and keeps debt' => [
            'resend_owed', 'internal_error', true, PageResendOutcome::Failed, $silentFrames, true, null,
        ];
        yield 'owed resend: silent refusal drops own_state and keeps debt' => [
            'resend_owed', 'refusal', true, PageResendOutcome::Refused, $silentFrames, true, null,
        ];
        yield 'owed resend: silent move without reportMove drops own_state and keeps debt' => [
            'resend_owed', 'move', true, PageResendOutcome::Refused, $silentFrames, true, null,
        ];
        yield 'owed resend: permitted refusal on delete drops own_state and sends only subscription_page_error' => [
            'resend_owed_delete', 'refusal', true, PageResendOutcome::Refused, $errorFrames, true, HttpConstants::HTTP_NOT_FOUND,
        ];
        yield 'owed resend: permitted move on recovery drops own_state and sends only page_moved' => [
            'resend_owed_move', 'move', true, PageResendOutcome::Moved, $moveFrames, false, null,
        ];
        yield 'owed resend: full recovery answer keeps own_state before page_response and clears debt' => [
            'resend_owed', 'ok', true, PageResendOutcome::Answered, $fullFrames, false, null,
        ];
        yield 'resend: a non-finite page payload reports once until a whole reply exits' => [
            'resend_encoding', 'non_finite', false, null, $errorFrames, true, HttpConstants::HTTP_INTERNAL_ERROR,
        ];
        yield 'cold subscribe: refusal for a non-finite page precedes completion and reassess recovers' => [
            'cold_encoding', 'non_finite', false, null, $coldErrorFrames, true, HttpConstants::HTTP_INTERNAL_ERROR,
        ];
        yield 'cold subscribe: a throwing after-hook still leaves one encoding refusal before completion' => [
            'cold_encoding', 'non_finite_after_hook', false, null, $coldErrorFrames, true, HttpConstants::HTTP_INTERNAL_ERROR,
        ];
        $replacedColdFrames = [
            $before, [SignalTypeConstants::RT_STALENESS, $target], $during, [SignalConstants::DELIVERY_COMPLETE, $target], $after,
        ];
        yield 'cold subscribe: a replaced same-page registration receives no refusal from the earlier response' => [
            'cold_replaced', 'non_finite', false, null, $replacedColdFrames, false, null,
        ];
        yield 'cold subscribe: a replaced same-page registration receives no encodable response from the earlier token' => [
            'cold_replaced', 'ok', false, null, $replacedColdFrames, false, null,
        ];
        yield 'standalone whole response: only an admitted whole response can open or pay its debt' => [
            'standalone_encoding', 'non_finite', false, null, [
                $before, [SignalConstants::SUBSCRIPTION_PAGE_ERROR, $target], [SignalTypeConstants::PAGE_RESPONSE, $other], $after,
            ], true, HttpConstants::HTTP_INTERNAL_ERROR,
        ];
    }

    /**
     * @param list<array{string, string}> $expectedFrames Expected [signalName, acceptKey] pairs in IPC FIFO order
     */
    #[DataProvider('companionFrameAdmissionCases')]
    public function testWorkerIpcAdmitsEarlyCompanionFramesOnlyWithAcceptedPageResponse(
        string $entry,
        string $outcomeKind,
        bool $seedDebt,
        ?PageResendOutcome $expectedResendOutcome,
        array $expectedFrames,
        bool $expectedDebt,
        ?int $expectedErrorHttpCode,
    ): void {
        $masterRouter = Hilos::$sr;
        $router = new SignalRouter();
        $worker = new DeliveryFlowWorker($this->pages, $router);
        [$daemon, $reader] = $this->attachWorkerIpc($worker);
        $page = DeliveryFlowPage::PAGE;
        $key = 'target';
        $other = 'other';
        $params = ['key' => 'same'];
        $movedParams = ['key' => 'moved'];
        $queueIndependent = static function (string $name, string $acceptKey) use ($router): void {
            $router->queueSignal(
                new SignalSource(SignalSource::AGENT),
                new SignalType(SignalTypeConstants::WS_USER),
                new SignalName($name),
                new WebSocketSignalData(new SignalData(), targetAcceptKey: $acceptKey),
            );
        };

        try {
            if (!in_array($entry, ['cold', 'cold_encoding', 'cold_replaced'], true)) {
                $deliveryId = $entry === 'resend_encoding' ? $key . ':1' : null;
                $router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO($key, $page, $params, deliveryId: $deliveryId));
                $router->bindPageAgent($key, $page, DeliveryFlowAgent::AGENT_TYPE, null);
            }
            if (in_array($entry, ['resend_encoding', 'cold_encoding', 'cold_replaced'], true)) {
                $this->assertWorkerPageEncodingDebt(
                    $router, $worker, $daemon, $reader, $queueIndependent, $expectedFrames, $entry, $outcomeKind,
                );
                return;
            }
            if ($entry === 'standalone_encoding') {
                $this->assertStandalonePageEncodingDebt($router, $worker, $daemon, $reader, $queueIndependent, $expectedFrames);
                return;
            }
            if ($seedDebt) {
                $router->markPageDeliveryFailure($key);
            }
            if ($entry === 'reassess') {
                $this->browser->accessDependsOnIdentity = true;
            } elseif ($entry === 'resend_first_failure') {
                $this->browser->sendWholeOnFact = true;
            } elseif ($entry === 'resend_owed_delete') {
                $router->bindPageResource($key, PageResource::db('fixture', 'observed'));
            } elseif ($entry === 'resend_owed_move') {
                $router->bindPageResource($key, PageResource::db('fixture', 'observed')->addressedBy('key', 'slug'));
                $this->browser->reportsMoveOnRecovery = true;
            }

            $this->factory->page()->projection = static function () use (
                $queueIndependent,
                $other,
                $outcomeKind,
                $page,
                $movedParams,
            ): void {
                $queueIndependent('independent_during', $other);
                match ($outcomeKind) {
                    'ok' => null,
                    'runtime_error' => throw new RuntimeException('projection failed'),
                    'internal_error' => throw new PageInternalErrorException('projection internal error'),
                    'refusal' => throw new PageResourceNotFoundException(),
                    'move' => throw new PageMovedException($page, $movedParams),
                };
            };

            $outcomes = [];
            if ($expectedResendOutcome !== null) {
                $resender = $this->createMock(PageResender::class);
                $resender->expects($entry === 'resend_first_failure' ? self::exactly(2) : self::once())
                    ->method('resendPage')
                    ->willReturnCallback(
                        static function (string $resendPage, string $resendKey, array $resendParams, bool $reportRefusal) use (
                            $worker,
                            &$outcomes,
                        ): PageResendOutcome {
                            $outcome = $worker->resendPage($resendPage, $resendKey, $resendParams, $reportRefusal);
                            $outcomes[] = $outcome;

                            return $outcome;
                        },
                    );
                $this->browser->bindPageResender($resender);
            }

            $queueIndependent('independent_before', $key);
            if ($entry === 'cold') {
                $this->dispatchWorkerPageDelivery(
                    $worker, SignalTypeConstants::PAGE_SUBSCRIBE,
                    new WebSocketPageSubscribeSignalDTO($key, $page, $params, deliveryId: $key . ':1'),
                );
            } elseif ($entry === 'reassess') {
                $this->dispatchWorkerPageDelivery($worker, SignalTypeConstants::PAGE_ACCESS_REASSESS,
                    new WebSocketPageSubscribeSignalDTO($key, $page, $params));
            } elseif ($entry === 'resend_first_failure') {
                $this->browser->record(SourceChange::dbUpdated('fixture', 'observed', ['name' => 'updated']));
                self::assertSame([], $this->browser->flushToSignalRouter());
            } elseif ($entry === 'resend_owed_delete') {
                $this->browser->record(SourceChange::dbDeleted('fixture', 'observed'));
                self::assertSame([], $this->browser->flushToSignalRouter());
            } elseif ($entry === 'resend_owed_move') {
                $this->browser->record(SourceChange::dbUpdated('fixture', 'observed', ['slug' => 'moved']));
                self::assertSame([], $this->browser->flushToSignalRouter());
            } else {
                $this->browser->publishPageData($page, $key, static fn () => new PagePayload(data: ['portion' => 'first']), []);
                self::assertSame([], $this->browser->flushToSignalRouter());
            }
            $queueIndependent('independent_after', $other);

            $signals = $this->drainWorkerSignals($worker, $daemon, $reader);
            $actualFrames = [];
            foreach ($signals as $signal) {
                self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                $actualFrames[] = [$signal->signalName->getName(), $signal->data->targetAcceptKey];
                $payload = $signal->data->data;
                if ($payload instanceof PageResponseSignalData) {
                    self::assertSame($page, $payload->pageKey);
                    self::assertSame([], $payload->payload->data);
                } elseif ($payload instanceof PageSubscriptionErrorSignalData) {
                    self::assertSame($page, $payload->page);
                    self::assertSame($expectedErrorHttpCode, $payload->httpCode);
                } elseif ($payload instanceof PageMovedSignalData) {
                    self::assertSame($page, $payload->page);
                    self::assertSame($page, $payload->targetPage);
                    self::assertSame($movedParams, $payload->targetParams);
                } elseif ($payload instanceof DeliveryCompleteSignalData) {
                    self::assertSame($page, $payload->page);
                    self::assertSame($key . ':1', $payload->deliveryId);
                }
            }

            self::assertSame($expectedFrames, $actualFrames);
            if ($expectedResendOutcome !== null) {
                self::assertSame([$expectedResendOutcome], $outcomes);
            }
            self::assertSame($expectedDebt, Hilos::$sr->hasPageDeliveryFailure($key));

            if ($entry === 'resend_first_failure') {
                $queueIndependent('independent_before', $key);
                $this->browser->record(SourceChange::dbUpdated('fixture', 'observed', ['name' => 'updated-again']));
                self::assertSame([], $this->browser->flushToSignalRouter());
                $queueIndependent('independent_after', $other);

                $repeatFrames = array_map(
                    static fn (SignalDTO $signal): array => [$signal->signalName->getName(), $signal->data->targetAcceptKey],
                    $this->drainWorkerSignals($worker, $daemon, $reader),
                );
                self::assertSame(
                    [['independent_before', $key], ['independent_during', $other], ['independent_after', $other]],
                    $repeatFrames,
                );
                self::assertSame([PageResendOutcome::Failed, PageResendOutcome::Failed], $outcomes);
                self::assertTrue(Hilos::$sr->hasPageDeliveryFailure($key));
            }
        } finally {
            $daemon->close();
            socket_close($reader);
            Hilos::$sr = $masterRouter;
        }
    }

    private function dispatchWorkerPageDelivery(DeliveryFlowWorker $worker, string $type, WebSocketPageSubscribeSignalDTO $request): void
    {
        $worker->handleDaemonMessage(new DaemonAgentMessageDTO(
            DeliveryFlowAgent::AGENT_TYPE,
            new SignalDTO(
                new SignalSource($type === SignalTypeConstants::PAGE_SUBSCRIBE ? SignalSource::WEBSOCKET : SignalSource::WORKER),
                new SignalType($type),
                new SignalName($request->page ?? DeliveryFlowPage::PAGE),
                $request,
            ),
        ));
    }

    /**
     * @param Closure(string, string): void $queueIndependent Queues a frame outside the page attempt
     * @param list<array{string, string}> $firstFailureFrames First addressed refusal and neighboring frames
     */
    private function assertWorkerPageEncodingDebt(
        SignalRouter $router,
        DeliveryFlowWorker $worker,
        WorkerDaemonClient $daemon,
        Socket $reader,
        Closure $queueIndependent,
        array $firstFailureFrames,
        string $entry,
        string $outcomeKind,
    ): void {
        $page = $this->factory->page();
        $key = 'target';
        $other = 'other';
        $page->projection = static fn () => $queueIndependent('independent_during', $other);
        $this->browser->sendWholeOnFact = true;
        $this->browser->bindPageResender($worker);
        $this->browser->accessDependsOnIdentity = true;
        $throwsAfterFirstResponse = $outcomeKind === 'non_finite_after_hook';
        $throwAfterResponse = $throwsAfterFirstResponse;
        $left = 0;
        $page->afterResponse = static function (string $acceptKey) use ($router, &$left, &$throwAfterResponse): void {
            $router->stagePageAnswerEffect($acceptKey, static function () use (&$left): void {
                ++$left;
            });
            if ($throwAfterResponse) {
                $throwAfterResponse = false;
                throw new RuntimeException('after-response callback failed');
            }
        };
        $bad = new PagePayload(data: ['amount' => INF, 'label' => 'private page data']);
        $amount = new class implements JsonSerializable {
            public int $encodings = 0;

            public function jsonSerialize(): int
            {
                ++$this->encodings;
                return 42;
            }
        };
        $good = new PagePayload(data: ['amount' => $amount]);
        $silent = [['independent_during', $other]];
        $refusal = [...$silent, [SignalConstants::SUBSCRIPTION_PAGE_ERROR, $key]];
        $answer = [
            ['own_state', $key],
            ...$silent,
            [SignalTypeConstants::PAGE_RESPONSE, $key],
            [SignalTypeConstants::TABLE_FACET_COUNTS, $key],
            ['after_response', $key],
        ];

        $logFile = tempnam(sys_get_temp_dir(), 'hilos-page-answer-encoding');
        self::assertIsString($logFile);
        Logger::setLogFile($logFile);
        try {
            $cycles = [
                'first failure' => [[$bad], $firstFailureFrames, true, 1, 0],
                'repeat of the same payload' => [[$bad], $silent, true, 1, 0],
                'repeat with a newer payer already queued' => [[$bad, $good], [...$silent, ...$answer], false, 1, 1],
                'already queued answer pays a newly opened debt' => [[$bad, $good], [...$refusal, ...$answer], false, 2, 2],
                'failure after payment opens a new cycle' => [[$bad], $refusal, true, 3, 2],
            ];
            if ($entry === 'cold_replaced') {
                $initial = $outcomeKind === 'ok' ? new PagePayload(data: ['amount' => 42]) : $bad;
                $cycles = ['first failure' => [[$initial], $firstFailureFrames, false, 0, 0]];
            }
            foreach ($cycles as $step => [$payloads, $expectedFrames, $owesPage, $diagnostics, $expectedLeaves]) {
                if ($step === 'first failure') {
                    $queueIndependent('independent_before', $key);
                }
                foreach ($payloads as $payload) {
                    $page->payload = $payload;
                    if ($entry !== 'resend_encoding' && $step === 'first failure') {
                        $this->dispatchWorkerPageDelivery(
                            $worker, SignalTypeConstants::PAGE_SUBSCRIBE,
                            new WebSocketPageSubscribeSignalDTO($key, params: ['key' => 'same'], deliveryId: $key . ':1'),
                        );
                        if ($entry === 'cold_replaced') {
                            $router->subscribeToPage($page::PAGE,
                                new WebSocketPageSubscribeSignalDTO($key, $page::PAGE, deliveryId: $key . ':2'));
                            $router->bindPageAgent($key, $page::PAGE, DeliveryFlowAgent::AGENT_TYPE, null);
                        }
                    } elseif ($entry === 'cold_encoding' && ($step === 'repeat of the same payload'
                        || $payload === $good || $step === 'failure after payment opens a new cycle')) {
                        $this->dispatchWorkerPageDelivery(
                            $worker, SignalTypeConstants::PAGE_ACCESS_REASSESS,
                            new WebSocketPageSubscribeSignalDTO($key, $page::PAGE, ['key' => 'same']),
                        );
                    } else {
                        $this->browser->record(SourceChange::dbUpdated('fixture', 'observed', ['name' => $step]));
                        self::assertSame([], $this->browser->flushToSignalRouter());
                    }
                }
                if ($step === 'first failure') {
                    $queueIndependent('independent_after', $other);
                    self::assertSame($throwsAfterFirstResponse, $router->hasPageDeliveryFailure($key));
                }

                $frames = [];
                foreach ($this->drainWorkerSignals($worker, $daemon, $reader, count($expectedFrames)) as $signal) {
                    self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                    $frames[] = [$signal->signalName->getName(), $signal->data->targetAcceptKey];
                    $payload = $signal->data->data;
                    if ($payload instanceof PageSubscriptionErrorSignalData) {
                        $error = PageErrorMessages::forStatus(HttpConstants::HTTP_INTERNAL_ERROR);
                        self::assertSame($page::PAGE, $payload->page);
                        self::assertSame(HttpConstants::HTTP_INTERNAL_ERROR, $payload->httpCode);
                        self::assertSame('internal_error', $payload->errorCode);
                        self::assertSame($error->title, $payload->title);
                        self::assertSame($error->message, $payload->message);
                        self::assertSame($page::PAGE, $signal->meta[WebSocketPageSubscribeSignalDTO::PAGE]);
                        self::assertSame($key . ':1', $signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID]);
                    } elseif ($payload instanceof PageResponseSignalData) {
                        self::assertSame(['amount' => 42], $payload->payload->data);
                    } elseif ($payload instanceof DeliveryCompleteSignalData) {
                        self::assertSame($page::PAGE, $payload->page);
                        self::assertSame($key . ':1', $payload->deliveryId);
                    }
                }
                self::assertSame($expectedFrames, $frames, $step);
                self::assertSame($owesPage, $router->hasPageDeliveryFailure($key), $step);
                self::assertSame($expectedLeaves, $left, $step);
                self::assertSame($expectedLeaves, $amount->encodings, $step);
                $log = file_get_contents($logFile);
                self::assertIsString($log);
                self::assertSame($diagnostics, substr_count($log, 'Page response encoding failed'), $step);
                self::assertSame($diagnostics, substr_count($log, 'page=delivery, acceptKey=target, reason=Inf and NaN cannot be JSON encoded'));
                self::assertStringNotContainsString('private page data', $log);
                self::assertSame((int) $throwsAfterFirstResponse, substr_count($log, 'exception=after-response callback failed'), $step);
            }
        } finally {
            Logger::resetLogFile();
            unlink($logFile);
        }
    }

    /**
     * @param Closure(string, string): void $queueIndependent Queues a frame outside the page response
     * @param list<array{string, string}> $firstFailureFrames First addressed refusal and neighboring frames
     */
    private function assertStandalonePageEncodingDebt(
        SignalRouter $router,
        DeliveryFlowWorker $worker,
        WorkerDaemonClient $daemon,
        Socket $reader,
        Closure $queueIndependent,
        array $firstFailureFrames,
    ): void {
        $page = DeliveryFlowPage::PAGE;
        $key = 'target';
        $other = 'other';
        $router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO($other, $page));
        $router->bindPageAgent($other, $page, DeliveryFlowAgent::AGENT_TYPE, null);
        $source = new SignalSource(SignalSource::AGENT, DeliveryFlowAgent::AGENT_TYPE);
        $bad = new PageResponseSignalData($page, new PagePayload(data: ['amount' => INF, 'label' => 'private page data']));
        $good = new PageResponseSignalData($page, new PagePayload(data: ['amount' => 42]));
        $delta = static fn (): PagePayload => new PagePayload(data: ['portion' => 'delta']);
        $otherDelta = static fn (): PagePayload => new PagePayload(data: ['portion' => 'other']);
        $amount = new class implements JsonSerializable {
            public int $encodings = 0;

            public function jsonSerialize(): int
            {
                ++$this->encodings;
                return 42;
            }
        };
        $wholeResponse = new PageResponseSignalData($page, new PagePayload(data: ['amount' => $amount]));
        $logFile = tempnam(sys_get_temp_dir(), 'hilos-page-answer-encoding');
        self::assertIsString($logFile);
        Logger::setLogFile($logFile);
        try {
            $queueIndependent('independent_before', $key);
            $router->queueFullPageResponse($source, $key, $bad);
            $this->browser->publishPageData($page, $key, $delta, []);
            $this->browser->publishPageData($page, $other, $otherDelta, []);
            $queueIndependent('independent_after', $other);

            $signals = $this->drainWorkerSignals($worker, $daemon, $reader, count($firstFailureFrames));
            self::assertSame($firstFailureFrames, array_map(
                static fn (SignalDTO $signal): array => [$signal->signalName->getName(), $signal->data->targetAcceptKey], $signals,
            ));
            $refusal = $signals[1]->data->data;
            self::assertInstanceOf(PageSubscriptionErrorSignalData::class, $refusal);
            $error = PageErrorMessages::forStatus(HttpConstants::HTTP_INTERNAL_ERROR);
            self::assertSame($page, $refusal->page);
            self::assertSame(HttpConstants::HTTP_INTERNAL_ERROR, $refusal->httpCode);
            self::assertSame('internal_error', $refusal->errorCode);
            self::assertSame($error->title, $refusal->title);
            self::assertSame($error->message, $refusal->message);
            self::assertArrayNotHasKey(WebSocketPageSubscribeSignalDTO::DELIVERY_ID, $signals[1]->meta);
            self::assertSame(['portion' => 'other'], $signals[2]->data->data->payload->data);
            self::assertTrue($router->hasPageDeliveryFailure($key));

            $router->queueFullPageResponse($source, $key, $bad);
            $this->browser->publishPageData($page, $other, $otherDelta, []);
            [$independent] = $this->drainWorkerSignals($worker, $daemon, $reader, 1);
            self::assertSame($other, $independent->data->targetAcceptKey);
            self::assertSame(['portion' => 'other'], $independent->data->data->payload->data);
            self::assertTrue($router->hasPageDeliveryFailure($key));

            $router->queueFullPageResponse($source, $key, $wholeResponse);
            self::assertTrue($router->hasPageDeliveryFailure($key));
            [$whole] = $this->drainWorkerSignals($worker, $daemon, $reader, 1);
            self::assertSame($good->toArray(), $whole->data->data->toArray());
            self::assertSame(1, $amount->encodings);
            self::assertArrayNotHasKey(WebSocketPageSubscribeSignalDTO::DELIVERY_ID, $whole->meta);
            self::assertFalse($router->hasPageDeliveryFailure($key));

            $this->browser->publishPageData($page, $key, $delta, []);
            [$partial] = $this->drainWorkerSignals($worker, $daemon, $reader, 1);
            self::assertSame($key, $partial->data->targetAcceptKey);
            self::assertSame(['portion' => 'delta'], $partial->data->data->payload->data);

            $router->queueFullPageResponse($source, $key, $bad);
            $router->queueFullPageResponse($source, $key, $good);
            $router->unsubscribeFromPage($page, new WebSocketPageUnsubscribeSignalDTO($key));
            $router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO($key, $page));
            $router->bindPageAgent($key, $page, DeliveryFlowAgent::AGENT_TYPE, null);
            self::assertSame([], $this->drainWorkerSignals($worker, $daemon, $reader, 0));
            self::assertFalse($router->hasPageDeliveryFailure($key));

            $log = file_get_contents($logFile);
            self::assertIsString($log);
            self::assertSame(1, substr_count($log, 'Page response encoding failed'));
            self::assertSame(1, substr_count($log, 'page=delivery, acceptKey=target, reason=Inf and NaN cannot be JSON encoded'));
            self::assertStringNotContainsString('private page data', $log);

            $router->queueFullPageResponse($source, $key, $bad);
            [$nextRefusal] = $this->drainWorkerSignals($worker, $daemon, $reader, 1);
            self::assertSame($refusal->toArray(), $nextRefusal->data->data->toArray());
            self::assertTrue($router->hasPageDeliveryFailure($key));
            self::assertSame(2, substr_count(file_get_contents($logFile), 'Page response encoding failed'));
        } finally {
            Logger::resetLogFile();
            unlink($logFile);
        }
    }

    /** @return iterable<string, array{bool, bool}> Held window lifetime and kind of accepted table work */
    public static function renderedWindowContinuations(): iterable
    {
        yield 'delta and recount on the held window' => [false, false];
        yield 'delta and recount for a replaced window' => [true, false];
        yield 'catch-up on the held window' => [false, true];
        yield 'catch-up for a replaced window' => [true, true];
    }

    #[DataProvider('renderedWindowContinuations')]
    public function testWorkerDrainDeliversAcceptedTableWorkAcrossTableRendered(bool $replace, bool $owed): void
    {
        $masterRouter = Hilos::$sr;
        $worker = new DeliveryFlowWorker($this->pages);
        $router = Hilos::$sr;
        [$daemon, $reader] = $this->attachWorkerIpc($worker);
        $page = DeliveryFlowPage::PAGE;
        $tableKey = 'hilosLogKeys';
        $browser = new DeliveryRestoredWindowBrowser();
        Hilos::$browser = $browser;
        $table = new DeliveryRestoredWindowTable('target');
        Hilos::$table = new DeliveryRestoredWindowTables($table);
        Hilos::$table->configure();
        $field = 'label';
        $makeWindow = static fn (array $rendered = []) => new TableViewportSubscription($tableKey, rendered: $rendered);

        try {
            foreach (['target', 'neighbor'] as $key) {
                $router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO($key, $page));
                $router->bindPageAgent($key, $page, DeliveryFlowAgent::AGENT_TYPE, null);
                $router->setTableViewport($key, $makeWindow());
                self::assertSame(PageResendOutcome::Answered, $worker->resendPage($page, $key, []));
                $router->setTableFacets($key, $tableKey, ['class' => ['daemon', 'agent']]);
                if ($owed) {
                    $router->oweTableWindow($key, $tableKey);
                }
            }
            $this->drainWorkerSignals($worker, $daemon, $reader);
            $original = $router->getTableViewport('target', $tableKey);
            $row = ['id' => 'a', 'class' => 'daemon', 'label' => 'changed'];
            $changed = static fn () => [$row, ['id' => 'b', 'class' => 'agent', 'label' => 'match']];
            $table->duringQuery = $changed;
            $publish = static function (array $row) use ($browser, $page, $tableKey, $table): void {
                $mutation = new TableRowMutationDTO(TableMutationType::Update, 'a', $table->makeRow($row));
                foreach (['target', 'neighbor'] as $key) {
                    $browser->publishTableMutations($page, $key, $tableKey, static fn (): array => [$mutation]);
                }
            };
            $publish($row);
            $this->pages->dispatchTableRendered(new WebSocketTableRenderedSignalDTO('target', $page, $tableKey, [$field]),
                SignalSource::WEBSOCKET, $page);
            $window = $router->getTableViewport('target', $tableKey);
            self::assertNotSame($original, $window);
            self::assertSame([$field], $window->rendered);
            if ($replace) {
                $window = $makeWindow([$field]);
                $router->setTableViewport('target', $window);
            }

            self::assertSame([], $browser->flushToSignalRouter());
            $signals = $this->drainWorkerSignals($worker, $daemon, $reader);
            $targets = $replace ? ['neighbor'] : ['target', 'neighbor'];
            $rowsSignal = $owed ? SignalTypeConstants::TABLE_WINDOW : SignalTypeConstants::TABLE_VIEWPORT_DELTA;
            self::assertSame($targets, $this->workerSignalTargets($signals, $rowsSignal));
            self::assertSame($targets, $this->workerSignalTargets($signals, SignalTypeConstants::TABLE_FACET_COUNTS));
            self::assertSame($owed ? [] : $targets, $this->workerSignalTargets($signals, SignalTypeConstants::TABLE_VIEWPORT_COUNT));
            self::assertSame($replace ? 0 : 2, $window->totalCount());
            self::assertSame(5, $original->totalCount());
            self::assertSame($owed && $replace, $router->isTableWindowOwed('target', $tableKey));
            foreach ($signals as $signal) {
                if ($signal->data->data instanceof TableFacetCountsSignalData) {
                    self::assertSame(2, $signal->data->data->facets->filters['class'][TableConstants::FACET_KEY_ANY]->count);
                }
            }

            if ($replace) {
                // Serve the new window with its own snapshot before sending it a later change.
                self::assertSame(PageResendOutcome::Answered, $worker->resendPage($page, 'target', []));
                $this->drainWorkerSignals($worker, $daemon, $reader);
            }
            $publish($row);
            self::assertSame([], $browser->flushToSignalRouter());
            self::assertSame([], $this->workerSignalTargets(
                $this->drainWorkerSignals($worker, $daemon, $reader), SignalTypeConstants::TABLE_VIEWPORT_DELTA,
            ));
            $row['label'] = 'fresh';
            $table->duringQuery = static fn () => [$row, $changed()[1]];
            $publish($row);
            self::assertSame([], $browser->flushToSignalRouter());
            self::assertSame(['target', 'neighbor'], $this->workerSignalTargets(
                $this->drainWorkerSignals($worker, $daemon, $reader), SignalTypeConstants::TABLE_VIEWPORT_DELTA,
            ));
        } finally {
            $daemon->close();
            socket_close($reader);
            Hilos::$sr = $masterRouter;
        }
    }

    public function testWorkerDrainDropsAnEarlierFrameAfterTheRealGuardReplacesItsAddress(): void
    {
        $masterRouter = Hilos::$sr;
        $worker = new DeliveryFlowWorker($this->pages);
        $router = Hilos::$sr;
        $page = DeliveryFlowPage::PAGE;
        $this->browser->sendWholeOnFact = true;
        $this->browser->bindPageResender($worker);
        [$daemon, $reader] = $this->attachWorkerIpc($worker);

        try {
            foreach (['target', 'neighbor'] as $key) {
                $router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO($key, $page));
                $router->bindPageAgent($key, $page, DeliveryFlowAgent::AGENT_TYPE, null);
            }
            foreach ([['neighbor', 'first'], ['target', 'old'], ['neighbor', 'last']] as [$key, $portion]) {
                $this->browser->publishPageData($page, $key, static fn () => new PagePayload(data: ['portion' => $portion]), []);
            }
            $this->browser->duringAccess = static function (string $key) use ($router, $page): void {
                self::assertSame('target', $key);
                $router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO($key, $page));
                $router->bindPageAgent($key, $page, DeliveryFlowAgent::AGENT_TYPE, null);
            };

            $this->flushWholeFanOut();
            self::assertSame([['neighbor', 'first'], ['neighbor', 'last'], ['neighbor', null]],
                $this->drainWorkerPageReplies($worker, $daemon, $reader));

            $this->flushWholeFanOut();
            self::assertSame([['target', null], ['neighbor', null]], $this->drainWorkerPageReplies($worker, $daemon, $reader));
        } finally {
            $daemon->close();
            socket_close($reader);
            Hilos::$sr = $masterRouter;
        }
    }

    /** @return list<array{string, ?string}> Page replies in their actual worker IPC order */
    private function drainWorkerPageReplies(DeliveryFlowWorker $worker, WorkerDaemonClient $daemon, Socket $reader): array
    {
        $replies = [];
        foreach ($this->drainWorkerSignals($worker, $daemon, $reader) as $signal) {
            if ($signal->data instanceof WebSocketSignalData && $signal->data->data instanceof PageResponseSignalData) {
                $replies[] = [$signal->data->targetAcceptKey, $signal->data->data->payload->data['portion'] ?? null];
            }
        }

        return $replies;
    }

    /** @return array{WorkerDaemonClient, Socket} Worker IPC writer and its peer */
    private function attachWorkerIpc(DeliveryFlowWorker $worker): array
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        self::assertTrue(socket_set_nonblock($pair[0]));
        self::assertTrue(socket_set_nonblock($pair[1]));
        $daemon = new WorkerDaemonClient();
        new ReflectionProperty(AbstractSocket::class, 'socket')->setValue($daemon, $pair[0]);
        new ReflectionProperty(WorkerDaemonClient::class, 'state')->setValue($daemon, DaemonConnectionState::CONNECTED);
        new ReflectionProperty(WorkerManager::class, 'daemonClient')->setValue($worker, $daemon);

        return [$daemon, $pair[1]];
    }

    /** @return list<SignalDTO> Addressed browser frames read back from the worker's actual IPC */
    private function drainWorkerSignals(DeliveryFlowWorker $worker, WorkerDaemonClient $daemon, Socket $reader, ?int $expectedLines = null): array
    {
        $signals = [];
        foreach ($this->drainWorkerFrames($worker, $daemon, $reader, $expectedLines) as $frame) {
            if ($frame instanceof WorkerAgentMessageDTO && $frame->signal->data instanceof WebSocketSignalData) {
                $signals[] = $frame->signal;
            }
        }

        return $signals;
    }

    /** @return list<WorkerDTO> Every frame read back from the worker's actual IPC, in the order it left */
    private function drainWorkerFrames(DeliveryFlowWorker $worker, WorkerDaemonClient $daemon, Socket $reader, ?int $expectedLines = null): array
    {
        new ReflectionMethod(WorkerManager::class, 'dispatchQueuedSignalsToDaemon')->invoke($worker);
        $daemon->write();
        self::assertFalse($daemon->hasPendingWrite());
        $bytes = $this->readBytes($reader);
        $lines = $bytes === '' ? [] : explode("\n", $bytes);
        if ($lines !== []) {
            self::assertSame('', array_pop($lines));
        }
        if ($expectedLines !== null) {
            self::assertCount($expectedLines, $lines);
        }
        $frames = [];
        foreach ($lines as $line) {
            self::assertNotSame(WorkerAgentMessageDTO::JSON_ENCODING_FAILURE, $line);
            $frames[] = WorkerDTO::factoryWorkerDTO($line);
        }

        return $frames;
    }

    /**
     * @param list<SignalDTO> $signals Addressed frames in IPC order
     * @return list<string> Connections that received the named frame in that order
     */
    private function workerSignalTargets(array $signals, string $name): array
    {
        $targets = [];
        foreach ($signals as $signal) {
            if ($signal->signalName->getName() === $name) {
                $targets[] = $signal->data->targetAcceptKey;
            }
        }

        return $targets;
    }

    private function flushWholeFanOut(): void
    {
        $this->browser->record(SourceChange::dbUpdated('fixture', 'observed', ['name' => 'updated']));
        $this->browser->flushToSignalRouter();
    }

    /** @param array<string, string> $expected Addressed whole delivery outcomes */
    private function assertWholeFanOutFrames(array $expected, string $targetId = 'target:1'): void
    {
        $actual = [];
        foreach ($this->takeSignals() as $signal) {
            $type = $signal->signalName->getName();
            if ($type === SignalTypeConstants::PAGE_RESPONSE || $type === SignalConstants::SUBSCRIPTION_PAGE_ERROR) {
                $key = $signal->data->targetAcceptKey;
                self::assertArrayNotHasKey($key, $actual);
                self::assertSame($key === 'target' ? $targetId : $key . ':1', $signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID]);
                $actual[$key] = $type;
            }
        }
        self::assertSame($expected, $actual);
    }

    /** @return iterable<string, array{bool, bool}> Old answer shape and its transport boundary */
    public static function acceptedPageReplyLifetimes(): iterable
    {
        yield 'whole in active packing' => [false, true];
        yield 'refusal in active packing' => [true, true];
        yield 'whole behind cadence' => [false, false];
        yield 'refusal behind cadence' => [true, false];
    }

    #[DataProvider('acceptedPageReplyLifetimes')]
    public function testAcceptedPageReplyStillNeedsItsOriginalSubscriptionAtTheSocket(bool $refusal, bool $packing): void
    {
        [$client, $socket] = $this->connect();
        $initial = $this->subscribe($client, params: ['key' => 'same']);
        $this->deliver(new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::DELIVERY_COMPLETE),
            new WebSocketSignalData(new DeliveryCompleteSignalData('delivery', $initial->data->deliveryId), targetAcceptKey: $client->acceptKey),
        ), $client);
        $client->now++;
        $client->sendFrame('{"type":"first","data":{}}');
        $client->write();
        self::assertSame(['first'], array_column($this->read($socket), 'type'));
        $client->now += $packing ? 1000 : 999;

        $this->deliver($this->addressedPageReply($initial->data, $refusal, 'old'), $client);
        $queue = new ReflectionProperty(WebSocketClient::class, 'deliveryQueue')->getValue($client);
        self::assertTrue($queue->hasFrames(), 'The old reply is already accepted by the socket queue.');
        $neighbors = $packing ? 65 : 1;
        for ($index = 0; $index < $neighbors; $index++) {
            $client->sendFrame(json_encode(['type' => 'neighbor', 'data' => [$index]], JSON_THROW_ON_ERROR));
        }
        if ($packing) {
            $client->write();
            self::assertTrue($queue->hasPendingPacking(), 'The old reply has entered the open packed run.');
        } else {
            self::assertGreaterThan($client->now, $queue->nextWorkAt($client->now));
        }
        self::assertSame([], $this->read($socket));

        $client->acceptJson('{"type":"page_unsubscribe","page":"delivery"}');
        $this->master->drain();
        $replacement = $this->subscribe($client, params: ['key' => 'same']);
        self::assertNotSame($initial->data->deliveryId, $replacement->data->deliveryId);
        $this->deliver($this->addressedPageReply($replacement->data, false, 'fresh'), $client);
        $client->completeDelivery('delivery', $replacement->data->deliveryId);
        for ($pass = 0; $pass < 4; $pass++) {
            $client->write();
        }
        $logical = [];
        foreach ($this->read($socket) as $frame) {
            array_push($logical, ...($frame['type'] === SignalTypeConstants::SIGNAL_BATCH ? $frame['data']['frames'] : [$frame]));
        }
        self::assertSame([...array_fill(0, $neighbors, 'neighbor'), SignalTypeConstants::PAGE_RESPONSE], array_column($logical, 'type'));
        self::assertSame('fresh', $logical[$neighbors]['data']['payload']['data']['marker']);
    }

    public function testAnAcceptedFrameSurvivesARefusedSocketArm(): void
    {
        [$client, $socket] = $this->connect();
        $loop = new EventLoop();
        $client->attachEventLoop($loop, static function () use ($client): void {
            $client->onTick();
            $client->write();
        });
        $loop->tick();
        $timerProperty = new ReflectionProperty(WebSocketClient::class, 'socketWorkTimer');
        $deadlineProperty = new ReflectionProperty(WebSocketClient::class, 'remotePageHandoffAt');
        $timer = $timerProperty->getValue($client);
        $refusingTimer = $loop->createTimer(static function (): void {});
        $refusingTimer->close();
        $timerProperty->setValue($client, $refusingTimer);
        $deadlineProperty->setValue($client, $client->now + 5_000);
        try {
            $client->sendFrame('{"type":"toast","data":1}');
        } finally {
            $timerProperty->setValue($client, $timer);
            $deadlineProperty->setValue($client, null);
        }

        $loop->tick();
        self::assertSame([['type' => 'toast', 'data' => 1]], $this->read($socket));
        $loop->tick();
        self::assertSame([], $this->read($socket));
    }

    #[TestWith(['before enqueue'])]
    #[TestWith(['after enqueue'])]
    #[TestWith(['after completion'])]
    #[TestWith(['cap'])]
    public function testTrackedRefusalSettlesItsOriginalSocketAfterAdmission(string $fault): void
    {
        [$client, $socket] = $this->connect();
        $signal = $this->subscribe($client);
        $token = $signal->data->deliveryId;
        $pages = SignalDispatcherFixture::owner($this->master)->pendingPageIndex();
        $mesh = $this->createStub(AgentSignalMesh::class);
        $mesh->method('sendSignalToNode')->willReturnCallback(static function () use ($pages, &$boundary, &$candidates): bool {
            $boundary = $pages->holdNodeRecovery('remote');
            $candidates = $pages->recoveryCandidates(nodeId: 'remote');
            return false;
        });
        $dispatch = SignalDispatcherFixture::direct($signal);
        $outcome = $this->master->deliverSignalAgent(
            $dispatch, $this->worker, $mesh, new RemoteAgentDestination('remote', 'owner', null), $signal,
        );
        self::assertSame(AgentDeliveryOutcome::RemoteUnreachable, $outcome);
        $this->master->answerSignalAgentOutcome($dispatch, $signal, $outcome, 'owner', false);
        $this->master->drain();
        self::assertTrue($client->isDeliveryPending('delivery', $token));

        $loop = new EventLoop();
        $client->attachEventLoop($loop, static function () use ($client): void {
            $client->onTick();
            $client->write();
        });
        $loop->tick();
        if ($fault === 'cap') {
            new ReflectionProperty(AbstractClient::class, 'maxWriteBufferBytes')->setValue($client, 1);
        }
        $client->refusalFault = $fault;
        $client->refusalLoop = $loop;
        $pages->releaseNodeRecovery('remote', $boundary);
        $this->visitFrozenPageCandidates($candidates);
        self::assertNull($pages->get($client->acceptKey, $token));
        if ($fault === 'cap') {
            self::assertTrue($client->shouldClose());
            $loop->tick();
            self::assertSame([], $this->read($socket));
            return;
        }
        self::assertFalse($client->isDeliveryPending('delivery', $token));
        $loop->tick();
        self::assertSame([SignalConstants::SUBSCRIPTION_PAGE_ERROR], array_column($this->read($socket), 'type'));
        $loop->tick();
        self::assertSame([], $this->read($socket));
    }

    /** @return iterable<string, array{bool, bool, bool}> Response kind, partial predecessor, and partially written answer */
    public static function packedPageReplyLifetimes(): iterable
    {
        yield 'whole with WRITE held' => [false, false, false];
        yield 'refusal behind a partial predecessor' => [true, true, false];
        yield 'a started page frame must finish' => [false, false, true];
    }

    #[DataProvider('packedPageReplyLifetimes')]
    public function testPackedPageReplyRechecksBeforeTransportWrite(bool $refusal, bool $partial, bool $started): void
    {
        [$client, $socket] = $this->connect();
        $request = $this->subscribe($client, params: ['key' => 'same']);
        $client->completeDelivery('delivery', $request->data->deliveryId);
        $bytes = '';
        $largeText = str_repeat('x', 128 * 1024);
        $clientSocket = $client->getSocket();
        if ($partial || $started) {
            self::assertTrue(socket_set_option($clientSocket, SOL_SOCKET, SO_SNDBUF, 4096));
        }
        if ($partial) {
            $client->sendFrame(json_encode([
                'type' => SignalTypeConstants::SIGNAL_BATCH,
                'data' => ['frames' => [['type' => 'predecessor', 'data' => $largeText]]],
            ], JSON_THROW_ON_ERROR));
        }

        $client->sendFrame('{"type":"before","data":1}');
        $this->deliver($this->addressedPageReply($request->data, $refusal, $started ? $largeText : 'stale'), $client);
        $client->sendFrame('{"type":"after","data":2}');
        (new ReflectionMethod(WebSocketClient::class, 'drainDelivery'))->invoke($client);
        $queue = (new ReflectionProperty(WebSocketClient::class, 'deliveryQueue'))->getValue($client);
        self::assertFalse($queue->hasFrames(), 'The old page frame and its neighbors left the delivery queue.');
        if ($partial || $started) {
            $client->write();
            $bytes = $this->readBytes($socket);
            self::assertGreaterThan(0, strlen($bytes));
            self::assertLessThan(strlen($largeText), strlen($bytes));
        } else {
            self::assertSame([], $this->read($socket));
        }

        $fresh = $this->subscribe($client, params: ['key' => 'same']);
        $this->deliver($this->addressedPageReply($fresh->data, false, 'fresh'), $client);
        $client->completeDelivery('delivery', $fresh->data->deliveryId);
        $client->now += 5000;
        for ($pass = 0; $client->hasPendingWrite() && $pass < 64; $pass++) {
            $client->write();
            $bytes .= $this->readBytes($socket);
        }

        $logical = [];
        foreach ($this->decodeFrames($bytes) as $frame) {
            array_push($logical, ...($frame['type'] === SignalTypeConstants::SIGNAL_BATCH ? $frame['data']['frames'] : [$frame]));
        }
        self::assertSame([
            ...($partial ? ['predecessor'] : []),
            'before',
            ...($started ? [SignalTypeConstants::PAGE_RESPONSE] : []),
            'after',
            SignalTypeConstants::PAGE_RESPONSE,
        ], array_column($logical, 'type'));
        self::assertSame('fresh', $logical[array_key_last($logical)]['data']['payload']['data']['marker']);
        if ($started) {
            self::assertSame($largeText, $logical[1]['data']['payload']['data']['marker']);
        }
    }

    /** @return iterable<string, array{bool, bool}> Response kind and whether expiry reaches the socket after RT apply */
    public static function packedIdentityResponses(): iterable
    {
        yield 'whole' => [false, false];
        yield 'packed terminal refusal' => [true, false];
        yield 'late terminal report' => [true, true];
    }

    #[DataProvider('packedIdentityResponses')]
    public function testPackedPageBytesRequireTheCurrentGuestSessionBeforeReassess(bool $refusal, bool $late): void
    {
        $previousRt = Hilos::$rt;
        [$client, $socket] = $this->connect();
        $acceptKey = $client->acceptKey;
        $page = PerInstancePublicIdentityPage::PAGE;
        $masterRouter = Hilos::$sr;
        try {
            Hilos::$browser = new PerInstanceRosterIdentityBrowser();
            Hilos::$rt = $this->sessionHandoffRuntime($acceptKey, 101);
            $request = $this->subscribe($client, $page);
            $client->sendFrame('{"type":"before","data":1}');
            if ($refusal) {
                $guest = new DeliveryFlowGuestAgent();
                $worker = new PerInstanceIdentityTestWorker(3, $guest);
                Hilos::$sr = $masterRouter;
                $worker->deliver(new DaemonAgentMessageDTO($guest->getId(), $request));
                self::assertSame(PageHandoffIdentity::PROBE, $worker->router->getNextQueuedSignal()?->meta[PageHandoffIdentity::META_PROOF]);
                $worker->passAt(microtime(true) + AgentConstants::START_DEADLINE_SECONDS);
                $report = $worker->router->getNextQueuedSignal();
                self::assertInstanceOf(SignalDTO::class, $report);
                if (!$late) {
                    $this->queueServingWorkerReply($this->master, $report);
                }
            } else {
                $this->deliver($this->addressedPageReply($request->data, false, 'old'), $client);
                $client->completeDelivery($page, $request->data->deliveryId);
            }
            $client->sendFrame('{"type":"after","data":2}');
            (new ReflectionMethod(WebSocketClient::class, 'drainDelivery'))->invoke($client);
            self::assertTrue($client->hasPendingWrite());
            self::assertSame([], $this->read($socket));

            $this->applyHandoffFact($this->master, SignalTypeConstants::RT_SYNC_UPDATED, new RtSyncUpdatedSignalData(
                DeliveryFlowSessionRuntime::connections, $acceptKey, [StateHilosSessionConnection::sessionId => 102],
            ));
            self::assertSame(102, PageHandoffIdentity::current($acceptKey)?->sessionId);
            self::assertTrue($client->isCurrentPageSubscription($page, $request->data->deliveryId));
            if ($late) {
                $reply = new ReflectionMethod(DaemonManager::class, 'replyToPageHandoffProbe')
                    ->invoke($this->master, SignalDispatcherFixture::direct($report), $acceptKey, $report);
                foreach ($reply as $_) {
                }
                self::assertFalse($client->isDeliveryPending($page, $request->data->deliveryId));
                self::assertTrue($client->isCurrentPageSubscription($page, $request->data->deliveryId));
            }
            $client->write();
            [$neighbors] = $this->read($socket);
            self::assertSame(['before', 'after'], array_column($neighbors['data']['frames'], 'type'));

            $this->master->drain();
            $fresh = array_pop($this->worker->requests)?->signal;
            self::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $fresh?->data);
            self::assertNotSame($request->data->deliveryId, $fresh->data->deliveryId);
            $this->deliver($this->addressedPageReply($fresh->data, false, 'fresh'), $client);
            $client->completeDelivery($page, $fresh->data->deliveryId);
            $client->now += 5_000;
            $client->write();
            self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($this->read($socket), 'type'));
        } finally {
            Hilos::$rt = $previousRt;
        }
    }

    /** @return iterable<string, array{bool}> Whether the retained native prefix includes the scoped frame */
    public static function tlsPagePrefixLifetimes(): iterable
    {
        yield 'TLS has started the scoped frame' => [false];
        yield 'TLS has only started the predecessor' => [true];
    }

    #[DataProvider('tlsPagePrefixLifetimes')]
    public function testNativeTlsRetainsItsStartedPrefixAndRechecksTheUnstartedFrame(bool $predecessor): void
    {
        $fixture = new MutualTlsFixture();
        $authority = $fixture->issueAuthority('Delivery test CA');
        $exchange = new TlsTestExchange(
            $fixture, $fixture->issueNode('gateway', $authority), $fixture->issueNode('browser', $authority), null,
            $fixture->trustFile($authority),
        );
        try {
            $transport = $exchange->transports['accepting'];
            $client = new DeliveryFlowClient($exchange->sockets['accepting'], $transport);
            $this->server->attach($client);
            $exchange->bindClient('accepting', $client);
            $exchange->handshake();

            $request = $this->subscribe($client, params: ['key' => 'same']);
            $client->completeDelivery('delivery', $request->data->deliveryId);
            $large = str_repeat('x', 128 * 1024);
            if ($predecessor) {
                $client->sendFrame(json_encode([
                    'type' => SignalTypeConstants::SIGNAL_BATCH,
                    'data' => ['frames' => [['type' => 'predecessor', 'data' => $large]]],
                ], JSON_THROW_ON_ERROR));
            }
            $this->deliver($this->addressedPageReply($request->data, false, $predecessor ? 'stale' : $large), $client);
            $client->write();
            self::assertGreaterThan(0, $transport->pendingWriteBytes());
            self::assertSame('', $exchange->received['dialing']);

            $fresh = $this->subscribe($client, params: ['key' => 'same']);
            $this->deliver($this->addressedPageReply($fresh->data, false, 'fresh'), $client);
            $client->completeDelivery('delivery', $fresh->data->deliveryId);
            $client->now += 5000;
            $exchange->runUntil(static fn (): bool => $exchange->failures !== []
                || (!$client->hasPendingWrite() && str_contains($exchange->received['dialing'], '"fresh"')));
            self::assertSame([], $exchange->failures);
            $frames = $this->decodeFrames($exchange->received['dialing']);
            self::assertSame([
                $predecessor ? SignalTypeConstants::SIGNAL_BATCH : SignalTypeConstants::PAGE_RESPONSE,
                SignalTypeConstants::PAGE_RESPONSE,
            ], array_column($frames, 'type'));
            self::assertSame($large, $predecessor
                ? $frames[0]['data']['frames'][0]['data'] : $frames[0]['data']['payload']['data']['marker']);
            self::assertSame('fresh', $frames[1]['data']['payload']['data']['marker']);
        } finally {
            $exchange->close();
            $fixture->close();
        }
    }

    /**
     * @param WebSocketPageSubscribeSignalDTO|WebSocketPageUpdateSubscriptionSignalDTO $request Ordinary request answered by the worker
     * @param bool $refusal Whether the worker returned a subscription error
     * @param string $marker Distinct page data or refusal code for this reply
     * @return SignalDTO Addressed reply carrying the original delivery token
     */
    private function addressedPageReply(
        WebSocketPageSubscribeSignalDTO|WebSocketPageUpdateSubscriptionSignalDTO $request, bool $refusal, string $marker,
    ): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType(SignalTypeConstants::WS_USER),
            new SignalName($refusal ? SignalConstants::SUBSCRIPTION_PAGE_ERROR : SignalTypeConstants::PAGE_RESPONSE),
            new WebSocketSignalData(
                $refusal ? PageSubscriptionErrorSignalData::forStatus($request->page, 500, $marker)
                    : new PageResponseSignalData($request->page, new PagePayload(data: ['marker' => $marker])),
                targetAcceptKey: $request->acceptKey,
            ),
            [WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $request->deliveryId, WebSocketPageSubscribeSignalDTO::PAGE => $request->page],
        );
    }

    /** @return iterable<string, array{bool}> Whether the serving worker still holds an ordinary page */
    public static function firstTrackableSubscriptions(): iterable
    {
        yield 'cold entry or reconnect' => [false];
        yield 'navigation from an ordinary page on the same worker' => [true];
    }

    #[DataProvider('firstTrackableSubscriptions')]
    public function testInitialSubscribeWaitsForTheMatchingGuestSessionOnAReadyWorker(bool $fromOrdinaryPage): void
    {
        $previousRt = Hilos::$rt;
        [$client, $socket] = $this->connect();
        $acceptKey = $client->acceptKey;
        $page = PerInstancePublicIdentityPage::PAGE;
        $masterRouter = Hilos::$sr;
        try {
            Hilos::$browser = new PerInstanceRosterIdentityBrowser();
            $masterRt = $this->sessionHandoffRuntime($acceptKey, 102);
            $workerRt = $this->sessionHandoffRuntime($acceptKey, 101);
            Hilos::$rt = $masterRt;
            $guest = new DeliveryFlowGuestAgent();
            $worker = new PerInstanceIdentityTestWorker(3, $guest);
            Hilos::$sr = $masterRouter;
            if ($fromOrdinaryPage) {
                $ordinary = new DeliveryFlowAgent();
                $worker->addFixtureAgent($ordinary);
                $worker->pageRouterFor = fn (AgentInterface $agent): ?PageSignalRouter => $agent === $ordinary ? $this->pages : null;
                $oldRequest = $this->subscribe($client, DeliveryFlowPage::PAGE);
                $worker->deliver(new DaemonAgentMessageDTO($ordinary->getId(), $oldRequest));
                while (($signal = $worker->router->getNextQueuedSignal()) !== null) {
                    $this->queueServingWorkerReply($this->master, $signal);
                }
                $client->write();
                self::assertNotEmpty($this->read($socket));
                $masterRouter->bindPageAgent($acceptKey, DeliveryFlowPage::PAGE, $ordinary->getType(), $ordinary->getIndex());
                $agents = (new ReflectionProperty(DaemonManager::class, 'agentManagerDaemon'))->getValue($this->master);
                $agents->stopped[$ordinary->getId()] = true;
                $this->worker->awaiting = true;
            }
            $oldMirror = $worker->router->pageSubscription($acceptKey);
            $request = $this->subscribe($client, $page);
            if ($fromOrdinaryPage) {
                self::assertSame(DeliveryFlowPage::PAGE, $oldMirror?->page);
                self::assertCount(1, $this->heldAgentFrames());
            }
            self::assertSame(SignalTypeConstants::PAGE_SUBSCRIBE, $request->signalType->getType());
            self::assertSame(102, PageHandoffIdentity::fromMeta($request->meta)?->sessionId);

            $pageSubscriptionProof = str_repeat('a', 64);
            $action = json_encode([
                'type' => SignalTypeConstants::ACTION,
                'action' => DeliveryFlowClient::PROOF_ACTION,
                'pageSubscriptionProof' => $pageSubscriptionProof,
                'requestId' => 'proof-action',
            ], JSON_THROW_ON_ERROR);
            $client->acceptJson($action);
            $pendingAction = $masterRouter->getNextQueuedSignal()?->data;
            self::assertInstanceOf(WebSocketActionSignalDTO::class, $pendingAction);
            self::assertSame($pageSubscriptionProof, $pendingAction->pageSubscriptionProof);
            self::assertNull($pendingAction->pageSubscriptionDeliveryId);

            Hilos::$rt = $workerRt;
            SourceInterestRegistry::markReady(SourceChange::KIND_RT, DeliveryFlowSessionRuntime::connections);
            self::assertTrue(SourceInterestRegistry::isReady(SourceChange::KIND_RT, DeliveryFlowSessionRuntime::connections));
            $worker->deliver(new DaemonAgentMessageDTO($guest->getId(), $request));
            self::assertSame([], $guest->subscribedSessions);
            self::assertSame($oldMirror, $worker->router->pageSubscription($acceptKey));
            self::assertNull($worker->router->getNextQueuedSignal());

            $worker->applyConnectionUpdate(new RtSyncUpdatedSignalData(
                DeliveryFlowSessionRuntime::connections, $acceptKey, [StateHilosSessionConnection::sessionId => 102],
            ));
            $probe = $worker->router->getNextQueuedSignal();
            self::assertSame(PageHandoffIdentity::PROBE, $probe?->meta[PageHandoffIdentity::META_PROOF]);
            Hilos::$rt = $masterRt;
            $this->queueServingWorkerReply($this->master, $probe);
            $proof = array_pop($this->worker->requests);
            self::assertSame(PageHandoffIdentity::GRANTED, $proof?->signal->meta[PageHandoffIdentity::META_PROOF]);
            if ($fromOrdinaryPage) {
                unset($agents->stopped[$ordinary->getId()]);
                $this->worker->awaiting = false;
                $this->master->onAgentStarted($ordinary->getId());
                $this->master->drain();
                $release = array_pop($this->worker->requests);
                self::assertSame(SignalTypeConstants::PAGE_UNSUBSCRIBE, $release?->signal->signalType->getType());
                self::assertSame(DeliveryFlowPage::PAGE, $release->signal->signalName->getName());
                self::assertSame([], $release->signal->meta);

                Hilos::$rt = $workerRt;
                $worker->deliver($release);
                self::assertSame(1, $ordinary->pageReleases);
                self::assertNull($worker->router->pageSubscription($acceptKey));
                $worker->deliver($release);
                self::assertSame(1, $ordinary->pageReleases);
                self::assertSame([DeliveryFlowSessionRuntime::connections], SourceInterestRegistry::collectionsOfConsumer(
                    SourceConsumer::pageHandoff($request->data->deliveryId), SourceChange::KIND_RT,
                ));
            }
            Hilos::$rt = $workerRt;
            $worker->deliver($proof);
            $worker->deliver($proof);
            self::assertSame([102], $guest->subscribedSessions);
            self::assertSame(SignalTypeConstants::RT_STALENESS, $worker->router->getNextQueuedSignal()?->signalName->getName());
            $answer = $worker->router->getNextQueuedSignal();
            $complete = $worker->router->getNextQueuedSignal();
            self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $answer?->signalName->getName());
            self::assertSame(SignalConstants::DELIVERY_COMPLETE, $complete?->signalName->getName());
            self::assertNull($worker->router->getNextQueuedSignal());

            Hilos::$rt = $masterRt;
            self::assertInstanceOf(PageResponseSignalData::class, $answer->data->data);
            $this->queueServingWorkerReply($this->master, new SignalDTO(
                $answer->signalSource,
                $answer->signalType,
                $answer->signalName,
                new WebSocketSignalData(
                    new PageResponseSignalData($page, $answer->data->data->payload, $pageSubscriptionProof),
                    targetAcceptKey: $acceptKey,
                ),
                $answer->meta,
            ));
            $this->queueServingWorkerReply($this->master, $complete);
            $client->write();
            $frames = $this->read($socket);
            self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($frames, 'type'));
            self::assertSame(102, $frames[0]['data']['payload']['data'][StateHilosSessionConnection::sessionId]);
            self::assertSame($pageSubscriptionProof, $frames[0]['data']['pageSubscriptionProof']);

            $client->acceptJson($action);
            $queuedAction = $masterRouter->getNextQueuedSignal();
            self::assertNotNull($queuedAction);
            $restored = DaemonAgentMessageDTO::fromJson(new DaemonAgentMessageDTO($guest->getId(), $queuedAction)->toJson())->signal->data;
            self::assertInstanceOf(WebSocketActionSignalDTO::class, $restored);
            self::assertSame('proof-action', $restored->requestId);
            self::assertSame($pageSubscriptionProof, $restored->pageSubscriptionProof);
            self::assertSame($request->data->deliveryId, $restored->pageSubscriptionDeliveryId);
        } finally {
            Hilos::$rt = $previousRt;
            Hilos::$sr = $masterRouter;
        }
    }

    #[TestWith([false], 'complete the first opening')]
    #[TestWith([true], 'leave while the worker waits for proof')]
    public function testFirstGuestSubscribeKeepsItsOpeningAcrossPlacementRecovery(bool $leave): void
    {
        $previousRt = Hilos::$rt;
        $previousCluster = Hilos::$cluster;
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $app->setValue(null, DeliveryFlowGuestRelayHilos::class);
        Hilos::$browser = new PerInstanceRosterIdentityBrowser();
        $acceptKey = ClusterAcceptKey::compose('socket', str_repeat($leave ? 'd' : 'c', ClusterAcceptKey::RANDOM_LENGTH));
        [$client, $socket] = $this->connect($acceptKey);
        $page = PerInstancePublicIdentityPage::PAGE;
        $guestType = DeliveryFlowGuestAgent::AGENT_TYPE;
        $socketRouter = Hilos::$sr;
        [$socketPeer, $socketToRelay, $outgoing] = $this->connectPeer('socket', 'relay', logicalSession: true);
        [$relayPeer, $relayToSocket, $returns] = $this->connectPeer('relay', 'socket', logicalSession: true);
        [, $relayToServing, $relayOutput] = $this->connectPeer('relay', 'serving', $relayPeer, logicalSession: true);
        [$servingPeer, $servingToRelay, $relayInput] = $this->connectPeer('serving', 'relay', logicalSession: true);
        [, $servingToSocket, $answers] = $this->connectPeer('serving', 'socket', $servingPeer, logicalSession: true);
        [, $socketToServing, $proofs] = $this->connectPeer('socket', 'serving', $socketPeer, logicalSession: true);
        try {
            $this->master->registerServer($socketPeer);
            $socketRt = $this->sessionHandoffRuntime($acceptKey, 102);
            $servingRt = $this->sessionHandoffRuntime($acceptKey, 101);
            $socketCluster = new ClusterContext();
            Hilos::$cluster = $socketCluster;
            $socketCluster->registerClientSignalSink($this->master);
            $socketCluster->registerLeadership(new SnapshotTestLeadership('socket', 1));
            $socketPlacement = new ClusterPlacement('socket', $this->createStub(PlacementMesh::class), $this->createStub(PlacementExecutor::class));
            $socketCluster->registerPlacement($socketPlacement);
            $socketCluster->registerWorkerPlacement($socketPlacement);
            $this->announceHandoffPlacement($socketPlacement, $guestType, 'relay', 1, index: null);

            $relay = new DeliveryFlowMaster();
            $relayRouter = Hilos::$sr;
            $relayWorker = new DeliveryFlowWorkerServer();
            $relay->registerServer($relayWorker);
            $relay->registerServer($relayPeer);
            $relayPlacement = $this->beginRelayRecovery($guestType);
            $relayCluster = Hilos::$cluster;
            $this->registerPagePeer($relayCluster, $relay, 'relay', $acceptKey);

            Hilos::$sr = $socketRouter;
            Hilos::$cluster = $socketCluster;
            Hilos::$rt = $socketRt;
            self::assertSame(102, PageHandoffIdentity::current($acceptKey)?->sessionId);
            $client->acceptJson(json_encode(['type' => SignalTypeConstants::PAGE_SUBSCRIBE, 'page' => $page], JSON_THROW_ON_ERROR));
            $this->master->drain();
            $opening = $socketRouter->pageSubscription($acceptKey);
            self::assertSame($guestType, $opening?->agentType);
            self::assertNull($opening->agentIndex);
            $deliveryId = $opening->deliveryId;
            self::assertNotNull($deliveryId);
            self::assertTrue($client->isDeliveryPending($page, $deliveryId));
            self::assertSame('relay', $this->pending()[$acceptKey][$deliveryId]->nodeId);
            $initialWire = PeerTestSession::drainWriter($socketToRelay, $outgoing);

            Hilos::$sr = $relayRouter;
            Hilos::$cluster = $relayCluster;
            $this->feedPeerWire($relayToSocket, $returns, $initialWire);
            $relay->drain();
            self::assertCount(1, $this->heldAgentFrames($relay));
            self::assertSame([], $relayWorker->requests);
            self::assertSame('', PeerTestSession::drainWriter($relayToServing, $relayOutput));

            $serving = new DeliveryFlowMaster();
            $servingRouter = Hilos::$sr;
            $servingWorker = new DeliveryFlowWorkerServer($serving->getAgentManagerDaemon());
            $serving->registerServer($servingWorker);
            $serving->registerServer($servingPeer);
            $guest = new DeliveryFlowGuestAgent();
            $worker = new PerInstanceIdentityTestWorker(2, $guest);
            $servingCluster = new ClusterContext();
            Hilos::$cluster = $servingCluster;
            $servingCluster->registerLeadership(new SnapshotTestLeadership('socket', 1));
            $order = new PlacementId('socket', 1, 2);
            $servingPlacement = $this->mountHandoffPlacement('serving', $guestType, null, $order);
            $servingCluster->registerWorkerPlacement($servingPlacement);
            $this->announceHandoffPlacement($servingPlacement, $guestType, 'serving', 2, index: null);
            $this->registerPagePeer($servingCluster, $serving, 'serving', $acceptKey);

            Hilos::$sr = $relayRouter;
            Hilos::$cluster = $relayCluster;
            $this->announceHandoffPlacement($relayPlacement, $guestType, 'serving', 2, index: null);
            $relay->drain();
            self::assertSame([], $this->heldAgentFrames($relay));
            self::assertSame([], $this->takePeerClientSignalLines($relayToSocket, $returns));
            $relayWire = PeerTestSession::drainWriter($relayToServing, $relayOutput);

            Hilos::$sr = $servingRouter;
            Hilos::$cluster = $servingCluster;
            Hilos::$rt = $servingRt;
            $this->feedPeerWire($servingToRelay, $relayInput, $relayWire);
            $serving->drain();
            self::assertCount(1, $servingWorker->requests, 'The replacement must receive the original guest subscribe for proof');
            $firstSubscribe = array_pop($servingWorker->requests);
            self::assertSame(SignalTypeConstants::PAGE_SUBSCRIBE, $firstSubscribe->signal->signalType->getType());
            self::assertSame($deliveryId, $firstSubscribe->signal->data->deliveryId);
            self::assertNull(PageHandoffIdentity::fromMeta($firstSubscribe->signal->meta)?->userId);
            self::assertSame(102, PageHandoffIdentity::fromMeta($firstSubscribe->signal->meta)?->sessionId);
            self::assertSame('relay', $firstSubscribe->signal->meta[PageHandoffIdentity::META_RELAY_FROM]);
            self::assertTrue($order->equals(PageHandoffIdentity::relayOrder($firstSubscribe->signal->meta)));
            self::assertTrue($order->equals(PageHandoffIdentity::workerOrder($firstSubscribe->signal->meta)));
            SourceInterestRegistry::markReady(SourceChange::KIND_RT, DeliveryFlowSessionRuntime::connections);
            $worker->deliver($firstSubscribe);
            self::assertNull($worker->router->getNextQueuedSignal());
            $worker->applyConnectionUpdate(new RtSyncUpdatedSignalData(
                DeliveryFlowSessionRuntime::connections, $acceptKey, [StateHilosSessionConnection::sessionId => 102],
            ));
            $probe = $worker->router->getNextQueuedSignal();
            self::assertSame(PageHandoffIdentity::PROBE, $probe?->meta[PageHandoffIdentity::META_PROOF]);
            self::assertSame([], $guest->subscribedSessions);
            $this->queueServingWorkerReply($serving, $probe);
            $probeWire = PeerTestSession::drainWriter($servingToSocket, $answers);

            Hilos::$cluster = $socketCluster;
            Hilos::$sr = $socketRouter;
            Hilos::$rt = $socketRt;
            $this->announceHandoffPlacement($socketPlacement, $guestType, 'serving', 2, index: null);
            if ($leave) {
                $client->acceptJson(json_encode(['type' => SignalTypeConstants::PAGE_UNSUBSCRIBE, 'page' => $page], JSON_THROW_ON_ERROR));
                $this->master->drain();
                self::assertNull($socketRouter->pageSubscription($acceptKey));
                self::assertFalse($client->isDeliveryPending($page, $deliveryId));
            }
            $this->feedPeerWire($socketToServing, $proofs, $probeWire);
            $this->master->drain();
            $proofWire = PeerTestSession::drainWriter($socketToServing, $proofs);
            if (!$leave) {
                self::assertSame('serving', $this->pending()[$acceptKey][$deliveryId]->nodeId);
            }
            $client->write();
            self::assertSame([], $this->read($socket));

            Hilos::$cluster = $servingCluster;
            Hilos::$sr = $servingRouter;
            Hilos::$rt = $servingRt;
            $this->feedPeerWire($servingToSocket, $answers, $proofWire);
            $serving->drain();
            self::assertCount(1, $servingWorker->requests);
            $proof = array_pop($servingWorker->requests);
            self::assertSame($leave ? PageHandoffIdentity::REFUSED : PageHandoffIdentity::GRANTED,
                $proof->signal->meta[PageHandoffIdentity::META_PROOF]);
            $worker->deliver($proof);
            $handoffConsumer = SourceConsumer::pageHandoff($deliveryId);
            if ($leave) {
                self::assertSame([], $guest->subscribedSessions);
                self::assertNull($worker->router->pageSubscription($acceptKey));
                self::assertNull($worker->router->getNextQueuedSignal());
                self::assertSame([], $this->pending($serving));
                $worker->passAt(microtime(true) + AgentConstants::START_DEADLINE_SECONDS);
                $expiry = $worker->router->getNextQueuedSignal();
                self::assertSame($deliveryId, $expiry?->meta[PageHandoffIdentity::META_TERMINAL_REFUSAL]);
                $this->queueServingWorkerReply($serving, $expiry);
            } else {
                self::assertSame([102], $guest->subscribedSessions);
                self::assertSame(SignalTypeConstants::RT_STALENESS, $worker->router->getNextQueuedSignal()?->signalName->getName());
                $answer = $worker->router->getNextQueuedSignal();
                self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $answer?->signalName->getName());
                $this->queueServingWorkerReply($serving, $answer);
                $completion = $worker->router->getNextQueuedSignal();
                self::assertSame(SignalConstants::DELIVERY_COMPLETE, $completion?->signalName->getName());
                $this->queueServingWorkerReply($serving, $completion);
            }
            self::assertSame([], SourceInterestRegistry::collectionsOfConsumer($handoffConsumer, SourceChange::KIND_RT));
            self::assertNull($worker->router->getNextQueuedSignal());
            self::assertSame([], $this->pending($serving));
            $terminalWire = PeerTestSession::drainWriter($servingToSocket, $answers);

            Hilos::$cluster = $socketCluster;
            Hilos::$sr = $socketRouter;
            Hilos::$rt = $socketRt;
            $this->feedPeerWire($socketToServing, $proofs, $terminalWire);
            $this->master->drain();
            $client->write();
            $frames = $this->read($socket);
            self::assertFalse($client->isDeliveryPending($page, $deliveryId));
            self::assertSame([], $this->pending());
            if ($leave) {
                self::assertSame([], $frames);
            } else {
                self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($frames, 'type'));
                self::assertSame($page, $frames[0]['data']['page']);
                self::assertSame([
                    'ownerType' => $guestType, 'ownerIndex' => null, StateHilosSessionConnection::sessionId => 102,
                ], $frames[0]['data']['payload']['data']);
            }
        } finally {
            foreach ([[$socketToRelay, $outgoing], [$relayToSocket, $returns], [$relayToServing, $relayOutput],
                [$servingToRelay, $relayInput], [$servingToSocket, $answers], [$socketToServing, $proofs]] as [$link, $reader]) {
                $link->close();
                socket_close($reader);
            }
            Hilos::$cluster = $previousCluster;
            Hilos::$sr = $socketRouter;
            Hilos::$rt = $previousRt;
            $app->setValue(null, $previousApp);
        }
    }

    private function sessionHandoffRuntime(string $acceptKey, ?int $sessionId): DeliveryFlowSessionRuntime
    {
        $runtime = new DeliveryFlowSessionRuntime();
        $runtime->configure();
        if ($sessionId !== null) {
            $runtime->connectionsSource()->add(SessionViewConnection::create($acceptKey, null, sessionId: $sessionId));
        }

        return $runtime;
    }

    /** @return iterable<string, array{string}> Ways a worker loses a pending handoff */
    public static function handoffWaitEndings(): iterable
    {
        yield 'late without a row' => ['timeout'];
        yield 'challenge with no reply' => ['challenge'];
        yield 'stream deletes the connection' => ['deleted'];
        yield 'exact leave' => ['leave'];
        yield 'connection closed' => ['close'];
    }

    #[DataProvider('handoffWaitEndings')]
    public function testHandoffWaitOrChallengeReleasesItsOwnReader(string $ending): void
    {
        $previousRt = Hilos::$rt;
        [$client, $socket] = $this->connect();
        $acceptKey = $client->acceptKey;
        $page = PerInstancePublicIdentityPage::PAGE;
        $masterRouter = Hilos::$sr;
        try {
            Hilos::$browser = new PerInstanceRosterIdentityBrowser();
            $masterRt = $this->sessionHandoffRuntime($acceptKey, 102);
            Hilos::$rt = $masterRt;
            $guest = new DeliveryFlowGuestAgent();
            $worker = new PerInstanceIdentityTestWorker(3, $guest);
            Hilos::$sr = $masterRouter;
            $request = $this->subscribe($client, $page);
            $consumer = SourceConsumer::pageHandoff($request->data->deliveryId);
            $workerRt = $this->sessionHandoffRuntime($acceptKey, match ($ending) {
                'challenge' => 102,
                'timeout' => null,
                default => 101,
            });
            Hilos::$rt = $workerRt;
            $worker->deliver(new DaemonAgentMessageDTO($guest->getId(), $request));
            self::assertSame([DeliveryFlowSessionRuntime::connections],
                SourceInterestRegistry::collectionsOfConsumer($consumer, SourceChange::KIND_RT));
            $expires = in_array($ending, ['timeout', 'challenge', 'deleted'], true);
            $grant = null;
            if ($ending === 'challenge') {
                $probe = $worker->router->getNextQueuedSignal();
                self::assertSame(PageHandoffIdentity::PROBE, $probe?->meta[PageHandoffIdentity::META_PROOF]);
                Hilos::$rt = $masterRt;
                $this->queueServingWorkerReply($this->master, $probe);
                $grant = array_pop($this->worker->requests);
                self::assertSame(PageHandoffIdentity::GRANTED, $grant->signal->meta[PageHandoffIdentity::META_PROOF]);
                Hilos::$rt = $workerRt;
            }
            if ($expires) {
                $client->sendFrame('{"type":"neighbor","data":1}');
                $client->write();
                self::assertSame([], $this->read($socket));
                self::assertTrue($client->isDeliveryPending($page, $request->data->deliveryId));
                self::assertArrayHasKey($request->data->deliveryId, $this->pending()[$acceptKey]);
            }
            match ($ending) {
                'deleted' => $worker->applyConnectionSync(new RtSyncDeletedSignalData(DeliveryFlowSessionRuntime::connections, $acceptKey)),
                'leave' => $worker->deliver(new DaemonAgentMessageDTO($guest->getId(), new SignalDTO(
                    new SignalSource(SignalSource::WEBSOCKET),
                    new SignalType(SignalTypeConstants::PAGE_UNSUBSCRIBE),
                    new SignalName($page),
                    new WebSocketPageUnsubscribeSignalDTO($acceptKey),
                    [WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $request->data->deliveryId],
                ))),
                'close' => $worker->deliver(new DaemonAgentMessageDTO($guest->getId(), new SignalDTO(
                    new SignalSource(SignalSource::WEBSOCKET),
                    new SignalType(SignalTypeConstants::CONNECTION_CLOSE),
                    new SignalName(SignalTypeConstants::CONNECTION_CLOSE),
                    new WebSocketCloseSignalDTO($acceptKey),
                ))),
                default => $worker->passAt(microtime(true) + AgentConstants::START_DEADLINE_SECONDS),
            };
            self::assertSame([], SourceInterestRegistry::collectionsOfConsumer($consumer, SourceChange::KIND_RT));
            self::assertNull($worker->router->pageSubscription($acceptKey));
            if ($expires) {
                $terminal = $worker->router->getNextQueuedSignal();
                if ($terminal !== null) {
                    Hilos::$rt = $masterRt;
                    $this->queueServingWorkerReply($this->master, $terminal);
                    $this->queueServingWorkerReply($this->master, $terminal);
                }
                self::assertFalse($client->isDeliveryPending($page, $request->data->deliveryId));
                self::assertArrayNotHasKey($request->data->deliveryId, $this->pending()[$acceptKey] ?? []);
                $this->master->onAgentStarted($guest->getId());
                $this->master->drain();
                self::assertSame([], $this->worker->requests);
                $client->now += 5000;
                $client->write();
                [$frame] = $this->read($socket);
                self::assertSame(['neighbor', SignalConstants::SUBSCRIPTION_PAGE_ERROR], array_column($frame['data']['frames'], 'type'));

                Hilos::$rt = $workerRt;
                if ($grant !== null) {
                    $worker->deliver($grant);
                } else {
                    // The worker dropped the copy with its last reader. Let a later stream fact arrive.
                    Hilos::$rt = $this->sessionHandoffRuntime($acceptKey, 101);
                    $worker->applyConnectionUpdate(new RtSyncUpdatedSignalData(
                        DeliveryFlowSessionRuntime::connections, $acceptKey, [StateHilosSessionConnection::sessionId => 102],
                    ));
                }
                $worker->passAt(microtime(true) + AgentConstants::START_DEADLINE_SECONDS);
            }
            self::assertNull($worker->router->getNextQueuedSignal());
            self::assertSame([], $guest->subscribedSessions);
            $client->write();
            self::assertSame([], $this->read($socket));
        } finally {
            Hilos::$rt = $previousRt;
            Hilos::$sr = $masterRouter;
        }
    }

    /** @return iterable<string, array{string}> Terminal boundaries on the remote worker */
    public static function remoteHandoffEndings(): iterable
    {
        yield 'RT never catches up' => ['rt'];
        yield 'grant never reaches the worker' => ['grant lost'];
        yield 'grant crosses the deadline before the next sweep' => ['late grant'];
        yield 'agent hook throws before rendering' => ['hook'];
        yield 'probe at the socket deadline' => ['socket probe'];
        yield 'whole and completion at the socket deadline' => ['socket whole'];
        yield 'completion at the deadline with a whole already queued' => ['socket completion'];
        yield 'locally routed completion at the deadline' => ['socket routed completion'];
        yield 'completion just before the socket deadline' => ['before deadline'];
        yield 'socket expires before the serving ledger receives completion' => ['socket tick'];
        yield 'socket expires after the serving ledger receives completion' => ['socket tick after completion'];
        yield 'socket expires while serving master holds the request' => ['serving hold'];
        yield 'RT thaws with the same session' => ['thaw'];
        yield 'RT snapshot replaces the session' => ['snapshot'];
    }

    #[DataProvider('remoteHandoffEndings')]
    public function testRemoteHandoffHasOneTerminalOutcomeOnBothMasters(string $ending): void
    {
        $oldRt = Hilos::$rt;
        $oldCluster = Hilos::$cluster;
        [$client, $socket] = $this->connect();
        $acceptKey = $client->acceptKey;
        $page = PerInstancePublicIdentityPage::PAGE;
        $socketRouter = Hilos::$sr;
        [$outbound, $socketLink, $replies] = $this->connectPeer('socket', 'remote');
        [$inbound, $servingLink, $probes] = $this->connectPeer('remote', 'socket');
        $this->master->registerServer($outbound);
        try {
            Hilos::$browser = new PerInstanceRosterIdentityBrowser();
            $initialSessionId = in_array($ending, ['thaw', 'snapshot'], true) ? 101 : 102;
            $socketRt = $this->sessionHandoffRuntime($acceptKey, $initialSessionId);
            $workerRt = $this->sessionHandoffRuntime($acceptKey, $ending === 'rt' ? null : $initialSessionId);
            Hilos::$rt = $socketRt;
            $request = $this->subscribe($client, $page);
            $guest = new DeliveryFlowGuestAgent();
            $this->master->route($request, new RemoteAgentDestination('remote', $guest->getType()), $this->worker);
            $token = $request->data->deliveryId;
            self::assertSame('remote', $this->pending()[$acceptKey][$token]->nodeId);
            $client->sendFrame('{"type":"neighbor","data":1}');
            $client->write();
            self::assertSame([], $this->read($socket));

            $serving = new DeliveryFlowMaster();
            $servingRouter = Hilos::$sr;
            $workerServer = new DeliveryFlowWorkerServer();
            $serving->registerServer($workerServer);
            $serving->registerServer($inbound);
            $worker = new PerInstanceIdentityTestWorker(3, $guest);
            Hilos::$sr = $servingRouter;
            Hilos::$rt = $workerRt;
            $servingCluster = new ClusterContext();
            Hilos::$cluster = $servingCluster;
            $socketCluster = new ClusterContext();
            $socketCluster->registerClientSignalSink($this->master);
            $placement = $this->createStub(WorkerPlacement::class);
            $placement->method('locate')->willReturn(AgentLocation::onNode('remote'));
            $socketCluster->registerWorkerPlacement($placement);
            $servingCluster->registerAgentSignalSink($serving);
            $locations = new ClusterClientLocation('remote');
            $locations->applySnapshot('socket', [$acceptKey]);
            $servingCluster->registerClientLocation($locations);
            $forwarded = PeerDTO::fromWire(new PeerSignalDTO('socket', 'remote', $guest->getType(), null, $request)->toJson());
            self::assertInstanceOf(PeerSignalDTO::class, $forwarded);
            if ($ending === 'serving hold') {
                $workerServer->awaiting = true;
                $serving->getAgentManagerDaemon()->started = false;
            }
            $inbound->onSignalReceived($servingLink, $forwarded);
            $serving->drain();
            self::assertArrayHasKey($token, $this->pending($serving)[$acceptKey]);
            $deadline = (int) (2 * AgentConstants::START_DEADLINE_SECONDS * 1000);
            if ($ending === 'serving hold') {
                self::assertCount(1, $this->heldAgentFrames($serving));
                self::assertSame([], $workerServer->requests);
                Hilos::$sr = $socketRouter;
                Hilos::$rt = $socketRt;
                Hilos::$cluster = $socketCluster;
                $client->now = $deadline;
                $client->onTick();
                $this->assertSocketHandoffExpiry($client, $socket, $page, $token);
                Hilos::$sr = $servingRouter;
                Hilos::$rt = $workerRt;
                Hilos::$cluster = $servingCluster;
                [$release] = $this->takePeerFrames($socketLink, $replies, 1);
                $inbound->onSignalReceived($servingLink, $release);
                $serving->drain();
                self::assertSame([], $this->pending($serving));
                self::assertSame([], $this->heldAgentFrames($serving));
                $serving->getAgentManagerDaemon()->started = true;
                $workerServer->awaiting = false;
                $serving->onAgentStarted($guest->getId());
                $serving->drain();
                foreach ($workerServer->requests as $message) {
                    $worker->deliver($message);
                }
                self::assertSame([], $guest->subscribedSessions);
                self::assertNull($worker->router->pageSubscription($acceptKey));
                return;
            }
            self::assertCount(1, $workerServer->requests);

            $neighbor = SourceConsumer::page('neighbor-reader');
            SourceInterestRegistry::register(SourceChange::KIND_RT, DeliveryFlowSessionRuntime::connections, $neighbor);
            $worker->deliver(array_pop($workerServer->requests));
            if ($ending === 'rt') {
                self::assertNull($worker->router->getNextQueuedSignal());
            } else {
                $probe = $worker->router->getNextQueuedSignal();
                self::assertSame(PageHandoffIdentity::PROBE, $probe?->meta[PageHandoffIdentity::META_PROOF]);
                $this->queueServingWorkerReply($serving, $probe);
                [$query] = $this->takePeerFrames($servingLink, $probes, 1);
                self::assertInstanceOf(PeerClientSignalDTO::class, $query);

                Hilos::$rt = $socketRt;
                Hilos::$sr = $socketRouter;
                Hilos::$cluster = $socketCluster;
                if ($ending === 'socket probe') {
                    $client->now = $deadline;
                }
                $outbound->onClientSignalReceived($socketLink, $query);
                $this->master->drain();
                if ($ending === 'socket probe') {
                    $this->assertSocketHandoffExpiry($client, $socket, $page, $token);
                    [$release, $denial] = $this->takePeerFrames($socketLink, $replies, 2);
                    self::assertInstanceOf(PeerSignalDTO::class, $release);
                    self::assertInstanceOf(PeerSignalDTO::class, $denial);
                    self::assertSame(SignalTypeConstants::PAGE_UNSUBSCRIBE, $release->signal->signalType->getType());
                    self::assertSame(PageHandoffIdentity::REFUSED, $denial->signal->meta[PageHandoffIdentity::META_PROOF]);
                    Hilos::$sr = $servingRouter;
                    Hilos::$rt = $workerRt;
                    Hilos::$cluster = $servingCluster;
                    $inbound->onSignalReceived($servingLink, $release);
                    $inbound->onSignalReceived($servingLink, $denial);
                    $serving->drain();
                    self::assertSame([], $this->pending($serving));
                    foreach ($workerServer->requests as $message) {
                        $worker->deliver($message);
                    }
                    self::assertSame([], $guest->subscribedSessions);
                    self::assertSame([], SourceInterestRegistry::collectionsOfConsumer(
                        SourceConsumer::pageHandoff($token), SourceChange::KIND_RT,
                    ));
                    return;
                }
                [$grant] = $this->takePeerFrames($socketLink, $replies, 1);
                self::assertInstanceOf(PeerSignalDTO::class, $grant);
                self::assertSame(PageHandoffIdentity::GRANTED, $grant->signal->meta[PageHandoffIdentity::META_PROOF]);
                Hilos::$sr = $servingRouter;
                Hilos::$rt = $workerRt;
                Hilos::$cluster = $servingCluster;
                if ($ending !== 'grant lost') {
                    $inbound->onSignalReceived($servingLink, $grant);
                    $serving->drain();
                    self::assertCount(1, $workerServer->requests);
                    if ($ending === 'late grant') {
                        $since = new ReflectionProperty(WorkerManager::class, 'pageHandoffSince');
                        $since->setValue($worker, [$acceptKey => microtime(true) - AgentConstants::START_DEADLINE_SECONDS]);
                        $worker->deliver(array_pop($workerServer->requests));
                    } elseif ($ending !== 'hook') {
                        $worker->deliver(array_pop($workerServer->requests));
                    } else {
                        $guest->onSubscribe = static fn () => throw new RuntimeException('fixture subscribe hook failed');
                        try {
                            $worker->deliver(array_pop($workerServer->requests));
                            self::fail('The project hook should fail before the page renderer.');
                        } catch (RuntimeException $failure) {
                            self::assertSame('fixture subscribe hook failed', $failure->getMessage());
                        }
                    }
                }
            }
            $socketExpiry = in_array($ending, ['socket tick', 'socket tick after completion'], true);
            $deadlineCompletion = in_array($ending, ['socket completion', 'socket routed completion'], true);
            if ($socketExpiry || $deadlineCompletion || in_array($ending, ['socket whole', 'before deadline', 'thaw', 'snapshot'], true)) {
                self::assertSame($token, $worker->router->pageSubscription($acceptKey)?->deliveryId);
                self::assertSame([$initialSessionId], $guest->subscribedSessions);
                self::assertNull($worker->idleDeadline($guest->getId()));
                self::assertSame(SignalTypeConstants::RT_STALENESS, $worker->router->getNextQueuedSignal()?->signalName->getName());
                $answer = $worker->router->getNextQueuedSignal();
                self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $answer?->signalName->getName());
                $this->queueServingWorkerReply($serving, $answer);
                $complete = $worker->router->getNextQueuedSignal();
                self::assertSame(SignalConstants::DELIVERY_COMPLETE, $complete?->signalName->getName());
                if ($ending !== 'socket tick') {
                    $this->queueServingWorkerReply($serving, $complete);
                }

                Hilos::$sr = $socketRouter;
                Hilos::$rt = $socketRt;
                Hilos::$cluster = $socketCluster;
                if ($socketExpiry) {
                    if ($ending === 'socket tick') {
                        $pages = SignalDispatcherFixture::owner($this->master)->pendingPageIndex();
                        $boundary = $pages->holdNodeRecovery('remote');
                        $candidates = $pages->recoveryCandidates(nodeId: 'remote');
                    }
                    $client->now = $deadline;
                    $client->onTick();
                    $this->assertSocketHandoffExpiry($client, $socket, $page, $token);
                    if ($ending === 'socket tick') {
                        $pages->releaseNodeRecovery('remote', $boundary);
                        $this->visitFrozenPageCandidates($candidates);
                        $client->write();
                        self::assertSame([], $this->read($socket));
                    }
                    Hilos::$sr = $servingRouter;
                    Hilos::$rt = $workerRt;
                    Hilos::$cluster = $servingCluster;
                    [$release] = $this->takePeerFrames($socketLink, $replies, 1);
                    self::assertSame(SignalTypeConstants::PAGE_UNSUBSCRIBE, $release->signal->signalType->getType());
                    $inbound->onSignalReceived($servingLink, $release);
                    $serving->drain();
                    self::assertSame([], $this->pending($serving));
                    $worker->deliver(array_pop($workerServer->requests));
                    self::assertNull($worker->router->pageSubscription($acceptKey));
                    self::assertNotNull($worker->idleDeadline($guest->getId()));
                    self::assertSame([], SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::page($acceptKey), SourceChange::KIND_RT));
                    self::assertSame([], SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::pageHandoff($token), SourceChange::KIND_RT));
                    self::assertSame([DeliveryFlowSessionRuntime::connections],
                        SourceInterestRegistry::collectionsOfConsumer($neighbor, SourceChange::KIND_RT));
                    Hilos::$sr = $worker->router;
                    Hilos::$browser->record(SourceChange::dbUpdated('fixture', 'observed', ['name' => 'changed']));
                    Hilos::$browser->flushToSignalRouter();
                    self::assertSame(PageResendOutcome::Unserved, $worker->resendPage($page, $acceptKey, []));
                    Hilos::$sr = $servingRouter;
                    if ($ending === 'socket tick') {
                        $this->queueServingWorkerReply($serving, $complete);
                    }
                    Hilos::$sr = $socketRouter;
                    Hilos::$rt = $socketRt;
                    Hilos::$cluster = $socketCluster;
                } elseif ($deadlineCompletion || $ending === 'socket whole' || $ending === 'before deadline') {
                    $client->now = $ending === 'socket whole' ? $deadline : $deadline - 1;
                }
                [$whole, $finished] = $this->takePeerFrames($servingLink, $probes, 2);
                $outbound->onClientSignalReceived($socketLink, $whole);
                if ($deadlineCompletion) {
                    self::assertTrue($client->isDeliveryPending($page, $token));
                    $client->write();
                    self::assertSame([], $this->read($socket));
                    $client->now = $deadline;
                }
                if ($ending === 'socket routed completion') {
                    $this->queueServingWorkerReply($this->master, $complete);
                }
                $outbound->onClientSignalReceived($socketLink, $finished);
                $outbound->onClientSignalReceived($socketLink, $finished);
                $this->master->drain();
                self::assertSame([], $this->pending());
                self::assertFalse($client->isDeliveryPending($page, $token));
                if ($ending === 'socket whole' || $deadlineCompletion) {
                    $this->assertSocketHandoffExpiry($client, $socket, $page, $token);
                } elseif ($socketExpiry) {
                    $client->write();
                    self::assertSame([], $this->read($socket));
                } elseif ($ending === 'before deadline') {
                    $client->now = $deadline;
                    $client->onTick();
                    $client->write();
                    $frames = $this->read($socket);
                    self::assertCount(1, $frames);
                    self::assertSame(['neighbor', SignalTypeConstants::PAGE_RESPONSE], array_column($frames[0]['data']['frames'], 'type'));
                } else {
                    $sessionId = $ending === 'snapshot' ? 102 : $initialSessionId;
                    [$release, $reassess] = $this->recoverRemoteHandoff(
                        $client, $socket, $socketLink, $replies, $request->data, $ending === 'snapshot',
                    );
                    Hilos::$sr = $servingRouter;
                    Hilos::$rt = $workerRt;
                    Hilos::$cluster = $servingCluster;
                    $inbound->onSignalReceived($servingLink, $release);
                    $inbound->onSignalReceived($servingLink, $reassess);
                    $serving->drain();
                    $worker->applyConnectionUpdate(new RtSyncUpdatedSignalData(
                        DeliveryFlowSessionRuntime::connections, $acceptKey, [StateHilosSessionConnection::sessionId => $sessionId],
                    ));
                    foreach ($workerServer->requests as $message) {
                        $worker->deliver($message);
                    }
                    $workerServer->requests = [];
                    $this->queueServingWorkerReply($serving, $this->nextWorkerHandoffFrame($worker, SignalTypeConstants::PAGE_ACCESS_REASSESS));
                    [$freshProbe] = $this->takePeerFrames($servingLink, $probes, 1);

                    Hilos::$sr = $socketRouter;
                    Hilos::$rt = $socketRt;
                    Hilos::$cluster = $socketCluster;
                    $outbound->onClientSignalReceived($socketLink, $freshProbe);
                    $this->master->drain();
                    [$freshGrant] = $this->takePeerFrames($socketLink, $replies, 1);

                    Hilos::$sr = $servingRouter;
                    Hilos::$rt = $workerRt;
                    Hilos::$cluster = $servingCluster;
                    $inbound->onSignalReceived($servingLink, $freshGrant);
                    $serving->drain();
                    $worker->deliver(array_pop($workerServer->requests));
                    $newMirror = $worker->router->pageSubscription($acceptKey);
                    $inbound->onSignalReceived($servingLink, $release);
                    $serving->drain();
                    $worker->deliver(array_pop($workerServer->requests));
                    self::assertSame($newMirror, $worker->router->pageSubscription($acceptKey));
                    self::assertSame([$initialSessionId, $sessionId], $guest->subscribedSessions);
                    $this->queueServingWorkerReply($serving, $this->nextWorkerHandoffFrame($worker, SignalTypeConstants::PAGE_RESPONSE));
                    $this->queueServingWorkerReply($serving, $this->nextWorkerHandoffFrame($worker, SignalConstants::DELIVERY_COMPLETE));
                    self::assertSame([], $this->pending($serving));
                    [$freshWhole, $freshComplete] = $this->takePeerFrames($servingLink, $probes, 2);

                    Hilos::$sr = $socketRouter;
                    Hilos::$rt = $socketRt;
                    Hilos::$cluster = $socketCluster;
                    $outbound->onClientSignalReceived($socketLink, $freshWhole);
                    $outbound->onClientSignalReceived($socketLink, $freshComplete);
                    $outbound->onClientSignalReceived($socketLink, $whole);
                    $this->master->drain();
                    $client->write();
                    $frames = $this->read($socket);
                    self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($frames, 'type'));
                    self::assertSame($sessionId, $frames[0]['data']['payload']['data'][StateHilosSessionConnection::sessionId]);
                    self::assertSame([], $this->pending());
                }
                return;
            }

            if ($ending === 'rt' || $ending === 'grant lost') {
                $worker->passAt(microtime(true) + AgentConstants::START_DEADLINE_SECONDS);
            }
            self::assertNull($worker->router->pageSubscription($acceptKey));
            self::assertSame([], $guest->subscribedSessions);
            self::assertSame([], SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::pageHandoff($token), SourceChange::KIND_RT));
            self::assertSame([], SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::page($acceptKey), SourceChange::KIND_RT));
            self::assertSame([DeliveryFlowSessionRuntime::connections],
                SourceInterestRegistry::collectionsOfConsumer($neighbor, SourceChange::KIND_RT));
            do {
                $terminal = $worker->router->getNextQueuedSignal();
            } while ($terminal?->signalName->getName() === SignalTypeConstants::RT_STALENESS);
            self::assertSame($token, $terminal?->meta[PageHandoffIdentity::META_TERMINAL_REFUSAL]);
            $this->queueServingWorkerReply($serving, $terminal);
            [$expired] = $this->takePeerFrames($servingLink, $probes, 1);
            self::assertInstanceOf(PeerClientSignalDTO::class, $expired);
            self::assertSame([], $this->pending($serving));
            $serving->onAgentStopped($guest->getId());
            $serving->drain();
            $servingLink->write();
            self::assertSame('', $this->readBytes($probes));

            Hilos::$sr = $socketRouter;
            Hilos::$rt = $socketRt;
            Hilos::$cluster = new ClusterContext();
            Hilos::$cluster->registerClientSignalSink($this->master);
            $outbound->onClientSignalReceived($socketLink, $expired);
            $outbound->onClientSignalReceived($socketLink, $expired);
            $this->master->drain();
            self::assertFalse($client->isDeliveryPending($page, $token));
            self::assertSame([], $this->pending());
            $client->write();
            [$frame] = $this->read($socket);
            self::assertSame(['neighbor', SignalConstants::SUBSCRIPTION_PAGE_ERROR], array_column($frame['data']['frames'], 'type'));
            self::assertSame(503, $frame['data']['frames'][1]['data']['httpCode']);
            self::assertSame('agent_unavailable', $frame['data']['frames'][1]['data']['errorCode']);
        } finally {
            $servingLink->close();
            $socketLink->close();
            socket_close($probes);
            socket_close($replies);
            Hilos::$sr = $socketRouter;
            Hilos::$rt = $oldRt;
            Hilos::$cluster = $oldCluster;
        }
    }

    private function assertSocketHandoffExpiry(DeliveryFlowClient $client, Socket $socket, string $page, string $token): void
    {
        self::assertFalse($client->isDeliveryPending($page, $token));
        self::assertSame([], $this->pending());
        $client->write();
        $frames = $this->read($socket);
        self::assertCount(1, $frames);
        self::assertSame(['neighbor', SignalConstants::SUBSCRIPTION_PAGE_ERROR], array_column($frames[0]['data']['frames'], 'type'));
        self::assertSame(503, $frames[0]['data']['frames'][1]['data']['httpCode']);
        self::assertSame('agent_unavailable', $frames[0]['data']['frames'][1]['data']['errorCode']);
        $client->onTick();
        $client->write();
        self::assertSame([], $this->read($socket));
    }

    private function nextWorkerHandoffFrame(PerInstanceIdentityTestWorker $worker, string $type): SignalDTO
    {
        do {
            $frame = $worker->router->getNextQueuedSignal();
        } while ($frame?->signalName->getName() === SignalTypeConstants::RT_STALENESS);
        self::assertSame($type, $frame?->signalName->getName());
        return $frame;
    }

    /** @return array{PeerSignalDTO, PeerSignalDTO} Old exact release and new handoff to the serving node */
    private function recoverRemoteHandoff(
        DeliveryFlowClient $client,
        Socket $socket,
        PeerLink $link,
        Socket $peer,
        WebSocketPageSubscribeSignalDTO $request,
        bool $snapshot,
    ): array {
        [$ordinary, $ordinarySocket] = $this->connect();
        $other = $this->subscribe($ordinary);
        $otherSubscription = Hilos::$sr->pageSubscription($other->data->acceptKey);
        $this->deliver($this->addressedPageReply($other->data, false, 'ordinary'), $ordinary);
        $this->deliver(new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::DELIVERY_COMPLETE),
            new WebSocketSignalData(new DeliveryCompleteSignalData($other->data->page, $other->data->deliveryId),
                targetAcceptKey: $other->data->acceptKey),
        ), $ordinary);
        $source = 'rt-source';
        $collection = DeliveryFlowSessionRuntime::connections;
        $key = $request->acceptKey;
        $this->master->getAgentManagerDaemon()->rtReplicaOriginMap()->note($source, $collection, [$key]);
        $this->master->noteNodeUnreachable($source, microtime(true));
        self::assertNull(PageHandoffIdentity::current($key));
        $client->write();
        self::assertSame([['type' => 'neighbor', 'data' => 1]], $this->read($socket));

        if ($snapshot) {
            $this->publishConnectionSnapshot($source, $key, 102);
        } else {
            new ReflectionMethod(DaemonManager::class, 'clearStaleness')->invoke($this->master, $collection, [$key]);
        }
        self::assertSame($snapshot ? 102 : 101, PageHandoffIdentity::current($key)?->sessionId);
        $this->master->drain();
        self::assertSame($otherSubscription, Hilos::$sr->pageSubscription($other->data->acceptKey));
        $ordinary->write();
        $ordinaryFrames = $this->read($ordinarySocket);
        self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($ordinaryFrames, 'type'));
        self::assertSame('ordinary', $ordinaryFrames[0]['data']['payload']['data']['marker']);
        [$release, $reassess] = $this->takePeerFrames($link, $peer, 2);
        self::assertInstanceOf(PeerSignalDTO::class, $release);
        self::assertInstanceOf(PeerSignalDTO::class, $reassess);
        self::assertSame(SignalTypeConstants::PAGE_UNSUBSCRIBE, $release->signal->signalType->getType());
        self::assertSame(SignalTypeConstants::PAGE_ACCESS_REASSESS, $reassess->signal->signalType->getType());
        self::assertNotSame($request->deliveryId, $reassess->signal->data->deliveryId);
        $this->deliver($this->addressedPageReply($request, false, 'obsolete'), $client, peer: true);
        $client->write();
        self::assertSame([], $this->read($socket));

        return [$release, $reassess];
    }

    public function testMasterScopedPublicationChangesOnlyTheAffectedReturnAdmissions(): void
    {
        [$checked] = $this->connect();
        [$unread] = $this->connect();
        [$departed] = $this->connect();
        [$neighbor] = $this->connect();
        $source = 'rt-source';
        $collection = DeliveryFlowSessionRuntime::connections;
        $runtime = $this->sessionHandoffRuntime($checked->acceptKey, 101);
        Hilos::$rt = $runtime;
        $runtime->connectionsSource()->add(SessionViewConnection::create($unread->acceptKey, null, sessionId: 101));
        $runtime->connectionsSource()->add(SessionViewConnection::create($departed->acceptKey, null, sessionId: 101));
        $runtime->connectionsSource()->add(SessionViewConnection::create($neighbor->acceptKey, null, sessionId: 101));
        $others = [$unread->acceptKey => 102, $departed->acceptKey => null];
        $swept = [];
        $steps = new ReflectionClass(DaemonManager::class)->getConstant('RT_SNAPSHOT_STEPS_PER_WORK');
        for ($position = 0; $position < 3 * $steps; ++$position) {
            $others['arrived-' . $position] = 102;
            $id = 'swept-' . $position;
            $others[$id] = null;
            $swept[] = $id;
            $runtime->connectionsSource()->add(SessionViewConnection::create($id, null, sessionId: 101));
        }
        $this->master->getAgentManagerDaemon()->rtReplicaOriginMap()->note($source, $collection, [$departed->acceptKey, ...$swept]);
        RtStaleness::mark($collection, [$swept[0]], 1200.0);

        [$peer, $link, $reader] = $this->connectPeer('socket', 'remote', logicalSession: true);
        $ready = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $ready));
        $loop = new EventLoop();
        try {
            $admissions = [];
            foreach ([$checked, $unread, $departed, $neighbor] as $client) {
                $request = $this->subscribe($client);
                $this->master->route($request, new RemoteAgentDestination('remote', 'owner'), $this->worker, $peer);
                [$forwarded] = $this->takePeerFrames($link, $reader, 1);
                $id = $request->data->deliveryId;
                $admission = $client->pageReturnAdmission($id);
                self::assertInstanceOf(PeerSignalDTO::class, $forwarded);
                self::assertNotNull($admission);
                self::assertSame($forwarded->pageAdmissionId, $admission->peer->id);
                $this->deliver($this->ordinaryPeerPageCompletion($client->acceptKey, $id), $client);
                self::assertFalse($client->isDeliveryPending('delivery', $id));
                $admissions[$client->acceptKey] = [$id, $admission];
            }

            $preparation = [];
            $afterPublication = [];
            $turns = [];
            $turn = 0;
            $publishedAt = null;
            $io = null;
            $this->server->onClientLookup = static function (string $id) use (
                $checked, &$preparation, &$afterPublication, &$turn, &$turns,
            ): void {
                if (PageHandoffIdentity::current($checked->acceptKey)?->sessionId === 101) {
                    $preparation[] = $id;
                } else {
                    $afterPublication[$turn][] = $id;
                }
                $turns[$turn] = ($turns[$turn] ?? 0) + 1;
            };
            $loop->registerRead($ready[0], static function (Socket $readable) use ($checked, $collection, $swept, &$io): void {
                $io = [socket_read($readable, 1), PageHandoffIdentity::current($checked->acceptKey)?->sessionId,
                    RtStaleness::staleSince($collection, $swept[0])];
            });
            $this->publishConnectionSnapshot($source, $checked->acceptKey, 102, $others, static function () use (
                $checked, $loop, $ready, &$turn, &$publishedAt, &$preparation, &$io,
            ): void {
                if ($preparation !== [] && $io === null) {
                    self::assertSame(1, socket_write($ready[1], 'x'));
                }
                $loop->tick();
                if (PageHandoffIdentity::current($checked->acceptKey)?->sessionId === 102) {
                    $publishedAt ??= $turn;
                }
                ++$turn;
            });
            $this->server->onClientLookup = null;
            self::assertNotNull($publishedAt);
            self::assertArrayNotHasKey($publishedAt, $afterPublication);
            self::assertSame([[$swept[0]]], array_values($afterPublication));
            self::assertEqualsCanonicalizing([$checked->acceptKey, ...array_keys($others)], $preparation);
            self::assertGreaterThan(1, count($turns));
            self::assertLessThanOrEqual($steps, max($turns));
            self::assertSame(['x', 101, 1200.0], $io);
            self::assertNull(RtSnapshot::row($collection, $swept[0]));
            self::assertNull(RtStaleness::staleSince($collection, $swept[0]));
            self::assertSame(102, PageHandoffIdentity::current($checked->acceptKey)?->sessionId);

            [$id, $old] = $admissions[$checked->acceptKey];
            self::assertNull($checked->pageReturnAdmission($id));
            self::assertFalse($old->matchesIdentity($checked->acceptKey));
            [$departedId, $departedAdmission] = $admissions[$departed->acceptKey];
            self::assertNull($departed->pageReturnAdmission($departedId));
            self::assertFalse($departedAdmission->matchesIdentity($departed->acceptKey));
            $this->publishConnectionSnapshot($source, $checked->acceptKey, 101, [$unread->acceptKey => 101]);
            self::assertSame(101, PageHandoffIdentity::current($unread->acceptKey)?->sessionId);
            self::assertNull($checked->pageReturnAdmission($id));
            [$unreadId, $unreadAdmission] = $admissions[$unread->acceptKey];
            self::assertNull($unread->pageReturnAdmission($unreadId));
            self::assertFalse($unreadAdmission->matchesIdentity($unread->acceptKey));
            [$neighborId, $neighborAdmission] = $admissions[$neighbor->acceptKey];
            self::assertSame($neighborAdmission, $neighbor->pageReturnAdmission($neighborId));
        } finally {
            $this->server->onClientLookup = null;
            $loop->close();
            socket_close($ready[0]);
            socket_close($ready[1]);
            $link->close();
            socket_close($reader);
            RtStaleness::clear($collection, [$swept[0]]);
        }
    }

    /**
     * @param string $source Sender of the partial snapshot
     * @param string $key Primary connection whose session it carries
     * @param int $sessionId Session in the incoming row
     * @param array<string, ?int> $others Additional session rows, with null for a swept row
     * @param ?Closure(): void $afterTurn Work after each controlled receiver allowance
     */
    private function publishConnectionSnapshot(
        string $source, string $key, int $sessionId, array $others = [], ?Closure $afterTurn = null,
    ): void {
        $runtime = Hilos::$rt;
        $parts = new SplQueue();
        $sender = new RtSyncStreamChannel(
            $parts->enqueue(...),
            static function (): void {},
        );
        try {
            $snapshotRuntime = $this->sessionHandoffRuntime($key, $sessionId);
            foreach ($others as $id => $session) {
                if ($session !== null) {
                    $snapshotRuntime->connectionsSource()->add(SessionViewConnection::create($id, null, sessionId: $session));
                }
            }
            Hilos::$rt = $snapshotRuntime;
            $sender->sendSnapshot(
                DeliveryFlowSessionRuntime::connections, RtSnapshotScope::rows([$key, ...array_keys($others)]), $source, partialOwner: true,
            );
        } finally {
            Hilos::$rt = $runtime;
        }
        $published = false;
        $receiver = new RtSyncStreamChannel(
            $sender->receive(...),
            function (RtSyncStreamSnapshot $snapshot, Closure $settled) use ($source, &$published): Generator {
                return $this->master->stageRemoteRtSnapshot(
                    $source,
                    $snapshot,
                    static function (bool $accepted) use ($settled, &$published): void {
                        $published = $accepted;
                        $settled($accepted);
                    },
                    static function (): void {},
                    static fn (): bool => false,
                );
            },
            wake: $afterTurn === null ? null : static function (): void {},
            receipt: fn () => $this->master->captureRtSyncReceipt($source),
        );
        do {
            if (!$parts->isEmpty()) {
                $receiver->receive($parts->dequeue());
            }
            $pending = $afterTurn !== null && $receiver->pump(new RtWorkBudget(1));
            $afterTurn?->__invoke();
        } while ($pending || !$parts->isEmpty());
        self::assertTrue($published);
    }

    /** @return iterable<string, array{bool, bool}> Successive changes and the predecessor's packing boundary */
    public static function handoffNeighborOrders(): iterable
    {
        yield 'one reassess' => [false, false];
        yield 'two reassessments with an unpacked predecessor' => [true, false];
        yield 'two reassessments with a packed predecessor' => [true, true];
    }

    #[DataProvider('handoffNeighborOrders')]
    public function testRetargetedHandoffPreservesItsIndependentFrames(bool $retarget, bool $packed): void
    {
        $oldRt = Hilos::$rt;
        $oldRouter = Hilos::$sr;
        [$client, $socket] = $this->connect();
        $key = $client->acceptKey;
        $page = PerInstancePublicIdentityPage::PAGE;
        $guest = new DeliveryFlowGuestAgent();
        try {
            Hilos::$browser = new PerInstanceRosterIdentityBrowser();
            $socketRt = $this->sessionHandoffRuntime($key, 101);
            Hilos::$rt = $socketRt;
            $initial = $this->subscribe($client, $page);
            $worker = new PerInstanceIdentityTestWorker(3, $guest);
            $workerRt = $this->sessionHandoffRuntime($key, 101);
            Hilos::$sr = $oldRouter;
            $client->sendFrame('{"type":"session_control","data":101}');
            $this->deliver($this->addressedPageReply($initial->data, false, 'obsolete'), $client);
            $client->completeDelivery($page, $initial->data->deliveryId);
            if ($packed) {
                new ReflectionMethod(WebSocketClient::class, 'drainDelivery')->invoke($client);
                self::assertTrue($client->hasPendingWrite());
            }

            $this->applyHandoffFact($this->master, SignalTypeConstants::RT_SYNC_UPDATED, new RtSyncUpdatedSignalData(
                DeliveryFlowSessionRuntime::connections, $key, [StateHilosSessionConnection::sessionId => 102],
            ));
            $this->master->drain();
            $request = array_pop($this->worker->requests);
            $middle = $request->signal->data;
            self::assertNotSame($initial->data->deliveryId, $middle->deliveryId);
            $this->worker->requests = [];
            Hilos::$rt = $workerRt;
            $worker->deliver($request);
            $interest = SourceConsumer::pageHandoff($middle->deliveryId);
            self::assertSame([DeliveryFlowSessionRuntime::connections],
                SourceInterestRegistry::collectionsOfConsumer($interest, SourceChange::KIND_RT));
            Hilos::$rt = $socketRt;
            $client->sendFrame('{"type":"session_notice","data":102}');
            $client->sendFrame('{"type":"action_reply","data":"between"}');

            if ($retarget) {
                $this->applyHandoffFact($this->master, SignalTypeConstants::RT_SYNC_UPDATED, new RtSyncUpdatedSignalData(
                    DeliveryFlowSessionRuntime::connections, $key, [StateHilosSessionConnection::sessionId => 103],
                ));
                $this->master->drain();
                $request = array_pop($this->worker->requests);
                self::assertNotSame($middle->deliveryId, $request->signal->data->deliveryId);
                self::assertFalse($client->isDeliveryPending($page, $middle->deliveryId));
                Hilos::$rt = $workerRt;
                foreach ($this->worker->requests as $release) {
                    $worker->deliver($release);
                }
                self::assertSame([], SourceInterestRegistry::collectionsOfConsumer($interest, SourceChange::KIND_RT));
                Hilos::$rt = $socketRt;
                $this->deliver($this->addressedPageReply($middle, false, 'obsolete middle'), $client);
            }

            $client->sendFrame('{"type":"action_reply_final","data":"after"}');
            $sessionId = $retarget ? 103 : 102;
            Hilos::$rt = $workerRt;
            $worker->applyConnectionUpdate(new RtSyncUpdatedSignalData(
                DeliveryFlowSessionRuntime::connections, $key, [StateHilosSessionConnection::sessionId => $sessionId],
            ));
            if ($retarget) {
                $worker->deliver($request);
            }
            Hilos::$rt = $socketRt;
            $this->queueServingWorkerReply($this->master, $this->nextWorkerHandoffFrame($worker, SignalTypeConstants::PAGE_ACCESS_REASSESS));
            $grant = array_pop($this->worker->requests);
            Hilos::$rt = $workerRt;
            $worker->deliver($grant);
            self::assertSame([$sessionId], $guest->subscribedSessions);
            Hilos::$rt = $socketRt;
            $this->flushLocalHandoffWorker($worker);
            $client->write();
            $client->write();
            $frames = [];
            foreach ($this->read($socket) as $packet) {
                array_push($frames, ...($packet['type'] === SignalTypeConstants::SIGNAL_BATCH ? $packet['data']['frames'] : [$packet]));
            }
            self::assertSame(['session_control', 'session_notice', 'action_reply', 'action_reply_final', SignalTypeConstants::PAGE_RESPONSE],
                array_column($frames, 'type'));
            self::assertSame([101, 102, 'between', 'after'], array_column(array_slice($frames, 0, 4), 'data'));
            self::assertSame($sessionId, $frames[4]['data']['payload']['data'][StateHilosSessionConnection::sessionId]);
        } finally {
            Hilos::$rt = $oldRt;
            Hilos::$sr = $oldRouter;
        }
    }

    public function testGrantCannotRunOnAReplacementAgentOnTheSameWorker(): void
    {
        $previousRt = Hilos::$rt;
        $masterRouter = Hilos::$sr;
        [$client, $socket] = $this->connect();
        $page = PerInstancePublicIdentityPage::PAGE;
        $acceptKey = $client->acceptKey;
        try {
            Hilos::$browser = new PerInstanceRosterIdentityBrowser();
            Hilos::$rt = $this->sessionHandoffRuntime($acceptKey, 102);
            $old = new DeliveryFlowGuestAgent();
            $replacement = new DeliveryFlowGuestAgent();
            $worker = new PerInstanceIdentityTestWorker(3, $old);
            $worker->startAgent = static fn (): AgentInterface => $replacement;
            SourceInterestRegistry::register(
                SourceChange::KIND_RT, DeliveryFlowSessionRuntime::connections, SourceConsumer::page('other-reader'),
            );
            Hilos::$sr = $masterRouter;
            $request = $this->subscribe($client, $page);
            $worker->deliver(new DaemonAgentMessageDTO($old->getId(), $request));
            $this->queueServingWorkerReply($this->master, $worker->router->getNextQueuedSignal());
            $grant = array_pop($this->worker->requests);
            self::assertSame(PageHandoffIdentity::GRANTED, $grant->signal->meta[PageHandoffIdentity::META_PROOF]);

            $worker->deliver(new AgentStopDTO($old->getId()));
            $worker->deliver(new AgentStartDTO($old->getId(), [$acceptKey]));
            $worker->deliver($grant);
            self::assertSame([], $replacement->subscribedSessions);
            self::assertNull($worker->router->pageSubscription($acceptKey));
            self::assertSame([], SourceInterestRegistry::collectionsOfConsumer(
                SourceConsumer::pageHandoff($request->data->deliveryId), SourceChange::KIND_RT,
            ));
            self::assertNull($worker->router->getNextQueuedSignal());

            $fresh = $this->subscribe($client, $page);
            $this->worker->requests[] = new DaemonAgentMessageDTO($replacement->getId(), $fresh);
            $this->admitLocalHandoffWorker($worker);
            self::assertSame([102], $replacement->subscribedSessions);
            self::assertSame($fresh->data->deliveryId, $worker->router->pageSubscription($acceptKey)?->deliveryId);
            $client->write();
            self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($this->read($socket), 'type'));
        } finally {
            Hilos::$rt = $previousRt;
            Hilos::$sr = $masterRouter;
        }
    }

    #[TestWith([false, null])]
    #[TestWith([true, null])]
    #[TestWith([false, 'partial'])]
    #[TestWith([false, 'retained'])]
    public function testPublishedPolicyStartReconcilesAnAlreadyCompletedOpening(bool $merge, ?string $started): void
    {
        $previousApp = Hilos::appClass();
        $previousCluster = Hilos::$cluster;
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $app->setValue(null, DeliveryFlowPlacementHilos::class);
        Hilos::$cluster = null;
        [$client, $socket] = $this->connect();
        [$peer, $link, $reader] = $this->connectPeer('viewer', 'socket');
        try {
            $request = $this->subscribe($client, params: ['sort' => 'initial']);
            $this->handle($request);
            foreach ($this->takeSignals() as $signal) {
                $this->deliver($signal, $client);
            }
            $client->write();
            $initial = $this->read($socket);
            self::assertSame([SignalTypeConstants::SIGNAL_BATCH], array_column($initial, 'type'));
            self::assertContains(SignalTypeConstants::PAGE_RESPONSE, array_column($initial[0]['data']['frames'], 'type'));
            self::assertSame([], $this->pending());

            $placement = $this->bindPolicyBrowserPlacement($peer, modern: $merge);
            $address = new AgentId(DeliveryFlowAgent::AGENT_TYPE, null);
            $originalProof = $placement->currentPageMirrorProof($address);
            self::assertNotNull($originalProof);
            $this->advancePolicyRecovery();
            $recovery = $client->pageOpeningRecovery('delivery');
            self::assertTrue($recovery?->enqueued);
            self::assertFalse($recovery->started);

            $prefix = $started === null ? '' : $this->startBrowserFrame($client, $socket, $started);
            PlacementTopicsFixture::receiveView($placement, 'socket', new PlacementView('socket', [], new PlacementSnapshot('socket', 1, 2, [])));
            self::assertNull($placement->currentPageMirrorProof($address));
            if ($started === null) {
                $client->write();
                self::assertSame([], $this->read($socket));
                self::assertFalse($recovery->started);
            } else {
                self::assertTrue($recovery->started);
            }

            $params = ['sort' => 'initial'];
            if ($merge) {
                self::assertFalse($recovery->enqueued);
                $update = $this->acceptUpdate($client, ['filter' => 'new']);
                Hilos::$sr->queueSignalEnvelope($update);
                $this->master->drain();
                $this->deliver($this->ordinaryPeerPageCompletion($client->acceptKey, $update->data->deliveryId), $client);
                $params['filter'] = 'new';
            }
            if ($merge) {
                $this->publishColdPolicyStart($placement, $originalProof->order);
                $this->announceHandoffPlacement($placement, DeliveryFlowAgent::AGENT_TYPE, 'viewer', 1, index: null, revision: 3);
                $replacement = $placement->currentPageMirrorProof($address);
                self::assertNotNull($originalProof->generation);
                self::assertNotNull($replacement?->generation);
                self::assertTrue($replacement->order->equals($originalProof->order));
                self::assertTrue($replacement->replaces($originalProof));
            } else {
                $this->announceHandoffPlacement($placement, DeliveryFlowAgent::AGENT_TYPE, 'viewer', 1, index: null, revision: 3);
            }
            $this->advancePolicyRecovery();
            $client->write();
            self::assertSame([['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => ['page' => 'delivery', 'params' => $params]]],
                $this->decodeFrames($prefix . $this->readBytes($socket)));
            self::assertTrue($recovery->started);
            $this->advancePolicyRecovery();
            $client->write();
            self::assertSame([], $this->read($socket));
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachPageMirrorReader')->invoke($this->master);
            $link->close();
            socket_close($reader);
            Hilos::$cluster = $previousCluster;
            $app->setValue(null, $previousApp);
        }
    }

    #[TestWith(['old', false], 'old worker completes before hosted publication')]
    #[TestWith(['old', true], 'old worker completes after hosted publication')]
    #[TestWith(['new', false], 'new worker completes before hosted publication')]
    #[TestWith(['new', true], 'new worker completes after hosted publication')]
    #[TestWith(['legacy', false], 'legacy completion before hosted publication')]
    #[TestWith(['legacy', true], 'legacy completion after hosted publication')]
    #[TestWith(['unchanged', true], 'legacy completion and a repeated start')]
    #[TestWith(['legacy', false, true], 'legacy completion on a fresh session before its first hosted snapshot')]
    #[TestWith(['legacy', true, true], 'first hosted snapshot on a fresh session before legacy completion')]
    #[TestWith(['unchanged', true, true], 'first hosted snapshot on a fresh session confirms the same worker')]
    #[TestWith(['local', false], 'local FULL completes before its confirming placement view')]
    #[TestWith(['local', true], 'local FULL completes after its confirming placement view')]
    public function testPublishedPolicyStartUsesTheGenerationOfTheActualFullDelivery(
        string $execution, bool $publishFirst, bool $freshSession = false,
    ): void {
        $local = $execution === 'local';
        $node = $local ? 'socket' : 'host-a';
        $type = DeliveryFlowAgent::AGENT_TYPE;
        $page = DeliveryFlowPage::PAGE;
        $order = new PlacementId('leader', 1, 1);
        $previousApp = Hilos::appClass();
        $previousCluster = Hilos::$cluster;
        $socketRouter = Hilos::$sr;
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $app->setValue(null, DeliveryPolicyWindowHilos::class);
        [$client, $socket] = $this->connect(ClusterAcceptKey::compose('socket', str_repeat('a', ClusterAcceptKey::RANDOM_LENGTH)));
        [$socketPeer, $socketLink, $socketWire] = $this->connectPeer('socket', $local ? 'leader' : $node, logicalSession: true);
        $this->master->registerServer($socketPeer);
        $socketCluster = new ClusterContext();
        $socketCluster->registerClientSignalSink($this->master);
        $socketCluster->registerLeadership(new SnapshotTestLeadership($order->leaderNodeId, $order->term));

        $serving = $local ? $this->master : new DeliveryFlowMaster();
        $hostRouter = Hilos::$sr;
        $agents = $serving->getAgentManagerDaemon();
        $workers = $local ? $this->worker : new DeliveryFlowWorkerServer($agents);
        $workers->useWorkerAdmission = true;
        $agents->usesStartReports = true;
        $prototype = new class extends AbstractAgentDaemon {
            public const string AGENT_TYPE = DeliveryFlowAgent::AGENT_TYPE;

            public function requiresMonopolisticProcess(): bool
            {
                return false;
            }
        };
        $agents->restartDaemon = clone $prototype;
        $hostCluster = $local ? $socketCluster : new ClusterContext();
        $hostCluster->registerLeadership(new SnapshotTestLeadership($order->leaderNodeId, $order->term));
        $hostPeer = $hostLink = $hostWire = null;
        if (!$local) {
            [$hostPeer, $hostLink, $hostWire] = $this->connectPeer($node, 'socket', logicalSession: true);
            $serving->registerServer($workers);
            $serving->registerServer($hostPeer);
            $this->registerPagePeer($hostCluster, $serving, $node, $client->acceptKey);
        }
        $mesh = $this->createStub(PlacementMesh::class);
        $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
        $hostPlacement = new ClusterPlacement($node, $mesh, $workers);
        $hostCluster->registerPlacement($hostPlacement);
        $hostCluster->registerWorkerPlacement($hostPlacement);
        $socketPlacement = $local ? $hostPlacement : new ClusterPlacement(
            'socket', $this->createStub(PlacementMesh::class), $this->createStub(PlacementExecutor::class),
        );
        $socketCluster->registerPlacement($socketPlacement);
        $socketCluster->registerWorkerPlacement($socketPlacement);
        $publishView = static function (ClusterPlacement $placement, bool $started, int $revision) use ($order, $node, $type): void {
            PlacementTopicsFixture::receiveView($placement, $order->leaderNodeId, new PlacementView(
                $order->leaderNodeId, [$node => [new PeerPlacedAgentEntry($type, null)]],
                new PlacementSnapshot($order->leaderNodeId, $order->term, $revision, [
                    new PlacementRecord($type, null, $node, PlacementState::Started, placementId: $order, workerStarted: $started),
                ]),
            ));
        };
        $publishHosted = static function (PeerPlacedAgentEntry $entry) use ($socketPeer, $node): void {
            $copy = new ReflectionMethod(PeerServer::class, 'placementTopicSession')->invoke(
                $socketPeer, $socketPeer->pageDeliverySession($node), PeerTopicName::HostedAgents,
            );
            $copy->receive(PeerDTO::fromWire(new PeerTopicSnapshotDTO(
                PeerTopicName::HostedAgents, $copy->copyVersion() + 1, new HostedAgentsPicture([$entry], null),
            )->toJson()));
        };

        $useMaster = static function (SignalRouter $router, ClusterContext $cluster): void {
            Hilos::$sr = $router;
            Hilos::$cluster = $cluster;
        };
        $endpoints = [];
        try {
            $useMaster($hostRouter, $hostCluster);
            $hosted = PlacementTopicsFixture::forPlacement($hostPlacement);
            PlacementTopicsFixture::recognize($hostPlacement, $order->leaderNodeId, $order->term);
            $hosted->subscribe('observer');
            $first = $endpoints[] = $this->connectPolicyWindowWorker($workers, $agents, $client->acceptKey);
            $publishView($hostPlacement, false, 1);
            PlaceRequestFixture::receive($hostPlacement, $order->leaderNodeId, new PeerPlaceAgentDTO($type, null, $order));
            $this->confirmPolicyWindowWorker($first[0], $first[1], $type);
            $firstEntry = $hostPlacement->hostedAgentsPicture()->agents[0];
            self::assertNotNull($firstEntry->pageMirrorGeneration);

            $useMaster($socketRouter, $socketCluster);
            if (!$local) {
                PlacementTopicsFixture::forPlacement($socketPlacement);
                $publishView($socketPlacement, true, 1);
                $socketPeer->registerHostedAgentsTopic($socketPlacement);
                $publishHosted($firstEntry);
            }
            new ReflectionProperty(PeerServer::class, 'placement')->setValue($socketPeer, $socketPlacement);
            new ReflectionMethod(DaemonManager::class, 'bindPageMirrorReader')->invoke($this->master);

            $params = ['sort' => 'current'];
            $window = [
                'limit' => 1,
                'pageIndex' => 0,
                'filter' => ['search' => 'match', 'class' => 'agent'],
                'sort' => [['field' => 'id', 'direction' => 'desc']],
                'rendered' => ['id', 'class', 'label'],
            ];
            $open = function (DeliveryFlowClient $tab, array $window) use ($page, $params): void {
                $tab->acceptJson(json_encode([
                    'type' => SignalTypeConstants::PAGE_SUBSCRIBE, 'page' => $page, 'params' => $params,
                    'tableWindows' => ['hilosLogKeys' => $window],
                ], JSON_THROW_ON_ERROR));
                $this->master->drain();
            };
            $hostRequest = function () use (
                $useMaster, $hostRouter, $hostCluster, &$socketLink, &$socketWire, &$hostLink, &$hostWire, $serving,
            ): void {
                $useMaster($hostRouter, $hostCluster);
                if ($hostLink !== null) {
                    $this->feedPeerWire($hostLink, $hostWire, PeerTestSession::drainWriter($socketLink, $socketWire));
                    $serving->drain();
                }
            };
            $takeReply = static function () use (&$hostLink, &$hostWire): string {
                return $hostLink === null ? '' : PeerTestSession::drainWriter($hostLink, $hostWire);
            };
            $returnToSocket = function (string $reply) use ($useMaster, $socketRouter, $socketCluster, &$socketLink, &$socketWire): void {
                $useMaster($socketRouter, $socketCluster);
                if ($reply !== '') {
                    $this->feedPeerWire($socketLink, $socketWire, $reply);
                    $this->master->drain();
                }
            };
            $returnFull = function (string $reply) use ($returnToSocket, $client, $socket): array {
                $returnToSocket($reply);
                $client->write();
                $full = $this->unpackActionPageFrames($this->read($socket));
                self::assertSame(1, count(array_filter(
                    $full, static fn (array $frame): bool => $frame['type'] === SignalTypeConstants::PAGE_RESPONSE,
                )));
                return $full;
            };

            if ($freshSession) {
                [$keeper, $keeperSocket] = $this->connect(ClusterAcceptKey::compose('socket', str_repeat('b', ClusterAcceptKey::RANDOM_LENGTH)));
                $locations = $hostCluster->clientLocation();
                self::assertInstanceOf(ClusterClientLocation::class, $locations);
                $locations->applySnapshot('socket', [$client->acceptKey, $keeper->acceptKey]);
                $open($keeper, $window);
                $publishHosted($firstEntry);
                $this->advancePolicyRecovery();
                $hostRequest();
                $this->servePolicyWindowFull($first, $serving, $params, $window);
                $returnToSocket($takeReply());
                $keeper->write();
                self::assertContains(SignalTypeConstants::PAGE_RESPONSE, array_column(
                    $this->unpackActionPageFrames($this->read($keeperSocket)), 'type',
                ));
                $address = new AgentId($type, null);
                self::assertSame($firstEntry->pageMirrorGeneration, $socketPlacement->currentPageMirrorProof($address)?->generation);
                [$socketLink, $socketWire] = $this->replacePolicyWindowPeerSession($socketPeer, $socketLink, $socketWire, 'socket', $node);
                $useMaster($hostRouter, $hostCluster);
                [$hostLink, $hostWire] = $this->replacePolicyWindowPeerSession($hostPeer, $hostLink, $hostWire, $node, 'socket');
                $useMaster($socketRouter, $socketCluster);
                self::assertNull($socketPlacement->currentPageMirrorProof($address));
                self::assertTrue($order->equals($socketPlacement->confirmedWorkerOrder($type, $node)));
            }
            $open($client, $window);
            if (!$local && !$freshSession) {
                $publishHosted($firstEntry);
                $this->advancePolicyRecovery();
            }
            $active = $first;
            $reply = '';
            $legacy = $execution === 'legacy' || $execution === 'unchanged';
            $oldWorker = $execution === 'old' || ($freshSession && $legacy);
            $returnedBeforeRestart = $freshSession && !$publishFirst;
            if ($oldWorker) {
                $hostRequest();
                // The old execution takes its ordinary return position before stopping. The socket master reads it later.
                $this->servePolicyWindowFull($first, $serving, $params, $window);
                $reply = $this->policyWindowReply($takeReply(), $firstEntry->pageMirrorGeneration, $legacy);
                if ($returnedBeforeRestart) {
                    $full = $returnFull($reply);
                    self::assertNotContains(SignalConstants::PAGE_RESUBSCRIBE, array_column($full, 'type'));
                    self::assertSame([], $this->pending());
                }
            }
            if (!$local && $execution !== 'unchanged') {
                $useMaster($hostRouter, $hostCluster);
                $hostPlacement->beginInPlaceRestart($type, null);
                $workers->restartAgentHere($type, null, true);
                [$oldLink, $oldIpc] = $first;
                $oldLink->write();
                $oldIpc->read();
                $stop = $oldIpc->getNextMessage();
                self::assertInstanceOf(AgentStopDTO::class, $stop);
                $agents->restartDaemon = clone $prototype;
                $oldIpc->send(WorkerAgentStoppedDTO::forOrder($type, $stop->stopId));
                $oldIpc->write();
                $oldLink->read();
                new ReflectionProperty(WorkerClient::class, 'isRegistered')->setValue($oldLink, false);
                $active = $endpoints[] = $this->connectPolicyWindowWorker($workers, $agents, $client->acceptKey);
                self::assertSame($oldLink->getWorkerIndex(), $active[0]->getWorkerIndex());
                new ReflectionMethod(WorkerServer::class, 'advanceAgentsAwaitingStopReport')->invoke($workers);
                $this->confirmPolicyWindowWorker($active[0], $active[1], $type);
                self::assertSame($active[0], $agents->getAgent($type)?->getWorkerClient());
            }
            $current = $hostPlacement->hostedAgentsPicture()->agents[0];
            self::assertNotNull($current->pageMirrorGeneration);
            self::assertSame($local || $execution === 'unchanged', $firstEntry->pageMirrorGeneration === $current->pageMirrorGeneration);
            $publish = function () use (
                $useMaster, $socketRouter, $socketCluster, $local, $publishView, $publishHosted, $current, $socketPlacement,
            ): void {
                $useMaster($socketRouter, $socketCluster);
                if ($local) {
                    $publishView($socketPlacement, true, 2);
                } else {
                    $publishHosted($current);
                }
                $this->advancePolicyRecovery();
            };

            if (!$oldWorker) {
                $hostRequest();
                $this->servePolicyWindowFull($active, $serving, $params, $window, drain: !$local);
                $reply = $takeReply();
                if (!$local) {
                    $reply = $this->policyWindowReply($reply, $current->pageMirrorGeneration, $legacy);
                }
            }
            if ($publishFirst) {
                $publish();
            }
            if ($local) {
                $serving->drain();
            }
            if (!$returnedBeforeRestart) {
                $full = $returnFull($reply);
            }
            if (!$publishFirst) {
                self::assertNotContains(SignalConstants::PAGE_RESUBSCRIBE, array_column($full, 'type'));
                $this->advancePolicyRecovery();
                $client->write();
                self::assertSame([], $this->read($socket), 'The previously observed start cannot replace the worker that just answered.');
                $publish();
            }
            $this->advancePolicyRecovery();
            $client->write();
            $recover = $execution === 'old' || $execution === 'legacy';
            self::assertSame($recover ? [['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => ['page' => $page, 'params' => $params]]] : [],
                $this->read($socket));
            if ($recover) {
                $window['pageIndex'] = 1;
                $open($client, $window);
                if ($execution === 'old') {
                    $opening = $client->pageOpeningId($page);
                    foreach (array_map(PeerDTO::fromWire(...), explode("\n", trim($reply))) as $repeat) {
                        if ($repeat instanceof PeerClientSignalDTO
                            && $repeat->signal->signalName->getName() === SignalConstants::DELIVERY_COMPLETE) {
                            $socketPeer->onClientSignalReceived($socketLink, $repeat);
                        }
                    }
                    self::assertTrue($client->isDeliveryPending($page, $opening));
                    self::assertNull($socketRouter->pageSubscription($client->acceptKey)?->mirrorBasis());
                }
                $hostRequest();
                $this->servePolicyWindowFull($active, $serving, $params, $window);
                $returnToSocket($this->policyWindowReply($takeReply(), $current->pageMirrorGeneration, false));
                $client->write();
                $frames = $this->unpackActionPageFrames($this->read($socket));
                $full = array_values(array_filter($frames, static fn (array $frame): bool => $frame['type'] === SignalTypeConstants::PAGE_RESPONSE));
                self::assertCount(1, $full);
                self::assertSame(['b'], array_column($full[0]['data']['payload']['windows']['hilosLogKeys']['rows'], 'rowKey'));
            }
            $publish();
            $client->write();
            self::assertSame([], $this->read($socket), 'Repeated confirmation leaves the current FULL in place.');

            $useMaster($hostRouter, $hostCluster);
            $this->servePolicyWindowChange($active, $serving, $client->acceptKey, $recover ? 'b' : 'd');
            $returnToSocket($takeReply());
            $client->write();
            $frames = $this->unpackActionPageFrames($this->read($socket));
            self::assertSame([SignalTypeConstants::TABLE_VIEWPORT_DELTA], array_column($frames, 'type'));
            self::assertSame('Fresh match', $frames[0]['data']['row']['slots']['logs']['label']);
            self::assertSame([], $this->pending());
        } finally {
            $useMaster($socketRouter, $socketCluster);
            new ReflectionMethod(DaemonManager::class, 'detachPageMirrorReader')->invoke($this->master);
            foreach ($endpoints as [$link, $ipc]) {
                $ipc->close();
                $link->close();
            }
            $hostLink?->close();
            if ($hostWire !== null) {
                socket_close($hostWire);
            }
            $socketLink->close();
            socket_close($socketWire);
            Hilos::$cluster = $previousCluster;
            $app->setValue(null, $previousApp);
        }
    }

    /** @return array{PeerLink, Socket} Fresh numbered session on the same pair of masters */
    private function replacePolicyWindowPeerSession(PeerServer $peer, PeerLink $link, Socket $wire, string $local, string $remote): array
    {
        $previous = $link->nodeSession();
        $previous->session->end(PeerSessionEndReason::Left);
        $previous->detachFrom($link);
        $link->close();
        socket_close($wire);
        [, $replacement, $input] = $this->connectPeer($local, $remote, $peer, logicalSession: true, sessionId: '0000000000000002');
        self::assertNotSame($previous, $replacement->nodeSession());
        return [$replacement, $input];
    }

    /**
     * @return array{WorkerClient, WorkerDaemonClient, DeliveryFlowWorker, SignalRouter,
     *     DeliveryRestoredWindowBrowser, DeliveryRestoredWindowTables, DeliveryRestoredWindowTable} One serving IPC and its worker
     */
    private function connectPolicyWindowWorker(DeliveryFlowWorkerServer $server, DeliveryFlowAgentManagerDaemon $agents, string $acceptKey): array
    {
        [$link, $socket] = $this->connectSharedWorker($server, $agents);
        new ReflectionProperty(WorkerClient::class, 'isRegistered')->setValue($link, true);
        $ipc = new WorkerDaemonClient();
        new ReflectionProperty(AbstractSocket::class, 'socket')->setValue($ipc, $socket);
        new ReflectionProperty(WorkerDaemonClient::class, 'state')->setValue($ipc, DaemonConnectionState::CONNECTED);

        $masterRouter = Hilos::$sr;
        $worker = new DeliveryFlowWorker(new PageSignalRouter(new DeliveryFlowFactory(new DeliveryFlowAgent()), new ActionRouteConfig()));
        $router = Hilos::$sr;
        Hilos::$sr = $masterRouter;
        $browser = new DeliveryRestoredWindowBrowser();
        $table = new DeliveryRestoredWindowTable($acceptKey);
        $tables = new DeliveryRestoredWindowTables($table);
        $tables->configure();
        new ReflectionProperty(WorkerManager::class, 'daemonClient')->setValue($worker, $ipc);

        return [$link, $ipc, $worker, $router, $browser, $tables, $table];
    }

    private function confirmPolicyWindowWorker(WorkerClient $link, WorkerDaemonClient $ipc, string $type): void
    {
        $link->write();
        $ipc->read();
        $start = $ipc->getNextMessage();
        self::assertInstanceOf(AgentStartDTO::class, $start);
        $ipc->send(new WorkerAgentStartedDTO($type, $type, null));
        $ipc->write();
        $link->read();
    }

    private function servePolicyWindowFull(array $endpoint, DeliveryFlowMaster $master, array $params, array $window, bool $drain = true): void
    {
        [$link, $ipc] = $endpoint;
        $link->write();
        $ipc->read();
        $request = $ipc->getNextMessage();
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $request);
        self::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $request->signal->data);
        self::assertSame($params, $request->signal->data->params);
        self::assertSame(['hilosLogKeys' => $window], array_map(
            static fn (TableWindowDescriptorDTO $descriptor): array => $descriptor->toArray(), $request->signal->data->tableWindows,
        ));
        $this->policyWindowWorkerTurn($endpoint, static fn (DeliveryFlowWorker $worker) => $worker->handleDaemonMessage($request));
        if ($drain) {
            $master->drain();
        }
    }

    private function servePolicyWindowChange(array $endpoint, DeliveryFlowMaster $master, string $acceptKey, string $rowKey): void
    {
        $this->policyWindowWorkerTurn($endpoint, static function (
            DeliveryFlowWorker $worker, DeliveryRestoredWindowBrowser $browser, DeliveryRestoredWindowTable $table,
        ) use ($acceptKey, $rowKey): void {
            $row = ['id' => $rowKey, 'class' => 'agent', 'label' => 'Fresh match'];
            $other = ['id' => $rowKey === 'b' ? 'd' : 'b', 'class' => 'agent', 'label' => 'match'];
            $table->duringQuery = static fn (): array => [$row, $other];
            $mutation = new TableRowMutationDTO(TableMutationType::Update, $rowKey, $table->makeRow($row));
            $browser->publishTableMutations(DeliveryFlowPage::PAGE, $acceptKey, 'hilosLogKeys', static fn (): array => [$mutation]);
            self::assertSame([], $browser->flushToSignalRouter());
        });
        $master->drain();
    }

    private function policyWindowWorkerTurn(array $endpoint, Closure $handle): void
    {
        [$link, $ipc, $worker, $router, $browser, $tables, $table] = $endpoint;
        [$masterRouter, $masterBrowser, $masterTables] = [Hilos::$sr, Hilos::$browser, Hilos::$table];
        try {
            [Hilos::$sr, Hilos::$browser, Hilos::$table] = [$router, $browser, $tables];
            $handle($worker, $browser, $table);
            new ReflectionMethod(WorkerManager::class, 'dispatchQueuedSignalsToDaemon')->invoke($worker);
            $ipc->write();
            self::assertFalse($ipc->hasPendingWrite());
        } finally {
            [Hilos::$sr, Hilos::$browser, Hilos::$table] = [$masterRouter, $masterBrowser, $masterTables];
        }
        $link->read();
    }

    private function policyWindowReply(string $wire, string $generation, bool $legacy): string
    {
        $lines = explode("\n", $wire);
        $completions = 0;
        foreach ($lines as &$line) {
            if ($line === '') {
                continue;
            }
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerClientSignalDTO && $frame->signal->signalName->getName() === SignalConstants::DELIVERY_COMPLETE) {
                self::assertSame($generation, $frame->pageMirrorGeneration);
                ++$completions;
                if ($legacy) {
                    $payload = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                    unset($payload[PeerClientSignalDTO::FIELD_PAGE_MIRROR_GENERATION]);
                    $line = json_encode($payload, JSON_THROW_ON_ERROR);
                }
            }
        }
        self::assertSame(1, $completions);
        return implode("\n", $lines);
    }

    public function testPublishedPolicyStartVisitsBothAddressesWithinTheSharedBudgetAndContinuesAfterRebind(): void
    {
        $previousApp = Hilos::appClass();
        $previousCluster = Hilos::$cluster;
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $app->setValue(null, DeliveryFlowPlacementHilos::class);
        Hilos::$cluster = null;
        [$peer, $link, $reader] = $this->connectPeer('viewer', 'socket');
        try {
            for ($count = 0; $count < 65; ++$count) {
                $this->completePolicyOpening();
            }
            [$merged, $mergedSocket] = $this->completePolicyOpening(['sort' => 'initial']);
            Hilos::$sr->subscribeToPage('delivery', new WebSocketPageSubscribeSignalDTO($merged->acceptKey, 'delivery', ['sort' => 'initial']));
            [$reopened, $reopenedSocket] = $this->completePolicyOpening();
            [$closed] = $this->completePolicyOpening();
            [$reidentified, $reidentifiedSocket] = $this->completePolicyOpening();
            [$neighbor, $neighborSocket] = $this->completePolicyOpening();
            $type = DeliveryFlowAgent::AGENT_TYPE;
            Hilos::$sr->bindPageAgent($neighbor->acceptKey, 'delivery', $type, 'second');
            $this->bindPolicyBrowserPlacement($peer, 'second');
            $loop = new ReflectionProperty(DaemonManager::class, 'eventLoop');
            $loop->getValue($this->master)->runOnce();
            self::assertNull($neighbor->pageOpeningRecovery('delivery'));

            $visits = [];
            $this->server->onClientLookup = static function (string $acceptKey) use (&$visits): void {
                $visits[] = $acceptKey;
            };
            $this->advancePolicyRecovery();
            $this->server->onClientLookup = null;
            self::assertContains($neighbor->acceptKey, $visits);
            self::assertLessThanOrEqual(64, count($visits));
            self::assertNotContains($merged->acceptKey, $visits);
            $neighbor->write();
            self::assertSame([SignalConstants::PAGE_RESUBSCRIBE], array_column($this->read($neighborSocket), 'type'));

            Hilos::$sr->updatePageSubscription('delivery', new WebSocketPageUpdateSubscriptionSignalDTO(
                $merged->acceptKey, 'delivery', ['sort' => 'merged'],
            ));
            $this->subscribe($reopened);
            $closed->close();
            $this->browser->identities[$reidentified->acceptKey] = ConnectionIdentity::resolved(42);

            $ready = new ReflectionProperty(DaemonManager::class, 'policyPageWork')->getValue($this->master);
            new ReflectionMethod(DaemonManager::class, 'detachPageMirrorReader')->invoke($this->master);
            self::assertTrue($ready->isClosed());
            $loop->setValue($this->master, new EventLoop());
            new ReflectionMethod(DaemonManager::class, 'bindPageMirrorReader')->invoke($this->master);
            self::assertTrue($loop->getValue($this->master)->hasReadyWork());
            $this->advancePolicyRecovery();
            $merged->write();
            $reopened->write();
            $reidentified->write();
            $neighbor->write();
            self::assertSame([['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => ['page' => 'delivery', 'params' => ['sort' => 'merged']]]],
                $this->read($mergedSocket));
            self::assertSame([], $this->read($reopenedSocket));
            self::assertSame([], $this->read($reidentifiedSocket));
            self::assertSame([], $this->read($neighborSocket));
        } finally {
            $this->server->onClientLookup = null;
            new ReflectionMethod(DaemonManager::class, 'detachPageMirrorReader')->invoke($this->master);
            $link->close();
            socket_close($reader);
            Hilos::$cluster = $previousCluster;
            $app->setValue(null, $previousApp);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testPublishedPolicyStartSharesTheOpeningWithFrozenOrdinaryAttempts(bool $returned): void
    {
        $previousApp = Hilos::appClass();
        $previousCluster = Hilos::$cluster;
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $app->setValue(null, DeliveryFlowPlacementHilos::class);
        Hilos::$cluster = null;
        [$peer, $link, $reader] = $this->connectPeer('viewer', 'socket');
        try {
            [$client, $socket] = $this->completePolicyOpening(['sort' => 'initial']);
            $update = $this->acceptUpdate($client, ['filter' => 'accepted']);
            Hilos::$sr->queueSignalEnvelope($update);
            $this->master->drain();
            $token = $update->data->deliveryId;
            $dispatcher = SignalDispatcherFixture::owner($this->master);
            $pages = $dispatcher->pendingPageIndex();
            $dispatcher->recordPendingPageDelivery(new PendingPageDelivery(
                $client->acceptKey, 'delivery', $token, $update->data->params, DeliveryFlowAgent::AGENT_TYPE, 'previous',
            ));
            $boundary = $pages->holdNodeRecovery('previous');
            $this->bindPolicyBrowserPlacement($peer);
            $this->advancePolicyRecovery();
            $recovery = $client->pageOpeningRecovery('delivery');
            self::assertNotNull($recovery?->policy);
            self::assertFalse($recovery->enqueued);

            if ($returned) {
                new ReflectionMethod(DaemonManager::class, 'acceptTerminalPageRecovery')->invokeArgs($this->master, [
                    SignalDispatcherFixture::direct($update), $client, 'delivery', $update->data->params, $token, 'localLoss' => true,
                ]);
            } else {
                $this->deliver($this->ordinaryPeerPageCompletion($client->acceptKey, $token), $client);
            }
            $pages->releaseNodeRecovery('previous', $boundary);
            new ReflectionMethod(DaemonManager::class, 'recoverPendingPageDeliveries')->invoke($this->master);
            $this->master->drain();
            self::assertSame($recovery, $client->pageOpeningRecovery('delivery'));
            self::assertTrue($recovery->enqueued);
            $freezeAtWrite = $pages->holdNodeRecovery('previous');
            $client->write();
            self::assertSame([], $this->read($socket));
            self::assertFalse($recovery->started);
            $this->master->drain();
            $pages->releaseNodeRecovery('previous', $freezeAtWrite);
            new ReflectionMethod(DaemonManager::class, 'recoverPendingPageDeliveries')->invoke($this->master);
            $this->master->drain();
            if (!$returned) {
                self::assertNotNull($recovery->policy);
                self::assertSame($recovery->policy, $recovery->readySource($pages, $client)[0]);
            }
            $client->write();
            self::assertSame([['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => [
                'page' => 'delivery', 'params' => ['sort' => 'initial', 'filter' => 'accepted'],
            ]]], $this->read($socket));
            self::assertTrue($recovery->started);
            self::assertNull($recovery->policy);
            self::assertNull($recovery->currentAction());
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachPageMirrorReader')->invoke($this->master);
            $link->close();
            socket_close($reader);
            Hilos::$cluster = $previousCluster;
            $app->setValue(null, $previousApp);
        }
    }

    /**
     * @param array<string, mixed> $params Original full page address
     * @return array{DeliveryFlowClient, Socket} Socket whose request and master ledger have completed
     */
    private function completePolicyOpening(array $params = []): array
    {
        [$client, $socket] = $this->connect();
        $request = $this->subscribe($client, params: $params);
        $this->deliver($this->ordinaryPeerPageCompletion($client->acceptKey, $request->data->deliveryId), $client);
        return [$client, $socket];
    }

    /**
     * @param ClusterPlacement $placement Location of the original and replacement local execution
     * @param PlacementId $order Assignment retained by placement during the cold start
     */
    private function publishColdPolicyStart(ClusterPlacement $placement, PlacementId $order): void
    {
        $type = DeliveryFlowAgent::AGENT_TYPE;
        $placement->suspendLocalPlacement($type, $order);
        $placement->noteAgentStarted($type, null, placementId: $order, execution: $this->createStub(AgentDaemonInterface::class));
    }

    /**
     * @param PeerServer $peer Socket master's source of placement facts
     * @param ?string $secondIndex Optional second placement address sharing the socket master
     * @param bool $modern Whether the local publisher proves the specific worker execution
     * @return ClusterPlacement Follower with a local POLICY start and a confirmed view
     */
    private function bindPolicyBrowserPlacement(PeerServer $peer, ?string $secondIndex = null, bool $modern = false): ClusterPlacement
    {
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerLeadership(new SnapshotTestLeadership('socket', 1));
        $type = DeliveryFlowAgent::AGENT_TYPE;
        $order = new PlacementId('socket', 1, 1);
        $placement = $this->mountHandoffPlacement('viewer', $type, null, $order);
        if ($modern) {
            $this->publishColdPolicyStart($placement, $order);
        }
        if ($secondIndex === null) {
            $this->announceHandoffPlacement($placement, $type, 'viewer', 1, index: null);
        } else {
            $second = new PlacementId('socket', 1, 2);
            PlaceRequestFixture::receive($placement, 'socket', new PeerPlaceAgentDTO($type, $secondIndex, $second));
            $placement->noteAgentStarted($type, $secondIndex, placementId: $second);
            PlacementTopicsFixture::receiveView($placement, 'socket', new PlacementView(
                'socket', ['viewer' => [new PeerPlacedAgentEntry($type, null), new PeerPlacedAgentEntry($type, $secondIndex)]],
                new PlacementSnapshot('socket', 1, 2, [
                    new PlacementRecord($type, null, 'viewer', PlacementState::Started, placementId: $order, workerStarted: true),
                    new PlacementRecord($type, $secondIndex, 'viewer', PlacementState::Started, placementId: $second, workerStarted: true),
                ]),
            ));
        }
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($peer, $placement);
        $this->master->registerServer($peer);
        new ReflectionMethod(DaemonManager::class, 'bindPageMirrorReader')->invoke($this->master);
        return $placement;
    }

    /** @param bool $prepare Whether to drain the queued preparation after the guarded master duty */
    private function advancePolicyRecovery(bool $prepare = true): void
    {
        $loop = new ReflectionProperty(DaemonManager::class, 'eventLoop')->getValue($this->master);
        $loop->runOnce();
        new ReflectionMethod(DaemonManager::class, 'dispatchPolicyPageRecovery')->invoke($this->master);
        if ($prepare) {
            $this->master->drain();
        }
    }

    public function testCompletedPolicyPageResubscribesThroughTheConfirmedWorker(): void
    {
        $type = DeliveryFlowAgent::AGENT_TYPE;
        $page = DeliveryFlowPage::PAGE;
        $origin = 'host-a';
        $successor = 'host-b';
        $initialOrder = new PlacementId('leader', 1, 1);
        $nextOrder = new PlacementId('leader', 1, 2);
        $previousApp = Hilos::appClass();
        $previousCluster = Hilos::$cluster;
        $socketRouter = Hilos::$sr;
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $app->setValue(null, DeliveryPolicyWindowHilos::class);
        [$client, $socket] = $this->connect(ClusterAcceptKey::compose('socket', str_repeat('a', ClusterAcceptKey::RANDOM_LENGTH)));
        Hilos::$cluster = $socketCluster = new ClusterContext();
        $socketCluster->registerLeadership(new SnapshotTestLeadership('leader', 1));
        $socketCluster->registerClientSignalSink($this->master);
        $placement = new ClusterPlacement('socket', $this->createStub(PlacementMesh::class), $this->createStub(PlacementExecutor::class));
        $socketCluster->registerPlacement($placement);
        $socketCluster->registerWorkerPlacement($placement);
        [$peer, $socketLink, $outgoing] = $this->connectPeer('socket', $origin, logicalSession: true);
        $links = [[$socketLink, $outgoing]];
        $hosts = [];
        try {
            $view = PlacementTopicsFixture::forPlacement($placement);
            $peer->registerHostedAgentsTopic($placement);
            new ReflectionProperty(PeerServer::class, 'placement')->setValue($peer, $placement);
            $this->master->registerServer($peer);
            new ReflectionMethod(DaemonManager::class, 'bindPageMirrorReader')->invoke($this->master);

            foreach ([$origin, $successor] as $node) {
                [$toHost, $hostInput] = [$socketLink, $outgoing];
                if ($node !== $origin) {
                    [, $toHost, $hostInput] = $this->connectPeer('socket', $node, $peer, logicalSession: true);
                    $links[] = [$toHost, $hostInput];
                }
                [$inbound, $fromHost, $hostOutput] = $this->connectPeer($node, 'socket', logicalSession: true);
                $links[] = [$fromHost, $hostOutput];
                $serving = new DeliveryFlowMaster();
                $workerServer = new DeliveryFlowWorkerServer($serving->getAgentManagerDaemon());
                $serving->registerServer($workerServer);
                $serving->registerServer($inbound);
                $hostCluster = new ClusterContext();
                $this->registerPagePeer($hostCluster, $serving, $node, $client->acceptKey);
                $hosts[$node] = [$serving, $workerServer, Hilos::$sr, $hostCluster, $toHost, $hostInput, $fromHost, $hostOutput];
            }
            Hilos::$sr = $socketRouter;
            $publishView = static function (string $node, PlacementId $order, int $revision) use ($placement, $type, $view): void {
                PlacementTopicsFixture::receiveView($placement, $order->leaderNodeId, new PlacementView(
                    $order->leaderNodeId, [$node => [new PeerPlacedAgentEntry($type, null)]],
                    new PlacementSnapshot($order->leaderNodeId, $order->term, $revision, [
                        new PlacementRecord($type, null, $node, PlacementState::Started, placementId: $order, workerStarted: true),
                    ]),
                ));
            };
            $hostedCopy = static fn (string $node) => new ReflectionMethod(PeerServer::class, 'placementTopicSession')->invoke(
                $peer, $peer->pageDeliverySession($node), PeerTopicName::HostedAgents,
            );
            $publishStart = static function (string $node, PlacementId $order, string $generation) use (
                $hostedCopy, $type,
            ): PeerTopicSnapshotDTO {
                $copy = $hostedCopy($node);
                $frame = PeerDTO::fromWire(new PeerTopicSnapshotDTO(
                    PeerTopicName::HostedAgents,
                    $copy->copyVersion() + 1,
                    new HostedAgentsPicture([new PeerPlacedAgentEntry($type, null, $order, PlacementState::Started, true, $generation)], null),
                )->toJson());
                self::assertInstanceOf(PeerTopicSnapshotDTO::class, $frame);
                $copy->receive($frame);
                return $frame;
            };

            $publishView($origin, $initialOrder, 1);
            $publishStart($origin, $initialOrder, str_repeat('a', 32));
            $address = new AgentId($type);
            $original = $placement->currentPageMirrorProof($address);
            self::assertNotNull($original?->generation);
            $params = ['sort' => 'initial'];
            $window = [
                'limit' => 1,
                'pageIndex' => 0,
                'filter' => ['search' => 'match', 'class' => 'agent'],
                'sort' => [['field' => 'id', 'direction' => 'desc']],
                'rendered' => ['id', 'class', 'label'],
            ];
            $open = function (array $params, array $window) use ($client, $page): void {
                $client->acceptJson(json_encode([
                    'type' => SignalTypeConstants::PAGE_SUBSCRIBE, 'page' => $page, 'params' => $params,
                    'tableWindows' => ['hilosLogKeys' => $window],
                ], JSON_THROW_ON_ERROR));
                $this->master->drain();
            };
            $receiveAtHost = function (string $node) use ($hosts): DaemonAgentMessageDTO {
                [$serving, $workerServer, $router, $cluster, $toHost, $hostInput, $fromHost, $hostOutput] = $hosts[$node];
                Hilos::$sr = $router;
                Hilos::$cluster = $cluster;
                $this->feedPeerWire($fromHost, $hostOutput, PeerTestSession::drainWriter($toHost, $hostInput));
                $serving->drain();
                self::assertCount(1, $workerServer->requests);
                return array_pop($workerServer->requests);
            };
            $serve = function (string $node, array $params, array $window, bool $live) use (
                $client, $socket, $hosts, $page, $receiveAtHost, $socketRouter, $socketCluster,
            ): void {
                $request = $receiveAtHost($node);
                self::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $request->signal->data);
                self::assertSame($params, $request->signal->data->params);
                self::assertSame(['hilosLogKeys' => $window], array_map(
                    static fn (TableWindowDescriptorDTO $descriptor): array => $descriptor->toArray(), $request->signal->data->tableWindows,
                ));
                [$answer, $change] = $this->runPolicyWindowWorker($request, $client->acceptKey, $live);
                [$serving, , $router, $cluster, $toHost, $hostInput, $fromHost, $hostOutput] = $hosts[$node];
                $deliver = function (array $signals) use (
                    $serving, $router, $cluster, $toHost, $hostInput, $fromHost, $hostOutput, $socketRouter, $socketCluster,
                ): void {
                    Hilos::$sr = $router;
                    Hilos::$cluster = $cluster;
                    foreach ($signals as $signal) {
                        $this->queueServingWorkerReply($serving, $signal);
                    }
                    $bytes = PeerTestSession::drainWriter($fromHost, $hostOutput);
                    Hilos::$sr = $socketRouter;
                    Hilos::$cluster = $socketCluster;
                    $this->feedPeerWire($toHost, $hostInput, $bytes);
                    $this->master->drain();
                };
                $deliver($answer);
                $client->write();
                $packet = $this->read($socket);
                self::assertSame([SignalTypeConstants::SIGNAL_BATCH], array_column($packet, 'type'));
                $frames = $this->unpackActionPageFrames($packet);
                self::assertSame(
                    [SignalTypeConstants::RT_STALENESS, 'own_state', SignalTypeConstants::PAGE_RESPONSE, 'after_response'],
                    array_column($frames, 'type'),
                );
                self::assertSame($page, $frames[2]['data']['page']);
                $rendered = $frames[2]['data']['payload']['windows']['hilosLogKeys'];
                self::assertSame($window['limit'], $rendered['limit']);
                self::assertSame($live ? ['b'] : ['d'], array_column($rendered['rows'], 'rowKey'));
                self::assertSame([], $this->pending());
                if ($live) {
                    $deliver($change);
                    $client->write();
                    $frames = $this->unpackActionPageFrames($this->read($socket));
                    self::assertSame([SignalTypeConstants::TABLE_VIEWPORT_DELTA], array_column($frames, 'type'));
                    self::assertSame('Fresh match', $frames[0]['data']['row']['slots']['logs']['label']);
                }
            };
            $open($params, $window);
            $serve($origin, $params, $window, false);
            self::assertSame($original->generation, $socketRouter->pageSubscription($client->acceptKey)?->mirrorBasis()?->generation);
            $this->advancePolicyRecovery();
            $client->write();
            self::assertSame([], $this->read($socket));

            $update = $this->acceptUpdate($client, ['filter' => 'new']);
            $socketRouter->queueSignalEnvelope($update);
            $this->master->drain();
            $deliveredUpdate = $receiveAtHost($origin);
            self::assertInstanceOf(WebSocketPageUpdateSubscriptionSignalDTO::class, $deliveredUpdate->signal->data);
            self::assertSame($update->data->deliveryId, $deliveredUpdate->signal->data->deliveryId);
            Hilos::$sr = $socketRouter;
            Hilos::$cluster = $socketCluster;
            self::assertTrue($client->isDeliveryPending($page, $update->data->deliveryId));
            $params['filter'] = 'new';
            $publishView($successor, $nextOrder, 2);
            $this->advancePolicyRecovery();
            $client->write();
            self::assertSame([], $this->read($socket), 'The placement view alone cannot recover the opening.');
            $start = $publishStart($successor, $nextOrder, str_repeat('b', 32));
            $replacement = $placement->currentPageMirrorProof($address);
            self::assertTrue($replacement?->replaces($original));
            self::assertFalse($replacement->order->equals($original->order));
            $this->advancePolicyRecovery();
            $client->write();
            self::assertSame([['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => ['page' => $page, 'params' => $params]]], $this->read($socket));
            self::assertFalse($client->isDeliveryPending($page, $update->data->deliveryId));

            $window['pageIndex'] = 1;
            $open($params, $window);
            self::assertCount(1, $this->pending()[$client->acceptKey]);
            $hostedCopy($successor)->receive($start);
            $this->advancePolicyRecovery();
            $client->write();
            self::assertSame([], $this->read($socket), 'The new FULL is still awaiting its worker.');
            $serve($successor, $params, $window, true);
            self::assertSame($replacement->generation, $socketRouter->pageSubscription($client->acceptKey)?->mirrorBasis()?->generation);
            $this->advancePolicyRecovery();
            $client->write();
            self::assertSame([], $this->read($socket));
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachPageMirrorReader')->invoke($this->master);
            foreach ($links as [$link, $reader]) {
                $link->close();
                socket_close($reader);
            }
            Hilos::$sr = $socketRouter;
            Hilos::$cluster = $previousCluster;
            $app->setValue(null, $previousApp);
        }
    }

    /**
     * @param DaemonAgentMessageDTO $request Ordinary request delivered to the worker
     * @param string $acceptKey Originating browser
     * @param bool $publishChange Whether to publish a change after the full answer
     * @return array{list<SignalDTO>, list<SignalDTO>} Full answer and following change drained from the worker IPC
     */
    private function runPolicyWindowWorker(DaemonAgentMessageDTO $request, string $acceptKey, bool $publishChange): array
    {
        $previousRouter = Hilos::$sr;
        $previousBrowser = Hilos::$browser;
        $previousTables = Hilos::$table;
        $factory = new DeliveryFlowFactory(new DeliveryFlowAgent());
        $worker = new DeliveryFlowWorker(new PageSignalRouter($factory, new ActionRouteConfig()));
        Hilos::$browser = $browser = new DeliveryRestoredWindowBrowser();
        $table = new DeliveryRestoredWindowTable($acceptKey);
        Hilos::$table = new DeliveryRestoredWindowTables($table);
        Hilos::$table->configure();
        [$daemon, $reader] = $this->attachWorkerIpc($worker);
        try {
            $worker->handleDaemonMessage($request);
            $answer = $this->drainWorkerSignals($worker, $daemon, $reader);
            self::assertNotNull(Hilos::$sr->pageSubscription($acceptKey));
            if (!$publishChange) {
                return [$answer, []];
            }
            $row = ['id' => 'b', 'class' => 'agent', 'label' => 'Fresh match'];
            $table->duringQuery = static fn (): array => [$row, ['id' => 'd', 'class' => 'agent', 'label' => 'match']];
            $mutation = new TableRowMutationDTO(TableMutationType::Update, 'b', $table->makeRow($row));
            $browser->publishTableMutations(DeliveryFlowPage::PAGE, $acceptKey, 'hilosLogKeys', static fn (): array => [$mutation]);
            self::assertSame([], $browser->flushToSignalRouter());
            return [$answer, $this->drainWorkerSignals($worker, $daemon, $reader)];
        } finally {
            $daemon->close();
            socket_close($reader);
            Hilos::$sr = $previousRouter;
            Hilos::$browser = $previousBrowser;
            Hilos::$table = $previousTables;
        }
    }

    /** @return iterable<string, array{string, bool}> Restart outcome and whether the first KEEP meets an already stale copy */
    public static function policyRestartOutcomes(): iterable
    {
        yield 'same link confirms the start' => ['started', false];
        yield 'identity changes before the worker starts' => ['changed', false];
        yield 'fresh stop gap owes the new price' => ['gap-started', false];
        yield 'fresh stop gap ends on identity change' => ['gap-changed', false];
        yield 'fresh stop gap ends on placement revocation' => ['gap-revoked', false];
        yield 'fresh stop gap ends when the placement starts on another worker' => ['gap-reseated', false];
        yield 'fresh stop gap ends on failed start' => ['gap-failed', false];
        yield 'fresh stop gap debt stays with the replaced delivery' => ['gap-superseded', false];
        yield 'accepted patch after RT confirmation changes the params of the owed whole' => ['stale-merged', true];
        yield 'empty patch after RT confirmation preserves the owed whole' => ['stale-merged-empty', true];
        yield 'a merged recovery and its buffered product fact share one whole' => ['stale-merged-with-fact', false];
        yield 'leave after RT confirmation drops the queued recovery' => ['stale-left-after-confirmation', true];

        foreach ([
            'stale' => 'the snapshot confirms the same identity',
            'stale-owner' => 'the snapshot confirms another owner',
            'stale-session' => 'the snapshot confirms another session of the same owner',
            'stale-deleted' => 'the snapshot confirms the connection was deleted',
            'stale-pending' => 'a pending session needs a later RT update',
            'stale-released' => 'exact release ends the mirror before recovery',
            'stale-closed' => 'socket close ends the mirror before recovery',
            'stale-superseded' => 'late release and snapshot leave the newer mirror intact',
            'left-before-start' => 'a socket leaving before start falls out of the live roster',
            'failed' => 'worker factory refuses the start',
            'unavailable' => 'old worker can no longer take the agent',
            'revoked' => 'placement is revoked while stopping',
            'released' => 'exact release reaches the original IPC during the wait',
        ] as $outcome => $description) {
            yield 'stale before KEEP, ' . $description => [$outcome, true];
            yield 'stale after KEEP, ' . $description => [$outcome, false];
        }
    }

    /**
     * @param string $outcome How the same-link POLICY restart or the original subscription ends
     * @param bool $staleBeforeKeep Whether the worker's first KEEP arrives after the RT apply refusal
     */
    #[DataProvider('policyRestartOutcomes')]
    public function testCompletedPageReceivesProductChangesAfterPolicyRestartOnTheSameLink(string $outcome, bool $staleBeforeKeep): void
    {
        $priceInStopGap = str_starts_with($outcome, 'gap-');
        if ($priceInStopGap) {
            $outcome = substr($outcome, strlen('gap-'));
        }
        $hasNeighborProductReader = $priceInStopGap && $outcome === 'reseated';
        $merge = str_starts_with($outcome, 'stale-merged');
        $leave = $outcome === 'stale-left-after-confirmation';
        $superseded = in_array($outcome, ['superseded', 'stale-superseded'], true);
        $previousRt = Hilos::$rt;
        $previousDb = Hilos::$db;
        $previousCluster = Hilos::$cluster;
        $masterRouter = Hilos::$sr;
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $app->setValue(null, $priceInStopGap ? DeliveryFlowProductHilos::class : DeliveryFlowRelayHilos::class);
        Hilos::$cluster = null;
        $interests = new ReflectionProperty(SourceInterestRegistry::class, 'byConsumer');
        $states = new ReflectionProperty(SourceInterestRegistry::class, 'states');
        $previousInterests = $interests->getValue();
        $previousStates = $states->getValue();
        $interests->setValue(null, []);
        $states->setValue(null, []);
        [$client, $socket] = $this->connect();
        $acceptKey = $client->acceptKey;
        $page = PerInstancePublicIdentityPage::PAGE;
        $old = new PerInstanceIdentityTestAgent('7');
        $replacement = new PerInstanceIdentityTestAgent('7');
        $price = 1200;
        $worker = new PerInstanceIdentityTestWorker(2, $old);
        $worker->startAgent = static fn (): AgentInterface => $replacement;
        $stopped = false;
        $old->onStopping = static function () use (&$stopped): void {
            $stopped = true;
        };

        Hilos::$sr = $masterRouter;
        $masterRt = $this->restartHandoffRuntime($acceptKey);
        Hilos::$rt = $masterRt;
        Hilos::$browser = new class extends BrowserContext {
            protected function observesOwnPageChange(string $page, string $acceptKey, SourceChange $change): bool
            {
                return $page === PerInstancePublicIdentityPage::PAGE && $change->sourceKey === 'products';
            }

            protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
            {
                $connection = Hilos::$rt->connectionsRegistry()[$acceptKey] ?? null;

                return $connection === null ? ConnectionIdentity::pending() : ConnectionIdentity::resolved($connection->userId);
            }
        };
        Hilos::$browser->bindPageResender($worker);
        $worker->pageRouterFor = static function (AgentInterface $agent) use (&$price): PageSignalRouter {
            return new PageSignalRouter(new class ($agent, static function () use (&$price): int {
                return $price;
            }) extends AbstractPageFactory {
                public function __construct(AbstractAgent $agent, private readonly Closure $price)
                {
                    parent::__construct($agent);
                }

                public function hasPage(string $pageName): bool
                {
                    return $pageName === PerInstancePublicIdentityPage::PAGE;
                }

                protected function createPage(string $pageName): AbstractPage
                {
                    return new class ($this->agent, $this->price) extends AbstractPage {
                        public const string PAGE = PerInstancePublicIdentityPage::PAGE;

                        public function __construct(AbstractAgent $agent, private readonly Closure $price)
                        {
                            parent::__construct($agent);
                        }

                        protected function buildPagePayload(string $acceptKey, PageRouteParams $params): PagePayload
                        {
                            return new PagePayload(data: ['price' => ($this->price)(), 'params' => $params->toArray()]);
                        }
                    };
                }
            }, new ActionRouteConfig());
        };

        $agents = new ReflectionProperty(DaemonManager::class, 'agentManagerDaemon')->getValue($this->master);
        $server = new DeliveryFlowWorkerServer($agents);
        $server->setLiveConnectionRoster($this->master);
        [$link, $reader] = $this->connectSharedWorker($server, $agents, $old);
        new ReflectionProperty(WorkerClient::class, 'isRegistered')->setValue($link, true);
        $daemon = new WorkerDaemonClient();
        new ReflectionProperty(AbstractSocket::class, 'socket')->setValue($daemon, $reader);
        new ReflectionProperty(WorkerDaemonClient::class, 'state')->setValue($daemon, DaemonConnectionState::CONNECTED);
        $otherLink = null;
        $otherDaemon = null;
        $keepPlacement = null;
        $keepPeerLink = null;
        $keepPeerReader = null;
        try {
            if ($priceInStopGap && $outcome === 'started') {
                [$keepPeer, $keepPeerLink, $keepPeerReader] = $this->connectPeer('socket', 'leader');
                Hilos::$cluster = new ClusterContext();
                $order = new PlacementId('leader', 1, 1);
                Hilos::$cluster->registerLeadership(new SnapshotTestLeadership($order->leaderNodeId, $order->term));
                $keepPlacement = $this->mountHandoffPlacement('socket', $old->getType(), $old->getIndex(), $order);
                PlacementTopicsFixture::receiveView($keepPlacement, $order->leaderNodeId, new PlacementView(
                    $order->leaderNodeId, ['socket' => [new PeerPlacedAgentEntry($old->getType(), $old->getIndex())]],
                    new PlacementSnapshot($order->leaderNodeId, $order->term, 1, [
                        new PlacementRecord($old->getType(), $old->getIndex(), 'socket', PlacementState::Started,
                            placementId: $order, workerStarted: true),
                    ]),
                ));
                $keepPlacement->suspendLocalPlacement($old->getId(), $order);
                $keepPlacement->noteAgentStarted(
                    $old->getType(), $old->getIndex(), placementId: $order, execution: $agents->getAgent($old->getId()),
                );
                new ReflectionProperty(PeerServer::class, 'placement')->setValue($keepPeer, $keepPlacement);
                $this->master->registerServer($keepPeer);
                new ReflectionMethod(DaemonManager::class, 'bindPageMirrorReader')->invoke($this->master);
            }
            if ($keepPlacement === null) {
                $request = $this->subscribe($client, $page, ['sort' => 'initial']);
                $this->worker->requests[] = new DaemonAgentMessageDTO($old->getId(), $request);
                $this->admitLocalHandoffWorker($worker);
            } else {
                $request = $this->openKeepPolicyPage($client, $link, $daemon, $worker, $old, $page);
            }
            $client->write();
            $initial = $this->read($socket);
            self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($initial, 'type'));
            self::assertSame(1200, $initial[0]['data']['payload']['data']['price']);
            self::assertSame([], $this->pending());
            self::assertNull($worker->idleDeadline($old->getId()));
            $retained = $worker->router->pageSubscription($acceptKey);
            self::assertNotNull($retained);
            self::assertEquals(new PageHandoffIdentity(RosterRtContext::connections, 7, 101), $retained->admittedIdentity);

            $agents->restartDaemon = new class extends AbstractAgentDaemon {
                public const string AGENT_TYPE = PerInstancePublicIdentityPage::SUBSCRIPTION_AGENT_TYPE;
                protected ?string $agentIndex = '7';

                public function requiresMonopolisticProcess(): bool
                {
                    return false;
                }
            };
            $agents->usesStartReports = true;
            $agents->handleAgentStarted(new WorkerAgentStartedDTO($old->getId(), $old->getType(), $old->getIndex()));
            new ReflectionProperty(WorkerManager::class, 'daemonClient')->setValue($worker, $daemon);
            $workerRt = null;
            $gapRt = null;
            $otherReader = SourceConsumer::agent(PerInstanceFallbackAgent::AGENT_TYPE);
            $productReader = SourceConsumer::feature('restart-neighbor-products');
            $oldReader = SourceConsumer::agent($old->getId());
            if ($priceInStopGap) {
                Hilos::$db = $this->createStub(HilosDbContext::class);
                $gapRt = $this->restartHandoffRuntime($acceptKey);
                SourceInterestRegistry::register(SourceChange::KIND_DB, 'products', $oldReader);
                if ($hasNeighborProductReader) {
                    SourceInterestRegistry::register(SourceChange::KIND_DB, 'products', $productReader);
                }
                // Releasing this second source forces a new reader report even if products stay.
                SourceInterestRegistry::register(SourceChange::KIND_DB, HilosDbContext::users, $oldReader);
                new ReflectionMethod(WorkerManager::class, 'notifySourceInterest')->invoke($worker);
                $daemon->write();
                $link->read();
                $this->deliverRestartRtFrames($worker, $gapRt, $link, $daemon, ['products', HilosDbContext::users]);
                $daemon->write();
                $link->read();
            }
            if ($staleBeforeKeep || str_starts_with($outcome, 'stale')) {
                SourceInterestRegistry::register(
                    SourceChange::KIND_RT, RosterRtContext::connections, $otherReader,
                );
                $workerRt = $this->restartHandoffRuntime($acceptKey);
                new ReflectionMethod(WorkerManager::class, 'notifySourceInterest')->invoke($worker);
                $daemon->write();
                $link->read();
                $this->deliverRestartRtFrames($worker, $workerRt, $link, $daemon);
                $daemon->write();
                $link->read();
            }
            $staleSince = null;
            $snapshotVersion = null;
            $productFactBeforeKeep = $staleBeforeKeep && ($outcome === 'stale' || $merge || $leave);
            if ($staleBeforeKeep) {
                // The master can certify this socket while its next collection snapshot awaits confirmation.
                // Gate the cut with the real confirmation registry so the IPC can deliver KEEP and start first.
                $snapshotVersion = 2;
                $agents->rtCopyConfirmation()->announce(
                    [RosterRtContext::connections], [RosterRtContext::connections], $snapshotVersion,
                );
                $staleSince = $this->refuseRestartRtUpdate($worker, $workerRt, $link, $daemon, $acceptKey);
                if ($productFactBeforeKeep) {
                    Hilos::$rt = $workerRt;
                    RtStaleness::mark(RosterRtContext::connections, [$acceptKey], $staleSince);
                    self::assertFalse($worker->router->isPageAnswerCurrent($acceptKey));
                    $price = 1500;
                    $this->flushRestartProductFact($worker, $price);
                    self::assertNull($worker->router->getNextQueuedSignal());
                    Hilos::$rt = $masterRt;
                    RtStaleness::clear(RosterRtContext::connections, [$acceptKey]);
                    $client->write();
                    self::assertSame([], $this->read($socket));
                }
            }

            if ($keepPlacement !== null) {
                $keepAddress = new AgentId($old->getType(), $old->getIndex());
                $keepProof = $keepPlacement->currentPageMirrorProof($keepAddress);
                self::assertNotNull($keepProof?->generation);
                self::assertSame($keepProof->generation, $masterRouter->pageSubscription($acceptKey)?->mirrorBasis()?->generation);
                $this->advancePolicyRecovery();
                $keepPlacement->beginInPlaceRestart($old->getType(), $old->getIndex());
                self::assertNull($keepPlacement->currentPageMirrorProof($keepAddress));
                $this->advancePolicyRecovery();
                $client->write();
                self::assertSame([], $this->read($socket));
            }
            $server->restartAgentHere($old->getType(), $old->getIndex(), true);
            self::assertTrue($server->isAgentAwaitingStopReport($old->getId()));
            $link->write();
            $daemon->read();
            $stop = $daemon->getNextMessage();
            self::assertInstanceOf(AgentStopDTO::class, $stop);
            self::assertSame(AgentStopDTO::KEEP_RESTART_MIRRORS, $stop->pageMirrors);
            self::assertNull($daemon->getNextMessage());
            if ($staleBeforeKeep) {
                Hilos::$rt = $workerRt;
                RtStaleness::mark(RosterRtContext::connections, [$acceptKey], $staleSince);
                self::assertNull(PageHandoffIdentity::current($acceptKey));
            } elseif ($gapRt !== null) {
                Hilos::$rt = $gapRt;
                self::assertEquals($retained->admittedIdentity, PageHandoffIdentity::current($acceptKey));
            }
            $worker->deliver($stop);
            Hilos::$rt = $masterRt;
            RtStaleness::clear(RosterRtContext::connections, [$acceptKey]);
            self::assertTrue($stopped);
            self::assertSame($retained, $worker->router->pageSubscription($acceptKey));
            self::assertSame([RosterRtContext::connections], SourceInterestRegistry::collectionsOfConsumer(
                SourceConsumer::page($acceptKey), SourceChange::KIND_RT,
            ));
            if ($gapRt !== null) {
                self::assertTrue($link->awaitsStopReport($old->getId()));
                // Read the stop report and its preceding interest updates before routing the price.
                $daemon->write();
                $link->read();
                self::assertFalse($link->awaitsStopReport($old->getId()));
                $readerMap = $agents->workerReaderMap();
                $holder = AgentManagerDaemon::workerHolderId($link->getWorkerIndex());
                self::assertTrue($readerMap->holds($holder, SourceChange::KIND_DB, 'products'));
                self::assertFalse($readerMap->holds($holder, SourceChange::KIND_DB, HilosDbContext::users));
                self::assertSame(
                    [SourceConsumer::page($acceptKey), ...($hasNeighborProductReader ? [$productReader] : [])],
                    SourceInterestRegistry::consumersOf(SourceChange::KIND_DB, 'products'),
                );
                $servers = new ReflectionProperty(DaemonManager::class, 'servers');
                $originalServers = $servers->getValue($this->master);
                $servers->setValue($this->master, [$this->server, $server]);
                try {
                    $agents->handleWorkerDbSyncUpdated(new WorkerDbSyncUpdatedMessageDTO(
                        new DbSyncUpdatedSignalData('products', '1', ['price' => 1500]),
                    ));
                    $this->master->drain();
                } finally {
                    $servers->setValue($this->master, $originalServers);
                }
                $link->write();
                $daemon->read();
                $fact = $daemon->getNextMessage();
                self::assertInstanceOf(WorkerDbSyncUpdatedMessageDTO::class, $fact);
                self::assertSame(['price' => 1500], $fact->signalData->row);
                self::assertNull($daemon->getNextMessage());
                Hilos::$rt = $gapRt;
                self::assertFalse($worker->router->isPageAnswerCurrent($acceptKey));
                $product = $this->createStub(Object_::class);
                $product->method('applyDbSyncEntityUpdate')->willReturnCallback(static function (array $row) use (&$price): void {
                    $price = $row['price'];
                });
                $products = $this->createStub(Objects::class);
                $products->method('cachesRows')->willReturn(true);
                $products->method('offsetExists')->willReturn(true);
                $products->method('offsetGet')->willReturn($product);
                Hilos::$db->method('mountedObjectCollection')->willReturnMap([['products', $products]]);
                $worker->deliver($fact);
                self::assertSame(1500, $price);
                $this->flushRestartBrowser($worker);
                self::assertTrue($worker->router->hasPageDeliveryFailure($acceptKey));
                self::assertNull($worker->router->getNextQueuedSignal());
                self::assertFalse($agents->isAgentStarted($old->getId()));
                self::assertEquals($retained->admittedIdentity, PageHandoffIdentity::current($acceptKey));
                Hilos::$rt = $masterRt;
                $client->write();
                self::assertSame([], $this->read($socket));
            }
            if ($outcome === 'revoked') {
                $server->revokePlacement($old->getType(), $old->getIndex());
            } elseif ($outcome === 'released') {
                $servers = new ReflectionProperty(DaemonManager::class, 'servers');
                $servers->setValue($this->master, [$this->server, $server]);
                $startsBeforeRelease = $server->startRequests;
                try {
                    $this->master->deliverSignalToAgent($old->getType(), $old->getIndex(), new SignalDTO(
                        new SignalSource(SignalSource::WEBSOCKET),
                        new SignalType(SignalTypeConstants::PAGE_UNSUBSCRIBE),
                        new SignalName($page),
                        new WebSocketPageUnsubscribeSignalDTO($acceptKey),
                        [WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $request->data->deliveryId],
                    ));
                    $this->master->drain();
                } finally {
                    $servers->setValue($this->master, [$this->server, $this->worker]);
                }
                $link->write();
                $daemon->read();
                $release = $daemon->getNextMessage();
                self::assertInstanceOf(DaemonAgentMessageDTO::class, $release);
                self::assertNull($daemon->getNextMessage());
                $worker->deliver($release);
                self::assertNull($worker->router->pageSubscription($acceptKey));
                self::assertTrue($server->isAgentAwaitingStopReport($old->getId()));
                self::assertSame($startsBeforeRelease, $server->startRequests);
                self::assertSame([], $this->pending());
            }
            $daemon->write();
            $link->read();
            self::assertFalse($link->awaitsStopReport($old->getId()));
            if ($workerRt !== null && !$staleBeforeKeep) {
                $staleSince = $this->refuseRestartRtUpdate($worker, $workerRt, $link, $daemon, $acceptKey);
            }
            if ($outcome === 'reseated') {
                [$otherLink, $otherSocket] = $this->connectSharedWorker($server, $agents);
                new ReflectionProperty(WorkerClient::class, 'workerIndex')->setValue($otherLink, 3);
                new ReflectionProperty(WorkerClient::class, 'isRegistered')->setValue($otherLink, true);
                $otherDaemon = new WorkerDaemonClient();
                new ReflectionProperty(AbstractSocket::class, 'socket')->setValue($otherDaemon, $otherSocket);
                new ReflectionProperty(WorkerDaemonClient::class, 'state')->setValue($otherDaemon, DaemonConnectionState::CONNECTED);
            }
            if ($outcome === 'unavailable' || $outcome === 'reseated') {
                new ReflectionProperty(WorkerClient::class, 'isRegistered')->setValue($link, false);
            } elseif ($outcome === 'left-before-start') {
                new ReflectionMethod(AbstractServer::class, 'dropClient')->invoke($this->server, $client);
            }
            new ReflectionMethod(WorkerServer::class, 'advanceAgentsAwaitingStopReport')->invoke($server);
            $link->write();
            $daemon->read();
            $start = $daemon->getNextMessage();
            self::assertNull($daemon->getNextMessage());
            if ($workerRt !== null) {
                Hilos::$rt = $workerRt;
                RtStaleness::mark(RosterRtContext::connections, [$acceptKey], $staleSince);
                self::assertNull(PageHandoffIdentity::current($acceptKey));
            } elseif ($gapRt !== null) {
                Hilos::$rt = $gapRt;
                self::assertEquals($retained->admittedIdentity, PageHandoffIdentity::current($acceptKey));
            }
            if (in_array($outcome, ['unavailable', 'revoked', 'reseated'], true)) {
                self::assertInstanceOf(AgentStopDTO::class, $start);
                self::assertSame(AgentStopDTO::DISCARD_RESTART_MIRRORS, $start->pageMirrors);
                $worker->deliver($start);
                $this->assertRestartMirrorReleased($worker, $acceptKey);
                self::assertFalse($server->isAgentAwaitingStopReport($old->getId()));
                if ($otherLink === null) {
                    self::assertFalse($agents->hasAgent($old->getId()));
                } else {
                    self::assertSame($otherLink, $agents->getAgent($old->getId())?->getWorkerClient());
                    $otherLink->write();
                    $otherDaemon->read();
                    $reseated = $otherDaemon->getNextMessage();
                    self::assertInstanceOf(AgentStartDTO::class, $reseated);
                    self::assertContains($acceptKey, $reseated->liveAcceptKeys);
                    self::assertNull($otherDaemon->getNextMessage());
                    self::assertSame(['products'], SourceInterestRegistry::collectionsOfConsumer($productReader, SourceChange::KIND_DB));
                    $this->flushRestartBrowser($worker);
                    self::assertNull($worker->router->getNextQueuedSignal());
                    $client->write();
                    self::assertSame([], $this->read($socket));
                }
                return;
            }
            self::assertInstanceOf(AgentStartDTO::class, $start);
            if ($outcome === 'left-before-start') {
                self::assertNotContains($acceptKey, $start->liveAcceptKeys);
            } else {
                self::assertContains($acceptKey, $start->liveAcceptKeys);
            }
            self::assertFalse($agents->isAgentStarted($old->getId()));
            if ($outcome === 'failed') {
                $worker->startAgent = null;
                try {
                    $worker->deliver($start);
                    self::fail('The worker fixture must refuse the start');
                } catch (LogicException $failure) {
                    self::assertSame('The fixture mounts its agents before dispatch.', $failure->getMessage());
                }
                Hilos::$rt = $masterRt;
                RtStaleness::clear(RosterRtContext::connections, [$acceptKey]);
                $daemon->write();
                $link->read();
                self::assertFalse($agents->hasAgent($old->getId()));
                $this->assertRestartMirrorReleased($worker, $acceptKey);
                return;
            }
            if ($outcome === 'changed') {
                Hilos::$rt->connectionsSource()->get($acceptKey)->applyDiff([StateHilosConnection::userId => 8]);
            }
            $release = new DaemonAgentMessageDTO($old->getId(), new SignalDTO(
                new SignalSource(SignalSource::WEBSOCKET),
                new SignalType(SignalTypeConstants::PAGE_UNSUBSCRIBE),
                new SignalName($page),
                new WebSocketPageUnsubscribeSignalDTO($acceptKey),
                [WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $request->data->deliveryId],
            ));
            $worker->deliver($start);
            if ($workerRt !== null && !in_array($outcome, ['released', 'left-before-start'], true)) {
                self::assertNotNull($retained);
                self::assertSame($retained, $worker->router->pageSubscription($acceptKey));
                self::assertTrue($retained->retainedForRestart);
                self::assertTrue($retained->awaitingIdentityConfirmation);
                self::assertNull($worker->idleDeadline($replacement->getId()));
                self::assertSame([RosterRtContext::connections], SourceInterestRegistry::collectionsOfConsumer(
                    SourceConsumer::page($acceptKey), SourceChange::KIND_RT,
                ));
                if (!$productFactBeforeKeep) {
                    $price = 1500;
                    $this->recordRestartProductFact($worker, $price);
                    if ($outcome !== 'stale-merged-with-fact') {
                        $this->flushRestartBrowser($worker);
                    }
                } else {
                    $this->flushRestartBrowser($worker);
                }
                self::assertNull($worker->router->getNextQueuedSignal());
                self::assertTrue($worker->router->hasPageDeliveryFailure($acceptKey));
                $client->write();
                self::assertSame([], $this->read($socket));

                if ($outcome === 'stale-released') {
                    $worker->deliver($release);
                } elseif ($outcome === 'stale-closed') {
                    $worker->deliver(new DaemonAgentMessageDTO($replacement->getId(), new SignalDTO(
                        new SignalSource(SignalSource::WEBSOCKET),
                        new SignalType(SignalTypeConstants::CONNECTION_CLOSE),
                        new SignalName(SignalTypeConstants::CONNECTION_CLOSE),
                        new WebSocketCloseSignalDTO($acceptKey),
                    )));
                }
            }
            // The fixture hosts two processes in one interpreter. Only the worker refused the RT operation.
            Hilos::$rt = $masterRt;
            RtStaleness::clear(RosterRtContext::connections, [$acceptKey]);
            if ($workerRt !== null) {
                $this->setRestartSnapshotIdentity($masterRt, $acceptKey, $outcome);
            }
            $daemon->write();
            $link->read();
            self::assertTrue($agents->isAgentStarted($replacement->getId()));
            self::assertSame($link, $agents->getAgent($replacement->getId())?->getWorkerClient());
            if ($keepPlacement !== null) {
                $restarted = $keepPlacement->currentPageMirrorProof($keepAddress);
                self::assertSame($keepProof->generation, $restarted?->generation);
                self::assertTrue($keepProof->order->equals($restarted->order));
                $this->advancePolicyRecovery();
                $client->write();
                self::assertSame([], $this->read($socket));
            }
            if (in_array($outcome, ['released', 'changed', 'left-before-start'], true)) {
                $this->assertRestartMirrorReleased($worker, $acceptKey);
                self::assertNotNull($worker->idleDeadline($replacement->getId()));
                return;
            }

            if ($workerRt !== null) {
                if ($snapshotVersion !== null) {
                    $confirmation = $agents->rtCopyConfirmation();
                    self::assertSame([RosterRtContext::connections], $confirmation->addressed($snapshotVersion));
                    $waiting = $confirmation->takeWaitingWorkers(RosterRtContext::connections);
                    self::assertArrayHasKey($link->getWorkerIndex(), $waiting);
                    $link->sendConfirmedRtSnapshot(RosterRtContext::connections, $waiting[$link->getWorkerIndex()]->announcement);
                }
                RtStaleness::mark(RosterRtContext::connections, [$acceptKey], $staleSince);
                $this->deliverRestartRtFrames($worker, $workerRt, $link, $daemon);
                self::assertNull(RtStaleness::staleSince(RosterRtContext::connections, $acceptKey));
                self::assertSame([RosterRtContext::connections], SourceInterestRegistry::collectionsOfConsumer(
                    $otherReader, SourceChange::KIND_RT,
                ));
                Hilos::$rt = $workerRt;
                if ($outcome === 'stale-pending') {
                    self::assertNull(PageHandoffIdentity::current($acceptKey));
                    self::assertSame($retained, $worker->router->pageSubscription($acceptKey));
                    self::assertTrue($retained->retainedForRestart);
                    self::assertTrue($retained->awaitingIdentityConfirmation);
                    $this->flushRestartBrowser($worker);
                    self::assertNull($worker->router->getNextQueuedSignal());
                    self::assertTrue($worker->router->hasPageDeliveryFailure($acceptKey));
                    Hilos::$rt = $masterRt;
                    $confirmed = new RtSyncUpdatedSignalData(
                        RosterRtContext::connections, $acceptKey, [StateHilosSessionConnection::sessionId => 101],
                    );
                    RtWorkDriver::runSynchronously(RtSyncApplicator::applyUpdatedInPortions($confirmed));
                    $daemon->write();
                    $link->read();
                    $link->rtSyncStream()->send($confirmed);
                    $this->deliverRestartRtFrames($worker, $workerRt, $link, $daemon);
                    Hilos::$rt = $workerRt;
                } elseif ($outcome !== 'stale' && !$superseded && !$merge && !$leave) {
                    $confirmed = PageHandoffIdentity::current($acceptKey);
                    match ($outcome) {
                        'stale-owner' => self::assertEquals(new PageHandoffIdentity(RosterRtContext::connections, 8, 101), $confirmed),
                        'stale-session' => self::assertEquals(new PageHandoffIdentity(RosterRtContext::connections, 7, 102), $confirmed),
                        'stale-deleted' => self::assertNull($workerRt->connectionsSource()->get($acceptKey)),
                        default => self::assertEquals(new PageHandoffIdentity(RosterRtContext::connections, 7, 101), $confirmed),
                    };
                    $this->assertRestartMirrorReleased($worker, $acceptKey);
                    self::assertNotNull($worker->idleDeadline($replacement->getId()));
                    $this->flushRestartProductFact($worker, 1700);
                    self::assertNull($worker->router->getNextQueuedSignal());
                    return;
                }
                self::assertEquals(new PageHandoffIdentity(RosterRtContext::connections, 7, 101), PageHandoffIdentity::current($acceptKey));
                self::assertSame($retained, $worker->router->pageSubscription($acceptKey));
                self::assertFalse($retained->retainedForRestart);
                self::assertFalse($retained->awaitingIdentityConfirmation);
            }
            Hilos::$rt = $workerRt ?? $gapRt ?? $masterRt;
            $sort = 'initial';
            if ($merge || $leave) {
                Hilos::$rt = $masterRt;
                $patch = $outcome === 'stale-merged-empty' ? [] : ['sort' => 'updated'];
                $client->acceptJson(json_encode([
                    'type' => $merge ? SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION : SignalTypeConstants::PAGE_UNSUBSCRIBE,
                    'page' => $page,
                    'params' => $patch,
                ], JSON_THROW_ON_ERROR));
                $this->master->drain();
                $update = array_pop($this->worker->requests);
                self::assertInstanceOf(DaemonAgentMessageDTO::class, $update);
                Hilos::$rt = $workerRt;
                $worker->deliver($update);
                if ($leave) {
                    $this->assertRestartMirrorReleased($worker, $acceptKey);
                    $this->flushRestartBrowser($worker);
                    self::assertNull($worker->router->getNextQueuedSignal());
                    $client->write();
                    self::assertSame([], $this->read($socket));
                    return;
                }
                self::assertInstanceOf(WebSocketPageUpdateSubscriptionSignalDTO::class, $update->signal->data);
                $complete = $worker->router->getNextQueuedSignal();
                self::assertSame(SignalConstants::DELIVERY_COMPLETE, $complete?->signalName->getName());
                self::assertSame($update->signal->data->deliveryId, $complete->data->data->deliveryId);
                Hilos::$rt = $masterRt;
                $this->queueServingWorkerReply($this->master, $complete);
                Hilos::$rt = $workerRt;
                $merged = $worker->router->pageSubscription($acceptKey);
                $sort = $patch['sort'] ?? $sort;
                self::assertNotSame($retained, $merged);
                self::assertSame($retained->deliveryId, $merged?->deliveryId);
                self::assertSame(['sort' => $sort], $merged->params);
                self::assertTrue($worker->router->hasPageDeliveryFailure($acceptKey));
                self::assertNull($worker->router->getNextQueuedSignal());
            }
            if ($superseded) {
                Hilos::$rt = $masterRt;
                if ($workerRt !== null) {
                    $link->sendConfirmedRtSnapshot(RosterRtContext::connections, 1);
                }
                // Admit N+1 with the same address and params before the recovery flush of N.
                $fresh = $this->subscribe($client, $page, ['sort' => $sort]);
                $this->worker->requests[] = new DaemonAgentMessageDTO($replacement->getId(), $fresh);
                $this->admitLocalHandoffWorker($worker);
                $client->write();
                self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($this->read($socket), 'type'));
                $current = $worker->router->pageSubscription($acceptKey);
                self::assertSame($fresh->data->deliveryId, $current?->deliveryId);
                $worker->deliver($release);
                $daemon->write();
                $link->read();
                if ($workerRt !== null) {
                    $this->deliverRestartRtFrames($worker, $workerRt, $link, $daemon);
                }
                Hilos::$rt = $workerRt ?? $gapRt ?? $masterRt;
                self::assertSame($current, $worker->router->pageSubscription($acceptKey));
                self::assertFalse($worker->router->hasPageDeliveryFailure($acceptKey));
                self::assertSame($priceInStopGap ? ['products'] : [], SourceInterestRegistry::collectionsOfConsumer(
                    SourceConsumer::page($acceptKey), SourceChange::KIND_DB,
                ));
                self::assertNull($worker->idleDeadline($replacement->getId()));
                self::assertTrue($agents->isAgentStarted($replacement->getId()));
                self::assertSame([], $this->pending());
                // A separate debt on N+1 must not be tried by the queued recovery for N.
                $worker->router->markPageDeliveryFailure($acceptKey);
                $this->flushRestartBrowser($worker);
                self::assertNull($worker->router->getNextQueuedSignal());
                self::assertTrue($worker->router->hasPageDeliveryFailure($acceptKey));
                $worker->router->clearPageDeliveryFailure($acceptKey);
            }
            if (($workerRt === null && !$priceInStopGap) || $superseded) {
                $this->flushRestartBrowser($worker);
                self::assertNull($worker->router->getNextQueuedSignal());
                $price = 1700;
                $this->flushRestartProductFact($worker, $price);
            } else {
                $this->flushRestartBrowser($worker);
            }
            $answer = $worker->router->getNextQueuedSignal();
            self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $answer?->signalName->getName());
            self::assertSame(
                $worker->router->pageSubscription($acceptKey)?->deliveryId,
                $answer->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null,
            );
            self::assertNull($worker->router->getNextQueuedSignal());
            self::assertFalse($worker->router->hasPageDeliveryFailure($acceptKey));
            Hilos::$rt = $masterRt;
            Hilos::$sr = $masterRouter;
            if ($priceInStopGap) {
                $daemon->send(new WorkerAgentMessageDTO(null, $answer));
                $daemon->write();
                $link->read();
                $this->master->drain();
            } else {
                $this->queueServingWorkerReply($this->master, $answer);
            }
            $client->write();
            $frames = $this->read($socket);
            self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($frames, 'type'));
            self::assertSame($price, $frames[0]['data']['payload']['data']['price']);
            self::assertSame(['sort' => $sort], $frames[0]['data']['payload']['data']['params']);
            self::assertNull($worker->idleDeadline($replacement->getId()));
        } finally {
            RtStaleness::clear(RosterRtContext::connections, [$acceptKey]);
            $otherDaemon?->close();
            $otherLink?->close();
            $daemon->close();
            $link->close();
            if ($keepPeerReader !== null) {
                new ReflectionMethod(DaemonManager::class, 'detachPageMirrorReader')->invoke($this->master);
                $keepPeerLink->close();
                socket_close($keepPeerReader);
            }
            Hilos::$browser = $this->browser;
            Hilos::$db = $previousDb;
            Hilos::$rt = $previousRt;
            Hilos::$cluster = $previousCluster;
            Hilos::$sr = $masterRouter;
            $app->setValue(null, $previousApp);
            $interests->setValue(null, $previousInterests);
            $states->setValue(null, $previousStates);
            ExecutionContext::clear();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testHostedPageMirrorGenerationFollowsTheConfirmedPolicyWorker(bool $replaceLink): void
    {
        $previousCluster = Hilos::$cluster;
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $app->setValue(null, DeliveryFlowRelayHilos::class);
        $agents = new DeliveryFlowAgentManagerDaemon();
        $agents->usesStartReports = true;
        $prototype = new class extends AbstractAgentDaemon {
            public const string AGENT_TYPE = PerInstancePublicIdentityPage::SUBSCRIPTION_AGENT_TYPE;
            protected ?string $agentIndex = '7';

            public function requiresMonopolisticProcess(): bool
            {
                return false;
            }
        };
        $agents->restartDaemon = clone $prototype;
        $workerServer = new DeliveryFlowWorkerServer($agents);
        $registered = new ReflectionProperty(WorkerClient::class, 'isRegistered');
        $connect = function () use ($agents, $workerServer, $registered): array {
            [$link, $socket] = $this->connectSharedWorker($workerServer, $agents);
            $registered->setValue($link, true);
            $worker = new WorkerDaemonClient();
            new ReflectionProperty(AbstractSocket::class, 'socket')->setValue($worker, $socket);
            new ReflectionProperty(WorkerDaemonClient::class, 'state')->setValue($worker, DaemonConnectionState::CONNECTED);

            return [$link, $worker];
        };
        [$original, $originalWorker] = $connect();
        $replacement = null;
        $replacementWorker = null;
        try {
            Hilos::$cluster = new ClusterContext();
            $order = new PlacementId('leader', 1, 2);
            Hilos::$cluster->registerLeadership(new SnapshotTestLeadership($order->leaderNodeId, $order->term));
            $mesh = $this->createStub(PlacementMesh::class);
            $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
            $placement = new ClusterPlacement('serving', $mesh, $workerServer);
            Hilos::$cluster->registerPlacement($placement);
            $topics = PlacementTopicsFixture::forPlacement($placement);
            PlacementTopicsFixture::recognize($placement, $order->leaderNodeId, $order->term);
            $topics->subscribe('observer');

            $type = $prototype->getType();
            $index = $prototype->getIndex();
            $agentId = $prototype->getId();
            PlaceRequestFixture::receive($placement, $order->leaderNodeId, new PeerPlaceAgentDTO($type, $index, $order));
            $started = new WorkerAgentStartedDTO($agentId, $type, $index);
            $receiveStart = static function (WorkerClient $link, WorkerDaemonClient $worker): void {
                $link->write();
                $worker->read();
                self::assertInstanceOf(AgentStartDTO::class, $worker->getNextMessage());
            };
            $reportStart = static function (WorkerClient $link, WorkerDaemonClient $worker) use ($started): void {
                $worker->send($started);
                $worker->write();
                $link->read();
            };
            $unsettled = new ReflectionProperty(AgentManagerDaemon::class, 'unsettledStreamedWrites');
            $settle = new ReflectionMethod(AgentManagerDaemon::class, 'settleStreamedWrite');
            $unsettled->setValue($agents, [1 => true]);
            $receiveStart($original, $originalWorker);
            $beforeFirstProof = $topics->frames('observer');
            $reportStart($original, $originalWorker);
            self::assertTrue($agents->isAgentStarted($agentId));
            self::assertSame($beforeFirstProof, $topics->frames('observer'));
            self::assertNull($placement->hostedAgentsPicture()->agents[0]->pageMirrorGeneration);
            $placement->noteNodeOffline($order->leaderNodeId, hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND);
            self::assertFalse($placement->isLocalPlacementCurrent($agentId, $order));
            $settle->invoke($agents, 1);
            self::assertSame($beforeFirstProof, $topics->frames('observer'));
            self::assertNull($placement->hostedAgentsPicture()->agents[0]->pageMirrorGeneration);
            $placement->onPlacingLeaderReturn($order->leaderNodeId, $order->term);
            self::assertTrue($placement->isLocalPlacementCurrent($agentId, $order));
            $initial = $this->readPublishedMirrorGeneration($topics, 'initial-copy', $order);
            $afterFirstProof = $topics->frames('observer');
            $placement->onPlacingLeaderReturn($order->leaderNodeId, $order->term);
            $reportStart($original, $originalWorker);
            self::assertSame($afterFirstProof, $topics->frames('observer'));

            $restart = static function (WorkerClient $link, WorkerDaemonClient $worker) use (
                $agents, $placement, $workerServer, $prototype, $type, $index, $agentId,
            ): void {
                $placement->beginInPlaceRestart($type, $index);
                self::assertNull($placement->hostedAgentsPicture()->agents[0]->pageMirrorGeneration);
                $workerServer->restartAgentHere($type, $index, true);
                $link->write();
                $worker->read();
                $stop = $worker->getNextMessage();
                self::assertInstanceOf(AgentStopDTO::class, $stop);
                self::assertSame(AgentStopDTO::KEEP_RESTART_MIRRORS, $stop->pageMirrors);
                self::assertNotNull($stop->stopId);
                $agents->restartDaemon = clone $prototype;
                $worker->send(WorkerAgentStoppedDTO::forOrder($agentId, $stop->stopId));
                $worker->write();
                $link->read();
            };
            $restart($original, $originalWorker);
            $reportStart($original, $originalWorker);
            if ($replaceLink) {
                $registered->setValue($original, false);
                [$replacement, $replacementWorker] = $connect();
                self::assertSame($original->getWorkerIndex(), $replacement->getWorkerIndex());
            }
            $advance = new ReflectionMethod(WorkerServer::class, 'advanceAgentsAwaitingStopReport');
            $advance->invoke($workerServer);
            $active = $replacement ?? $original;
            $activeWorker = $replacementWorker ?? $originalWorker;
            self::assertSame($active, $agents->getAgent($agentId)?->getWorkerClient());
            $receiveStart($active, $activeWorker);
            $reportStart($active, $activeWorker);

            $restarted = $this->readPublishedMirrorGeneration($topics, 'restarted-copy', $order);
            if ($replaceLink) {
                self::assertNotSame($initial, $restarted);
            } else {
                self::assertSame($initial, $restarted);
            }
            $beforeRepeat = $topics->frames('observer');
            $reportStart($active, $activeWorker);
            self::assertSame($beforeRepeat, $topics->frames('observer'));

            $restart($active, $activeWorker);
            $advance->invoke($workerServer);
            $unsettled->setValue($agents, [2 => true]);
            $receiveStart($active, $activeWorker);
            $reportStart($active, $activeWorker);
            $placement->noteNodeOffline($order->leaderNodeId, hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND);
            self::assertFalse($placement->isLocalPlacementCurrent($agentId, $order));
            $beforeBarrier = $topics->frames('observer');
            $settle->invoke($agents, 2);
            self::assertSame($beforeBarrier, $topics->frames('observer'));
            if ($replaceLink) {
                $nextOrder = new PlacementId($order->leaderNodeId, $order->term, $order->sequence + 1);
                PlacementTopicsFixture::receiveView($placement, $order->leaderNodeId, new PlacementView(
                    $order->leaderNodeId,
                    ['elsewhere' => [new PeerPlacedAgentEntry($type, $index)]],
                    new PlacementSnapshot($order->leaderNodeId, $order->term, 1, [
                        new PlacementRecord($type, $index, 'elsewhere', PlacementState::Started, placementId: $nextOrder, workerStarted: true),
                    ]),
                ));
                self::assertEquals($order, $placement->localPlacementId($agentId));
                self::assertFalse($placement->isLocalPlacementCurrent($agentId, $order));
            } else {
                $placement->suspendLocalPlacement($agentId, $order);
            }
            $beforeLateProof = $topics->frames('observer');
            $placement->onPlacingLeaderReturn($order->leaderNodeId, $order->term);
            self::assertSame($beforeLateProof, $topics->frames('observer'));
            self::assertNull($placement->hostedAgentsPicture()->agents[0]->pageMirrorGeneration);
        } finally {
            $replacementWorker?->close();
            $replacement?->close();
            $originalWorker->close();
            $original->close();
            Hilos::$cluster = $previousCluster;
            $app->setValue(null, $previousApp);
        }
    }

    /** @return string Generation agreed by the existing subscriber's delta and a new subscriber's snapshot */
    private function readPublishedMirrorGeneration(PlacementTopicsFixture $topics, string $reader, PlacementId $order): string
    {
        $delta = array_find(array_reverse($topics->frames('observer')), static fn (PeerDTO $frame): bool =>
            $frame instanceof PeerTopicChangeDTO && $frame->change instanceof HostedAgentsChange);
        self::assertInstanceOf(PeerTopicChangeDTO::class, $delta);
        self::assertInstanceOf(HostedAgentsChange::class, $delta->change);
        self::assertInstanceOf(PeerPlacedAgentEntry::class, $delta->change->value);
        $snapshot = array_find($topics->subscribe($reader), static fn (PeerDTO $frame): bool =>
            $frame instanceof PeerTopicSnapshotDTO && $frame->picture instanceof HostedAgentsPicture);
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $snapshot);
        self::assertInstanceOf(HostedAgentsPicture::class, $snapshot->picture);
        self::assertEquals($delta->change->value, $snapshot->picture->agents[0]);
        self::assertEquals($order, $delta->change->value->placementId);
        $generation = $delta->change->value->pageMirrorGeneration;
        self::assertNotNull($generation);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $generation);

        return $generation;
    }

    /** @param string $acceptKey Socket represented on the master and independently on the worker */
    private function restartHandoffRuntime(string $acceptKey): DeliveryFlowSessionRuntime
    {
        $runtime = new DeliveryFlowSessionRuntime(RosterRtContext::connections);
        $runtime->configure();
        $runtime->connectionsSource()->add(SessionViewConnection::create($acceptKey, 7, sessionId: 101));

        return $runtime;
    }

    /** A partial owner snapshot can sweep its row while the socket master's own row stays confirmed. */
    private function publishOtherConnectionScope(): void
    {
        $id = 'another-connection';
        Hilos::$rt->connectionsSource()->add(SessionViewConnection::create($id, 8, sessionId: 102));
        $import = RtSnapshot::stage(RosterRtContext::connections, RtSnapshotScope::rows([$id]), 0);
        $import->finishInput();
        while (($status = $import->advance(new RtWorkBudget(1))) === RtSnapshotStatus::Building) {
        }
        self::assertSame(RtSnapshotStatus::Ready, $status);
        $import->publish();
        self::assertSame(RtSnapshotStatus::Published, $import->advance(new RtWorkBudget()));
        self::assertNull(Hilos::$rt->connectionsSource()->get($id));
    }

    /**
     * @param DeliveryFlowSessionRuntime $masterRt Fresh master copy used to produce the snapshot
     * @param string $acceptKey Socket represented by the snapshot
     * @param string $outcome Fact the snapshot must confirm
     */
    private function setRestartSnapshotIdentity(DeliveryFlowSessionRuntime $masterRt, string $acceptKey, string $outcome): void
    {
        self::assertEquals(new PageHandoffIdentity(RosterRtContext::connections, 7, 101), PageHandoffIdentity::current($acceptKey));
        if ($outcome === 'stale-deleted') {
            $masterRt->connectionsSource()->remove($acceptKey);
            return;
        }

        $diff = match ($outcome) {
            'stale-session' => [StateHilosSessionConnection::sessionId => 102],
            'stale-owner' => [StateHilosConnection::userId => 8],
            'stale-pending' => [StateHilosSessionConnection::sessionId => null],
            default => [],
        };
        if ($diff !== []) {
            RtWorkDriver::runSynchronously(RtSyncApplicator::applyUpdatedInPortions(
                new RtSyncUpdatedSignalData(RosterRtContext::connections, $acceptKey, $diff),
            ));
        }
    }

    /**
     * @param PerInstanceIdentityTestWorker $worker Worker that reads the product source
     * @param int $price Product price announced through the DB sync handler
     */
    private function flushRestartProductFact(PerInstanceIdentityTestWorker $worker, int $price): void
    {
        $this->recordRestartProductFact($worker, $price);
        $this->flushRestartBrowser($worker);
    }

    /**
     * @param PerInstanceIdentityTestWorker $worker Worker that reads the product source
     * @param int $price Product price to buffer without flushing
     */
    private function recordRestartProductFact(PerInstanceIdentityTestWorker $worker, int $price): void
    {
        Hilos::$db = $this->createStub(HilosDbContext::class);
        $worker->deliver(new WorkerDbSyncUpdatedMessageDTO(new DbSyncUpdatedSignalData('products', '1', ['price' => $price])));
    }

    /** @param PerInstanceIdentityTestWorker $worker Worker whose browser changes should flush */
    private function flushRestartBrowser(PerInstanceIdentityTestWorker $worker): void
    {
        $previousRouter = Hilos::$sr;
        Hilos::$sr = $worker->router;
        try {
            self::assertSame([], Hilos::$browser->flushToSignalRouter());
        } finally {
            Hilos::$sr = $previousRouter;
        }
    }

    /**
     * @param PerInstanceIdentityTestWorker $worker Worker receiving the invalid update
     * @param RtContext $workerRt Replica on that worker
     * @param WorkerClient $link Master end of the original IPC
     * @param WorkerDaemonClient $daemon Worker end of the original IPC
     * @param string $acceptKey Connection whose replica becomes stale
     * @return float Freshness mark belonging to the worker's RT copy
     */
    private function refuseRestartRtUpdate(
        PerInstanceIdentityTestWorker $worker, RtContext $workerRt, WorkerClient $link, WorkerDaemonClient $daemon, string $acceptKey,
    ): float {
        $link->rtSyncStream()->send(new RtSyncUpdatedSignalData(RosterRtContext::connections, $acceptKey, [
            StateHilosConnection::userId => ['invalid'],
        ]));
        $this->deliverRestartRtFrames($worker, $workerRt, $link, $daemon);
        $staleSince = RtStaleness::staleSince(RosterRtContext::connections, $acceptKey);
        self::assertNotNull($staleSince);
        RtStaleness::clear(RosterRtContext::connections, [$acceptKey]);
        self::assertEquals(new PageHandoffIdentity(RosterRtContext::connections, 7, 101), PageHandoffIdentity::current($acceptKey));

        return $staleSince;
    }

    /**
     * @param PerInstanceIdentityTestWorker $worker Worker using a separate RT replica
     * @param RtContext $workerRt Worker replica into which the real stream applies its frames
     * @param WorkerClient $link Master end of the original IPC
     * @param WorkerDaemonClient $daemon Worker end of the original IPC
     * @param list<string> $dbInterests DB interest confirmations expected beside the stream frames
     */
    private function deliverRestartRtFrames(
        PerInstanceIdentityTestWorker $worker, RtContext $workerRt, WorkerClient $link, WorkerDaemonClient $daemon,
        array $dbInterests = [],
    ): void {
        while ($link->rtSyncStream()->pump(new RtWorkBudget())) {
        }
        $link->write();
        $daemon->read();
        $masterRt = Hilos::$rt;
        $masterRouter = Hilos::$sr;
        Hilos::$rt = $workerRt;
        Hilos::$sr = $worker->router;
        try {
            while (($frame = $daemon->getNextMessage()) !== null) {
                if ($frame instanceof WorkerDbInterestReadyMessageDTO) {
                    self::assertSame(array_shift($dbInterests), $frame->collectionKey);
                } else {
                    self::assertInstanceOf(WorkerRtSyncStreamDTO::class, $frame);
                }
                $worker->deliver($frame);
            }
            self::assertSame([], $dbInterests);
            $stream = new ReflectionMethod(WorkerManager::class, 'rtSyncStream')->invoke($worker);
            while ($stream->pump(new RtWorkBudget())) {
            }
        } finally {
            Hilos::$rt = $masterRt;
            Hilos::$sr = $masterRouter;
        }
    }

    /**
     * @param PerInstanceIdentityTestWorker $worker Original serving worker
     * @param string $acceptKey Socket whose retained mirror was discarded
     */
    private function assertRestartMirrorReleased(PerInstanceIdentityTestWorker $worker, string $acceptKey): void
    {
        self::assertNull($worker->router->pageSubscription($acceptKey));
        self::assertFalse($worker->router->hasPageDeliveryFailure($acceptKey));
        self::assertSame([], SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::page($acceptKey), SourceChange::KIND_RT));
        self::assertSame([], SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::page($acceptKey), SourceChange::KIND_DB));
    }

    /** @return iterable<string, array{bool}> Reader whose last DB interest fails in stop */
    public static function stoppedReaderFailures(): iterable
    {
        yield 'accepted mirror' => [false];
        yield 'parked handoff' => [true];
    }

    /** @param bool $waiting Whether the DB failure happens when forgetting a handoff wait */
    #[DataProvider('stoppedReaderFailures')]
    public function testPageReaderFailureLeavesStopHookWithItsTruthSources(bool $waiting): void
    {
        $previousRt = Hilos::$rt;
        $previousDb = Hilos::$db;
        $masterRouter = Hilos::$sr;
        [$client] = $this->connect();
        [$other] = $this->connect();
        $page = PerInstancePublicIdentityPage::PAGE;
        $agent = new PerInstanceIdentityTestAgent('7');
        $agentId = $agent->getId();
        $worker = new PerInstanceIdentityTestWorker(2, $agent);
        $released = [];
        $agent->onRelease = static function () use (&$released): void {
            $released[] = ExecutionContext::currentAcceptKey();
        };
        $failingSource = 'failing_page_read';
        $db = $this->createMock(HilosDbContext::class);
        $db->expects(self::once())->method('reHydrateCollection')->with($failingSource)
            ->willThrowException(new DatabaseException('The page source failed to reload'));
        $ownedSource = 'stop_hook_owned';
        TruthSourceRegistry::register($ownedSource, TruthSourceKeys::all(), $agentId);
        RtTruthSourceRegistry::register($ownedSource, TruthSourceKeys::all(), $agentId);
        $observed = [];
        $agent->onStopping = static function () use (&$observed, $worker, $agentId, $ownedSource): void {
            $observed[] = [ExecutionContext::currentAgentId(), $worker->idleDeadline($agentId)];
            TruthSourceRegistry::checkCanWrite($ownedSource, TruthSourceOperation::Update);
            $observed[] = RtTruthSourceRegistry::currentWriteGrant($ownedSource)->allows(TruthSourceOperation::Update);
        };

        try {
            Hilos::$browser = new PerInstanceRosterIdentityBrowser();
            Hilos::$sr = $masterRouter;
            $rt = $this->handoffRuntime($client->acceptKey);
            $rt->connectionsSource()->add(RosterConnection::create($other->acceptKey, 7));
            Hilos::$rt = $rt;
            $this->applyHandoffIdentity($this->master, $client->acceptKey);
            $request = $this->subscribe($client, $page);
            $this->worker->requests[] = new DaemonAgentMessageDTO($agentId, $request);
            if ($waiting) {
                $rt->connectionsSource()->get($client->acceptKey)->applyDiff([StateHilosConnection::userId => 8]);
                $worker->deliver(array_pop($this->worker->requests));
                self::assertNull($worker->router->pageSubscription($client->acceptKey));
                $consumer = SourceConsumer::pageHandoff($request->data->deliveryId);
            } else {
                $this->admitLocalHandoffWorker($worker);
                $consumer = SourceConsumer::page($client->acceptKey);
            }
            SourceInterestRegistry::register(SourceChange::KIND_DB, $failingSource, $consumer);
            $otherRequest = $this->subscribe($other, $page);
            $this->worker->requests[] = new DaemonAgentMessageDTO($agentId, $otherRequest);
            $this->admitLocalHandoffWorker($worker);
            Hilos::$db = $db;
            self::assertNull($worker->idleDeadline($agentId));

            $worker->deliver(new AgentStopDTO($agentId));
            self::assertSame($waiting ? [$other->acceptKey] : [$client->acceptKey, $other->acceptKey], $released);
            self::assertNull($worker->router->pageSubscription($client->acceptKey));
            self::assertNull($worker->router->pageSubscription($other->acceptKey));
            self::assertSame([], SourceInterestRegistry::collectionsOfConsumer($consumer, SourceChange::KIND_DB));
            self::assertSame([], SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::page($other->acceptKey), SourceChange::KIND_RT));
            self::assertSame($agentId, $observed[0][0]);
            self::assertNotNull($observed[0][1]);
            self::assertTrue($observed[1]);
            self::assertFalse(TruthSourceRegistry::hasCreateSource($ownedSource));
            self::assertSame([], RtTruthSourceRegistry::collectionsOf($agentId));
        } finally {
            SourceInterestRegistry::releaseConsumer($consumer ?? SourceConsumer::page($client->acceptKey));
            TruthSourceRegistry::unregisterAgent($agentId);
            RtTruthSourceRegistry::unregisterAgent($agentId);
            Hilos::$db = $previousDb;
            Hilos::$rt = $previousRt;
            Hilos::$sr = $masterRouter;
            ExecutionContext::clear();
        }
    }

    /** @return iterable<string, array{?string, bool, ?string}> Browser and placement changes along the relay */
    public static function handoffProofLifetimes(): iterable
    {
        yield 'current' => [null, false, null];
        yield 'confirmed relay reaches the socket before the placement view' => [null, true, null];
        yield 'left the page' => ['leave', false, null];
        yield 'socket closed' => ['disconnect', false, null];
        yield 'same page and same person reopened' => ['reopen', false, null];
        yield 'old probe before and after explicit adoption' => [null, true, 'probe'];
        yield 'old relay expires before a new view' => [null, true, 'expiry'];
        yield 'grant outlives the serving node authority' => [null, false, 'grant'];
        yield 'relay lost before the first probe' => [null, true, 'before probe loss'];
        yield 'relay lost after its address is recorded' => [null, true, 'after probe loss'];
        yield 'socket expiry reaches the stopped historical holder' => [null, false, 'historical expiry'];
        yield 'reassess reaches the stopped historical holder' => [null, false, 'historical reassess'];
        yield 'reassess releases the completed subscription at its historical holder' => [null, false, 'historical completed'];
    }

    public function testLateOrdinaryReleasePreservesTheReplacementOnTheSameWorker(): void
    {
        $masterRouter = Hilos::$sr;
        $ordinary = new DeliveryFlowAgent();
        $other = new PerInstanceIdentityTestAgent('7');
        $worker = new PerInstanceIdentityTestWorker(3, $ordinary);
        $worker->addFixtureAgent($other);
        $acceptKey = 'shared-worker-connection';
        $consumer = SourceConsumer::page($acceptKey);
        try {
            $currentPage = 'replacement';
            $worker->router->subscribeToPage($currentPage, new WebSocketPageSubscribeSignalDTO($acceptKey, $currentPage));
            $worker->router->bindPageAgent($acceptKey, $currentPage, $other->getType(), $other->getIndex());
            $mirror = $worker->router->pageSubscription($acceptKey);
            SourceInterestRegistry::register(SourceChange::KIND_RT, DeliveryFlowSessionRuntime::connections, $consumer);
            $worker->deliver(new DaemonAgentMessageDTO($ordinary->getId(), new SignalDTO(
                new SignalSource(SignalSource::WEBSOCKET),
                new SignalType(SignalTypeConstants::PAGE_UNSUBSCRIBE),
                new SignalName(DeliveryFlowPage::PAGE),
                new WebSocketPageUnsubscribeSignalDTO($acceptKey),
            )));
            self::assertSame(0, $ordinary->pageReleases);
            self::assertSame($mirror, $worker->router->pageSubscription($acceptKey));
            self::assertSame([DeliveryFlowSessionRuntime::connections],
                SourceInterestRegistry::collectionsOfConsumer($consumer, SourceChange::KIND_RT));
        } finally {
            SourceInterestRegistry::releaseConsumer($consumer);
            Hilos::$sr = $masterRouter;
        }
    }

    public function testLateReleaseOnSharedWorkerPreservesTheReopenedGuestMirror(): void
    {
        $previousRt = Hilos::$rt;
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $app->setValue(null, DeliveryFlowHandoffHilos::class);
        [$client] = $this->connect();
        $page = PerInstancePublicIdentityPage::PAGE;
        $guest = PerInstanceFallbackAgent::AGENT_TYPE;
        $account = PerInstancePublicIdentityPage::SUBSCRIPTION_AGENT_TYPE . ':7';
        $acceptKey = $client->acceptKey;
        $consumer = SourceConsumer::page($acceptKey);
        $masterRouter = Hilos::$sr;
        try {
            Hilos::$browser = new PerInstanceRosterIdentityBrowser();
            Hilos::$rt = $this->handoffRuntime($acceptKey);
            $guestAgent = new DeliveryFlowGuestAgent();
            $worker = new PerInstanceIdentityTestWorker(1, $guestAgent);
            $accountAgent = new PerInstanceIdentityTestAgent('7');
            $hookOrder = [];
            $guestAgent->onRelease = static function () use (&$hookOrder): void {
                $hookOrder[] = ['agent release', ExecutionContext::currentAgentId()];
            };
            $accountAgent->onSubscribe = static function () use (&$hookOrder): void {
                $hookOrder[] = ['account subscribe', ExecutionContext::currentAgentId()];
            };
            $worker->onPageRelease = static function () use (&$hookOrder): void {
                $hookOrder[] = ['page release', ExecutionContext::currentAgentId()];
            };
            $worker->addFixtureAgent($accountAgent);
            Hilos::$sr = $masterRouter;
            $initial = $this->subscribe($client, $page);
            $this->worker->requests[] = new DaemonAgentMessageDTO($guest, $initial);
            $this->admitLocalHandoffWorker($worker);
            self::assertNull($worker->idleDeadline($guest));
            self::assertSame([RosterRtContext::connections], SourceInterestRegistry::collectionsOfConsumer($consumer, SourceChange::KIND_RT));

            $this->applyHandoffIdentity($this->master, $acceptKey);
            $this->master->drain();
            self::assertCount(2, $this->worker->requests);
            $signIn = array_pop($this->worker->requests);
            $lateRelease = array_pop($this->worker->requests);
            self::assertSame($guest, $lateRelease->agentId);
            self::assertSame(SignalTypeConstants::PAGE_UNSUBSCRIBE, $lateRelease->signal->signalType->getType());
            self::assertSame($initial->data->deliveryId, $lateRelease->signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID]);
            self::assertSame([], $this->heldAgentFrames());
            $this->worker->requests[] = $signIn;
            self::assertSame($initial->data->deliveryId, $worker->router->pageSubscription($acceptKey)?->deliveryId);
            $this->admitLocalHandoffWorker($worker);
            self::assertSame('7', $worker->router->pageSubscription($acceptKey)?->agentIndex);
            self::assertNotNull($worker->idleDeadline($guest));
            self::assertNull($worker->idleDeadline($account));
            $expectedHooks = [['agent release', $guest], ['page release', $guest], ['account subscribe', $account]];
            self::assertSame($expectedHooks, $hookOrder);

            $this->applyHandoffIdentity($this->master, $acceptKey, null);
            $this->master->drain();
            $logout = array_pop($this->worker->requests);
            $worker->deliver(array_pop($this->worker->requests));
            $this->worker->requests[] = $logout;
            $this->admitLocalHandoffWorker($worker);
            $reopened = $this->subscribe($client, $page);
            $this->worker->requests[] = new DaemonAgentMessageDTO($guest, $reopened);
            $worker->deliver(array_pop($this->worker->requests));
            $this->queueServingWorkerReply($this->master, $worker->router->getNextQueuedSignal());
            $worker->deliver(array_pop($this->worker->requests));
            $mirror = $worker->router->pageSubscription($acceptKey);
            self::assertSame($reopened->data->deliveryId, $mirror?->deliveryId);
            self::assertTrue($client->isDeliveryPending($page, $reopened->data->deliveryId));
            $beforeLateRelease = $hookOrder;
            $worker->deliver($lateRelease);
            self::assertSame($beforeLateRelease, $hookOrder);
            self::assertSame($mirror, $worker->router->pageSubscription($acceptKey));
            self::assertNull($worker->idleDeadline($guest));
            self::assertSame([RosterRtContext::connections], SourceInterestRegistry::collectionsOfConsumer($consumer, SourceChange::KIND_RT));
            $agents = $this->master->getAgentManagerDaemon();
            $agents->stopped[$guest] = true;
            $this->worker->awaiting = true;
            $this->master->deliverSignalToAgent($guest, null, $reopened);
            $pending = $this->pending()[$acceptKey][$reopened->data->deliveryId];
            $holds = SignalDispatcherFixture::owner($this->master)->agentSignalHolds();
            $newHold = $holds->pageDeliveryHold($pending);
            self::assertNotNull($newHold);
            $startRequests = $this->worker->startRequests;
            $this->master->deliverSignalToAgent($guest, null, $lateRelease->signal);
            $this->master->drain();
            self::assertSame($pending, $this->pending()[$acceptKey][$reopened->data->deliveryId]);
            self::assertSame($newHold, $holds->pageDeliveryHold($pending));
            self::assertSame([$newHold->parked], $this->heldAgentFrames());
            self::assertSame($startRequests, $this->worker->startRequests);
        } finally {
            $app->setValue(null, $previousApp);
            Hilos::$sr = $masterRouter;
            Hilos::$rt = $previousRt;
        }
    }

    public function testAuthenticatedIdentityHandoffRefusesGuestsAndAnswersFromTheAccountOwner(): void
    {
        $previousRt = Hilos::$rt;
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $app->setValue(null, DeliveryFlowAuthenticatedHandoffHilos::class);
        [$client, $socket] = $this->connect();
        $acceptKey = $client->acceptKey;
        $page = PerInstanceAuthenticatedIdentityPage::PAGE;
        $masterRouter = Hilos::$sr;
        try {
            Hilos::$browser = new PerInstanceRosterIdentityBrowser();
            Hilos::$rt = $this->handoffRuntime($acceptKey);
            $guest = new DeliveryFlowGuestAgent();
            $account = new PerInstanceIdentityTestAgent('7');
            $guestWorker = new PerInstanceIdentityTestWorker(1, $guest);
            $accountWorker = new PerInstanceIdentityTestWorker(2, $account);
            Hilos::$sr = $masterRouter;

            $client->acceptJson(json_encode(['type' => 'page_subscribe', 'page' => $page], JSON_THROW_ON_ERROR));
            $this->master->drain();
            self::assertCount(1, $this->worker->requests);
            $initial = $this->worker->requests[0];
            self::assertSame($guest->getId(), $initial->agentId);
            $initialRequest = $initial->signal->data;
            self::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $initialRequest);
            self::assertSame($acceptKey . ':1', $initialRequest->deliveryId);
            self::assertSame($guest->getType(), $masterRouter->pageSubscription($acceptKey)?->agentType);
            self::assertNull($masterRouter->pageSubscription($acceptKey)?->agentIndex);
            $this->grantLocalHandoffWorker($guestWorker);
            $this->finishAuthenticatedHandoff($client, $guestWorker, $initialRequest, SignalConstants::SUBSCRIPTION_PAGE_ERROR);
            $client->write();
            $error = $this->read($socket);
            self::assertSame([SignalConstants::SUBSCRIPTION_PAGE_ERROR], array_column($error, 'type'));
            self::assertSame($page, $error[0]['data']['page']);
            self::assertSame(HttpConstants::HTTP_UNAUTHORIZED, $error[0]['data']['httpCode']);
            self::assertSame('unauthorized', $error[0]['data']['errorCode']);
            self::assertSame($initialRequest->deliveryId, $guestWorker->router->pageSubscription($acceptKey)?->deliveryId);

            $this->applyHandoffIdentity($this->master, $acceptKey);
            $this->master->drain();
            self::assertCount(2, $this->worker->requests);
            [$release, $signIn] = $this->worker->requests;
            self::assertSame($guest->getId(), $release->agentId);
            self::assertSame(SignalTypeConstants::PAGE_UNSUBSCRIBE, $release->signal->signalType->getType());
            self::assertSame($initialRequest->deliveryId, $release->signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID]);
            $guestWorker->deliver(array_shift($this->worker->requests));
            self::assertNull($guestWorker->router->pageSubscription($acceptKey));
            self::assertNull($accountWorker->router->pageSubscription($acceptKey));
            self::assertSame($account->getId(), $signIn->agentId);
            self::assertSame(SignalTypeConstants::PAGE_ACCESS_REASSESS, $signIn->signal->signalType->getType());
            self::assertSame($acceptKey . ':2', $signIn->signal->data->deliveryId);
            $this->grantLocalHandoffWorker($accountWorker);
            $accountAnswer = $this->finishAuthenticatedHandoff(
                $client, $accountWorker, $signIn->signal->data, SignalTypeConstants::PAGE_RESPONSE,
            );
            $client->write();
            $response = $this->read($socket);
            self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($response, 'type'));
            self::assertSame($page, $response[0]['data']['page']);
            self::assertSame(['ownerType' => $account->getType(), 'ownerIndex' => $account->getIndex()], $response[0]['data']['payload']['data']);
            self::assertSame($signIn->signal->data->deliveryId, $accountWorker->router->pageSubscription($acceptKey)?->deliveryId);

            $this->applyHandoffIdentity($this->master, $acceptKey, null);
            $this->master->drain();
            self::assertCount(2, $this->worker->requests);
            [$release, $signOut] = $this->worker->requests;
            self::assertSame($account->getId(), $release->agentId);
            self::assertSame(SignalTypeConstants::PAGE_UNSUBSCRIBE, $release->signal->signalType->getType());
            self::assertSame($signIn->signal->data->deliveryId, $release->signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID]);
            $accountWorker->deliver(array_shift($this->worker->requests));
            self::assertNull($accountWorker->router->pageSubscription($acceptKey));
            self::assertSame($guest->getId(), $signOut->agentId);
            self::assertSame(SignalTypeConstants::PAGE_ACCESS_REASSESS, $signOut->signal->signalType->getType());
            self::assertSame($acceptKey . ':3', $signOut->signal->data->deliveryId);
            $this->queueServingWorkerReply($this->master, $accountAnswer);
            $client->write();
            self::assertSame([], $this->read($socket));
            $this->grantLocalHandoffWorker($guestWorker);
            $this->finishAuthenticatedHandoff($client, $guestWorker, $signOut->signal->data, SignalConstants::SUBSCRIPTION_PAGE_ERROR);
            $client->write();
            $error = $this->read($socket);
            self::assertSame([SignalConstants::SUBSCRIPTION_PAGE_ERROR], array_column($error, 'type'));
            self::assertSame($page, $error[0]['data']['page']);
            self::assertSame(HttpConstants::HTTP_UNAUTHORIZED, $error[0]['data']['httpCode']);
            self::assertSame('unauthorized', $error[0]['data']['errorCode']);
            self::assertSame($signOut->signal->data->deliveryId, $guestWorker->router->pageSubscription($acceptKey)?->deliveryId);
        } finally {
            $app->setValue(null, $previousApp);
            Hilos::$sr = $masterRouter;
            Hilos::$rt = $previousRt;
        }
    }

    private function finishAuthenticatedHandoff(
        DeliveryFlowClient $client,
        PerInstanceIdentityTestWorker $worker,
        WebSocketPageSubscribeSignalDTO $request,
        string $answerType,
    ): SignalDTO {
        self::assertTrue($client->isDeliveryPending($request->page, $request->deliveryId));
        $answer = $this->nextWorkerHandoffFrame($worker, $answerType);
        $this->queueServingWorkerReply($this->master, $answer);
        self::assertTrue($client->isDeliveryPending($request->page, $request->deliveryId));
        $complete = $this->nextWorkerHandoffFrame($worker, SignalConstants::DELIVERY_COMPLETE);
        self::assertSame($request->deliveryId, $complete->data->data->deliveryId);
        $this->queueServingWorkerReply($this->master, $complete);
        self::assertFalse($client->isDeliveryPending($request->page, $request->deliveryId));
        self::assertSame([], $this->pending());
        self::assertNull($worker->router->getNextQueuedSignal());

        return $answer;
    }

    private function openKeepPolicyPage(
        DeliveryFlowClient $client, WorkerClient $link, WorkerDaemonClient $ipc,
        PerInstanceIdentityTestWorker $worker, AgentInterface $agent, string $page,
    ): SignalDTO {
        $this->worker->useWorkerAdmission = true;
        try {
            $client->acceptJson(json_encode([
                'type' => SignalTypeConstants::PAGE_SUBSCRIBE, 'page' => $page, 'params' => ['sort' => 'initial'],
            ], JSON_THROW_ON_ERROR));
            $this->master->drain();
            $link->write();
            $ipc->read();
            $request = $ipc->getNextMessage();
            self::assertInstanceOf(DaemonAgentMessageDTO::class, $request);
            $worker->deliver($request);

            $probe = $worker->router->getNextQueuedSignal();
            self::assertSame(PageHandoffIdentity::PROBE, $probe?->meta[PageHandoffIdentity::META_PROOF] ?? null);
            $ipc->send(new WorkerAgentMessageDTO($agent->getId(), $probe));
            $ipc->write();
            $link->read();
            $this->master->drain();
            $link->write();
            $ipc->read();
            $grant = $ipc->getNextMessage();
            self::assertInstanceOf(DaemonAgentMessageDTO::class, $grant);
            self::assertSame(PageHandoffIdentity::GRANTED, $grant->signal->meta[PageHandoffIdentity::META_PROOF]);
            $worker->deliver($grant);
            $this->flushLocalHandoffWorker($worker);
            return $request->signal;
        } finally {
            $this->worker->useWorkerAdmission = false;
        }
    }

    private function admitLocalHandoffWorker(PerInstanceIdentityTestWorker $worker): void
    {
        $this->grantLocalHandoffWorker($worker);
        $this->flushLocalHandoffWorker($worker);
    }

    private function grantLocalHandoffWorker(PerInstanceIdentityTestWorker $worker): void
    {
        $worker->deliver(array_pop($this->worker->requests));
        $probe = $worker->router->getNextQueuedSignal();
        self::assertSame(PageHandoffIdentity::PROBE, $probe?->meta[PageHandoffIdentity::META_PROOF] ?? null);
        $this->queueServingWorkerReply($this->master, $probe);
        $proof = array_pop($this->worker->requests);
        self::assertSame(PageHandoffIdentity::GRANTED, $proof?->signal->meta[PageHandoffIdentity::META_PROOF]);
        $worker->deliver($proof);
    }

    private function flushLocalHandoffWorker(PerInstanceIdentityTestWorker $worker): void
    {
        self::assertSame(SignalTypeConstants::RT_STALENESS, $worker->router->getNextQueuedSignal()?->signalName->getName());
        $answer = $worker->router->getNextQueuedSignal();
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $answer?->signalName->getName());
        $this->queueServingWorkerReply($this->master, $answer);
        $complete = $worker->router->getNextQueuedSignal();
        self::assertSame(SignalConstants::DELIVERY_COMPLETE, $complete?->signalName->getName());
        $this->queueServingWorkerReply($this->master, $complete);
        self::assertNull($worker->router->getNextQueuedSignal());
    }

    #[DataProvider('handoffProofLifetimes')]
    public function testRelayedHandoffAsksTheSocketAfterTheServingWorkersIdentityArrives(
        ?string $replacement, bool $placementInFlight, ?string $authorityEnds,
    ): void {
        $previousRt = Hilos::$rt;
        $previousCluster = Hilos::$cluster;
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $app->setValue(null, DeliveryFlowRelayHilos::class);
        [$client, $socket] = $this->connect();
        $page = PerInstancePublicIdentityPage::PAGE;
        $type = PerInstancePublicIdentityPage::SUBSCRIPTION_AGENT_TYPE;
        $acceptKey = $client->acceptKey;
        Hilos::$browser = new PerInstanceRosterIdentityBrowser();
        $socketRouter = Hilos::$sr;
        [$outbound, $socketLink, $replies] = $this->connectPeer('socket', 'serving');
        [, $socketRelayLink, $relayReplies] = $this->connectPeer('socket', 'relay', $outbound);
        [$inbound, $servingLink, $probes] = $this->connectPeer('serving', 'socket');
        [$relayInbound, $relayInboundLink, $relayInboundReader] = $this->connectPeer('serving', 'relay');
        $historical = in_array($authorityEnds, ['historical expiry', 'historical reassess', 'historical completed'], true);
        $workerLink = null;
        $workerReader = null;
        $replacementLink = null;
        $replacementReader = null;
        try {
            $socketRt = $this->handoffRuntime($acceptKey);
            $workerRt = $this->handoffRuntime($acceptKey);
            Hilos::$rt = $socketRt;
            $this->master->registerServer($outbound);
            $socketCluster = new ClusterContext();
            Hilos::$cluster = $socketCluster;
            $socketCluster->registerClientSignalSink($this->master);
            $socketLeadership = new SnapshotTestLeadership('socket', 1);
            $socketCluster->registerLeadership($socketLeadership);
            $socketPlacement = new ClusterPlacement(
                'socket', $this->createStub(PlacementMesh::class), $this->createStub(PlacementExecutor::class),
            );
            $socketCluster->registerPlacement($socketPlacement);
            $socketCluster->registerWorkerPlacement($socketPlacement);
            $this->announceHandoffPlacement($socketPlacement, $type, 'relay', 1);

            $this->subscribe($client, $page);
            $fact = $this->applyHandoffIdentity($this->master, $acceptKey);
            $this->master->drain();
            [$handoff] = $this->takePeerFrames($socketRelayLink, $relayReplies, 1);
            self::assertInstanceOf(PeerSignalDTO::class, $handoff);
            self::assertSame(SignalTypeConstants::PAGE_ACCESS_REASSESS, $handoff->signal->signalType->getType());
            if ($replacement === 'disconnect') {
                $client->close();
            } elseif ($replacement !== null) {
                $client->acceptJson(json_encode(['type' => 'page_unsubscribe', 'page' => $page], JSON_THROW_ON_ERROR));
                $this->master->drain();
                if ($replacement === 'reopen') {
                    $client->acceptJson(json_encode(['type' => 'page_subscribe', 'page' => $page], JSON_THROW_ON_ERROR));
                    $this->master->drain();
                }
                $this->takePeerFrames($socketRelayLink, $relayReplies, $replacement === 'reopen' ? 2 : 1);
            }

            $relay = $this->relayHandoffAttempt($handoff->signal);
            $serving = new DeliveryFlowMaster();
            $servingRouter = Hilos::$sr;
            $agents = $serving->getAgentManagerDaemon();
            $workerServer = new DeliveryFlowWorkerServer($agents);
            $serving->registerServer($workerServer);
            $serving->registerServer($inbound);
            $agent = new PerInstanceIdentityTestAgent('7');
            $worker = new PerInstanceIdentityTestWorker(2, $agent);
            Hilos::$sr = $servingRouter;
            Hilos::$rt = $workerRt;
            Hilos::$cluster = new ClusterContext();
            $servingLeadership = new SnapshotTestLeadership('socket', 1);
            Hilos::$cluster->registerLeadership($servingLeadership);
            $servingPlacement = $this->mountHandoffPlacement('serving', $type, '7', new PlacementId('socket', 1, 2));
            Hilos::$cluster->registerAgentSignalSink($serving);
            $locations = new ClusterClientLocation('serving');
            $locations->applySnapshot('socket', [$acceptKey]);
            Hilos::$cluster->registerClientLocation($locations);
            if ($historical) {
                $neighbor = new PerInstanceIdentityTestAgent('8');
                $worker->addFixtureAgent($neighbor);
                [$workerLink, $workerReader] = $this->connectSharedWorker($workerServer, $agents, $agent, $neighbor);
                $this->registerRegularWorker($workerLink, $workerReader, 2);
                $neighborKey = $acceptKey . '-neighbor';
                $neighborConsumer = SourceConsumer::page($neighborKey);
                $workerRt->connectionsSource()->add(RosterConnection::create($neighborKey, 8));
                $worker->router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO($neighborKey, $page));
                $worker->router->bindPageAgent($neighborKey, $page, $type, $neighbor->getIndex());
                $neighborMirror = $worker->router->pageSubscription($neighborKey);
                SourceInterestRegistry::register(SourceChange::KIND_RT, RosterRtContext::connections, $neighborConsumer);
                $hookOrder = [];
                $agent->onRelease = static function () use (&$hookOrder): void {
                    $hookOrder[] = ['agent release', ExecutionContext::currentAgentId()];
                };
                $worker->onPageRelease = static function () use (&$hookOrder): void {
                    $hookOrder[] = ['page release', ExecutionContext::currentAgentId()];
                };
                $agent->onStopping = static function () use (&$hookOrder): void {
                    $hookOrder[] = ['agent stop', ExecutionContext::currentAgentId()];
                };
            }
            self::assertSame($type, $relay->agentType);
            $relayInbound->onSignalReceived($relayInboundLink, $relay);
            $serving->drain();
            self::assertCount(1, $workerServer->requests);
            $worker->deliver(array_pop($workerServer->requests));
            self::assertNull($worker->router->getNextQueuedSignal());
            self::assertNull($worker->router->pageSubscription($acceptKey));
            if ($authorityEnds === 'before probe loss') {
                $token = $handoff->signal->data->deliveryId;
                Hilos::$sr = $socketRouter;
                Hilos::$rt = $socketRt;
                Hilos::$cluster = $socketCluster;
                $socketLink->close();
                $this->master->noteNodeUnreachable('serving', microtime(true));
                $this->master->drain();
                self::assertFalse($outbound->hasActiveLinkToNode('serving'));
                self::assertTrue($outbound->hasActiveLinkToNode('relay'));
                self::assertSame('relay', $this->pending()[$acceptKey][$token]->nodeId);
                $client->sendFrame('{"type":"neighbor","data":1}');
                $client->write();
                self::assertSame([], $this->read($socket));
                $client->now += (int) (2 * AgentConstants::START_DEADLINE_SECONDS * 1000);
                $client->onTick();
                self::assertFalse($client->isDeliveryPending($page, $token));
                self::assertSame([], $this->pending());

                $this->deliver($this->addressedPageReply($handoff->signal->data, false, 'late success'), $client);
                $client->write();
                [$frame] = $this->read($socket);
                self::assertSame(['neighbor', SignalConstants::SUBSCRIPTION_PAGE_ERROR], array_column($frame['data']['frames'], 'type'));
                self::assertSame(503, $frame['data']['frames'][1]['data']['httpCode']);
                $client->onTick();
                $client->write();
                self::assertSame([], $this->read($socket));

                Hilos::$sr = $servingRouter;
                Hilos::$rt = $workerRt;
                $worker->passAt(microtime(true) + AgentConstants::START_DEADLINE_SECONDS);
                self::assertSame([], SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::pageHandoff($token), SourceChange::KIND_RT));
                return;
            }
            $worker->applyConnectionUpdate($fact);
            $probe = $worker->router->getNextQueuedSignal();
            self::assertSame(PageHandoffIdentity::PROBE, $probe?->meta[PageHandoffIdentity::META_PROOF]);
            $this->queueServingWorkerReply($serving, $probe);
            [$query] = $this->takePeerFrames($servingLink, $probes, 1);
            self::assertInstanceOf(PeerClientSignalDTO::class, $query);
            self::assertNull($worker->router->pageSubscription($acceptKey));

            $servingCluster = Hilos::$cluster;
            Hilos::$sr = $socketRouter;
            Hilos::$rt = $socketRt;
            Hilos::$cluster = $socketCluster;
            if (!$placementInFlight) {
                $this->announceHandoffPlacement($socketPlacement, $type, 'serving', 2);
            }
            if ($replacement === null && !$placementInFlight) {
                $token = $handoff->signal->data->deliveryId;
                $original = $this->pending()[$acceptKey][$token];
                self::assertSame('relay', $original->nodeId);
                $meta = $query->signal->meta;
                unset($meta[PageHandoffIdentity::META_RELAY_FROM]);
                $meta[PageHandoffIdentity::META_CHALLENGE] = str_repeat('a', PageHandoffIdentity::CHALLENGE_BYTES * 2);
                $outbound->onClientSignalReceived($socketRelayLink, new PeerClientSignalDTO(
                    'relay',
                    'socket',
                    $acceptKey,
                    new SignalDTO($query->signal->signalSource, $query->signal->signalType, $query->signal->signalName, $query->signal->data, $meta),
                ));
                $this->master->drain();
                [$staleProof] = $this->takePeerFrames($socketRelayLink, $relayReplies, 1);
                self::assertSame(PageHandoffIdentity::REFUSED, $staleProof->signal->meta[PageHandoffIdentity::META_PROOF]);
                self::assertSame($original, $this->pending()[$acceptKey][$token]);
            }
            if ($authorityEnds === 'probe' || $authorityEnds === 'expiry') {
                $token = $handoff->signal->data->deliveryId;
                $original = $this->pending()[$acceptKey][$token];
                $this->announceHandoffPlacement($socketPlacement, $type, 'serving', 2);
                $socketLeadership->leader = null;
                $socketLeadership->currentTerm = 2;
                PlacementTopicsFixture::recognize($socketPlacement, 'next', 2);
                $outbound->onClientSignalReceived($socketLink, $query);
                $this->master->drain();
                [$denied] = $this->takePeerFrames($socketLink, $replies, 1);
                self::assertSame(PageHandoffIdentity::REFUSED, $denied->signal->meta[PageHandoffIdentity::META_PROOF]);
                self::assertSame($original, $this->pending()[$acceptKey][$token]);
                self::assertTrue($client->isDeliveryPending($page, $token));

                if ($authorityEnds === 'expiry') {
                    Hilos::$cluster = $servingCluster;
                    Hilos::$sr = $servingRouter;
                    Hilos::$rt = $workerRt;
                    $inbound->onSignalReceived($servingLink, $denied);
                    $serving->drain();
                    $worker->deliver(array_pop($workerServer->requests));
                    $worker->passAt(microtime(true) + AgentConstants::START_DEADLINE_SECONDS);
                    $this->queueServingWorkerReply($serving, $worker->router->getNextQueuedSignal());
                    [$expired] = $this->takePeerFrames($servingLink, $probes, 1);
                    self::assertNull($worker->router->pageSubscription($acceptKey));

                    Hilos::$cluster = $socketCluster;
                    Hilos::$sr = $socketRouter;
                    Hilos::$rt = $socketRt;
                    $outbound->onClientSignalReceived($socketLink, $expired);
                    $this->master->drain();
                    self::assertFalse($client->isDeliveryPending($page, $token));
                    self::assertArrayNotHasKey($token, $this->pending()[$acceptKey] ?? []);
                    $client->write();
                    self::assertSame([SignalConstants::SUBSCRIPTION_PAGE_ERROR], array_column($this->read($socket), 'type'));
                    return;
                }

                $this->announceHandoffPlacement($socketPlacement, $type, 'serving', 2, 'next', 2);
                $outbound->onClientSignalReceived($socketLink, $query);
                $this->master->drain();
                [$unconfirmed] = $this->takePeerFrames($socketLink, $replies, 1);
                self::assertSame(PageHandoffIdentity::REFUSED, $unconfirmed->signal->meta[PageHandoffIdentity::META_PROOF]);
                $socketLeadership->leader = 'next';
                $socketLeadership->currentTerm = 2;
                PlacementTopicsFixture::recognize($socketPlacement, 'next', 2);
                $this->announceHandoffPlacement($socketPlacement, $type, 'serving', 2, 'next', 2);
            }
            $outbound->onClientSignalReceived($socketLink, $query);
            $this->master->drain();
            [$proof] = $this->takePeerFrames($socketLink, $replies, 1);
            self::assertInstanceOf(PeerSignalDTO::class, $proof);
            self::assertSame($replacement === null ? PageHandoffIdentity::GRANTED : PageHandoffIdentity::REFUSED,
                $proof->signal->meta[PageHandoffIdentity::META_PROOF]);
            if ($replacement === null) {
                self::assertSame('serving', $this->pending()[$acceptKey][$handoff->signal->data->deliveryId]->nodeId);
            }
            if ($authorityEnds === 'after probe loss') {
                $this->master->noteNodeUnreachable('serving', microtime(true));
                $this->master->drain();
                self::assertFalse($client->isDeliveryPending($page, $handoff->signal->data->deliveryId));
                self::assertSame([], $this->pending());
                $client->write();
                self::assertSame([['type' => 'page_resubscribe', 'data' => ['page' => $page, 'params' => []]]], $this->read($socket));
                return;
            }

            Hilos::$cluster = $servingCluster;
            Hilos::$sr = $servingRouter;
            Hilos::$rt = $workerRt;
            if ($replacement === null) {
                foreach (['socket', 'relay'] as $claimedOrigin) {
                    $relayInbound->onSignalReceived($relayInboundLink, new PeerSignalDTO(
                        $claimedOrigin, 'serving', $type, '7', $proof->signal,
                    ));
                    $serving->drain();
                    self::assertSame([], $workerServer->requests);
                    self::assertNull($worker->router->pageSubscription($acceptKey));
                }
            }
            if ($authorityEnds === 'grant') {
                $servingLeadership->leader = 'next';
                $servingLeadership->currentTerm = 2;
                PlacementTopicsFixture::recognize($servingPlacement, 'next', 2);
            } elseif ($authorityEnds === 'probe') {
                $servingLeadership->leader = 'next';
                $servingLeadership->currentTerm = 2;
                PlacementTopicsFixture::recognize($servingPlacement, 'next', 2);
                $this->announceHandoffPlacement($servingPlacement, $type, 'serving', 2, 'next', 2);
            }
            $inbound->onSignalReceived($servingLink, $proof);
            $serving->drain();
            if ($authorityEnds === 'grant') {
                self::assertSame([], $workerServer->requests);
                self::assertNull($worker->router->pageSubscription($acceptKey));
                return;
            }
            self::assertCount(1, $workerServer->requests);
            $worker->deliver(array_pop($workerServer->requests));
            if ($replacement !== null) {
                self::assertNull($worker->router->pageSubscription($acceptKey));
                self::assertNull($worker->router->getNextQueuedSignal());
                return;
            }

            self::assertSame($handoff->signal->data->deliveryId, $worker->router->pageSubscription($acceptKey)?->deliveryId);
            self::assertSame(SignalTypeConstants::RT_STALENESS, $worker->router->getNextQueuedSignal()?->signalName->getName());
            $answer = $worker->router->getNextQueuedSignal();
            self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $answer?->signalName->getName());
            $this->queueServingWorkerReply($serving, $answer);
            $complete = $worker->router->getNextQueuedSignal();
            self::assertSame(SignalConstants::DELIVERY_COMPLETE, $complete?->signalName->getName());
            $this->queueServingWorkerReply($serving, $complete);
            [$reply, $finished] = $this->takePeerFrames($servingLink, $probes, 2);
            self::assertInstanceOf(PeerClientSignalDTO::class, $reply);
            self::assertInstanceOf(PeerClientSignalDTO::class, $finished);
            self::assertSame([], $this->pending($serving));
            $token = $handoff->signal->data->deliveryId;
            if ($historical) {
                $agentId = $agent->getId();
                $consumer = SourceConsumer::page($acceptKey);
                self::assertSame([RosterRtContext::connections], SourceInterestRegistry::collectionsOfConsumer($consumer, SourceChange::KIND_RT));
                self::assertNull($worker->idleDeadline($agentId));
                $order = new PlacementId('socket', 1, 2);
                $servingPlacement->beginLocalPlacementRecovery($agentId, $order);
                $servingPlacement->suspendLocalPlacement($agentId, $order);
                $workerServer->revokePlacement($type, $agent->getIndex(), immediateStartSink: $serving);
                self::assertFalse($agents->isAgentStarted($agentId));
                $stop = WorkerDTO::factoryWorkerDTO(trim($this->drainWorkerBytes($workerLink, $workerReader)));
                self::assertInstanceOf(AgentStopDTO::class, $stop);
                self::assertSame($agentId, $stop->agentId);
                $worker->deliver($stop);
                $serving->drain();
                self::assertNotNull($servingPlacement->placementRecovery($agentId));
                self::assertSame([], $this->pending($serving));
            }

            Hilos::$sr = $socketRouter;
            Hilos::$rt = $socketRt;
            if ($historical) {
                Hilos::$cluster = $socketCluster;
                if ($authorityEnds === 'historical completed') {
                    $outbound->onClientSignalReceived($socketLink, $reply);
                    $outbound->onClientSignalReceived($socketLink, $finished);
                    $this->master->drain();
                    self::assertSame([], $this->pending());
                    $client->write();
                    self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($this->read($socket), 'type'));
                } else {
                    self::assertTrue($client->isDeliveryPending($page, $token));
                    self::assertSame('serving', $this->pending()[$acceptKey][$token]->nodeId);
                }
                $this->announceHandoffPlacement($socketPlacement, $type, 'next-owner', 3);
                self::assertSame('next-owner', $socketPlacement->locate($type, '7')->nodeId);
                if ($authorityEnds === 'historical expiry') {
                    $client->sendFrame('{"type":"neighbor","data":1}');
                    $client->now += (int) (2 * AgentConstants::START_DEADLINE_SECONDS * 1000);
                    $client->onTick();
                    self::assertFalse($client->isDeliveryPending($page, $token));
                } else {
                    $this->applyHandoffIdentity($this->master, $acceptKey, null);
                    $this->master->drain();
                    self::assertNotSame($token, Hilos::$sr->pageSubscription($acceptKey)?->deliveryId);
                }
                self::assertTrue($socketLink->hasPendingWrite(), 'The release must use the historical peer link');
                [$release] = $this->takePeerFrames($socketLink, $replies, 1);
                self::assertInstanceOf(PeerSignalDTO::class, $release);
                self::assertSame('serving', $release->targetNodeId);
                self::assertSame($type, $release->agentType);
                self::assertSame('7', $release->agentIndex);
                self::assertSame($acceptKey, $release->signal->data->acceptKey);
                self::assertSame($page, $release->signal->signalName->getName());
                self::assertSame(SignalTypeConstants::PAGE_UNSUBSCRIBE, $release->signal->signalType->getType());
                self::assertSame($token, $release->signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID]);
                if ($authorityEnds === 'historical expiry') {
                    $this->assertSocketHandoffExpiry($client, $socket, $page, $token);
                    [, $replacementLink, $replacementReader] = $this->connectPeer('socket', 'next-owner', $outbound);
                    $client->acceptJson(json_encode(['type' => 'page_subscribe', 'page' => $page], JSON_THROW_ON_ERROR));
                    $this->master->drain();
                }
                $replacementSubscription = $socketRouter->pageSubscription($acceptKey);
                self::assertNotNull($replacementSubscription?->deliveryId);
                self::assertNotSame($token, $replacementSubscription->deliveryId);
                $replacementPending = $this->pending()[$acceptKey][$replacementSubscription->deliveryId];
                Hilos::$sr = $servingRouter;
                Hilos::$rt = $workerRt;
                Hilos::$cluster = $servingCluster;
                self::assertTrue($inbound->hasActiveLinkToNode('socket'));
                [, $nextLink, $nextReader] = $this->connectPeer('serving', 'next-owner', $inbound);
                try {
                    $inbound->onSignalReceived($servingLink, $release);
                    $serving->drain();
                    $held = $this->heldAgentFrames($serving);
                    $this->announceHandoffPlacement($servingPlacement, $type, 'next-owner', 3);
                    self::assertSame('next-owner', $servingPlacement->locate($type, '7')->nodeId);
                    $inbound->onSignalReceived($servingLink, $release);
                    $serving->drain();
                    $nextLink->write();
                    self::assertSame('', $this->readBytes($nextReader), 'The next worker must receive no release frame');
                    self::assertSame([], $held, 'The historical master must create no recovery hold');
                    self::assertSame([], $this->heldAgentFrames($serving, released: true));
                    self::assertSame(0, $workerServer->startRequests);
                    self::assertSame([], $workerServer->requests);
                    self::assertSame('', $this->drainWorkerBytes($workerLink, $workerReader));
                    self::assertSame([], $this->pending($serving));
                    self::assertNull($worker->router->pageSubscription($acceptKey));
                    self::assertSame([], SourceInterestRegistry::collectionsOfConsumer($consumer, SourceChange::KIND_RT));
                    self::assertSame([], SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::pageHandoff($token), SourceChange::KIND_RT));
                    self::assertSame([['agent release', $agentId], ['page release', $agentId], ['agent stop', $agentId]], $hookOrder);
                    self::assertSame($neighborMirror, $worker->router->pageSubscription($neighborKey));
                    self::assertSame([RosterRtContext::connections],
                        SourceInterestRegistry::collectionsOfConsumer($neighborConsumer, SourceChange::KIND_RT));
                    $neighborCalls = 0;
                    $neighbor->onSubscribe = static function () use ($neighborKey, &$neighborCalls): void {
                        self::assertSame(8, PageHandoffIdentity::current($neighborKey)?->userId);
                        ++$neighborCalls;
                    };
                    $workerLink->sendInTurn(new DaemonAgentMessageDTO($neighbor->getId(), new SignalDTO(
                        new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                        new SignalName($page), new WebSocketPageSubscribeSignalDTO($neighborKey, $page),
                    ))->toJson(), $neighbor->getId());
                    $worker->deliver(WorkerDTO::factoryWorkerDTO(trim($this->drainWorkerBytes($workerLink, $workerReader))));
                    self::assertSame(1, $neighborCalls);

                    Hilos::$sr = $socketRouter;
                    Hilos::$rt = $socketRt;
                    Hilos::$cluster = $socketCluster;
                    $outbound->onClientSignalReceived($socketLink, $reply);
                    $outbound->onClientSignalReceived($socketLink, $finished);
                    $this->master->drain();
                    self::assertSame($replacementSubscription, $socketRouter->pageSubscription($acceptKey));
                    self::assertSame($replacementPending, $this->pending()[$acceptKey][$replacementSubscription->deliveryId]);
                    self::assertTrue($client->isDeliveryPending($page, $replacementSubscription->deliveryId));
                    $client->write();
                    self::assertSame([], $this->read($socket));
                } finally {
                    $nextLink->close();
                    socket_close($nextReader);
                }
                return;
            }
            $this->deliver($reply->signal, $client, peer: true);
            $client->write();
            self::assertSame([], $this->read($socket));
            $this->deliver($finished->signal, $client, peer: true);
            $client->write();
            self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($this->read($socket), 'type'));
            $client->acceptJson(json_encode(['type' => 'page_subscribe', 'page' => $page], JSON_THROW_ON_ERROR));
            $this->deliver($reply->signal, $client, peer: true);
            $client->write();
            self::assertSame([], $this->read($socket));
        } finally {
            if (isset($neighborConsumer)) {
                SourceInterestRegistry::releaseConsumer($neighborConsumer);
            }
            $replacementLink?->close();
            if ($replacementReader !== null) {
                socket_close($replacementReader);
            }
            $workerLink?->close();
            if ($workerReader !== null) {
                socket_close($workerReader);
            }
            $socketLink->close();
            $socketRelayLink->close();
            $servingLink->close();
            $relayInboundLink->close();
            socket_close($replies);
            socket_close($relayReplies);
            socket_close($probes);
            socket_close($relayInboundReader);
            Hilos::$sr = $socketRouter;
            Hilos::$rt = $previousRt;
            Hilos::$cluster = $previousCluster;
            $app->setValue(null, $previousApp);
        }
    }

    /** @return iterable<string, array{string, bool, bool}> Placement and attempt changes around the IPC write */
    public static function grantWriteBoundaries(): iterable
    {
        yield 'policy order lost in the RT stream' => ['policy loss', false, false];
        yield 'policy order lost in the IPC output buffer' => ['policy loss', true, false];
        yield 'policy order lost after the IPC line starts' => ['policy loss', true, true];
        yield 'serving attempt gone before peer ingress' => ['expired at ingress', true, false];
        yield 'serving attempt gone after the RT turn' => ['expired after turn', true, false];
        yield 'serving attempt and order survive until write' => ['policy current', true, false];
        yield 'fallback leader lost after the RT turn' => ['leader loss', true, false];
        yield 'fallback leader survives until write' => ['leader current', true, false];
    }

    /**
     * @param string $ending Which serving fact changes before the write
     * @param bool $released Whether the grant has passed the RT turn when the fact changes
     * @param bool $started Whether part of the IPC line has been written
     */
    #[DataProvider('grantWriteBoundaries')]
    public function testPageGrantRechecksPlacementWhenItsWorkerIpcTurnArrives(string $ending, bool $released, bool $started): void
    {
        $previousRt = Hilos::$rt;
        $previousCluster = Hilos::$cluster;
        $previousRouter = Hilos::$sr;
        $appClass = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $appClass->setValue(null, DeliveryFlowRelayHilos::class);
        $master = new DeliveryFlowMaster();
        $agents = $master->getAgentManagerDaemon();
        $workers = new class ($agents) extends WorkerServer {
            public function __construct(AgentManagerDaemon $agents)
            {
                new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($this, $agents);
            }

            protected function onStart(): void
            {
            }
        };
        $master->registerServer($workers);
        [$peer, $peerLink, $peerReader] = $this->connectPeer('serving', 'socket');
        $master->registerServer($peer);

        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        self::assertTrue(socket_set_nonblock($pair[0]));
        self::assertTrue(socket_set_nonblock($pair[1]));
        self::assertTrue(socket_set_option($pair[0], SOL_SOCKET, SO_SNDBUF, 4096));
        $link = new WorkerClient($pair[0], $agents, $workers);
        try {
            Hilos::$cluster = new ClusterContext();
            $leaderFallback = in_array($ending, ['leader loss', 'leader current'], true);
            $leadership = new SnapshotTestLeadership($leaderFallback ? 'serving' : 'socket', 1);
            Hilos::$cluster->registerLeadership($leadership);
            Hilos::$cluster->registerAgentSignalSink($master);
            $agent = $leaderFallback ? new DeliveryFlowGuestAgent() : new PerInstanceIdentityTestAgent('7');
            $type = $agent->getType();
            $index = $agent->getIndex();
            $agentId = $agent->getId();
            $order = $leaderFallback ? null : new PlacementId('socket', 1, 2);
            if ($order === null) {
                $placement = new ClusterPlacement('serving', $this->createStub(PlacementMesh::class), $this->createStub(PlacementExecutor::class));
            } else {
                $placement = $this->mountHandoffPlacement('serving', $type, $index, $order);
                $this->announceHandoffPlacement($placement, $type, 'serving', 2);
                self::assertEquals($order, $placement->confirmedLocalWorkerOrder($agentId));
            }
            Hilos::$cluster->registerWorkerPlacement($placement);

            $daemon = new class ($type, $index) extends AbstractAgentDaemon {
                public function __construct(private readonly string $type, ?string $index)
                {
                    $this->agentIndex = $index;
                }

                public function getType(): string
                {
                    return $this->type;
                }

                public function requiresMonopolisticProcess(): bool
                {
                    return false;
                }
            };
            $daemon->setWorkerClient($link);
            $agents->addAgent($agentId, $daemon, 1, false);
            new ReflectionMethod(AbstractServer::class, 'addClient')->invoke($workers, $link);
            $this->registerRegularWorker($link, $pair[1], 1);
            $stream = new RtSyncStreamChannel(static function (): void {}, static function (): void {}, static function (): void {});
            new ReflectionProperty(WorkerClient::class, 'rtSyncStream')->setValue($link, $stream);

            $page = PerInstancePublicIdentityPage::PAGE;
            $params = $started ? ['padding' => str_repeat('x', 65536)] : [];
            $request = new WebSocketPageSubscribeSignalDTO('queued-grant', $page, $params, deliveryId: 'queued-grant:1');
            $identity = new PageHandoffIdentity(DeliveryFlowSessionRuntime::connections, $leaderFallback ? null : 7, 101);
            $locations = new ClusterClientLocation('serving');
            $locations->applySnapshot('socket', [$request->acceptKey]);
            Hilos::$cluster->registerClientLocation($locations);
            $router = Hilos::$sr;
            $calls = 0;
            $agent->onSubscribe = static function () use (&$calls): void {
                ++$calls;
            };
            $worker = new PerInstanceIdentityTestWorker(1, $agent);
            Hilos::$sr = $router;
            Hilos::$browser = new PerInstanceRosterIdentityBrowser();
            Hilos::$rt = new DeliveryFlowSessionRuntime();
            Hilos::$rt->configure();
            Hilos::$rt->connectionsSource()->add(SessionViewConnection::create($request->acceptKey, $identity->userId, sessionId: 101));
            SourceInterestRegistry::markReady(SourceChange::KIND_RT, DeliveryFlowSessionRuntime::connections);
            $grant = $this->workerPlacementGrant($master, $peer, $peerLink, $link, $pair[1], $worker, $agent, $request, $identity);
            $pendingIndex = SignalDispatcherFixture::owner($master)->pendingPageIndex();
            $pending = $pendingIndex->get($request->acceptKey, $request->deliveryId);
            self::assertInstanceOf(PendingPageDelivery::class, $pending);
            self::assertSame($agentId, $pending->agentId);
            self::assertNull($pending->nodeId);
            self::assertEquals($order, $pending->placementOrder);
            self::assertEquals($order, PageHandoffIdentity::workerOrder($grant->meta));

            if ($ending === 'expired at ingress') {
                $this->expireWorkerGrant($master, $worker, $request);
            }
            $stream->send(new RtSyncCreatedSignalData(
                DeliveryFlowSessionRuntime::connections, $request->acceptKey, [StateHilosConnection::userId => $identity->userId],
            ));
            $peer->onSignalReceived($peerLink, PeerDTO::fromWire(new PeerSignalDTO('socket', 'serving', $type, $index, $grant)->toJson()));
            $master->drain();
            $waiting = new ReflectionProperty(WorkerClient::class, 'waitingInTurn');
            $bytes = '';
            if ($released) {
                $link->send('{"neighbor":1}');
                if ($ending === 'policy loss') {
                    $link->sendAgentStop($type, $index);
                }
                while ($stream->pump(new RtWorkBudget())) {
                }
                self::assertTrue($link->hasPendingWrite());
                self::assertSame([], $waiting->getValue($link));
                $admissions = new ReflectionProperty(WorkerClient::class, 'writePermissions')->getValue($link);
                self::assertSame($ending === 'expired at ingress' ? 0 : 1, $admissions?->count() ?? 0);
                $link->send('{"neighbor":2}');
                if ($started) {
                    $link->write();
                    $bytes = $this->readBytes($pair[1]);
                    self::assertStringStartsWith("{\"neighbor\":1}\n{", $bytes);
                    self::assertSame(1, substr_count($bytes, "\n"));
                    self::assertTrue($link->hasPendingWrite());
                }
            } else {
                self::assertSame([$agentId => 1], $waiting->getValue($link));
            }

            if ($ending === 'expired after turn') {
                self::assertSame($pending, $pendingIndex->get($request->acceptKey, $request->deliveryId));
                self::assertSame('', $this->readBytes($pair[1]));
                $this->expireWorkerGrant($master, $worker, $request);
            } elseif ($ending === 'policy loss') {
                $leadership->leader = null;
                $leadership->currentTerm = 2;
                PlacementTopicsFixture::recognize($placement, 'next', 2);
                self::assertNull($placement->confirmedLocalWorkerOrder($agentId));
            } elseif ($ending === 'leader loss' || $ending === 'leader current') {
                self::assertSame($pending, $pendingIndex->get($request->acceptKey, $request->deliveryId));
                self::assertNull($worker->router->pageSubscription($request->acceptKey));
                if ($ending === 'leader loss') {
                    // The stop queues its ledger cleanup behind work already in the master.
                    SignalDispatcherFixture::queue($master, static function (): Generator {
                        yield;
                        for ($step = 0; $step < 256; $step++) {
                            yield;
                        }
                    });
                    $leadership->leader = 'next';
                    $leadership->currentTerm = 2;
                    $workers->onLostSingletonHost();
                    self::assertSame('next', $placement->locate($type, $index)->nodeId);
                    self::assertFalse($agents->hasAgent($agentId));
                    self::assertSame($pending, $pendingIndex->get($request->acceptKey, $request->deliveryId));
                }
            }
            if ($order !== null && $ending !== 'policy loss') {
                self::assertEquals($order, $placement->confirmedLocalWorkerOrder($agentId));
            }

            while ($stream->pump(new RtWorkBudget())) {
            }
            self::assertSame([], $waiting->getValue($link));
            $bytes .= $this->drainWorkerBytes($link, $pair[1]);
            if ($released) {
                $lines = explode("\n", trim($bytes));
                self::assertSame('{"neighbor":1}', array_shift($lines));
                $granted = in_array($ending, ['policy current', 'leader current'], true);
                if ($started || $granted) {
                    $message = WorkerDTO::factoryWorkerDTO(array_shift($lines));
                    self::assertInstanceOf(DaemonAgentMessageDTO::class, $message);
                    self::assertSame($agentId, $message->agentId);
                    self::assertEquals($grant, $message->signal);
                    if ($granted) {
                        $worker->deliver($message);
                    }
                }
                if ($ending === 'policy loss') {
                    $stop = WorkerDTO::factoryWorkerDTO(array_shift($lines));
                    self::assertInstanceOf(AgentStopDTO::class, $stop);
                }
                self::assertSame('{"neighbor":2}', array_shift($lines));
                if ($ending === 'leader loss') {
                    self::assertCount(1, $lines);
                    $stop = WorkerDTO::factoryWorkerDTO(array_shift($lines));
                    self::assertInstanceOf(AgentStopDTO::class, $stop);
                    self::assertSame($agentId, $stop->agentId);
                    $master->drain();
                    self::assertNull($pendingIndex->get($request->acceptKey, $request->deliveryId));
                }
                self::assertSame([], $lines);
                self::assertSame($granted ? 1 : 0, $calls);
                self::assertSame($granted ? $request->deliveryId : null, $worker->router->pageSubscription($request->acceptKey)?->deliveryId);
            } else {
                self::assertSame('', $bytes);
            }

            if ($ending === 'policy loss') {
                $this->announceHandoffPlacement($placement, $type, 'serving', 2, 'next', 2);
                self::assertNull($placement->confirmedLocalWorkerOrder($agentId));
                $leadership->leader = 'next';
                $leadership->currentTerm = 2;
                PlacementTopicsFixture::recognize($placement, 'next', 2);
                $this->announceHandoffPlacement($placement, $type, 'serving', 2, 'next', 2);
                self::assertEquals($order, $placement->confirmedLocalWorkerOrder($agentId));
                self::assertSame(0, $calls);
                $nextRequest = new WebSocketPageSubscribeSignalDTO($request->acceptKey, $page, deliveryId: 'queued-grant:2');
                $grant = $this->workerPlacementGrant($master, $peer, $peerLink, $link, $pair[1], $worker, $agent, $nextRequest, $identity);
                $peer->onSignalReceived($peerLink, PeerDTO::fromWire(new PeerSignalDTO('socket', 'serving', $type, $index, $grant)->toJson()));
                $master->drain();
                $message = WorkerDTO::factoryWorkerDTO(trim($this->drainWorkerBytes($link, $pair[1])));
                self::assertInstanceOf(DaemonAgentMessageDTO::class, $message);
                self::assertEquals($grant, $message->signal);
                $worker->deliver($message);
                self::assertSame(1, $calls);
                self::assertSame($nextRequest->deliveryId, $worker->router->pageSubscription($request->acceptKey)?->deliveryId);
            }
        } finally {
            $link->close();
            socket_close($pair[1]);
            $peerLink->close();
            socket_close($peerReader);
            SourceInterestRegistry::releaseConsumer(SourceConsumer::page('queued-grant'));
            SourceInterestRegistry::releaseConsumer(SourceConsumer::pageHandoff('queued-grant:1'));
            SourceInterestRegistry::releaseConsumer(SourceConsumer::pageHandoff('queued-grant:2'));
            Hilos::$rt = $previousRt;
            Hilos::$cluster = $previousCluster;
            Hilos::$sr = $previousRouter;
            $appClass->setValue(null, $previousApp);
        }
    }

    private function workerPlacementGrant(
        DeliveryFlowMaster $master,
        PeerServer $peer,
        PeerLink $peerLink,
        WorkerClient $link,
        Socket $reader,
        PerInstanceIdentityTestWorker $worker,
        AgentInterface $agent,
        WebSocketPageSubscribeSignalDTO $request,
        PageHandoffIdentity $identity,
    ): SignalDTO {
        $subscribe = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName($request->page), $request, $identity->toMeta());
        $peer->onSignalReceived($peerLink, PeerDTO::fromWire(
            new PeerSignalDTO('socket', 'serving', $agent->getType(), $agent->getIndex(), $subscribe)->toJson(),
        ));
        $master->drain();
        $message = WorkerDTO::factoryWorkerDTO(trim($this->drainWorkerBytes($link, $reader)));
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $message);
        self::assertSame($agent->getId(), $message->agentId);
        self::assertSame($request->deliveryId, $message->signal->data->deliveryId);
        $worker->deliver($message);
        $probe = $this->nextWorkerHandoffFrame($worker, SignalTypeConstants::PAGE_ACCESS_REASSESS);
        return new SignalDTO(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS),
            new SignalName($request->page),
            $request,
            [
                ...$message->signal->meta,
                PageHandoffIdentity::META_PROOF => PageHandoffIdentity::GRANTED,
                PageHandoffIdentity::META_CHALLENGE => $probe->meta[PageHandoffIdentity::META_CHALLENGE],
            ],
        );
    }

    private function expireWorkerGrant(
        DeliveryFlowMaster $master, PerInstanceIdentityTestWorker $worker, WebSocketPageSubscribeSignalDTO $request,
    ): void {
        $worker->passAt(microtime(true) + AgentConstants::START_DEADLINE_SECONDS);
        $terminal = $this->nextWorkerHandoffFrame($worker, SignalTypeConstants::PAGE_ACCESS_REASSESS);
        self::assertSame($request->deliveryId, $terminal->meta[PageHandoffIdentity::META_TERMINAL_REFUSAL]);
        $this->queueServingWorkerReply($master, $terminal);
        self::assertArrayNotHasKey($request->deliveryId, $this->pending($master)[$request->acceptKey] ?? []);
    }

    /**
     * Drain the registration reply before the test queues its own IPC frames.
     *
     * @param WorkerClient $link Master's end of the IPC pair
     * @param Socket $workerSocket Worker's end of the same pair
     * @param int $workerIndex Regular worker slot named in the registration
     */
    private function registerRegularWorker(WorkerClient $link, Socket $workerSocket, int $workerIndex): void
    {
        $bytes = new WorkerRegisterDTO($workerIndex, monopolistic: false, launch: 1)->toJson() . "\n";
        self::assertSame(strlen($bytes), socket_write($workerSocket, $bytes));
        $link->read();
        self::assertTrue($link->isRegistered());

        $ack = WorkerDTO::factoryWorkerDTO(trim($this->drainWorkerBytes($link, $workerSocket)));
        self::assertInstanceOf(WorkerRegisteredDTO::class, $ack);
        self::assertSame($workerIndex, $ack->workerIndex);
        self::assertFalse($ack->monopolistic);
    }

    private function drainWorkerBytes(WorkerClient $link, Socket $reader): string
    {
        $bytes = '';
        for ($round = 0; $round < 64 && $link->hasPendingWrite(); $round++) {
            $link->write();
            $bytes .= $this->readBytes($reader);
        }
        self::assertFalse($link->hasPendingWrite());
        return $bytes;
    }

    /**
     * @param DeliveryFlowWorkerServer $server Server that owns the IPC link
     * @param DeliveryFlowAgentManagerDaemon $agents Roster shared by the server and serving master
     * @param AgentInterface ...$workerAgents Instances sharing the regular worker
     * @return array{WorkerClient, Socket} Master link and the worker's end of the pair
     */
    private function connectSharedWorker(
        DeliveryFlowWorkerServer $server,
        DeliveryFlowAgentManagerDaemon $agents,
        AgentInterface ...$workerAgents,
    ): array {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        self::assertTrue(socket_set_nonblock($pair[0]));
        self::assertTrue(socket_set_nonblock($pair[1]));
        $link = new WorkerClient($pair[0], $agents, $server);
        new ReflectionProperty(WorkerClient::class, 'workerIndex')->setValue($link, 2);
        new ReflectionMethod(AbstractServer::class, 'addClient')->invoke($server, $link);
        $agents->usesRoster = true;
        foreach ($workerAgents as $agent) {
            $daemon = $this->createStub(AgentDaemonInterface::class);
            $daemon->method('hasWorkerClient')->willReturn(true);
            $daemon->method('getWorkerClient')->willReturn($link);
            $agents->addAgent($agent->getId(), $daemon, 2, false);
        }

        return [$link, $pair[1]];
    }

    private function announceHandoffPlacement(
        ClusterPlacement $placement,
        string $type,
        string $host,
        int $sequence,
        string $leader = 'socket',
        int $term = 1,
        ?string $index = '7',
        ?int $revision = null,
    ): void {
        $order = new PlacementId('socket', 1, $sequence);
        $record = new PlacementRecord($type, $index, $host, PlacementState::Started, placementId: $order, workerStarted: true);
        PlacementTopicsFixture::receiveView($placement, $leader, new PlacementView(
            $leader, [$host => [new PeerPlacedAgentEntry($type, $index)]], new PlacementSnapshot($leader, $term, $revision ?? $sequence, [$record]),
        ));
    }

    private function mountHandoffPlacement(string $node, string $type, ?string $index, PlacementId $order): ClusterPlacement
    {
        $executor = $this->createStub(PlacementExecutor::class);
        $executor->method('placementProfile')->willReturn(ResourceProfile::none());
        $executor->method('executePlacement')->willReturn(1);
        $executor->method('placedWorkerId')->willReturn(1);
        $mesh = $this->createStub(PlacementMesh::class);
        $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
        $placement = new ClusterPlacement($node, $mesh, $executor);
        Hilos::$cluster->registerPlacement($placement);
        PlacementTopicsFixture::recognize($placement, $order->leaderNodeId, $order->term);
        PlaceRequestFixture::receive($placement, $order->leaderNodeId, new PeerPlaceAgentDTO($type, $index, $order));
        $placement->noteAgentStarted($type, $index, placementId: $order);
        return $placement;
    }

    private function relayHandoffAttempt(SignalDTO $handoff): PeerSignalDTO
    {
        $previousRouter = Hilos::$sr;
        $previousCluster = Hilos::$cluster;
        $type = PerInstancePublicIdentityPage::SUBSCRIPTION_AGENT_TYPE;
        [$peer, $link, $reader] = $this->connectPeer('relay', 'serving');
        [, $socketLink, $socketReader] = $this->connectPeer('relay', 'socket', $peer);
        try {
            $relay = new DeliveryFlowMaster();
            $relay->registerServer(new DeliveryFlowWorkerServer());
            $relay->registerServer($peer);
            $placement = $this->beginRelayRecovery($type, '7');
            Hilos::$cluster->registerAgentSignalSink($relay);
            $incoming = PeerDTO::fromWire(new PeerSignalDTO('socket', 'relay', $type, '7', $handoff)->toJson());
            self::assertInstanceOf(PeerSignalDTO::class, $incoming);
            $peer->onSignalReceived($socketLink, $incoming);
            $relay->drain();
            self::assertCount(1, $this->heldAgentFrames($relay));
            $this->announceHandoffPlacement($placement, $type, 'serving', 2);
            $relay->drain();
            [$forwarded] = $this->takePeerFrames($link, $reader, 1);
            self::assertInstanceOf(PeerSignalDTO::class, $forwarded);
            self::assertTrue($forwarded->placementRecoveryRelay);
            self::assertSame($handoff->data->deliveryId, $forwarded->signal->data->deliveryId);
            return $forwarded;
        } finally {
            $link->close();
            $socketLink->close();
            socket_close($reader);
            socket_close($socketReader);
            Hilos::$sr = $previousRouter;
            Hilos::$cluster = $previousCluster;
        }
    }

    private function queueServingWorkerReply(DeliveryFlowMaster $serving, SignalDTO $reply): void
    {
        $ipc = WorkerDTO::factoryWorkerDTO(new WorkerAgentMessageDTO(null, $reply)->toJson());
        self::assertInstanceOf(WorkerAgentMessageDTO::class, $ipc);
        $agents = new ReflectionProperty(DaemonManager::class, 'agentManagerDaemon')->getValue($serving);
        $agents->handleAgentMessage($ipc);
        $serving->drain();
    }

    private function handoffRuntime(string $acceptKey): RosterRtContext
    {
        $runtime = new RosterRtContext();
        $runtime->configure();
        $previous = Hilos::$rt;
        Hilos::$rt = $runtime;
        try {
            $this->applyHandoffFact($this->master, SignalTypeConstants::RT_SYNC_CREATED, new RtSyncCreatedSignalData(
                RosterRtContext::connections, $acceptKey, RosterConnection::create($acceptKey, null)->toArray(),
            ));
        } finally {
            Hilos::$rt = $previous;
        }

        return $runtime;
    }

    private function applyHandoffIdentity(DeliveryFlowMaster $master, string $acceptKey, ?int $userId = 7): RtSyncUpdatedSignalData
    {
        $fact = new RtSyncUpdatedSignalData(RosterRtContext::connections, $acceptKey, [StateHilosConnection::userId => $userId]);
        $this->applyHandoffFact($master, SignalTypeConstants::RT_SYNC_UPDATED, $fact);

        return $fact;
    }

    private function applyHandoffFact(
        DeliveryFlowMaster $master, string $type, RtSyncCreatedSignalData|RtSyncUpdatedSignalData $fact,
    ): void {
        new ReflectionMethod(DaemonManager::class, 'handleDaemonSignal')->invoke(
            $master, new SignalDTO(new SignalSource(SignalSource::RT), new SignalType($type), new SignalName($type), $fact),
        );
    }

    /**
     * @param string $type Agent whose recovery is held by the relay
     * @param ?string $index Its index when testing a per-instance page
     * @param ?int $localWorker Fixture worker for a confirmed local start
     * @param string $nodeId Node holding the original placement
     * @param int $sequence Exact starting order
     * @return ClusterPlacement Relay placement waiting for confirmed recovery proof
     */
    private function beginRelayRecovery(
        string $type = 'owner', ?string $index = null, ?int $localWorker = null, string $nodeId = 'relay', int $sequence = 1,
    ): ClusterPlacement {
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerLeadership(new SnapshotTestLeadership('socket', 1));
        $executor = $this->createStub(PlacementExecutor::class);
        $executor->method('placementProfile')->willReturn(ResourceProfile::none());
        $executor->method('executePlacement')->willReturn(1);
        $executor->method('placedWorkerId')->willReturn($localWorker);
        $mesh = $this->createStub(PlacementMesh::class);
        $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
        $placement = new ClusterPlacement($nodeId, $mesh, $executor);
        Hilos::$cluster->registerPlacement($placement);
        $order = new PlacementId('socket', 1, $sequence);
        PlacementTopicsFixture::recognize($placement, 'socket', 1);
        PlaceRequestFixture::receive($placement, 'socket', new PeerPlaceAgentDTO($type, $index, $order));
        $agentId = $index === null ? $type : $type . ':' . $index;
        $placement->beginLocalPlacementRecovery($agentId, $order);
        self::assertNotNull($placement->placementRecovery($agentId));
        return $placement;
    }

    /**
     * Drive the serving master's ordinary WS_USER remote route over a real PeerLink buffer.
     *
     * @param DeliveryFlowMaster $serving Node whose page worker replied
     * @param list<SignalDTO> $signals Output taken at its original worker queue boundary
     * @param string $acceptKey Browser attached to the socket master
     * @return list<SignalDTO> Addressed peer frames decoded by the production parser
     */
    private function forwardFromServing(DeliveryFlowMaster $serving, array $signals, string $acceptKey): array
    {
        $previousCluster = Hilos::$cluster;
        [$peer, $link, $reader] = $this->connectPeer('remote', 'socket');
        try {
            $serving->registerServer($peer);
            Hilos::$cluster = new ClusterContext();
            $locations = new ClusterClientLocation('remote');
            $locations->applySnapshot('socket', [$acceptKey]);
            Hilos::$cluster->registerClientLocation($locations);
            foreach ($signals as $signal) {
                Hilos::$sr->queueSignal($signal->signalSource, $signal->signalType, $signal->signalName, $signal->data);
            }
            $serving->drain();
            $forwarded = [];
            foreach ($this->takePeerFrames($link, $reader, count($signals)) as $frame) {
                self::assertInstanceOf(PeerClientSignalDTO::class, $frame);
                self::assertSame('socket', $frame->targetNodeId);
                self::assertSame($acceptKey, $frame->acceptKey);
                $forwarded[] = $frame->signal;
            }
            return $forwarded;
        } finally {
            Hilos::$cluster = $previousCluster;
            $link->close();
            socket_close($reader);
        }
    }

    /**
     * @param string $localNode Node that owns the outgoing buffer
     * @param string $remoteNode Address of the peer that drains it
     * @param ?PeerServer $server Existing server when adding a second authenticated link
     * @param bool $logicalSession Whether to install a numbered session at this master boundary
     * @param string $sessionId Identity of the numbered session, when installed
     * @return array{PeerServer, PeerLink, Socket} Addressed queue, link and its controlled socket
     */
    private function connectPeer(
        string $localNode, string $remoteNode, ?PeerServer $server = null, bool $logicalSession = false, string $sessionId = '0000000000000001',
    ): array {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        socket_set_nonblock($pair[0]);
        socket_set_nonblock($pair[1]);
        $identity = NodeIdentity::of($localNode, 'Node ' . $localNode, NodeRole::Master, []);
        $peer = $server ?? new PeerServer('127.0.0.1', 0, $identity, [], PeerTestTls::unread(), PeerTestMarkers::shared());
        $link = new PeerLink($pair[0], $peer, $identity, false, new PlainSocketTransport($pair[0]));
        $link->activate(NodeIdentity::of($remoteNode, 'Node ' . $remoteNode, NodeRole::Master, []));
        new ReflectionMethod(AbstractServer::class, 'addClient')->invoke($peer, $link);
        new ReflectionMethod(PeerServer::class, 'attachClient')->invoke($peer, $link);
        $links = new ReflectionProperty(PeerServer::class, 'activeLinks');
        $links->setValue($peer, [...$links->getValue($peer), $remoteNode => $link]);
        if ($logicalSession) {
            $session = new PeerNodeSession($peer, $remoteNode, $sessionId, 'start', static fn () => $link->dropForEndedSession());
            self::assertTrue($session->attachTo($link, 0));
            $sessions = new ReflectionProperty(PeerServer::class, 'sessions');
            $sessions->setValue($peer, [...$sessions->getValue($peer), $remoteNode => $session]);
        }
        return [$peer, $link, $pair[1]];
    }

    /**
     * @param PeerLink $link Current addressed write slot
     * @param Socket $reader Socket that receives the write
     * @param int $count Expected number of physical frames
     * @return list<PeerDTO> Addressed frames decoded by the production parser
     */
    private function takePeerFrames(PeerLink $link, Socket $reader, int $count): array
    {
        $link->write();
        $wire = new PlainSocketTransport($reader)->read(65536);
        self::assertIsString($wire);
        self::assertNotSame('', $wire, 'Expected bytes from the peer writer');
        $frames = array_map(PeerDTO::fromWire(...), explode("\n", trim($wire)));
        self::assertCount($count, $frames);
        return $frames;
    }

    public function testRemoteServingNodeUsesItsOwnWorkerLossToRecoverTheOriginSocket(): void
    {
        [$client, $socket] = $this->connect();
        $request = $this->subscribe($client);
        $router = Hilos::$sr;
        $cluster = Hilos::$cluster;
        $serving = new DeliveryFlowMaster();
        $serving->registerServer(new DeliveryFlowWorkerServer());
        [$peer, $link, $reader] = $this->connectPeer('remote', 'socket');
        try {
            $serving->registerServer($peer);
            Hilos::$cluster = new ClusterContext();
            $locations = new ClusterClientLocation('remote');
            $locations->applySnapshot('socket', [$client->acceptKey]);
            Hilos::$cluster->registerClientLocation($locations);
            $forwarded = PeerDTO::fromWire(new PeerSignalDTO('socket', 'remote', 'owner', null, $request)->toJson());
            self::assertInstanceOf(PeerSignalDTO::class, $forwarded);
            $serving->deliverSignalToAgent('owner', null, $forwarded->signal);
            self::assertCount(1, $this->pending($serving));
            $client->sendFrame('{"type":"own_state","data":{"incomplete":true}}');
            self::assertFalse($link->hasPendingWrite());
            $serving->reportAgentsLostWithWorker(4, false, ['owner']);
            $serving->drain();
            self::assertSame([], $this->pending($serving));
            [$returned] = $this->takePeerFrames($link, $reader, 1);
            self::assertInstanceOf(PeerClientSignalDTO::class, $returned);
            self::assertSame(SignalConstants::PAGE_RESUBSCRIBE, $returned->signal->signalName->getName());
            self::assertSame($request->data->deliveryId, $returned->pageRecoveryDeliveryId);

            Hilos::$sr = $router;
            Hilos::$cluster = $cluster;
            $this->master->deliverSignalToClient($returned->acceptKey, $returned->signal, $returned->pageRecoveryDeliveryId);
            $client->write();
            self::assertSame([['type' => 'page_resubscribe', 'data' => ['page' => 'delivery', 'params' => []]]], $this->read($socket));
            self::assertFalse($client->isDeliveryPending('delivery', $request->data->deliveryId));
            self::assertSame([], $this->pending());
        } finally {
            $link->close();
            socket_close($reader);
            Hilos::$sr = $router;
            Hilos::$cluster = $cluster;
        }
    }

    /** @return iterable<string, array{bool, 1?: string, 2?: string}> Last boundary crossed by the old control */
    public static function ordinaryRecoveryLifetimes(): iterable
    {
        yield 'replace before dispatch' => [false];
        yield 'replace after packing' => [true];
        yield 'veto before local loss' => [false, 'early veto'];
        yield 'veto after local loss control is packed' => [true, 'packed veto'];
        yield 'identity changes after local loss control is packed' => [true, 'identity'];
        yield 'local loss replaces the expired basis of a packed control' => [true, 'packed stop'];
        yield 'a live stop can write while the local loss source is frozen' => [true, 'live stop with frozen loss'];
        yield 'a packed control waits for the frozen local loss after the stop expires' => [true, 'expired stop with frozen loss'];
        yield 'an independent refusal passes a frozen control with a long packed backlog' => [true, 'frozen backlog'];
        yield 'a partially written control finishes before the independent refusal' => [true, 'expired stop with frozen loss', 'partial'];
        yield 'a TLS-retained control finishes before the independent refusal' => [true, 'expired stop with frozen loss', 'retained'];
        yield 'identity changes after a pending POLICY worker stop is packed' => [true, 'worker identity'];
    }

    #[DataProvider('ordinaryRecoveryLifetimes')]
    public function testOrdinaryRemoteLossRecoveryRetainsTheExactAttempt(
        bool $packed, ?string $beforeWrite = null, ?string $started = null,
    ): void {
        if ($beforeWrite !== null) {
            $this->assertLocalPolicyLossControl($beforeWrite, $started);
            return;
        }
        [$client, $socket] = $this->connect();
        $params = ['key' => 'same'];
        $initial = $this->subscribe($client, params: $params);
        $this->master->route($initial, new RemoteAgentDestination('remote', 'owner'), $this->worker);
        if ($packed) {
            $this->master->noteNodeUnreachable('remote', microtime(true));
            $this->master->drain();
            (new ReflectionMethod(WebSocketClient::class, 'drainDelivery'))->invoke($client);
            self::assertTrue($client->hasPendingWrite());
        } else {
            $socketRouter = Hilos::$sr;
            try {
                $serving = new DeliveryFlowMaster();
                $serving->registerServer(new DeliveryFlowWorkerServer());
                $serving->deliverSignalToAgent('owner', null, $initial);
                $serving->reportAgentsLostWithWorker(4, false, ['owner']);
                $control = $this->takeSignals()[0];
                self::assertSame(SignalConstants::PAGE_RESUBSCRIBE, $control->signalName->getName());
                self::assertSame($initial->data->deliveryId, $control->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null);
            } finally {
                Hilos::$sr = $socketRouter;
            }
        }
        self::assertSame([], $this->read($socket));
        $fresh = $this->subscribe($client, params: $params);
        if (!$packed) {
            $this->deliver($control, $client, peer: true);
        }
        self::assertTrue($client->isDeliveryPending('delivery', $fresh->data->deliveryId));
        $this->deliver($this->addressedPageReply($fresh->data, false, 'current'), $client);
        $client->completeDelivery('delivery', $fresh->data->deliveryId);
        $client->now += 5_000;
        $client->write();
        [$answer] = $this->read($socket);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $answer['type']);
        self::assertSame('current', $answer['data']['payload']['data']['marker']);
        self::assertSame([], $this->read($socket));
    }

    /**
     * @param string $beforeWrite Change at the socket around the recovery writer
     * @param ?string $started How the transport accepted the first control, if it started before the freeze wait
     */
    private function assertLocalPolicyLossControl(string $beforeWrite, ?string $started): void
    {
        [$client, $socket] = $this->connect(ClusterAcceptKey::compose('socket', str_repeat('a', ClusterAcceptKey::RANDOM_LENGTH)));
        $acceptKey = $client->acceptKey;
        $router = Hilos::$sr;
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        try {
            $app->setValue(null, DeliveryFlowActionHilos::class);
            $opening = $this->subscribe($client, params: ['id' => 23, 'filter' => 'all']);
            $this->deliver($this->addressedPageReply($opening->data, false, 'opened'), $client);
            $this->deliver($this->ordinaryPeerPageCompletion($acceptKey, $opening->data->deliveryId), $client);
            $client->write();
            self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($this->unpackActionPageFrames($this->read($socket)), 'type'));
            if (in_array($beforeWrite, ['live stop with frozen loss', 'expired stop with frozen loss', 'frozen backlog'], true)) {
                $this->assertPackedStopWithFrozenLoss(
                    $client, $socket, $router, $beforeWrite !== 'live stop with frozen loss', $started, $beforeWrite === 'frozen backlog',
                );
                return;
            }
            $stopSession = $beforeWrite === 'packed stop' ? $this->packOrdinaryWorkerStop($client, $socket, $router) : null;

            $request = $this->prepareRelayRefinement($client, 'current');
            $workerStop = $beforeWrite === 'worker identity';
            $destination = $workerStop ? new AgentDestination('owner') : new RemoteAgentDestination('lost', 'owner');
            $this->master->route($request, $destination, $this->worker);
            if ($beforeWrite === 'early veto') {
                $this->vetoLossRefinement($client, $socket, $router);
            }
            if ($workerStop) {
                self::assertCount(1, $this->worker->requests);
                $this->master->onAgentStopped('owner');
            } else {
                $this->master->noteNodeUnreachable('lost', microtime(true));
            }
            $this->master->drain();
            self::assertFalse($client->isDeliveryPending('delivery', $request->data->deliveryId));

            $identityChanges = $beforeWrite === 'identity' || $workerStop;
            if ($beforeWrite === 'packed veto' || $identityChanges) {
                $client->holdBrowserWrite = true;
                $client->write();
                $client->holdBrowserWrite = false;
                self::assertTrue($client->hasPendingWrite());
            }
            if ($beforeWrite === 'packed veto') {
                $this->vetoLossRefinement($client, $socket, $router);
            } elseif ($identityChanges) {
                $this->browser->identity = ConnectionIdentity::resolved(41);
            }
            if ($stopSession !== null) {
                $stopSession->session->end(PeerSessionEndReason::Left);
                $this->master->retirePeerPageReturns($stopSession);
            }
            $action = $this->parsePageRecoveryAction($client, 'after-local-loss');
            self::assertNotInstanceOf(ActionRequestSource::class, $action->signalSource);
            $client->write();
            self::assertSame($identityChanges ? [] : [
                ['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => ['page' => 'delivery', 'params' => ['id' => 23, 'filter' => 'current']]],
            ], $this->unpackActionPageFrames($this->read($socket)));
            self::assertSame([], $this->pending());
        } finally {
            $app->setValue(null, $previousApp);
        }
    }

    /**
     * @param DeliveryFlowClient $client Socket with a live opening
     * @param Socket $socket Browser's end of the writer
     * @param DeliveryFlowRouter $router Socket master's live registration
     * @param bool $endStop Whether the ready stop loses its authority before the first offer
     * @param ?string $started How the live control is started before the ready stop expires
     * @param bool $longBacklog Whether the refusal has more than one writer portion queued ahead of it
     */
    private function assertPackedStopWithFrozenLoss(
        DeliveryFlowClient $client, Socket $socket, DeliveryFlowRouter $router, bool $endStop, ?string $started, bool $longBacklog,
    ): void {
        $requestId = 'independent-refusal';
        [$socketPeer, $socketLink, $outgoing] = $this->connectPeer('socket', 'action', logicalSession: true);
        [$servingPeer, $servingLink, $incoming] = $this->connectPeer('action', 'socket', logicalSession: true);
        $cluster = Hilos::$cluster;
        try {
            $refusal = $this->prepareIndependentPeerRefusal($client, $router, $requestId, $socketPeer, $socketLink, $outgoing,
                $servingPeer, $servingLink, $incoming);
            $this->assertFrozenWriterWithRefusal($client, $socket, $router, $endStop, $started, $longBacklog, $requestId, function () use (
                $socketPeer, $socketLink, $refusal, $cluster,
            ): void {
                try {
                    Hilos::$cluster = new ClusterContext();
                    Hilos::$cluster->registerClientSignalSink($this->master);
                    $socketPeer->onClientSignalReceived($socketLink, $refusal);
                    $this->master->drain();
                } finally {
                    Hilos::$cluster = $cluster;
                }
            });
        } finally {
            Hilos::$sr = $router;
            Hilos::$cluster = $cluster;
            $socketLink->close();
            $servingLink->close();
            socket_close($outgoing);
            socket_close($incoming);
        }
    }

    /**
     * @param DeliveryFlowClient $client Socket of the already parsed action
     * @param DeliveryFlowRouter $router Socket master's route to the sole executor
     * @param string $requestId Browser correlation for the admitted command
     * @param PeerServer $socketPeer Socket master's peer server
     * @param PeerLink $socketLink Writer for the command on the socket master
     * @param Socket $outgoing Reader for the command
     * @param PeerServer $servingPeer Executor master's peer server
     * @param PeerLink $servingLink Writer for the refusal on the executor master
     * @param Socket $incoming Reader for the refusal
     * @return PeerClientSignalDTO Stock transport refusal from the sole executor's master
     */
    private function prepareIndependentPeerRefusal(
        DeliveryFlowClient $client, DeliveryFlowRouter $router, string $requestId, PeerServer $socketPeer, PeerLink $socketLink,
        Socket $outgoing, PeerServer $servingPeer, PeerLink $servingLink, Socket $incoming,
    ): PeerClientSignalDTO {
        $cluster = Hilos::$cluster;
        $this->master->registerServer($socketPeer);
        $router->actionDestinations = [new RemoteAgentDestination('action', 'owner')];
        try {
            $this->acceptProofAction($client, $requestId);
            $this->master->drain();
            [$forwarded] = $this->takePeerFrames($socketLink, $outgoing, 1);
            self::assertInstanceOf(PeerSignalDTO::class, $forwarded);
            self::assertTrue($forwarded->actionRefusalAllowed);

            $serving = new DeliveryFlowMaster();
            $serving->registerServer($servingPeer);
            $worker = new DeliveryFlowWorkerServer();
            $worker->refuseStart = true;
            $serving->getAgentManagerDaemon()->started = false;
            $serving->registerServer($worker);
            Hilos::$cluster = new ClusterContext();
            $this->registerPagePeer(Hilos::$cluster, $serving, 'action', $client->acceptKey);
            $servingPeer->onSignalReceived($servingLink, $forwarded);
            $serving->drain();
            self::assertSame([], $worker->requests);
            [$refusal] = $this->takePeerFrames($servingLink, $incoming, 1);
            self::assertInstanceOf(PeerClientSignalDTO::class, $refusal);
            self::assertSame($client->acceptKey, $refusal->acceptKey);
            return $refusal;
        } finally {
            $router->actionDestinations = null;
            Hilos::$sr = $router;
            Hilos::$cluster = $cluster;
        }
    }

    /**
     * @param DeliveryFlowClient $client Writer of the original page opening
     * @param Socket $socket Browser's end of the writer
     * @param DeliveryFlowRouter $router Socket master's live registration
     * @param bool $endStop Whether the ready stop source ends
     * @param ?string $started How the browser transport starts the control while the stop is live
     * @param bool $longBacklog Whether the refusal has more than one writer portion queued ahead of it
     * @param string $requestId Browser correlation for the independent refusal
     * @param Closure(): void $admitRefusal Deliver the addressed refusal on its still-live session
     */
    private function assertFrozenWriterWithRefusal(
        DeliveryFlowClient $client, Socket $socket, DeliveryFlowRouter $router, bool $endStop, ?string $started, bool $longBacklog,
        string $requestId, Closure $admitRefusal,
    ): void {
        $pages = SignalDispatcherFixture::owner($this->master)->pendingPageIndex();
        $boundary = null;
        $stop = $this->packOrdinaryWorkerStop($client, $socket, $router, function () use ($client, $socket, $pages, &$boundary): void {
            $lost = $this->prepareRelayRefinement($client, 'current');
            $this->master->route($lost, new RemoteAgentDestination('lost', 'owner'), $this->worker);
            $this->master->noteNodeUnreachable('lost', microtime(true));
            $this->master->drain();
            self::assertFalse($client->isDeliveryPending('delivery', $lost->data->deliveryId));
            $client->write();
            self::assertSame([], $this->read($socket));
            $boundary = $pages->holdNodeRecovery('lost');
        });
        self::assertNotNull($boundary);
        $prefix = $started === null ? '' : $this->startBrowserFrame($client, $socket, $started);
        if ($endStop) {
            $stop->session->end(PeerSessionEndReason::Left);
            $this->master->retirePeerPageReturns($stop);
            $this->master->drain();
        }
        $loop = new EventLoop();
        $client->attachEventLoop($loop, $client->write(...));
        try {
            $control = [
                'type' => SignalConstants::PAGE_RESUBSCRIBE,
                'data' => ['page' => 'delivery', 'params' => ['id' => 23, 'filter' => 'current']],
            ];
            $refusal = $this->transportActionError($requestId);
            $neighbor = ['type' => 'toast', 'data' => 1];
            $waits = $endStop && $started === null;
            $afterRelease = [];
            if ($waits) {
                $loop->tick();
                self::assertSame('', $this->readBytes($socket), 'The frozen loss source cannot supply the first writer offer');
            }
            $client->sendFrame(json_encode($neighbor, JSON_THROW_ON_ERROR));
            $offsets = [];
            if ($waits) {
                $publication = ['type' => 'page_publication', 'data' => ['marker' => 'current opening']];
                $openingId = $client->pageOpeningId('delivery');
                self::assertNotNull($openingId);
                $client->admitDeliveryFrame(DeliveryFrame::fromJson(json_encode($publication, JSON_THROW_ON_ERROR))->withPageScope($openingId));
                $afterRelease = [$control, $neighbor, $publication];
                if ($longBacklog) {
                    $afterRelease = array_merge($afterRelease, $this->packFrozenWriterBacklog($client, $openingId));
                    $offsets = $this->scopedWriterOffsets($client);
                }
            }
            $admitRefusal();
            if ($started !== null) {
                $client->write();
            }
            $loop->tick();
            if ($longBacklog) {
                self::assertLessThanOrEqual(
                    $this->transportWriterBudget(),
                    count(array_diff_assoc($offsets, $this->scopedWriterOffsets($client))),
                    'One writer portion must not move every scoped position behind a frozen control',
                );
            }
            $loop->tick();
            $bytes = $prefix . $this->readBytes($socket);
            if ($started !== null) {
                self::assertGreaterThan(strlen($prefix), strlen($bytes), 'The browser must receive the rest of the started control');
            }
            self::assertSame($waits ? [$refusal] : [$control, $neighbor, $refusal], $this->decodeFrames($bytes));
            $loop->tick();
            self::assertSame([], $this->read($socket));
            self::assertFalse($loop->hasReadyWork());

            if ($longBacklog) {
                $pack = new ReflectionMethod(WebSocketClient::class, 'queueDeliveryPacket');
                $later = ['type' => 'toast', 'data' => 'arrived during freeze'];
                $secondRefusal = $this->transportActionError('later-independent-refusal');
                $pack->invoke($client, new DeliveryPacket(json_encode($later, JSON_THROW_ON_ERROR)));
                $pack->invoke($client, new DeliveryPacket(
                    json_encode($secondRefusal, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), subscriptionIndependentRefusal: true,
                ));
                $loop->tick();
                self::assertSame([$secondRefusal], $this->read($socket));
                self::assertSame($offsets, $this->scopedWriterOffsets($client));
                $loop->tick();
                self::assertFalse($loop->hasReadyWork());
                $afterRelease[] = $later;
            }

            $pages->releaseNodeRecovery('lost', $boundary);
            $this->visitFrozenPageCandidates($pages->recoveryCandidates(nodeId: 'lost'));
            $written = [];
            for ($turn = 0; $turn <= count($afterRelease) && $loop->hasReadyWork(); $turn++) {
                $loop->tick();
                array_push($written, ...$this->unpackActionPageFrames($this->read($socket)));
            }
            self::assertSame($afterRelease, $written);
            $loop->tick();
            self::assertSame([], $this->read($socket));
            self::assertSame([], $this->pending());
        } finally {
            $client->detachEventLoop();
        }
    }

    /**
     * @param DeliveryFlowClient $client Socket blocked by the first packed control
     * @param string $openingId Scope of the original opening
     * @return list<array<string, mixed>> Payloads in their original wire order
     */
    private function packFrozenWriterBacklog(DeliveryFlowClient $client, string $openingId): array
    {
        new ReflectionMethod(WebSocketClient::class, 'drainDelivery')->invoke($client);
        $pack = new ReflectionMethod(WebSocketClient::class, 'queueDeliveryPacket');
        $backlog = [];
        $budget = $this->transportWriterBudget();
        for ($index = 0; $index <= $budget; $index++) {
            $ordinary = ['type' => 'toast', 'data' => $index];
            $scoped = ['type' => 'page_publication', 'data' => $index];
            $pack->invoke($client, new DeliveryPacket(json_encode($ordinary, JSON_THROW_ON_ERROR)));
            $pack->invoke($client, new DeliveryPacket(json_encode($scoped, JSON_THROW_ON_ERROR), $openingId));
            array_push($backlog, $ordinary, $scoped);
        }
        return $backlog;
    }

    /**
     * @param DeliveryFlowClient $client Writer of the packed frames
     * @return list<int> Logical positions of the unstarted scoped frames
     */
    private function scopedWriterOffsets(DeliveryFlowClient $client): array
    {
        $writes = new ReflectionProperty(WebSocketClient::class, 'scopedWrites')->getValue($client);
        return array_column(iterator_to_array($writes), 'offset');
    }

    /** @return int Frame budget of one writer portion */
    private function transportWriterBudget(): int
    {
        return new ReflectionClass(WebSocketClient::class)->getConstant('TRANSPORT_FRAMES_PER_PORTION');
    }

    /** A positive byte of the first frame keeps the writer's refusal work bounded. */
    public function testStartingScopedWriteKeepsRefusalWorkBounded(): void
    {
        [$client, $socket] = $this->connect();
        $opening = $this->subscribe($client);
        $openingId = $opening->data->deliveryId;
        $pack = new ReflectionMethod(WebSocketClient::class, 'queueDeliveryPacket');
        $first = ['type' => 'page_publication', 'data' => 'first'];
        $last = ['type' => 'page_publication', 'data' => 'last'];
        $pack->invoke($client, new DeliveryPacket(json_encode($first, JSON_THROW_ON_ERROR), $openingId));
        $expected = [$first];
        $budget = $this->transportWriterBudget();
        $refusalCount = $budget + 1;
        for ($index = 0; $index < $refusalCount; $index++) {
            $refusal = $this->transportActionError('held-' . $index);
            $pack->invoke($client, new DeliveryPacket(
                json_encode($refusal, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), subscriptionIndependentRefusal: true,
            ));
            $expected[] = $refusal;
        }
        $pack->invoke($client, new DeliveryPacket(json_encode($last, JSON_THROW_ON_ERROR), $openingId));
        $expected[] = $last;

        $loop = new EventLoop();
        $client->attachEventLoop($loop, $client->write(...));
        try {
            $bytes = $this->startBrowserFrame($client, $socket, 'partial');
            $refusals = new ReflectionProperty(WebSocketClient::class, 'independentRefusalWrites')->getValue($client);
            self::assertLessThanOrEqual($budget, $refusalCount - ($refusals?->count() ?? 0), 'Starting the frame must not clear the whole index');

            for ($turn = 0; $turn < count($expected) && $loop->hasReadyWork(); $turn++) {
                $loop->tick();
                $bytes .= $this->readBytes($socket);
            }
            self::assertSame($expected, $this->decodeFrames($bytes));
            self::assertFalse($client->hasPendingWrite());
        } finally {
            $client->detachEventLoop();
        }
    }

    /**
     * @param DeliveryFlowClient $client Writer with a live packed frame
     * @param Socket $socket Browser's end of the writer
     * @param string $started How the transport accepts the frame on its first offer
     * @return string Prefix already visible to the browser
     */
    private function startBrowserFrame(DeliveryFlowClient $client, Socket $socket, string $started): string
    {
        $transport = $this->createMockForIntersectionOfInterfaces([SocketTransportInterface::class, SocketWriteRetention::class]);
        $native = $client->getSocket();
        $firstOffer = null;
        $retained = 0;
        $transport->method('close')->willReturnCallback(static fn () => socket_close($native));
        $transport->method('pendingWriteBytes')->willReturnCallback(static function () use (&$retained): int {
            return $retained;
        });
        $transport->method('write')->willReturnCallback(static function (string $bytes) use ($native, $started, &$firstOffer, &$retained): int {
            if ($firstOffer === null) {
                $firstOffer = $bytes;
                if ($started === 'retained') {
                    $retained = strlen($bytes);
                    return 0;
                }
                return socket_write($native, $bytes, 1);
            }
            if ($retained > 0) {
                self::assertStringStartsWith($firstOffer, $bytes);
                $retained = 0;
            }
            return socket_write($native, $bytes);
        });
        new ReflectionProperty(AbstractClient::class, 'transport')->setValue($client, $transport);
        $client->write();
        self::assertNotNull($firstOffer);
        $prefix = $this->readBytes($socket);
        self::assertSame($started === 'retained' ? '' : $firstOffer[0], $prefix);
        return $prefix;
    }

    /**
     * @param DeliveryFlowClient $client Socket parsing an incompatible instance refinement
     * @param Socket $socket Browser's end of the writer
     * @param DeliveryFlowRouter $router Registry resolving the local verdict
     */
    private function vetoLossRefinement(DeliveryFlowClient $client, Socket $socket, DeliveryFlowRouter $router): void
    {
        $router->deliveryPageUsesInstanceParam = true;
        $veto = $this->acceptUpdate($client, ['id' => 24]);
        $client->write();
        self::assertSame([], $this->read($socket));
        $router->queueSignalEnvelope($veto);
        $this->master->drain();
        $router->deliveryPageUsesInstanceParam = false;
        self::assertFalse($client->isDeliveryPending('delivery', $veto->data->deliveryId));
    }

    public function testAReleasedStartFrameCannotRestoreAnUnsubscribedAttempt(): void
    {
        [$client, $socket] = $this->connect();
        $agents = new ReflectionProperty(DaemonManager::class, 'agentManagerDaemon')->getValue($this->master);
        $agents->started = false;
        $this->worker->awaiting = true;
        $client->acceptJson('{"type":"page_subscribe","page":"delivery"}');
        $this->master->drain();
        self::assertSame([], $this->worker->requests);
        self::assertCount(1, $this->pending()[$client->acceptKey]);
        $this->master->onAgentStarted('owner');
        self::assertCount(1, $this->heldAgentFrames(released: true));
        $client->acceptJson('{"type":"page_unsubscribe","page":"delivery"}');
        $agents->started = true;
        $this->master->drain();
        self::assertSame([], $this->pending());
        self::assertSame(['page_unsubscribe'], array_map(
            static fn (DaemonAgentMessageDTO $message): string => $message->signal->signalType->getType(), $this->worker->requests));
        $this->master->onAgentStarted('owner');
        $this->master->drain();
        $client->now = 10_000;
        $client->write();
        self::assertSame([], $this->read($socket));
    }

    public function testForwardedUnsubscribeClearsTheServingNodesAttemptBeforeItsWorkerRuns(): void
    {
        [$client] = $this->connect();
        $request = $this->subscribe($client);
        $router = Hilos::$sr;
        $serving = new DeliveryFlowMaster();
        $serving->registerServer(new DeliveryFlowWorkerServer());
        $serving->deliverSignalToAgent('owner', null, $request);
        self::assertCount(1, new ReflectionProperty(SignalDispatcher::class, 'pendingPageDeliveries')
            ->getValue(SignalDispatcherFixture::owner($serving)));
        $client->acceptJson('{"type":"page_unsubscribe","page":"delivery"}');
        $unsubscribe = Hilos::$sr->getNextQueuedSignal();
        $forwarded = PeerDTO::fromWire(new PeerSignalDTO('socket', 'remote', 'owner', null, $unsubscribe)->toJson());
        self::assertInstanceOf(PeerSignalDTO::class, $forwarded);
        $serving->deliverSignalToAgent('owner', null, $forwarded->signal);
        self::assertSame([], new ReflectionProperty(SignalDispatcher::class, 'pendingPageDeliveries')
            ->getValue(SignalDispatcherFixture::owner($serving)));
        $serving->reportAgentsLostWithWorker(4, false, ['owner']);
        self::assertSame([], $this->takeSignals());
        Hilos::$sr = $router;
        Hilos::$sr->queueSignal($unsubscribe->signalSource, $unsubscribe->signalType, $unsubscribe->signalName, $unsubscribe->data);
        $this->master->drain();
        self::assertSame([], $this->pending());
    }

    public function testQueuedSupersededAndClosedRequestsAreNeverDispatched(): void
    {
        [$client] = $this->connect();
        $client->acceptJson('{"type":"page_subscribe","page":"old"}');
        $client->acceptJson('{"type":"page_subscribe","page":"delivery"}');
        $this->master->drain();
        self::assertCount(1, $this->worker->requests);
        self::assertSame('delivery', $this->worker->requests[0]->signal->data->page);
        $this->worker->requests = [];
        $client->acceptJson('{"type":"page_subscribe","page":"closed"}');
        $this->server->dropClient($client);
        $this->master->drain();
        self::assertSame([], $this->worker->requests);
        self::assertSame([], $this->pending());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([true, true])]
    #[TestWith([true, true, true])]
    public function testNodePageMoveCancelsThePendingFallbackAndRequestsANewBrowserAttempt(
        bool $refusedAdmission, bool $update = false, bool $completed = false,
    ): void
    {
        $previousCluster = Hilos::$cluster;
        $environment = [];
        foreach (['CLUSTER_ENABLED', 'CLUSTER_NODE_ID', 'CLUSTER_NODE_NAME', 'CLUSTER_NODE_ROLE', 'CLUSTER_PEER_ADVERTISE'] as $key) {
            $environment[$key] = getenv($key);
        }
        try {
            putenv('CLUSTER_ENABLED=true');
            putenv('CLUSTER_NODE_ID=socket');
            putenv('CLUSTER_NODE_NAME=Local node');
            putenv('CLUSTER_NODE_ROLE=master');
            putenv('CLUSTER_PEER_ADVERTISE=127.0.0.1:7000');
            Hilos::$env = new EnvAccessor();
            Hilos::$cluster = new ClusterContext();
            [$client, $socket] = $this->connect();
            $client->acceptJson('{"type":"page_subscribe","page":"node","params":{"nodeId":"remote"}}');
            $this->master->drain();
            $request = array_pop($this->worker->requests)->signal;
            self::assertTrue($client->isDeliveryPending('node', $request->data->deliveryId));
            self::assertCount(1, $this->pending()[$client->acceptKey]);
            self::assertNull(Hilos::$sr->pageSubscription($client->acceptKey)->agentNode);
            $client->sendFrame('{"type":"own_state","data":{"incomplete":true}}');
            $identity = NodeIdentity::of('remote', 'Node remote', NodeRole::Master, []);
            Hilos::$cluster->registry()->recordPeer($identity, microtime(true));
            $client->refuseRecoveryAdmission = $refusedAdmission;
            $later = null;
            if ($update) {
                $client->onRefusedRecoveryAdmission = static function () use ($client, &$later, $completed): void {
                    $client->acceptJson('{"type":"page_update_subscription","page":"node","params":{"filter":"next"}}');
                    $later = Hilos::$sr->getNextQueuedSignal();
                    self::assertInstanceOf(WebSocketPageUpdateSubscriptionSignalDTO::class, $later?->data);
                    Hilos::$sr->updatePageSubscription('node', $later->data);
                    $client->finishPageUpdatePreparation($later->data->deliveryId, accepted: true);
                    if ($completed) {
                        $client->completeDelivery('node', $later->data->deliveryId);
                    }
                };
            }
            $this->master->onNodeJoined(ClusterNode::fromIdentity($identity, true, microtime(true)));
            self::assertSame('remote', Hilos::$sr->pageSubscription($client->acceptKey)->agentNode);
            self::assertFalse($client->isDeliveryPending('node', $request->data->deliveryId));
            $this->master->drain();
            self::assertFalse($client->refuseRecoveryAdmission);
            self::assertSame([], $this->pending());
            if ($later !== null) {
                self::assertSame(!$completed, $client->isDeliveryPending('node', $later->data->deliveryId));
            }
            $client->write();
            $params = $update ? ['nodeId' => 'remote', 'filter' => 'next'] : ['nodeId' => 'remote'];
            self::assertSame([
                ['type' => 'page_resubscribe', 'data' => ['page' => 'node', 'params' => $params]],
            ], $this->read($socket));
            if ($later !== null && !$completed) {
                $client->completeDelivery('node', $later->data->deliveryId);
                self::assertFalse($client->isDeliveryPending('node', $later->data->deliveryId));
            }
            self::assertSame(['page_unsubscribe'], array_map(
                static fn (DaemonAgentMessageDTO $message): string => $message->signal->signalType->getType(), $this->worker->requests));
        } finally {
            Hilos::$cluster = $previousCluster;
            foreach ($environment as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }

    #[TestWith(['unchanged'])]
    #[TestWith(['changed'])]
    #[TestWith(['restored'])]
    #[TestWith(['unchanged', true])]
    #[TestWith(['unchanged', true, true])]
    #[TestWith(['unchanged', true, false, 'refined'])]
    #[TestWith(['unchanged', true, true, 'refined'])]
    #[TestWith(['unchanged', true, true, 'started by TCP'])]
    #[TestWith(['unchanged', true, true, 'started by TLS'])]
    #[TestWith(['unchanged', true, true, 'started by TCP', 'pending'])]
    #[TestWith(['unchanged', true, true, 'started by TLS', 'pending'])]
    #[TestWith(['unchanged', true, true, 'started by TCP', 'ready'])]
    #[TestWith(['unchanged', true, true, 'started by TCP', 'ready', false, true], 'ready mirror after ordinary completion')]
    #[TestWith(['unchanged', true, true, 'started by TCP', 'pending', true])]
    #[TestWith(['unchanged', true, true, 'released freeze'])]
    #[TestWith(['unchanged', true, true, 'superseded during freeze'])]
    #[TestWith(['unchanged', true, false, 'parked NODE superseded'], 'standalone UPDATE covers parked NODE')]
    #[TestWith(['unchanged', true, false, 'parked NODE superseded over TLS'], 'standalone TLS UPDATE covers parked NODE')]
    #[TestWith(['unchanged', true, true, 'parked NODE superseded'])]
    #[TestWith(['unchanged', true, true, 'parked NODE superseded', null, true])]
    #[TestWith(['unchanged', true, true, 'queued NODE superseded'])]
    public function testParkedLocalRebindKeepsItsOriginalIdentityAndAnOrdinaryUpdate(
        string $identity, bool $loseUpdate = false, bool $policy = false, ?string $laterBoundary = null,
        ?string $mirror = null, bool $relay = false, bool $completeNewer = false,
    ): void
    {
        $previousCluster = Hilos::$cluster;
        $environment = [];
        foreach (['CLUSTER_ENABLED', 'CLUSTER_NODE_ID', 'CLUSTER_NODE_NAME', 'CLUSTER_NODE_ROLE', 'CLUSTER_PEER_ADVERTISE'] as $key) {
            $environment[$key] = getenv($key);
        }
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        try {
            putenv('CLUSTER_ENABLED=true');
            putenv('CLUSTER_NODE_ID=socket');
            putenv('CLUSTER_NODE_NAME=Local node');
            putenv('CLUSTER_NODE_ROLE=master');
            putenv('CLUSTER_PEER_ADVERTISE=127.0.0.1:7000');
            Hilos::$env = new EnvAccessor();
            Hilos::$cluster = new ClusterContext();
            $socket = null;
            $exchange = null;
            if (in_array($laterBoundary, ['started by TLS', 'parked NODE superseded over TLS'], true)) {
                $fixture = new MutualTlsFixture();
                $authority = $fixture->issueAuthority('Delivery test CA');
                $exchange = new TlsTestExchange(
                    $fixture, $fixture->issueNode('gateway', $authority), $fixture->issueNode('browser', $authority), null,
                    $fixture->trustFile($authority),
                );
                $transport = $exchange->transports['accepting'];
                $client = new DeliveryFlowClient($exchange->sockets['accepting'], $transport);
                $this->server->attach($client);
                $exchange->bindClient('accepting', $client);
                $exchange->handshake();
                self::assertSame([], $exchange->failures);
            } else {
                [$client, $socket] = $this->connect();
            }
            $readBrowser = fn (): string => $exchange === null ? $this->readBytes($socket) : $exchange->received['dialing'];
            Hilos::$rt = $this->handoffRuntime($client->acceptKey);
            Hilos::$browser = new class extends BrowserContext {
                protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
                {
                    $connection = Hilos::$rt->connectionsRegistry()[$acceptKey] ?? null;
                    return $connection === null ? ConnectionIdentity::pending() : ConnectionIdentity::resolved($connection->userId);
                }
            };
            $request = $this->subscribe($client, 'node', ['nodeId' => 'remote']);
            $opening = $client->pageOpeningId('node');
            $pages = SignalDispatcherFixture::owner($this->master)->pendingPageIndex();
            $node = NodeIdentity::of('remote', 'Node remote', NodeRole::Master, []);
            Hilos::$cluster->registry()->recordPeer($node, microtime(true));
            $boundary = null;
            $effects = new ReflectionProperty($pages, 'recoveryEffects');
            if ($mirror === null) {
                $this->master->route($request, new RemoteAgentDestination('prior', 'owner'), $this->worker);
                $prior = $pages->last($client->acceptKey);
                self::assertSame('prior', $prior?->nodeId);
                $priorSource = $pages->sourceId($prior);
                $client->refuseRecoveryAdmission = true;
                $client->onRefusedRecoveryAdmission = static function () use ($pages, &$boundary): void {
                    $boundary = $pages->holdNodeRecovery('prior');
                };
                $this->master->onNodeJoined(ClusterNode::fromIdentity($node, true, microtime(true)));
                $this->master->drain();
                self::assertNotNull($boundary);
                self::assertCount(1, $effects->getValue($pages));
            } else {
                Hilos::$sr->bindPageAgent($client->acceptKey, 'node', 'owner', null, 'remote');
                $this->deliver($this->ordinaryPeerPageCompletion($client->acceptKey, $request->data->deliveryId, 'node'), $client);
            }
            self::assertFalse($client->isDeliveryPending('node', $request->data->deliveryId));
            self::assertSame($opening, $client->pageOpeningId('node'));
            self::assertSame('remote', Hilos::$sr->pageSubscription($client->acceptKey)->agentNode);
            $client->write();
            self::assertSame('', $readBrowser());

            if ($identity !== 'unchanged') {
                $this->applyHandoffIdentity($this->master, $client->acceptKey);
                self::assertSame(7, Hilos::$browser->connectionIdentity($client->acceptKey)->userId);
                if ($identity === 'restored') {
                    $this->applyHandoffIdentity($this->master, $client->acceptKey, null);
                }
            }
            if ($loseUpdate) {
                [$peer, $link, $reader] = $this->connectPeer('socket', 'remote', logicalSession: true);
                $this->master->registerServer($peer);
                Hilos::$sr->useBoundNodePageRoute = true;
            }
            $client->acceptJson('{"type":"page_update_subscription","page":"node","params":{"filter":"next"}}');
            $this->master->drain();
            if ($loseUpdate) {
                [$forwarded] = $this->takePeerFrames($link, $reader, 1);
                self::assertInstanceOf(PeerSignalDTO::class, $forwarded);
                $later = $forwarded->signal;
            } else {
                $later = array_pop($this->worker->requests)->signal;
            }
            self::assertInstanceOf(WebSocketPageUpdateSubscriptionSignalDTO::class, $later->data);
            self::assertSame($later->data->deliveryId, $pages->last($client->acceptKey)?->deliveryId);
            $binding = Hilos::$sr->pageSubscription($client->acceptKey);
            self::assertSame($opening, $client->pageOpeningId('node'));
            self::assertNull($binding->admittedIdentity);
            self::assertSame(['nodeId' => 'remote', 'filter' => 'next'], $binding->params);

            $control = [
                'type' => SignalConstants::PAGE_RESUBSCRIBE,
                'data' => ['page' => 'node', 'params' => $binding->params],
            ];
            $neighbor = ['type' => 'own_state', 'data' => ['ready' => true]];
            $freeze = null;
            $keepNodeParked = in_array($laterBoundary, ['parked NODE superseded', 'parked NODE superseded over TLS'], true);
            $loseNewer = $keepNodeParked || $laterBoundary === 'queued NODE superseded';
            if ($loseUpdate) {
                if ($policy) {
                    $app->setValue(null, DeliveryFlowActionHilos::class);
                }
                if ($relay) {
                    $return = new ReflectionMethod(DaemonManager::class, 'returnRelayedPageDelivery');
                    SignalDispatcherFixture::queue($this->master, fn (SignalDispatch $dispatch): Generator => $return->invoke(
                        $this->master, $dispatch, $client->acceptKey, 'node', $later->data->params, $later->data->deliveryId,
                    ));
                } else {
                    $this->master->noteNodeUnreachable('remote', microtime(true));
                }
                $this->master->drain();
                self::assertFalse($client->isDeliveryPending('node', $later->data->deliveryId));
                self::assertNull($pages->last($client->acceptKey));
                self::assertSame([$control], $this->holdNodePageSocketWrite($client, $socket));
                self::assertCount($mirror === null ? 1 : 0, $effects->getValue($pages));
                if ($relay) {
                    $openingRecovery = $client->pageOpeningRecovery('node');
                    self::assertSame($later->data->deliveryId, $openingRecovery?->currentRelay()?->deliveryId);
                    self::assertSame($later->data->deliveryId, $openingRecovery?->currentAction()?->deliveryId);
                }
                $client->sendFrame(json_encode($neighbor, JSON_THROW_ON_ERROR));
                if (in_array($laterBoundary, ['released freeze', 'superseded during freeze'], true)) {
                    $freeze = $pages->holdNodeRecovery('remote');
                }
            }
            $emptyCandidates = static function (): Generator { yield from []; };
            if ($boundary !== null && !$keepNodeParked) {
                $pages->releaseNodeRecovery('prior', $boundary);
                $this->visitFrozenPageCandidates($emptyCandidates());
                if ($freeze === null) {
                    self::assertSame([], $effects->getValue($pages));
                }
            }
            self::assertSame(!$loseUpdate, $client->isDeliveryPending('node', $later->data->deliveryId));
            if ($mirror !== null) {
                $this->bindPolicyBrowserPlacement($peer);
                $this->advancePolicyRecovery(prepare: $mirror === 'ready');
                $recovery = $client->pageOpeningRecovery('node');
                $mirrorSource = $recovery?->policy;
                self::assertNotNull($mirrorSource);
                self::assertSame($binding->params, ($mirrorSource->currentParams)());
                $mirrorProof = ($mirrorSource->currentProof)();
                self::assertNotNull($mirrorProof);
                self::assertSame($mirror === 'ready', $mirrorSource->ready($pages, $client->acceptKey, 'node'));
                if ($mirror === 'pending') {
                    self::assertNull($mirrorSource->revision);
                }
            }
            $prefix = '';
            if ($laterBoundary === 'started by TCP') {
                $prefix = $this->startBrowserFrame($client, $socket, 'written');
                self::assertSame(1, strlen($prefix));
            } elseif ($exchange !== null && !$keepNodeParked) {
                $client->write();
                self::assertGreaterThan(0, $transport->pendingWriteBytes());
                self::assertSame('', $readBrowser());
            }
            $started = $prefix !== '' || ($exchange !== null && !$keepNodeParked);
            $mirrorAtFirstWrite = $recovery->policy ?? null;
            $openingClosedAtFirstWrite = $recovery->started ?? null;
            if ($freeze !== null) {
                $client->write();
                self::assertSame('', $readBrowser());
            }
            $refined = $started || $loseNewer || in_array($laterBoundary, ['refined', 'superseded during freeze'], true);
            $newControl = $control;
            if ($refined) {
                $router = Hilos::$sr;
                if ($started || $loseNewer) {
                    $nextNode = $completeNewer ? 'viewer' : 'fallback';
                    [, $nextLink, $nextReader] = $this->connectPeer('socket', $nextNode, $peer, logicalSession: true);
                    $router->deliveryUpdateDestination = new RemoteAgentDestination($nextNode, DeliveryFlowAgent::AGENT_TYPE);
                    if ($completeNewer) {
                        $placement = $this->createStub(WorkerPlacement::class);
                        $placement->method('locate')->willReturn(AgentLocation::onNode($nextNode));
                        Hilos::$cluster->registerWorkerPlacement($placement);
                    }
                }
                $client->acceptJson('{"type":"page_update_subscription","page":"node","params":{"filter":"newer"}}');
                $this->master->drain();
                $router->deliveryUpdateDestination = null;
                [$newer] = $this->takePeerFrames($nextLink ?? $link, $nextReader ?? $reader, 1);
                self::assertInstanceOf(PeerSignalDTO::class, $newer);
                $later = $newer->signal;
                self::assertTrue($client->isAcceptedPageDelivery($later->data->deliveryId));
                $current = Hilos::$sr->pageSubscription($client->acceptKey);
                self::assertTrue($binding->isSamePageReturnRegistration($current));
                $newControl['data']['params']['filter'] = 'newer';
                if ($started || $loseNewer) {
                    self::assertSame($nextNode, $pages->last($client->acceptKey)?->nodeId);
                    if ($completeNewer) {
                        $serve = $this->nodePageWorker('replacement');
                        $replies = $serve(new DaemonAgentMessageDTO(DeliveryFlowAgent::AGENT_TYPE, $later));
                        self::assertCount(1, $replies);
                        self::assertInstanceOf(DeliveryCompleteSignalData::class, $replies[0]->data->data);
                        self::assertSame($later->data->deliveryId, $replies[0]->data->data->deliveryId);
                        $this->deliver($replies[0], $client);
                        self::assertSame($mirrorSource, $recovery->policy);
                        self::assertTrue($mirrorProof->matches(($mirrorSource->currentProof)()));
                        self::assertSame($newControl['data']['params'], ($mirrorSource->currentParams)());
                    } else {
                        $this->master->noteNodeUnreachable($nextNode, microtime(true));
                    }
                    $this->master->drain();
                    self::assertFalse($client->isDeliveryPending('node', $later->data->deliveryId));
                    self::assertNull($pages->last($client->acceptKey));
                }
            }
            if ($freeze !== null && $laterBoundary === 'released freeze') {
                $pages->releaseNodeRecovery('remote', $freeze);
                $this->visitFrozenPageCandidates($emptyCandidates());
            }
            if ($keepNodeParked) {
                self::assertSame($boundary, $pages->blockingNodeAddress('prior', $priorSource));
                self::assertCount(1, $effects->getValue($pages));
            } elseif ($freeze !== null && $laterBoundary === 'superseded during freeze') {
                self::assertCount(1, $effects->getValue($pages));
            } else {
                self::assertSame([], $effects->getValue($pages));
            }

            $expected = match (true) {
                $started => [$control, $neighbor, $newControl],
                $refined => [$neighbor, $newControl],
                $loseUpdate => [$control, $neighbor],
                $identity === 'unchanged' => [$control],
                default => [],
            };
            if ($exchange !== null) {
                $tail = ['type' => 'drain_marker', 'data' => ['drained' => true]];
                $client->sendFrame(json_encode($tail, JSON_THROW_ON_ERROR));
                $expected[] = $tail;
                $client->now += 5_000;
                $exchange->runUntil(static fn (): bool => $exchange->failures !== []
                    || (!$client->hasPendingWrite() && str_ends_with($exchange->received['dialing'], '"drained":true}}')));
                self::assertSame([], $exchange->failures);
                $bytes = $readBrowser();
                $exchange->received['dialing'] = '';
            } else {
                $client->write();
                $bytes = $prefix . $readBrowser();
                $client->now += 5_000;
                for ($pass = 0; $pass < 3; ++$pass) {
                    $this->master->drain();
                    $client->write();
                    $bytes .= $readBrowser();
                }
            }
            self::assertSame($expected, $this->decodeFrames($bytes));
            self::assertFalse($client->hasPendingWrite());
            if ($mirror !== null) {
                self::assertSame($mirrorSource, $mirrorAtFirstWrite);
                self::assertFalse($openingClosedAtFirstWrite);
            }
            if ($completeNewer) {
                self::assertTrue($recovery->started);
                self::assertNull($recovery->policy);
                $this->assertNodeFullAfterMirrorRecovery($client, $socket, $nextLink, $nextReader, $newControl['data']['params'], $serve);
                return;
            }
            if ($keepNodeParked) {
                self::assertSame($boundary, $pages->blockingNodeAddress('prior', $priorSource));
                $pages->releaseNodeRecovery('prior', $boundary);
                $this->visitFrozenPageCandidates($emptyCandidates());
                self::assertSame([], $effects->getValue($pages));
                $client->now += 5_000;
                $client->write();
                $exchange?->loop->tick();
                self::assertSame('', $readBrowser());
                self::assertFalse($client->hasPendingWrite());
            }
            if ($freeze !== null && $laterBoundary === 'superseded during freeze') {
                $pages->releaseNodeRecovery('remote', $freeze);
                $this->visitFrozenPageCandidates($emptyCandidates());
                self::assertSame([], $effects->getValue($pages));
                $client->now += 5_000;
                $client->write();
                self::assertSame('', $readBrowser());
            }

            if ($started || $loseNewer) {
                $this->deliver($this->addressedPageReply($later->data, false, 'late update'), $client, peer: true);
                $client->now += 5_000;
                $client->write();
                $exchange?->loop->tick();
                self::assertSame('', $readBrowser());
                self::assertFalse($client->hasPendingWrite());
            }
            $this->deliver($this->ordinaryPeerPageCompletion($client->acceptKey, $later->data->deliveryId, 'node'), $client);
            self::assertFalse($client->isDeliveryPending('node', $later->data->deliveryId));
            self::assertNull($pages->last($client->acceptKey));
            $this->master->drain();
            $client->now += 5_000;
            $client->write();
            $exchange?->loop->tick();
            self::assertSame('', $readBrowser());
            self::assertFalse($client->hasPendingWrite());
        } finally {
            if ($mirror !== null) {
                new ReflectionMethod(DaemonManager::class, 'detachPageMirrorReader')->invoke($this->master);
            }
            if (isset($link, $reader)) {
                $link->close();
                socket_close($reader);
            }
            if (isset($nextLink, $nextReader)) {
                $nextLink->close();
                socket_close($nextReader);
            }
            $exchange?->close();
            if (isset($fixture)) {
                $fixture->close();
            }
            $app->setValue(null, $previousApp);
            Hilos::$cluster = $previousCluster;
            foreach ($environment as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }

    /**
     * @param DeliveryFlowClient $client Browser following the mirror's control
     * @param Socket $socket Browser's wire endpoint
     * @param PeerLink $link Peer of the published replacement
     * @param Socket $reader Replacement's wire endpoint
     * @param array<string, string> $params Full accepted NODE address
     * @param Closure(DaemonAgentMessageDTO): list<SignalDTO> $serve Worker that completed the ordinary UPDATE
     */
    private function assertNodeFullAfterMirrorRecovery(
        DeliveryFlowClient $client, Socket $socket, PeerLink $link, Socket $reader, array $params, Closure $serve,
    ): void {
        $page = DeliveryFlowNodePage::PAGE;
        $windows = ['nodeRows' => ['limit' => 1, 'pageIndex' => 0]];
        $client->acceptJson(json_encode([
            'type' => SignalTypeConstants::PAGE_SUBSCRIBE, 'page' => $page, 'params' => $params, 'tableWindows' => $windows,
        ], JSON_THROW_ON_ERROR));
        $this->master->drain();
        [$full] = $this->takePeerFrames($link, $reader, 1);
        self::assertInstanceOf(PeerSignalDTO::class, $full);
        $request = new DaemonAgentMessageDTO(DeliveryFlowAgent::AGENT_TYPE, $full->signal);
        foreach ($this->nodePageWorkerAnswer($request, $params, $windows, 'replacement', $serve) as $reply) {
            $this->deliver($reply, $client);
        }
        $client->now += 5_000;
        $this->master->drain();
        $client->write();
        $frames = $this->unpackActionPageFrames($this->read($socket));
        self::assertSame([SignalTypeConstants::RT_STALENESS, 'own_state', SignalTypeConstants::PAGE_RESPONSE, 'after_response'],
            array_column($frames, 'type'));
        self::assertSame(['marker' => 'replacement'], $frames[2]['data']['payload']['data']);
        self::assertFalse($client->hasPendingDeliveries($page));
        self::assertFalse($client->hasPendingWrite());
    }

    /**
     * The interval between admitting a control or answer and starting its write is shorter than a stand tick.
     *
     * @param string $boundary Schedule for the ordinary requests and their socket output
     */
    #[TestWith(['late IPC'])]
    #[TestWith(['packed fallback'])]
    #[TestWith(['updated params'])]
    #[TestWith(['changed identity'])]
    #[TestWith(['rebound before admission'])]
    #[TestWith(['rebound after packing'])]
    #[TestWith(['captured update'])]
    #[TestWith(['fallback lost before first byte'])]
    #[TestWith(['fallback lost after first byte'])]
    #[TestWith(['fallback lost after TLS retention'])]
    #[TestWith(['fallback lost after rebinding'])]
    #[TestWith(['fallback lost before packing'])]
    #[TestWith(['fallback lost before packing', true])]
    #[TestWith(['fallback lost before first byte', true])]
    #[TestWith(['fallback lost after first byte', true])]
    #[TestWith(['fallback lost after TLS retention', true])]
    #[TestWith(['fallback lost after a refused update'])]
    #[TestWith(['fallback worker stopped'])]
    #[TestWith(['fallback worker stopped', true])]
    #[TestWith(['fallback worker stopped with an older update', true])]
    #[TestWith(['fallback returned through relay', true])]
    #[TestWith(['fallback swept by leader recovery'])]
    #[TestWith(['independent frame before return'])]
    public function testNodePageRerouteDropsTheLateFallbackAnswerAfterAnOrdinaryFull(string $boundary, bool $policy = false): void
    {
        $previousCluster = Hilos::$cluster;
        $socketRouter = Hilos::$sr;
        self::assertInstanceOf(DeliveryFlowRouter::class, $socketRouter);
        $environment = [
            'CLUSTER_ENABLED' => 'true', 'CLUSTER_NODE_ID' => 'socket', 'CLUSTER_NODE_NAME' => 'Socket',
            'CLUSTER_NODE_ROLE' => 'master', 'CLUSTER_PEER_ADVERTISE' => '127.0.0.1:7000',
        ];
        $restore = [];
        foreach ($environment as $key => $value) {
            $restore[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        [$peer, $toRemote, $remoteInput] = $this->connectPeer('socket', 'remote', logicalSession: true);
        [$remotePeer, $fromRemote, $remoteOutput] = $this->connectPeer('remote', 'socket', logicalSession: true);
        try {
            Hilos::$env = new EnvAccessor();
            Hilos::$cluster = $socketCluster = new ClusterContext();
            $socketCluster->registerClientSignalSink($this->master);
            $socketRouter->useBoundNodePageRoute = true;
            $this->master->registerServer($peer);
            [$client, $socket] = $this->connect(ClusterAcceptKey::compose('socket', str_repeat('a', ClusterAcceptKey::RANDOM_LENGTH)));
            [$otherClient, $otherSocket] = $this->connect();
            $remote = $toRemote->remoteIdentity();
            self::assertNotNull($remote);
            $socketCluster->registry()->recordPeer($remote, microtime(true));

            $serving = new DeliveryFlowMaster();
            $remoteRouter = Hilos::$sr;
            Hilos::$sr = $socketRouter;
            $remoteWorker = new DeliveryFlowWorkerServer($serving->getAgentManagerDaemon());
            $serving->registerServer($remoteWorker);
            $serving->registerServer($remotePeer);
            $remoteCluster = new ClusterContext();
            $this->registerPagePeer($remoteCluster, $serving, 'remote', $client->acceptKey);

            $page = DeliveryFlowNodePage::PAGE;
            $params = ['nodeId' => 'remote', 'filter' => 'active'];
            $open = function (array $route, array $windows) use ($client, $page): void {
                $client->acceptJson(json_encode([
                    'type' => SignalTypeConstants::PAGE_SUBSCRIBE, 'page' => $page, 'params' => $route, 'tableWindows' => $windows,
                ], JSON_THROW_ON_ERROR));
                $this->master->drain();
            };
            $transferToRemote = function () use ($toRemote, $remoteInput, $fromRemote, $remoteOutput, $serving): void {
                $wire = PeerTestSession::drainWriter($toRemote, $remoteInput);
                if ($wire !== '') {
                    $this->feedPeerWire($fromRemote, $remoteOutput, $wire);
                    $serving->drain();
                }
            };
            $serveRemote = function (array $windows, string $marker) use (
                $transferToRemote, $serving, $remoteWorker, $remoteRouter, $remoteCluster, $socketRouter, $socketCluster,
                $toRemote, $remoteInput, $fromRemote, $remoteOutput, $params,
            ): WebSocketPageSubscribeSignalDTO {
                Hilos::$sr = $remoteRouter;
                Hilos::$cluster = $remoteCluster;
                $transferToRemote();
                self::assertCount(1, $remoteWorker->requests);
                $request = array_pop($remoteWorker->requests);
                foreach ($this->nodePageWorkerAnswer($request, $params, $windows, $marker) as $reply) {
                    $this->queueServingWorkerReply($serving, $reply);
                }
                $wire = PeerTestSession::drainWriter($fromRemote, $remoteOutput);
                Hilos::$sr = $socketRouter;
                Hilos::$cluster = $socketCluster;
                $this->feedPeerWire($toRemote, $remoteInput, $wire);
                $this->master->drain();

                return $request->signal->data;
            };
            $readFull = function (string $marker) use ($client, $socket, $page): void {
                $client->write();
                $responses = array_values(array_filter($this->unpackActionPageFrames($this->read($socket)),
                    static fn (array $frame): bool => $frame['type'] === SignalTypeConstants::PAGE_RESPONSE));
                self::assertCount(1, $responses);
                self::assertSame($page, $responses[0]['data']['page']);
                self::assertSame(['marker' => $marker], $responses[0]['data']['payload']['data']);
            };
            $control = [['type' => 'page_resubscribe', 'data' => ['page' => $page, 'params' => $params]]];

            $open($params, []);
            $initial = $serveRemote([], 'initial remote');
            $readFull('initial remote');
            self::assertSame('remote', $socketRouter->pageSubscription($client->acceptKey)->agentNode);
            self::assertSame($initial->deliveryId, $socketRouter->pageSubscription($client->acceptKey)->socketDeliveryId);
            self::assertFalse($client->hasPendingDeliveries($page));
            self::assertSame([], $this->pending());
            self::assertSame([], $this->pending($serving));

            $rebind = static function () use ($client, $socketRouter, $page, $params, $initial): void {
                $fallback = $socketRouter->pageSubscription($client->acceptKey);
                self::assertNull($fallback->agentNode);
                $socketRouter->bindPageAgent($client->acceptKey, $page, $fallback->agentType, $fallback->agentIndex, 'remote');
                $registration = $socketRouter->pageSubscription($client->acceptKey);
                self::assertSame('remote', $registration->agentNode);
                self::assertSame($params, $registration->params);
                self::assertSame($initial->deliveryId, $registration->socketDeliveryId);
                self::assertTrue($client->isCurrentPageSubscription($page, $initial->deliveryId));
            };
            if ($boundary === 'rebound before admission') {
                $client->refuseRecoveryAdmission = true;
                $client->onRefusedRecoveryAdmission = $rebind;
            }
            $socketCluster->registry()->markOffline('remote', microtime(true));
            $this->master->onNodeLeft($this->remoteNode());
            $this->master->drain();
            if ($boundary === 'rebound before admission' || $boundary === 'rebound after packing') {
                if ($boundary === 'rebound after packing') {
                    self::assertSame($control, $this->holdNodePageSocketWrite($client, $socket));
                    $rebind();
                } else {
                    self::assertFalse($client->refuseRecoveryAdmission);
                    self::assertFalse($client->hasPendingWrite());
                }
                $current = $socketRouter->pageSubscription($client->acceptKey);
                self::assertSame('remote', $current->agentNode);
                $client->write();
                self::assertSame([], $this->read($socket));
                self::assertFalse($client->hasPendingWrite());
                self::assertSame($current, $socketRouter->pageSubscription($client->acceptKey));
                return;
            }
            self::assertNull($socketRouter->pageSubscription($client->acceptKey)->agentNode);
            self::assertSame([], $this->worker->requests);
            self::assertSame([], $this->pending());
            if ($boundary === 'independent frame before return') {
                self::assertSame($control, $this->holdNodePageSocketWrite($client, $socket));
                $neighbor = ['type' => 'own_state', 'data' => ['ready' => true]];
                $client->sendFrame(json_encode($neighbor, JSON_THROW_ON_ERROR));
                $socketCluster->registry()->recordPeer($remote, microtime(true));
                $this->master->onNodeJoined(ClusterNode::fromIdentity($remote, true, microtime(true)));
                $this->master->drain();
                self::assertSame('remote', $socketRouter->pageSubscription($client->acceptKey)->agentNode);
                self::assertSame($initial->deliveryId, $client->pageOpeningId($page));
                self::assertSame([], $this->pending());

                $client->now += 5_000;
                $client->write();
                $frames = $this->read($socket);
                $client->write();
                self::assertSame([$neighbor, ...$control], [...$frames, ...$this->read($socket)]);
                self::assertFalse($client->hasPendingWrite());
                return;
            }
            if ($boundary === 'captured update' || str_starts_with($boundary, 'fallback ')) {
                $this->checkNodePageRecoveryWithAnotherUpdate($client, $socket, $socketCluster, $peer, $remote, $control, $boundary, $policy);
                return;
            }
            if ($boundary === 'updated params' || $boundary === 'changed identity') {
                self::assertSame($control, $this->holdNodePageSocketWrite($client, $socket));
                $identity = $client->pageConnectionIdentity();
                if ($boundary === 'updated params') {
                    $filter = str_repeat('paused-', 10);
                    $neighbor = ['type' => 'own_state', 'data' => ['ready' => true]];
                    $client->sendDeliveryFrame(DeliveryFrame::fromEnvelope($neighbor)->withPageScope($initial->deliveryId));
                    self::assertSame([...$control, $neighbor], $this->holdNodePageSocketWrite($client, $socket));
                    $client->acceptJson(json_encode([
                        'type' => SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION, 'page' => $page, 'params' => ['filter' => $filter],
                    ], JSON_THROW_ON_ERROR));
                    $client->write();
                    self::assertSame([], $this->read($socket), 'The parsed update still needs its registry verdict.');
                    $this->master->drain();
                    self::assertCount(1, $this->worker->requests);
                    $update = array_pop($this->worker->requests)->signal->data;
                    self::assertInstanceOf(WebSocketPageUpdateSubscriptionSignalDTO::class, $update);
                    self::assertNotSame($initial->deliveryId, $update->deliveryId);
                } else {
                    $this->browser->identities[$client->acceptKey] = ConnectionIdentity::resolved(7);
                    self::assertNotSame($identity, $client->pageConnectionIdentity());
                    self::assertTrue($client->hasCurrentPageDeliveryIdentity());
                }
                $registration = $socketRouter->pageSubscription($client->acceptKey);
                self::assertSame($initial->deliveryId, $registration->socketDeliveryId);
                self::assertTrue($client->isCurrentPageSubscription($page, $initial->deliveryId));
                $expected = $boundary === 'updated params' ? ['nodeId' => 'remote', 'filter' => $filter] : $params;
                self::assertSame($expected, $registration->params);
                $client->write();
                self::assertSame($boundary === 'updated params' ? [[
                    'type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => ['page' => $page, 'params' => $expected],
                ]] : [], $this->read($socket));
                self::assertTrue($client->isCurrentPageSubscription($page, $initial->deliveryId));
                if ($boundary === 'updated params') {
                    $client->write();
                    self::assertSame([$neighbor], $this->read($socket), 'The longer control leaves the following scoped frame intact.');
                }
                $client->write();
                self::assertSame([], $this->read($socket));
                return;
            }
            $client->write();
            $departure = $this->read($socket);
            self::assertSame($control, $departure);

            // Drain the former owner's release before sending another browser FULL.
            Hilos::$sr = $remoteRouter;
            Hilos::$cluster = $remoteCluster;
            $transferToRemote();
            self::assertSame([SignalTypeConstants::PAGE_UNSUBSCRIBE], array_map(
                static fn (DaemonAgentMessageDTO $message): string => $message->signal->signalType->getType(), $remoteWorker->requests,
            ));
            $remoteWorker->requests = [];
            Hilos::$sr = $socketRouter;
            Hilos::$cluster = $socketCluster;

            $fallbackWindows = ['hilosLogKeys' => ['limit' => 2, 'pageIndex' => 1]];
            $open($departure[0]['data']['params'], $fallbackWindows);
            self::assertCount(1, $this->worker->requests);
            $fallback = array_pop($this->worker->requests);
            // Hold the answer at IPC, or let the same ordinary answer reach the unwritten socket buffer.
            $delayed = [];
            foreach ($this->nodePageWorkerAnswer($fallback, $params, $fallbackWindows, 'local fallback') as $reply) {
                if ($boundary === 'late IPC'
                    && ($reply->data->data instanceof PageResponseSignalData || $reply->data->data instanceof DeliveryCompleteSignalData)) {
                    $delayed[] = $reply;
                } else {
                    $this->queueServingWorkerReply($this->master, $reply);
                }
            }
            $fallbackId = $fallback->signal->data->deliveryId;
            self::assertNotSame($initial->deliveryId, $fallbackId);
            $freshWindows = ['hilosLogKeys' => ['limit' => 1, 'pageIndex' => 2]];
            if ($boundary === 'packed fallback') {
                self::assertFalse($client->isDeliveryPending($page, $fallbackId));
                $packed = array_values(array_filter($this->unpackActionPageFrames($this->holdNodePageSocketWrite($client, $socket)),
                    static fn (array $frame): bool => $frame['type'] === SignalTypeConstants::PAGE_RESPONSE));
                self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($packed, 'type'));
                self::assertSame(['marker' => 'local fallback'], $packed[0]['data']['payload']['data']);
                $packedOffsets = $this->scopedWriterOffsets($client);
                self::assertCount(1, $packedOffsets);
                self::assertTrue($client->isCurrentPageSubscription($page, $fallbackId));

                // Membership returns while the old answer waits for its first byte.
                $socketCluster->registry()->recordPeer($remote, microtime(true));
                $this->master->onNodeJoined(ClusterNode::fromIdentity($remote, true, microtime(true)));
                $this->master->drain();
                self::assertSame('remote', $socketRouter->pageSubscription($client->acceptKey)->agentNode);
                self::assertTrue($client->isCurrentPageSubscription($page, $fallbackId));
                $open($params, $freshWindows);
                self::assertNotSame($fallbackId, $client->pageOpeningId($page));
                self::assertSame($packedOffsets, $this->scopedWriterOffsets($client));
                for ($pass = 0; $pass < 2; $pass++) {
                    $client->write();
                    self::assertNotContains(SignalTypeConstants::PAGE_RESPONSE, array_column(
                        $this->unpackActionPageFrames($this->read($socket)), 'type',
                    ));
                }
                self::assertNull(new ReflectionProperty(WebSocketClient::class, 'scopedWrites')->getValue($client));
                $fresh = $serveRemote($freshWindows, 'returned remote');
                self::assertNotSame($fallbackId, $fresh->deliveryId);
                $client->now += 5_000;
                $readFull('returned remote');
                self::assertFalse($client->hasPendingWrite());
                self::assertSame([], $this->pending());
                self::assertSame([], $this->pending($serving));
                return;
            }
            self::assertTrue($client->isDeliveryPending($page, $fallbackId));
            $client->write();
            self::assertSame([], $this->read($socket));

            $socketCluster->registry()->recordPeer($remote, microtime(true));
            $this->master->onNodeJoined(ClusterNode::fromIdentity($remote, true, microtime(true)));
            $this->master->drain();
            self::assertSame('remote', $socketRouter->pageSubscription($client->acceptKey)->agentNode);
            self::assertSame($fallbackId, $socketRouter->pageSubscription($client->acceptKey)->socketDeliveryId);
            self::assertFalse($client->isDeliveryPending($page, $fallbackId));
            self::assertSame([], $this->pending());
            self::assertSame([SignalTypeConstants::PAGE_UNSUBSCRIBE], array_map(
                static fn (DaemonAgentMessageDTO $message): string => $message->signal->signalType->getType(), $this->worker->requests,
            ));
            self::assertFalse($toRemote->hasPendingWrite());
            $client->now += 5_000;
            $client->write();
            $return = $this->read($socket);
            self::assertSame($control, $return);

            $open($return[0]['data']['params'], $freshWindows);
            $fresh = $serveRemote($freshWindows, 'returned remote');
            self::assertNotSame($fallbackId, $fresh->deliveryId);
            $readFull('returned remote');
            self::assertTrue($client->isCurrentPageSubscription($page, $fresh->deliveryId));
            self::assertFalse($client->hasPendingDeliveries($page));
            self::assertSame([], $this->pending());
            self::assertSame([], $this->pending($serving));

            foreach ($delayed as $reply) {
                $this->queueServingWorkerReply($this->master, $reply);
            }
            self::assertCount(2, $delayed);
            self::assertFalse($client->hasPendingWrite(), 'Late IPC must stop before admitting any socket output.');
            $client->now += 5_000;
            $client->write();
            self::assertSame([], $this->read($socket), 'The fallback answer arrived after the current FULL was written.');
            self::assertFalse($client->hasPendingWrite());
            self::assertTrue($client->isCurrentPageSubscription($page, $fresh->deliveryId));
            self::assertSame([], $this->pending());
            $otherClient->now = $client->now;
            $otherClient->write();
            self::assertSame([], $this->read($otherSocket));
        } finally {
            $toRemote->close();
            $fromRemote->close();
            socket_close($remoteInput);
            socket_close($remoteOutput);
            Hilos::$sr = $socketRouter;
            Hilos::$cluster = $previousCluster;
            foreach ($restore as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }

    /**
     * @param DeliveryFlowClient $client Socket of the already answered FULL
     * @param Socket $socket Browser's end of that opening
     * @param ClusterContext $cluster Membership and placement read by the socket master
     * @param PeerServer $peer Socket master's peer server for the two serving nodes
     * @param NodeIdentity $remote Named replica that just left
     * @param list<array<string, mixed>> $departure First offered NODE control
     * @param string $boundary The next membership fact relative to the first write
     * @param bool $policy Whether the fallback uses POLICY placement
     */
    private function checkNodePageRecoveryWithAnotherUpdate(
        DeliveryFlowClient $client, Socket $socket, ClusterContext $cluster, PeerServer $peer, NodeIdentity $remote,
        array $departure, string $boundary, bool $policy,
    ): void {
        $page = DeliveryFlowNodePage::PAGE;
        $opening = $client->pageOpeningId($page);
        $pages = SignalDispatcherFixture::owner($this->master)->pendingPageIndex();
        $update = function (string $filter) use ($client, $page, $pages, $opening): PendingPageDelivery {
            $client->acceptJson(json_encode([
                'type' => SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION, 'page' => $page, 'params' => ['filter' => $filter],
            ], JSON_THROW_ON_ERROR));
            $this->master->drain();
            $attempt = $pages->last($client->acceptKey);
            self::assertNotNull($attempt);
            self::assertSame(['filter' => $filter], $attempt->params);
            self::assertTrue($client->isDeliveryPending($page, $attempt->deliveryId));
            self::assertSame($opening, Hilos::$sr->pageSubscription($client->acceptKey)->socketDeliveryId);
            return $attempt;
        };

        if ($boundary !== 'fallback lost before packing') {
            self::assertSame($departure, $this->holdNodePageSocketWrite($client, $socket));
        }
        if ($boundary === 'captured update') {
            $first = $update('first');
            self::assertNull($first->nodeId);
            $cluster->registry()->recordPeer($remote, microtime(true));
            $this->master->onNodeJoined(ClusterNode::fromIdentity($remote, true, microtime(true)));
            $this->master->drain();
            self::assertSame('remote', Hilos::$sr->pageSubscription($client->acceptKey)->agentNode);
            self::assertFalse($client->isDeliveryPending($page, $first->deliveryId));
            self::assertNull($pages->get($client->acceptKey, $first->deliveryId));
            self::assertSame('remote', $update('second')->nodeId);

            $client->now += 5_000;
            $client->write();
            $frames = $this->read($socket);
            $client->write();
            self::assertSame([['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => [
                'page' => $page, 'params' => ['nodeId' => 'remote', 'filter' => 'second'],
            ]]], [...$frames, ...$this->read($socket)]);
            return;
        }

        [, $fallbackLink, $fallbackReader] = $this->connectPeer('socket', 'fallback', $peer, logicalSession: true);
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        try {
            if ($policy) {
                $app->setValue(null, DeliveryFlowActionHilos::class);
            }
            $fallback = $fallbackLink->remoteIdentity();
            self::assertNotNull($fallback);
            $cluster->registry()->recordPeer($fallback, microtime(true));
            $workerStop = str_starts_with($boundary, 'fallback worker stopped');
            $localFallback = $workerStop || $boundary === 'fallback swept by leader recovery';
            if (!$localFallback) {
                $placement = $this->createStub(WorkerPlacement::class);
                $placement->method('locate')->willReturn(AgentLocation::onNode('fallback'));
                $cluster->registerWorkerPlacement($placement);
            }
            $prefix = '';
            $expected = [];
            $neighbor = ['type' => 'own_state', 'data' => ['ready' => true]];
            if (in_array($boundary, ['fallback lost after first byte', 'fallback lost after a refused update'], true)) {
                $prefix = $this->startBrowserFrame($client, $socket, 'written');
                self::assertSame(1, strlen($prefix));
                $expected = $departure;
            } elseif ($boundary === 'fallback lost after TLS retention') {
                self::assertSame('', $this->startBrowserFrame($client, $socket, 'retained'));
                $expected = $departure;
            } else {
                $client->sendFrame(json_encode($neighbor, JSON_THROW_ON_ERROR));
            }
            $older = $boundary === 'fallback worker stopped with an older update' ? $update('older') : null;
            $attempt = $update('first');
            self::assertSame($localFallback ? null : 'fallback', $attempt->nodeId);
            if (!$localFallback) {
                $this->takePeerFrames($fallbackLink, $fallbackReader, 1);
            }
            if ($boundary === 'fallback lost after a refused update') {
                $client->acceptJson(json_encode([
                    'type' => SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION,
                    'page' => $page, 'params' => ['nodeId' => 'fallback', 'filter' => 'declined'],
                ], JSON_THROW_ON_ERROR));
                $vetoed = $client->latestPageDeliveryId();
                $this->master->drain();
                self::assertNotSame($attempt->deliveryId, $vetoed);
                self::assertFalse($client->isDeliveryPending($page, $vetoed));
                self::assertTrue($client->isAcceptedPageDelivery($attempt->deliveryId));
            }
            if ($boundary === 'fallback lost after rebinding') {
                $router = Hilos::$sr;
                $previous = $router->pageSubscription($client->acceptKey);
                $router->bindPageAgent($client->acceptKey, $page, $previous->agentType, $previous->agentIndex, $remote->nodeId);
                $router->bindPageAgent($client->acceptKey, $page, $previous->agentType, $previous->agentIndex, $previous->agentNode);
                $current = $router->pageSubscription($client->acceptKey);
                self::assertSame($previous->agentNode, $current->agentNode);
                self::assertFalse($previous->isSamePageReturnRegistration($current));
            }

            if ($workerStop) {
                $this->master->onAgentStopped('owner');
            } elseif ($boundary === 'fallback swept by leader recovery') {
                $binding = Hilos::$sr->pageSubscription($client->acceptKey);
                new ReflectionMethod(DaemonManager::class, 'queueLeaderPageRecovery')
                    ->invoke($this->master, Hilos::$sr, $client, $binding, $pages->sourceWatermark());
            } elseif ($boundary === 'fallback returned through relay') {
                $relay = new ReflectionMethod(DaemonManager::class, 'returnRelayedPageDelivery');
                SignalDispatcherFixture::queue($this->master, fn (SignalDispatch $dispatch): Generator => $relay->invoke(
                    $this->master, $dispatch, $client->acceptKey, $page, $attempt->params, $attempt->deliveryId,
                ));
            } else {
                $cluster->registry()->markOffline('fallback', microtime(true));
                $this->master->onNodeLeft(ClusterNode::fromIdentity($fallback, false, microtime(true)));
            }
            $this->master->drain();
            self::assertFalse($client->isDeliveryPending($page, $attempt->deliveryId));
            self::assertNull($pages->get($client->acceptKey, $attempt->deliveryId));
            if ($older !== null) {
                self::assertFalse($client->isDeliveryPending($page, $older->deliveryId));
                self::assertNull($pages->get($client->acceptKey, $older->deliveryId));
            }
            self::assertSame($opening, Hilos::$sr->pageSubscription($client->acceptKey)->socketDeliveryId);
            if ($boundary === 'fallback returned through relay') {
                $action = $client->pageOpeningRecovery($page)?->currentAction();
                self::assertSame($attempt->deliveryId, $action?->deliveryId);
                self::assertSame($attempt->agentId, $action->returningAgent());
            }

            $client->now += 5_000;
            $client->write();
            $bytes = $prefix . $this->readBytes($socket);
            $client->write();
            $control = ['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => [
                'page' => $page, 'params' => ['nodeId' => 'remote', 'filter' => 'first'],
            ]];
            $expected = match (true) {
                $expected !== [] => [...$expected, $control],
                $boundary === 'fallback lost after rebinding' => [$neighbor, $control],
                default => [$control, $neighbor],
            };
            self::assertSame($expected, $this->decodeFrames($bytes . $this->readBytes($socket)));
            self::assertFalse($client->hasPendingWrite());
        } finally {
            $app->setValue(null, $previousApp);
            $fallbackLink->close();
            socket_close($fallbackReader);
        }
    }

    /**
     * @param DeliveryFlowClient $client Writer to advance without releasing its buffered bytes
     * @param ?Socket $socket Plain browser end, if the writer uses TCP without TLS
     * @return list<array<string, mixed>> Frames already packed in the transport buffer
     */
    private function holdNodePageSocketWrite(DeliveryFlowClient $client, ?Socket $socket): array
    {
        $client->holdBrowserWrite = true;
        $client->now += 5_000;
        $client->write();
        $client->holdBrowserWrite = false;
        if ($socket !== null) {
            self::assertSame([], $this->read($socket));
        }
        return $this->decodeFrames(new ReflectionProperty(AbstractClient::class, 'writeBuffer')->getValue($client));
    }

    /**
     * @param DaemonAgentMessageDTO $request Ordinary FULL dispatched to this owner
     * @param array<string, string> $params Complete address and filters from the tab
     * @param array<string, array<string, int>> $windows Windows sent with this opening
     * @param string $marker Distinct page data emitted by this owner
     * @param ?Closure(DaemonAgentMessageDTO): list<SignalDTO> $serve Existing worker when checking two requests on one execution
     * @return list<SignalDTO> Complete answer read from worker IPC
     */
    private function nodePageWorkerAnswer(
        DaemonAgentMessageDTO $request, array $params, array $windows, string $marker, ?Closure $serve = null,
    ): array {
        self::assertSame(SignalTypeConstants::PAGE_SUBSCRIBE, $request->signal->signalType->getType());
        self::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $request->signal->data);
        self::assertSame(DeliveryFlowNodePage::PAGE, $request->signal->data->page);
        self::assertSame($params, $request->signal->data->params);
        self::assertSame($windows, array_map(
            static fn (TableWindowDescriptorDTO $descriptor): array => $descriptor->toArray(), $request->signal->data->tableWindows,
        ));
        $answer = ($serve ?? $this->nodePageWorker($marker))($request);
        $responses = array_values(array_filter($answer,
            static fn (SignalDTO $signal): bool => $signal->data->data instanceof PageResponseSignalData));
        self::assertCount(1, $responses);
        self::assertSame($request->signal->data->deliveryId, $responses[0]->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID]);
        self::assertSame(['marker' => $marker], $responses[0]->data->data->payload->data);
        $completion = $answer[array_key_last($answer)]->data->data;
        self::assertInstanceOf(DeliveryCompleteSignalData::class, $completion);
        self::assertSame($request->signal->data->deliveryId, $completion->deliveryId);

        return $answer;
    }

    /**
     * @param string $marker Data emitted in the worker's FULL reply
     * @return Closure(DaemonAgentMessageDTO): list<SignalDTO> Worker with an initially empty subscription mirror
     */
    private function nodePageWorker(string $marker): Closure
    {
        $router = Hilos::$sr;
        $factory = new DeliveryFlowFactory(new DeliveryFlowAgent());
        $page = $factory->getPage(DeliveryFlowNodePage::PAGE);
        self::assertInstanceOf(DeliveryFlowNodePage::class, $page);
        $page->payload = new PagePayload(data: ['marker' => $marker]);
        $workerRouter = new SignalRouter();
        $worker = new DeliveryFlowWorker(new PageSignalRouter($factory, new ActionRouteConfig()), $workerRouter);
        Hilos::$sr = $router;

        return function (DaemonAgentMessageDTO $request) use ($worker, $workerRouter): array {
            $router = Hilos::$sr;
            [$daemon, $reader] = $this->attachWorkerIpc($worker);
            try {
                Hilos::$sr = $workerRouter;
                $worker->handleDaemonMessage($request);
                return $this->drainWorkerSignals($worker, $daemon, $reader);
            } finally {
                $daemon->close();
                socket_close($reader);
                Hilos::$sr = $router;
            }
        };
    }

    #[TestWith([false, 'pending'])]
    #[TestWith([true, 'pending'])]
    #[TestWith([false, 'completed before the visit'])]
    #[TestWith([false, 'update after capture'])]
    #[TestWith([false, 'replacement registration'])]
    public function testNodePageRerouteKeepsTheOriginalBindingUntilItsReplicaFreezeFinishes(bool $backOnline, string $attempt): void
    {
        $previousCluster = Hilos::$cluster;
        $environment = [];
        foreach (['CLUSTER_ENABLED', 'CLUSTER_NODE_ID', 'CLUSTER_NODE_NAME', 'CLUSTER_NODE_ROLE', 'CLUSTER_PEER_ADVERTISE'] as $key) {
            $environment[$key] = getenv($key);
        }
        [$peer, $link, $reader] = $this->connectPeer('socket', 'remote');
        try {
            putenv('CLUSTER_ENABLED=true');
            putenv('CLUSTER_NODE_ID=socket');
            putenv('CLUSTER_NODE_NAME=Local node');
            putenv('CLUSTER_NODE_ROLE=master');
            putenv('CLUSTER_PEER_ADVERTISE=127.0.0.1:7000');
            Hilos::$env = new EnvAccessor();
            Hilos::$cluster = new ClusterContext();
            $this->master->registerServer($peer);
            [$client, $socket] = $this->connect();
            $request = $this->subscribe($client, 'node', ['nodeId' => 'remote']);
            $identity = NodeIdentity::of('remote', 'Node remote', NodeRole::Master, []);
            Hilos::$cluster->registry()->recordPeer($identity, microtime(true));
            Hilos::$sr->bindPageAgent($client->acceptKey, 'node', 'owner', null, 'remote');
            $this->master->route($request, new RemoteAgentDestination('remote', 'owner', null), $this->worker);
            $token = $request->data->deliveryId;
            $pages = SignalDispatcherFixture::owner($this->master)->pendingPageIndex();
            $pending = $pages->get($client->acceptKey, $token);
            self::assertSame('remote', $pending?->nodeId);
            $binding = Hilos::$sr->pageSubscription($client->acceptKey);
            self::assertSame('remote', $binding?->agentNode);
            $boundary = $pages->holdNodeRecovery('remote');
            $candidates = $pages->recoveryCandidates(nodeId: 'remote');

            Hilos::$cluster->registry()->markOffline('remote', microtime(true));
            $this->master->onNodeLeft($this->remoteNode());
            $updated = null;
            $completed = $attempt === 'completed before the visit';
            $route = ['nodeId' => 'remote'];
            if ($completed) {
                $client->completeDelivery('node', $token);
                $pages->remove($client->acceptKey, $token);
            } elseif ($attempt === 'update after capture') {
                $route['filter'] = 'updated';
                $client->acceptJson('{"type":"page_update_subscription","page":"node","params":{"filter":"updated"}}');
                $update = Hilos::$sr->getNextQueuedSignal();
                self::assertInstanceOf(WebSocketPageUpdateSubscriptionSignalDTO::class, $update?->data);
                Hilos::$sr->updatePageSubscription('node', $update->data);
                $client->finishPageUpdatePreparation($update->data->deliveryId, accepted: true);
                $this->master->route($update, new RemoteAgentDestination('remote', 'owner', null), $this->worker);
                $updated = $pages->last($client->acceptKey);
                self::assertSame($update->data->deliveryId, $updated?->deliveryId);
                $binding = Hilos::$sr->pageSubscription($client->acceptKey);
            }
            $this->master->drain();
            $client->write();
            self::assertSame($binding, Hilos::$sr->pageSubscription($client->acceptKey));
            self::assertSame($completed ? null : $pending, $pages->get($client->acceptKey, $token));
            self::assertSame(!$completed, $client->isDeliveryPending('node', $token));
            self::assertFalse($link->hasPendingWrite());
            self::assertSame([], $this->read($socket));
            if ($backOnline) {
                Hilos::$cluster->registry()->recordPeer($identity, microtime(true));
                $this->master->onNodeJoined(ClusterNode::fromIdentity($identity, true, microtime(true)));
                $this->master->drain();
                self::assertSame($binding, Hilos::$sr->pageSubscription($client->acceptKey));
                self::assertSame($pending, $pages->get($client->acceptKey, $token));
                self::assertTrue($client->isDeliveryPending('node', $token));
                $client->write();
                self::assertSame([], $this->read($socket));
            }

            $replacement = null;
            if ($attempt === 'replacement registration') {
                $replacement = $this->subscribe($client, 'node', $route);
                $binding = Hilos::$sr->pageSubscription($client->acceptKey);
                self::assertNotSame($token, $replacement->data->deliveryId);
            }
            $pages->releaseNodeRecovery('remote', $boundary);
            $this->visitFrozenPageCandidates($candidates);
            $client->write();
            if ($replacement !== null) {
                self::assertSame($binding, Hilos::$sr->pageSubscription($client->acceptKey));
                self::assertTrue($client->isDeliveryPending('node', $replacement->data->deliveryId));
                self::assertSame([], $this->read($socket));
                return;
            }
            self::assertSame($backOnline ? 'remote' : null, Hilos::$sr->pageSubscription($client->acceptKey)->agentNode);
            self::assertNull($pages->get($client->acceptKey, $token));
            self::assertFalse($client->isDeliveryPending('node', $token));
            self::assertSame([['type' => 'page_resubscribe', 'data' => ['page' => 'node', 'params' => $route]]], $this->read($socket));
            if ($updated !== null) {
                self::assertSame($updated, $pages->get($client->acceptKey, $updated->deliveryId));
                self::assertTrue($client->isDeliveryPending('node', $updated->deliveryId));
            }
        } finally {
            $link->close();
            socket_close($reader);
            Hilos::$cluster = $previousCluster;
            foreach ($environment as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }

    #[TestWith(['released'])]
    #[TestWith(['frozen again'])]
    #[TestWith(['readdressed'])]
    #[TestWith(['freeze after admission'])]
    public function testSynchronousPeerRefusalWaitsForTheFreezeBeforeCompletingItsSocket(string $afterFreeze): void
    {
        [$client, $socket] = $this->connect();
        $signal = $this->subscribe($client);
        $token = $signal->data->deliveryId;
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $pages = $dispatcher->pendingPageIndex();
        $refusing = $this->createStub(AgentSignalMesh::class);
        $refusing->method('sendSignalToNode')->willReturnCallback(static function () use ($pages, $afterFreeze, &$boundary, &$candidates): bool {
            if ($afterFreeze !== 'freeze after admission') {
                $boundary = $pages->holdNodeRecovery('remote');
                $candidates = $pages->recoveryCandidates(nodeId: 'remote');
            }
            return false;
        });
        $dispatch = SignalDispatcherFixture::direct($signal);
        $outcome = $this->master->deliverSignalAgent(
            $dispatch, $this->worker, $refusing, new RemoteAgentDestination('remote', 'owner', null), $signal,
        );
        self::assertSame(AgentDeliveryOutcome::RemoteUnreachable, $outcome);
        $pending = $pages->get($client->acceptKey, $token);
        self::assertSame('remote', $pending?->nodeId);
        $this->master->answerSignalAgentOutcome($dispatch, $signal, $outcome, 'owner', false);
        if ($afterFreeze === 'freeze after admission') {
            $boundary = $pages->holdNodeRecovery('remote');
            $candidates = $pages->recoveryCandidates(nodeId: 'remote');
        }
        $this->master->drain();
        self::assertSame($pending, $pages->get($client->acceptKey, $token));
        self::assertTrue($client->isDeliveryPending('delivery', $token));
        $client->write();
        self::assertSame([], $this->read($socket));

        $pages->releaseNodeRecovery('remote', $boundary);
        if ($afterFreeze === 'readdressed') {
            $this->queueFrozenPageCandidates($candidates);
            self::assertTrue(Hilos::$sr->hasQueuedSignals());
            $replacement = new PendingPageDelivery($client->acceptKey, 'delivery', $token, [], 'owner', 'another-node');
            $dispatcher->recordPendingPageDelivery($replacement);
            $this->master->drain();
            self::assertSame($replacement, $pages->get($client->acceptKey, $token));
            self::assertTrue($client->isDeliveryPending('delivery', $token));
            $client->write();
            self::assertSame([], $this->read($socket));
            return;
        }
        if ($afterFreeze === 'frozen again') {
            $this->queueFrozenPageCandidates($candidates);
            self::assertTrue(Hilos::$sr->hasQueuedSignals());
            $boundary = $pages->holdNodeRecovery('remote');
            $candidates = $pages->recoveryCandidates(nodeId: 'remote');
            $this->master->drain();
            self::assertSame($pending, $pages->get($client->acceptKey, $token));
            self::assertTrue($client->isDeliveryPending('delivery', $token));
            $client->write();
            self::assertSame([], $this->read($socket));
            $pages->releaseNodeRecovery('remote', $boundary);
        }
        $this->visitFrozenPageCandidates($candidates);
        self::assertNull($pages->get($client->acceptKey, $token));
        self::assertFalse($client->isDeliveryPending('delivery', $token));
        $client->now += 5_000;
        $client->write();
        $frames = $this->read($socket);
        self::assertSame([SignalConstants::SUBSCRIPTION_PAGE_ERROR], array_column($frames, 'type'));
        self::assertSame('node_unreachable', $frames[0]['data']['errorCode']);
    }

    public function testARefusedRecoveryArmLeavesBothReleasedPagesAndTheirCleanupRunnable(): void
    {
        [$first, $firstSocket] = $this->connect();
        [$second, $socket] = $this->connect();
        [$closed] = $this->connect();
        $pages = SignalDispatcherFixture::owner($this->master)->pendingPageIndex();
        $recover = new ReflectionMethod(DaemonManager::class, 'queueLeaderPageRecovery');
        foreach ([$first, $second, $closed] as $client) {
            $initial = $this->subscribe($client, params: ['room' => '42']);
            $client->completeDelivery('delivery', $initial->data->deliveryId);
            $pages->remove($client->acceptKey, $initial->data->deliveryId);
            $this->clientUpdateOnNode($client, 'remote', ['filter' => 'latest']);
            $this->clientUpdateOnNode($client, 'remote', ['filter' => 'current']);
        }
        $boundary = $pages->holdNodeRecovery('remote');
        foreach ([$first, $second, $closed] as $client) {
            $recover->invoke($this->master, Hilos::$sr, $client, Hilos::$sr->pageSubscription($client->acceptKey), $pages->sourceWatermark());
        }
        $this->master->drain();
        $effects = new ReflectionProperty($pages, 'recoveryEffects');
        self::assertCount(3, $effects->getValue($pages));
        $this->server->dropClient($closed);
        $this->master->drain();
        self::assertCount(2, $effects->getValue($pages));

        $secondPending = $pages->last($second->acceptKey);
        $secondSource = $pages->sourceId($secondPending);
        $second->completeDelivery('delivery', $secondPending->deliveryId);
        $pages->remove($second->acceptKey, $secondPending->deliveryId);
        $retired = new ReflectionProperty($pages, 'recoveryAddresses');
        self::assertArrayHasKey($secondSource, $retired->getValue($pages));
        $loop = new EventLoop();
        $timer = $loop->createTimer(static function (): void {});
        $timer->close();
        new ReflectionProperty(WebSocketClient::class, 'socketWorkTimer')->setValue($first, $timer);
        new ReflectionProperty(WebSocketClient::class, 'remotePageHandoffAt')->setValue($first, 5_000);
        $pages->releaseNodeRecovery('remote', $boundary);
        try {
            $this->visitFrozenPageCandidates((static function (): Generator { yield from []; })());
        } finally {
            new ReflectionProperty(WebSocketClient::class, 'socketWorkTimer')->setValue($first, null);
            new ReflectionProperty(WebSocketClient::class, 'remotePageHandoffAt')->setValue($first, null);
        }

        self::assertNull($pages->last($first->acceptKey));
        self::assertArrayNotHasKey($secondSource, $retired->getValue($pages));
        self::assertSame([], $effects->getValue($pages));
        $second->write();
        self::assertSame([[
            'type' => SignalConstants::PAGE_RESUBSCRIBE,
            'data' => ['page' => 'delivery', 'params' => ['room' => '42', 'filter' => 'current']],
        ]], $this->read($socket));
        $first->write();
        self::assertSame([[
            'type' => SignalConstants::PAGE_RESUBSCRIBE,
            'data' => ['page' => 'delivery', 'params' => ['room' => '42', 'filter' => 'current']],
        ]], $this->read($firstSocket));
        self::assertNull($pages->last($first->acceptKey));
        self::assertSame([], $effects->getValue($pages));
        $this->visitFrozenPageCandidates((static function (): Generator { yield from []; })());
        $first->write();
        self::assertSame([], $this->read($firstSocket));
        $second->write();
        self::assertSame([], $this->read($socket));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testARecoveryRefusedBeforeEnqueueRechecksItsCanceledOpening(bool $reopen): void
    {
        [$client, $socket] = $this->connect();
        $params = ['room' => '42'];
        $request = $this->subscribe($client, params: $params);
        $id = $request->data->deliveryId;
        $client->refuseRecoveryAdmission = true;
        $this->master->deliverSignalToClient($client->acceptKey, new SignalDTO(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::PAGE_RESUBSCRIBE),
            new WebSocketSignalData(new PageResubscribeSignalData('delivery', $params), targetAcceptKey: $client->acceptKey),
        ), $id);
        self::assertFalse($client->isDeliveryPending('delivery', $id));
        $client->write();
        self::assertSame([], $this->read($socket));
        if ($reopen) {
            $replacement = $this->subscribe($client, params: $params);
            self::assertNotSame($id, $replacement->data->deliveryId);
            self::assertTrue($client->isDeliveryPending('delivery', $replacement->data->deliveryId));
        } else {
            $this->master->drain();
        }
        $client->write();
        self::assertSame($reopen ? [] : [[
            'type' => SignalConstants::PAGE_RESUBSCRIBE,
            'data' => ['page' => 'delivery', 'params' => $params],
        ]], $this->read($socket));
        $client->write();
        self::assertSame([], $this->read($socket));
    }

    public function testAnotherFreezeInterruptsPortionedCancellationOfOriginalPageUpdates(): void
    {
        [$client, $socket] = $this->connect();
        $initial = $this->subscribe($client, params: ['room' => '42']);
        $pages = SignalDispatcherFixture::owner($this->master)->pendingPageIndex();
        $client->completeDelivery('delivery', $initial->data->deliveryId);
        $pages->remove($client->acceptKey, $initial->data->deliveryId);
        $updates = [];
        for ($count = 0; $count < 70; ++$count) {
            $this->clientUpdateOnNode($client, 'remote', ['filter' => (string)$count]);
            $updates[] = $pages->last($client->acceptKey)->deliveryId;
        }
        $original = new PageSubscriptionContext(Hilos::$sr, $client->acceptKey, Hilos::$sr->pageSubscription($client->acceptKey));
        $addresses = $pages->captureRegistrationAddresses();
        $guard = new ReflectionMethod(DaemonManager::class, 'pageRegistrationRecoveryGuard')->invoke($this->master, $original, $client);
        $recover = new ReflectionMethod(DaemonManager::class, 'recoverPageRegistration')->invoke(
            $this->master, SignalDispatcherFixture::direct(), $original, $guard,
            iterator_to_array($addresses($client->acceptKey, 'delivery', $pages->sourceWatermark())),
        );
        while ($recover->valid() && $client->isDeliveryPending('delivery', $updates[0])) {
            $recover->next();
        }
        self::assertTrue($recover->valid());
        self::assertFalse($client->isDeliveryPending('delivery', $updates[0]));
        self::assertTrue($client->isDeliveryPending('delivery', $updates[1]));
        $freeze = $pages->holdNodeRecovery('remote');
        while ($recover->valid()) {
            $recover->next();
        }
        self::assertTrue($client->isDeliveryPending('delivery', $updates[1]));
        $client->write();
        self::assertSame([], $this->read($socket));
        $pages->releaseNodeRecovery('remote', $freeze);
        $this->visitFrozenPageCandidates((static function (): Generator { yield from []; })());
        self::assertFalse($client->hasPendingDeliveries('delivery'));
        $client->write();
        self::assertSame([[
            'type' => SignalConstants::PAGE_RESUBSCRIBE,
            'data' => ['page' => 'delivery', 'params' => ['room' => '42', 'filter' => '69']],
        ]], $this->read($socket));
    }

    public function testTwoLeaderEpochsRecoverTheSameOpenPageWithItsCurrentWholeRoute(): void
    {
        [$client, $socket] = $this->connect();
        $initial = $this->subscribe($client, params: ['room' => '42', 'filter' => 'all']);
        $pages = SignalDispatcherFixture::owner($this->master)->pendingPageIndex();
        $client->completeDelivery('delivery', $initial->data->deliveryId);
        $pages->remove($client->acceptKey, $initial->data->deliveryId);
        $this->clientUpdateOnNode($client, 'remote', ['filter' => 'first']);

        $previousApp = Hilos::appClass();
        $previousCluster = Hilos::$cluster;
        $previousEnv = Hilos::$env;
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $environment = [
            'CLUSTER_ENABLED' => 'true', 'CLUSTER_NODE_ID' => 'socket', 'CLUSTER_NODE_NAME' => 'Socket',
            'CLUSTER_NODE_ROLE' => 'master', 'CLUSTER_PEER_ADVERTISE' => '127.0.0.1:7000',
        ];
        $restore = [];
        foreach ($environment as $key => $value) {
            $restore[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        try {
            $app->setValue(null, DeliveryFlowLeaderHilos::class);
            Hilos::$env = new EnvAccessor();
            Hilos::$cluster = new ClusterContext();
            $mesh = $this->createStub(ConsensusMesh::class);
            $mesh->method('onlineMasterIds')->willReturn(['socket', 'first', 'second']);
            $consensus = new ClusterCoordinator(
                new ClusterConsensusConfig('socket', ['socket', 'first', 'second'], 2, 1_000, 1_000, 100),
                $mesh,
                new NullLeadershipObserver(),
            );
            $consensus->onHeartbeat(new PeerHeartbeatDTO(3, 'first', true));
            $consensus->tick(0.0);
            $consensus->noteWebSocketOpen();
            Hilos::$cluster->registerLeadership($consensus);
            new ReflectionProperty(DaemonManager::class, 'webSocketStarted')->setValue($this->master, true);
            new ReflectionMethod(DaemonManager::class, 'attachLeaderPageRecoveryEventLoop')->invoke($this->master);
            $loop = new ReflectionProperty(DaemonManager::class, 'eventLoop')->getValue($this->master);
            $advance = new ReflectionMethod(DaemonManager::class, 'dispatchLeaderPageRecovery');
            $loop->tick();
            $advance->invoke($this->master);
            $this->master->drain();
            self::assertNull($pages->last($client->acceptKey));

            $this->clientUpdateOnNode($client, 'remote', ['filter' => 'second']);
            $update = $pages->last($client->acceptKey);
            $client->completeDelivery('delivery', $update->deliveryId);
            $pages->remove($client->acceptKey, $update->deliveryId);
            $consensus->onHeartbeat(new PeerHeartbeatDTO(4, 'second', true));
            $loop->tick();
            $advance->invoke($this->master);
            $this->master->drain();
            $client->write();
            $batch = $this->read($socket);
            self::assertSame([SignalTypeConstants::SIGNAL_BATCH], array_column($batch, 'type'));
            self::assertSame([
                ['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => ['page' => 'delivery', 'params' => ['room' => '42', 'filter' => 'first']]],
                ['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => ['page' => 'delivery', 'params' => ['room' => '42', 'filter' => 'second']]],
            ], $batch[0]['data']['frames']);
            self::assertSame($initial->data->deliveryId, Hilos::$sr->pageSubscription($client->acceptKey)->socketDeliveryId);
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachLeaderPageRecoveryEventLoop')->invoke($this->master);
            $app->setValue(null, $previousApp);
            Hilos::$cluster = $previousCluster;
            Hilos::$env = $previousEnv;
            foreach ($restore as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }

    public function testLeaderRecoveryQueuedForOneDeliveryLeavesTheNextSameRouteOnItsSocket(): void
    {
        [$client, $socket] = $this->connect();
        $params = ['room' => '42'];
        $initial = $this->subscribe($client, params: $params);
        $recover = new ReflectionMethod(DaemonManager::class, 'queueLeaderPageRecovery');
        $pages = SignalDispatcherFixture::owner($this->master)->pendingPageIndex();
        $recover->invoke($this->master, Hilos::$sr, $client, Hilos::$sr->pageSubscription($client->acceptKey), $pages->sourceWatermark());
        $fresh = $this->subscribe($client, params: $params);
        self::assertNotSame($initial->data->deliveryId, $fresh->data->deliveryId);
        self::assertTrue($client->isDeliveryPending('delivery', $fresh->data->deliveryId));
        self::assertSame($fresh->data->deliveryId, array_key_first($this->pending()[$client->acceptKey]));
        $client->write();
        self::assertSame([], $this->read($socket));
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    #[TestWith([false, false, 1])]
    public function testLeaderRecoveryOfAPendingUpdateKeepsTheWholeRoute(
        bool $completeLatest, bool $freezeAfterCompletion, int $refusedAdmissions = 0,
    ): void
    {
        [$client, $socket] = $this->connect();
        $initial = $this->subscribe($client, params: ['room' => '42', 'filter' => 'all']);
        $pages = SignalDispatcherFixture::owner($this->master)->pendingPageIndex();
        $client->completeDelivery('delivery', $initial->data->deliveryId);
        $pages->remove($client->acceptKey, $initial->data->deliveryId);
        $client->acceptJson('{"type":"page_update_subscription","page":"delivery","params":{"filter":"current"}}');
        $this->master->drain();
        $update = $pages->last($client->acceptKey);
        self::assertSame(['filter' => 'current'], $update?->params);

        $boundary = null;
        if ($completeLatest) {
            $this->clientUpdateOnNode($client, 'remote', ['filter' => 'latest']);
            $second = $pages->last($client->acceptKey);
            if (!$freezeAfterCompletion) {
                $boundary = $pages->holdNodeRecovery('remote');
                $candidates = $pages->recoveryCandidates(nodeId: 'remote');
            }
        }
        $recover = new ReflectionMethod(DaemonManager::class, 'queueLeaderPageRecovery');
        $client->refusedFrameAdmissions = $refusedAdmissions;
        $recover->invoke($this->master, Hilos::$sr, $client, Hilos::$sr->pageSubscription($client->acceptKey), $pages->sourceWatermark());
        if ($freezeAfterCompletion) {
            $client->completeDelivery('delivery', $second->deliveryId);
            $pages->remove($client->acceptKey, $second->deliveryId);
            $boundary = $pages->holdNodeRecovery('remote');
            $candidates = $pages->recoveryCandidates(nodeId: 'remote');
        }
        $this->master->drain();
        if ($boundary !== null) {
            if (!$freezeAfterCompletion) {
                $client->completeDelivery('delivery', $second->deliveryId);
                $pages->remove($client->acceptKey, $second->deliveryId);
            }
            $client->write();
            self::assertSame([], $this->read($socket));
            self::assertSame($update, $pages->get($client->acceptKey, $update->deliveryId));
            $pages->releaseNodeRecovery('remote', $boundary);
            $this->visitFrozenPageCandidates($candidates);
        }
        $client->write();
        self::assertSame(0, $client->refusedFrameAdmissions);
        self::assertNull($pages->last($client->acceptKey));
        self::assertFalse($client->isDeliveryPending('delivery', $update->deliveryId));
        self::assertSame([[
            'type' => SignalConstants::PAGE_RESUBSCRIBE,
            'data' => ['page' => 'delivery', 'params' => ['room' => '42', 'filter' => $completeLatest ? 'latest' : 'current']],
        ]], $this->read($socket));
    }

    /**
     * @param DeliveryFlowClient $client Socket that already registered the page
     * @param string $node Selected worker node
     * @param array<string, string> $params Route patch
     */
    private function clientUpdateOnNode(DeliveryFlowClient $client, string $node, array $params): void
    {
        $request = $this->acceptUpdate($client, $params);
        Hilos::$sr->updatePageSubscription('delivery', $request->data);
        $this->master->route($request, new RemoteAgentDestination($node, 'owner'), $this->worker);
    }

    /** @param Generator<int, ?int> $candidates Original departures' pending page sources */
    private function visitFrozenPageCandidates(Generator $candidates): void
    {
        $this->queueFrozenPageCandidates($candidates);
        $this->master->drain();
    }

    /** @param Generator<int, ?int> $candidates Original departures' pending page sources */
    private function queueFrozenPageCandidates(Generator $candidates): void
    {
        $walk = new ReflectionMethod(DaemonManager::class, 'walkPendingPageRecovery');
        SignalDispatcherFixture::queue($this->master,
            fn (SignalDispatch $dispatch): Generator => $walk->invoke($this->master, $dispatch, $candidates, false, true));
    }

    public function testUnsubscribeAndSocketDropDiscardUnfinishedWorkAndOwnerReferences(): void
    {
        [$client, $socket] = $this->connect();
        $request = $this->subscribe($client);
        $client->sendFrame('{"type":"own_state","data":1}');
        $client->acceptJson('{"type":"page_unsubscribe","page":"delivery"}');
        $this->master->drain();
        self::assertSame([], $this->pending());
        $client->completeDelivery('delivery', $request->data->deliveryId);
        $client->write();
        self::assertSame([], $this->read($socket));
        $this->subscribe($client);
        self::assertCount(1, $this->pending()[$client->acceptKey]);
        $this->server->dropClient($client);
        self::assertSame([], $this->pending());
        self::assertFalse($client->hasPendingWrite());
    }

    public function testGracefulShutdownForcesCompletedWorkAndNeverReleasesAnUnfinishedHold(): void
    {
        [$held, $heldSocket] = $this->connect();
        [$complete, $completeSocket] = $this->connect();
        $this->subscribe($held);
        $held->sendFrame('{"type":"own_state","data":1}');
        $complete->sendFrame('{"type":"toast","data":1}');
        $complete->write();
        $this->read($completeSocket);
        $complete->now = 100;
        $complete->sendFrame('{"type":"toast","data":2}');
        $held->closeOnceWritten();
        $complete->closeOnceWritten();
        $held->now = 10_000;
        $held->write();
        $complete->write();
        self::assertSame([], $this->read($heldSocket));
        self::assertSame([['type' => 'toast', 'data' => 2]], $this->read($completeSocket));
    }

    /** @return array{DeliveryFlowClient, Socket} Accepted socket and its browser end */
    private function connect(?string $acceptKey = null, ?SocketTransportInterface $transport = null): array
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        socket_set_nonblock($pair[0]);
        socket_set_nonblock($pair[1]);
        $client = new DeliveryFlowClient($pair[0], $transport);
        if ($acceptKey !== null) {
            $client->acceptKey = $acceptKey;
        }
        $this->server->attach($client);
        $this->connections[] = [$client, $pair[1]];
        return [$client, $pair[1]];
    }

    private function subscribe(DeliveryFlowClient $client, string $page = 'delivery', array $params = []): SignalDTO
    {
        $client->acceptJson(json_encode([
            'type' => 'page_subscribe', 'page' => $page, 'params' => $params, 'deliveryId' => 'forged',
        ], JSON_THROW_ON_ERROR));
        $this->master->drain();
        $message = array_pop($this->worker->requests);
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $message);
        return $message->signal;
    }

    private function acceptUpdate(DeliveryFlowClient $client, array $params): SignalDTO
    {
        $client->acceptJson(json_encode(['type' => 'page_update_subscription', 'page' => 'delivery', 'params' => $params], JSON_THROW_ON_ERROR));
        $request = Hilos::$sr->getNextQueuedSignal();
        self::assertInstanceOf(WebSocketPageUpdateSubscriptionSignalDTO::class, $request?->data);
        return $request;
    }

    private function assertUpdateAnswer(DeliveryFlowClient $client, Socket $socket, SignalDTO $request): void
    {
        $this->handle($request);
        // A group join the after-hook makes for a connection in the registry goes to the master, outside the answer.
        $signals = array_values(array_filter(
            $this->takeSignals(),
            static fn (SignalDTO $signal): bool => !$signal->data instanceof GroupJoinSignalData,
        ));
        self::assertCount(5, $signals);
        self::assertSame(SignalConstants::DELIVERY_COMPLETE, $signals[4]->signalName->getName());
        self::assertSame($request->data->deliveryId, $signals[4]->data->data->deliveryId);
        foreach ($signals as $signal) {
            $this->deliver($signal, $client, peer: true);
        }
        $client->now += 5000;
        $client->write();
        $frames = $this->read($socket);
        self::assertCount(1, $frames);
        self::assertSame(['own_state', 'page_response', 'table_facet_counts', 'after_response'], array_column($frames[0]['data']['frames'], 'type'));
        self::assertFalse($client->isDeliveryPending('delivery', $request->data->deliveryId));
        self::assertArrayNotHasKey($request->data->deliveryId, $this->pending()[$client->acceptKey] ?? []);
    }

    private function handle(SignalDTO $request): void
    {
        if ($request->data instanceof WebSocketPageUpdateSubscriptionSignalDTO) {
            $this->pages->dispatchPageUpdateSubscription($request->data, SignalSource::WEBSOCKET, $request->signalName->getName());
        } else {
            $this->pages->dispatchPageSubscribe($request->data, SignalSource::WEBSOCKET, $request->signalName->getName());
        }
    }

    /**
     * Runs the page handler directly, using the authority the master put on the request.
     *
     * @param SignalDTO $request Tracked subscribe delivered by the master
     * @param Closure(): void $answer Dispatch or release of the page handler
     */
    private function withConfirmedPageAnswer(SignalDTO $request, Closure $answer): void
    {
        self::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $request->data);
        $identity = PageHandoffIdentity::fromMeta($request->meta);
        self::assertNotNull($identity);
        self::assertEquals($identity, PageHandoffIdentity::current($request->data->acceptKey));
        Hilos::$sr->withPageAnswerAuthority($request->data, $answer, $identity);
    }

    /** @return list<SignalDTO> All output actually queued by the page handler */
    private function takeSignals(): array
    {
        $signals = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $signals[] = $signal;
        }
        return $signals;
    }

    private function deliver(SignalDTO $signal, DeliveryFlowClient $client, bool $peer = false): void
    {
        if ($signal->data instanceof GroupJoinSignalData) {
            // A group join is the worker's word to the master; it never reaches the browser.
            return;
        }
        $message = WorkerDTO::factoryWorkerDTO(new WorkerAgentMessageDTO('owner', $signal)->toJson());
        self::assertInstanceOf(WorkerAgentMessageDTO::class, $message);
        $signal = $message->signal;
        if ($peer) {
            $frame = PeerDTO::fromWire(new PeerClientSignalDTO('remote', 'socket', $client->acceptKey, $signal)->toJson());
            self::assertInstanceOf(PeerClientSignalDTO::class, $frame);
            $signal = $frame->signal;
        }
        $this->master->deliverSignalToClient($client->acceptKey, $signal);
    }

    /** @return array<string, mixed> Master process's actual pending address ledger */
    private function pending(?DaemonManager $master = null): array
    {
        return new ReflectionProperty(SignalDispatcher::class, 'pendingPageDeliveries')
            ->getValue(SignalDispatcherFixture::owner($master ?? $this->master));
    }

    /**
     * @param ?DaemonManager $manager Exact serving master, or this socket master
     * @param bool $released Whether to inspect released rather than blocked entries
     * @return list<ParkedAgentSignal> Actual owner's original envelopes in their existing order
     */
    private function heldAgentFrames(?DaemonManager $manager = null, bool $released = false): array
    {
        $owner = new ReflectionMethod(DaemonManager::class, 'agentSignalHolds')->invoke($manager ?? $this->master);
        $entries = new ReflectionProperty(AgentSignalHolds::class, 'entries')->getValue($owner);
        $frames = [];
        foreach ($entries as $hold) {
            if (($released ? $hold->released : $hold->isParked()) && $hold->parked !== null) {
                $frames[] = $hold->parked;
            }
        }
        return $frames;
    }

    private function remoteNode(): ClusterNode
    {
        return ClusterNode::fromIdentity(NodeIdentity::of('remote', 'Node remote', NodeRole::Master, []), false, microtime(true));
    }

    /** @return list<array<string, mixed>> Physical text frames, with no flattening of signal_batch */
    private function read(Socket $socket): array
    {
        return $this->decodeFrames($this->readBytes($socket));
    }

    private function readBytes(Socket $socket): string
    {
        $bytes = '';
        $transport = new PlainSocketTransport($socket);
        while (($chunk = $transport->read(65536)) !== false && $chunk !== '') {
            $bytes .= $chunk;
        }
        return $bytes;
    }

    /** @return list<array<string, mixed>> Physical text frames, with no flattening of signal_batch */
    private function decodeFrames(string $bytes): array
    {
        $frames = [];
        while ($bytes !== '') {
            self::assertSame(1, ord($bytes[0]) & 15);
            $length = ord($bytes[1]);
            $offset = 2;
            if ($length === 126) {
                $length = unpack('n', substr($bytes, 2, 2))[1];
                $offset = 4;
            } elseif ($length === 127) {
                $length = unpack('J', substr($bytes, 2, 8))[1];
                $offset = 10;
            }
            self::assertGreaterThanOrEqual($offset + $length, strlen($bytes));
            $json = substr($bytes, $offset, $length);
            self::assertStringNotContainsString('hilos_delivery_complete', $json);
            $frames[] = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $bytes = substr($bytes, $offset + $length);
        }
        return $frames;
    }
}

final class DeliveryFlowClient extends WebSocketClient
{
    public const string PROOF_ACTION = 'proof_action';

    public int $now = 0;
    public ?string $refusalFault = null;
    public ?EventLoop $refusalLoop = null;
    public int $refusedFrameAdmissions = 0;
    public bool $refuseRecoveryAdmission = false;
    public bool $holdBrowserWrite = false;

    /** @var ?Closure(): void A compatible update that arrives before the retry */
    public ?Closure $onRefusedRecoveryAdmission = null;

    public function __construct(Socket $socket, ?SocketTransportInterface $transport = null)
    {
        parent::__construct($socket, $transport);
        $this->handshakeCompleted = true;
        $this->acceptKey = 'flow-' . spl_object_id($this);
    }

    public function acceptJson(string $json): void
    {
        $this->onFrame($json);
    }

    /** @return string Buffered text when the browser writer is ready */
    protected function bytesToWrite(): string
    {
        return $this->holdBrowserWrite ? '' : parent::bytesToWrite();
    }

    /**
     * @param DeliveryFrame $frame Exact addressed frame that may encounter a scripted refusal
     * @return BrowserDeliveryAdmission Socket admission after the scripted preparation boundary
     */
    public function admitDeliveryFrame(DeliveryFrame $frame): BrowserDeliveryAdmission
    {
        if ($frame->nodeRecovery !== null) {
            $this->checkRecoveryAdmission();
        }
        if ($this->refusedFrameAdmissions > 0) {
            --$this->refusedFrameAdmissions;
            throw new InvalidFormatException('Delivery preparation was temporarily refused before enqueue');
        }
        if ($this->refusalFault === 'before enqueue') {
            $this->refusalFault = null;
            throw new InvalidFormatException('Delivery preparation was refused before enqueue');
        }
        if ($this->refusalFault === 'after enqueue') {
            return $this->withRefusedSocketArm(fn (): BrowserDeliveryAdmission => parent::admitDeliveryFrame($frame));
        }

        return parent::admitDeliveryFrame($frame);
    }

    public function completeDelivery(string $page, string $deliveryId): void
    {
        if ($this->refusalFault === 'after completion') {
            $this->withRefusedSocketArm(fn () => parent::completeDelivery($page, $deliveryId));
            return;
        }
        parent::completeDelivery($page, $deliveryId);
    }

    /**
     * @param string $page Page of the recovery
     * @param string $deliveryId Latest token scoping the recovery
     * @param DeliveryFrame $frame Prepared browser control
     * @param ?PageOpeningRecovery $recovery Exact opening when it owns the control
     * @param ?RelayedPageRecovery $relay Existing authority of the local residual relay
     */
    public function sendPageRecovery(
        string $page, string $deliveryId, DeliveryFrame $frame, ?PageOpeningRecovery $recovery = null, ?RelayedPageRecovery $relay = null,
    ): void {
        $this->checkRecoveryAdmission();
        parent::sendPageRecovery($page, $deliveryId, $frame, $recovery, $relay);
    }

    /** Refuse the next recovery before the socket queue owns it. */
    private function checkRecoveryAdmission(): void
    {
        if ($this->refuseRecoveryAdmission) {
            $this->refuseRecoveryAdmission = false;
            $this->onRefusedRecoveryAdmission?->__invoke();
            $this->onRefusedRecoveryAdmission = null;
            throw new InvalidFormatException('Recovery preparation was refused before enqueue');
        }
    }

    /** @param Closure $work Socket operation whose next native arm will refuse */
    private function withRefusedSocketArm(Closure $work): mixed
    {
        $this->refusalFault = null;
        $timerProperty = new ReflectionProperty(WebSocketClient::class, 'socketWorkTimer');
        $livenessProperty = new ReflectionProperty(WebSocketClient::class, 'liveness');
        $timer = $timerProperty->getValue($this);
        $refusingTimer = $this->refusalLoop->createTimer(static function (): void {});
        $refusingTimer->close();
        $timerProperty->setValue($this, $refusingTimer);
        $livenessProperty->setValue($this, new WebSocketLiveness(WebSocketLivenessConfig::fromEnv(), $this->now));
        try {
            return $work();
        } finally {
            $timerProperty->setValue($this, $timer);
            $livenessProperty->setValue($this, null);
        }
    }

    protected function deliveryNowMs(): int
    {
        return $this->now;
    }

    /** @param string $actionName Test action accepted for transport assertions */
    protected function onActionValidated(string $actionName): void
    {
        if ($actionName !== self::PROOF_ACTION && !isset(Hilos::appClass()::getPageActionRoutes()[$actionName])
            && !isset(Hilos::appClass()::getAgentActionRoutes()[$actionName])) {
            parent::onActionValidated($actionName);
        }
    }

    protected function onHandshake(array $headers, string $acceptKey, array $cookies, ?string $clientIp, RequestQueryParams $queryParams): void
    {
    }

    protected function onClose(): void
    {
    }
}

final class DeliveryFlowServer extends WebSocketServer
{
    /** @var ?Closure(string): void Observation of the real socket lookup */
    public ?Closure $onClientLookup = null;

    public function __construct()
    {
        parent::__construct('127.0.0.1', 0);
    }

    public function attach(WebSocketClient $client): void
    {
        $this->addClient($client);
    }

    /** @param string $acceptKey Socket address being looked up */
    public function clientTarget(string $acceptKey): ?BrowserDeliveryTarget
    {
        $this->onClientLookup?->__invoke($acceptKey);
        return parent::clientTarget($acceptKey);
    }

    protected function onStart(): void
    {
    }

    protected function onCreateClient($socket): WebSocketClientInterface
    {
        return new DeliveryFlowClient($socket);
    }
}

final class DeliveryFlowWorkerServer extends WorkerServer
{
    /** @var list<DaemonAgentMessageDTO> Requests decoded by the actual typed IPC parser */
    public array $requests = [];
    public bool $refuse = false;
    public bool $refuseStart = false;
    public bool $useWorkerAdmission = false;
    public bool $awaiting = false;
    public int $startRequests = 0;

    /** @param ?AgentManagerDaemon $agents Roster for fixture cases with a real stop link */
    public function __construct(?AgentManagerDaemon $agents = null)
    {
        if ($agents !== null) {
            new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($this, $agents);
        }
    }

    /**
     * @param string $agentType Fixture input
     * @param ?string $agentIndex Fixture input
     * @param ?AgentStartSink $immediateStartSink Synchronous notification port for this call
     */
    public function ensureAgentUp(string $agentType, ?string $agentIndex, ?AgentStartSink $immediateStartSink = null): void
    {
        ++$this->startRequests;
        if ($this->refuseStart) {
            throw new NoSuitableWorkerException('regular', false);
        }
    }

    public function isAgentAwaitingWorker(string $agentId): bool
    {
        return $this->awaiting;
    }

    /**
     * @param string $agentType Fixture input
     * @param ?string $agentIndex Fixture input
     * @param DaemonAgentMessageDTO $messageDto Fixture input
     * @param ?AgentStartSink $immediateStartSink Synchronous notification port for this call
     */
    public function sendSignalToAgent(
        string $agentType,
        ?string $agentIndex,
        DaemonAgentMessageDTO $messageDto,
        ?AgentStartSink $immediateStartSink = null,
    ): void
    {
        if ($this->useWorkerAdmission) {
            parent::sendSignalToAgent($agentType, $agentIndex, $messageDto, $immediateStartSink);
            return;
        }
        if ($this->refuse) {
            throw new NoSuitableWorkerException('regular', false);
        }
        $this->requests[] = WorkerDTO::factoryWorkerDTO($messageDto->toJson());
    }

    protected function onStart(): void
    {
    }
}

final class DeliveryFlowMaster extends DaemonManager
{
    /** @var ?Closure(): void Observes the relay attempt before its ordinary refusal completion */
    public ?Closure $onUnreachableSubscription = null;

    public function __construct()
    {
        parent::__construct();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this, new EventLoop());
    }

    public function drain(): void
    {
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        $runnable = new ReflectionMethod(DaemonManager::class, 'hasRunnableSignalDispatch');
        do {
            $dispatch->invoke($this);
        } while ($runnable->invoke($this));
    }

    protected function answerUnreachableSubscription(SignalDTO $signal): void
    {
        $this->onUnreachableSubscription?->__invoke();
        parent::answerUnreachableSubscription($signal);
    }

    public function route(SignalDTO $signal, AgentAddressedDestination $destination, WorkerServer $worker, ?AgentSignalMesh $mesh = null): void
    {
        $this->deliverToAgentDestination(SignalDispatcherFixture::direct($signal), $worker, $mesh ?? new DeliveryFlowMesh(), $destination, $signal);
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new DeliveryFlowRouter();
    }

    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new DeliveryFlowAgentManagerDaemon();
    }
}

class DeliveryFlowRouter extends SignalRouter
{
    protected const bool USE_DESTINATION_CALLBACK = true;

    /** @var ?Closure(): void A location change between the error and completion lookups */
    public ?Closure $beforeStandaloneCompletion = null;
    /** @var ?list<AgentAddressedDestination> Replacement routes for the ordinary action in this fixture */
    public ?array $actionDestinations = null;
    public int $actionRouteCalls = 0;
    public bool $deliveryPageUsesInstanceParam = false;
    public bool $useBoundNodePageRoute = false;
    public ?RemoteAgentDestination $deliveryUpdateDestination = null;

    /** @return class-string<Hilos> Application owning the fixture's declared action routes */
    protected function hilosClass(): string
    {
        return is_a(Hilos::appClass(), DeliveryFlowActionHilos::class, true) ? Hilos::appClass() : parent::hilosClass();
    }

    public function getPageSubscriptionAgentType(string $page): ?string
    {
        return match ($page) {
            'unserved' => null,
            PerInstancePublicIdentityPage::PAGE,
            PerInstanceAuthenticatedIdentityPage::PAGE => PerInstancePublicIdentityPage::SUBSCRIPTION_AGENT_TYPE,
            default => 'owner',
        };
    }

    public function pageAgentIndexRoute(string $page): ?PageAgentIndexRoute
    {
        return match ($page) {
            'delivery' => $this->deliveryPageUsesInstanceParam ? new PageAgentIndexRoute(PageAgentIndexSource::PARAM, 'id', 'owner') : null,
            DeliveryFlowNodePage::PAGE => new PageAgentIndexRoute(PageAgentIndexSource::NODE_PARAM, 'nodeId', 'owner'),
            'identity' => new PageAgentIndexRoute(PageAgentIndexSource::SESSION_USER, null, 'owner'),
            PerInstanceAuthenticatedIdentityPage::PAGE => new PageAgentIndexRoute(
                PageAgentIndexSource::SESSION_USER, null, PerInstanceFallbackAgent::AGENT_TYPE,
            ),
            PerInstancePublicIdentityPage::PAGE => new PageAgentIndexRoute(
                PageAgentIndexSource::SESSION_USER_OR_GUEST, null, PerInstanceFallbackAgent::AGENT_TYPE,
            ),
            default => null,
        };
    }

    public function getDestinations(SignalDTO $signal): array
    {
        if ($this->deliveryUpdateDestination !== null && $signal->data instanceof WebSocketPageUpdateSubscriptionSignalDTO
            && in_array($signal->data->page, [DeliveryFlowPage::PAGE, DeliveryFlowNodePage::PAGE], true)) {
            return [$this->deliveryUpdateDestination];
        }
        if ($signal->signalName->getName() === SignalConstants::DELIVERY_COMPLETE && $this->beforeStandaloneCompletion !== null) {
            $before = $this->beforeStandaloneCompletion;
            $this->beforeStandaloneCompletion = null;
            $before();
        }
        if (in_array($signal->signalName->getName(), [PerInstancePublicIdentityPage::PAGE, PerInstanceAuthenticatedIdentityPage::PAGE], true)
            || ($this->useBoundNodePageRoute && $signal->signalName->getName() === DeliveryFlowNodePage::PAGE)
            || (Hilos::appClass() === DeliveryFlowActionHilos::class && $signal->signalName->getName() === DeliveryFlowPage::PAGE)) {
            return parent::getDestinations($signal);
        }
        if ($signal->signalType->getType() === SignalTypeConstants::ACTION && $signal->signalName->getName() === DeliveryFlowClient::PROOF_ACTION) {
            if ($this->actionDestinations !== null) {
                ++$this->actionRouteCalls;
                return $this->actionDestinations;
            }
            $subscription = $this->pageSubscription($signal->data->acceptKey);
            return $subscription?->page === 'delivery' ? [$this->pageServingAgent($subscription)] : [];
        }
        if (in_array($signal->signalType->getType(), ['page_subscribe', 'page_update_subscription'], true)) {
            if ($signal->signalName->getName() === 'unreachable') {
                return [new RemoteAgentDestination('remote', 'owner')];
            }
            if (Hilos::appClass() === DeliveryPolicyWindowHilos::class && $signal->signalName->getName() === DeliveryFlowPage::PAGE) {
                return [$this->placeAgentDestination(new AgentDestination(DeliveryFlowAgent::AGENT_TYPE))];
            }
            return $signal->signalName->getName() === 'unserved' ? [] : [new AgentDestination('owner')];
        }
        return parent::getDestinations($signal);
    }
}

final class DeliveryFlowContributingRouter extends DeliveryFlowRouter
{
    protected const bool USE_DESTINATION_CALLBACK = false;

    protected function additionalDestinations(SignalDTO $signal): array
    {
        if ($signal->signalType->getType() !== SignalTypeConstants::ACTION || $this->actionDestinations === null) {
            return [];
        }
        ++$this->actionRouteCalls;
        return $this->actionDestinations;
    }
}

final class DeliveryFlowAgentManagerDaemon extends AgentManagerDaemon
{
    public bool $started = true;
    public bool $usesRoster = false;
    public bool $usesStartReports = false;
    public ?AgentDaemonInterface $restartDaemon = null;

    /** @var array<string, true> Agents individually held on the fixture worker */
    public array $stopped = [];

    public function isAgentStarted(string $agentId): bool
    {
        if ($this->usesStartReports) {
            return parent::isAgentStarted($agentId);
        }

        return $this->usesRoster ? $this->hasAgent($agentId) : $this->started && !isset($this->stopped[$agentId]);
    }

    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        return $this->restartDaemon ?? throw new AgentDaemonCreationFailedException('The transport test creates no worker processes');
    }
}

abstract class DeliveryFlowLeaderHilos extends Hilos
{
    public const array AGENTS = [
        'owner' => [AgentRegistryKey::SCOPE => AgentScope::CLUSTER, AgentRegistryKey::PLACEMENT => AgentPlacement::LEADER],
    ];
}

/** Binds the restored window table to the fixture page, so the tab's own table_viewport is served too. */
abstract class DeliveryRestoredWindowHilos extends Hilos
{
    public const array PAGE_TABLES = [DeliveryFlowPage::PAGE => ['hilosLogKeys' => []]];
}

abstract class DeliveryPolicyWindowHilos extends DeliveryRestoredWindowHilos
{
    public const array AGENTS = DeliveryFlowPlacementHilos::AGENTS;
}

abstract class DeliveryFlowHandoffHilos extends Hilos
{
    public const array PAGES = [PerInstancePublicIdentityPage::PAGE => DeliveryFlowHandoffPage::class];
}

abstract class DeliveryFlowAuthenticatedHandoffHilos extends Hilos
{
    public const array PAGES = [PerInstanceAuthenticatedIdentityPage::PAGE => PerInstanceAuthenticatedIdentityPage::class];
}

abstract class DeliveryFlowRelayHilos extends DeliveryFlowHandoffHilos
{
    public const array AGENTS = [
        PerInstancePublicIdentityPage::SUBSCRIPTION_AGENT_TYPE => [AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY],
    ];
}

abstract class DeliveryFlowProductHilos extends DeliveryFlowRelayHilos
{
    public const array PAGES = [PerInstancePublicIdentityPage::PAGE => DeliveryFlowProductPage::class];
}

abstract class DeliveryFlowGuestRelayHilos extends Hilos
{
    public const array PAGES = [PerInstancePublicIdentityPage::PAGE => PerInstancePublicIdentityPage::class];
    public const array AGENTS = [
        DeliveryFlowGuestAgent::AGENT_TYPE => [AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY],
    ];
}

final class DeliveryFlowSessionRuntime extends RtContext
{
    public const string connections = 'deliveryFlowSessionConnections';

    /** @param string $connectionCollection Connection source the fixture mounts */
    public function __construct(private readonly string $connectionCollection = self::connections)
    {
        parent::__construct();
    }

    public function configure(): void
    {
        $this->_stateCollections[$this->connectionCollection] = SessionViewStates::init();
        $this->setRepresent($this->connectionCollection, SessionViewConnections::class);
    }
}

final class DeliveryFlowGuestAgent extends AbstractAgent
{
    public const string AGENT_TYPE = PerInstanceFallbackAgent::AGENT_TYPE;

    /** @var list<?int> Sessions observed inside a guest subscribe hook */
    public array $subscribedSessions = [];

    public ?Closure $onRelease = null;
    public ?Closure $onSubscribe = null;

    public function onSignalPageSubscribe(WebSocketPageSubscribeSignalDTO $data, string $source, string $name): void
    {
        $this->onSubscribe?->__invoke();
        $row = Hilos::$rt?->connectionsSource()?->get($data->acceptKey);
        $this->subscribedSessions[] = $row instanceof StateHilosSessionConnection ? $row->sessionId : null;
    }

    public function onSignalPageUnsubscribe(WebSocketPageUnsubscribeSignalDTO $data, string $source, string $name): void
    {
        $this->onRelease?->__invoke();
    }

    public function onStop(): void
    {
    }
}

class DeliveryFlowHandoffPage extends AbstractPage
{
    public const array READS_RT = [RosterRtContext::connections];
}

final class DeliveryFlowProductPage extends DeliveryFlowHandoffPage
{
    public const array READS_DB = ['products'];
}

final class DeliveryFlowMesh implements AgentSignalMesh
{
    public function sendSignalToNode(
        string $targetNodeId,
        string $agentType,
        ?string $agentIndex,
        SignalDTO $signal,
        bool $placementRecoveryRelay = false,
        ?Closure $onOutcome = null,
    ): bool
    {
        $restored = PeerDTO::fromWire(new PeerSignalDTO('socket', $targetNodeId, $agentType, $agentIndex, $signal)->toJson());
        TestCase::assertInstanceOf(PeerSignalDTO::class, $restored);
        TestCase::assertSame($signal->data->deliveryId, $restored->signal->data->deliveryId);
        return true;
    }
}

abstract class DeliveryFlowActionHilos extends Hilos
{
    public const array PAGES = [DeliveryFlowPage::PAGE => DeliveryFlowPage::class];
    public const array AGENTS = [
        DeliveryFlowPage::SUBSCRIPTION_AGENT_TYPE => [
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
            AgentRegistryKey::WORKER => DeliveryFlowAgent::class,
        ],
    ];
}

abstract class DeliveryFlowLeaderActionHilos extends DeliveryFlowActionHilos
{
    public const array AGENTS = DeliveryFlowLeaderHilos::AGENTS;
}

abstract class DeliveryFlowPlacementHilos extends Hilos
{
    public const array AGENTS = [
        DeliveryFlowAgent::AGENT_TYPE => [AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY],
    ];
}

final class DeliveryFlowAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'owner';
    public const string CHANGE = 'change_agent_delivery';
    public const array AGENT_ACTIONS = [self::CHANGE => UnknownActionPayloadDTO::class];

    public int $pageReleases = 0;

    public function onSignalPageUnsubscribe(WebSocketPageUnsubscribeSignalDTO $data, string $source, string $name): void
    {
        ++$this->pageReleases;
    }

    public function onStop(): void
    {
    }
}

final class DeliveryFlowWorker extends WorkerManager
{
    public function __construct(private readonly PageSignalRouter $pages, private readonly ?SignalRouter $router = null)
    {
        parent::__construct(1);
    }

    public function pass(): void
    {
        $this->releaseParkedFrames(microtime(true));
    }

    protected function createSignalRouter(): SignalRouter
    {
        return $this->router ?? new SignalRouter();
    }

    protected function createAgentManager(): AgentManager
    {
        $manager = new DeliveryFlowAgentManager();
        $manager->addAgent('owner', new DeliveryFlowAgent());
        return $manager;
    }

    protected function createPageSignalRouter(AgentInterface $agent): PageSignalRouter
    {
        return $this->pages;
    }
}

final class DeliveryFlowAgentManager extends AgentManager
{
    protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
    {
        return new DeliveryFlowAgent();
    }
}

class DeliveryFlowPage extends AbstractPage
{
    public const string PAGE = 'delivery';
    public const PageAccessLevel ACCESS_LEVEL = PageAccessLevel::PUBLIC;
    public const string SUBSCRIPTION_AGENT_TYPE = 'owner';
    public const string CHANGE = 'change_delivery';
    public const array ACTIONS = [self::CHANGE => DeliveryFlowActionPayload::class];
    public const string GROUP = 'delivery-group';
    /** @var list<string> Tabs whose page action reached its handler */
    public array $actionCalls = [];
    public ?Throwable $failure = null;
    public ?Closure $beforeResponse = null;
    /** @var ?Closure(string): void Runs once the page_response is queued, before after_response */
    public ?Closure $afterResponse = null;
    public ?Closure $projection = null;
    public ?PageResource $resource = null;
    public ?PagePayload $payload = null;
    /** @var ?Closure(): void Bookkeeping staged onto the exiting page_response */
    public ?Closure $onQueued = null;
    /** @var array<string, true> Connections the after-hook recorded as viewers, by accept key */
    public array $audience = [];

    /**
     * @param string $acceptKey Browser attached to the page
     * @param string $action Declared action
     * @param ActionPayloadDTO $dto Project action payload
     * @return ?ActionReplyDTO Normal success with no extra fields
     */
    public function onAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        if ($action !== self::CHANGE) {
            return parent::onAction($acceptKey, $action, $dto);
        }
        $this->actionCalls[] = $acceptKey;

        return null;
    }

    protected function prepareResourceAnswer(string $acceptKey, PageRouteParams $params): ?PageResourceAnswer
    {
        if ($this->resource !== null && $this->onQueued !== null) {
            return new PageResourceAnswer($this->resource, new PagePayload(), $this->onQueued);
        }

        return null;
    }

    protected function resolvePageResource(string $acceptKey, PageRouteParams $params): ?PageResource
    {
        return $this->resource;
    }

    protected function buildPagePayload(string $acceptKey, PageRouteParams $params): ?PagePayload
    {
        $this->projection?->__invoke($acceptKey);

        return $this->payload;
    }

    public function onUpdateSubscription(string $acceptKey, PageRouteParams $params): void
    {
        $this->onSubscribe($acceptKey, $params);
    }

    protected function onSubscribeBeforeResponse(string $acceptKey, PageRouteParams $params): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        if ($this->beforeResponse !== null) {
            ($this->beforeResponse)($acceptKey);
            return;
        }
        $this->sendToUser('own_state', $acceptKey, new SignalData());
    }

    protected function onSubscribeAfterResponse(string $acceptKey, PageRouteParams $params): void
    {
        $this->afterResponse?->__invoke($acceptKey);
        GroupMembership::join($acceptKey, self::GROUP, $this->getAgentSignalSource());
        $this->recordAudience($acceptKey, fn () => $this->audience[$acceptKey] = true);
        $this->sendToUser('after_response', $acceptKey, new SignalData());
    }
}

final class DeliveryFlowIdentityPage extends DeliveryFlowPage
{
    public const string PAGE = 'identity';
}

final class DeliveryFlowNodePage extends DeliveryFlowPage
{
    public const string PAGE = 'node';
}

final class DeliveryFlowActionPayload extends UnknownActionPayloadDTO
{
    public const array SECRET_FIELDS = [];
}

/** @extends AbstractPageFactory<DeliveryFlowAgent> */
final class DeliveryFlowFactory extends AbstractPageFactory
{
    public function page(): DeliveryFlowPage
    {
        return $this->getPage('delivery');
    }

    /**
     * @param string $action Action declared by the fixture topology
     * @param array<string, mixed> $data Parsed browser payload
     * @return ActionPayloadDTO Action payload delivered to the fixture handler
     */
    public function createActionPayloadDTO(string $action, array $data): ActionPayloadDTO
    {
        return $action === DeliveryFlowPage::CHANGE ? new DeliveryFlowActionPayload($action, $data) : parent::createActionPayloadDTO($action, $data);
    }

    /**
     * @param string $pageName Page named by the worker request
     * @return bool Whether the delivery fixture serves it
     */
    public function hasPage(string $pageName): bool
    {
        return in_array($pageName, [DeliveryFlowPage::PAGE, DeliveryFlowIdentityPage::PAGE, DeliveryFlowNodePage::PAGE], true);
    }

    /**
     * @param string $pageName Page served by this worker
     * @return AbstractPage Fixture with the requested page key
     */
    protected function createPage(string $pageName): AbstractPage
    {
        return match ($pageName) {
            DeliveryFlowIdentityPage::PAGE => new DeliveryFlowIdentityPage($this->agent),
            DeliveryFlowNodePage::PAGE => new DeliveryFlowNodePage($this->agent),
            default => new DeliveryFlowPage($this->agent),
        };
    }
}

final class DeliveryFlowBrowser extends BrowserContext
{
    public ConnectionIdentity $identity;
    /** @var array<string, ConnectionIdentity> Selected test tabs with a different connection identity */
    public array $identities = [];
    public bool $sendWholeOnFact = false;
    public bool $accessDependsOnIdentity = false;
    public bool $reportsMoveOnRecovery = false;
    /** @var ?Closure(string): void */
    public ?Closure $duringAccess = null;

    protected function observesOwnPageChange(string $page, string $acceptKey, SourceChange $change): bool
    {
        return $this->sendWholeOnFact && $page === DeliveryFlowPage::PAGE && $change->sourceKey === 'fixture';
    }

    protected function reportsMoveOnPageRecovery(string $page): bool
    {
        return $this->reportsMoveOnRecovery;
    }

    public function __construct()
    {
        parent::__construct();
        $this->identity = ConnectionIdentity::resolved(null);
    }

    public function pageAccessDependsOnIdentity(string $page): bool
    {
        return $this->accessDependsOnIdentity || parent::pageAccessDependsOnIdentity($page);
    }

    public function assertSubscriptionAccess(string $page, string $acceptKey, PageRouteParams $params): void
    {
        $callback = $this->duringAccess;
        $this->duringAccess = null;
        $callback?->__invoke($acceptKey);
    }

    public function sendSnapshotFacetCounts(string $page, string $acceptKey, PagePayload $snapshot): void
    {
        Hilos::$sr->queueSignal(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName('table_facet_counts'), new WebSocketSignalData(new SignalData(), targetAcceptKey: $acceptKey));
    }

    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return $this->identities[$acceptKey] ?? $this->identity;
    }
}

/** Real browser snapshot and facet emitters, with only page declarations and identity supplied. */
final class DeliveryRestoredWindowBrowser extends BrowserContext
{
    public ConnectionIdentity $identity;
    public bool $brokenGuard = false;

    /** Starts with an identified anonymous connection. */
    public function __construct(private readonly bool $secondWindow = false)
    {
        parent::__construct();
        $this->identity = ConnectionIdentity::resolved(null);
    }

    /**
     * Public fixture pages have no access guards.
     *
     * @param string $page Fixture page
     * @param string $acceptKey Real socket identity
     * @param PageRouteParams $params Fixture route parameters
     */
    public function assertSubscriptionAccess(string $page, string $acceptKey, PageRouteParams $params): void
    {
    }

    /**
     * @param string $acceptKey Connection being resolved
     * @return ConnectionIdentity Test-controlled identity verdict
     */
    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return $this->identity;
    }

    /**
     * @param string $page Fixture page
     * @return ?BrowserPageConfig Public page configuration
     */
    protected function resolveBrowserPageConfig(string $page): ?BrowserPageConfig
    {
        $config = [BrowserConfigKey::SIGNAL => 'own_state'];
        if ($this->brokenGuard) {
            $config[BrowserConfigKey::GUARDS] = [[BrowserGuardKey::TYPE => 'broken']];
        }

        return BrowserPageConfig::fromArray($config);
    }

    /**
     * @param string $page Fixture page
     * @return BrowserPageBindings Table whose retained window the page restores
     */
    protected function resolveBrowserPageBindings(string $page): BrowserPageBindings
    {
        return BrowserPageBindings::fromArray($this->secondWindow ? ['hilosLogKeys' => [], 'secondWindow' => []] : ['hilosLogKeys' => []]);
    }
}

/** Mounts a memory-backed table so transport integration needs no database lifecycle. */
final class DeliveryRestoredWindowTables extends TableContext
{
    public function __construct(
        private readonly DeliveryRestoredWindowTable $table,
        private readonly ?DeliveryRestoredWindowTable $second = null,
    ) {
    }

    /** Mounts the fixture under its browser keys. */
    public function configure(): void
    {
        $this->register('hilosLogKeys', $this->table);
        if ($this->second !== null) {
            $this->register('secondWindow', $this->second);
        }
    }
}

/** Uses production window filtering and facet tallying over fixed, non-database rows. */
final class DeliveryRestoredWindowTable extends TableDefinition implements SelfSnapshotTable
{
    private const array ROWS = [
        ['id' => 'a', 'class' => 'daemon', 'label' => 'match'],
        ['id' => 'b', 'class' => 'agent', 'label' => 'match'],
        ['id' => 'c', 'class' => 'worker', 'label' => 'match'],
        ['id' => 'd', 'class' => 'agent', 'label' => 'match'],
        ['id' => 'e', 'class' => 'worker', 'label' => 'other'],
    ];

    public ?TableQueryDTO $firstQuery = null;

    /** @var ?Closure(): list<array{id: string, class: string, label: string}> Replacement during the table query */
    public ?Closure $duringQuery = null;

    /** @var ?Closure(): list<TableProgressDTO> Callback while the whole reads table progress */
    public ?Closure $duringProgress = null;

    /** @var array<string, list<int|float|string|bool>> Facets declared when the first snapshot query begins */
    public array $facetsAtFirstQuery = [];

    /** @param string $acceptKey Connection whose declarations are observed during the query */
    public function __construct(private readonly string $acceptKey)
    {
        parent::__construct();
    }

    /**
     * @param SourceChange $change Unused source event
     * @return ?TableRowMutationDTO No source fanout in this fixture
     */
    public function buildMutationForSourceEvent(SourceChange $change): ?TableRowMutationDTO
    {
        return null;
    }

    /**
     * @param AbstractTableRow $row Snapshot row
     * @return array<string, mixed> Browser row before wire serialization
     */
    public function browserRow(AbstractTableRow $row): array
    {
        return [BrowserPageSignalData::rowKey => $row->requireRowKey(), BrowserPageSignalData::sources => ['logs' => $row->toArray()]];
    }

    /**
     * @param TableQueryDTO $query Restored search and filters
     * @param array<string, list<int|float|string|bool>> $wanted Declared options
     * @return ?array<string, mixed> Counts from the same query path that builds windows
     */
    public function facetCounts(TableQueryDTO $query, array $wanted): ?array
    {
        return TableFacetTally::forFilters($query, $wanted,
            fn(TableQueryDTO $set): TableFacetCountDTO => new TableFacetCountDTO($this->getPage($set)->totalCount, true));
    }

    /** @return array<string, string> Text searched by the fixture */
    protected function searchableFields(): array
    {
        return ['label' => 'label'];
    }

    /**
     * @return list<TableProgressDTO> Progress to include in a whole response
     */
    public function progressSnapshot(): array
    {
        return $this->duringProgress?->__invoke() ?? [];
    }

    /**
     * @param TableQueryDTO $query Window or facet set query
     * @return TableSnapshotDTO Production-filtered snapshot
     */
    protected function query(TableQueryDTO $query): TableSnapshotDTO
    {
        if ($this->firstQuery === null) {
            $this->firstQuery = $query;
            $this->facetsAtFirstQuery = Hilos::$sr->getTableFacets($this->acceptKey, 'hilosLogKeys');
        }
        $rows = array_values(array_filter($this->duringQuery?->__invoke() ?? self::ROWS,
            static fn(array $row): bool => !isset($query->filter['class']) || $query->filter['class'] === $row['class']));

        return $this->filterInMemory($rows, $query);
    }
}
