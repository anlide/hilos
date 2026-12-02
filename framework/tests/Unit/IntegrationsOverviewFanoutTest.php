<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Generator;
use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Connections\ClusterAcceptKey;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\StandaloneLeadership;
use Hilos\Cluster\Peer\DTO\PeerConnectionsSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Cluster\WorkerPlacement;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentCreationFailedException;
use Hilos\Core\Agent\Hilos\DaemonCollectorAgent;
use Hilos\Core\Agent\Hilos\AbstractHilosIndexAgent;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\LiveConnectionRoster;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Table\Context\TableContext;
use Hilos\DaemonSection\DTO\DaemonPictureWatchSignalData;
use Hilos\DaemonSection\DTO\IntegrationsEnvPortionSignalData;
use Hilos\DaemonSection\DTO\IntegrationsPeerConnectionsSnapshotSignalData;
use Hilos\DaemonSection\IntegrationsEnvNodePresence;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Pages\HilosPageCatalog;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Integrations\ServiceKey\ClusterServiceKeyPresence;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsPage;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsSecretsPage;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsOverviewData;
use Hilos\Runtime\DTO\RtStalenessSignalData;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\State\Collection\HilosConnections as StateHilosConnections;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Runtime\State\Item\HilosConnection as StateHilosConnection;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\View\Actions\Collection\HilosConnectionsActions;
use Hilos\Runtime\View\Actions\Item\HilosConnectionActions;
use Hilos\Runtime\View\Collection\HilosConnections;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\HilosConnection;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Socket\WebSocket\DTO\DeliveryCompleteSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\AgentStopDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\DaemonWorkerSignalDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStoppedDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tables\Integrations\HilosIntegrationsServiceKeysTable;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerNetwork;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Socket;

/** An oauthProviders fact re-sends the integrations overview whole; a foreign collection does not. */
final class IntegrationsOverviewFanoutTest extends TestCase
{
    private const int INTEREST_REPORT = 2;
    private const int MAX_RT_PASSES = 1000;

