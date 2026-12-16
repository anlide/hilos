<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\API\Router\HttpRouteTally;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageRouteParams;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Hilos\DaemonNodeAgent;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\DaemonSection\ClusterDaemonNodeSlot;
use Hilos\DaemonSection\ClusterDaemonNodeView;
use Hilos\DaemonSection\ClusterDaemonPictureMirror;
use Hilos\DaemonSection\DTO\DaemonClusterPicturePortionSignalData;
use Hilos\DaemonSection\DaemonAgentPicture;
use Hilos\DaemonSection\DaemonCronPicture;
use Hilos\DaemonSection\DaemonCronRulePicture;
use Hilos\DaemonSection\DaemonHttpPicture;
use Hilos\DaemonSection\DaemonHttpRoutePicture;
use Hilos\DaemonSection\DaemonNodeStanding;
use Hilos\DaemonSection\DaemonProcessRoster;
use Hilos\DaemonSection\DaemonWorkerPicture;
use Hilos\DaemonSection\LocalNodeEnvironment;
use Hilos\DaemonSection\NodeDaemonPicture;
use Hilos\DaemonSection\NodeEnvironmentKey;
use Hilos\DaemonSection\NodeEnvironmentOrphan;
use Hilos\DaemonSection\NodeEnvironmentReading;
use Hilos\Database\Database;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvResolution;
use Hilos\Environment\EnvSource;
use Hilos\Hilos;
use Hilos\Pages\Daemon\AbstractHilosDaemonAgentsPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonCronPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonEnvMismatchPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonEnvOrphansPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonEnvPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonHttpServerPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonNodeOverviewPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonNodePage;
use Hilos\Pages\Daemon\AbstractHilosDaemonPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonPlacementPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonSectionPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonWebsocketsPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonWorkersPage;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tables\Daemon\HilosDaemonAgentsTable;
use Hilos\Tables\Daemon\HilosDaemonCronTable;
use Hilos\Tables\Daemon\HilosDaemonEnvKeysTable;
use Hilos\Tables\Daemon\HilosDaemonEnvMismatchTable;
use Hilos\Tables\Daemon\HilosDaemonEnvOrphansTable;
use Hilos\Tables\Daemon\HilosDaemonHttpRoutesTable;
use Hilos\Tables\Daemon\HilosDaemonPlacementTable;
use Hilos\Tables\Daemon\HilosDaemonWorkersTable;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Fixtures\WireContractSide;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\Fixtures\LogsRuntimeFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/** The Daemon pages project one reported node into the subscribing admin's scope. */
final class HilosDaemonSubscriptionWireTest extends TestCase
{
    use LogsRuntimeFixture;

    private const string READER = 'daemon-reader';
    private const string NODE = 'node-a';

    /** @return array<string, array{class-string<AbstractHilosDaemonSectionPage>, string, ?string}> Page and its window */
    public static function pages(): array
    {
        return [
            'overview' => [DaemonWireOverview::class, 'page/hilos_daemon.json', null],
            'node' => [DaemonWireNode::class, 'page/hilos_daemon_node.json', null],
            'workers' => [DaemonWireWorkers::class, 'page/hilos_daemon_workers.json', HilosDaemonWorkersTable::TABLE],
            'agents' => [DaemonWireAgents::class, 'page/hilos_daemon_agents.json', HilosDaemonAgentsTable::TABLE],
            'cron' => [DaemonWireCron::class, 'page/hilos_daemon_cron.json', HilosDaemonCronTable::TABLE],
            'placement' => [DaemonWirePlacement::class, 'page/hilos_daemon_placement.json', HilosDaemonPlacementTable::TABLE],
            'http_server' => [DaemonWireHttpServer::class, 'page/hilos_daemon_http_server.json', HilosDaemonHttpRoutesTable::TABLE],
            'websockets' => [DaemonWireWebsockets::class, 'page/hilos_daemon_websockets.json', null],
            'env' => [DaemonWireEnv::class, 'page/hilos_daemon_env.json', HilosDaemonEnvKeysTable::TABLE],
            'env_mismatch' => [DaemonWireEnvMismatch::class, 'page/hilos_daemon_env_mismatch.json', HilosDaemonEnvMismatchTable::TABLE],
            'env_orphans' => [DaemonWireEnvOrphans::class, 'page/hilos_daemon_env_orphans.json', HilosDaemonEnvOrphansTable::TABLE],
        ];
    }

