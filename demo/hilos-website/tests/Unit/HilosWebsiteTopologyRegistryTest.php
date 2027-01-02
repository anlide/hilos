<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Tests\Unit;

use Composer\InstalledVersions;
use Hilos\Users\DTO\UserIdentityAddDoneSignalData;
use Hilos\Users\DTO\UserIdentityAddSignalData;
use Demo\HilosWebsite\Backup\BackupCatalog;
use Demo\HilosWebsite\Browser\HilosWebsiteBrowserContext;
use Demo\HilosWebsite\Pages\Hilos\ProfileDataPage;
use Demo\HilosWebsite\Pages\Hilos\ProfilePage;
use Demo\HilosWebsite\Pages\Hilos\ProfileSignInPage;
use Hilos\Database\Context\HilosDbContext;
use Demo\HilosWebsite\Pages\Hilos\LicenseDependenciesPage;
use Demo\HilosWebsite\Database\Pages\PageCatalog;
use Hilos\Database\Pages\HilosPageCatalog;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageReach;
use Demo\HilosWebsite\Core\Daemon\HilosWebsiteWorkerManager;
use Demo\HilosWebsite\Pages\Hilos\TermsHistoryPage;
use Demo\HilosWebsite\Pages\Hilos\PrivacyHistoryPage;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Runtime\State\Item\HilosProfileNameChange;
use Demo\HilosWebsite\Agents\Hilos\DemoHilosAnalyticsAgent;
use Demo\HilosWebsite\Agents\Hilos\DemoHilosChangeLogAgent;
use Demo\HilosWebsite\Agents\Hilos\DemoHilosChangeLogArchiverAgent;
use Demo\HilosWebsite\Agents\Hilos\DemoHilosDaemonAgent;
use Demo\HilosWebsite\Agents\Hilos\DemoHilosLogsAgent;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\DemoHilosAnalyticsAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\DemoHilosChangeLogAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\DemoHilosChangeLogArchiverAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\DemoHilosDaemonAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\DemoHilosLogsAgentDaemon;
use Demo\HilosWebsite\Pages\Hilos\AnalyticsPage;
use Demo\HilosWebsite\Pages\Hilos\Analytics\BrowserSessionsPage;
use Demo\HilosWebsite\Pages\Hilos\Analytics\BrowserSessionPage;
use Demo\HilosWebsite\Pages\Hilos\Analytics\PeoplePage;
use Demo\HilosWebsite\Pages\Hilos\Analytics\PersonPage;
use Demo\HilosWebsite\Pages\Hilos\Backup\BackupPage;
use Demo\HilosWebsite\Pages\Hilos\Logs\LogsKeysPage;
use Demo\HilosWebsite\Pages\Hilos\Logs\LogsOverviewPage;
use Demo\HilosWebsite\Pages\Hilos\Logs\LogsRotationsPage;
use Demo\HilosWebsite\Pages\Hilos\Logs\LogsSettingsPage;
use Demo\HilosWebsite\Pages\Hilos\Logs\LogsViewPage;
use Demo\HilosWebsite\Pages\Hilos\Logs\LogsWorkersPage;
use Hilos\Core\Analytics\AnalyticsJournalAgent;
use Hilos\Core\Analytics\AnalyticsJournalAgentDaemon;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Analytics\AnalyticsVisitsAgentDaemon;
use Hilos\Core\Analytics\AnalyticsWriterAgent;
use Hilos\Core\Analytics\AnalyticsWriterAgentDaemon;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalLoadedSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalPortionSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalProgressSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadySignalData;
use Demo\HilosWebsite\Agents\HilosWebsiteAgent;
use Demo\HilosWebsite\Auth\HilosWebsiteAuthMethodDirectory;
use Demo\HilosWebsite\Agents\Hilos\DataExportAgent;
use Demo\HilosWebsite\Agents\Hilos\DemoHilosAgent;
use Demo\HilosWebsite\Agents\Hilos\NotificationsLibraryAgent;
use Demo\HilosWebsite\Agents\Hilos\SessionsLibraryAgent;
use Demo\HilosWebsite\Agents\Hilos\UserAgent;
use Demo\HilosWebsite\Agents\Hilos\UsersLibraryAgent;
use Demo\HilosWebsite\Constants\AgentType;
use Demo\HilosWebsite\Constants\PageConstants;
use Demo\HilosWebsite\Core\Agent\Daemon\HilosWebsiteAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\DemoHilosAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\NotificationsLibraryAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\SessionsLibraryAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\UserAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\UsersLibraryAgentDaemon;
use Demo\HilosWebsite\Database\HilosWebsiteDbContext;
use Demo\HilosWebsite\Database\Settings\HilosWebsiteSettingsCatalog;
use Demo\HilosWebsite\Groups\Hilos\NotificationsGroup;
use Demo\HilosWebsite\Notification\HilosWebsiteDeliveryChannelRegistry;
use Demo\HilosWebsite\Pages\Hilos\ChangeLog\ChangeLogArchivePage;
use Demo\HilosWebsite\Pages\Hilos\ChangeLog\ChangeLogDashboardPage;
use Demo\HilosWebsite\Pages\Hilos\ChangeLog\ChangeLogFeedPage;
use Demo\HilosWebsite\Pages\Hilos\ChangeLog\ChangeLogNoisyPage;
use Demo\HilosWebsite\Pages\Hilos\ChangeLog\ChangeLogTablePage;
use Demo\HilosWebsite\Pages\Hilos\ChangeLog\ChangeLogTableColumnsPage;
use Demo\HilosWebsite\Pages\Hilos\ChangeLog\ChangeLogTableHistoryPage;
use Demo\HilosWebsite\Pages\Hilos\ChangeLog\ChangeLogTableTriggersPage;
use Demo\HilosWebsite\Pages\Hilos\ChangeLog\ChangeLogTablesPage;
use Demo\HilosWebsite\Pages\Hilos\Communications\CommunicationsDeliveriesPage;
use Demo\HilosWebsite\Pages\Hilos\Contacts\ContactsPage;
use Demo\HilosWebsite\Pages\Hilos\Daemon\DaemonAgentsPage;
use Demo\HilosWebsite\Pages\Hilos\Daemon\DaemonCronPage;
use Demo\HilosWebsite\Pages\Hilos\Daemon\DaemonEnvMismatchPage;
use Demo\HilosWebsite\Pages\Hilos\Daemon\DaemonEnvOrphansPage;
use Demo\HilosWebsite\Pages\Hilos\Daemon\DaemonEnvPage;
use Demo\HilosWebsite\Pages\Hilos\Daemon\DaemonHttpServerPage;
use Demo\HilosWebsite\Pages\Hilos\Daemon\DaemonNodePage;
use Demo\HilosWebsite\Pages\Hilos\Daemon\DaemonPage;
use Demo\HilosWebsite\Pages\Hilos\Daemon\DaemonPlacementPage;
use Demo\HilosWebsite\Pages\Hilos\Daemon\DaemonWebsocketsPage;
use Demo\HilosWebsite\Pages\Hilos\Daemon\DaemonWorkersPage;
use Demo\HilosWebsite\Pages\Hilos\Maintenance\MaintenanceCirclePage;
use Demo\HilosWebsite\Pages\Hilos\Maintenance\MaintenanceNodesPage;
use Demo\HilosWebsite\Pages\Hilos\Maintenance\MaintenancePage;
use Demo\HilosWebsite\Pages\Hilos\Maintenance\MaintenanceWordsPage;
use Demo\HilosWebsite\Pages\Hilos\PublicContactsPage;
use Demo\HilosWebsite\Pages\Hilos\Status\StatusComponentsPage;
use Demo\HilosWebsite\Pages\Hilos\Status\StatusHistoryPage;
use Demo\HilosWebsite\Pages\Hilos\Status\StatusPage;
use Demo\HilosWebsite\Pages\Hilos\Status\StatusSubscribersPage;
use Demo\HilosWebsite\Pages\Hilos\Status\StatusWorksPage;
use Demo\HilosWebsite\Hilos;
use Hilos\Tests\Fixtures\DatabaseFixtureScope;
use Hilos\Tests\Unit\ProjectAgentRoutes;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Demo\HilosWebsite\Pages\Hilos\AboutPage;
use Demo\HilosWebsite\Pages\Hilos\DashboardPage;
use Demo\HilosWebsite\Pages\Hilos\LicensePage;
use Demo\HilosWebsite\Pages\Hilos\PrivacyPage;
use Demo\HilosWebsite\Pages\Hilos\SettingsPage;
use Demo\HilosWebsite\Pages\Hilos\TermsPage;
use Demo\HilosWebsite\Pages\DemosPage;
use Demo\HilosWebsite\Pages\Factory\ChecksPage;
use Demo\HilosWebsite\Pages\Factory\DarkPage;
use Demo\HilosWebsite\Pages\Factory\PipelinePage;
use Demo\HilosWebsite\Pages\FactoryPage;
use Demo\HilosWebsite\Pages\HistoryPage;
use Demo\HilosWebsite\Pages\MainPage;
use Demo\HilosWebsite\Pages\VideoPage;
use Demo\HilosWebsite\Runtime\View\Context\HilosWebsiteRtContext;
use Demo\HilosWebsite\Tables\HilosWebsiteTableContext;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Agent\BackupAgentDaemon;
use Hilos\Backup\Agent\DTO\BackupCreateSignalData;
use Hilos\Backup\Agent\DTO\BackupDeleteDoneSignalData;
use Hilos\Backup\Agent\DTO\BackupDeleteSignalData;
use Hilos\Backup\Agent\DTO\BackupJournalSnapshotPreparedSignalData;
use Hilos\Backup\Agent\DTO\BackupRestoreSignalData;
use Hilos\Backup\Agent\DTO\BackupSetKeepSignalData;
use Hilos\Backup\Agent\DTO\ChangeLogArchiverPrepareBackupSignalData;
use Hilos\Backup\Agent\DTO\DeferredNoticesSentSignalData;
use Hilos\Backup\Agent\DTO\DeferredSessionsCarriedSignalData;
use Hilos\Backup\BackupConstants;
use Hilos\Backup\BackupSchedule;
use Hilos\Backup\BackupScheduleMechanism;
use Hilos\Backup\BackupScope;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Pages\Communications\DTO\HilosDeliveryRetryActionDTO;
use Hilos\Auth\Library\DTO\ThemePickActionDTO;
use Hilos\Auth\Library\DTO\LanguageChoiceActionDTO;
use Hilos\Auth\Library\DTO\TimeZonePickActionDTO;
use Hilos\Users\DTO\UserThemePickWriteDoneSignalData;
use Hilos\Users\DTO\UserLanguageWriteDoneSignalData;
use Hilos\Users\DTO\UserLanguageWriteSignalData;
use Hilos\Users\DTO\UserTimeZoneWriteDoneSignalData;
use Hilos\Users\DTO\UserTimeZoneWriteSignalData;
use Hilos\Users\DTO\UserLastBrowserTimeZoneWriteSignalData;
use Hilos\Users\DTO\UserIdentityProviderNameWriteSignalData;
use Hilos\Constants\HttpConstants;
use Hilos\Auth\AuthMethodKey;
use Hilos\Auth\Throttle\Agent\AuthThrottleAgent;
use Hilos\Auth\Throttle\Agent\AuthThrottleAgentDaemon;
use Hilos\Auth\Throttle\AuthThrottleSettingsCatalog;
use Hilos\Constants\CliCommands;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\DTO\ContactsTestBlockClearCommandData;
use Hilos\Contacts\DTO\ContactsTestBlockCreateCommandData;
use Hilos\Contacts\DTO\ContactsTestContactClearCommandData;
use Hilos\Contacts\DTO\ContactsTestContactCreateCommandData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Contacts\Validation\ContactsIntroLineRule;
use Hilos\Core\Analytics\AnalyticsSettingsCatalog;
use Hilos\Copyright\CopyrightSettingsCatalog;
use Hilos\Log\LogAggregatorAgent;
use Hilos\Log\LogAggregatorAgentDaemon;
use Hilos\Log\LogCarrierAgent;
use Hilos\Log\LogCarrierAgentDaemon;
use Hilos\Log\LogSettingsCatalog;
use Hilos\Log\LogStoreAgent;
use Hilos\Log\LogStoreAgentDaemon;
use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Mail\Delivery\MailDeliveryChannelAgent;
use Hilos\Mail\Delivery\MailDeliveryChannelAgentDaemon;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Daemon\DaemonCollectorAgentDaemon;
use Hilos\Core\Agent\Daemon\DaemonNodeAgentDaemon;
use Hilos\Core\Agent\Daemon\StatusAgentDaemon;
use Hilos\Core\Agent\Hilos\DaemonCollectorAgent;
use Hilos\Core\Agent\Hilos\DaemonNodeAgent;
use Hilos\Core\CLI\CliManager;
use Hilos\Core\Daemon\Cron\CronRuleOrigin;
use Hilos\Core\Feature\Definition\ContactsFeature;
use Hilos\Core\Feature\FeatureRegistry;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\Library\SettingsLibraryAgentDaemon;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Database\ChangeLog\Archive\ChangeLogSettingsCatalog;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Entity\Item\Contact;
use Hilos\Database\Entity\Item\ContactBlock;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Schema\FrameworkExtensionGuard;
use Hilos\DataExport\DataExportAgentDaemon;
use Hilos\DataExport\DataExportHttp;
use Hilos\HilosException;
use Hilos\Status\StatusAgent;
use Hilos\Status\StatusSettingsCatalog;
use Hilos\Tables\Analytics\HilosAnalyticsActionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionListTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsPeopleTable;
use Hilos\Tables\Backup\HilosBackupHistoryTable;
use Hilos\Tables\ChangeLog\HilosChangeLogBatchesTable;
use Hilos\Tables\ChangeLog\HilosChangeLogFeedTable;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTable;
use Hilos\Tables\ChangeLog\HilosChangeLogNoisyColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTableColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTableTriggersTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTablesTable;
use Hilos\Tables\Communications\HilosNotificationDeliveriesTable;
use Hilos\Notification\Delivery\ChannelSettingsCatalog;
use Hilos\Notification\Delivery\DeliveryChannelSettings;
use Hilos\Notification\Delivery\DeliveryLogSettingsCatalog;
use Hilos\Tables\Legal\HilosPrivacyHistoryTable;
use Hilos\Tables\Legal\HilosTermsHistoryTable;
use Hilos\Tables\Logs\HilosLogKeysTable;
use Hilos\Tables\Logs\HilosLogNodesTable;
use Hilos\Tables\Logs\HilosLogRotationsTable;
use Hilos\Tables\Logs\HilosLogWorkersTable;
use Hilos\Tables\Daemon\HilosDaemonAgentsTable;
use Hilos\Tables\Daemon\HilosDaemonCronTable;
use Hilos\Tables\Daemon\HilosDaemonEnvKeysTable;
use Hilos\Tables\Daemon\HilosDaemonEnvMismatchTable;
use Hilos\Tables\Daemon\HilosDaemonEnvOrphansTable;
use Hilos\Tables\Daemon\HilosDaemonHttpRoutesTable;
use Hilos\Tables\Daemon\HilosDaemonPlacementTable;
use Hilos\Tables\Daemon\HilosDaemonWorkersTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceNodesTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceWordsTable;
use Hilos\Tables\ProtectedMode\HilosVerifierCircleTable;
use Hilos\Tables\Status\HilosStatusComponentsTable;
use Hilos\Tables\Status\HilosStatusHistoryTable;
use Hilos\Tables\Status\HilosStatusSubscribersTable;
use Hilos\Tables\Status\HilosStatusWorksTable;
use Hilos\Pages\Backup\DTO\BackupBulkDeleteActionDTO;
use Hilos\Pages\Backup\DTO\BackupCreateActionDTO;
use Hilos\Pages\Backup\DTO\BackupDeleteActionDTO;
use Hilos\Pages\Backup\DTO\BackupRestoreActionDTO;
use Hilos\Pages\Backup\DTO\BackupSetKeepActionDTO;
use Hilos\Pages\Daemon\DTO\HilosDaemonAgentRestartActionDTO;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Pages\DTO\SettingPresetApplyActionDTO;
use Hilos\Pages\Logs\DTO\LogsFollowStartActionDTO;
use Hilos\Pages\Logs\DTO\LogsFollowStopActionDTO;
use Hilos\Pages\Logs\DTO\LogsReadLinesActionDTO;
use Hilos\Pages\Logs\DTO\LogsTakeoutConfirmActionDTO;
use Hilos\Pages\Logs\DTO\LogsTakeoutUndoActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceCircleAddActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceCircleRemoveActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceDisableActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceEnableActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenancePassActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceRestoreCloseActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceRestoreOpenActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceRestorePassActionDTO;
use Hilos\ProtectedMode\DTO\MaintenanceRestoreControlDoneSignalData;
use Hilos\ProtectedMode\DTO\MaintenanceRestoreControlSignalData;
use Hilos\ProtectedMode\DTO\ManualMaintenancePassDoneSignalData;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;
use Hilos\Pages\Contacts\AbstractHilosPublicContactsPage;
use Hilos\Pages\Contacts\DTO\HilosContactAddActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockAddActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockDeleteActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockMoveActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockUpdateActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsContactDeleteActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsContactMoveActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsContactUpdateActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsContactVisibilitySetActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsIntroLineUpdateActionDTO;
use Hilos\Pages\Contacts\HilosAdminContactsBrowserList;
use Hilos\Pages\Contacts\HilosContactBlocksBrowserList;
use Hilos\Pages\Contacts\HilosPublicContactsBrowserList;
use Hilos\Pages\Profile\HilosProfileIdentitiesBrowserList;
use PHPUnit\Framework\TestCase;
use Hilos\Core\Agent\TopologyAgentFactory;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Guards the project-level hilos-website topology registry.
 *
 * Guards the home, the admin sections and the sign-in registry of the site: Settings, Contacts,
 * Analytics and Logs, password sign-in with registration closed, and the mail that carries the
 * codes with the notifications and the delivery journal it stands on.
 * Snapshots intentionally name every page and agent; a later activation must update them.
 */