    private ?HilosDbContext $previousDb;
    private ?EnvAccessor $previousEnv;
    private ?SignalRouter $previousRouter;
    private ?BrowserContext $previousBrowser;
    private string $previousHilosClass;
    private ?ClusterContext $previousCluster;
    private ?RtContext $previousRt;
    private IntegrationsOverviewFanoutBrowser $browser;
    private IntegrationsOverviewFanoutWorker $worker;
    private ?PeerServer $snapshotServer = null;
    private ?PeerLink $snapshotLink = null;
    private ?WorkerClient $snapshotWorker = null;
    private ?Socket $snapshotReceiver = null;
    private IntegrationsOverviewFanoutRoster $snapshotRoster;
    private IntegrationsOverviewFanoutMaster $snapshotMaster;
    private SignalRouter $masterRouter;
    private WorkerServer $snapshotWorkers;
    private ?EventLoop $masterLoop = null;
    private ?DaemonAgentMessageDTO $heldRelease = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        $this->previousEnv = Hilos::$env;
        $this->previousRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        $this->previousHilosClass = Hilos::appClass();
        $this->previousCluster = Hilos::$cluster;
        $this->previousRt = Hilos::$rt;
        Hilos::$cluster = null;
        Hilos::$db = null;
        Hilos::$env = new IntegrationsOverviewFanoutEnv();
        $this->browser = new IntegrationsOverviewFanoutBrowser();
        IntegrationsOverviewFanoutHilos::initBrowser($this->browser);
        $this->worker = new IntegrationsOverviewFanoutWorker(1);
        $this->browser->bindPageResender($this->worker);
        $this->subscribe();
    }

    protected function tearDown(): void
    {
        if ($this->masterLoop !== null) {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->snapshotMaster);
            $this->masterLoop->close();
        }
        $this->snapshotWorker?->close();
        $this->snapshotLink?->close();
        if ($this->snapshotReceiver !== null) {
            socket_close($this->snapshotReceiver);
        }
        Database::transactionRollback();
        ExecutionContext::clearCurrentAgentIdIf(HilosAgentType::HILOS_INDEX);
        foreach (['overview', 'local-overview', 'refused', 'released', 'closed', $this->remoteKey('a'), $this->remoteKey('b')] as $acceptKey) {
            SourceInterestRegistry::releaseConsumer(SourceConsumer::page($acceptKey));
        }
        Hilos::$db = $this->previousDb;
        Hilos::$env = $this->previousEnv;
        Hilos::$sr = $this->previousRouter;
        Hilos::$cluster = $this->previousCluster;
        if (Hilos::$rt !== $this->previousRt) {
            RtStaleness::reset();
            RtOrdinaryAdmission::reset();
            RtTruthSourceRegistry::unregisterDaemon(HilosClusterNode::RT_COLLECTION);
        }
        Hilos::$rt = $this->previousRt;
        ClusterServiceKeyPresence::forget();
        $this->previousHilosClass::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }
        parent::tearDown();
    }

    public function testAnOAuthProviderFactResendsTheWholeOverview(): void
    {
        $this->browser->record(SourceChange::dbUpdated(HilosDbContext::oauthProviders, 'google', []));
        $this->flush();
        $this->assertOverview();
        $this->flush();
        self::assertSame([], $this->frames());
    }

    public function testAForeignCollectionDoesNotResendTheOverview(): void
    {
        $this->browser->record(SourceChange::dbUpdated(HilosDbContext::locales, '1', []));
        $this->flush();
        self::assertSame([], $this->frames());
    }

    #[DataProvider('indexAtReconnect')]
    public function testAConfirmedSocketRestartsTheLeaseAfterItsLinkReturns(bool $stopped): void
    {
        $master = $this->clusteredMaster($parts);
        $key = $this->remoteKey('a');
        $collection = IntegrationsOverviewFanoutRt::CONNECTIONS;
        $row = IntegrationsOverviewFanoutConnectionState::create($key, 1)->toArray();
        // The receiving master relays the connections holder's row independently of the socket node.
        $master->send(new RtSyncCreatedSignalData($collection, $key, $row));
        $this->deliverRt($parts);
        $this->publishRemoteNode(true, microtime(true));
        $this->subscribeThroughWorker($key);
        $this->assertCoverage(0, 0, 'pending', whole: true, subscribed: true);
        $now = microtime(true);
        $this->worker->index->tickAt($now + 1.0);
        $this->assertWatch(1);
        $this->deliverCoverage([]);
        $this->assertCoverage(3, 0, 'complete');

        $this->publishRemoteNode(false, $now + 2.0);
        $this->worker->index->tickAt($now + 11.0);
        $this->assertWatch(0);
        self::assertFalse(ClusterServiceKeyPresence::picture()->hasFullSnapshot);

        $this->publishRemoteNode(true, $now + 12.0);
        $this->worker->index->tickAt($now + 13.0);
        self::assertSame([], $this->frames());

        $master->sendSnapshot($collection, RtSnapshotScope::rows([$this->remoteKey('b')]), announcement: self::INTEREST_REPORT);
        $this->deliverRt($parts);
        self::assertTrue(isset(Hilos::$rt->connectionsRegistry()[$key]));
        self::assertNull(RtStaleness::staleSince($collection, $key));
        $this->worker->index->tickAt($now + 14.0);
        self::assertSame([], $this->frames());

        $mirror = Hilos::$sr->pageSubscription($key);
        if ($stopped) {
            $this->stopIndex();
            self::assertSame([], $this->frames());
        }
        $this->worker->handleDaemonMessage($this->receiveSocketSnapshot([$key]));
        self::assertSame([], $this->frames());
        if ($stopped) {
            $this->startIndex($key);
        }
        self::assertSame($mirror, Hilos::$sr->pageSubscription($key));
        $this->worker->index->tickAt($now + 15.0);
        $this->assertWatch(1);
        self::assertFalse(ClusterServiceKeyPresence::picture()->hasFullSnapshot);
        $this->deliverCoverage([EnvConstants::WATCHDOG_ALERT_SMTP_PASSWORD->name]);
        $this->assertCoverage(2, 0, 'complete');
        $this->closeThroughWorker($key);
        $this->assertWatch(0);
        self::assertFalse(ClusterServiceKeyPresence::picture()->hasFullSnapshot);
    }

    #[DataProvider('indexAtReconnect')]
    public function testAConfirmedMissingSocketLosesItsLeaseEvenWhenTheNodeReturnsWithinGrace(bool $stopped): void
    {
        $master = $this->clusteredMaster($parts);
        $key = $this->remoteKey('a');
        $collection = IntegrationsOverviewFanoutRt::CONNECTIONS;
        $master->send(new RtSyncCreatedSignalData($collection, $key, IntegrationsOverviewFanoutConnectionState::create($key, 1)->toArray()));
        $this->deliverRt($parts);
        $this->publishRemoteNode(true, microtime(true));
        $this->subscribeThroughWorker($key);
        $this->assertCoverage(0, 0, 'pending', whole: true, subscribed: true);
        $now = microtime(true);
        $this->worker->index->tickAt($now + 1.0);
        $this->assertWatch(1);
        $this->deliverCoverage([]);
        $this->assertCoverage(3, 0, 'complete');

        $this->publishRemoteNode(false, $now + 2.0);
        $this->publishRemoteNode(true, $now + 3.0);
        self::assertSame([], $this->frames());

        if ($stopped) {
            $this->stopIndex();
            $this->assertWatch(0);
        }
        $this->worker->handleDaemonMessage($this->receiveSocketSnapshot([]));
        if ($stopped) {
            self::assertSame([], $this->frames());
            $this->startIndex($key);
        } else {
            $this->assertWatch(0);
        }
        self::assertTrue(isset(Hilos::$rt->connectionsRegistry()[$key]));
        self::assertNull(RtStaleness::staleSince($collection, $key));
        self::assertNull($this->worker->index->integrationsViewer($key));
        self::assertFalse(ClusterServiceKeyPresence::picture()->hasFullSnapshot);
        $this->worker->resendPage(AbstractHilosIntegrationsPage::PAGE, $key, []);
        $this->assertCoverage(0, 0, 'pending', whole: true);
        $this->worker->index->tickAt($now + 4.0);
        self::assertSame([], $this->frames());
        $this->closeThroughWorker($key);
        self::assertSame([], $this->frames());
    }

    /** @return iterable<string, array{bool}> Whether the same worker retained the mirrors through a stop */
    public static function indexAtReconnect(): iterable
    {
        yield 'running Index' => [false];
        yield 'stopped Index' => [true];
    }

    public function testALateSnapshotLeavesTheReplacementMirrorAlone(): void
    {
        $this->clusteredMaster($parts);
        $key = $this->remoteKey('a');
        $this->subscribeThroughWorker($key);
        $this->assertCoverage(0, 0, 'pending', whole: true, subscribed: true);
        $this->worker->index->tickAt(1.0);
        $this->assertWatch(1);

        $snapshot = $this->receiveSocketSnapshot([]);
        $before = Hilos::$sr->pageSubscription($key);
        $this->subscribeThroughWorker($key);
        $this->assertCoverage(0, 0, 'pending', whole: true, subscribed: true);
        $after = Hilos::$sr->pageSubscription($key);
        self::assertNotSame($before, $after);
        $this->worker->handleDaemonMessage($snapshot);
        self::assertSame($after, $this->worker->index->integrationsViewer($key)?->mirror?->get());
        self::assertSame([], $this->frames());

        $this->closeThroughWorker($key);
        $this->assertWatch(0);
        $this->worker->handleDaemonMessage($this->receiveSocketSnapshot([$key]));
        $this->worker->index->tickAt(2.0);
        self::assertSame([], $this->frames());
    }

    #[DataProvider('mirrorReplacements')]
    public function testAHeldSocketSnapshotStillAppliesAfterTheSameRegistrationIsRebound(string $signal, bool $present): void
    {
        $master = $this->clusteredMaster($parts);
        $key = $this->remoteKey('a');
        $this->subscribeThroughWorker($key);
        $this->assertCoverage(0, 0, 'pending', whole: true, subscribed: true);
        $now = microtime(true);
        $this->worker->index->tickAt($now + 1.0);
        $this->assertWatch(1);
        $this->publishRemoteNode(false, $now + 2.0);
        $this->worker->index->tickAt($now + 11.0);
        $this->assertWatch(0);
        $this->publishRemoteNode(true, $now + 12.0);

        $page = AbstractHilosIntegrationsPage::PAGE;
        $before = Hilos::$sr->pageSubscription($key);
        $master->send(new RtSyncCreatedSignalData(
            IntegrationsOverviewFanoutRt::CONNECTIONS, $key, IntegrationsOverviewFanoutConnectionState::create($key, 1)->toArray(),
        ));
        $rebind = new DaemonAgentMessageDTO($this->worker->index->getId(), new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType($signal),
            new SignalName($page),
            $signal === SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION
                ? new WebSocketPageUpdateSubscriptionSignalDTO($key, $page)
                : new WebSocketPageSubscribeSignalDTO($key, $page),
        ));
        $snapshot = $this->receiveSocketSnapshot($present ? [$key] : []);
        $this->deliverBehindRt($parts, $rebind, $snapshot);
        self::assertNotSame($before, Hilos::$sr->pageSubscription($key));
        if ($signal === SignalTypeConstants::PAGE_ACCESS_REASSESS) {
            $this->assertCoverage(0, 0, 'pending', whole: true);
        }
        $this->worker->index->tickAt($now + 13.0);
        if ($present) {
            $this->assertWatch(1);
        } else {
            self::assertNull($this->worker->index->integrationsViewer($key));
            self::assertSame([], $this->frames());
        }
    }

    /** @return iterable<string, array{string, bool}> Ordinary rebinds and complete socket lists */
    public static function mirrorReplacements(): iterable
    {
        yield 'update, present' => [SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION, true];
        yield 'update, empty' => [SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION, false];
        yield 'reassess, present' => [SignalTypeConstants::PAGE_ACCESS_REASSESS, true];
        yield 'reassess, empty' => [SignalTypeConstants::PAGE_ACCESS_REASSESS, false];
    }

    public function testAStopWaitsForTheSocketSnapshotAlreadyHeldBehindRt(): void
    {
        $master = $this->clusteredMaster($parts);
        $key = $this->remoteKey('a');
        $this->subscribeThroughWorker($key);
        $this->assertCoverage(0, 0, 'pending', whole: true, subscribed: true);
        $master->send(new RtSyncCreatedSignalData(
            IntegrationsOverviewFanoutRt::CONNECTIONS, $key, IntegrationsOverviewFanoutConnectionState::create($key, 1)->toArray(),
        ));
        $this->deliverBehindRt(
            $parts,
            $this->receiveSocketSnapshot([]),
            new AgentStopDTO($this->worker->index->getId(), AgentStopDTO::KEEP_RESTART_MIRRORS),
        );
        $this->startIndex($key);
        self::assertNull($this->worker->index->integrationsViewer($key));
    }

    #[DataProvider('mirrorEndings')]
    public function testAStoppedIndexDropsItsMirrorOnCloseOrDiscard(bool $discard): void
    {
        $this->clusteredMaster($parts);
        $key = $this->remoteKey('a');
        $this->subscribeThroughWorker($key);
        $this->assertCoverage(0, 0, 'pending', whole: true, subscribed: true);
        $this->worker->index->tickAt(1.0);
        $this->assertWatch(1);
        $this->stopIndex();
        $this->assertWatch(0);
        if ($discard) {
            $this->worker->handleDaemonMessage(new AgentStopDTO($this->worker->index->getId(), AgentStopDTO::DISCARD_RESTART_MIRRORS));
        } else {
            $this->closeThroughWorker($key);
        }
        self::assertNull(Hilos::$sr->pageSubscription($key));
        self::assertSame([], SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::page($key), SourceChange::KIND_DB));

        $this->startIndex($key);
        $this->worker->index->tickAt(2.0);
        self::assertSame([], $this->frames());
    }

    #[DataProvider('indexAtReconnect')]
    public function testNavigationReleasesTheIndexBeforeALiveSocketSnapshot(bool $stopped): void
    {
        $channel = $this->clusteredMaster($parts);
        $key = $this->remoteKey('a');
        $left = $key . ':1';
        $this->subscribeThroughWorker($key, $left);
        $this->assertCoverage(0, 0, 'pending', whole: true, subscribed: true, deliveryId: $left);
        $this->worker->index->tickAt(1.0);
        $this->assertWatch(1);

        $this->openSnapshotPath(indexStarted: !$stopped);
        if ($stopped) {
            $this->snapshotWorker->sendAgentStop(HilosAgentType::HILOS_INDEX, keepPageMirrors: true);
            $stop = $this->readSnapshotWorkerFrame();
            self::assertInstanceOf(AgentStopDTO::class, $stop);
            $this->worker->handleDaemonMessage($stop);
            $this->assertWatch(0);
        }
        self::assertSame($left, Hilos::$sr->pageSubscription($key)?->socketDeliveryId);

        $this->receivePageRelease($key, $left);
        $release = $this->readSnapshotWorkerFrame();
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $release);
        $snapshot = $this->receiveSocketSnapshot([$key]);
        $channel->send(new RtSyncCreatedSignalData(
            IntegrationsOverviewFanoutRt::CONNECTIONS, $key, IntegrationsOverviewFanoutConnectionState::create($key, 1)->toArray(),
        ));
        $this->deliverBehindRt($parts, $release, $snapshot);
        self::assertNull(Hilos::$sr->pageSubscription($key));
        self::assertSame([], SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::page($key), SourceChange::KIND_DB));

        if ($stopped) {
            $this->startIndex($key);
        } else {
            $this->assertWatch(0);
        }
        $this->worker->index->tickAt(2.0);
        self::assertSame([], $this->frames());

        $current = $key . ':2';
        $this->subscribeThroughWorker($key, $current);
        $this->assertCoverage(0, 0, 'pending', whole: true, subscribed: true, deliveryId: $current);
        $this->worker->index->tickAt(3.0);
        $this->assertWatch(1);
        $this->worker->handleDaemonMessage($release);
        self::assertSame($current, Hilos::$sr->pageSubscription($key)?->socketDeliveryId);
        self::assertNotNull($this->worker->index->integrationsViewer($key));
        self::assertSame([], $this->frames());
    }

    public function testNavigationReleasesTheServiceKeysMirrorAfterAnOrdinaryStop(): void
    {
        $channel = $this->clusteredMaster($parts);
        $key = $this->remoteKey('a');
        $left = $key . ':1';
        $page = AbstractHilosIntegrationsSecretsPage::PAGE;
        $table = HilosIntegrationsServiceKeysTable::TABLE;
        $consumer = SourceConsumer::page($key);
        $previousTable = Hilos::$table;
        Hilos::$table = new class extends TableContext {
            public function configure(): void
            {
                $this->register(HilosIntegrationsServiceKeysTable::TABLE, new HilosIntegrationsServiceKeysTable());
            }
        };
        try {
            Hilos::$table->configure();
            $this->subscribeThroughWorker($key, $left, $page);
        } finally {
            Hilos::$table = $previousTable;
        }
        $this->frames();
        $mirror = Hilos::$sr->pageSubscription($key);
        self::assertNotNull($mirror);
        self::assertNull($mirror->deliveryId);
        self::assertSame($left, $mirror->socketDeliveryId);
        self::assertNotNull(Hilos::$sr->getTableViewport($key, $table));
        self::assertContains(HilosDbContext::oauthProviders, SourceInterestRegistry::collectionsOfConsumer($consumer, SourceChange::KIND_DB));
        $this->worker->index->tickAt(1.0);
        $this->assertWatch(1);

        // The master no longer lists Index after a placement stop. Its worker link stays live.
        $this->openSnapshotPath();
        $this->snapshotWorker->sendAgentStop(HilosAgentType::HILOS_INDEX);
        $stop = $this->readSnapshotWorkerFrame();
        self::assertInstanceOf(AgentStopDTO::class, $stop);
        self::assertNull($stop->pageMirrors);
        $this->worker->handleDaemonMessage($stop);
        self::assertNull($this->worker->agentManagerForTest->getAgent(HilosAgentType::HILOS_INDEX));
        $this->assertWatch(0);

        $this->receivePageRelease($key, $left, $page);
        $messages = [];
        if ($this->snapshotWorker->hasPendingWrite()) {
            $messages[] = $this->readSnapshotWorkerFrame();
        }
        $messages[] = $this->receiveSocketSnapshot([$key]);
        $channel->send(new RtSyncCreatedSignalData(
            IntegrationsOverviewFanoutRt::CONNECTIONS, $key, IntegrationsOverviewFanoutConnectionState::create($key, 1)->toArray(),
        ));
        $this->deliverBehindRt($parts, ...$messages);
        self::assertTrue(isset(Hilos::$rt->connectionsRegistry()[$key]));

        $this->snapshotWorker->sendAgentStart(HilosAgentType::HILOS_INDEX, liveAcceptKeys: [$key]);
        $start = $this->readSnapshotWorkerFrame();
        self::assertInstanceOf(AgentStartDTO::class, $start);
        $this->worker->handleDaemonMessage($start);
        $index = $this->worker->agentManagerForTest->getAgent(HilosAgentType::HILOS_INDEX);
        self::assertInstanceOf(IntegrationsOverviewFanoutIndexAgent::class, $index);
        $index->tickAt(2.0);
        self::assertSame([], $this->frames(), 'The live socket must not renew the watch of the page it left');
        self::assertNull($index->integrationsViewer($key));
        self::assertNull(Hilos::$sr->pageSubscription($key));
        self::assertNull(Hilos::$sr->getTableViewport($key, $table));
        self::assertSame([], SourceInterestRegistry::collectionsOfConsumer($consumer, SourceChange::KIND_DB));
    }

    #[DataProvider('restartReleaseOrders')]
    public function testAStartCannotRenewTheLeaseOfAnAcceptedRelease(bool $releaseFirst): void
    {
        $this->clusteredMaster($parts);
        Hilos::$cluster->registerLeadership(new StandaloneLeadership());
        $key = $this->remoteKey('a');
        $token = $key . ':1';
        $this->subscribeThroughWorker($key, $token);
        $this->frames();
        $this->openSnapshotPath(indexStarted: true);
        $this->worker->index->tickAt(1.0);
        $this->sendWatchToMaster(1);
        self::assertSame([1], $this->collectorWatches());

        $roster = $this->createStub(LiveConnectionRoster::class);
        $roster->method('liveAcceptKeys')->willReturn([$key]);
        $this->snapshotWorkers->setLiveConnectionRoster($roster);
        new ReflectionMethod(WorkerServer::class, 'stopAgent')->invoke(
            $this->snapshotWorkers, HilosAgentType::HILOS_INDEX, keepPageMirrors: true,
        );
        $stop = $this->readSnapshotWorkerFrame();
        self::assertInstanceOf(AgentStopDTO::class, $stop);
        $this->worker->handleDaemonMessage($stop);
        $this->sendWatchToMaster(0);
        $this->receiveWorkerReport(new WorkerAgentStoppedDTO(HilosAgentType::HILOS_INDEX));
        self::assertSame([0], $this->collectorWatches());

        $this->attachMasterDispatch();
        // A finite effect already at the head spends its first portion before the release can visit this IPC.
        new ReflectionMethod(DaemonManager::class, 'dispatchSourceWork')->invoke(
            $this->snapshotMaster, static function (): Generator {
                for ($step = 0; $step < 100; $step++) {
                    yield;
                }
            }, null,
        );
        if ($releaseFirst) {
            $this->receivePageRelease($key, $token);
        }
        new ReflectionMethod(WorkerServer::class, 'startAgent')->invoke($this->snapshotWorkers, HilosAgentType::HILOS_INDEX);
        if (!$releaseFirst) {
            $this->receivePageRelease($key, $token);
        }
        $start = $this->readSnapshotWorkerFrame();
        self::assertInstanceOf(AgentStartDTO::class, $start);
        $this->worker->handleDaemonMessage($start);
        $this->receiveWorkerReport(new WorkerAgentStartedDTO(HilosAgentType::HILOS_INDEX, HilosAgentType::HILOS_INDEX));
        $index = $this->worker->agentManagerForTest->getAgent(HilosAgentType::HILOS_INDEX);
        self::assertInstanceOf(IntegrationsOverviewFanoutIndexAgent::class, $index);
        $index->tickAt(2.0);
        $this->sendWatchToMaster(1);
        self::assertSame([], $this->collectorWatches());

        self::assertNotNull($this->heldRelease);
        $this->worker->handleDaemonMessage($this->heldRelease);
        self::assertNull(Hilos::$sr->pageSubscription($key));
        $this->sendWatchToMaster(0);
        self::assertSame([0], $this->collectorWatches());
        $index->tickAt(3.0);
        self::assertSame([], $this->frames());
    }

    /** @return iterable<string, array{bool}> Whether the master queues the start after the release */
    public static function restartReleaseOrders(): iterable
    {
        yield 'release already accepted' => [true];
        yield 'start already written' => [false];
    }

    #[DataProvider('watchReleaseOrders')]
    public function testAnAdmittedWatchIsRecheckedAndTheUnchangedCountCanRenew(bool $beforeWrite): void
    {
        $this->clusteredMaster($parts);
        $key = $this->remoteKey('a');
        $other = $this->remoteKey('b');
        $left = $key . ':1';
        $current = $key . ':2';
        $this->subscribeThroughWorker($key, $left);
        $this->subscribeThroughWorker($other, $other . ':1');
        $this->frames();
        $this->openSnapshotPath(indexStarted: true);
        $this->worker->index->tickAt(1.0);
        $this->sendWatchToMaster(2);
        self::assertSame([2], $this->collectorWatches());

        $this->receivePageRelease($key, $left);
        $release = $this->readSnapshotWorkerFrame();
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $release);
        self::assertSame(1, $release->signal->meta[SignalDTO::integrationsReleaseSeq]);
        $this->worker->handleDaemonMessage($release);
        self::assertNull(Hilos::$sr->pageSubscription($key));
        $this->worker->index->tickAt(2.0);
        $this->sendWatchToMaster(1);
        self::assertSame([1], $this->collectorWatches());

        $this->subscribeThroughWorker($key, $current);
        $this->frames();
        $this->worker->index->tickAt(3.0);
        $old = $this->watchFrame(2);
        self::assertSame(1, $old->signal->meta[SignalDTO::integrationsReleaseSeq]);
        $this->receiveWorkerReport($old);
        self::assertTrue($this->masterRouter->hasQueuedSignals());
        if ($beforeWrite) {
            $this->dispatchMaster();
            self::assertTrue($this->snapshotWorker->hasPendingWrite());
        }

        $this->receivePageRelease($key, $left);
        self::assertSame([], $this->collectorWatches());
        self::assertNotNull($this->heldRelease);
        self::assertSame(2, $this->heldRelease->signal->meta[SignalDTO::integrationsReleaseSeq]);
        $this->worker->handleDaemonMessage($this->heldRelease);
        self::assertSame($current, Hilos::$sr->pageSubscription($key)?->socketDeliveryId);
        $this->worker->index->tickAt(3.0);
        $renewed = $this->watchFrame(2);
        self::assertSame(2, $renewed->signal->meta[SignalDTO::integrationsReleaseSeq]);
        $this->receiveWorkerReport($renewed);
        self::assertSame([2], $this->collectorWatches());
    }

    /** @return iterable<string, array{bool}> Where an already admitted watch is waiting */
    public static function watchReleaseOrders(): iterable
    {
        yield 'master dispatch queue' => [false];
        yield 'collector IPC write queue' => [true];
    }

    /** @param bool $replace Whether the queued turn moves to a successor on the same session */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnAcceptedReleaseCancelsTheWatchWaitingForItsPeerTurn(bool $replace): void
    {
        $this->clusteredMaster($parts);
        $key = $this->remoteKey('a');
        $this->subscribeThroughWorker($key, $key . ':1');
        $this->frames();

        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('local');
            $network->addNode('remote');
            $network->link('remote', 'local');
            $network->run();
            $this->openSnapshotPath(indexStarted: true, network: $network);
            $placement = $this->createStub(WorkerPlacement::class);
            $placement->method('locate')->willReturnCallback(static fn (string $type): AgentLocation =>
                $type === HilosAgentType::HILOS_DAEMON_COLLECTOR ? AgentLocation::onNode('remote') : AgentLocation::here());
            Hilos::$cluster->registerWorkerPlacement($placement);

            $watches = [];
            $sink = $this->createStub(AgentSignalSink::class);
            $sink->method('deliverSignalToAgent')->willReturnCallback(
                static function (string $agent, ?string $index, SignalDTO $watch) use (&$watches): void {
                    $watches[] = [$agent, $watch];
                },
            );
            $network->within('remote', static fn () => Hilos::$cluster->registerAgentSignalSink($sink));
            $this->snapshotServer->setRtSyncStreamWake(static function (): void {});
            $writer = $this->snapshotLink;
            $held = new ReflectionProperty(PeerServer::class, 'sessions')->getValue($this->snapshotServer)['remote'];
            $stream = $writer->rtSyncStream();
            $stream->send(new RtSyncCreatedSignalData(IntegrationsOverviewFanoutRt::CONNECTIONS, $key, []), 'local');
            $sent = $held->session->counters()->sent;

            $this->worker->index->tickAt(1.0);
            $this->sendWatchToMaster(1);
            self::assertTrue($this->masterRouter->hasQueuedSignals());
            $this->dispatchMaster();
            self::assertFalse($this->masterRouter->hasQueuedSignals());
            self::assertSame($sent, $held->session->counters()->sent, 'The watch is still waiting for its RT turn');

            $this->receivePageRelease($key, $key . ':1');
            $release = $this->readSnapshotWorkerFrame();
            self::assertInstanceOf(DaemonAgentMessageDTO::class, $release);
            self::assertSame(1, $release->signal->meta[SignalDTO::integrationsReleaseSeq]);

            if ($replace) {
                $network->link('local', 'remote');
                $network->run();
                $this->snapshotLink = $held->link();
                self::assertInstanceOf(PeerLink::class, $this->snapshotLink);
                self::assertNotSame($writer, $this->snapshotLink);
                $stream = $this->snapshotLink->rtSyncStream();
                self::assertTrue($stream->isWriting());
                self::assertSame([], $watches);
                // Replacement can number its new source-interest announcement before the transferred turn.
                $sent = $held->session->counters()->sent;
            }
            $network->within('local', static fn () => $stream->pump(new RtWorkBudget()));
            $network->run();
            self::assertSame([], $watches);
            self::assertSame($sent, $held->session->counters()->sent);
            self::assertArrayNotHasKey(
                HilosAgentType::HILOS_DAEMON_COLLECTOR,
                new ReflectionProperty(PeerLink::class, 'waitingInTurn')->getValue($this->snapshotLink),
            );

            $this->worker->handleDaemonMessage($release);
            $this->subscribeThroughWorker($key, $key . ':2');
            $this->frames();
            $this->worker->index->tickAt(2.0);
            $this->sendWatchToMaster(1);
            $this->dispatchMaster();
            $network->run();

            $this->receivePageRelease($key, $key . ':2');
            $this->worker->handleDaemonMessage($this->readSnapshotWorkerFrame());
            $this->sendWatchToMaster(0);
            $this->dispatchMaster();
            $network->run();

            self::assertCount(2, $watches);
            foreach ([1, 0] as $position => $viewers) {
                [$agent, $watch] = $watches[$position];
                self::assertSame(HilosAgentType::HILOS_DAEMON_COLLECTOR, $agent);
                self::assertSame(HilosSignalConstants::INTEGRATIONS_ENV_WATCH, $watch->signalName->getName());
                self::assertArrayNotHasKey(SignalDTO::integrationsReleaseSeq, $watch->meta);
                self::assertSame([DaemonPictureWatchSignalData::viewers => $viewers], $watch->data->data->toArray());
            }
            self::assertSame($sent + 2, $held->session->counters()->sent);
        } finally {
            $network->close();
        }
    }

    public function testReceivingALaterReleaseDoesNotCoverAMissingSequence(): void
    {
        $this->clusteredMaster($parts);
        $key = $this->remoteKey('a');
        $token = $key . ':1';
        $other = $this->remoteKey('b');
        $this->subscribeThroughWorker($key, $token);
        $this->subscribeThroughWorker($other, $other . ':1');
        $this->frames();
        $this->openSnapshotPath(indexStarted: true);

        $this->receivePageRelease($key, $token);
        $first = $this->readSnapshotWorkerFrame();
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $first);
        $signal = $first->signal;
        $legacy = WorkerDTO::factoryWorkerDTO((new DaemonAgentMessageDTO($first->agentId, new SignalDTO(
            $signal->signalSource, $signal->signalType, $signal->signalName, $signal->data,
            [WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $token],
        )))->toJson());
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $legacy);
        self::assertArrayNotHasKey(SignalDTO::integrationsReleaseSeq, $legacy->signal->meta);
        $this->worker->handleDaemonMessage($legacy);
        self::assertNull(Hilos::$sr->pageSubscription($key));

        $this->receivePageRelease($key, $token);
        $second = $this->readSnapshotWorkerFrame();
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $second);
        self::assertSame(2, $second->signal->meta[SignalDTO::integrationsReleaseSeq]);
        $this->worker->handleDaemonMessage($second);
        $this->worker->index->tickAt(1.0);
        $watch = $this->watchFrame(1);
        self::assertSame(0, $watch->signal->meta[SignalDTO::integrationsReleaseSeq]);
        $this->receiveWorkerReport($watch);
        self::assertFalse($this->masterRouter->hasQueuedSignals());
        self::assertSame([], $this->collectorWatches());
    }

    public function testTheNextIpcStartsAtZeroAndTakesOverWatchAdmission(): void
    {
        $this->clusteredMaster($parts);
        $key = $this->remoteKey('a');
        $this->subscribeThroughWorker($key, $key . ':2');
        $this->frames();
        $this->openSnapshotPath(indexStarted: true);

        $this->receivePageRelease($key, $key . ':1');
        $this->worker->handleDaemonMessage($this->readSnapshotWorkerFrame());
        $this->worker->index->tickAt(1.0);
        $old = $this->watchFrame(1);
        self::assertSame(1, $old->signal->meta[SignalDTO::integrationsReleaseSeq]);
        $this->receiveWorkerReport($old);
        self::assertTrue($this->masterRouter->hasQueuedSignals());

        $this->attachMasterDispatch();
        [$worker, $sender] = $this->addSnapshotWorker(1);
        try {
            $this->snapshotRoster->seat(HilosAgentType::HILOS_INDEX, $worker);
            self::assertSame([], $this->collectorWatches());
            $this->receiveWorkerReport($old);
            self::assertFalse($this->masterRouter->hasQueuedSignals());

            $this->worker = new IntegrationsOverviewFanoutWorker(1);
            $this->browser->bindPageResender($this->worker);
            $this->subscribeThroughWorker($key, $key . ':2');
            $this->frames();
            $this->worker->index->tickAt(1.0);
            $watch = $this->watchFrame(1);
            self::assertSame(0, $watch->signal->meta[SignalDTO::integrationsReleaseSeq]);
            $signal = $watch->signal;
            $this->receiveWorkerReport(new WorkerAgentMessageDTO($watch->agentId, new SignalDTO(
                $signal->signalSource, $signal->signalType, $signal->signalName, $signal->data,
            )), $worker, $sender);
            self::assertFalse($this->masterRouter->hasQueuedSignals());
            $this->receiveWorkerReport($watch, $worker, $sender);
            self::assertSame([1], $this->collectorWatches());

            $this->receivePageRelease($key, $key . ':1');
            self::assertTrue($worker->hasPendingWrite());
            $worker->write();
            $wire = socket_read($sender, 4096, PHP_NORMAL_READ);
            self::assertIsString($wire);
            $release = WorkerDTO::factoryWorkerDTO($wire);
            self::assertInstanceOf(DaemonAgentMessageDTO::class, $release);
            self::assertSame(1, $release->signal->meta[SignalDTO::integrationsReleaseSeq]);
        } finally {
            $this->snapshotWorkers->dropClient($worker);
            socket_close($sender);
        }
    }

    public function testExactReleaseCancelsTheFirstSubscribeWaitingForIpcWrite(): void
    {
        $this->clusteredMaster($parts);
        $this->openSnapshotPath(indexStarted: true);
        $key = $this->remoteKey('a');
        $token = $key . ':1';
        $page = AbstractHilosIntegrationsPage::PAGE;
        $request = new WebSocketPageSubscribeSignalDTO(acceptKey: $key, page: $page, deliveryId: $token);
        $router = Hilos::$sr;
        Hilos::$sr = $this->masterRouter;
        try {
            $this->snapshotServer->onSignalReceived($this->snapshotLink, new PeerSignalDTO(
                'remote', 'local', HilosAgentType::HILOS_INDEX, null,
                new SignalDTO(
                    new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                    new SignalName($page), $request,
                ),
            ));
            self::assertTrue($this->snapshotWorker->hasPendingWrite());
            $this->receivePageRelease($key, $token);
        } finally {
            Hilos::$sr = $router;
        }
        $release = $this->readSnapshotWorkerFrame();
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $release);
        self::assertSame(SignalTypeConstants::PAGE_UNSUBSCRIBE, $release->signal->signalType->getType());
        self::assertSame($token, $release->signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID]);
        $this->worker->handleDaemonMessage($release);
        self::assertNull(Hilos::$sr->pageSubscription($key));
    }

    public function testLocalNavigationFencesTheWatchAtIntake(): void
    {
        $this->clusteredMaster($parts);
        $key = 'local-overview';
        $token = $key . ':1';
        $page = AbstractHilosIntegrationsPage::PAGE;
        $this->subscribeThroughWorker($key, $token);
        $this->frames();
        $this->openSnapshotPath(indexStarted: true);
        $this->worker->index->tickAt(1.0);
        $old = $this->watchFrame(1);
        $this->masterRouter->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO(acceptKey: $key, page: $page, deliveryId: $token));
        $registration = $this->masterRouter->pageSubscription($key);
        self::assertNotNull($registration);
        self::assertSame($token, $registration->socketDeliveryId);
        $registration->socketServingAgent = new AgentDestination(HilosAgentType::HILOS_INDEX);

        $router = Hilos::$sr;
        Hilos::$sr = $this->masterRouter;
        try {
            $this->masterRouter->queueSignalEnvelope(new SignalDTO(
                new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_UNSUBSCRIBE),
                new SignalName($page), new WebSocketPageUnsubscribeSignalDTO(acceptKey: $key),
            ));
        } finally {
            Hilos::$sr = $router;
        }
        self::assertTrue($registration->socketReleaseQueued);
        $this->receiveWorkerReport($old);
        self::assertSame(1, $this->masterRouter->getQueuedSignalCount());
        self::assertSame([], $this->collectorWatches());
        self::assertNotNull($this->heldRelease);
        self::assertSame(1, $this->heldRelease->signal->meta[SignalDTO::integrationsReleaseSeq]);
        $this->worker->handleDaemonMessage($this->heldRelease);
        $this->sendWatchToMaster(0);
        self::assertSame([0], $this->collectorWatches());
    }

    public function testNavigationDropsOnlyTheFirstDeliveryWaitingForPageSources(): void
    {
        $this->clusteredMaster($parts);
        $key = $this->remoteKey('a');
        $left = $key . ':1';
        $current = $key . ':2';
        $agentConsumer = SourceConsumer::agent(HilosAgentType::HILOS_INDEX);
        $wait = new ReflectionMethod(WorkerManager::class, 'waitForSources');
        $frames = new ReflectionProperty(WorkerManager::class, 'parkedFrames');
        $wait->invoke($this->worker, $agentConsumer, [SourceChange::KIND_DB => [HilosDbContext::oauthProviders]]);

        $this->subscribeThroughWorker($key, $left);
        self::assertNull(Hilos::$sr->pageSubscription($key));
        self::assertCount(1, $frames->getValue($this->worker)[$agentConsumer]);
        $this->openSnapshotPath(indexStarted: true);
        $this->receivePageRelease($key, $left);
        $this->worker->handleDaemonMessage($this->readSnapshotWorkerFrame());
        self::assertSame([], $frames->getValue($this->worker)[$agentConsumer]);

        $this->subscribeThroughWorker($key, $current);
        $this->receivePageRelease($key, $left);
        $this->worker->handleDaemonMessage($this->readSnapshotWorkerFrame());
        self::assertCount(1, $frames->getValue($this->worker)[$agentConsumer]);
        new ReflectionMethod(WorkerManager::class, 'releaseParkedFrames')->invoke($this->worker, microtime(true));
        self::assertSame($current, Hilos::$sr->pageSubscription($key)?->socketDeliveryId);
        $this->assertCoverage(0, 0, 'pending', whole: true, subscribed: true, deliveryId: $current);
    }

    /** @return iterable<string, array{bool}> Ways to end a stopped Index's mirror */
    public static function mirrorEndings(): iterable
    {
        yield 'socket close' => [false];
        yield 'restart discard' => [true];
    }

    #[DataProvider('confirmedSocketSets')]
    public function testARefusedViewerNeedsBothTheSocketAndAWholeAnswerToResume(bool $present): void
    {
        $this->clusteredMaster($parts);
        $key = $this->remoteKey('a');
        $page = AbstractHilosIntegrationsPage::PAGE;
        $this->subscribeThroughWorker($key);
        $this->assertCoverage(0, 0, 'pending', whole: true, subscribed: true);
        $this->worker->index->tickAt(1.0);
        $this->assertWatch(1);
        $this->browser->admin = false;
        $this->worker->resendPage($page, $key, [], true);
        $this->frames();
        $this->worker->handleDaemonMessage($this->receiveSocketSnapshot($present ? [$key] : []));
        $this->worker->index->tickAt(2.0);
        self::assertSame([], $this->frames());
        self::assertNull($this->worker->index->integrationsViewer($key));

        $this->browser->admin = true;
        $this->worker->resendPage($page, $key, []);
        $this->assertCoverage(0, 0, 'pending', whole: true);
        $this->worker->index->tickAt(3.0);
        if ($present) {
            $this->assertWatch(1);
        } else {
            self::assertSame([], $this->frames());
            $this->subscribeThroughWorker($key);
            $this->assertCoverage(0, 0, 'pending', whole: true, subscribed: true);
            $this->worker->index->tickAt(4.0);
            $this->assertWatch(1);
        }
    }

    /** @return iterable<string, array{bool}> Socket sets after an ordinary access refusal */
    public static function confirmedSocketSets(): iterable
    {
        yield 'the socket survived' => [true];
        yield 'the socket is gone' => [false];
    }

    public function testAnOverviewThatReceivedPendingConvergesEvenWhenCoverageReturnsToItsPreviousValue(): void
    {
        $this->clusteredMaster($parts);
        $this->closeThroughWorker('overview');
        $key = $this->remoteKey('a');
        $this->subscribeThroughWorker($key);
        $this->assertCoverage(0, 0, 'pending', whole: true, subscribed: true);
        $now = microtime(true);
        $this->worker->index->tickAt($now + 1.0);
        $this->assertWatch(1);
        $this->deliverCoverage([]);
        $this->assertCoverage(3, 0, 'complete');
        $this->publishRemoteNode(false, $now + 2.0);
        $this->worker->index->tickAt($now + 11.0);
        $this->assertWatch(0);

        $this->publishRemoteNode(true, $now + 12.0);
        $this->worker->handleDaemonMessage($this->receiveSocketSnapshot([$key]));
        $this->worker->index->tickAt($now + 13.0);
        $this->assertWatch(1);
        $this->browser->record(SourceChange::dbUpdated(HilosDbContext::oauthProviders, 'google', []));
        $this->flush();
        $this->assertCoverage(0, 0, 'pending', whole: true);

        $this->browser->resendPageWhole(AbstractHilosIntegrationsPage::PAGE, $key);
        $this->assertCoverage(0, 0, 'pending', whole: true);
        $this->deliverCoverage([]);
        self::assertSame([], $this->frames());

        $this->deliverCoverage([]);
        $this->assertCoverage(3, 0, 'complete');
    }

    public function testWorkerRestartRestoresOnlyServedSubscriptionsAndPublishesTheNewSnapshot(): void
    {
        Hilos::$cluster = new ClusterContext();
        $page = AbstractHilosIntegrationsPage::PAGE;
        $this->browser->admin = false;
        $this->subscribeThroughWorker('refused');
        $this->browser->admin = true;

        $this->subscribeThroughWorker('released');
        $this->subscribeThroughWorker('overview');
        $this->browser->admin = false;
        $this->worker->resendPage($page, 'released', [], true);
        $this->browser->admin = true;
        $this->frames();
        $old = $this->worker->index;
        $old->tickAt(1.0);
        self::assertSame(1, $this->frames()[0]->data->data->viewers);
        $previousSnapshot = new AgentSignalData(new IntegrationsEnvPortionSignalData(true, [
            new IntegrationsEnvNodePresence('a', []),
            new IntegrationsEnvNodePresence('b', []),
        ]));
        $old->onSignalAgent($previousSnapshot, 'collector', HilosSignalConstants::INTEGRATIONS_ENV_PORTION);
        $this->flush();
        $this->assertCoverage(3, 0, 'complete');
        $this->subscribeThroughWorker('closed');
        $this->assertCoverage(3, 0, 'complete', whole: true, subscribed: true);

        $this->worker->handleDaemonMessage(new AgentStopDTO($old->getId(), AgentStopDTO::KEEP_RESTART_MIRRORS));
        self::assertSame(0, $this->frames()[0]->data->data->viewers);
        self::assertFalse(ClusterServiceKeyPresence::picture()->hasFullSnapshot);
        $this->closeThroughWorker('closed');

        $this->worker->handleDaemonMessage(new AgentStartDTO($old->getId(), ['overview', 'refused', 'released']));
        $index = $this->worker->agentManagerForTest->getAgent($old->getId());
        self::assertInstanceOf(IntegrationsOverviewFanoutIndexAgent::class, $index);
        self::assertNotSame($old, $index);
        self::assertSame([HilosClusterNode::RT_COLLECTION],
            SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::agent($index->getId()), SourceChange::KIND_RT));
        self::assertSame([], SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::page('overview'), SourceChange::KIND_RT));
        $index->onSignalAgent($previousSnapshot, 'collector', HilosSignalConstants::INTEGRATIONS_ENV_PORTION);
        self::assertFalse(ClusterServiceKeyPresence::picture()->hasFullSnapshot);
        $index->tickAt(2.0);
        $frames = $this->frames();
        self::assertCount(1, $frames);
        self::assertSame(HilosSignalConstants::INTEGRATIONS_ENV_WATCH, $frames[0]->signalName->getName());
        self::assertSame(1, $frames[0]->data->data->viewers);

        $index->onSignalAgent(new AgentSignalData(new IntegrationsEnvPortionSignalData(true, [
            new IntegrationsEnvNodePresence('a', [EnvConstants::WATCHDOG_ALERT_SMTP_PASSWORD->name]),
            new IntegrationsEnvNodePresence('b', []),
        ])), 'collector', HilosSignalConstants::INTEGRATIONS_ENV_PORTION);
        $this->flush();
        $this->assertCoverage(2, 1, 'complete');
        $this->worker->handleDaemonMessage(new AgentStopDTO($index->getId()));
    }

    public function testOnlyAWholeAnswerStartsTheLeaseAndViewerReceivesChangedCoverage(): void
    {
        Hilos::$cluster = new ClusterContext();
        $agent = $this->worker->index;
        $agent->tickAt(1.0);
        self::assertSame([], $this->frames());

        $this->browser->admin = false;
        $this->worker->resendPage(AbstractHilosIntegrationsPage::PAGE, 'overview', [], true);
        self::assertCount(1, $this->frames());
        $agent->tickAt(1.1);
        self::assertSame([], $this->frames());

        $this->browser->viewer = true;
        $this->worker->resendPage(AbstractHilosIntegrationsPage::PAGE, 'overview', []);
        $this->assertCoverage(0, 0, 'pending', whole: true);
        $agent->tickAt(2.0);
        $claims = $this->frames();
        self::assertCount(1, $claims);
        self::assertSame(HilosSignalConstants::INTEGRATIONS_ENV_WATCH, $claims[0]->signalName->getName());

        $page = AbstractHilosIntegrationsPage::PAGE;
        $mirror = Hilos::$sr->pageSubscription('overview');
        $this->worker->handleDaemonMessage(new DaemonAgentMessageDTO($agent->getId(), new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION),
            new SignalName($page),
            new WebSocketPageUpdateSubscriptionSignalDTO('overview', $page),
        )));
        self::assertNotSame($mirror, Hilos::$sr->pageSubscription('overview'));

        $nodes = [
            new IntegrationsEnvNodePresence('a', [EnvConstants::WATCHDOG_ALERT_SMTP_PASSWORD->name]),
            new IntegrationsEnvNodePresence('b', []),
            new IntegrationsEnvNodePresence('c', null),
        ];
        $agent->onSignalAgent(new AgentSignalData(new IntegrationsEnvPortionSignalData(true, $nodes)),
            'collector', HilosSignalConstants::INTEGRATIONS_ENV_PORTION);
        $this->flush();
        $this->assertCoverage(0, 1, 'partial');

        $agent->onSignalAgent(new AgentSignalData(new IntegrationsEnvPortionSignalData(true, $nodes)),
            'collector', HilosSignalConstants::INTEGRATIONS_ENV_PORTION);
        $this->flush();
        self::assertSame([], $this->frames());
        $this->worker->resendPage(AbstractHilosIntegrationsPage::PAGE, 'overview', []);
        $this->assertCoverage(0, 1, 'partial', whole: true);

        $agent->onSignalAgent(new AgentSignalData(new IntegrationsEnvPortionSignalData(false, [new IntegrationsEnvNodePresence('c', [])])),
            'collector', HilosSignalConstants::INTEGRATIONS_ENV_PORTION);
        $this->flush();
        $this->assertCoverage(2, 1, 'complete');

        $this->browser->viewer = false;
        $this->worker->resendPage(AbstractHilosIntegrationsPage::PAGE, 'overview', [], true);
        $frames = $this->frames();
        self::assertSame([HilosSignalConstants::INTEGRATIONS_ENV_WATCH, SignalConstants::SUBSCRIPTION_PAGE_ERROR],
            array_map(static fn(SignalDTO $frame): string => $frame->signalName->getName(), $frames));
        self::assertSame(0, $frames[0]->data->data->viewers);
    }

    /** @param ?list<RtSyncStreamFrame> $parts Frames cut by the master's stream */
    private function clusteredMaster(?array &$parts): RtSyncStreamChannel
    {
        Hilos::$cluster = new ClusterContext();
        Hilos::$rt = new IntegrationsOverviewFanoutRt();
        Hilos::$rt->configure();
        Hilos::$rt->mountFeatureRuntime([]);
        RtTruthSourceRegistry::registerDaemon(HilosClusterNode::RT_COLLECTION);
        new ReflectionProperty(WorkerManager::class, 'rtInterestAddedAt')->setValue(
            $this->worker,
            [IntegrationsOverviewFanoutRt::CONNECTIONS => self::INTEREST_REPORT],
        );
        $parts = [];

        return new RtSyncStreamChannel(
            static function (RtSyncStreamFrame $frame) use (&$parts): void {
                $parts[] = $frame;
            },
            static fn (): null => null,
        );
    }

    /** @param list<RtSyncStreamFrame> $parts Previously queued, now read and applied by the worker */
    private function deliverRt(array &$parts): void
    {
        foreach (array_splice($parts, 0) as $frame) {
            $this->worker->handleDaemonMessage(new WorkerRtSyncStreamDTO($frame));
        }
        $this->applyRt();
    }

    /**
     * @param list<RtSyncStreamFrame> $parts Real write placed ahead of the waiting frames
     * @param WorkerDTO ...$messages Daemon frames in the order the worker reads them
     */
    private function deliverBehindRt(array $parts, WorkerDTO ...$messages): void
    {
        $client = $this->createStub(WorkerDaemonClient::class);
        $queue = new ReflectionProperty(WorkerManager::class, 'daemonClient');
        $next = new ReflectionMethod(WorkerManager::class, 'nextDaemonMessage');
        $applying = new ReflectionProperty(WorkerManager::class, 'rtPassRunning');
        $frames = array_map(static fn (RtSyncStreamFrame $frame): WorkerRtSyncStreamDTO => new WorkerRtSyncStreamDTO($frame), $parts);
        $client->method('getNextMessage')->willReturnOnConsecutiveCalls(...[...$frames, ...$messages, null, null]);
        $queue->setValue($this->worker, $client);
        try {
            // Hold the receiver's RT pass until each following frame has met the real worker queue.
            $applying->setValue($this->worker, true);
            foreach ($frames as $frame) {
                self::assertSame($frame, $next->invoke($this->worker));
                $this->worker->handleDaemonMessage($frame);
            }
            self::assertNull($next->invoke($this->worker));
            $applying->setValue($this->worker, false);
            $this->applyRt();
            foreach ($messages as $message) {
                self::assertSame($message, $next->invoke($this->worker));
                $this->worker->handleDaemonMessage($message);
            }
            self::assertNull($next->invoke($this->worker));
        } finally {
            $applying->setValue($this->worker, false);
            $queue->setValue($this->worker, null);
        }
    }

    private function applyRt(): void
    {
        $pass = new ReflectionMethod(WorkerManager::class, 'runRtPass');
        $owes = new ReflectionMethod(WorkerManager::class, 'hasRtPassWork');
        for ($count = 0; $count < self::MAX_RT_PASSES && $owes->invoke($this->worker); $count++) {
            $pass->invoke($this->worker);
        }
        self::assertFalse($owes->invoke($this->worker));
    }

    private function remoteKey(string $suffix): string
    {
        return ClusterAcceptKey::compose('remote', str_repeat($suffix, ClusterAcceptKey::RANDOM_LENGTH));
    }

    /**
     * Accepts the complete list on the current peer link and reads the actual daemon-to-worker frame.
     *
     * @param list<string> $acceptKeys Socket set reported by the remote node
     * @return DaemonWorkerSignalDTO Decoded worker message, ready to be handled in its local turn
     */
    private function receiveSocketSnapshot(array $acceptKeys): DaemonWorkerSignalDTO
    {
        if ($this->snapshotServer === null) {
            $this->openSnapshotPath();
        }
        $this->snapshotServer->onConnectionsSnapshotReceived($this->snapshotLink, new PeerConnectionsSnapshotDTO('remote', $acceptKeys));
        $message = $this->readSnapshotWorkerFrame();
        self::assertInstanceOf(DaemonWorkerSignalDTO::class, $message);
        self::assertSame(HilosSignalConstants::INTEGRATIONS_PEER_CONNECTIONS_SNAPSHOT, $message->signalName);
        self::assertInstanceOf(IntegrationsPeerConnectionsSnapshotSignalData::class, $message->data);
        self::assertSame('remote', $message->data->nodeId);
        self::assertSame($acceptKeys, $message->data->acceptKeys);

        return $message;
    }

    private function readSnapshotWorkerFrame(): WorkerDTO
    {
        self::assertTrue($this->snapshotWorker->hasPendingWrite());
        $this->snapshotWorker->write();
        $wire = socket_read($this->snapshotReceiver, 4096, PHP_NORMAL_READ);
        self::assertIsString($wire);

        return WorkerDTO::factoryWorkerDTO($wire);
    }

    private function receivePageRelease(
        string $acceptKey, string $deliveryId, string $page = AbstractHilosIntegrationsPage::PAGE,
    ): void {
        $this->snapshotServer->onSignalReceived($this->snapshotLink, new PeerSignalDTO(
            'remote', 'local', HilosAgentType::HILOS_INDEX, null,
            new SignalDTO(
                new SignalSource(SignalSource::WEBSOCKET),
                new SignalType(SignalTypeConstants::PAGE_UNSUBSCRIBE),
                new SignalName($page),
                new WebSocketPageUnsubscribeSignalDTO(acceptKey: $acceptKey),
                [WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $deliveryId],
            ),
        ));
    }

    /**
     * Connects the real ingress and local frame writer without running either process loop.
     *
     * @param bool $indexStarted Whether the local master can still address the running Index
     * @param ?ScriptedPeerNetwork $network Real peer writers when the Collector is placed remotely
     */
    private function openSnapshotPath(bool $indexStarted = false, ?ScriptedPeerNetwork $network = null): void
    {
        $local = NodeIdentity::of('local', 'Local', NodeRole::Master, []);
        Hilos::$cluster->registerClientConnections(new ClusterClientLocation($local->nodeId));
        if ($network === null) {
            $remote = NodeIdentity::of('remote', 'Remote', NodeRole::Master, []);
            $this->snapshotServer = new PeerServer('127.0.0.1', 0, $local, [], PeerTestTls::unread(), PeerTestMarkers::shared());
            $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
            self::assertInstanceOf(Socket::class, $socket);
            $this->snapshotLink = new PeerLink($socket, $this->snapshotServer, $local, false, new PlainSocketTransport($socket));
            new ReflectionMethod(PeerServer::class, 'addClient')->invoke($this->snapshotServer, $this->snapshotLink);
            new ReflectionMethod(PeerServer::class, 'attachClient')->invoke($this->snapshotServer, $this->snapshotLink);
            $this->snapshotLink->activate($remote);
            $this->snapshotServer->onHandshakeComplete($this->snapshotLink, $remote);
        } else {
            $this->snapshotServer = $network->server('local');
            $this->snapshotLink = $this->snapshotServer->activeLinkSnapshot()['remote'];
        }

        $router = Hilos::$sr;
        $roster = $this->snapshotRoster = new IntegrationsOverviewFanoutRoster();
        $master = $this->snapshotMaster = new IntegrationsOverviewFanoutMaster($roster);
        $this->masterRouter = Hilos::$sr;
        Hilos::$sr = $router;
        Hilos::$cluster->registerAgentSignalSink($master);
        $workers = new class extends WorkerServer {
            public function __construct()
            {
            }

            protected function onStart(): void
            {
            }
        };
        $this->snapshotWorkers = $workers;
        new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($workers, $roster);
        [$this->snapshotWorker, $this->snapshotReceiver] = $this->addSnapshotWorker(1);
        if ($indexStarted) {
            $roster->seat(HilosAgentType::HILOS_INDEX, $this->snapshotWorker);
        }
        if ($network === null) {
            $roster->seat(HilosAgentType::HILOS_DAEMON_COLLECTOR, $this->snapshotWorker);
        }
        $master->registerServer($workers);
        if ($network === null) {
            $master->registerServer($this->snapshotServer);
        } else {
            $network->registerMaster('local', $master);
        }
    }

    /**
     * @param int $index Worker slot, which can be reused by an independent connection
     * @return array{WorkerClient, Socket} Actual master IPC and its worker-side socket
     */
    private function addSnapshotWorker(int $index): array
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        self::assertTrue(socket_set_nonblock($pair[0]));
        self::assertTrue(socket_set_nonblock($pair[1]));
        $worker = new WorkerClient($pair[0], $this->snapshotRoster, $this->snapshotWorkers);
        $worker->setWorkerIndex($index);
        $worker->silenceWatch();
        new ReflectionProperty(WorkerClient::class, 'isRegistered')->setValue($worker, true);
        new ReflectionMethod(WorkerServer::class, 'addClient')->invoke($this->snapshotWorkers, $worker);
        $this->snapshotWorkers->noteWorkerRegistered($worker);
        return [$worker, $pair[1]];
    }

    private function attachMasterDispatch(): void
    {
        $this->masterLoop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->snapshotMaster, $this->masterLoop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->snapshotMaster);
    }

    /**
     * @param WorkerDTO $frame Frame written by the worker to its actual master IPC
     * @param ?WorkerClient $worker Alternate link receiving the frame
     * @param ?Socket $sender Worker end of the alternate connection
     */
    private function receiveWorkerReport(WorkerDTO $frame, ?WorkerClient $worker = null, ?Socket $sender = null): void
    {
        $router = Hilos::$sr;
        Hilos::$sr = $this->masterRouter;
        try {
            $wire = $frame->toJson() . "\n";
            self::assertSame(strlen($wire), socket_write($sender ?? $this->snapshotReceiver, $wire));
            ($worker ?? $this->snapshotWorker)->read();
        } finally {
            Hilos::$sr = $router;
        }
    }

    /** @param int $viewers Expected aggregate computed on the worker */
    private function sendWatchToMaster(int $viewers): void
    {
        $this->receiveWorkerReport($this->watchFrame($viewers));
    }

    /**
     * @param int $viewers Expected aggregate computed on the worker
     * @return WorkerAgentMessageDTO Candidate on the worker-to-master transport
     */
    private function watchFrame(int $viewers): WorkerAgentMessageDTO
    {
        $frames = $this->frames();
        self::assertCount(1, $frames);
        self::assertSame(HilosSignalConstants::INTEGRATIONS_ENV_WATCH, $frames[0]->signalName->getName());
        self::assertSame($viewers, $frames[0]->data->data->viewers);
        return new WorkerAgentMessageDTO(HilosAgentType::HILOS_INDEX, $frames[0]);
    }

    private function dispatchMaster(): void
    {
        $router = Hilos::$sr;
        Hilos::$sr = $this->masterRouter;
        try {
            new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->snapshotMaster);
        } finally {
            Hilos::$sr = $router;
        }
    }

    /** @return list<int> Aggregates actually received on the Collector's IPC */
    private function collectorWatches(): array
    {
        $this->dispatchMaster();
        if (!$this->snapshotWorker->hasPendingWrite()) {
            return [];
        }
        $this->snapshotWorker->write();
        $wire = socket_read($this->snapshotReceiver, 8192, PHP_BINARY_READ);
        self::assertIsString($wire);
        self::assertStringEndsWith("\n", $wire);
        $viewers = [];
        foreach (explode("\n", trim($wire)) as $line) {
            $frame = WorkerDTO::factoryWorkerDTO($line);
            if ($frame instanceof DaemonAgentMessageDTO && $frame->agentId === HilosAgentType::HILOS_INDEX) {
                $this->heldRelease = $frame;
                continue;
            }
            self::assertInstanceOf(DaemonAgentMessageDTO::class, $frame);
            self::assertSame(HilosAgentType::HILOS_DAEMON_COLLECTOR, $frame->agentId);
            self::assertSame(HilosSignalConstants::INTEGRATIONS_ENV_WATCH, $frame->signal->signalName->getName());
            if ($frame->signal->data->data->viewers > 0) {
                self::assertGreaterThan(0, $frame->deliveryId);
                self::assertGreaterThan(0, $frame->deadlineAtMs);
            }
            self::assertArrayNotHasKey(SignalDTO::integrationsReleaseSeq, $frame->signal->meta);
            self::assertSame([DaemonPictureWatchSignalData::viewers], array_keys($frame->signal->data->data->toArray()));
            $viewers[] = $frame->signal->data->data->viewers;
        }
        return $viewers;
    }

    private function stopIndex(): void
    {
        $this->worker->handleDaemonMessage(new AgentStopDTO($this->worker->index->getId(), AgentStopDTO::KEEP_RESTART_MIRRORS));
    }

    private function startIndex(string ...$acceptKeys): void
    {
        $agentId = $this->worker->index->getId();
        $this->worker->handleDaemonMessage(new AgentStartDTO($agentId, $acceptKeys));
        $index = $this->worker->agentManagerForTest->getAgent($agentId);
        self::assertInstanceOf(IntegrationsOverviewFanoutIndexAgent::class, $index);
        $this->worker->index = $index;
    }

    private function publishRemoteNode(bool $online, float $at): void
    {
        ExecutionContext::clearCurrentAgentIdIf(HilosAgentType::HILOS_INDEX);
        Hilos::$rt->hilosClusterNodes->actions->publish('remote', 'Remote', NodeRole::Master->value, [], null, $online, $at);
        $this->frames();
    }

    private function assertWatch(int $viewers): void
    {
        $frames = $this->frames();
        self::assertCount(1, $frames);
        self::assertSame(HilosSignalConstants::INTEGRATIONS_ENV_WATCH, $frames[0]->signalName->getName());
        self::assertSame($viewers, $frames[0]->data->data->viewers);
    }

    /** @param list<string> $nonEmptyKeys Names reported by the single node */
    private function deliverCoverage(array $nonEmptyKeys): void
    {
        $this->worker->index->onSignalAgent(
            new AgentSignalData(new IntegrationsEnvPortionSignalData(true, [new IntegrationsEnvNodePresence('remote', $nonEmptyKeys)])),
            'collector',
            HilosSignalConstants::INTEGRATIONS_ENV_PORTION,
        );
        $this->flush();
    }

    private function assertCoverage(
        int $notSet, int $mixed, string $coverage, bool $whole = false, bool $subscribed = false, ?string $deliveryId = null,
    ): void {
        $frames = $this->frames();
        if ($subscribed) {
            $staleness = array_shift($frames);
            self::assertSame(SignalTypeConstants::RT_STALENESS, $staleness?->signalName->getName());
            self::assertInstanceOf(RtStalenessSignalData::class, $staleness->data->data);
            self::assertFalse($staleness->data->data->stale);
        }
        if ($deliveryId !== null) {
            $completion = array_pop($frames);
            self::assertSame(SignalConstants::DELIVERY_COMPLETE, $completion?->signalName->getName());
            self::assertInstanceOf(DeliveryCompleteSignalData::class, $completion->data->data);
            self::assertSame($deliveryId, $completion->data->data->deliveryId);
        }
        self::assertCount(1, $frames);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frames[0]->signalName->getName());
        self::assertInstanceOf(PageResponseSignalData::class, $frames[0]->data->data);
        $data = $frames[0]->data->data->payload->data;
        self::assertSame($whole, isset($data[PageCatalogConstants::WIRE_PAGE_LABEL]));
        self::assertSame([
            'count' => 3,
            'notSet' => $notSet,
            'notOnAllNodes' => $mixed,
            'envCoverage' => $coverage,
        ], $data[HilosIntegrationsOverviewData::DATA][HilosIntegrationsOverviewData::SERVICE_KEYS]);
    }

    private function subscribe(): void
    {
        Hilos::$sr->subscribeToPage(
            AbstractHilosIntegrationsPage::PAGE,
            new WebSocketPageSubscribeSignalDTO('overview', AbstractHilosIntegrationsPage::PAGE),
        );
        Hilos::$sr->bindPageAgent(
            'overview',
            AbstractHilosIntegrationsPage::PAGE,
            HilosAgentType::HILOS_INDEX,
            null,
        );
    }

    private function subscribeThroughWorker(
        string $acceptKey, ?string $deliveryId = null, string $page = AbstractHilosIntegrationsPage::PAGE,
    ): void {
        $this->worker->handleDaemonMessage(new DaemonAgentMessageDTO($this->worker->index->getId(), new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName($page),
            new WebSocketPageSubscribeSignalDTO($acceptKey, $page, deliveryId: $deliveryId),
        )));
    }

    private function closeThroughWorker(string $acceptKey): void
    {
        $this->worker->handleDaemonMessage(new DaemonAgentMessageDTO($this->worker->index->getId(), new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::CONNECTION_CLOSE),
            new SignalName(SignalTypeConstants::CONNECTION_CLOSE),
            new WebSocketCloseSignalDTO(acceptKey: $acceptKey),
        )));
    }

    private function flush(): void
    {
        self::assertSame([], $this->browser->flushToSignalRouter());
    }

    /** @return list<SignalDTO> All frames, without filtering duplicate or unexpected deliveries */
    private function frames(): array
    {
        $frames = [];
        while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $frames[] = $frame;
        }

        return $frames;
    }

    private function assertOverview(): void
    {
        $frames = $this->frames();
        self::assertCount(1, $frames);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frames[0]->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $frames[0]->data);
        self::assertSame('overview', $frames[0]->data->targetAcceptKey);
        self::assertInstanceOf(PageResponseSignalData::class, $frames[0]->data->data);
        $response = $frames[0]->data->data;
        $entry = HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_INTEGRATIONS];
        self::assertSame(AbstractHilosIntegrationsPage::PAGE, $response->pageKey);
        self::assertSame([
            HilosIntegrationsOverviewData::SERVICE_KEYS => [
                HilosIntegrationsOverviewData::COUNT => 3,
                HilosIntegrationsOverviewData::NOT_SET => 3,
            ],
        ], $response->payload->data[HilosIntegrationsOverviewData::DATA]);
        self::assertSame($entry[PageCatalogConstants::CATALOG_ENTRY_LABEL], $response->payload->data[PageCatalogConstants::WIRE_PAGE_LABEL]);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_INTEGRATIONS, 'label' => 'Integrations'],
        ], $response->payload->data[PageCatalogConstants::WIRE_PAGE_BREADCRUMB]);
        self::assertSame([], $response->payload->windows);
    }
}