    /**
     * @param class-string<AbstractHilosDaemonSectionPage> $pageClass Subscribed page
     * @param string $file Address of its response
     * @param ?string $tableKey Window reported for this node
     */
    #[DataProvider('pages')]
    public function testSubscription(string $pageClass, string $file, ?string $tableKey): void
    {
        $app = Hilos::appClass();
        $browser = Hilos::$browser;
        $table = Hilos::$table;
        $router = Hilos::$sr;
        $cluster = Hilos::$cluster;
        $env = Hilos::$env;
        $flag = EnvConstants::CLUSTER_ENABLED->name;
        $enabled = getenv($flag);
        $previousReading = LocalNodeEnvironment::reading();
        $configurations = new ReflectionProperty(Database::class, 'configurations');
        $previousConfigs = $configurations->getValue();
        $localEnvironment = is_subclass_of($pageClass, AbstractHilosDaemonEnvPage::class);
        $this->mountLogsRuntime();
        try {
            $configurations->setValue(null, []);
            Hilos::$env = new EnvAccessor();
            putenv($flag . '=true');
            Hilos::$cluster = new ClusterContext();
            Hilos::$table = new DaemonWireTables();
            Hilos::$table->configure();
            Hilos::$sr = null;
            $this->publishLogNode(self::NODE, 'Atlas');
            $fixture = isset(DaemonWireApp::PAGES[$pageClass::PAGE]) ? DaemonWireApp::class : DaemonDiagnosticsWireApp::class;
            $fixture::initBrowser(new IdentityTestBrowser(userId: 7, admin: true));
            $this->reportNode($pageClass);
            if ($localEnvironment) {
                $agent = new DaemonNodeAgent();
                $reading = self::environment(self::NODE);
                new ReflectionProperty(DaemonNodeAgent::class, 'environment')->setValue($agent, $reading);
                LocalNodeEnvironment::hold($reading);
            } else {
                $agent = $this->createStub(PageAgentInterface::class);
                $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_DAEMON));
            }
            Hilos::$sr = new class extends SignalRouter {
                protected function hilosClass(): string
                {
                    return Hilos::appClass();
                }
            };
            $nodePage = is_subclass_of($pageClass, AbstractHilosDaemonNodePage::class);
            $params = $nodePage ? [HilosPageRouteParams::HILOS_DAEMON_NODE_ID => self::NODE] : [];
            $request = new WebSocketPageSubscribeSignalDTO(self::READER, $pageClass::PAGE, $params, tableWindows: $tableKey === null
                ? [] : [$tableKey => new TableWindowDescriptorDTO(filter: $nodePage ? ['node' => self::NODE] : [], limit: 7)]);
            Hilos::$sr->subscribeToPage($pageClass::PAGE, $request);
            Hilos::$sr->reportTableWindows(self::READER, $request->tableWindows);
            (new $pageClass($agent))->onSubscribe(self::READER, new PageRouteParams($params));

