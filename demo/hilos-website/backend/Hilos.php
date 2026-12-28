<?php

declare(strict_types=1);

namespace Demo\HilosWebsite;

use Demo\HilosWebsite\Agents\HilosWebsiteAgent;
use Demo\HilosWebsite\Agents\Hilos\DataExportAgent;
use Demo\HilosWebsite\Agents\Hilos\DemoHilosAgent;
use Demo\HilosWebsite\Agents\Hilos\DemoHilosAnalyticsAgent;
use Demo\HilosWebsite\Agents\Hilos\DemoHilosChangeLogAgent;
use Demo\HilosWebsite\Agents\Hilos\DemoHilosChangeLogArchiverAgent;
use Demo\HilosWebsite\Agents\Hilos\DemoHilosDaemonAgent;
use Demo\HilosWebsite\Agents\Hilos\DemoHilosLogsAgent;
use Demo\HilosWebsite\Agents\Hilos\NotificationsLibraryAgent;
use Demo\HilosWebsite\Agents\Hilos\SessionsLibraryAgent;
use Demo\HilosWebsite\Agents\Hilos\UserAgent;
use Demo\HilosWebsite\Agents\Hilos\UsersLibraryAgent;
use Demo\HilosWebsite\Auth\HilosWebsiteAuthMethodDirectory;
use Demo\HilosWebsite\Backup\BackupCatalog;
use Demo\HilosWebsite\Browser\HilosWebsiteBrowserContext;
use Demo\HilosWebsite\Constants\AgentType;
use Demo\HilosWebsite\Core\Agent\Daemon\HilosWebsiteAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\DemoHilosAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\DemoHilosAnalyticsAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\DemoHilosChangeLogAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\DemoHilosChangeLogArchiverAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\DemoHilosDaemonAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\DemoHilosLogsAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\NotificationsLibraryAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\SessionsLibraryAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\UserAgentDaemon;
use Demo\HilosWebsite\Core\Agent\Daemon\Hilos\UsersLibraryAgentDaemon;
use Demo\HilosWebsite\Database\HilosWebsiteDbContext;
use Demo\HilosWebsite\Database\Pages\PageCatalog;
use Demo\HilosWebsite\Database\Settings\HilosWebsiteSettingsCatalog;
use Demo\HilosWebsite\Environment\HilosWebsiteEnvCatalog;
use Demo\HilosWebsite\Fs\HilosWebsiteFsContext;
use Demo\HilosWebsite\Groups\Hilos\NotificationsGroup;
use Demo\HilosWebsite\Legal\HilosWebsiteLegalCatalog;
use Demo\HilosWebsite\Notification\HilosWebsiteDeliveryChannelRegistry;
use Demo\HilosWebsite\Pages\DemosPage;
use Demo\HilosWebsite\Pages\FactoryPage;
use Demo\HilosWebsite\Pages\Factory\ChecksPage;
use Demo\HilosWebsite\Pages\Factory\DarkPage;
use Demo\HilosWebsite\Pages\Factory\PipelinePage;
use Demo\HilosWebsite\Pages\Hilos\AboutPage;
use Demo\HilosWebsite\Pages\Hilos\DashboardPage;
use Demo\HilosWebsite\Pages\Hilos\AnalyticsPage;
use Demo\HilosWebsite\Pages\Hilos\Analytics\BrowserSessionsPage;
use Demo\HilosWebsite\Pages\Hilos\Analytics\BrowserSessionPage;
use Demo\HilosWebsite\Pages\Hilos\Analytics\PeoplePage;
use Demo\HilosWebsite\Pages\Hilos\Analytics\PersonPage;
use Demo\HilosWebsite\Pages\Hilos\Backup\BackupPage;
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
use Demo\HilosWebsite\Pages\Hilos\LicensePage;
use Demo\HilosWebsite\Pages\Hilos\LicenseDependenciesPage;
use Demo\HilosWebsite\Pages\Hilos\Logs\LogsKeysPage;
use Demo\HilosWebsite\Pages\Hilos\Logs\LogsOverviewPage;
use Demo\HilosWebsite\Pages\Hilos\Logs\LogsRotationsPage;
use Demo\HilosWebsite\Pages\Hilos\Logs\LogsSettingsPage;
use Demo\HilosWebsite\Pages\Hilos\Logs\LogsViewPage;
use Demo\HilosWebsite\Pages\Hilos\Logs\LogsWorkersPage;
use Demo\HilosWebsite\Pages\Hilos\Maintenance\MaintenanceCirclePage;
use Demo\HilosWebsite\Pages\Hilos\Maintenance\MaintenanceNodesPage;
use Demo\HilosWebsite\Pages\Hilos\Maintenance\MaintenancePage;
use Demo\HilosWebsite\Pages\Hilos\Maintenance\MaintenanceWordsPage;
use Demo\HilosWebsite\Pages\Hilos\PrivacyPage;
use Demo\HilosWebsite\Pages\Hilos\PrivacyHistoryPage;
use Demo\HilosWebsite\Pages\Hilos\ProfileDataPage;
use Demo\HilosWebsite\Pages\Hilos\ProfilePage;
use Demo\HilosWebsite\Pages\Hilos\ProfileSignInPage;
use Demo\HilosWebsite\Pages\Hilos\PublicContactsPage;
use Demo\HilosWebsite\Pages\Hilos\SettingsPage;
use Demo\HilosWebsite\Pages\Hilos\Status\StatusComponentsPage;
use Demo\HilosWebsite\Pages\Hilos\Status\StatusHistoryPage;
use Demo\HilosWebsite\Pages\Hilos\Status\StatusPage;
use Demo\HilosWebsite\Pages\Hilos\Status\StatusSubscribersPage;
use Demo\HilosWebsite\Pages\Hilos\Status\StatusWorksPage;
use Demo\HilosWebsite\Pages\Hilos\TermsPage;
use Demo\HilosWebsite\Pages\Hilos\TermsHistoryPage;
use Demo\HilosWebsite\Pages\HistoryPage;
use Demo\HilosWebsite\Pages\MainPage;
use Demo\HilosWebsite\Pages\VideoPage;
use Demo\HilosWebsite\Runtime\View\Context\HilosWebsiteRtContext;
use Demo\HilosWebsite\Tables\HilosWebsiteTableContext;
use Hilos\Auth\Throttle\Agent\AuthThrottleAgent;
use Hilos\Auth\Throttle\Agent\AuthThrottleAgentDaemon;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Agent\BackupAgentDaemon;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\DaemonCollectorAgentDaemon;
use Hilos\Core\Agent\Daemon\DaemonNodeAgentDaemon;
use Hilos\Core\Agent\Daemon\StatusAgentDaemon;
use Hilos\Core\Agent\Hilos\DaemonCollectorAgent;
use Hilos\Core\Agent\Hilos\DaemonNodeAgent;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Analytics\AnalyticsJournalAgent;
use Hilos\Core\Analytics\AnalyticsJournalAgentDaemon;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Analytics\AnalyticsVisitsAgentDaemon;
use Hilos\Core\Analytics\AnalyticsWriterAgent;
use Hilos\Core\Analytics\AnalyticsWriterAgentDaemon;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Table\Context\TableContext;
use Hilos\DataExport\DataExportAgentDaemon;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseGuarantee;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\Library\SettingsLibraryAgentDaemon;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Environment\EnvAccessor;
use Hilos\Fs\Context\FsContext;
use Hilos\Hilos as HilosFacade;
use Hilos\Log\LogAggregatorAgent;
use Hilos\Log\LogAggregatorAgentDaemon;
use Hilos\Log\LogCarrierAgent;
use Hilos\Log\LogCarrierAgentDaemon;
use Hilos\Log\LogStoreAgent;
use Hilos\Log\LogStoreAgentDaemon;
use Hilos\Mail\Delivery\MailDeliveryChannelAgent;
use Hilos\Mail\Delivery\MailDeliveryChannelAgentDaemon;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Status\StatusAgent;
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
use Hilos\Tables\Daemon\HilosDaemonAgentsTable;
use Hilos\Tables\Daemon\HilosDaemonCronTable;
use Hilos\Tables\Daemon\HilosDaemonEnvKeysTable;
use Hilos\Tables\Daemon\HilosDaemonEnvMismatchTable;
use Hilos\Tables\Daemon\HilosDaemonEnvOrphansTable;
use Hilos\Tables\Daemon\HilosDaemonHttpRoutesTable;
use Hilos\Tables\Daemon\HilosDaemonPlacementTable;
use Hilos\Tables\Daemon\HilosDaemonWorkersTable;
use Hilos\Tables\Legal\HilosPrivacyHistoryTable;
use Hilos\Tables\Legal\HilosTermsHistoryTable;
use Hilos\Tables\Logs\HilosLogKeysTable;
use Hilos\Tables\Logs\HilosLogNodesTable;
use Hilos\Tables\Logs\HilosLogRotationsTable;
use Hilos\Tables\Logs\HilosLogWorkersTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceNodesTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceWordsTable;
use Hilos\Tables\ProtectedMode\HilosVerifierCircleTable;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Tables\Status\HilosStatusComponentsTable;
use Hilos\Tables\Status\HilosStatusHistoryTable;
use Hilos\Tables\Status\HilosStatusSubscribersTable;
use Hilos\Tables\Status\HilosStatusWorksTable;
use Hilos\Pages\Contacts\HilosAdminContactsBrowserList;
use Hilos\Pages\Contacts\HilosContactBlocksBrowserList;
use Hilos\Pages\Contacts\HilosPublicContactsBrowserList;
use Hilos\Pages\Profile\HilosProfileIdentitiesBrowserList;