abstract class IntegrationsOverviewFanoutHilos extends Hilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_INDEX => [AgentRegistryKey::WORKER => IntegrationsOverviewFanoutIndexAgent::class],
        HilosAgentType::HILOS_DAEMON_COLLECTOR => [AgentRegistryKey::WORKER => DaemonCollectorAgent::class],
    ];

    public const array PAGES = [
        HilosPageConstants::HILOS_INTEGRATIONS => IntegrationsOverviewFanoutPage::class,
        HilosPageConstants::HILOS_INTEGRATIONS_SECRETS => IntegrationsOverviewFanoutSecretsPage::class,
    ];

    public const array PAGE_TABLES = [
        HilosPageConstants::HILOS_INTEGRATIONS_SECRETS => [HilosIntegrationsServiceKeysTable::TABLE => []],
    ];
}

final class IntegrationsOverviewFanoutPage extends AbstractHilosIntegrationsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class IntegrationsOverviewFanoutSecretsPage extends AbstractHilosIntegrationsSecretsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class IntegrationsOverviewFanoutBrowser extends BrowserContext
{
    public bool $admin = true;
    public bool $viewer = false;

    /**
     * @param string $acceptKey Connection being judged
     * @return ConnectionIdentity Current fixture identity
     */
    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return ConnectionIdentity::resolved(1);
    }

    /**
     * @param int $userId Person being judged
     * @return bool Current privilege verdict
     */
    public function isAdmin(int $userId): bool
    {
        return $this->admin;
    }

    /**
     * @param PageAccessLevel $level Access level of the page
     * @param string $acceptKey Subscriber
     * @return bool Current view-mode verdict
     */
    public function isAdminViewModeViewer(PageAccessLevel $level, string $acceptKey): bool
    {
        return $this->viewer;
    }
}