final class HilosWebsiteTopologyRegistryTest extends TestCase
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

    /** The dependency snapshot stays a build input on an ordinary public page. */
    public function testLicenseDependenciesUsesThePublicIndexPageWithoutServerData(): void
    {
        self::assertSame('hilos_license_dependencies', LicenseDependenciesPage::PAGE);
        self::assertSame(LicenseDependenciesPage::class, Hilos::PAGES[LicenseDependenciesPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[LicenseDependenciesPage::PAGE]);
        self::assertSame(PageAccessLevel::PUBLIC, LicenseDependenciesPage::ACCESS_LEVEL);
        self::assertSame(PageReach::ROUTE, LicenseDependenciesPage::REACH);
        self::assertSame([], LicenseDependenciesPage::ACTIONS);
        self::assertSame([], LicenseDependenciesPage::SIGNALS);
        self::assertSame([], LicenseDependenciesPage::BROWSER);
        self::assertArrayNotHasKey(LicenseDependenciesPage::PAGE, Hilos::PAGE_TABLES);
        self::assertArrayNotHasKey(LicenseDependenciesPage::PAGE, HilosPageCatalog::CATALOG);
        self::assertArrayNotHasKey(LicenseDependenciesPage::PAGE, PageCatalog::pages());
        $factory = new HilosPageFactory($this->createStub(PageAgentInterface::class), Hilos::class);
        self::assertInstanceOf(LicenseDependenciesPage::class, $factory->getPage(LicenseDependenciesPage::PAGE));
    }

    /** Contacts activates its framework library pair, its schema units and the intro line with the site's own default. */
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

        // The fragment is folded in whole; the intro line keeps its type, rule and visibility
        // and carries the line the site's contacts were introduced with.
        $catalog = HilosWebsiteSettingsCatalog::getCatalog();
        self::assertSame([], array_diff_key(ContactsSettingsCatalog::getCatalog(), $catalog));
        self::assertSame(
            array_replace(
                ContactsSettingsCatalog::getCatalog()[ContactsSettingsCatalog::INTRO_LINE_KEY],
                [SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => 'Questions, ideas or work together — write to the author.'],
            ),
            $catalog[ContactsSettingsCatalog::INTRO_LINE_KEY],
        );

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
        self::assertSame(HilosPageConstants::HILOS_PUBLIC_CONTACTS, PublicContactsPage::PAGE);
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

    /** Every served profile section is the person's agent's and binds the common personal identity source once. */
    public function testEveryProfileSectionBindsTheIdentityList(): void
    {
        self::assertSame(
            HilosProfileIdentitiesBrowserList::class,
            Hilos::BROWSER_LISTS[HilosProfileIdentitiesBrowserList::LIST],
        );
        foreach ([
            ProfilePage::class,
            ProfileDataPage::class,
            ProfileSignInPage::class,
        ] as $page) {
            self::assertSame($page, Hilos::PAGES[$page::PAGE]);
            self::assertSame(HilosAgentType::HILOS_USER, $page::SUBSCRIPTION_AGENT_TYPE);
            self::assertSame(HilosAgentType::HILOS_USER, Hilos::getPageRoutes()[$page::PAGE]);
            self::assertSame([HilosProfileIdentitiesBrowserList::class], $page::REQUIRED_LISTS);
            self::assertSame(
                HilosProfileIdentitiesBrowserList::BINDING,
                Hilos::PAGE_LISTS[$page::PAGE][HilosProfileIdentitiesBrowserList::LIST],
            );
        }
    }

    /** Every profile page goes to the agent of the person behind the tab, and the link start follows its page there. */
    public function testProfilePagesNameThePersonBehindTheConnection(): void
    {
        $routes = Hilos::getPageAgentIndexRoutes();
        foreach ([
            ProfilePage::PAGE,
            ProfileDataPage::PAGE,
            ProfileSignInPage::PAGE,
        ] as $page) {
            self::assertSame(HilosAgentType::HILOS_USER, Hilos::getPageRoutes()[$page]);
            self::assertSame('session_user', $routes[$page]->source->value);
            self::assertNull($routes[$page]->param);
            self::assertSame(HilosAgentType::HILOS_USERS_LIBRARY, $routes[$page]->fallbackAgentType);
        }
        self::assertSame(
            HilosAgentType::HILOS_USER,
            Hilos::getActionAgentRoutes()[HilosSignalConstants::HILOS_LINK_OAUTH_START],
        );
    }

    public function testProfileDataPageIsServedByThePersonsAgentWithItsSources(): void
    {
        self::assertSame(ProfileDataPage::class, Hilos::PAGES[ProfileDataPage::PAGE]);
        self::assertSame(HilosAgentType::HILOS_USER, ProfileDataPage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(HilosAgentType::HILOS_USER, Hilos::getPageRoutes()[ProfileDataPage::PAGE]);
        self::assertSame(PageAccessLevel::AUTHENTICATED, ProfileDataPage::ACCESS_LEVEL);
        self::assertSame([HilosProfileIdentitiesBrowserList::class], ProfileDataPage::REQUIRED_LISTS);
        self::assertSame(
            [HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING],
            Hilos::PAGE_LISTS[ProfileDataPage::PAGE],
        );
        self::assertContains(HilosDbContext::dataExports, ProfileDataPage::READS_DB);

        $browser = new HilosWebsiteBrowserContext();
        $browser->bindHilosFacade(Hilos::class);
        $dbSources = $browser->dbSourceKeysOfPage(ProfileDataPage::PAGE);
        self::assertContains(HilosWebsiteDbContext::identities, $dbSources);
        self::assertContains(HilosWebsiteDbContext::passkeyCredentials, $dbSources);
        self::assertSame([HilosWebsiteRtContext::connections], $browser->rtSourceKeysOfPage(ProfileDataPage::PAGE));
    }

    public function testSessionNameChangesHaveOneAuthSessionOwner(): void
    {
        self::assertContains(HilosFeature::AUTH, Hilos::features());
        $owners = [];
        foreach (Hilos::AGENTS as $type => $entry) {
            $workerClass = AgentRegistry::workerClass($entry);
            if ($workerClass === null) {
                continue;
            }
            $claims = OwnershipDeclaration::rtCollectionsOf($workerClass);
            if (!array_key_exists(HilosProfileNameChange::RT_COLLECTION, $claims)) {
                continue;
            }
            self::assertSame(AgentScope::CLUSTER, AgentRegistry::scope($entry));
            $owners[$type] = $claims[HilosProfileNameChange::RT_COLLECTION]->asList();
        }
        self::assertSame([
            HilosAgentType::HILOS_SESSIONS_LIBRARY => TruthSourceOperation::ALL,
        ], $owners);
    }

    public function testWorkerFactoryReadsTheUsersLibraryVerdictDeclaration(): void
    {
        $manager = new ReflectionClass(HilosWebsiteWorkerManager::class)->newInstanceWithoutConstructor();
        $factory = new ReflectionMethod(HilosWebsiteWorkerManager::class, 'createPageSignalRouter');
        $name = new ReflectionProperty(PageSignalRouter::class, 'throttleVerdictSignal');
        $users = $factory->invoke($manager, TopologyAgentFactory::createWorker(Hilos::class, HilosAgentType::HILOS_USERS_LIBRARY, null));
        self::assertInstanceOf(PageSignalRouter::class, $users);
        self::assertSame(HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT, $name->getValue($users));
    }

    /** The archive address is answered by the export owner. */
    public function testDataExportHttpRoute(): void
    {
                self::assertSame(
            HilosAgentType::HILOS_DATA_EXPORT,
            Hilos::getHttpAgentRoutes()[HttpConstants::METHOD_GET][DataExportHttp::DOWNLOAD_PATH],
        );

    }

    /** The export runs once on the policy-selected node and has a worker of its own. */
    public function testDataExportAgentIsPolicyPlacedAndMonopolistic(): void
    {
        $entry = Hilos::AGENTS[HilosAgentType::HILOS_DATA_EXPORT];
        self::assertSame(DataExportAgent::class, AgentRegistry::workerClass($entry));
        self::assertSame(DataExportAgentDaemon::class, AgentRegistry::daemonClass($entry));
        self::assertSame(AgentPlacement::POLICY, AgentRegistry::placement($entry));
        self::assertTrue((new DataExportAgentDaemon())->requiresMonopolisticProcess());
    }

    public function testPageRegistryIncludesTheAdminSections(): void
    {
        $this->assertSame([
            MainPage::PAGE => MainPage::class,
            HistoryPage::PAGE => HistoryPage::class,
            FactoryPage::PAGE => FactoryPage::class,
            PipelinePage::PAGE => PipelinePage::class,
            ChecksPage::PAGE => ChecksPage::class,
            DarkPage::PAGE => DarkPage::class,
            DemosPage::PAGE => DemosPage::class,
            VideoPage::PAGE => VideoPage::class,
            DashboardPage::PAGE => DashboardPage::class,
            AnalyticsPage::PAGE => AnalyticsPage::class,
            BrowserSessionsPage::PAGE => BrowserSessionsPage::class,
            BrowserSessionPage::PAGE => BrowserSessionPage::class,
            PeoplePage::PAGE => PeoplePage::class,
            PersonPage::PAGE => PersonPage::class,
            LogsOverviewPage::PAGE => LogsOverviewPage::class,
            LogsKeysPage::PAGE => LogsKeysPage::class,
            LogsWorkersPage::PAGE => LogsWorkersPage::class,
            LogsRotationsPage::PAGE => LogsRotationsPage::class,
            LogsSettingsPage::PAGE => LogsSettingsPage::class,
            LogsViewPage::PAGE => LogsViewPage::class,
            DaemonPage::PAGE => DaemonPage::class,
            DaemonPlacementPage::PAGE => DaemonPlacementPage::class,
            DaemonNodePage::PAGE => DaemonNodePage::class,
            DaemonWorkersPage::PAGE => DaemonWorkersPage::class,
            DaemonAgentsPage::PAGE => DaemonAgentsPage::class,
            DaemonCronPage::PAGE => DaemonCronPage::class,
            DaemonWebsocketsPage::PAGE => DaemonWebsocketsPage::class,
            DaemonHttpServerPage::PAGE => DaemonHttpServerPage::class,
            DaemonEnvPage::PAGE => DaemonEnvPage::class,
            DaemonEnvOrphansPage::PAGE => DaemonEnvOrphansPage::class,
            DaemonEnvMismatchPage::PAGE => DaemonEnvMismatchPage::class,
            StatusPage::PAGE => StatusPage::class,
            StatusComponentsPage::PAGE => StatusComponentsPage::class,
            StatusSubscribersPage::PAGE => StatusSubscribersPage::class,
            StatusWorksPage::PAGE => StatusWorksPage::class,
            StatusHistoryPage::PAGE => StatusHistoryPage::class,
            MaintenancePage::PAGE => MaintenancePage::class,
            MaintenanceCirclePage::PAGE => MaintenanceCirclePage::class,
            MaintenanceWordsPage::PAGE => MaintenanceWordsPage::class,
            MaintenanceNodesPage::PAGE => MaintenanceNodesPage::class,
            ChangeLogDashboardPage::PAGE => ChangeLogDashboardPage::class,
            ChangeLogFeedPage::PAGE => ChangeLogFeedPage::class,
            ChangeLogNoisyPage::PAGE => ChangeLogNoisyPage::class,
            ChangeLogArchivePage::PAGE => ChangeLogArchivePage::class,
            ChangeLogTablesPage::PAGE => ChangeLogTablesPage::class,
            ChangeLogTablePage::PAGE => ChangeLogTablePage::class,
            ChangeLogTableColumnsPage::PAGE => ChangeLogTableColumnsPage::class,
            ChangeLogTableTriggersPage::PAGE => ChangeLogTableTriggersPage::class,
            ChangeLogTableHistoryPage::PAGE => ChangeLogTableHistoryPage::class,
            BackupPage::PAGE => BackupPage::class,
            CommunicationsDeliveriesPage::PAGE => CommunicationsDeliveriesPage::class,
            SettingsPage::PAGE => SettingsPage::class,
            ContactsPage::PAGE => ContactsPage::class,
            ProfilePage::PAGE => ProfilePage::class,
            ProfileDataPage::PAGE => ProfileDataPage::class,
            ProfileSignInPage::PAGE => ProfileSignInPage::class,
            AboutPage::PAGE => AboutPage::class,
            PublicContactsPage::PAGE => PublicContactsPage::class,
            TermsPage::PAGE => TermsPage::class,
            PrivacyPage::PAGE => PrivacyPage::class,
            TermsHistoryPage::PAGE => TermsHistoryPage::class,
            PrivacyHistoryPage::PAGE => PrivacyHistoryPage::class,
            LicensePage::PAGE => LicensePage::class,
            LicenseDependenciesPage::PAGE => LicenseDependenciesPage::class,
        ], Hilos::PAGES);
    }

    public function testComputedPageRoutesCoverEveryRegisteredPage(): void
    {
        $this->assertSame(array_keys(Hilos::PAGES), array_keys(Hilos::getPageRoutes()));
    }

    public function testPageRegistryKeysMatchPageClassConstants(): void
    {
        foreach (Hilos::PAGES as $page => $pageClass) {
            $this->assertSame($page, $pageClass::PAGE);
        }
    }

    /** The person agent is addressed by id and sleeps after the standard idle window. */
    public function testPersonAgentHasTheIndexedPolicyRegistryEntry(): void
    {
        $entry = Hilos::AGENTS[HilosAgentType::HILOS_USER];

        $this->assertSame(UserAgent::class, AgentRegistry::workerClass($entry));
        $this->assertSame(UserAgentDaemon::class, AgentRegistry::daemonClass($entry));
        $this->assertTrue(AgentRegistry::requiresIndex($entry));
        $this->assertSame(AgentScope::CLUSTER, AgentRegistry::scope($entry));
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement($entry));
        $this->assertSame(AgentRegistry::DEFAULT_IDLE_TIMEOUT_SEC, AgentRegistry::idleTimeout($entry));
        $daemon = new UserAgentDaemon('42');
        $this->assertSame('42', $daemon->getIndex());
        $this->assertFalse($daemon->requiresMonopolisticProcess());
    }

    public function testAgentRegistryEntriesAreConcreteAndConsistent(): void
    {
        foreach (Hilos::AGENTS as $agentType => $registryEntry) {
            $workerClass = AgentRegistry::workerClass($registryEntry);
            $daemonClass = AgentRegistry::daemonClass($registryEntry);

            $this->assertIsString($workerClass);
            $this->assertIsString($daemonClass);
            $this->assertTrue(class_exists($workerClass), "{$workerClass} must be a concrete worker class");
            $this->assertTrue(class_exists($daemonClass), "{$daemonClass} must be a concrete daemon class");
            $this->assertTrue(is_subclass_of($daemonClass, AbstractAgentDaemon::class));
            $this->assertSame($agentType, $workerClass::AGENT_TYPE);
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

    public function testAgentRegistryIncludesOnlyTheActivatedSections(): void
    {
        $this->assertSame([
            AgentType::WEBSITE,
            AgentType::HILOS_INDEX,
            AgentType::HILOS_ANALYTICS,
            AgentType::HILOS_CHANGE_LOG,
            AgentType::HILOS_CHANGE_LOG_ARCHIVER,
            AgentType::HILOS_LOGS,
            AgentType::HILOS_DAEMON,
            HilosAgentType::HILOS_DAEMON_NODE,
            HilosAgentType::HILOS_DAEMON_COLLECTOR,
            HilosAgentType::HILOS_STATUS,
            BackupAgent::AGENT_TYPE,
            HilosAgentType::HILOS_LOG_STORE,
            HilosAgentType::HILOS_LOG_CARRIER,
            HilosAgentType::HILOS_LOG_AGGREGATOR,
            HilosAgentType::HILOS_ANALYTICS_JOURNAL,
            HilosAgentType::HILOS_ANALYTICS_WRITER,
            HilosAgentType::HILOS_ANALYTICS_VISITS,
            HilosAgentType::HILOS_DATA_EXPORT,
            HilosAgentType::HILOS_SESSIONS_LIBRARY,
            HilosAgentType::HILOS_SETTINGS_LIBRARY,
            HilosAgentType::HILOS_CONTACTS_LIBRARY,
            HilosAgentType::HILOS_USER,
            HilosAgentType::HILOS_USERS_LIBRARY,
            HilosAgentType::HILOS_MAIL,
            HilosAgentType::HILOS_AUTH_THROTTLE,
            AgentType::HILOS_NOTIFICATIONS_LIBRARY,
        ], array_keys(Hilos::AGENTS));
    }

    public function testProjectAgentRoutes(): void
    {
        require_once InstalledVersions::getInstallPath('anlide/hilos') . '/framework/tests/Unit/ProjectAgentRoutes.php';

        ProjectAgentRoutes::assertMatches(Hilos::class, 'Demo\\HilosWebsite\\', [
            'signals' => [
                HilosSignalConstants::HILOS_SESSION_STATE => [AgentType::WEBSITE, SessionStateSignalData::class],
            ],
            'actions' => [],
            'commands' => [],
            'http' => [],
        ]);
    }

    public function testPageSubscriptionOwnersAreDeclaredByPageClasses(): void
    {
        $pageRoutes = Hilos::getPageRoutes();

        foreach (Hilos::PAGES as $page => $pageClass) {
            $this->assertSame($pageClass::SUBSCRIPTION_AGENT_TYPE, $pageRoutes[$page]);
            $this->assertNotSame('', $pageClass::SUBSCRIPTION_AGENT_TYPE, "{$page} must declare a subscription owner");
        }
    }

    public function testMainPageIsOwnedByTheAppAgent(): void
    {
        $this->assertSame(MainPage::class, Hilos::PAGES[PageConstants::MAIN]);
        $this->assertSame(AgentType::WEBSITE, MainPage::SUBSCRIPTION_AGENT_TYPE);
        $entry = Hilos::AGENTS[AgentType::WEBSITE];
        $this->assertSame(HilosWebsiteAgent::class, AgentRegistry::workerClass($entry));
        $this->assertSame(HilosWebsiteAgentDaemon::class, AgentRegistry::daemonClass($entry));
        $this->assertFalse(AgentRegistry::requiresIndex($entry));
        $this->assertTrue((new HilosWebsiteAgentDaemon())->requiresMonopolisticProcess());
    }

    public function testHistoryPageIsOwnedByTheAppAgent(): void
    {
        $this->assertSame(HistoryPage::class, Hilos::PAGES[PageConstants::HISTORY]);
        $this->assertSame(AgentType::WEBSITE, HistoryPage::SUBSCRIPTION_AGENT_TYPE);
    }

    public function testDemosPageIsOwnedByTheAppAgent(): void
    {
        $this->assertSame(DemosPage::class, Hilos::PAGES[PageConstants::DEMOS]);
        $this->assertSame(AgentType::WEBSITE, DemosPage::SUBSCRIPTION_AGENT_TYPE);
    }

    public function testVideoPageIsOwnedByTheAppAgent(): void
    {
        $this->assertSame(VideoPage::class, Hilos::PAGES[PageConstants::VIDEO]);
        $this->assertSame(AgentType::WEBSITE, VideoPage::SUBSCRIPTION_AGENT_TYPE);
    }

    public function testFactoryPagesAreOwnedByTheAppAgent(): void
    {
        $this->assertSame(FactoryPage::class, Hilos::PAGES[PageConstants::FACTORY]);
        $this->assertSame(PipelinePage::class, Hilos::PAGES[PageConstants::FACTORY_PIPELINE]);
        $this->assertSame(ChecksPage::class, Hilos::PAGES[PageConstants::FACTORY_CHECKS]);
        $this->assertSame(DarkPage::class, Hilos::PAGES[PageConstants::FACTORY_DARK]);
        $this->assertSame(AgentType::WEBSITE, FactoryPage::SUBSCRIPTION_AGENT_TYPE);
        $this->assertSame(AgentType::WEBSITE, PipelinePage::SUBSCRIPTION_AGENT_TYPE);
        $this->assertSame(AgentType::WEBSITE, ChecksPage::SUBSCRIPTION_AGENT_TYPE);
        $this->assertSame(AgentType::WEBSITE, DarkPage::SUBSCRIPTION_AGENT_TYPE);
    }

    public function testHilosPagesAreOwnedByTheIndexAgent(): void
    {
        $hilosPages = [
            DashboardPage::class,
            StatusPage::class,
            StatusComponentsPage::class,
            StatusSubscribersPage::class,
            StatusWorksPage::class,
            StatusHistoryPage::class,
            MaintenancePage::class,
            MaintenanceCirclePage::class,
            MaintenanceWordsPage::class,
            MaintenanceNodesPage::class,
            BackupPage::class,
            CommunicationsDeliveriesPage::class,
            SettingsPage::class,
            ContactsPage::class,
            AboutPage::class,
            PublicContactsPage::class,
            TermsPage::class,
            PrivacyPage::class,
            TermsHistoryPage::class,
            PrivacyHistoryPage::class,
            LicensePage::class,
            LicenseDependenciesPage::class,
        ];
        foreach ($hilosPages as $page) {
            $this->assertSame(AgentType::HILOS_INDEX, $page::SUBSCRIPTION_AGENT_TYPE);
        }
        $entry = Hilos::AGENTS[AgentType::HILOS_INDEX];
        $this->assertSame(DemoHilosAgent::class, AgentRegistry::workerClass($entry));
        $this->assertSame(DemoHilosAgentDaemon::class, AgentRegistry::daemonClass($entry));
        $this->assertFalse(AgentRegistry::requiresIndex($entry));
    }

    public function testAppOwnSurfaceStaysTransportOnly(): void
    {
        // The application's OWN surface is transport-only: its main page and worker push no
        // server-driven data. The admin tables belong to their features.
        //
        // The one frame the worker is addressed by is not its surface but the seam the sessions
        // moved behind (HIL-710): the library says what a session became, and this agent updates
        // the connection rows that belong to the project. The sweep frame is not declared, so the
        // library does not send it.
        $this->assertSame([], MainPage::ACTIONS);
        $this->assertSame([], MainPage::SIGNALS);
        $this->assertSame([], HistoryPage::ACTIONS);
        $this->assertSame([], HistoryPage::SIGNALS);
        $this->assertSame([], FactoryPage::ACTIONS);
        $this->assertSame([], FactoryPage::SIGNALS);
        $this->assertSame([], PipelinePage::ACTIONS);
        $this->assertSame([], PipelinePage::SIGNALS);
        $this->assertSame([], ChecksPage::ACTIONS);
        $this->assertSame([], ChecksPage::SIGNALS);
        $this->assertSame([], DarkPage::ACTIONS);
        $this->assertSame([], DarkPage::SIGNALS);
        $this->assertSame([], DemosPage::ACTIONS);
        $this->assertSame([], DemosPage::SIGNALS);
        $this->assertSame([], VideoPage::ACTIONS);
        $this->assertSame([], VideoPage::SIGNALS);
    }

    public function testSignInIsActivatedOnTheFrameworkLibrary(): void
    {
        // Sign-in is an activation, not a build (HIL-623): the demo declares the two features
        // and registers the framework library pairs. The preference actions below retain
        // point checks for their framework owner and typed payloads.
        $this->assertSame([
            HilosFeature::SETTINGS,
            HilosFeature::AUTH,
            HilosFeature::AUTH_THROTTLE,
            HilosFeature::ANALYTICS,
            HilosFeature::LOGS,
            HilosFeature::DAEMON,
            HilosFeature::STATUS,
            HilosFeature::CHANGE_LOG,
            HilosFeature::BACKUP,
            HilosFeature::NOTIFICATIONS,
            HilosFeature::NOTIFICATION_DELIVERY,
            HilosFeature::CONTACTS,
        ], Hilos::features());

        $this->assertSame(UsersLibraryAgent::class, AgentRegistry::workerClass(
            Hilos::AGENTS[HilosAgentType::HILOS_USERS_LIBRARY],
        ));
        $this->assertSame(UsersLibraryAgentDaemon::class, AgentRegistry::daemonClass(
            Hilos::AGENTS[HilosAgentType::HILOS_USERS_LIBRARY],
        ));
        $this->assertSame(SessionsLibraryAgent::class, AgentRegistry::workerClass(
            Hilos::AGENTS[HilosAgentType::HILOS_SESSIONS_LIBRARY],
        ));
        $this->assertSame(SessionsLibraryAgentDaemon::class, AgentRegistry::daemonClass(
            Hilos::AGENTS[HilosAgentType::HILOS_SESSIONS_LIBRARY],
        ));

                self::assertSame(
            HilosAgentType::HILOS_USERS_LIBRARY,
            Hilos::getAgentActionRoutes()[HilosSignalConstants::HILOS_THEME_PICK],
        );
        self::assertSame(
            HilosAgentType::HILOS_USERS_LIBRARY,
            Hilos::getAgentActionRoutes()[HilosSignalConstants::HILOS_TIME_ZONE_PICK],
        );
        self::assertSame(
            HilosAgentType::HILOS_USERS_LIBRARY,
            Hilos::getAgentActionRoutes()[HilosSignalConstants::HILOS_LANGUAGE_CHOICE],
        );

        $this->assertSame(ThemePickActionDTO::class,
            Hilos::getAgentActionDtoRoutes()[HilosSignalConstants::HILOS_THEME_PICK]);
        $this->assertSame(TimeZonePickActionDTO::class,
            Hilos::getAgentActionDtoRoutes()[HilosSignalConstants::HILOS_TIME_ZONE_PICK]);
        $this->assertSame(LanguageChoiceActionDTO::class,
            Hilos::getAgentActionDtoRoutes()[HilosSignalConstants::HILOS_LANGUAGE_CHOICE]);
        $this->assertSame(UserThemePickWriteDoneSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::HILOS_USER_THEME_PICK_DONE]);
        $this->assertSame(UserTimeZoneWriteSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE]);
        $this->assertSame('userId',
            Hilos::getAgentSignalIndexFields()[HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE]);
        $this->assertSame(UserLanguageWriteSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE]);
        $this->assertSame('userId',
            Hilos::getAgentSignalIndexFields()[HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE]);
        $this->assertSame(UserLastBrowserTimeZoneWriteSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::HILOS_USER_LAST_BROWSER_TIME_ZONE_WRITE]);
        $this->assertSame('userId',
            Hilos::getAgentSignalIndexFields()[HilosSignalConstants::HILOS_USER_LAST_BROWSER_TIME_ZONE_WRITE]);
        $this->assertSame(UserIdentityProviderNameWriteSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::HILOS_USER_IDENTITY_PROVIDER_NAME_WRITE]);
        $this->assertSame('userId',
            Hilos::getAgentSignalIndexFields()[HilosSignalConstants::HILOS_USER_IDENTITY_PROVIDER_NAME_WRITE]);
        $this->assertSame(UserTimeZoneWriteDoneSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE_DONE]);
        $this->assertSame(UserLanguageWriteDoneSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE]);
    }

    public function testSettingsAdminFeatureIsActivated(): void
    {
        $this->assertSame([
            HilosWebsiteTableContext::settings => HilosSettingsTable::class,
            HilosWebsiteTableContext::hilosTermsHistory => HilosTermsHistoryTable::class,
            HilosWebsiteTableContext::hilosPrivacyHistory => HilosPrivacyHistoryTable::class,
            HilosWebsiteTableContext::hilosAnalyticsActions => HilosAnalyticsActionsTable::class,
            HilosWebsiteTableContext::hilosAnalyticsBrowserSessionList => HilosAnalyticsBrowserSessionListTable::class,
            HilosWebsiteTableContext::hilosAnalyticsBrowserSessions => HilosAnalyticsBrowserSessionsTable::class,
            HilosWebsiteTableContext::hilosAnalyticsPeople => HilosAnalyticsPeopleTable::class,
            HilosWebsiteTableContext::hilosNotificationDeliveries => HilosNotificationDeliveriesTable::class,
            HilosWebsiteTableContext::hilosLogNodes => HilosLogNodesTable::class,
            HilosWebsiteTableContext::hilosLogKeys => HilosLogKeysTable::class,
            HilosWebsiteTableContext::hilosLogWorkers => HilosLogWorkersTable::class,
            HilosWebsiteTableContext::hilosLogRotations => HilosLogRotationsTable::class,
            HilosWebsiteTableContext::hilosDaemonCron => HilosDaemonCronTable::class,
            HilosWebsiteTableContext::hilosDaemonWorkers => HilosDaemonWorkersTable::class,
            HilosWebsiteTableContext::hilosDaemonEnvKeys => HilosDaemonEnvKeysTable::class,
            HilosWebsiteTableContext::hilosDaemonEnvOrphans => HilosDaemonEnvOrphansTable::class,
            HilosWebsiteTableContext::hilosDaemonAgents => HilosDaemonAgentsTable::class,
            HilosWebsiteTableContext::hilosDaemonEnvMismatch => HilosDaemonEnvMismatchTable::class,
            HilosWebsiteTableContext::hilosDaemonHttpRoutes => HilosDaemonHttpRoutesTable::class,
            HilosWebsiteTableContext::hilosDaemonPlacement => HilosDaemonPlacementTable::class,
            HilosWebsiteTableContext::hilosStatusComponents => HilosStatusComponentsTable::class,
            HilosWebsiteTableContext::hilosStatusSubscribers => HilosStatusSubscribersTable::class,
            HilosWebsiteTableContext::hilosStatusWorks => HilosStatusWorksTable::class,
            HilosWebsiteTableContext::hilosStatusHistory => HilosStatusHistoryTable::class,
            HilosWebsiteTableContext::hilosVerifierCircle => HilosVerifierCircleTable::class,
            HilosWebsiteTableContext::hilosMaintenanceWords => HilosMaintenanceWordsTable::class,
            HilosWebsiteTableContext::hilosMaintenanceNodes => HilosMaintenanceNodesTable::class,
            HilosWebsiteTableContext::hilosChangeLogFeed => HilosChangeLogFeedTable::class,
            HilosWebsiteTableContext::hilosChangeLogHistory => HilosChangeLogHistoryTable::class,
            HilosWebsiteTableContext::hilosChangeLogTableColumns => HilosChangeLogTableColumnsTable::class,
            HilosWebsiteTableContext::hilosChangeLogTableTriggers => HilosChangeLogTableTriggersTable::class,
            HilosWebsiteTableContext::hilosChangeLogBatches => HilosChangeLogBatchesTable::class,
            HilosWebsiteTableContext::hilosChangeLogNoisyColumns => HilosChangeLogNoisyColumnsTable::class,
            HilosWebsiteTableContext::hilosChangeLogTables => HilosChangeLogTablesTable::class,
            HilosWebsiteTableContext::hilosBackups => HilosBackupHistoryTable::class,
        ], Hilos::TABLES);
        $this->assertSame([], Hilos::BROWSER_TABLES);
        $this->assertSame([], Hilos::BROWSER_DATA);
        $this->assertSame([], Hilos::PAGE_DATA);
        $this->assertSame([NotificationsGroup::GROUP => NotificationsGroup::class], Hilos::GROUPS);
        $this->assertSame([
            BrowserSessionsPage::PAGE,
            BrowserSessionPage::PAGE,
            PeoplePage::PAGE,
            PersonPage::PAGE,
            LogsOverviewPage::PAGE,
            LogsKeysPage::PAGE,
            LogsWorkersPage::PAGE,
            LogsRotationsPage::PAGE,
            DaemonPlacementPage::PAGE,
            DaemonWorkersPage::PAGE,
            DaemonAgentsPage::PAGE,
            DaemonCronPage::PAGE,
            DaemonHttpServerPage::PAGE,
            DaemonEnvPage::PAGE,
            DaemonEnvOrphansPage::PAGE,
            DaemonEnvMismatchPage::PAGE,
            StatusComponentsPage::PAGE,
            StatusSubscribersPage::PAGE,
            StatusWorksPage::PAGE,
            StatusHistoryPage::PAGE,
            MaintenanceCirclePage::PAGE,
            MaintenanceWordsPage::PAGE,
            MaintenanceNodesPage::PAGE,
            ChangeLogFeedPage::PAGE,
            ChangeLogTablesPage::PAGE,
            ChangeLogNoisyPage::PAGE,
            ChangeLogArchivePage::PAGE,
            ChangeLogTableHistoryPage::PAGE,
            ChangeLogTableColumnsPage::PAGE,
            ChangeLogTableTriggersPage::PAGE,
            BackupPage::PAGE,
            CommunicationsDeliveriesPage::PAGE,
            SettingsPage::PAGE,
            TermsHistoryPage::PAGE,
            PrivacyHistoryPage::PAGE,
        ], array_keys(Hilos::PAGE_TABLES));
        $this->assertSame([HilosWebsiteTableContext::settings => []], Hilos::PAGE_TABLES[SettingsPage::PAGE]);
        $this->assertSame([HilosWebsiteTableContext::hilosTermsHistory => []], Hilos::PAGE_TABLES[TermsHistoryPage::PAGE]);
        $this->assertSame([HilosWebsiteTableContext::hilosPrivacyHistory => []], Hilos::PAGE_TABLES[PrivacyHistoryPage::PAGE]);

        $settingsLibrary = Hilos::AGENTS[HilosAgentType::HILOS_SETTINGS_LIBRARY];
        $this->assertSame(SettingsLibraryAgent::class, AgentRegistry::workerClass($settingsLibrary));
        $this->assertSame(SettingsLibraryAgentDaemon::class, AgentRegistry::daemonClass($settingsLibrary));
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement($settingsLibrary));
        $this->assertSame(
            array_replace(
                ChannelSettingsCatalog::entriesFor(HilosWebsiteDeliveryChannelRegistry::all()),
                [
                    DeliveryChannelSettings::enabledKey(MailDeliveryChannel::NAME) => [
                        SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_BOOLEAN,
                        SettingsCatalogConstants::CATALOG_ENTRY_ADMIN_VIEW_VISIBLE => true,
                        SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => true,
                    ],
                ],
                DeliveryLogSettingsCatalog::getCatalog(),
                LogSettingsCatalog::getCatalog(),
                StatusSettingsCatalog::getCatalog(),
                AnalyticsSettingsCatalog::getCatalog(),
                AuthThrottleSettingsCatalog::getCatalog(),
                ChangeLogSettingsCatalog::getCatalog(),
                ContactsSettingsCatalog::getCatalog(),
                [
                    ContactsSettingsCatalog::INTRO_LINE_KEY => [
                        SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_STRING,
                        SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => 'Questions, ideas or work together — write to the author.',
                        SettingsCatalogConstants::CATALOG_ENTRY_ADMIN_VIEW_VISIBLE => true,
                        SettingsCatalogConstants::CATALOG_ENTRY_RULE => ContactsIntroLineRule::class,
                    ],
                ],
                CopyrightSettingsCatalog::entriesFor('Hilos'),
            ),
            HilosWebsiteSettingsCatalog::getCatalog(),
        );
        $this->assertArrayNotHasKey(SettingsCatalogConstants::STUB_KEY_EXAMPLE_STRING, HilosWebsiteSettingsCatalog::getCatalog());
    }

    /** Registration is closed: the one account is handed out by a command and signs in with a password. */
    public function testTheMethodDirectoryWiresOnlyThePasswordAndClosesRegistration(): void
    {
        self::assertSame(HilosWebsiteAuthMethodDirectory::class, Hilos::authMethodDirectoryClass());
        self::assertSame([AuthMethodKey::PASSWORD], HilosWebsiteAuthMethodDirectory::keys());
        self::assertFalse(HilosWebsiteAuthMethodDirectory::opensRegistration());
    }

    /** The auth throttle the site activates runs once, on the policy-selected node. */
    public function testAuthThrottleIsActivated(): void
    {
        self::assertContains(HilosFeature::AUTH_THROTTLE, Hilos::features());
        $entry = Hilos::AGENTS[HilosAgentType::HILOS_AUTH_THROTTLE];
        self::assertSame(AuthThrottleAgent::class, AgentRegistry::workerClass($entry));
        self::assertSame(AuthThrottleAgentDaemon::class, AgentRegistry::daemonClass($entry));
        self::assertSame(AgentScope::CLUSTER, AgentRegistry::scope($entry));
        self::assertSame(AgentPlacement::POLICY, AgentRegistry::placement($entry));
    }

    /**
     * The codes of a password reset and of an added password leave by mail, over the one email
     * channel of the delivery journal; the notifications the journal stands on are declared too.
     */
    public function testMailCarriesTheCodesOverTheEmailChannelOfTheDeliveryJournal(): void
    {
        self::assertContains(HilosFeature::NOTIFICATIONS, Hilos::features());
        self::assertContains(HilosFeature::NOTIFICATION_DELIVERY, Hilos::features());
        self::assertSame(HilosWebsiteDeliveryChannelRegistry::class, Hilos::notificationChannelRegistryClass());
        self::assertSame([MailDeliveryChannel::NAME], array_keys(HilosWebsiteDeliveryChannelRegistry::all()));
        $mail = Hilos::AGENTS[HilosAgentType::HILOS_MAIL];
        self::assertSame(MailDeliveryChannelAgent::class, AgentRegistry::workerClass($mail));
        self::assertSame(MailDeliveryChannelAgentDaemon::class, AgentRegistry::daemonClass($mail));
        self::assertTrue(AgentRegistry::requiresIndex($mail));
        self::assertSame(AgentPlacement::POLICY, AgentRegistry::placement($mail));
        $library = Hilos::AGENTS[AgentType::HILOS_NOTIFICATIONS_LIBRARY];
        self::assertSame(NotificationsLibraryAgent::class, AgentRegistry::workerClass($library));
        self::assertSame(NotificationsLibraryAgentDaemon::class, AgentRegistry::daemonClass($library));
        self::assertSame(AgentPlacement::POLICY, AgentRegistry::placement($library));
        self::assertSame(AgentType::HILOS_NOTIFICATIONS_LIBRARY, NotificationsGroup::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(
            [HilosWebsiteTableContext::hilosNotificationDeliveries => []],
            Hilos::PAGE_TABLES[CommunicationsDeliveriesPage::PAGE],
        );
        self::assertSame(
            HilosDeliveryRetryActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::COMMUNICATIONS_DELIVERY_RETRY],
        );
        self::assertSame(
            HandoverAnswerSignalData::class,
            Hilos::getPageSignalDtoRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::HILOS_DELIVERY_RETRY_DONE],
        );
        self::assertArrayNotHasKey(HilosPageConstants::HILOS_COMMUNICATIONS, Hilos::PAGES);
        self::assertArrayNotHasKey(HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL, Hilos::PAGES);
        self::assertArrayNotHasKey(HilosPageConstants::HILOS_PROFILE_NOTIFICATIONS, Hilos::PAGES);
        self::assertArrayNotHasKey(HilosSignalConstants::COMMUNICATIONS_CHANNEL_SET, Hilos::getPageActionRoutes());
    }

    /** Keeps public history pages bound to their index owner and existing text actions. */
    public function testPublicLegalHistoryUsesIndexPagesAndSeparatePublicTables(): void
    {
        self::assertSame(TermsHistoryPage::class, Hilos::PAGES[TermsHistoryPage::PAGE]);
        self::assertSame(PrivacyHistoryPage::class, Hilos::PAGES[PrivacyHistoryPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[TermsHistoryPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[PrivacyHistoryPage::PAGE]);
        self::assertSame(HilosTermsHistoryTable::class, Hilos::TABLES[HilosWebsiteTableContext::hilosTermsHistory]);
        self::assertSame(HilosPrivacyHistoryTable::class, Hilos::TABLES[HilosWebsiteTableContext::hilosPrivacyHistory]);
        self::assertSame([HilosWebsiteTableContext::hilosTermsHistory => []], Hilos::PAGE_TABLES[TermsHistoryPage::PAGE]);
        self::assertSame([HilosWebsiteTableContext::hilosPrivacyHistory => []], Hilos::PAGE_TABLES[PrivacyHistoryPage::PAGE]);
        self::assertSame([], TermsHistoryPage::ACTIONS);
        self::assertSame([], PrivacyHistoryPage::ACTIONS);
        self::assertSame('hilos_terms', Hilos::getPageActionRoutes()[HilosSignalConstants::HILOS_TERMS_REVISION_TEXT]);
        self::assertSame('hilos_privacy', Hilos::getPageActionRoutes()[HilosSignalConstants::HILOS_PRIVACY_REVISION_TEXT]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getActionAgentRoutes()[HilosSignalConstants::HILOS_TERMS_REVISION_TEXT]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getActionAgentRoutes()[HilosSignalConstants::HILOS_PRIVACY_REVISION_TEXT]);
    }

    public function testPublicPrivacyReadUsesTheExistingPageOwner(): void
    {
        $this->assertSame(
            HilosPageConstants::HILOS_PRIVACY,
            Hilos::getPageActionRoutes()[HilosSignalConstants::HILOS_PRIVACY_REVISION_TEXT],
        );
        $this->assertSame(
            AgentType::HILOS_INDEX,
            Hilos::getActionAgentRoutes()[HilosSignalConstants::HILOS_PRIVACY_REVISION_TEXT],
        );
    }

    public function testTimeZoneChoiceRequiresAuthentication(): void
    {
        $agentClass = AgentRegistry::workerClass(Hilos::AGENTS[HilosAgentType::HILOS_USERS_LIBRARY]);
        self::assertNotNull($agentClass);
        self::assertContains(HilosSignalConstants::HILOS_TIME_ZONE_PICK, $agentClass::AUTH_ACTIONS);
    }

    public function testLanguageChoiceRequiresAuthentication(): void
    {
        $agentClass = AgentRegistry::workerClass(Hilos::AGENTS[HilosAgentType::HILOS_USERS_LIBRARY]);
        self::assertNotNull($agentClass);
        self::assertContains(HilosSignalConstants::HILOS_LANGUAGE_CHOICE, $agentClass::AUTH_ACTIONS);
    }

    public function testProjectTopologyPassesStartupValidation(): void
    {
        // The first check init() runs, and the one every project boots under. It judges
        // this project's real registry, unlike the framework's TopologyValidatorTest, which
        // only runs it against invented fixture facades.
        Hilos::validateTopology();

        $this->addToAssertionCount(1);
    }

    /**
     * The independent ceiling permits only prescribed DB transitions to retire; startup checks the exact vector.
     */
    public function testSharedOwnershipDebtDoesNotGrow(): void
    {
        $ceiling = [];
        foreach (Hilos::SHARED_DB_OWNERS as $collection => $pending) {
            $this->assertArrayHasKey($collection, $ceiling);
            $this->assertNotEmpty($pending);
            $this->assertSame(array_values(array_intersect($ceiling[$collection], $pending)), $pending);
        }
        Hilos::validateTopology();
        $this->assertSame([], Hilos::SHARED_RT_OWNERS);
    }

    /** Checks the project's complete activation of the framework Analytics section. */
    public function testAnalyticsFeatureIsActivated(): void
    {
        $this->assertContains(HilosFeature::ANALYTICS, Hilos::features());
        $this->assertSame(AnalyticsPage::class, Hilos::PAGES[AnalyticsPage::PAGE]);
        $this->assertSame(AgentType::HILOS_ANALYTICS, AnalyticsPage::SUBSCRIPTION_AGENT_TYPE);
        $this->assertSame(
            HilosAnalyticsActionsTable::class,
            Hilos::TABLES[HilosWebsiteTableContext::hilosAnalyticsActions],
        );
        $this->assertSame(
            HilosAnalyticsBrowserSessionsTable::class,
            Hilos::TABLES[HilosWebsiteTableContext::hilosAnalyticsBrowserSessions],
        );

        $reader = Hilos::AGENTS[AgentType::HILOS_ANALYTICS];
        $this->assertSame(DemoHilosAnalyticsAgent::class, AgentRegistry::workerClass($reader));
        $this->assertSame(DemoHilosAnalyticsAgentDaemon::class, AgentRegistry::daemonClass($reader));
        $this->assertTrue((new DemoHilosAnalyticsAgentDaemon())->requiresMonopolisticProcess());
        $this->assertArrayNotHasKey(AgentRegistryKey::SCOPE, $reader);
        $this->assertArrayNotHasKey(AgentRegistryKey::PLACEMENT, $reader);
        $this->assertSame(AgentScope::CLUSTER, AgentRegistry::scope($reader));
        $this->assertSame(AgentPlacement::LEADER, AgentRegistry::placement($reader));

        $journal = Hilos::AGENTS[HilosAgentType::HILOS_ANALYTICS_JOURNAL];
        $this->assertSame(AnalyticsJournalAgent::class, AgentRegistry::workerClass($journal));
        $this->assertSame(AnalyticsJournalAgentDaemon::class, AgentRegistry::daemonClass($journal));
        $this->assertSame(AgentScope::NODE, AgentRegistry::scope($journal));

        $writer = Hilos::AGENTS[HilosAgentType::HILOS_ANALYTICS_WRITER];
        $this->assertSame(AnalyticsWriterAgent::class, AgentRegistry::workerClass($writer));
        $this->assertSame(AnalyticsWriterAgentDaemon::class, AgentRegistry::daemonClass($writer));
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement($writer));

        $journalDtos = Hilos::getAgentSignalDtoRoutes();
        $this->assertSame(AnalyticsJournalAppendSignalData::class, $journalDtos[HilosSignalConstants::ANALYTICS_JOURNAL_APPEND]);
        $this->assertSame(AnalyticsJournalReadSignalData::class, $journalDtos[HilosSignalConstants::ANALYTICS_JOURNAL_READ]);
        $this->assertSame(AnalyticsJournalLoadedSignalData::class, $journalDtos[HilosSignalConstants::ANALYTICS_JOURNAL_LOADED]);
        $this->assertSame(AnalyticsJournalPortionSignalData::class, $journalDtos[HilosSignalConstants::ANALYTICS_JOURNAL_PORTION]);
        $this->assertSame(AnalyticsJournalReadySignalData::class, $journalDtos[HilosSignalConstants::ANALYTICS_JOURNAL_READY]);
        $this->assertSame(AnalyticsJournalProgressSignalData::class, $journalDtos[HilosSignalConstants::ANALYTICS_JOURNAL_PROGRESS]);
        $nodeFields = Hilos::getAgentSignalNodeFields();
        $this->assertSame(AnalyticsJournalReadSignalData::nodeId, $nodeFields[HilosSignalConstants::ANALYTICS_JOURNAL_READ]);
        $this->assertSame(AnalyticsJournalLoadedSignalData::nodeId, $nodeFields[HilosSignalConstants::ANALYTICS_JOURNAL_LOADED]);
    }

    /** The numeric browser-session page uses the Analytics owner and its existing action table. */
    public function testAnalyticsBrowserSessionPageIsWired(): void
    {
        self::assertSame(BrowserSessionPage::class, Hilos::PAGES[BrowserSessionPage::PAGE]);
        self::assertSame(AgentType::HILOS_ANALYTICS, Hilos::getPageRoutes()[BrowserSessionPage::PAGE]);
        self::assertSame([HilosWebsiteTableContext::hilosAnalyticsActions => []], Hilos::PAGE_TABLES[BrowserSessionPage::PAGE]);
    }

    /** The period sessions list uses the Analytics owner and its own table, beside the person's sessions table. */
    public function testAnalyticsBrowserSessionsPageIsWired(): void
    {
        self::assertSame(BrowserSessionsPage::class, Hilos::PAGES[BrowserSessionsPage::PAGE]);
        self::assertSame(AgentType::HILOS_ANALYTICS, BrowserSessionsPage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(AgentType::HILOS_ANALYTICS, Hilos::getPageRoutes()[BrowserSessionsPage::PAGE]);
        self::assertSame(
            HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_ANALYTICS_BROWSER_SESSIONS,
            BrowserSessionsPage::BROWSER[BrowserConfigKey::SIGNAL],
        );
        self::assertSame(
            HilosAnalyticsBrowserSessionListTable::TABLE,
            HilosWebsiteTableContext::hilosAnalyticsBrowserSessionList,
        );
        self::assertSame(
            HilosAnalyticsBrowserSessionListTable::class,
            Hilos::TABLES[HilosWebsiteTableContext::hilosAnalyticsBrowserSessionList],
        );
        self::assertSame(
            [HilosWebsiteTableContext::hilosAnalyticsBrowserSessionList => []],
            Hilos::PAGE_TABLES[BrowserSessionsPage::PAGE],
        );
        self::assertSame(
            [HilosWebsiteTableContext::hilosAnalyticsBrowserSessions => []],
            Hilos::PAGE_TABLES[PersonPage::PAGE],
        );
    }

    /** The People list uses the framework table and the Analytics agent's browser signal. */
    public function testAnalyticsPeoplePageIsWired(): void
    {
        self::assertSame(PeoplePage::class, Hilos::PAGES[PeoplePage::PAGE]);
        self::assertSame(AgentType::HILOS_ANALYTICS, PeoplePage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(AgentType::HILOS_ANALYTICS, Hilos::getPageRoutes()[PeoplePage::PAGE]);
        self::assertSame([
            BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_ANALYTICS_PEOPLE,
        ], PeoplePage::BROWSER);
        self::assertSame(HilosAnalyticsPeopleTable::TABLE, HilosWebsiteTableContext::hilosAnalyticsPeople);
        self::assertSame(
            HilosAnalyticsPeopleTable::class,
            Hilos::TABLES[HilosWebsiteTableContext::hilosAnalyticsPeople],
        );
        self::assertSame([
            HilosWebsiteTableContext::hilosAnalyticsPeople => [],
        ], Hilos::PAGE_TABLES[PeoplePage::PAGE]);
    }

    /** The person's sessions page uses the Analytics owner and its existing sessions table. */
    public function testAnalyticsPersonPageIsWired(): void
    {
        self::assertSame(PersonPage::class, Hilos::PAGES[PersonPage::PAGE]);
        self::assertSame(AgentType::HILOS_ANALYTICS, Hilos::getPageRoutes()[PersonPage::PAGE]);
        self::assertSame([HilosWebsiteTableContext::hilosAnalyticsBrowserSessions => []], Hilos::PAGE_TABLES[PersonPage::PAGE]);
    }

    /** The six ADMIN Logs pages on the section agent, its page head, four agent pairs and four tables. */
    public function testLogsAdminFeatureIsActivated(): void
    {
        self::assertContains(HilosFeature::LOGS, Hilos::features());

        $logPages = [
            LogsOverviewPage::PAGE => LogsOverviewPage::class,
            LogsKeysPage::PAGE => LogsKeysPage::class,
            LogsWorkersPage::PAGE => LogsWorkersPage::class,
            LogsRotationsPage::PAGE => LogsRotationsPage::class,
            LogsSettingsPage::PAGE => LogsSettingsPage::class,
            LogsViewPage::PAGE => LogsViewPage::class,
        ];
        self::assertSame($logPages, array_intersect_key(Hilos::PAGES, $logPages));
        $pageRoutes = Hilos::getPageRoutes();
        foreach ($logPages as $page => $pageClass) {
            self::assertSame(PageAccessLevel::ADMIN, $pageClass::ACCESS_LEVEL);
            self::assertSame(AgentType::HILOS_LOGS, $pageClass::SUBSCRIPTION_AGENT_TYPE);
            self::assertSame(AgentType::HILOS_LOGS, $pageRoutes[$page]);
        }

        $catalogPages = PageCatalog::pages();
        self::assertArrayHasKey(HilosPageConstants::HILOS_LOGS, $catalogPages);
        self::assertTrue($catalogPages[HilosPageConstants::HILOS_LOGS][PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD]);
        self::assertSame(
            array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_LOGS],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ),
            $catalogPages[HilosPageConstants::HILOS_LOGS],
        );

        $section = Hilos::AGENTS[AgentType::HILOS_LOGS];
        self::assertSame(DemoHilosLogsAgent::class, AgentRegistry::workerClass($section));
        self::assertSame(DemoHilosLogsAgentDaemon::class, AgentRegistry::daemonClass($section));
        self::assertSame(AgentScope::CLUSTER, AgentRegistry::scope($section));
        self::assertSame(AgentPlacement::LEADER, AgentRegistry::placement($section));
        self::assertTrue((new DemoHilosLogsAgentDaemon())->requiresMonopolisticProcess());

        $store = Hilos::AGENTS[HilosAgentType::HILOS_LOG_STORE];
        self::assertSame(LogStoreAgent::class, AgentRegistry::workerClass($store));
        self::assertSame(LogStoreAgentDaemon::class, AgentRegistry::daemonClass($store));
        self::assertSame(AgentScope::NODE, AgentRegistry::scope($store));
        self::assertTrue((new LogStoreAgentDaemon())->requiresMonopolisticProcess());

        $carrier = Hilos::AGENTS[HilosAgentType::HILOS_LOG_CARRIER];
        self::assertSame(LogCarrierAgent::class, AgentRegistry::workerClass($carrier));
        self::assertSame(LogCarrierAgentDaemon::class, AgentRegistry::daemonClass($carrier));
        self::assertSame(AgentScope::NODE, AgentRegistry::scope($carrier));
        self::assertTrue((new LogCarrierAgentDaemon())->requiresMonopolisticProcess());

        $aggregator = Hilos::AGENTS[HilosAgentType::HILOS_LOG_AGGREGATOR];
        self::assertSame(LogAggregatorAgent::class, AgentRegistry::workerClass($aggregator));
        self::assertSame(LogAggregatorAgentDaemon::class, AgentRegistry::daemonClass($aggregator));
        self::assertSame(AgentScope::CLUSTER, AgentRegistry::scope($aggregator));
        self::assertSame(AgentPlacement::POLICY, AgentRegistry::placement($aggregator));
        self::assertFalse((new LogAggregatorAgentDaemon())->requiresMonopolisticProcess());

        foreach ([
            LogsOverviewPage::PAGE => [HilosWebsiteTableContext::hilosLogNodes, HilosLogNodesTable::class],
            LogsKeysPage::PAGE => [HilosWebsiteTableContext::hilosLogKeys, HilosLogKeysTable::class],
            LogsWorkersPage::PAGE => [HilosWebsiteTableContext::hilosLogWorkers, HilosLogWorkersTable::class],
            LogsRotationsPage::PAGE => [HilosWebsiteTableContext::hilosLogRotations, HilosLogRotationsTable::class],
        ] as $page => [$table, $tableClass]) {
            self::assertSame($tableClass, Hilos::TABLES[$table]);
            self::assertSame([$table => []], Hilos::PAGE_TABLES[$page]);
        }
        self::assertArrayNotHasKey(LogsViewPage::PAGE, Hilos::PAGE_TABLES);
        self::assertArrayNotHasKey(LogsSettingsPage::PAGE, Hilos::PAGE_TABLES);
    }

    /** The eleven Daemon pages, subscriptions, three agent placements and table bindings. */
    public function testDaemonAdminFeatureIsActivated(): void
    {
        self::assertContains(HilosFeature::DAEMON, Hilos::features());

        $pages = [
            DaemonPage::class,
            DaemonPlacementPage::class,
            DaemonNodePage::class,
            DaemonWorkersPage::class,
            DaemonAgentsPage::class,
            DaemonCronPage::class,
            DaemonWebsocketsPage::class,
            DaemonHttpServerPage::class,
            DaemonEnvPage::class,
            DaemonEnvOrphansPage::class,
            DaemonEnvMismatchPage::class,
        ];
        foreach ($pages as $pageClass) {
            self::assertSame($pageClass, Hilos::PAGES[$pageClass::PAGE]);
            self::assertSame(PageAccessLevel::ADMIN, $pageClass::ACCESS_LEVEL);
        }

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
        ] as $pageClass) {
            self::assertSame(AgentType::HILOS_DAEMON, $pageClass::SUBSCRIPTION_AGENT_TYPE);
            self::assertSame(AgentType::HILOS_DAEMON, Hilos::getPageRoutes()[$pageClass::PAGE]);
        }

        $indexRoutes = Hilos::getPageAgentIndexRoutes();
        self::assertSame([
            DaemonEnvPage::PAGE,
            DaemonEnvOrphansPage::PAGE,
            ProfilePage::PAGE,
            ProfileDataPage::PAGE,
            ProfileSignInPage::PAGE,
        ], array_keys($indexRoutes));
        foreach ([DaemonEnvPage::PAGE, DaemonEnvOrphansPage::PAGE] as $page) {
            self::assertSame('node_param', $indexRoutes[$page]->source->value);
            self::assertSame('nodeId', $indexRoutes[$page]->param);
            self::assertSame(HilosAgentType::HILOS_DAEMON, $indexRoutes[$page]->fallbackAgentType);
            self::assertSame(HilosAgentType::HILOS_DAEMON_NODE, Hilos::getPageRoutes()[$page]);
        }

        $section = Hilos::AGENTS[AgentType::HILOS_DAEMON];
        self::assertSame(DemoHilosDaemonAgent::class, AgentRegistry::workerClass($section));
        self::assertSame(DemoHilosDaemonAgentDaemon::class, AgentRegistry::daemonClass($section));
        self::assertSame(AgentScope::CLUSTER, AgentRegistry::scope($section));
        self::assertSame(AgentPlacement::LEADER, AgentRegistry::placement($section));
        self::assertFalse(AgentRegistry::requiresIndex($section));
        self::assertFalse((new DemoHilosDaemonAgentDaemon())->requiresMonopolisticProcess());

        $nodeAgent = Hilos::AGENTS[HilosAgentType::HILOS_DAEMON_NODE];
        self::assertSame(DaemonNodeAgent::class, AgentRegistry::workerClass($nodeAgent));
        self::assertSame(DaemonNodeAgentDaemon::class, AgentRegistry::daemonClass($nodeAgent));
        self::assertSame(AgentScope::NODE, AgentRegistry::scope($nodeAgent));
        self::assertFalse(AgentRegistry::requiresIndex($nodeAgent));
        self::assertFalse((new DaemonNodeAgentDaemon())->requiresMonopolisticProcess());

        $collector = Hilos::AGENTS[HilosAgentType::HILOS_DAEMON_COLLECTOR];
        self::assertSame(DaemonCollectorAgent::class, AgentRegistry::workerClass($collector));
        self::assertSame(DaemonCollectorAgentDaemon::class, AgentRegistry::daemonClass($collector));
        self::assertSame(AgentScope::CLUSTER, AgentRegistry::scope($collector));
        self::assertSame(AgentPlacement::POLICY, AgentRegistry::placement($collector));
        self::assertFalse(AgentRegistry::requiresIndex($collector));
        self::assertFalse((new DaemonCollectorAgentDaemon())->requiresMonopolisticProcess());

        foreach ([
            DaemonPlacementPage::PAGE => [HilosWebsiteTableContext::hilosDaemonPlacement, HilosDaemonPlacementTable::class],
            DaemonWorkersPage::PAGE => [HilosWebsiteTableContext::hilosDaemonWorkers, HilosDaemonWorkersTable::class],
            DaemonAgentsPage::PAGE => [HilosWebsiteTableContext::hilosDaemonAgents, HilosDaemonAgentsTable::class],
            DaemonCronPage::PAGE => [HilosWebsiteTableContext::hilosDaemonCron, HilosDaemonCronTable::class],
            DaemonHttpServerPage::PAGE => [HilosWebsiteTableContext::hilosDaemonHttpRoutes, HilosDaemonHttpRoutesTable::class],
            DaemonEnvPage::PAGE => [HilosWebsiteTableContext::hilosDaemonEnvKeys, HilosDaemonEnvKeysTable::class],
            DaemonEnvOrphansPage::PAGE => [HilosWebsiteTableContext::hilosDaemonEnvOrphans, HilosDaemonEnvOrphansTable::class],
            DaemonEnvMismatchPage::PAGE => [HilosWebsiteTableContext::hilosDaemonEnvMismatch, HilosDaemonEnvMismatchTable::class],
        ] as $page => [$table, $tableClass]) {
            self::assertSame($tableClass, Hilos::TABLES[$table]);
            self::assertSame([$table => []], Hilos::PAGE_TABLES[$page]);
        }
        self::assertArrayNotHasKey(DaemonPage::PAGE, Hilos::PAGE_TABLES);
        self::assertArrayNotHasKey(DaemonNodePage::PAGE, Hilos::PAGE_TABLES);
        self::assertArrayNotHasKey(DaemonWebsocketsPage::PAGE, Hilos::PAGE_TABLES);
    }

    /** The five Status pages, their tables, the owner pair, the settings fragment and the site's own component. */
    public function testStatusAdminFeatureIsActivated(): void
    {
        self::assertContains(HilosFeature::STATUS, Hilos::features());

        foreach ([
            StatusPage::class,
            StatusComponentsPage::class,
            StatusSubscribersPage::class,
            StatusWorksPage::class,
            StatusHistoryPage::class,
        ] as $pageClass) {
            self::assertSame($pageClass, Hilos::PAGES[$pageClass::PAGE]);
            self::assertSame(PageAccessLevel::ADMIN, $pageClass::ACCESS_LEVEL);
            self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[$pageClass::PAGE]);
        }

        $owner = Hilos::AGENTS[HilosAgentType::HILOS_STATUS];
        self::assertSame(AgentScope::CLUSTER, AgentRegistry::scope($owner));
        self::assertSame(AgentPlacement::POLICY, AgentRegistry::placement($owner));
        self::assertFalse(AgentRegistry::requiresIndex($owner));
        self::assertNull(AgentRegistry::idleTimeout($owner));
        self::assertSame(
            StatusAgent::class,
            TopologyAgentFactory::createWorker(Hilos::class, HilosAgentType::HILOS_STATUS, null)::class,
        );
        $daemon = TopologyAgentFactory::createDaemon(Hilos::class, HilosAgentType::HILOS_STATUS, null);
        self::assertSame(StatusAgentDaemon::class, $daemon::class);
        self::assertFalse($daemon->requiresMonopolisticProcess());

        foreach ([
            StatusComponentsPage::PAGE => [HilosWebsiteTableContext::hilosStatusComponents, HilosStatusComponentsTable::class],
            StatusSubscribersPage::PAGE => [HilosWebsiteTableContext::hilosStatusSubscribers, HilosStatusSubscribersTable::class],
            StatusWorksPage::PAGE => [HilosWebsiteTableContext::hilosStatusWorks, HilosStatusWorksTable::class],
            StatusHistoryPage::PAGE => [HilosWebsiteTableContext::hilosStatusHistory, HilosStatusHistoryTable::class],
        ] as $page => [$table, $tableClass]) {
            self::assertSame($tableClass, Hilos::TABLES[$table]);
            self::assertSame([$table => []], Hilos::PAGE_TABLES[$page]);
        }
        self::assertArrayNotHasKey(StatusPage::PAGE, Hilos::PAGE_TABLES);

        self::assertSame(
            StatusSettingsCatalog::getCatalog(),
            array_intersect_key(HilosWebsiteSettingsCatalog::getCatalog(), StatusSettingsCatalog::getCatalog()),
        );

        // Without its own declaration the site would start all the same and show the fallback
        // "Service" component, watched on the index agent instead of the public pages' agent.
        $components = iterator_to_array(Hilos::statusComponentsOf(Hilos::class));
        self::assertSame(['website'], array_keys($components));
        $website = $components['website'];
        self::assertSame('website', $website->componentKey);
        self::assertSame('Website', $website->name);
        self::assertSame('Public pages of the Hilos website.', $website->description);
        self::assertSame(AgentType::WEBSITE, $website->agentType);
        self::assertSame(AgentScope::CLUSTER, $website->scope);
        self::assertSame(AgentPlacement::LEADER, $website->placement);
    }

    public function testMaintenanceAdminPagesAndTablesAreRegistered(): void
    {
        $pageRoutes = Hilos::getPageRoutes();
        foreach ([
            HilosPageConstants::HILOS_MAINTENANCE => MaintenancePage::class,
            HilosPageConstants::HILOS_MAINTENANCE_CIRCLE => MaintenanceCirclePage::class,
            HilosPageConstants::HILOS_MAINTENANCE_WORDS => MaintenanceWordsPage::class,
            HilosPageConstants::HILOS_MAINTENANCE_NODES => MaintenanceNodesPage::class,
        ] as $page => $pageClass) {
            self::assertSame($pageClass, Hilos::PAGES[$page]);
            self::assertSame(PageAccessLevel::ADMIN, $pageClass::ACCESS_LEVEL);
            self::assertSame(PageReach::ROUTE, $pageClass::REACH);
            self::assertSame(AgentType::HILOS_INDEX, $pageRoutes[$page]);
            self::assertSame(
                HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_MAINTENANCE,
                $pageClass::BROWSER[BrowserConfigKey::SIGNAL],
            );
        }

        foreach ([
            MaintenanceCirclePage::PAGE => [HilosWebsiteTableContext::hilosVerifierCircle, HilosVerifierCircleTable::class],
            MaintenanceWordsPage::PAGE => [HilosWebsiteTableContext::hilosMaintenanceWords, HilosMaintenanceWordsTable::class],
            MaintenanceNodesPage::PAGE => [HilosWebsiteTableContext::hilosMaintenanceNodes, HilosMaintenanceNodesTable::class],
        ] as $page => [$table, $tableClass]) {
            self::assertSame($tableClass, Hilos::TABLES[$table]);
            self::assertSame([$table => []], Hilos::PAGE_TABLES[$page]);
        }
        self::assertArrayNotHasKey(MaintenancePage::PAGE, Hilos::PAGE_TABLES);
    }

    /** The nine ADMIN Change Log pages on the reader, both monopolistic cluster agents, tables, retention key and two heads. */
    public function testChangeLogAdminFeatureIsActivated(): void
    {
        self::assertContains(HilosFeature::CHANGE_LOG, Hilos::features());

        $signals = [
            ChangeLogDashboardPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG,
            ChangeLogFeedPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_FEED,
            ChangeLogNoisyPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_NOISY,
            ChangeLogArchivePage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_ARCHIVE,
            ChangeLogTablesPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLES,
            ChangeLogTablePage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE,
            ChangeLogTableColumnsPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE_COLUMNS,
            ChangeLogTableTriggersPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE_TRIGGERS,
            ChangeLogTableHistoryPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE_HISTORY,
        ];
        foreach ($signals as $pageClass => $signal) {
            self::assertSame($pageClass, Hilos::PAGES[$pageClass::PAGE]);
            self::assertSame(PageAccessLevel::ADMIN, $pageClass::ACCESS_LEVEL);
            self::assertSame(AgentType::HILOS_CHANGE_LOG, $pageClass::SUBSCRIPTION_AGENT_TYPE);
            self::assertSame(AgentType::HILOS_CHANGE_LOG, Hilos::getPageRoutes()[$pageClass::PAGE]);
            self::assertSame($signal, $pageClass::BROWSER[BrowserConfigKey::SIGNAL]);
        }

        // Exact entries: the leader's lifecycle starts both, so neither names a scope or a placement.
        foreach ([
            AgentType::HILOS_CHANGE_LOG => [DemoHilosChangeLogAgent::class, DemoHilosChangeLogAgentDaemon::class],
            AgentType::HILOS_CHANGE_LOG_ARCHIVER => [DemoHilosChangeLogArchiverAgent::class, DemoHilosChangeLogArchiverAgentDaemon::class],
        ] as $agentType => [$workerClass, $daemonClass]) {
            $entry = Hilos::AGENTS[$agentType];
            self::assertSame([
                AgentRegistryKey::WORKER => $workerClass,
                AgentRegistryKey::DAEMON => $daemonClass,
            ], $entry);
            self::assertSame(AgentScope::CLUSTER, AgentRegistry::scope($entry));
            self::assertSame(AgentPlacement::LEADER, AgentRegistry::placement($entry));
            self::assertTrue((new $daemonClass())->requiresMonopolisticProcess());
        }

        foreach ([
            ChangeLogFeedPage::PAGE => [HilosWebsiteTableContext::hilosChangeLogFeed, HilosChangeLogFeedTable::class],
            ChangeLogTablesPage::PAGE => [HilosWebsiteTableContext::hilosChangeLogTables, HilosChangeLogTablesTable::class],
            ChangeLogNoisyPage::PAGE => [HilosWebsiteTableContext::hilosChangeLogNoisyColumns, HilosChangeLogNoisyColumnsTable::class],
            ChangeLogArchivePage::PAGE => [HilosWebsiteTableContext::hilosChangeLogBatches, HilosChangeLogBatchesTable::class],
            ChangeLogTableHistoryPage::PAGE => [HilosWebsiteTableContext::hilosChangeLogHistory, HilosChangeLogHistoryTable::class],
            ChangeLogTableColumnsPage::PAGE => [HilosWebsiteTableContext::hilosChangeLogTableColumns, HilosChangeLogTableColumnsTable::class],
            ChangeLogTableTriggersPage::PAGE => [HilosWebsiteTableContext::hilosChangeLogTableTriggers, HilosChangeLogTableTriggersTable::class],
        ] as $page => [$table, $tableClass]) {
            self::assertSame($tableClass, Hilos::TABLES[$table]);
            self::assertSame([$table => []], Hilos::PAGE_TABLES[$page]);
        }
        self::assertArrayNotHasKey(ChangeLogDashboardPage::PAGE, Hilos::PAGE_TABLES);
        self::assertArrayNotHasKey(ChangeLogTablePage::PAGE, Hilos::PAGE_TABLES);

        self::assertSame(
            ChangeLogSettingsCatalog::getCatalog(),
            array_intersect_key(HilosWebsiteSettingsCatalog::getCatalog(), ChangeLogSettingsCatalog::getCatalog()),
        );

        $catalogPages = PageCatalog::pages();
        foreach ([HilosPageConstants::HILOS_CHANGE_LOG, HilosPageConstants::HILOS_CHANGE_LOG_TABLE] as $page) {
            self::assertArrayHasKey($page, $catalogPages);
            self::assertTrue($catalogPages[$page][PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD]);
            self::assertSame(
                array_replace(HilosPageCatalog::CATALOG[$page], [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true]),
                $catalogPages[$page],
            );
        }
    }

    public function testBackupAdminFeatureIsActivated(): void
    {
        self::assertContains(HilosFeature::BACKUP, Hilos::features());
        self::assertSame(BackupCatalog::class, Hilos::getBackupCatalogClass());
        self::assertSame([
            BackupConstants::CATALOG_REFERENCES => [
                DatabaseConnectionDefaults::PRIMARY_INDEX => [],
                ChangeLogDatabase::CONNECTION_INDEX => [],
            ],
        ], BackupCatalog::getCatalog());

        $schedule = BackupSchedule::fromCatalog()->entries();
        self::assertCount(1, $schedule);
        [$daily] = $schedule;
        self::assertSame('hilos_backup_daily_full', $daily->name);
        self::assertSame('0 3 * * *', $daily->expression);
        self::assertSame(BackupScope::FULL, $daily->scope);
        self::assertSame(BackupScheduleMechanism::AGENT, $daily->mechanism);
        self::assertSame(CronRuleOrigin::FRAMEWORK, $daily->origin);

        self::assertSame(BackupPage::class, Hilos::PAGES[HilosPageConstants::HILOS_BACKUP]);
        self::assertSame(PageAccessLevel::ADMIN, BackupPage::ACCESS_LEVEL);
        self::assertSame(PageReach::ROUTE, BackupPage::REACH);
        self::assertSame(
            array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_BACKUP],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ),
            PageCatalog::pages()[HilosPageConstants::HILOS_BACKUP],
        );

        $owner = Hilos::AGENTS[BackupAgent::AGENT_TYPE];
        self::assertSame(BackupAgent::class, AgentRegistry::workerClass($owner));
        self::assertSame(BackupAgentDaemon::class, AgentRegistry::daemonClass($owner));
        self::assertSame(AgentScope::CLUSTER, AgentRegistry::scope($owner));
        self::assertSame(AgentPlacement::POLICY, AgentRegistry::placement($owner));
        self::assertFalse(AgentRegistry::requiresIndex($owner));
        self::assertTrue((new BackupAgentDaemon())->requiresMonopolisticProcess());

        self::assertSame(HilosBackupHistoryTable::class, Hilos::TABLES[HilosWebsiteTableContext::hilosBackups]);
        self::assertSame([HilosWebsiteTableContext::hilosBackups => []], Hilos::PAGE_TABLES[BackupPage::PAGE]);
    }

    public function testBackupRoutesResolveThroughWebsiteTopology(): void
    {
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[BackupPage::PAGE]);
        self::assertSame(HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_BACKUP, BackupPage::BROWSER[BrowserConfigKey::SIGNAL]);

        $pageActionRoutes = Hilos::getPageActionRoutes();
        $actionDtoRoutes = Hilos::getActionDtoRoutes();
        $actionAgentRoutes = Hilos::getActionAgentRoutes();
        foreach ([
            HilosSignalConstants::BACKUP_CREATE => BackupCreateActionDTO::class,
            HilosSignalConstants::BACKUP_DELETE => BackupDeleteActionDTO::class,
            HilosSignalConstants::BACKUP_BULK_DELETE => BackupBulkDeleteActionDTO::class,
            HilosSignalConstants::BACKUP_SET_KEEP => BackupSetKeepActionDTO::class,
            HilosSignalConstants::BACKUP_RESTORE => BackupRestoreActionDTO::class,
        ] as $action => $dtoClass) {
            self::assertSame(BackupPage::PAGE, $pageActionRoutes[$action]);
            self::assertSame($dtoClass, $actionDtoRoutes[$action]);
            self::assertSame(AgentType::HILOS_INDEX, $actionAgentRoutes[$action]);
        }

        $agentSignalRoutes = Hilos::getAgentSignalRoutes();
        $agentSignalDtoRoutes = Hilos::getAgentSignalDtoRoutes();
        foreach ([
            HilosSignalConstants::BACKUP_AGENT_CREATE => BackupCreateSignalData::class,
            HilosSignalConstants::BACKUP_AGENT_DELETE => BackupDeleteSignalData::class,
            HilosSignalConstants::BACKUP_AGENT_SET_KEEP => BackupSetKeepSignalData::class,
            HilosSignalConstants::BACKUP_AGENT_RESTORE => BackupRestoreSignalData::class,
            HilosSignalConstants::MAINTENANCE_AGENT_RESTORE_CONTROL => MaintenanceRestoreControlSignalData::class,
            HilosSignalConstants::BACKUP_AGENT_SESSIONS_CARRIED => DeferredSessionsCarriedSignalData::class,
            HilosSignalConstants::BACKUP_AGENT_NOTICES_SENT => DeferredNoticesSentSignalData::class,
            HilosSignalConstants::BACKUP_AGENT_JOURNAL_SNAPSHOT_PREPARED => BackupJournalSnapshotPreparedSignalData::class,
        ] as $signal => $dtoClass) {
            self::assertSame(BackupAgent::AGENT_TYPE, $agentSignalRoutes[$signal]);
            self::assertSame($dtoClass, $agentSignalDtoRoutes[$signal]);
        }
        self::assertSame(AgentType::HILOS_CHANGE_LOG_ARCHIVER, $agentSignalRoutes[HilosSignalConstants::CHANGE_LOG_ARCHIVER_PREPARE_BACKUP]);
        self::assertSame(
            ChangeLogArchiverPrepareBackupSignalData::class,
            $agentSignalDtoRoutes[HilosSignalConstants::CHANGE_LOG_ARCHIVER_PREPARE_BACKUP],
        );

        $signal = HilosSignalConstants::HILOS_BACKUP_DELETE_DONE;
        self::assertSame(BackupPage::PAGE, Hilos::getPageSignalRoutes()[SignalTypeConstants::AGENT_SIGNAL][$signal]);
        self::assertSame(BackupDeleteDoneSignalData::class, Hilos::getPageSignalDtoRoutes()[SignalTypeConstants::AGENT_SIGNAL][$signal]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageSignalAgentRoutes()[SignalTypeConstants::AGENT_SIGNAL][$signal]);
    }

    /** The restart action and its page-owned reply resolve through the computed topology. */
    public function testDaemonRestartRoutesResolveToWebsitePageAndDaemonAgent(): void
    {
        self::assertSame(
            DaemonAgentsPage::PAGE,
            Hilos::getPageActionRoutes()[HilosSignalConstants::HILOS_DAEMON_AGENT_RESTART],
        );
        self::assertSame(
            HilosDaemonAgentRestartActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::HILOS_DAEMON_AGENT_RESTART],
        );
        self::assertSame(
            AgentType::HILOS_DAEMON,
            Hilos::getActionAgentRoutes()[HilosSignalConstants::HILOS_DAEMON_AGENT_RESTART],
        );
        self::assertSame(
            DaemonAgentsPage::PAGE,
            Hilos::getPageSignalRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::DAEMON_AGENT_RESTART_DONE],
        );
        self::assertSame(
            HandoverAnswerSignalData::class,
            Hilos::getPageSignalDtoRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::DAEMON_AGENT_RESTART_DONE],
        );
        self::assertSame(
            AgentType::HILOS_DAEMON,
            Hilos::getPageSignalAgentRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::DAEMON_AGENT_RESTART_DONE],
        );
    }

    public function testMaintenanceActionAndReplyRoutesResolveToWebsitePagesAndIndexAgent(): void
    {
        $pageActionRoutes = Hilos::getPageActionRoutes();
        $actionDtoRoutes = Hilos::getActionDtoRoutes();
        $actionAgentRoutes = Hilos::getActionAgentRoutes();

        foreach ([
            HilosSignalConstants::MAINTENANCE_ENABLE => [MaintenancePage::PAGE, MaintenanceEnableActionDTO::class],
            HilosSignalConstants::MAINTENANCE_DISABLE => [MaintenancePage::PAGE, MaintenanceDisableActionDTO::class],
            HilosSignalConstants::MAINTENANCE_PASS => [MaintenancePage::PAGE, MaintenancePassActionDTO::class],
            HilosSignalConstants::MAINTENANCE_RESTORE_PASS => [MaintenancePage::PAGE, MaintenanceRestorePassActionDTO::class],
            HilosSignalConstants::MAINTENANCE_RESTORE_OPEN => [MaintenancePage::PAGE, MaintenanceRestoreOpenActionDTO::class],
            HilosSignalConstants::MAINTENANCE_RESTORE_CLOSE => [MaintenancePage::PAGE, MaintenanceRestoreCloseActionDTO::class],
            HilosSignalConstants::MAINTENANCE_CIRCLE_ADD => [MaintenanceCirclePage::PAGE, MaintenanceCircleAddActionDTO::class],
            HilosSignalConstants::MAINTENANCE_CIRCLE_REMOVE => [MaintenanceCirclePage::PAGE, MaintenanceCircleRemoveActionDTO::class],
        ] as $action => [$page, $dtoClass]) {
            self::assertSame($page, $pageActionRoutes[$action]);
            self::assertSame($dtoClass, $actionDtoRoutes[$action]);
            self::assertSame(AgentType::HILOS_INDEX, $actionAgentRoutes[$action]);
        }

        $pageSignalRoutes = Hilos::getPageSignalRoutes()[SignalTypeConstants::AGENT_SIGNAL];
        $pageSignalDtoRoutes = Hilos::getPageSignalDtoRoutes()[SignalTypeConstants::AGENT_SIGNAL];
        $pageSignalAgentRoutes = Hilos::getPageSignalAgentRoutes()[SignalTypeConstants::AGENT_SIGNAL];

        foreach ([
            HilosSignalConstants::MAINTENANCE_ENABLE_DONE => HandoverAnswerSignalData::class,
            HilosSignalConstants::MAINTENANCE_DISABLE_DONE => HandoverAnswerSignalData::class,
            HilosSignalConstants::MAINTENANCE_PASS_DONE => ManualMaintenancePassDoneSignalData::class,
            HilosSignalConstants::MAINTENANCE_RESTORE_CONTROL_DONE => MaintenanceRestoreControlDoneSignalData::class,
        ] as $signal => $dtoClass) {
            self::assertSame(MaintenancePage::PAGE, $pageSignalRoutes[$signal]);
            self::assertSame($dtoClass, $pageSignalDtoRoutes[$signal]);
            self::assertSame(AgentType::HILOS_INDEX, $pageSignalAgentRoutes[$signal]);
        }
    }

    /** Computed action and preset-reply routes bind Logs operations to website pages and the logs agent. */
    public function testLogsActionAndPresetSignalRoutesResolveToWebsitePagesAndLogsAgent(): void
    {
        $pageActionRoutes = Hilos::getPageActionRoutes();
        $actionDtoRoutes = Hilos::getActionDtoRoutes();
        $actionAgentRoutes = Hilos::getActionAgentRoutes();

        foreach ([
            HilosSignalConstants::LOGS_READ_LINES => [LogsViewPage::PAGE, LogsReadLinesActionDTO::class],
            HilosSignalConstants::LOGS_FOLLOW_START => [LogsViewPage::PAGE, LogsFollowStartActionDTO::class],
            HilosSignalConstants::LOGS_FOLLOW_STOP => [LogsViewPage::PAGE, LogsFollowStopActionDTO::class],
            HilosSignalConstants::LOGS_TAKEOUT_CONFIRM => [LogsRotationsPage::PAGE, LogsTakeoutConfirmActionDTO::class],
            HilosSignalConstants::LOGS_TAKEOUT_UNDO => [LogsRotationsPage::PAGE, LogsTakeoutUndoActionDTO::class],
            HilosSignalConstants::SETTING_PRESET_APPLY => [LogsSettingsPage::PAGE, SettingPresetApplyActionDTO::class],
        ] as $action => [$page, $dtoClass]) {
            self::assertSame($page, $pageActionRoutes[$action]);
            self::assertSame($dtoClass, $actionDtoRoutes[$action]);
            self::assertSame(AgentType::HILOS_LOGS, $actionAgentRoutes[$action]);
        }

        self::assertSame(
            LogsSettingsPage::PAGE,
            Hilos::getPageSignalRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::HILOS_LOGS_SETTINGS_PRESET_APPLY_DONE],
        );
        self::assertSame(
            HandoverAnswerSignalData::class,
            Hilos::getPageSignalDtoRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::HILOS_LOGS_SETTINGS_PRESET_APPLY_DONE],
        );
        self::assertSame(
            AgentType::HILOS_LOGS,
            Hilos::getPageSignalAgentRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::HILOS_LOGS_SETTINGS_PRESET_APPLY_DONE],
        );
    }

    public function testDeclaredFeaturesAreFullyActivated(): void
    {
        // The startup activation check this project boots under: every declared feature has
        // its pages, agents, tables, bindings and catalogs, and nothing framework-owned is
        // registered without the declaration that switches it on.
        Hilos::validateFeatureActivation();

        $this->addToAssertionCount(1);
    }

    public function testDeclaredFeaturesHaveWhatStartupCannotCheck(): void
    {
        // The other half of the activation check, the half no starting process can make: the SQL
        // tables a declared feature reads live in migrations applied as a separate step.
        Hilos::validateDeferredFeatureRequirements(
            __DIR__ . '/../../backend/Database/Migration/Schema',
            CliManager::class,
            HilosWebsiteRtContext::class,
        );

        $this->addToAssertionCount(1);
    }

    /**
     * @throws HilosException When the context refuses to configure, or the guard refuses a chain under a framework key
     */
    public function testFrameworkExtensionsAreWhole(): void
    {
        // The question the daemon asks first on its start, over this project's context and
        // without a database: configure() reads nothing. No framework key is extended here, so
        // every key passes as the framework's own; the day one is, this names the refusal in
        // seconds instead of a stand that did not come up.
        $previous = Hilos::$db;
        try {
            DatabaseFixtureScope::run(static function (): void {
                // The mounted journal chains need physical schema identities; configuration alone opens no connection.
                Database::configure(database: 'topology_unit');
                Database::configure(index: ChangeLogDatabase::CONNECTION_INDEX, database: ChangeLogDatabase::configuredName());
                Hilos::$db = new HilosWebsiteDbContext();
                Hilos::$db->configure();
                FrameworkExtensionGuard::assertMountedExtensionsWhole();
            });
        } finally {
            Hilos::$db = $previous;
        }

        $this->addToAssertionCount(1);
    }
}