/**
 * Hilos - Main app facade for data access.
 *
 * The official Hilos site: a public home page and the author's contacts, and behind /hilos
 * the owner's account with the profile, settings, Contacts, Analytics, Logs, Change Log, Daemon,
 * Status, Maintenance, Backup and the delivery journal of its email channel.
 * Registration is closed - the one account is handed out by admin:create.
 *
 * Usage:
 * - Hilos::$env[EnvConstants::HTTP_STATUS_HOST]->string()
 * - Hilos::$db->users
 * - Hilos::$rt->connections
 *
 * @property-read HilosWebsiteDbContext $db Database context (narrows parent's DbContext for IDE)
 * @property-read EnvAccessor $env Environment accessor (narrows parent's EnvAccessor for IDE)
 * @property-read SettingsAccessor $setting Settings accessor (narrows parent's SettingsAccessor for IDE)
 * @property-read HilosWebsiteRtContext $rt Runtime context (narrows parent's RtContext for IDE)
 * @property-read HilosWebsiteTableContext $table Table context (narrows parent's TableContext for IDE)
 * @property-read HilosWebsiteBrowserContext $browser Browser context (narrows parent's BrowserContext for IDE)
 */
final class Hilos extends HilosFacade
{
    public const array PAGES = [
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
    ];