/** Uses WorkerManager's real serving-agent lookup and execution frame without starting its loop. */
final class IntegrationsOverviewFanoutWorker extends WorkerManager
{
    public IntegrationsOverviewFanoutIndexAgent $index;
    public AgentManager $agentManagerForTest;

    /** @return SignalRouter Router bound to this test's topology */
    protected function createSignalRouter(): SignalRouter
    {
        return new IntegrationsOverviewFanoutRouter();
    }

    /** @return AgentManager Holds the index agent without starting the worker loop */
    protected function createAgentManager(): AgentManager
    {
        $this->agentManagerForTest = new IntegrationsOverviewFanoutAgentManager();
        $this->index = new IntegrationsOverviewFanoutIndexAgent();
        $this->agentManagerForTest->addAgent($this->index->getId(), $this->index);

        return $this->agentManagerForTest;
    }

    /**
     * @param AgentInterface $agent Serving library
     * @return PageSignalRouter Real page builder and access verdict
     */
    protected function createPageSignalRouter(AgentInterface $agent): PageSignalRouter
    {
        assert($agent instanceof PageAgentInterface);

        return new PageSignalRouter(new HilosPageFactory($agent, IntegrationsOverviewFanoutHilos::class), new ActionRouteConfig());
    }
}

final class IntegrationsOverviewFanoutIndexAgent extends AbstractHilosIndexAgent
{
    public function tickAt(float $now): void
    {
        $this->watchIntegrationsIfDue($now);
    }
}