            $signal = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($signal);
            self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $signal->signalName->getName());
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertSame(self::READER, $signal->data->targetAcceptKey);
            $text = WireContractServer::frame($signal);
            WireContract::read($file)->prove([
                'admin' => static function (WireContractCase $case) use ($text): void {
                    self::assertSame(WireContractSide::Server, $case->from);
                    $case->assertSent($text);
                },
            ]);
        } finally {
            ClusterDaemonPictureMirror::removeViewer(self::READER);
            ClusterDaemonPictureMirror::forgetPicture();
            if (!$localEnvironment) {
                $pageClass::onPictureForgotten();
            }
            LocalNodeEnvironment::forget(self::NODE);
            if ($previousReading !== null) {
                LocalNodeEnvironment::hold($previousReading);
            }
            $configurations->setValue(null, $previousConfigs);
            Hilos::$table = $table;
            Hilos::$sr = $router;
            Hilos::$cluster = $cluster;
            Hilos::$env = $env;
            putenv($enabled === false ? $flag : $flag . '=' . $enabled);
            $app::initBrowser($browser);
            if ($browser === null) {
                Hilos::resetBrowser();
            }
            $this->restoreLogsRuntime();
        }
    }

    /** @param class-string<AbstractHilosDaemonSectionPage> $pageClass Page whose reported section is under test */
    private function reportNode(string $pageClass): void
    {
        $agent = new DaemonAgentPicture('room:12', DaemonAgentPicture::SCOPE_CLUSTER, DaemonAgentPicture::PLACEMENT_POLICY);
        $worker = new DaemonWorkerPicture(2, WorkerConstants::TYPE_REGULAR, 4321, 8192, [$agent]);
        $cron = new DaemonCronRulePicture(null, 'cleanup', '*/5 * * * *', null, 300000);
        $picture = new NodeDaemonPicture(self::NODE, NodeRole::Master, 10800,
            new DaemonProcessRoster([$worker], [], 0), new DaemonCronPicture(null, [$cron]));
        $peers = [];
        if ($pageClass === DaemonWireHttpServer::class) {
            $picture = $picture->withHttp(new DaemonHttpPicture('localhost', 8080, 3600, [
                new DaemonHttpRoutePicture('GET', '/status', null, new HttpRouteTally(8, 1, 2, 1200)),
            ], new HttpRouteTally(3, 0, 0, 15)));
        } elseif ($pageClass === DaemonWireWebsockets::class) {
            $picture = $picture->withStanding(new DaemonNodeStanding(3, 5, true, null, null));
        } elseif ($pageClass === DaemonWireEnvMismatch::class) {
            $identity = NodeIdentity::of(self::NODE, 'Atlas', NodeRole::Master, []);
            new ReflectionProperty(ClusterContext::class, 'identity')->setValue(Hilos::$cluster, $identity);
            $picture = $picture->withEnvironment(new NodeEnvironmentReading(self::NODE, 100, [], [])->summary());
            $peer = new NodeDaemonPicture('node-b', NodeRole::Slave, 10800,
                environment: self::environment('node-b')->summary());
            $peers[] = new ClusterDaemonNodeView('node-b', true, new ClusterDaemonNodeSlot('node-b', $peer, 10800), 'Boreal');
        }
        ClusterDaemonPictureMirror::applyPortion(new DaemonClusterPicturePortionSignalData(true, [
            new ClusterDaemonNodeView(self::NODE, true, new ClusterDaemonNodeSlot(self::NODE, $picture, 10800), 'Atlas'),
            ...$peers,
        ]));
    }

    /** @param string $nodeId Node reporting the environment key and its misspelled neighbor */
    private static function environment(string $nodeId): NodeEnvironmentReading
    {
        return new NodeEnvironmentReading($nodeId, 100, [
            new NodeEnvironmentKey('REGION', 'string', required: true, declaredByFramework: false,
                sensitive: false, perNode: false, adminViewVisible: true,
                process: new EnvResolution(EnvSource::ENV_FILE, 'west'), disk: null),
        ], [new NodeEnvironmentOrphan('REGIN', 'west')]);
    }
}

final class DaemonWireOverview extends AbstractHilosDaemonPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_DAEMON;
}

final class DaemonWireNode extends AbstractHilosDaemonNodeOverviewPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_DAEMON;
}

final class DaemonWireWorkers extends AbstractHilosDaemonWorkersPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_DAEMON;
}

final class DaemonWireAgents extends AbstractHilosDaemonAgentsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_DAEMON;
}

final class DaemonWireCron extends AbstractHilosDaemonCronPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_DAEMON;
}