    public const array GROUPS = [
        NotificationsGroup::GROUP => NotificationsGroup::class,
    ];

    public const array AGENTS = [
        HilosWebsiteAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => HilosWebsiteAgent::class,
            AgentRegistryKey::DAEMON => HilosWebsiteAgentDaemon::class,
        ],
        DemoHilosAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosAgentDaemon::class,
        ],
        DemoHilosAnalyticsAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosAnalyticsAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosAnalyticsAgentDaemon::class,
        ],
        DemoHilosChangeLogAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosChangeLogAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosChangeLogAgentDaemon::class,
        ],
        DemoHilosChangeLogArchiverAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosChangeLogArchiverAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosChangeLogArchiverAgentDaemon::class,
        ],
        DemoHilosLogsAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosLogsAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosLogsAgentDaemon::class,
        ],
        DemoHilosDaemonAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosDaemonAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosDaemonAgentDaemon::class,
        ],
        DaemonNodeAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DaemonNodeAgent::class,
            AgentRegistryKey::DAEMON => DaemonNodeAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::NODE,
        ],
        DaemonCollectorAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DaemonCollectorAgent::class,
            AgentRegistryKey::DAEMON => DaemonCollectorAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::CLUSTER,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        StatusAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => StatusAgent::class,
            AgentRegistryKey::DAEMON => StatusAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::CLUSTER,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        BackupAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => BackupAgent::class,
            AgentRegistryKey::DAEMON => BackupAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        LogStoreAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => LogStoreAgent::class,
            AgentRegistryKey::DAEMON => LogStoreAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::NODE,
        ],
        LogCarrierAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => LogCarrierAgent::class,
            AgentRegistryKey::DAEMON => LogCarrierAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::NODE,
        ],
        LogAggregatorAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => LogAggregatorAgent::class,
            AgentRegistryKey::DAEMON => LogAggregatorAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        AnalyticsJournalAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => AnalyticsJournalAgent::class,
            AgentRegistryKey::DAEMON => AnalyticsJournalAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::NODE,
        ],
        AnalyticsWriterAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => AnalyticsWriterAgent::class,
            AgentRegistryKey::DAEMON => AnalyticsWriterAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        AnalyticsVisitsAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => AnalyticsVisitsAgent::class,
            AgentRegistryKey::DAEMON => AnalyticsVisitsAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::CLUSTER,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        DataExportAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DataExportAgent::class,
            AgentRegistryKey::DAEMON => DataExportAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        SessionsLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => SessionsLibraryAgent::class,
            AgentRegistryKey::DAEMON => SessionsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        SettingsLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => SettingsLibraryAgent::class,
            AgentRegistryKey::DAEMON => SettingsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        ContactsLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => ContactsLibraryAgent::class,
            AgentRegistryKey::DAEMON => ContactsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        UserAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => UserAgent::class,
            AgentRegistryKey::DAEMON => UserAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
            AgentRegistryKey::IDLE_TIMEOUT => AgentRegistry::DEFAULT_IDLE_TIMEOUT_SEC,
        ],
        UsersLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => UsersLibraryAgent::class,
            AgentRegistryKey::DAEMON => UsersLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        MailDeliveryChannelAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => MailDeliveryChannelAgent::class,
            AgentRegistryKey::DAEMON => MailDeliveryChannelAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        AuthThrottleAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => AuthThrottleAgent::class,
            AgentRegistryKey::DAEMON => AuthThrottleAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        NotificationsLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => NotificationsLibraryAgent::class,
            AgentRegistryKey::DAEMON => NotificationsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
    ];

    public const array TABLES = [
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
    ];

    public const array BROWSER_LISTS = [
        HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::class,
        HilosPublicContactsBrowserList::LIST => HilosPublicContactsBrowserList::class,
        HilosContactBlocksBrowserList::LIST => HilosContactBlocksBrowserList::class,
        HilosAdminContactsBrowserList::LIST => HilosAdminContactsBrowserList::class,
    ];

    public const array PAGE_LISTS = [
        ProfilePage::PAGE => [
            HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING,
        ],
        ProfileDataPage::PAGE => [
            HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING,
        ],
        ProfileSignInPage::PAGE => [
            HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING,
        ],
        PublicContactsPage::PAGE => [
            HilosPublicContactsBrowserList::LIST => HilosPublicContactsBrowserList::BINDING,
        ],
        ContactsPage::PAGE => [
            HilosContactBlocksBrowserList::LIST => HilosContactBlocksBrowserList::BINDING,
            HilosAdminContactsBrowserList::LIST => HilosAdminContactsBrowserList::BINDING,
        ],
    ];

    public const array PAGE_TABLES = [
        BrowserSessionsPage::PAGE => [
            HilosWebsiteTableContext::hilosAnalyticsBrowserSessionList => [],
        ],
        BrowserSessionPage::PAGE => [
            HilosWebsiteTableContext::hilosAnalyticsActions => [],
        ],
        PeoplePage::PAGE => [
            HilosWebsiteTableContext::hilosAnalyticsPeople => [],
        ],
        PersonPage::PAGE => [
            HilosWebsiteTableContext::hilosAnalyticsBrowserSessions => [],
        ],
        LogsOverviewPage::PAGE => [
            HilosWebsiteTableContext::hilosLogNodes => [],
        ],
        LogsKeysPage::PAGE => [
            HilosWebsiteTableContext::hilosLogKeys => [],
        ],
        LogsWorkersPage::PAGE => [
            HilosWebsiteTableContext::hilosLogWorkers => [],
        ],
        LogsRotationsPage::PAGE => [
            HilosWebsiteTableContext::hilosLogRotations => [],
        ],
        DaemonPlacementPage::PAGE => [
            HilosWebsiteTableContext::hilosDaemonPlacement => [],
        ],
        DaemonWorkersPage::PAGE => [
            HilosWebsiteTableContext::hilosDaemonWorkers => [],
        ],
        DaemonAgentsPage::PAGE => [
            HilosWebsiteTableContext::hilosDaemonAgents => [],
        ],
        DaemonCronPage::PAGE => [
            HilosWebsiteTableContext::hilosDaemonCron => [],
        ],
        DaemonHttpServerPage::PAGE => [
            HilosWebsiteTableContext::hilosDaemonHttpRoutes => [],
        ],
        DaemonEnvPage::PAGE => [
            HilosWebsiteTableContext::hilosDaemonEnvKeys => [],
        ],
        DaemonEnvOrphansPage::PAGE => [
            HilosWebsiteTableContext::hilosDaemonEnvOrphans => [],
        ],
        DaemonEnvMismatchPage::PAGE => [
            HilosWebsiteTableContext::hilosDaemonEnvMismatch => [],
        ],
        StatusComponentsPage::PAGE => [
            HilosWebsiteTableContext::hilosStatusComponents => [],
        ],
        StatusSubscribersPage::PAGE => [
            HilosWebsiteTableContext::hilosStatusSubscribers => [],
        ],
        StatusWorksPage::PAGE => [
            HilosWebsiteTableContext::hilosStatusWorks => [],
        ],
        StatusHistoryPage::PAGE => [
            HilosWebsiteTableContext::hilosStatusHistory => [],
        ],
        MaintenanceCirclePage::PAGE => [
            HilosWebsiteTableContext::hilosVerifierCircle => [],
        ],
        MaintenanceWordsPage::PAGE => [
            HilosWebsiteTableContext::hilosMaintenanceWords => [],
        ],
        MaintenanceNodesPage::PAGE => [
            HilosWebsiteTableContext::hilosMaintenanceNodes => [],
        ],
        ChangeLogFeedPage::PAGE => [
            HilosWebsiteTableContext::hilosChangeLogFeed => [],
        ],
        ChangeLogTablesPage::PAGE => [
            HilosWebsiteTableContext::hilosChangeLogTables => [],
        ],
        ChangeLogNoisyPage::PAGE => [
            HilosWebsiteTableContext::hilosChangeLogNoisyColumns => [],
        ],
        ChangeLogArchivePage::PAGE => [
            HilosWebsiteTableContext::hilosChangeLogBatches => [],
        ],
        ChangeLogTableHistoryPage::PAGE => [
            HilosWebsiteTableContext::hilosChangeLogHistory => [],
        ],
        ChangeLogTableColumnsPage::PAGE => [
            HilosWebsiteTableContext::hilosChangeLogTableColumns => [],
        ],
        ChangeLogTableTriggersPage::PAGE => [
            HilosWebsiteTableContext::hilosChangeLogTableTriggers => [],
        ],
        BackupPage::PAGE => [
            HilosWebsiteTableContext::hilosBackups => [],
        ],
        CommunicationsDeliveriesPage::PAGE => [
            HilosWebsiteTableContext::hilosNotificationDeliveries => [],
        ],
        SettingsPage::PAGE => [
            HilosWebsiteTableContext::settings => [],
        ],
        TermsHistoryPage::PAGE => [
            HilosWebsiteTableContext::hilosTermsHistory => [],
        ],
        PrivacyHistoryPage::PAGE => [
            HilosWebsiteTableContext::hilosPrivacyHistory => [],
        ],
    ];

    protected const string ENV_CATALOG = HilosWebsiteEnvCatalog::class;

    protected const string AUTH_METHOD_DIRECTORY = HilosWebsiteAuthMethodDirectory::class;

    protected const string SETTINGS_CATALOG = HilosWebsiteSettingsCatalog::class;

    protected const string PAGE_CATALOG = PageCatalog::class;

    protected const string NOTIFICATION_CHANNEL_REGISTRY = HilosWebsiteDeliveryChannelRegistry::class;

    protected const ?string LEGAL_CATALOG = HilosWebsiteLegalCatalog::class;

    protected const ?string BACKUP_CATALOG = BackupCatalog::class;

    protected const array FEATURES = [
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
    ];

    /** The key is stored with incidents and observations, so it stays even if the public name changes. */
    protected const array STATUS_COMPONENTS = [
        'website' => [
            'name' => 'Website',
            'description' => 'Public pages of the Hilos website.',
            'agentType' => AgentType::WEBSITE,
        ],
    ];

    protected const array DATABASE_GUARANTEES = [
        DatabaseGuarantee::ONE_LOGICAL_DATABASE,
        DatabaseGuarantee::READ_AFTER_WRITE,
    ];

    /**
     * Creates the hilos-website database context.
     *
     * @return HilosWebsiteDbContext Hilos-website database context
     */
    protected static function createDb(): HilosDbContext
    {
        return new HilosWebsiteDbContext();
    }

    /**
     * Creates the hilos-website runtime context.
     *
     * @return ?HilosWebsiteRtContext Hilos-website runtime context
     */
    protected static function createRuntime(): ?RtContext
    {
        return new HilosWebsiteRtContext();
    }

    /**
     * Creates the hilos-website table context.
     *
     * @return ?HilosWebsiteTableContext Hilos-website table context
     */
    protected static function createTable(): ?TableContext
    {
        return new HilosWebsiteTableContext();
    }

    /**
     * Creates the hilos-website browser-facing context.
     *
     * @return ?HilosWebsiteBrowserContext Hilos-website browser context
     */
    protected static function createBrowser(): ?BrowserContext
    {
        return new HilosWebsiteBrowserContext();
    }

    /**
     * @return ?HilosWebsiteFsContext Project filesystem bindings
     */
    protected static function createFs(): ?FsContext
    {
        return new HilosWebsiteFsContext();
    }
}