final class IntegrationsOverviewFanoutMaster extends DaemonManager
{
    public function __construct(private readonly AgentManagerDaemon $roster)
    {
        parent::__construct();
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new IntegrationsOverviewFanoutRouter();
    }

    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return $this->roster;
    }
}

final class IntegrationsOverviewFanoutRoster extends AgentManagerDaemon
{
    /**
     * @param string $agentType Fixture agent type
     * @param ?string $agentIndex Fixture instance index
     * @return AgentDaemonInterface Proxy used by the real worker start and stop paths
     */
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        return new class extends AbstractAgentDaemon {
            public function requiresMonopolisticProcess(): bool
            {
                return false;
            }
        };
    }

    /**
     * @param string $agentId Already running singleton in the fixture
     * @param WorkerClient $worker Current IPC of the singleton
     */
    public function seat(string $agentId, WorkerClient $worker): void
    {
        $agent = $this->createAgentDaemon($agentId, null);
        $agent->setWorkerClient($worker);
        $this->addAgent($agentId, $agent, $worker->getWorkerIndex(), $worker->isMonopolistic());
        $this->handleAgentStarted(new WorkerAgentStartedDTO($agentId, $agentId));
    }
}

final class IntegrationsOverviewFanoutAgentManager extends AgentManager
{
    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @return AgentInterface A fresh index for the worker's restart request
     */
    protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
    {
        if ($agentType === HilosAgentType::HILOS_INDEX) {
            return new IntegrationsOverviewFanoutIndexAgent();
        }

        throw new AgentCreationFailedException($agentType, $agentIndex);
    }
}