final class DaemonWirePlacement extends AbstractHilosDaemonPlacementPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_DAEMON;
}

final class DaemonWireHttpServer extends AbstractHilosDaemonHttpServerPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_DAEMON;
}

final class DaemonWireWebsockets extends AbstractHilosDaemonWebsocketsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_DAEMON;
}

final class DaemonWireEnv extends AbstractHilosDaemonEnvPage
{
}

final class DaemonWireEnvMismatch extends AbstractHilosDaemonEnvMismatchPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_DAEMON;
}

final class DaemonWireEnvOrphans extends AbstractHilosDaemonEnvOrphansPage
{
}

abstract class DaemonWireApp extends Hilos
{
    public const array PAGES = [
        DaemonWireOverview::PAGE => DaemonWireOverview::class,
        DaemonWireNode::PAGE => DaemonWireNode::class,
        DaemonWireWorkers::PAGE => DaemonWireWorkers::class,
        DaemonWireAgents::PAGE => DaemonWireAgents::class,
        DaemonWireCron::PAGE => DaemonWireCron::class,
    ];

    public const array PAGE_TABLES = [
        DaemonWireWorkers::PAGE => [HilosDaemonWorkersTable::TABLE => []],
        DaemonWireAgents::PAGE => [HilosDaemonAgentsTable::TABLE => []],
        DaemonWireCron::PAGE => [HilosDaemonCronTable::TABLE => []],
    ];
}

/** Diagnostics activation with a policy-placed indexed agent. */
abstract class DaemonDiagnosticsWireApp extends Hilos
{
    public const array AGENTS = [
        'room' => [AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY, AgentRegistryKey::INDEXED => true],
    ];

    public const array PAGES = [
        DaemonWireOverview::PAGE => DaemonWireOverview::class,
        DaemonWireNode::PAGE => DaemonWireNode::class,
        DaemonWirePlacement::PAGE => DaemonWirePlacement::class,
        DaemonWireHttpServer::PAGE => DaemonWireHttpServer::class,
        DaemonWireWebsockets::PAGE => DaemonWireWebsockets::class,
        DaemonWireEnv::PAGE => DaemonWireEnv::class,
        DaemonWireEnvMismatch::PAGE => DaemonWireEnvMismatch::class,
        DaemonWireEnvOrphans::PAGE => DaemonWireEnvOrphans::class,
    ];

    public const array PAGE_TABLES = [
        DaemonWirePlacement::PAGE => [HilosDaemonPlacementTable::TABLE => []],
        DaemonWireHttpServer::PAGE => [HilosDaemonHttpRoutesTable::TABLE => []],
        DaemonWireEnv::PAGE => [HilosDaemonEnvKeysTable::TABLE => []],
        DaemonWireEnvMismatch::PAGE => [HilosDaemonEnvMismatchTable::TABLE => []],
        DaemonWireEnvOrphans::PAGE => [HilosDaemonEnvOrphansTable::TABLE => []],
    ];
}

final class DaemonWireTables extends TableContext
{
    public function configure(): void
    {
        $this->register(HilosDaemonWorkersTable::TABLE, new HilosDaemonWorkersTable());
        $this->register(HilosDaemonAgentsTable::TABLE, new HilosDaemonAgentsTable());
        $this->register(HilosDaemonCronTable::TABLE, new HilosDaemonCronTable());
        $this->register(HilosDaemonPlacementTable::TABLE, new HilosDaemonPlacementTable());
        $this->register(HilosDaemonHttpRoutesTable::TABLE, new HilosDaemonHttpRoutesTable());
        $this->register(HilosDaemonEnvKeysTable::TABLE, new HilosDaemonEnvKeysTable());
        $this->register(HilosDaemonEnvMismatchTable::TABLE, new HilosDaemonEnvMismatchTable());
        $this->register(HilosDaemonEnvOrphansTable::TABLE, new HilosDaemonEnvOrphansTable());
    }
}
