<?php

declare(strict_types=1);

namespace Demo\RobloxGameServer\Tests\Unit;

use Hilos\Users\DTO\UserIdentityAddDoneSignalData;
use Hilos\Users\DTO\UserIdentityAddSignalData;
use Demo\RobloxGameServer\Agents\Hilos\DemoHilosAnalyticsAgent;
use Demo\RobloxGameServer\Agents\Hilos\DemoHilosChangeLogAgent;
use Demo\RobloxGameServer\Agents\Hilos\DemoHilosChangeLogArchiverAgent;
use Demo\RobloxGameServer\Agents\Hilos\DemoHilosDaemonAgent;
use Demo\RobloxGameServer\Agents\Hilos\DemoHilosLogsAgent;
use Demo\RobloxGameServer\Browser\Data\SelfConnectionBrowserData;
use Demo\RobloxGameServer\Browser\List\ProfileSessionsBrowserList;
use Demo\RobloxGameServer\Browser\RobloxGameServerBrowserContext;
use Demo\RobloxGameServer\Browser\RobloxGameServerBrowserRef;
use Demo\RobloxGameServer\Browser\RobloxGameServerBrowserSource;
use Demo\RobloxGameServer\Constants\AgentType;
use Demo\RobloxGameServer\Constants\PageConstants;
use Demo\RobloxGameServer\Core\Agent\Daemon\Hilos\DemoHilosAnalyticsAgentDaemon;
use Demo\RobloxGameServer\Core\Agent\Daemon\Hilos\DemoHilosChangeLogAgentDaemon;
use Demo\RobloxGameServer\Core\Agent\Daemon\Hilos\DemoHilosChangeLogArchiverAgentDaemon;
use Demo\RobloxGameServer\Core\Agent\Daemon\Hilos\DemoHilosDaemonAgentDaemon;
use Demo\RobloxGameServer\Core\Agent\Daemon\Hilos\DemoHilosLogsAgentDaemon;
use Demo\RobloxGameServer\Database\Pages\PageCatalog;
use Demo\RobloxGameServer\Database\RobloxGameServerDbContext;
use Demo\RobloxGameServer\Database\Settings\RobloxGameServerSettingsCatalog;
use Demo\RobloxGameServer\Hilos;
use Demo\RobloxGameServer\Pages\Hilos\AnalyticsPage;
use Demo\RobloxGameServer\Pages\Hilos\Backup\BackupPage;
use Demo\RobloxGameServer\Pages\Hilos\Contacts\ContactsPage;
use Demo\RobloxGameServer\Pages\Hilos\ChangeLog\ChangeLogArchivePage;
use Demo\RobloxGameServer\Pages\Hilos\ChangeLog\ChangeLogDashboardPage;
use Demo\RobloxGameServer\Pages\Hilos\ChangeLog\ChangeLogFeedPage;
use Demo\RobloxGameServer\Pages\Hilos\ChangeLog\ChangeLogNoisyPage;
use Demo\RobloxGameServer\Pages\Hilos\ChangeLog\ChangeLogTableColumnsPage;
use Demo\RobloxGameServer\Pages\Hilos\ChangeLog\ChangeLogTableHistoryPage;
use Demo\RobloxGameServer\Pages\Hilos\ChangeLog\ChangeLogTablePage;
use Demo\RobloxGameServer\Pages\Hilos\ChangeLog\ChangeLogTablesPage;
use Demo\RobloxGameServer\Pages\Hilos\ChangeLog\ChangeLogTableTriggersPage;
use Demo\RobloxGameServer\Pages\Hilos\Daemon\DaemonAgentsPage;
use Demo\RobloxGameServer\Pages\Hilos\Daemon\DaemonCronPage;
use Demo\RobloxGameServer\Pages\Hilos\Daemon\DaemonEnvMismatchPage;
use Demo\RobloxGameServer\Pages\Hilos\Daemon\DaemonEnvOrphansPage;
use Demo\RobloxGameServer\Pages\Hilos\Daemon\DaemonEnvPage;
use Demo\RobloxGameServer\Pages\Hilos\Daemon\DaemonHttpServerPage;
use Demo\RobloxGameServer\Pages\Hilos\Daemon\DaemonNodePage;
use Demo\RobloxGameServer\Pages\Hilos\Daemon\DaemonPage;
use Demo\RobloxGameServer\Pages\Hilos\Daemon\DaemonPlacementPage;
use Demo\RobloxGameServer\Pages\Hilos\Daemon\DaemonWebsocketsPage;
use Demo\RobloxGameServer\Pages\Hilos\Daemon\DaemonWorkersPage;
use Demo\RobloxGameServer\Pages\Hilos\Logs\LogsKeysPage;
use Demo\RobloxGameServer\Pages\Hilos\Logs\LogsOverviewPage;
use Demo\RobloxGameServer\Pages\Hilos\Logs\LogsRotationsPage;
use Demo\RobloxGameServer\Pages\Hilos\Logs\LogsSettingsPage;
use Demo\RobloxGameServer\Pages\Hilos\Logs\LogsViewPage;
use Demo\RobloxGameServer\Pages\Hilos\Logs\LogsWorkersPage;
use Demo\RobloxGameServer\Pages\Hilos\Maintenance\MaintenanceCirclePage;
use Demo\RobloxGameServer\Pages\Hilos\Maintenance\MaintenanceNodesPage;
use Demo\RobloxGameServer\Pages\Hilos\Maintenance\MaintenancePage;
use Demo\RobloxGameServer\Pages\Hilos\Maintenance\MaintenanceWordsPage;
use Demo\RobloxGameServer\Pages\Hilos\Moderation\ModerationKindPage;
use Demo\RobloxGameServer\Pages\Hilos\Moderation\ModerationKindRulesPage;
use Demo\RobloxGameServer\Pages\Hilos\Moderation\ModerationPage;
use Demo\RobloxGameServer\Pages\Hilos\ProfileDataPage;
use Demo\RobloxGameServer\Pages\Hilos\ProfileNotificationsPage;
use Demo\RobloxGameServer\Pages\Hilos\ProfilePage;
use Demo\RobloxGameServer\Pages\Hilos\ProfileSessionsPage;
use Demo\RobloxGameServer\Pages\Hilos\PublicContactsPage;
use Demo\RobloxGameServer\Pages\Hilos\Users\UserPage;
use Demo\RobloxGameServer\Pages\Hilos\Users\UserSessionsPage;
use Demo\RobloxGameServer\Pages\MainPage;
use Demo\RobloxGameServer\Runtime\State\Item\Connection;
use Demo\RobloxGameServer\Runtime\View\Context\RobloxGameServerRtContext;
use Demo\RobloxGameServer\Tables\RobloxGameServerTableContext;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Agent\BackupAgentDaemon;
use Hilos\Cluster\Probe\ClusterProbe;
use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\DTO\ContactsTestBlockClearCommandData;
use Hilos\Contacts\DTO\ContactsTestBlockCreateCommandData;
use Hilos\Contacts\DTO\ContactsTestContactClearCommandData;
use Hilos\Contacts\DTO\ContactsTestContactCreateCommandData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockDeleteActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockMoveActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockUpdateActionDTO;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\TopologyAgentFactory;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Daemon\DaemonCollectorAgentDaemon;
use Hilos\Core\Agent\Daemon\DaemonNodeAgentDaemon;
use Hilos\Core\Agent\Hilos\DaemonCollectorAgent;
use Hilos\Core\Agent\Hilos\DaemonNodeAgent;
use Hilos\Core\Analytics\AnalyticsJournalAgent;
use Hilos\Core\Analytics\AnalyticsJournalAgentDaemon;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Analytics\AnalyticsVisitsAgentDaemon;
use Hilos\Core\Analytics\AnalyticsWriterAgent;
use Hilos\Core\Analytics\AnalyticsWriterAgentDaemon;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Browser\Config\BrowserDataConfigKey;
use Hilos\Core\Browser\Config\BrowserDataFieldKey;
use Hilos\Core\Browser\Config\BrowserListConfigKey;
use Hilos\Core\Browser\Config\BrowserListFieldKey;
use Hilos\Core\Browser\Config\BrowserParamKey;
use Hilos\Core\Browser\Config\BrowserParamType;
use Hilos\Core\Browser\Config\BrowserRefKey;
use Hilos\Core\Browser\Config\BrowserRefType;
use Hilos\Core\Browser\Config\BrowserRuntimeParam;
use Hilos\Core\Browser\Config\BrowserSourceKey;
use Hilos\Core\Browser\Config\BrowserSourceType;
use Hilos\Core\CLI\CliManager;
use Hilos\Core\Feature\Definition\ContactsFeature;
use Hilos\Core\Feature\FeatureRegistry;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Group\AbstractGroup;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Table\Definition\TableDefinition;
use Hilos\DaemonSection\DTO\DaemonPictureWatchSignalData;
use Hilos\DaemonSection\DTO\IntegrationsEnvPortionSignalData;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Database;
use Hilos\Database\Entity\Item\Contact;
use Hilos\Database\Entity\Item\ContactBlock;
use Hilos\Database\Migration\FrameworkMigrationStartupGuard;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\Object\Item\Session;
use Hilos\Database\Object\Item\User;
use Hilos\Database\Pages\HilosPageCatalog;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Schema\FrameworkExtensionGuard;
use Hilos\HilosException;
use Hilos\Moderation\Library\ModerationRulesLibraryAgent;
use Hilos\Moderation\Library\ModerationRulesLibraryAgentDaemon;
use Hilos\Moderation\ModerationAgent;
use Hilos\Moderation\ModerationAgentDaemon;
use Hilos\Moderation\ModerationSettingsCatalog;
use Hilos\Notification\Delivery\DTO\NotificationDeliveryRetrySignalData;
use Hilos\Pages\Maintenance\DTO\MaintenanceCircleAddActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceCircleRemoveActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceDisableActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceEnableActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenancePassActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceRestoreCloseActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceRestoreOpenActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceRestorePassActionDTO;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;
use Hilos\Pages\Contacts\AbstractHilosPublicContactsPage;
use Hilos\Pages\Contacts\DTO\HilosContactAddActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockAddActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsContactDeleteActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsContactMoveActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsContactUpdateActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsContactVisibilitySetActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsIntroLineUpdateActionDTO;
use Hilos\Pages\Contacts\HilosAdminContactsBrowserList;
use Hilos\Pages\Contacts\HilosContactBlocksBrowserList;
use Hilos\Pages\Contacts\HilosPublicContactsBrowserList;
use Hilos\Pages\Profile\HilosProfileIdentitiesBrowserList;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogRetentionSetActionDTO;
use Hilos\Tables\Analytics\HilosAnalyticsActionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionsTable;
use Hilos\Tables\Backup\HilosBackupHistoryTable;
use Hilos\Tables\ChangeLog\HilosChangeLogFeedTable;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTable;
use Hilos\Tables\ChangeLog\HilosChangeLogBatchesTable;
use Hilos\Tables\ChangeLog\HilosChangeLogNoisyColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTableColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTablesTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTableTriggersTable;
use Hilos\Tables\Daemon\HilosDaemonAgentsTable;
use Hilos\Tables\Daemon\HilosDaemonCronTable;
use Hilos\Tables\Daemon\HilosDaemonEnvKeysTable;
use Hilos\Tables\Daemon\HilosDaemonEnvMismatchTable;
use Hilos\Tables\Daemon\HilosDaemonEnvOrphansTable;
use Hilos\Tables\Daemon\HilosDaemonHttpRoutesTable;
use Hilos\Tables\Daemon\HilosDaemonPlacementTable;
use Hilos\Tables\Daemon\HilosDaemonWorkersTable;
use Hilos\Tables\Logs\HilosLogKeysTable;
use Hilos\Tables\Logs\HilosLogNodesTable;
use Hilos\Tables\Logs\HilosLogRotationsTable;
use Hilos\Tables\Logs\HilosLogWorkersTable;
use Hilos\Tables\Moderation\HilosModerationKindsTable;
use Hilos\Tables\Moderation\HilosModerationRulesTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceNodesTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceWordsTable;
use Hilos\Tables\ProtectedMode\HilosVerifierCircleTable;
use Hilos\Tables\Users\HilosUserDetailBrowserTable;
use Hilos\Tables\Users\HilosUserPhotoBrowserTable;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Users\DTO\UserPushReleaseDoneSignalData;
use Hilos\Users\DTO\UserPushReleaseSignalData;
use Hilos\Users\DTO\UserPushSubscribeSignalData;
use Hilos\Users\DTO\UserSecondFactorTrustRestrictSignalData;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/** Database-free guards for the Roblox Game Server registries and their framework feature requirements. */
final class RobloxGameServerTopologyRegistryTest extends TestCase
{
    public function testIdentityAdditionIsDeliveredToTheDeclaredOwnerAndCaller(): void
    {
        self::assertSame(HilosAgentType::HILOS_USER, Hilos::getAgentSignalRoutes()[HilosSignalConstants::HILOS_USER_IDENTITY_ADD]);
        self::assertSame(UserIdentityAddSignalData::userId, Hilos::getAgentSignalIndexFields()[HilosSignalConstants::HILOS_USER_IDENTITY_ADD]);
        self::assertSame(UserIdentityAddSignalData::class, Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::HILOS_USER_IDENTITY_ADD]);
        self::assertSame(
            HilosAgentType::HILOS_USERS_LIBRARY,
            Hilos::getAgentSignalRoutes()[HilosSignalConstants::HILOS_USER_IDENTITY_ADD_DONE],
        );
        self::assertSame(
            UserIdentityAddDoneSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::HILOS_USER_IDENTITY_ADD_DONE],
        );
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_USER_IDENTITY_ADD_DONE, Hilos::getAgentSignalIndexFields());
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_OAUTH_IDENTITY_ADD_DONE, Hilos::getAgentSignalRoutes());
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_OAUTH_AGENTS_GONE, Hilos::getAgentSignalRoutes());
        self::assertSame(HilosAgentType::HILOS_SESSIONS_LIBRARY, Hilos::getAgentSignalRoutes()[HilosSignalConstants::HILOS_AGENTS_GONE]);
    }

    /** Every page key names a concrete page with that same declared identity. */
    public function testPageRegistryEntriesAreConcreteAndConsistent(): void
    {
        self::assertNotEmpty(Hilos::PAGES);
        foreach (Hilos::PAGES as $page => $pageClass) {
            self::assertTrue(is_subclass_of($pageClass, AbstractPage::class));
            self::assertTrue(new ReflectionClass($pageClass)->isInstantiable());
            self::assertSame($page, $pageClass::PAGE);
        }
    }

    /** Derived subscription routes retain the whole page registry. */
    public function testComputedPageRoutesCoverEveryRegisteredPage(): void
    {
        self::assertSame(array_keys(Hilos::PAGES), array_keys(Hilos::getPageRoutes()));
    }

    /** Every group key names a concrete group with that same declared identity. */
    public function testGroupRegistryEntriesAreConcreteAndConsistent(): void
    {
        self::assertNotEmpty(Hilos::GROUPS);
        foreach (Hilos::GROUPS as $group => $groupClass) {
            self::assertTrue(is_subclass_of($groupClass, AbstractGroup::class));
            self::assertTrue(new ReflectionClass($groupClass)->isInstantiable());
            self::assertSame($group, $groupClass::GROUP);
        }
    }

    /** Page and group subscriptions can reach a registered owner. */
    public function testSubscriptionOwnersAreDeclaredAndRegistered(): void
    {
        $pageRoutes = Hilos::getPageRoutes();
        foreach (Hilos::PAGES as $page => $pageClass) {
            self::assertNotSame('', $pageClass::SUBSCRIPTION_AGENT_TYPE, "{$page} must declare a subscription owner");
            self::assertSame($pageClass::SUBSCRIPTION_AGENT_TYPE, $pageRoutes[$page]);
            self::assertArrayHasKey($pageRoutes[$page], Hilos::AGENTS);
        }
        foreach (Hilos::GROUPS as $group => $groupClass) {
            self::assertNotSame('', $groupClass::SUBSCRIPTION_AGENT_TYPE, "{$group} must declare a subscription owner");
            self::assertArrayHasKey($groupClass::SUBSCRIPTION_AGENT_TYPE, Hilos::AGENTS);
        }
    }

    /** Worker and daemon entries are concrete and agree with the worker's agent type. */
    public function testAgentRegistryEntriesAreConcreteAndConsistent(): void
    {
        self::assertNotEmpty(Hilos::AGENTS);
        foreach (Hilos::AGENTS as $agentType => $entry) {
            $workerClass = AgentRegistry::workerClass($entry);
            $daemonClass = AgentRegistry::daemonClass($entry);

            self::assertIsString($workerClass);
            self::assertIsString($daemonClass);
            self::assertTrue(is_subclass_of($workerClass, AbstractAgent::class));
            self::assertTrue(is_subclass_of($daemonClass, AbstractAgentDaemon::class));
            self::assertTrue(new ReflectionClass($workerClass)->isInstantiable());
            self::assertTrue(new ReflectionClass($daemonClass)->isInstantiable());
            self::assertSame($agentType, $workerClass::AGENT_TYPE);
        }
    }

    public function testVisitsRunInOnePolicyPlacedWorker(): void
    {
        $type = HilosAgentType::HILOS_ANALYTICS_VISITS;
        self::assertSame([
            AgentRegistryKey::WORKER => AnalyticsVisitsAgent::class,
            AgentRegistryKey::DAEMON => AnalyticsVisitsAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::CLUSTER,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ], Hilos::AGENTS[$type]);
        self::assertInstanceOf(AnalyticsVisitsAgent::class, TopologyAgentFactory::createWorker(Hilos::class, $type, null));
        $daemon = TopologyAgentFactory::createDaemon(Hilos::class, $type, null);
        self::assertInstanceOf(AnalyticsVisitsAgentDaemon::class, $daemon);
        self::assertTrue($daemon->requiresMonopolisticProcess());
        self::assertSame($type, Hilos::getAgentSignalRoutes()[HilosSignalConstants::ANALYTICS_VISITS_CHANGED]);
    }

    /** The cluster stand uses the framework's complete probe registrations. */
    public function testTheClusterProbesAreListedAsTheFrameworkWroteThem(): void
    {
        // The rows are the framework's records, not this demo's copies of them: the flags every
        // cluster scenario stands on are pinned once, in the framework's own registry test.
        foreach ([
            HilosAgentType::HILOS_PROBE_FLEET,
            HilosAgentType::HILOS_PROBE_DB,
            HilosAgentType::HILOS_PROBE_PINNED,
        ] as $agentType) {
            self::assertSame(ClusterProbe::AGENTS[$agentType], Hilos::AGENTS[$agentType], "{$agentType} is listed as the framework wrote it");
        }
    }

    /** Server tables are concrete; browser tables, lists and data retain their declared keys. */
    public function testTableAndListRegistryEntriesAreConcreteAndConsistent(): void
    {
        self::assertNotEmpty(Hilos::TABLES);
        foreach (Hilos::TABLES as $table => $tableClass) {
            self::assertTrue(is_subclass_of($tableClass, TableDefinition::class));
            self::assertTrue(new ReflectionClass($tableClass)->isInstantiable());
            self::assertIsString($table);
        }
        foreach (Hilos::BROWSER_TABLES as $table => $tableClass) {
            self::assertTrue(new ReflectionClass($tableClass)->isInstantiable());
            self::assertSame($table, $tableClass::TABLE);
        }
        foreach (Hilos::BROWSER_LISTS as $list => $listClass) {
            self::assertTrue(new ReflectionClass($listClass)->isInstantiable());
            self::assertSame($list, $listClass::LIST);
        }
        foreach (Hilos::BROWSER_DATA as $data => $dataClass) {
            self::assertTrue(new ReflectionClass($dataClass)->isInstantiable());
            self::assertSame($data, $dataClass::DATA);
        }
    }

    /** The project entry page belongs to its own agent type. */
    public function testMainPageIsOwnedByTheAppAgent(): void
    {
        self::assertSame('main', MainPage::PAGE);
        self::assertSame(MainPage::class, Hilos::PAGES[MainPage::PAGE]);
        self::assertSame('roblox_game_server', AgentType::ROBLOX_GAME_SERVER);
        self::assertSame(AgentType::ROBLOX_GAME_SERVER, Hilos::getPageRoutes()[MainPage::PAGE]);
    }

    /** Profile sections go to their person's agent and carry identities; the root and sessions page also carry their own connection. */
    public function testProfileCarriersAreRegisteredAndBoundToTheirConsumers(): void
    {
        self::assertSame(SelfConnectionBrowserData::class, Hilos::BROWSER_DATA[SelfConnectionBrowserData::DATA]);
        self::assertSame([ProfilePage::PAGE, ProfileSessionsPage::PAGE], array_keys(Hilos::PAGE_DATA));
        foreach ([ProfilePage::PAGE, ProfileSessionsPage::PAGE] as $page) {
            self::assertSame(
                SelfConnectionBrowserData::BINDING,
                Hilos::PAGE_DATA[$page][SelfConnectionBrowserData::DATA],
            );
        }
        $routes = Hilos::getPageAgentIndexRoutes();
        foreach ([ProfilePage::class, ProfileNotificationsPage::class, ProfileSessionsPage::class, ProfileDataPage::class] as $pageClass) {
            self::assertSame($pageClass, Hilos::PAGES[$pageClass::PAGE]);
            self::assertSame(HilosAgentType::HILOS_USER, Hilos::getPageRoutes()[$pageClass::PAGE]);
            self::assertSame('session_user', $routes[$pageClass::PAGE]->source->value);
            self::assertNull($routes[$pageClass::PAGE]->param);
            self::assertSame(HilosAgentType::HILOS_USERS_LIBRARY, $routes[$pageClass::PAGE]->fallbackAgentType);
            self::assertSame(
                HilosProfileIdentitiesBrowserList::BINDING,
                Hilos::PAGE_LISTS[$pageClass::PAGE][HilosProfileIdentitiesBrowserList::LIST],
            );
        }

        $browser = new RobloxGameServerBrowserContext();
        $browser->bindHilosFacade(Hilos::class);
        self::assertContains(RobloxGameServerDbContext::users, $browser->dbSourceKeysOfPage(ProfilePage::PAGE));
        self::assertSame([RobloxGameServerRtContext::connections], $browser->rtSourceKeysOfPage(ProfilePage::PAGE));
        self::assertContains(RobloxGameServerDbContext::sessions, $browser->dbSourceKeysOfPage(ProfileSessionsPage::PAGE));
        self::assertSame([RobloxGameServerRtContext::connections], $browser->rtSourceKeysOfPage(ProfileSessionsPage::PAGE));
        self::assertContains(RobloxGameServerDbContext::identities, $browser->dbSourceKeysOfPage(ProfileDataPage::PAGE));
        self::assertContains(RobloxGameServerDbContext::passkeyCredentials, $browser->dbSourceKeysOfPage(ProfileDataPage::PAGE));
        self::assertSame([RobloxGameServerRtContext::connections], $browser->rtSourceKeysOfPage(ProfileDataPage::PAGE));
        self::assertContains(HilosDbContext::dataExports, ProfileDataPage::READS_DB);
        self::assertSame(PageAccessLevel::AUTHENTICATED, ProfileDataPage::ACCESS_LEVEL);
        self::assertSame([HilosProfileIdentitiesBrowserList::class], ProfileDataPage::REQUIRED_LISTS);
        self::assertContains(RobloxGameServerDbContext::sessions, ProfileSessionsPage::READS_DB);
        self::assertSame([
            HilosProfileIdentitiesBrowserList::class,
            ProfileSessionsBrowserList::class,
        ], ProfileSessionsPage::REQUIRED_LISTS);
        self::assertSame(ProfileSessionsBrowserList::class, Hilos::BROWSER_LISTS[ProfileSessionsBrowserList::LIST]);
        self::assertSame([
            HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING,
            ProfileSessionsBrowserList::LIST => ProfileSessionsBrowserList::BINDING,
        ], Hilos::PAGE_LISTS[ProfileSessionsPage::PAGE]);
        self::assertSame([
            BrowserSourceKey::TYPE => BrowserSourceType::DB,
            BrowserSourceKey::KEY => RobloxGameServerDbContext::sessions,
        ], RobloxGameServerBrowserSource::DB_SESSIONS);
        self::assertSame([
            RobloxGameServerBrowserSource::RT_CONNECTIONS,
            RobloxGameServerBrowserSource::DB_SESSIONS,
        ], ProfileSessionsBrowserList::BROWSER[BrowserListConfigKey::SOURCES]);
        self::assertSame([
            BrowserParamKey::PARAMS => [BrowserRuntimeParam::ACCEPT_KEY => RobloxGameServerBrowserRef::ACCEPT_KEY],
        ], ProfileSessionsBrowserList::BINDING);
        self::assertSame([
            BrowserRuntimeParam::ACCEPT_KEY => [
                BrowserParamKey::TYPE => BrowserParamType::STRING,
                BrowserParamKey::REQUIRED => true,
            ],
        ], ProfileSessionsBrowserList::BROWSER[BrowserListConfigKey::PARAMS]);
        $items = ProfileSessionsBrowserList::BROWSER[BrowserListConfigKey::ITEMS];
        self::assertSame(
            [Connection::acceptKey => RobloxGameServerBrowserRef::TABLE_ACCEPT_KEY],
            $items[0][BrowserListFieldKey::WHERE],
        );
        self::assertSame([Session::userId => Connection::userId], $items[1][BrowserListFieldKey::VIA]);
        self::assertSame([Connection::userId => Connection::userId], $items[2][BrowserListFieldKey::VIA]);
        self::assertTrue($items[1][BrowserListFieldKey::MANY]);
        self::assertTrue($items[2][BrowserListFieldKey::MANY]);
        self::assertSame([
            [Connection::userId],
            [Session::id, Session::userId, Session::deviceName, Session::browserTimeZone,
                Session::createdAt, Session::lastSeenAt, Session::expiresAt, Session::impersonatorUserId],
            [Connection::acceptKey, Connection::sessionId, Connection::connectedAt],
        ], array_column($items, BrowserListFieldKey::FIELDS));
        self::assertSame([Connection::userId], $items[0][BrowserListFieldKey::TRIGGERS]);
        self::assertSame(
            [Connection::userId, Connection::sessionId, Connection::connectedAt],
            $items[2][BrowserListFieldKey::TRIGGERS],
        );
    }

    /** The current connection resolves the person from the server's accept key and selects only safe fields. */
    public function testSelfConnectionIsSelfAnchoredAndSelectsOnlyBrowserSafeFields(): void
    {
        self::assertSame([BrowserRefKey::TYPE => BrowserRefType::ACCEPT_KEY], RobloxGameServerBrowserRef::ACCEPT_KEY);
        self::assertSame([
            BrowserRefKey::TYPE => BrowserRefType::TABLE_PARAM,
            BrowserRefKey::KEY => BrowserRuntimeParam::ACCEPT_KEY,
        ], RobloxGameServerBrowserRef::TABLE_ACCEPT_KEY);
        self::assertSame([
            BrowserParamKey::PARAMS => [BrowserRuntimeParam::ACCEPT_KEY => RobloxGameServerBrowserRef::ACCEPT_KEY],
        ], SelfConnectionBrowserData::BINDING);

        $selfRows = SelfConnectionBrowserData::BROWSER[BrowserDataConfigKey::ROWS];
        self::assertSame(
            [Connection::acceptKey => RobloxGameServerBrowserRef::TABLE_ACCEPT_KEY],
            $selfRows[0][BrowserDataFieldKey::WHERE],
        );
        self::assertSame([User::id => Connection::userId], $selfRows[1][BrowserDataFieldKey::VIA]);
        self::assertSame([
            [Connection::acceptKey, Connection::userId, Connection::connectedAt, Connection::sessionId],
            [User::id, User::name],
        ], array_column($selfRows, BrowserDataFieldKey::FIELDS));
        self::assertSame([User::name], $selfRows[1][BrowserDataFieldKey::TRIGGERS]);
    }

    /** A person's card carries the photo table beside the detail table, as the profile photo feature requires. */
    public function testThePersonsCardCarriesTheProfilePhoto(): void
    {
        self::assertSame(HilosUserPhotoBrowserTable::class, Hilos::BROWSER_TABLES[HilosUserPhotoBrowserTable::TABLE]);
        foreach ([UserPage::PAGE, UserSessionsPage::PAGE] as $page) {
            self::assertSame([
                HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::BINDING,
                HilosUserPhotoBrowserTable::TABLE => HilosUserPhotoBrowserTable::BINDING,
            ], Hilos::PAGE_TABLES[$page]);
        }
    }

    /** All journal pages use the cluster reader and the framework tables. */
    public function testChangeLogSectionIsFullyActivated(): void
    {
        self::assertTrue(Hilos::hasFeature(HilosFeature::CHANGE_LOG));
        foreach ([ChangeLogDashboardPage::class, ChangeLogFeedPage::class, ChangeLogTablesPage::class,
            ChangeLogNoisyPage::class, ChangeLogArchivePage::class, ChangeLogTablePage::class,
            ChangeLogTableColumnsPage::class, ChangeLogTableTriggersPage::class, ChangeLogTableHistoryPage::class] as $page) {
            self::assertSame($page, Hilos::PAGES[$page::PAGE]);
            self::assertSame(AgentType::HILOS_CHANGE_LOG, $page::SUBSCRIPTION_AGENT_TYPE);
        }
        self::assertSame([
            AgentRegistryKey::WORKER => DemoHilosChangeLogAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosChangeLogAgentDaemon::class,
        ], Hilos::AGENTS[AgentType::HILOS_CHANGE_LOG]);
        self::assertSame(AgentScope::CLUSTER, AgentRegistry::scope(Hilos::AGENTS[AgentType::HILOS_CHANGE_LOG]));
        self::assertTrue((new DemoHilosChangeLogAgentDaemon())->requiresMonopolisticProcess());
        self::assertSame([
            AgentRegistryKey::WORKER => DemoHilosChangeLogArchiverAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosChangeLogArchiverAgentDaemon::class,
        ], Hilos::AGENTS[AgentType::HILOS_CHANGE_LOG_ARCHIVER]);
        self::assertSame(AgentScope::CLUSTER, AgentRegistry::scope(Hilos::AGENTS[AgentType::HILOS_CHANGE_LOG_ARCHIVER]));
        self::assertTrue((new DemoHilosChangeLogArchiverAgentDaemon())->requiresMonopolisticProcess());
        self::assertArrayNotHasKey(ChangeLogDashboardPage::PAGE, Hilos::PAGE_TABLES);
        self::assertArrayNotHasKey(ChangeLogTablePage::PAGE, Hilos::PAGE_TABLES);
        self::assertSame([
            HilosSignalConstants::HILOS_CHANGE_LOG_RETENTION_SET => HilosChangeLogRetentionSetActionDTO::class,
        ], ChangeLogDashboardPage::ACTIONS);
        self::assertSame(HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_FEED,
            ChangeLogFeedPage::BROWSER[BrowserConfigKey::SIGNAL]);
        self::assertSame(HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_NOISY,
            ChangeLogNoisyPage::BROWSER[BrowserConfigKey::SIGNAL]);
        self::assertSame(HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_ARCHIVE,
            ChangeLogArchivePage::BROWSER[BrowserConfigKey::SIGNAL]);
        foreach ([
            ChangeLogFeedPage::PAGE => [RobloxGameServerTableContext::hilosChangeLogFeed, HilosChangeLogFeedTable::class],
            ChangeLogNoisyPage::PAGE => [
                RobloxGameServerTableContext::hilosChangeLogNoisyColumns,
                HilosChangeLogNoisyColumnsTable::class,
            ],
            ChangeLogArchivePage::PAGE => [
                RobloxGameServerTableContext::hilosChangeLogBatches,
                HilosChangeLogBatchesTable::class,
            ],
            ChangeLogTablesPage::PAGE => [RobloxGameServerTableContext::hilosChangeLogTables, HilosChangeLogTablesTable::class],
            ChangeLogTableHistoryPage::PAGE => [
                RobloxGameServerTableContext::hilosChangeLogHistory,
                HilosChangeLogHistoryTable::class,
            ],
            ChangeLogTableColumnsPage::PAGE => [
                RobloxGameServerTableContext::hilosChangeLogTableColumns,
                HilosChangeLogTableColumnsTable::class,
            ],
            ChangeLogTableTriggersPage::PAGE => [
                RobloxGameServerTableContext::hilosChangeLogTableTriggers,
                HilosChangeLogTableTriggersTable::class,
            ],
        ] as $page => [$table, $tableClass]) {
            self::assertSame($tableClass, Hilos::TABLES[$table]);
            self::assertSame([$table => []], Hilos::PAGE_TABLES[$page]);
        }
        foreach ([
            ChangeLogTablePage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE,
            ChangeLogTableColumnsPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE_COLUMNS,
            ChangeLogTableTriggersPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE_TRIGGERS,
            ChangeLogTableHistoryPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE_HISTORY,
        ] as $page => $signal) {
            self::assertSame(AgentType::HILOS_CHANGE_LOG, Hilos::getPageRoutes()[$page::PAGE]);
            self::assertSame($signal, $page::BROWSER[BrowserConfigKey::SIGNAL]);
            self::assertSame([], $page::ACTIONS);
        }
    }

    /** Backup is configure-only: the page on the index agent, the policy-placed agent pair and its archive table. */
    public function testBackupAdminFeatureIsActivated(): void
    {
        self::assertSame(BackupPage::class, Hilos::PAGES[BackupPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, BackupPage::SUBSCRIPTION_AGENT_TYPE);
        $entry = Hilos::AGENTS[HilosAgentType::HILOS_BACKUP];
        self::assertSame(BackupAgent::class, AgentRegistry::workerClass($entry));
        self::assertSame(BackupAgentDaemon::class, AgentRegistry::daemonClass($entry));
        // Placed by policy, not hosted by the leader: the agent owns a directory on one node's
        // disk, and following leadership would move it away from its archives.
        self::assertSame(AgentPlacement::POLICY, AgentRegistry::placement($entry));
        self::assertSame(HilosBackupHistoryTable::class, Hilos::TABLES[RobloxGameServerTableContext::hilosBackups]);
        self::assertSame([RobloxGameServerTableContext::hilosBackups => []], Hilos::PAGE_TABLES[BackupPage::PAGE]);
    }

    /** Maintenance has no feature switch: its pages, tables and actions activate it. */
    public function testMaintenanceSectionIsActivated(): void
    {
        foreach ([MaintenancePage::class, MaintenanceCirclePage::class, MaintenanceWordsPage::class,
            MaintenanceNodesPage::class] as $page) {
            self::assertSame($page, Hilos::PAGES[$page::PAGE]);
            self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[$page::PAGE]);
        }
        foreach ([
            MaintenanceCirclePage::PAGE => [RobloxGameServerTableContext::hilosVerifierCircle, HilosVerifierCircleTable::class],
            MaintenanceWordsPage::PAGE => [RobloxGameServerTableContext::hilosMaintenanceWords, HilosMaintenanceWordsTable::class],
            MaintenanceNodesPage::PAGE => [RobloxGameServerTableContext::hilosMaintenanceNodes, HilosMaintenanceNodesTable::class],
        ] as $page => [$table, $tableClass]) {
            self::assertSame($tableClass, Hilos::TABLES[$table]);
            self::assertSame([$table => []], Hilos::PAGE_TABLES[$page]);
        }
        self::assertArrayNotHasKey(MaintenancePage::PAGE, Hilos::PAGE_TABLES);
        self::assertSame([], MaintenanceWordsPage::ACTIONS);
        self::assertSame([], MaintenanceNodesPage::ACTIONS);
        self::assertSame([
            HilosSignalConstants::MAINTENANCE_CIRCLE_ADD => MaintenanceCircleAddActionDTO::class,
            HilosSignalConstants::MAINTENANCE_CIRCLE_REMOVE => MaintenanceCircleRemoveActionDTO::class,
        ], MaintenanceCirclePage::ACTIONS);
        $overviewActions = [
            HilosSignalConstants::MAINTENANCE_ENABLE => MaintenanceEnableActionDTO::class,
            HilosSignalConstants::MAINTENANCE_DISABLE => MaintenanceDisableActionDTO::class,
            HilosSignalConstants::MAINTENANCE_PASS => MaintenancePassActionDTO::class,
            HilosSignalConstants::MAINTENANCE_RESTORE_PASS => MaintenanceRestorePassActionDTO::class,
            HilosSignalConstants::MAINTENANCE_RESTORE_OPEN => MaintenanceRestoreOpenActionDTO::class,
            HilosSignalConstants::MAINTENANCE_RESTORE_CLOSE => MaintenanceRestoreCloseActionDTO::class,
        ];
        self::assertSame($overviewActions, MaintenancePage::ACTIONS);
        foreach ([HilosSignalConstants::MAINTENANCE_CIRCLE_ADD, HilosSignalConstants::MAINTENANCE_CIRCLE_REMOVE] as $action) {
            self::assertSame(HilosPageConstants::HILOS_MAINTENANCE_CIRCLE, Hilos::getPageActionRoutes()[$action]);
        }
        foreach ($overviewActions as $action => $dto) {
            self::assertSame(HilosPageConstants::HILOS_MAINTENANCE, Hilos::getPageActionRoutes()[$action]);
            self::assertSame(AgentType::HILOS_INDEX, Hilos::getActionAgentRoutes()[$action]);
            self::assertSame($dto, Hilos::getActionDtoRoutes()[$action]);
        }
    }

    /** Pins the Daemon feature, its page routes and all three agent placements. */
    public function testDaemonAdminFeatureIsActivated(): void
    {
        self::assertContains(HilosFeature::DAEMON, Hilos::features());
        foreach ([
            DaemonPage::class,
            DaemonPlacementPage::class,
            DaemonNodePage::class,
            DaemonWorkersPage::class,
            DaemonAgentsPage::class,
            DaemonCronPage::class,
            DaemonWebsocketsPage::class,
            DaemonHttpServerPage::class,
            DaemonEnvMismatchPage::class,
        ] as $page) {
            self::assertSame($page, Hilos::PAGES[$page::PAGE]);
            self::assertSame(AgentType::HILOS_DAEMON, Hilos::getPageRoutes()[$page::PAGE]);
        }
        self::assertArrayNotHasKey(DaemonNodePage::PAGE, Hilos::PAGE_TABLES);
        self::assertArrayNotHasKey(DaemonPage::PAGE, Hilos::PAGE_TABLES);
        self::assertSame(DaemonEnvPage::class, Hilos::PAGES[DaemonEnvPage::PAGE]);
        self::assertSame(HilosAgentType::HILOS_DAEMON_NODE, Hilos::getPageRoutes()[DaemonEnvPage::PAGE]);
        foreach ([
            DaemonCronPage::PAGE => [RobloxGameServerTableContext::hilosDaemonCron, HilosDaemonCronTable::class],
            DaemonWorkersPage::PAGE => [RobloxGameServerTableContext::hilosDaemonWorkers, HilosDaemonWorkersTable::class],
            DaemonEnvPage::PAGE => [RobloxGameServerTableContext::hilosDaemonEnvKeys, HilosDaemonEnvKeysTable::class],
            DaemonEnvOrphansPage::PAGE => [RobloxGameServerTableContext::hilosDaemonEnvOrphans, HilosDaemonEnvOrphansTable::class],
            DaemonPlacementPage::PAGE => [RobloxGameServerTableContext::hilosDaemonPlacement, HilosDaemonPlacementTable::class],
            DaemonAgentsPage::PAGE => [RobloxGameServerTableContext::hilosDaemonAgents, HilosDaemonAgentsTable::class],
            DaemonEnvMismatchPage::PAGE => [
                RobloxGameServerTableContext::hilosDaemonEnvMismatch,
                HilosDaemonEnvMismatchTable::class,
            ],
            DaemonHttpServerPage::PAGE => [RobloxGameServerTableContext::hilosDaemonHttpRoutes, HilosDaemonHttpRoutesTable::class],
        ] as $page => [$table, $tableClass]) {
            self::assertSame($tableClass, Hilos::TABLES[$table]);
            self::assertSame([$table => []], Hilos::PAGE_TABLES[$page]);
        }

        $pageAgent = Hilos::AGENTS[AgentType::HILOS_DAEMON];
        self::assertSame(DemoHilosDaemonAgent::class, AgentRegistry::workerClass($pageAgent));
        self::assertSame(DemoHilosDaemonAgentDaemon::class, AgentRegistry::daemonClass($pageAgent));
        self::assertSame(AgentScope::CLUSTER, AgentRegistry::scope($pageAgent));
        self::assertSame(AgentPlacement::LEADER, AgentRegistry::placement($pageAgent));
        self::assertFalse((new DemoHilosDaemonAgentDaemon())->requiresMonopolisticProcess());

        $nodeAgent = Hilos::AGENTS[HilosAgentType::HILOS_DAEMON_NODE];
        self::assertSame(DaemonNodeAgent::class, AgentRegistry::workerClass($nodeAgent));
        self::assertSame(DaemonNodeAgentDaemon::class, AgentRegistry::daemonClass($nodeAgent));
        self::assertSame(AgentScope::NODE, AgentRegistry::scope($nodeAgent));
        self::assertFalse((new DaemonNodeAgentDaemon())->requiresMonopolisticProcess());

        $collector = Hilos::AGENTS[HilosAgentType::HILOS_DAEMON_COLLECTOR];
        self::assertSame(DaemonCollectorAgent::class, AgentRegistry::workerClass($collector));
        self::assertSame(DaemonCollectorAgentDaemon::class, AgentRegistry::daemonClass($collector));
        self::assertSame(AgentPlacement::POLICY, AgentRegistry::placement($collector));
        self::assertFalse((new DaemonCollectorAgentDaemon())->requiresMonopolisticProcess());
    }

    public function testIntegrationsEnvironmentSignalsHaveTheirOwnTypedRoutes(): void
    {
        $routes = [
            HilosSignalConstants::INTEGRATIONS_ENV_PORTION => HilosAgentType::HILOS_INDEX,
            HilosSignalConstants::INTEGRATIONS_ENV_WATCH => HilosAgentType::HILOS_DAEMON_COLLECTOR,
        ];
        self::assertSame($routes, array_intersect_key(Hilos::getAgentSignalRoutes(), $routes));
        self::assertSame([
            HilosSignalConstants::INTEGRATIONS_ENV_PORTION => IntegrationsEnvPortionSignalData::class,
            HilosSignalConstants::INTEGRATIONS_ENV_WATCH => DaemonPictureWatchSignalData::class,
        ], array_intersect_key(Hilos::getAgentSignalDtoRoutes(), $routes));
    }

    /** The six Logs pages on the section agent, with their browser tables. */
    public function testLogsAdminFeatureIsActivated(): void
    {
        $logPages = [
            LogsOverviewPage::PAGE => LogsOverviewPage::class,
            LogsKeysPage::PAGE => LogsKeysPage::class,
            LogsWorkersPage::PAGE => LogsWorkersPage::class,
            LogsRotationsPage::PAGE => LogsRotationsPage::class,
            LogsViewPage::PAGE => LogsViewPage::class,
            LogsSettingsPage::PAGE => LogsSettingsPage::class,
        ];
        self::assertSame($logPages, array_intersect_key(Hilos::PAGES, $logPages));
        foreach ($logPages as $page) {
            self::assertSame(AgentType::HILOS_LOGS, $page::SUBSCRIPTION_AGENT_TYPE);
        }
        self::assertSame(DemoHilosLogsAgent::class, AgentRegistry::workerClass(Hilos::AGENTS[AgentType::HILOS_LOGS]));
        self::assertSame(DemoHilosLogsAgentDaemon::class, AgentRegistry::daemonClass(Hilos::AGENTS[AgentType::HILOS_LOGS]));
        self::assertTrue((new DemoHilosLogsAgentDaemon())->requiresMonopolisticProcess());
        foreach ([
            LogsOverviewPage::PAGE => [RobloxGameServerTableContext::hilosLogNodes, HilosLogNodesTable::class],
            LogsKeysPage::PAGE => [RobloxGameServerTableContext::hilosLogKeys, HilosLogKeysTable::class],
            LogsRotationsPage::PAGE => [RobloxGameServerTableContext::hilosLogRotations, HilosLogRotationsTable::class],
            LogsWorkersPage::PAGE => [RobloxGameServerTableContext::hilosLogWorkers, HilosLogWorkersTable::class],
        ] as $page => [$table, $tableClass]) {
            self::assertSame($tableClass, Hilos::TABLES[$table]);
            self::assertSame([$table => []], Hilos::PAGE_TABLES[$page]);
        }
    }

    /** The Analytics section: its reader on the leader, the journal on every node, the writer placed by policy. */
    public function testAnalyticsFeatureIsActivated(): void
    {
        self::assertContains(HilosFeature::ANALYTICS, Hilos::features());
        self::assertSame(AnalyticsPage::class, Hilos::PAGES[AnalyticsPage::PAGE]);
        self::assertSame(AgentType::HILOS_ANALYTICS, AnalyticsPage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(HilosAnalyticsActionsTable::class, Hilos::TABLES[RobloxGameServerTableContext::hilosAnalyticsActions]);
        self::assertSame(
            HilosAnalyticsBrowserSessionsTable::class,
            Hilos::TABLES[RobloxGameServerTableContext::hilosAnalyticsBrowserSessions],
        );

        $reader = Hilos::AGENTS[AgentType::HILOS_ANALYTICS];
        self::assertSame(DemoHilosAnalyticsAgent::class, AgentRegistry::workerClass($reader));
        self::assertSame(DemoHilosAnalyticsAgentDaemon::class, AgentRegistry::daemonClass($reader));
        self::assertTrue((new DemoHilosAnalyticsAgentDaemon())->requiresMonopolisticProcess());
        self::assertSame(AgentPlacement::LEADER, AgentRegistry::placement($reader));

        $journal = Hilos::AGENTS[HilosAgentType::HILOS_ANALYTICS_JOURNAL];
        self::assertSame(AnalyticsJournalAgent::class, AgentRegistry::workerClass($journal));
        self::assertSame(AnalyticsJournalAgentDaemon::class, AgentRegistry::daemonClass($journal));
        self::assertSame(AgentScope::NODE, AgentRegistry::scope($journal));

        $writer = Hilos::AGENTS[HilosAgentType::HILOS_ANALYTICS_WRITER];
        self::assertSame(AnalyticsWriterAgent::class, AgentRegistry::workerClass($writer));
        self::assertSame(AnalyticsWriterAgentDaemon::class, AgentRegistry::daemonClass($writer));
        self::assertSame(AgentPlacement::POLICY, AgentRegistry::placement($writer));
    }

    /** Moderation uses the framework agents, pages, tables and settings entries. */
    public function testModerationSectionIsActivated(): void
    {
        self::assertContains(HilosFeature::MODERATION, Hilos::features());
        foreach ([
            HilosAgentType::HILOS_MODERATOR => [ModerationAgent::class, ModerationAgentDaemon::class],
            HilosAgentType::HILOS_MODERATION_RULES_LIBRARY => [
                ModerationRulesLibraryAgent::class,
                ModerationRulesLibraryAgentDaemon::class,
            ],
        ] as $agentType => [$workerClass, $daemonClass]) {
            self::assertSame($workerClass, AgentRegistry::workerClass(Hilos::AGENTS[$agentType]));
            self::assertSame($daemonClass, AgentRegistry::daemonClass(Hilos::AGENTS[$agentType]));
            self::assertSame(AgentPlacement::POLICY, AgentRegistry::placement(Hilos::AGENTS[$agentType]));
        }
        foreach ([ModerationPage::class, ModerationKindPage::class, ModerationKindRulesPage::class] as $page) {
            self::assertSame($page, Hilos::PAGES[$page::PAGE]);
            self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[$page::PAGE]);
        }
        self::assertSame(HilosModerationKindsTable::class, Hilos::TABLES[RobloxGameServerTableContext::hilosModerationKinds]);
        self::assertSame(HilosModerationRulesTable::class, Hilos::TABLES[RobloxGameServerTableContext::hilosModerationRules]);
        self::assertSame([RobloxGameServerTableContext::hilosModerationKinds => []], Hilos::PAGE_TABLES[ModerationPage::PAGE]);
        self::assertSame([RobloxGameServerTableContext::hilosModerationKinds => []], Hilos::PAGE_TABLES[ModerationKindPage::PAGE]);
        self::assertSame([
            RobloxGameServerTableContext::hilosModerationKinds => [],
            RobloxGameServerTableContext::hilosModerationRules => [],
        ], Hilos::PAGE_TABLES[ModerationKindRulesPage::PAGE]);

        $catalog = RobloxGameServerSettingsCatalog::getCatalog();
        foreach (ModerationSettingsCatalog::getCatalog() as $key => $settingEntry) {
            self::assertSame($settingEntry, $catalog[$key] ?? null, $key);
        }
    }

    /** Contacts activates its framework library pair, settings fragment, and schema units. */
    public function testContactsFeatureUsesFrameworkLibraryPairAndSettingsCatalog(): void
    {
        self::assertContains(HilosFeature::CONTACTS, Hilos::featuresOf(Hilos::class));
        self::assertTrue(Hilos::hasFeature(HilosFeature::CONTACTS));

        $definition = (new FeatureRegistry())->definition(HilosFeature::CONTACTS);
        self::assertInstanceOf(ContactsFeature::class, $definition);
        self::assertFalse($definition->mountsRuntime());
        $requirements = $definition->requirements();
        self::assertSame(
            [AbstractHilosPublicContactsPage::class, AbstractHilosContactsPage::class],
            $requirements->requiredPages,
        );
        self::assertSame([HilosFeature::SETTINGS], $requirements->requires);
        self::assertSame([HilosAgentType::HILOS_CONTACTS_LIBRARY], $requirements->requiredAgents);
        self::assertSame([HilosAgentType::HILOS_SETTINGS_LIBRARY], $requirements->requiredSharedAgents);
        self::assertSame([ContactsSettingsCatalog::class], $requirements->requiredCatalogFragments);
        self::assertSame([ContactBlock::_table, Contact::_table], $requirements->requiredDbTables);

        $entry = Hilos::AGENTS[HilosAgentType::HILOS_CONTACTS_LIBRARY];
        self::assertSame([
            AgentRegistryKey::WORKER => ContactsLibraryAgent::class,
            AgentRegistryKey::DAEMON => ContactsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ], $entry);
        self::assertSame(ContactsLibraryAgent::class, AgentRegistry::workerClass($entry));
        self::assertSame(ContactsLibraryAgentDaemon::class, AgentRegistry::daemonClass($entry));
        self::assertSame(AgentScope::CLUSTER, AgentRegistry::scope($entry));
        self::assertSame(AgentPlacement::POLICY, AgentRegistry::placement($entry));
        self::assertFalse(AgentRegistry::requiresIndex($entry));
        self::assertNull(AgentRegistry::idleTimeout($entry));
        self::assertSame(
            ContactsLibraryAgent::class,
            TopologyAgentFactory::createWorker(Hilos::class, HilosAgentType::HILOS_CONTACTS_LIBRARY, null)::class,
        );
        $daemon = TopologyAgentFactory::createDaemon(Hilos::class, HilosAgentType::HILOS_CONTACTS_LIBRARY, null);
        self::assertSame(ContactsLibraryAgentDaemon::class, $daemon::class);
        self::assertTrue($daemon->requiresMonopolisticProcess());

        $commandAgents = Hilos::getCommandAgentRoutes();
        $commandDtos = Hilos::getCommandDtoRoutes();
        foreach ([
            CliCommands::CONTACTS_TEST_BLOCK_CREATE => ContactsTestBlockCreateCommandData::class,
            CliCommands::CONTACTS_TEST_BLOCK_CLEAR => ContactsTestBlockClearCommandData::class,
            CliCommands::CONTACTS_TEST_CONTACT_CREATE => ContactsTestContactCreateCommandData::class,
            CliCommands::CONTACTS_TEST_CONTACT_CLEAR => ContactsTestContactClearCommandData::class,
        ] as $command => $dto) {
            self::assertSame(HilosAgentType::HILOS_CONTACTS_LIBRARY, $commandAgents[$command]);
            self::assertSame($dto, $commandDtos[$command]);
        }

        $catalog = RobloxGameServerSettingsCatalog::getCatalog();
        foreach (ContactsSettingsCatalog::getCatalog() as $key => $settingEntry) {
            self::assertSame($settingEntry, $catalog[$key]);
        }

        $contactsUnits = [];
        foreach ((new FrameworkSchemaCatalog())->selectedUnits(Hilos::class) as $unit) {
            if ($unit->key === 'contact_block' || $unit->key === 'contact') {
                $contactsUnits[$unit->key] = [$unit->tables, $unit->dependencies, $unit->connection];
            }
        }
        self::assertSame([
            'contact_block' => [[ContactBlock::_table], [], 0],
            'contact' => [[Contact::_table], ['contact_block'], 0],
        ], $contactsUnits);
    }

    /** The public contacts page is served by the index agent and binds the live visible-contacts list. */
    public function testPublicContactsPageUsesIndexOwnerAndBindsLiveList(): void
    {
        self::assertSame('hilos_public_contacts', PublicContactsPage::PAGE);
        self::assertSame(HilosPageConstants::HILOS_PUBLIC_CONTACTS, PageConstants::HILOS_PUBLIC_CONTACTS);
        self::assertSame(PublicContactsPage::class, Hilos::PAGES[PublicContactsPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, PublicContactsPage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[PublicContactsPage::PAGE]);
        self::assertSame(PageAccessLevel::PUBLIC, PublicContactsPage::ACCESS_LEVEL);
        self::assertSame(PageReach::ROUTE, PublicContactsPage::REACH);
        self::assertSame([
            BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_PUBLIC_CONTACTS,
        ], PublicContactsPage::BROWSER);
        self::assertSame([HilosPublicContactsBrowserList::class], PublicContactsPage::REQUIRED_LISTS);
        self::assertSame(
            HilosPublicContactsBrowserList::class,
            Hilos::BROWSER_LISTS[HilosPublicContactsBrowserList::LIST],
        );
        self::assertSame(
            [HilosPublicContactsBrowserList::LIST => HilosPublicContactsBrowserList::BINDING],
            Hilos::PAGE_LISTS[PublicContactsPage::PAGE],
        );
        self::assertSame([], PublicContactsPage::ACTIONS);
        self::assertSame([], PublicContactsPage::SIGNALS);
        self::assertArrayNotHasKey(PublicContactsPage::PAGE, Hilos::PAGE_TABLES);
        self::assertArrayNotHasKey(PublicContactsPage::PAGE, HilosPageCatalog::CATALOG);
        self::assertArrayNotHasKey(PublicContactsPage::PAGE, PageCatalog::pages());
        $factory = new HilosPageFactory($this->createStub(PageAgentInterface::class), Hilos::class);
        self::assertInstanceOf(PublicContactsPage::class, $factory->getPage(PublicContactsPage::PAGE));
    }

    /** The admin contacts page is served by the index agent, binds both live lists, and sits in the catalog. */
    public function testContactsAdminPageUsesIndexOwnerBindsBothLiveListsAndAppearsInCatalog(): void
    {
        self::assertSame('hilos_contacts', ContactsPage::PAGE);
        self::assertSame(HilosPageConstants::HILOS_CONTACTS, ContactsPage::PAGE);
        self::assertSame(ContactsPage::class, Hilos::PAGES[ContactsPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, ContactsPage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[ContactsPage::PAGE]);
        self::assertSame(PageAccessLevel::ADMIN, ContactsPage::ACCESS_LEVEL);
        self::assertSame(PageReach::ROUTE, ContactsPage::REACH);
        self::assertSame([
            BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CONTACTS,
        ], ContactsPage::BROWSER);
        self::assertSame([
            HilosContactBlocksBrowserList::class,
            HilosAdminContactsBrowserList::class,
        ], ContactsPage::REQUIRED_LISTS);
        self::assertSame(
            HilosContactBlocksBrowserList::class,
            Hilos::BROWSER_LISTS[HilosContactBlocksBrowserList::LIST],
        );
        self::assertSame(
            HilosAdminContactsBrowserList::class,
            Hilos::BROWSER_LISTS[HilosAdminContactsBrowserList::LIST],
        );
        self::assertSame([
            HilosContactBlocksBrowserList::LIST => HilosContactBlocksBrowserList::BINDING,
            HilosAdminContactsBrowserList::LIST => HilosAdminContactsBrowserList::BINDING,
        ], Hilos::PAGE_LISTS[ContactsPage::PAGE]);
        self::assertSame([
            HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD => HilosContactsBlockAddActionDTO::class,
            HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE => HilosContactsBlockDeleteActionDTO::class,
            HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE => HilosContactsBlockMoveActionDTO::class,
            HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE => HilosContactsBlockUpdateActionDTO::class,
            HilosSignalConstants::HILOS_CONTACT_ADD => HilosContactAddActionDTO::class,
            HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE => HilosContactsContactDeleteActionDTO::class,
            HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE => HilosContactsContactMoveActionDTO::class,
            HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE => HilosContactsContactUpdateActionDTO::class,
            HilosSignalConstants::HILOS_CONTACTS_CONTACT_VISIBILITY_SET => HilosContactsContactVisibilitySetActionDTO::class,
            HilosSignalConstants::HILOS_CONTACTS_INTRO_LINE_UPDATE => HilosContactsIntroLineUpdateActionDTO::class,
        ], ContactsPage::ACTIONS);
        self::assertSame([], ContactsPage::READING_ACTIONS);
        self::assertSame([
            SignalTypeConstants::AGENT_SIGNAL => [
                HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE => HandoverAnswerSignalData::class,
            ],
        ], ContactsPage::SIGNALS);
        self::assertArrayNotHasKey(ContactsPage::PAGE, Hilos::PAGE_TABLES);
        self::assertSame([
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Contacts',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'The public contacts page: blocks, contacts and their order.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Contacts',
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ], HilosPageCatalog::CATALOG[ContactsPage::PAGE]);
        self::assertArrayNotHasKey(ContactsPage::PAGE, PageCatalog::pages());
        $productSection = array_values(array_filter(
            HilosPageCatalog::DASHBOARD_SECTIONS,
            static fn (array $section): bool => $section[PageCatalogConstants::SECTION_TITLE] === 'Product',
        ));
        self::assertCount(1, $productSection);
        $productItems = $productSection[0][PageCatalogConstants::SECTION_ITEMS];
        self::assertContains(ContactsPage::PAGE, $productItems);
        self::assertSame(
            array_search(HilosPageConstants::HILOS_INTEGRATIONS, $productItems, true) + 1,
            array_search(ContactsPage::PAGE, $productItems, true),
        );
        $factory = new HilosPageFactory($this->createStub(PageAgentInterface::class), Hilos::class);
        self::assertInstanceOf(ContactsPage::class, $factory->getPage(ContactsPage::PAGE));
    }

    /** The independent ceiling permits only prescribed DB transitions to retire; startup checks the exact vector. */
    public function testSharedOwnershipDebtDoesNotGrow(): void
    {
        $ceiling = [];
        foreach (Hilos::SHARED_DB_OWNERS as $collection => $pending) {
            self::assertArrayHasKey($collection, $ceiling);
            self::assertNotEmpty($pending);
            self::assertSame(array_values(array_intersect($ceiling[$collection], $pending)), $pending);
        }
        Hilos::validateTopology();
        self::assertSame([], Hilos::SHARED_RT_OWNERS);
    }

    /** Each registered delivery channel's shard owner takes the retry request by shard key with the retry payload. */
    public function testDeliveryRetryRoutesBelongToTheThreeRegisteredChannels(): void
    {
        $owners = [
            HilosSignalConstants::HILOS_MAIL_DELIVERY_RETRY => HilosAgentType::HILOS_MAIL,
            HilosSignalConstants::HILOS_SMS_DELIVERY_RETRY => HilosAgentType::HILOS_SMS,
            HilosSignalConstants::HILOS_PUSH_DELIVERY_RETRY => HilosAgentType::HILOS_PUSH,
        ];
        foreach ($owners as $signal => $owner) {
            self::assertSame($owner, Hilos::getAgentSignalRoutes()[$signal]);
            self::assertSame(NotificationDeliveryRetrySignalData::shardKey, Hilos::getAgentSignalIndexFields()[$signal]);
            self::assertSame(NotificationDeliveryRetrySignalData::class, Hilos::getAgentSignalDtoRoutes()[$signal]);
        }
    }

    /** Startup validates this project's real registry rather than a synthetic facade. */
    public function testProjectTopologyPassesStartupValidation(): void
    {
        self::assertSame(HilosAgentType::HILOS_USER, Hilos::getAgentSignalRoutes()[HilosSignalConstants::HILOS_USER_PUSH_SUBSCRIBE]);
        self::assertSame('userId', Hilos::getAgentSignalIndexFields()[HilosSignalConstants::HILOS_USER_PUSH_SUBSCRIBE]);
        self::assertSame(
            UserPushSubscribeSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::HILOS_USER_PUSH_SUBSCRIBE],
        );
        self::assertSame(HilosAgentType::HILOS_USER, Hilos::getAgentSignalRoutes()[HilosSignalConstants::HILOS_USER_PUSH_RELEASE]);
        self::assertSame('userId', Hilos::getAgentSignalIndexFields()[HilosSignalConstants::HILOS_USER_PUSH_RELEASE]);
        self::assertSame(
            UserPushReleaseSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::HILOS_USER_PUSH_RELEASE],
        );
        self::assertSame(HilosAgentType::HILOS_USER, Hilos::getAgentSignalRoutes()[HilosSignalConstants::HILOS_USER_SECOND_FACTOR_TRUST_RESTRICT]);
        self::assertSame('userId', Hilos::getAgentSignalIndexFields()[HilosSignalConstants::HILOS_USER_SECOND_FACTOR_TRUST_RESTRICT]);
        self::assertSame(
            UserSecondFactorTrustRestrictSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::HILOS_USER_SECOND_FACTOR_TRUST_RESTRICT],
        );
        self::assertSame(
            HilosAgentType::HILOS_NOTIFICATIONS_LIBRARY,
            Hilos::getAgentSignalRoutes()[HilosSignalConstants::HILOS_USER_PUSH_RELEASE_DONE],
        );
        self::assertSame(
            UserPushReleaseDoneSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::HILOS_USER_PUSH_RELEASE_DONE],
        );
        self::assertArrayNotHasKey(HilosDbContext::pushSubscriptions, Hilos::SHARED_DB_OWNERS);
        Hilos::validateTopology();

        $this->addToAssertionCount(1);
    }

    /** Every declared feature has its required project bindings. */
    public function testDeclaredFeaturesAreFullyActivated(): void
    {
        Hilos::validateFeatureActivation();

        $this->addToAssertionCount(1);
    }

    /** Migrations, CLI commands and runtime presence satisfy the deferred feature obligations. */
    public function testDeclaredFeaturesHaveWhatStartupCannotCheck(): void
    {
        Hilos::validateDeferredFeatureRequirements(
            __DIR__ . '/../../backend/Database/Migration/Schema',
            CliManager::class,
            RobloxGameServerRtContext::class,
        );

        $this->addToAssertionCount(1);
    }

    /** Verified source pairs cover the units and immutable changes selected by this project. */
    public function testFrameworkMigrationSourcesCoverSelectedUnits(): void
    {
        try {
            FrameworkMigrationStartupGuard::prepare(Hilos::class, dirname(__DIR__, 2));

            $this->addToAssertionCount(1);
        } finally {
            FrameworkMigrationStartupGuard::resetForTests();
        }
    }

    /**
     * @throws HilosException When the context refuses to configure, or the guard refuses a chain under a framework key
     */
    public function testFrameworkExtensionsAreWhole(): void
    {
        // The question the daemon asks first on its start, over this project's context and
        // without a database: configure() reads nothing. No framework key is extended here, so
        // every key passes as the framework's own.
        $previous = Hilos::$db;
        $databaseMetadata = [];
        foreach (['configurations', 'databaseBindings'] as $property) {
            $databaseMetadata[$property] = new ReflectionProperty(Database::class, $property)->getValue();
        }
        try {
            // The mounted journal chains need physical schema identities; configuration alone opens no connection.
            Database::configure(database: 'topology_unit');
            Database::configure(index: 1, database: ChangeLogDatabase::configuredName());
            Hilos::$db = new RobloxGameServerDbContext();
            Hilos::$db->configure();
            FrameworkExtensionGuard::assertMountedExtensionsWhole();
        } finally {
            Hilos::$db = $previous;
            foreach ($databaseMetadata as $property => $value) {
                new ReflectionProperty(Database::class, $property)->setValue(null, $value);
            }
        }

        $this->addToAssertionCount(1);
    }
}