final class IntegrationsOverviewFanoutRouter extends SignalRouter
{
    /** @return class-string<Hilos> Current test facade */
    protected function hilosClass(): string
    {
        return Hilos::appClass();
    }
}

final class IntegrationsOverviewFanoutEnv extends EnvAccessor
{
    /**
     * @param string $key Environment variable being read
     * @return bool|int|string Cluster flag, grace period or empty key value
     */
    public function effectiveValueFor(string $key): mixed
    {
        return match ($key) {
            EnvConstants::CLUSTER_ENABLED->name => true,
            EnvConstants::CLUSTER_FAILOVER_GRACE_MS->name => 8000,
            EnvConstants::CLUSTER_NODE_ID->name => 'local',
            EnvConstants::CLUSTER_NODE_NAME->name => 'Local',
            EnvConstants::CLUSTER_NODE_ROLE->name => NodeRole::Master->value,
            EnvConstants::CLUSTER_LINK_KEEPALIVE_INTERVAL_MS->name,
            EnvConstants::CLUSTER_PEER_PORT->name,
            EnvConstants::CLUSTER_LINK_TIMEOUT_MS->name => parent::effectiveValueFor($key),
            EnvConstants::SOCKET_READ_BUFFER_SIZE->name => 65536,
            // external-boundary: the env accessor returns an empty string for an unset optional key
            default => '',
        };
    }
}

final class IntegrationsOverviewFanoutRt extends RtContext
{
    public const string CONNECTIONS = 'integrationFanoutConnections';

    public function configure(): void
    {
        $this->_stateCollections[self::CONNECTIONS] = IntegrationsOverviewFanoutConnectionStates::init();
        $this->setRepresent(
            self::CONNECTIONS,
            IntegrationsOverviewFanoutConnections::class,
            IntegrationsOverviewFanoutConnectionsActions::class,
            IntegrationsOverviewFanoutConnectionActions::class,
        );
    }
}

final class IntegrationsOverviewFanoutConnectionState extends StateHilosConnection
{
    protected function initOwn(): Generator
    {
        yield new RtWork();
    }

    protected function hydrateOwn(RtRowReader $row): Generator
    {
        yield new RtWork();
    }

    protected function exportOwn(RtRowWriter $out): Generator
    {
        yield new RtWork();
    }

    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }
}

final class IntegrationsOverviewFanoutConnectionStates extends StateHilosConnections
{
    public const string STATE_CLASS = IntegrationsOverviewFanoutConnectionState::class;
}

final class IntegrationsOverviewFanoutConnections extends HilosConnections
{
    protected function createRtItem(RtState $state): HilosConnection
    {
        return new IntegrationsOverviewFanoutConnection($state);
    }
}

final class IntegrationsOverviewFanoutConnection extends HilosConnection
{
}

final class IntegrationsOverviewFanoutConnectionsActions extends HilosConnectionsActions
{
}

final class IntegrationsOverviewFanoutConnectionActions extends HilosConnectionActions
{
}
