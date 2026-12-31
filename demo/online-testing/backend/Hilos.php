<?php

declare(strict_types=1);

namespace Demo\OnlineTesting;

use Demo\OnlineTesting\Agents\OnlineTestingAgent;
use Demo\OnlineTesting\Agents\Hilos\DataExportAgent;
use Demo\OnlineTesting\Agents\Hilos\DemoHilosAgent;
use Demo\OnlineTesting\Agents\Hilos\DemoHilosAnalyticsAgent;
use Demo\OnlineTesting\Agents\Hilos\DemoHilosDaemonAgent;
use Demo\OnlineTesting\Agents\Hilos\DemoHilosLogsAgent;
use Demo\OnlineTesting\Agents\Hilos\NotificationsLibraryAgent;
use Demo\OnlineTesting\Agents\Hilos\SessionsLibraryAgent;
use Demo\OnlineTesting\Agents\Hilos\UserAgent;
use Demo\OnlineTesting\Agents\Hilos\UsersLibraryAgent;
use Demo\OnlineTesting\Auth\OnlineTestingAuthMethodDirectory;
use Demo\OnlineTesting\Browser\OnlineTestingBrowserContext;
use Demo\OnlineTesting\Core\Agent\Daemon\OnlineTestingAgentDaemon;
use Demo\OnlineTesting\Core\Agent\Daemon\Hilos\DemoHilosAgentDaemon;
use Demo\OnlineTesting\Core\Agent\Daemon\Hilos\DemoHilosAnalyticsAgentDaemon;
use Demo\OnlineTesting\Core\Agent\Daemon\Hilos\DemoHilosDaemonAgentDaemon;
use Demo\OnlineTesting\Core\Agent\Daemon\Hilos\DemoHilosLogsAgentDaemon;
use Demo\OnlineTesting\Core\Agent\Daemon\Hilos\NotificationsLibraryAgentDaemon;
use Demo\OnlineTesting\Core\Agent\Daemon\Hilos\SessionsLibraryAgentDaemon;
use Demo\OnlineTesting\Core\Agent\Daemon\Hilos\UserAgentDaemon;
use Demo\OnlineTesting\Core\Agent\Daemon\Hilos\UsersLibraryAgentDaemon;
use Demo\OnlineTesting\Database\OnlineTestingDbContext;
use Demo\OnlineTesting\Database\Pages\PageCatalog;
use Demo\OnlineTesting\Database\Settings\OnlineTestingSettingsCatalog;
use Demo\OnlineTesting\Environment\OnlineTestingEnvCatalog;
use Demo\OnlineTesting\Fs\OnlineTestingFsContext;
use Demo\OnlineTesting\Groups\Hilos\LanguagesGroup;
use Demo\OnlineTesting\Groups\Hilos\NotificationsGroup;
use Demo\OnlineTesting\Groups\Hilos\StringsGroup;
use Demo\OnlineTesting\Legal\OnlineTestingLegalCatalog;
use Demo\OnlineTesting\Notification\OnlineTestingDeliveryChannelRegistry;
use Demo\OnlineTesting\Pages\Hilos\AboutPage;
use Demo\OnlineTesting\Pages\Hilos\PublicContactsPage;
use Demo\OnlineTesting\Pages\Hilos\Communications\CommunicationsChannelPage;
use Demo\OnlineTesting\Pages\Hilos\Communications\CommunicationsChannelConfigurationPage;
use Demo\OnlineTesting\Pages\Hilos\Communications\CommunicationsChannelFramePage;
use Demo\OnlineTesting\Pages\Hilos\Communications\CommunicationsDeliveriesPage;
use Demo\OnlineTesting\Pages\Hilos\Integrations\IntegrationsPage;
use Demo\OnlineTesting\Pages\Hilos\Integrations\IntegrationsSecretsPage;
use Demo\OnlineTesting\Pages\Hilos\Contacts\ContactsPage;
use Demo\OnlineTesting\Pages\Hilos\Communications\CommunicationsPage;
use Demo\OnlineTesting\Pages\Hilos\DashboardPage;
use Demo\OnlineTesting\Pages\Hilos\AnalyticsPage;
use Demo\OnlineTesting\Pages\Hilos\Analytics\BrowserSessionsPage;
use Demo\OnlineTesting\Pages\Hilos\Analytics\BrowserSessionPage;
use Demo\OnlineTesting\Pages\Hilos\Analytics\PeoplePage;
use Demo\OnlineTesting\Pages\Hilos\Analytics\PersonPage;
use Demo\OnlineTesting\Pages\Hilos\LicensePage;
use Demo\OnlineTesting\Pages\Hilos\LicenseDependenciesPage;
use Demo\OnlineTesting\Pages\Hilos\Moderation\ModerationPage;
use Demo\OnlineTesting\Pages\Hilos\Moderation\ModerationKindPage;
use Demo\OnlineTesting\Pages\Hilos\Moderation\ModerationKindRulesPage;
use Demo\OnlineTesting\Pages\Hilos\Daemon\DaemonPage;
use Demo\OnlineTesting\Pages\Hilos\Daemon\DaemonPlacementPage;
use Demo\OnlineTesting\Pages\Hilos\Daemon\DaemonNodePage;
use Demo\OnlineTesting\Pages\Hilos\Daemon\DaemonWorkersPage;
use Demo\OnlineTesting\Pages\Hilos\Daemon\DaemonAgentsPage;
use Demo\OnlineTesting\Pages\Hilos\Daemon\DaemonCronPage;
use Demo\OnlineTesting\Pages\Hilos\Daemon\DaemonWebsocketsPage;
use Demo\OnlineTesting\Pages\Hilos\Daemon\DaemonHttpServerPage;
use Demo\OnlineTesting\Pages\Hilos\Daemon\DaemonEnvPage;
use Demo\OnlineTesting\Pages\Hilos\Daemon\DaemonEnvOrphansPage;
use Demo\OnlineTesting\Pages\Hilos\Daemon\DaemonEnvMismatchPage;
use Demo\OnlineTesting\Pages\Hilos\Logs\LogsKeysPage;
use Demo\OnlineTesting\Pages\Hilos\Logs\LogsOverviewPage;
use Demo\OnlineTesting\Pages\Hilos\Logs\LogsRotationsPage;
use Demo\OnlineTesting\Pages\Hilos\Logs\LogsSettingsPage;
use Demo\OnlineTesting\Pages\Hilos\Logs\LogsViewPage;
use Demo\OnlineTesting\Pages\Hilos\Logs\LogsWorkersPage;
use Demo\OnlineTesting\Pages\Hilos\Maintenance\MaintenanceCirclePage;
use Demo\OnlineTesting\Pages\Hilos\Maintenance\MaintenanceNodesPage;
use Demo\OnlineTesting\Pages\Hilos\Maintenance\MaintenanceWordsPage;
use Demo\OnlineTesting\Pages\Hilos\Maintenance\MaintenancePage;
use Demo\OnlineTesting\Pages\Hilos\Status\StatusPage;
use Demo\OnlineTesting\Pages\Hilos\Status\StatusComponentsPage;
use Demo\OnlineTesting\Pages\Hilos\Status\StatusSubscribersPage;
use Demo\OnlineTesting\Pages\Hilos\Status\StatusWorksPage;
use Demo\OnlineTesting\Pages\Hilos\Status\StatusHistoryPage;
use Hilos\Tables\Status\HilosStatusComponentsTable;
use Hilos\Tables\Legal\HilosTermsHistoryTable;
use Hilos\Tables\Legal\HilosPrivacyHistoryTable;
use Hilos\Tables\Status\HilosStatusSubscribersTable;
use Hilos\Tables\Status\HilosStatusWorksTable;
use Hilos\Tables\Status\HilosStatusHistoryTable;
use Demo\OnlineTesting\Pages\Hilos\PrivacyPage;
use Demo\OnlineTesting\Pages\Hilos\PrivacyHistoryPage;
use Demo\OnlineTesting\Pages\Hilos\ProfileDataPage;
use Demo\OnlineTesting\Pages\Hilos\ProfileNotificationsPage;
use Demo\OnlineTesting\Pages\Hilos\ProfilePage;
use Demo\OnlineTesting\Pages\Hilos\AppearancePage;
use Demo\OnlineTesting\Pages\Hilos\SettingsPage;
use Demo\OnlineTesting\Pages\Hilos\I18nPage;
use Demo\OnlineTesting\Pages\Hilos\I18n\Lists\LanguagesListPage;
use Demo\OnlineTesting\Pages\Hilos\I18n\Details\CountryDetailPage;
use Demo\OnlineTesting\Pages\Hilos\I18n\Details\CountryNamesPage;
use Demo\OnlineTesting\Pages\Hilos\I18n\Details\LanguageDetailPage;
use Demo\OnlineTesting\Pages\Hilos\I18n\Details\LanguageLocalesPage;
use Demo\OnlineTesting\Pages\Hilos\I18n\Details\LanguageNamesPage;
use Demo\OnlineTesting\Pages\Hilos\I18n\Lists\CountriesListPage;
use Demo\OnlineTesting\Pages\Hilos\TermsPage;
use Demo\OnlineTesting\Pages\Hilos\TermsHistoryPage;
use Demo\OnlineTesting\Pages\Hilos\Users\UserPage;
use Demo\OnlineTesting\Pages\Hilos\Users\UsersPage;
use Demo\OnlineTesting\Pages\MainPage;
use Demo\OnlineTesting\Runtime\View\Context\OnlineTestingRtContext;
use Demo\OnlineTesting\Tables\HilosUser\HilosUsersTable;
use Demo\OnlineTesting\Tables\OnlineTestingTableContext;
use Hilos\Auth\Throttle\Agent\AuthThrottleAgent;
use Hilos\Auth\Throttle\Agent\AuthThrottleAgentDaemon;
use Hilos\Cluster\Probe\ClusterProbe;
use Hilos\Constants\HilosAgentType;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\DaemonCollectorAgentDaemon;
use Hilos\Core\Agent\Daemon\DaemonNodeAgentDaemon;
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
use Hilos\I18n\Browser\CountryCardBrowserData;
use Hilos\I18n\Browser\LanguageCardBrowserData;
use Hilos\I18n\Library\I18nLibraryAgent;
use Hilos\I18n\Library\I18nLibraryAgentDaemon;
use Hilos\Hilos as HilosFacade;
use Hilos\Log\LogAggregatorAgent;
use Hilos\Log\LogAggregatorAgentDaemon;
use Hilos\Log\LogCarrierAgent;
use Hilos\Log\LogCarrierAgentDaemon;
use Hilos\Log\LogStoreAgent;
use Hilos\Log\LogStoreAgentDaemon;
use Hilos\Moderation\ModerationAgent;
use Hilos\Moderation\ModerationAgentDaemon;
use Hilos\Moderation\Library\ModerationRulesLibraryAgent;
use Hilos\Moderation\Library\ModerationRulesLibraryAgentDaemon;
use Hilos\Mail\Delivery\MailDeliveryChannelAgent;
use Hilos\Mail\Delivery\MailDeliveryChannelAgentDaemon;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Tables\Analytics\HilosAnalyticsActionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionListTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsPeopleTable;
use Hilos\Tables\I18n\HilosI18nCountriesTable;
use Hilos\Tables\I18n\HilosI18nCountryNamesTable;
use Hilos\Tables\I18n\HilosI18nLanguageLocalesTable;
use Hilos\Tables\I18n\HilosI18nLanguageNamesTable;
use Hilos\Tables\I18n\HilosI18nLanguagesTable;
use Hilos\Tables\Logs\HilosLogKeysTable;
use Hilos\Tables\Logs\HilosLogNodesTable;
use Hilos\Tables\Logs\HilosLogRotationsTable;
use Hilos\Tables\Daemon\HilosDaemonCronTable;
use Hilos\Tables\Daemon\HilosDaemonWorkersTable;
use Hilos\Tables\Daemon\HilosDaemonEnvKeysTable;
use Hilos\Tables\Daemon\HilosDaemonEnvOrphansTable;
use Hilos\Tables\Daemon\HilosDaemonAgentsTable;
use Hilos\Tables\Daemon\HilosDaemonEnvMismatchTable;
use Hilos\Tables\Daemon\HilosDaemonHttpRoutesTable;
use Hilos\Tables\Daemon\HilosDaemonPlacementTable;
use Hilos\Tables\Logs\HilosLogWorkersTable;
use Hilos\Tables\Moderation\HilosModerationKindsTable;
use Hilos\Tables\Moderation\HilosModerationRulesTable;
use Hilos\Tables\ProtectedMode\HilosVerifierCircleTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceNodesTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceWordsTable;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Tables\Appearance\HilosAppearanceSettingsTable;
use Hilos\Tables\Communications\HilosCommunicationsChannelFieldsTable;
use Hilos\Tables\Communications\HilosCommunicationsChannelsTable;
use Hilos\Tables\Communications\HilosNotificationDeliveriesTable;
use Hilos\Tables\Integrations\HilosIntegrationsServiceKeysTable;
use Hilos\Tables\Users\HilosUserDetailBrowserTable;
use Demo\OnlineTesting\Agents\Hilos\DemoHilosChangeLogAgent;
use Demo\OnlineTesting\Agents\Hilos\DemoHilosChangeLogArchiverAgent;
use Demo\OnlineTesting\Core\Agent\Daemon\Hilos\DemoHilosChangeLogAgentDaemon;
use Demo\OnlineTesting\Core\Agent\Daemon\Hilos\DemoHilosChangeLogArchiverAgentDaemon;
use Demo\OnlineTesting\Pages\Hilos\ChangeLog\ChangeLogArchivePage;
use Demo\OnlineTesting\Pages\Hilos\ChangeLog\ChangeLogDashboardPage;
use Demo\OnlineTesting\Pages\Hilos\ChangeLog\ChangeLogFeedPage;
use Demo\OnlineTesting\Pages\Hilos\ChangeLog\ChangeLogNoisyPage;
use Demo\OnlineTesting\Pages\Hilos\ChangeLog\ChangeLogTablesPage;
use Demo\OnlineTesting\Pages\Hilos\ChangeLog\ChangeLogTablePage;
use Demo\OnlineTesting\Pages\Hilos\ChangeLog\ChangeLogTableColumnsPage;
use Demo\OnlineTesting\Pages\Hilos\ChangeLog\ChangeLogTableTriggersPage;
use Demo\OnlineTesting\Pages\Hilos\ChangeLog\ChangeLogTableHistoryPage;
use Hilos\Tables\ChangeLog\HilosChangeLogFeedTable;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTableColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTableTriggersTable;
use Hilos\Tables\ChangeLog\HilosChangeLogBatchesTable;
use Hilos\Tables\ChangeLog\HilosChangeLogNoisyColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTablesTable;
use Hilos\Core\Agent\Daemon\StatusAgentDaemon;
use Hilos\Status\StatusAgent;
use Hilos\Pages\Contacts\HilosAdminContactsBrowserList;
use Hilos\Pages\Contacts\HilosContactBlocksBrowserList;
use Hilos\Pages\Contacts\HilosPublicContactsBrowserList;
use Hilos\Pages\Profile\HilosProfileIdentitiesBrowserList;

/**
 * Hilos - Main app facade for data access.
 *
 * Sign-in by password, the home and four public footer pages. The admin dashboard now opens
 * settings, the people list and detail, logs, and Maintenance. The shell notification center
 * delivers by email (the email channel, set up under Communications). Each section arrived
 * with its polls e2e coverage (HIL-1226).
 *
 * Its cluster stand (docker/docker-compose.cluster.yml) runs the framework's fleet and
 * database probes.
 *
 * Usage:
 * - Hilos::$env[EnvConstants::HTTP_STATUS_HOST]->string()
 * - Hilos::$db->users
 * - Hilos::$rt->connections
 *
 * @property-read OnlineTestingDbContext $db Database context (narrows parent's DbContext for IDE)
 * @property-read EnvAccessor $env Environment accessor (narrows parent's EnvAccessor for IDE)
 * @property-read SettingsAccessor $setting Settings accessor (narrows parent's SettingsAccessor for IDE)
 * @property-read OnlineTestingRtContext $rt Runtime context (narrows parent's RtContext for IDE)
 * @property-read OnlineTestingTableContext $table Table context (narrows parent's TableContext for IDE)
 * @property-read OnlineTestingBrowserContext $browser Browser context (narrows parent's BrowserContext for IDE)
 */
final class Hilos extends HilosFacade
{
    protected const string ENV_CATALOG = OnlineTestingEnvCatalog::class;

    protected const string AUTH_METHOD_DIRECTORY = OnlineTestingAuthMethodDirectory::class;

    protected const string SETTINGS_CATALOG = OnlineTestingSettingsCatalog::class;

    protected const string PAGE_CATALOG = PageCatalog::class;

    protected const string NOTIFICATION_CHANNEL_REGISTRY = OnlineTestingDeliveryChannelRegistry::class;

    protected const ?string LEGAL_CATALOG = OnlineTestingLegalCatalog::class;

    protected const array FEATURES = [
        HilosFeature::CHANGE_LOG,
        HilosFeature::ANALYTICS,
        HilosFeature::SETTINGS,
        HilosFeature::I18N,
        HilosFeature::HILOS_USERS,
        HilosFeature::LOGS,
        HilosFeature::DAEMON,
        HilosFeature::STATUS,
        HilosFeature::NOTIFICATIONS,
        HilosFeature::NOTIFICATION_DELIVERY,
        HilosFeature::AUTH,
        HilosFeature::AUTH_THROTTLE,
        HilosFeature::MODERATION,
        HilosFeature::CONTACTS,
    ];

    protected const array DATABASE_GUARANTEES = [
        DatabaseGuarantee::ONE_LOGICAL_DATABASE,
        DatabaseGuarantee::READ_AFTER_WRITE,
    ];

    public const array PAGES = [
        ModerationPage::PAGE => ModerationPage::class,
        ModerationKindPage::PAGE => ModerationKindPage::class,
        ModerationKindRulesPage::PAGE => ModerationKindRulesPage::class,
        ChangeLogDashboardPage::PAGE => ChangeLogDashboardPage::class,
        ChangeLogFeedPage::PAGE => ChangeLogFeedPage::class,
        ChangeLogNoisyPage::PAGE => ChangeLogNoisyPage::class,
        ChangeLogArchivePage::PAGE => ChangeLogArchivePage::class,
        ChangeLogTablesPage::PAGE => ChangeLogTablesPage::class,
        ChangeLogTablePage::PAGE => ChangeLogTablePage::class,
        ChangeLogTableColumnsPage::PAGE => ChangeLogTableColumnsPage::class,
        ChangeLogTableTriggersPage::PAGE => ChangeLogTableTriggersPage::class,
        ChangeLogTableHistoryPage::PAGE => ChangeLogTableHistoryPage::class,
        MainPage::PAGE => MainPage::class,
        DashboardPage::PAGE => DashboardPage::class,
        AnalyticsPage::PAGE => AnalyticsPage::class,
        BrowserSessionsPage::PAGE => BrowserSessionsPage::class,
        BrowserSessionPage::PAGE => BrowserSessionPage::class,
        PeoplePage::PAGE => PeoplePage::class,
        PersonPage::PAGE => PersonPage::class,
        SettingsPage::PAGE => SettingsPage::class,
        AppearancePage::PAGE => AppearancePage::class,
        I18nPage::PAGE => I18nPage::class,
        LanguagesListPage::PAGE => LanguagesListPage::class,
        CountriesListPage::PAGE => CountriesListPage::class,
        LanguageDetailPage::PAGE => LanguageDetailPage::class,
        LanguageNamesPage::PAGE => LanguageNamesPage::class,
        LanguageLocalesPage::PAGE => LanguageLocalesPage::class,
        CountryDetailPage::PAGE => CountryDetailPage::class,
        CountryNamesPage::PAGE => CountryNamesPage::class,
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
        LogsOverviewPage::PAGE => LogsOverviewPage::class,
        LogsKeysPage::PAGE => LogsKeysPage::class,
        LogsWorkersPage::PAGE => LogsWorkersPage::class,
        LogsRotationsPage::PAGE => LogsRotationsPage::class,
        LogsViewPage::PAGE => LogsViewPage::class,
        LogsSettingsPage::PAGE => LogsSettingsPage::class,
        CommunicationsPage::PAGE => CommunicationsPage::class,
        CommunicationsChannelPage::PAGE => CommunicationsChannelPage::class,
        CommunicationsChannelConfigurationPage::PAGE => CommunicationsChannelConfigurationPage::class,
        CommunicationsChannelFramePage::PAGE => CommunicationsChannelFramePage::class,
        CommunicationsDeliveriesPage::PAGE => CommunicationsDeliveriesPage::class,
        IntegrationsPage::PAGE => IntegrationsPage::class,
        IntegrationsSecretsPage::PAGE => IntegrationsSecretsPage::class,
        ContactsPage::PAGE => ContactsPage::class,
        ProfileNotificationsPage::PAGE => ProfileNotificationsPage::class,
        ProfilePage::PAGE => ProfilePage::class,
        ProfileDataPage::PAGE => ProfileDataPage::class,
        MaintenancePage::PAGE => MaintenancePage::class,
        MaintenanceCirclePage::PAGE => MaintenanceCirclePage::class,
        MaintenanceNodesPage::PAGE => MaintenanceNodesPage::class,
        MaintenanceWordsPage::PAGE => MaintenanceWordsPage::class,
        UsersPage::PAGE => UsersPage::class,
        UserPage::PAGE => UserPage::class,
        AboutPage::PAGE => AboutPage::class,
        PublicContactsPage::PAGE => PublicContactsPage::class,
        TermsPage::PAGE => TermsPage::class,
        PrivacyPage::PAGE => PrivacyPage::class,
        TermsHistoryPage::PAGE => TermsHistoryPage::class,
        PrivacyHistoryPage::PAGE => PrivacyHistoryPage::class,
        LicensePage::PAGE => LicensePage::class,
        LicenseDependenciesPage::PAGE => LicenseDependenciesPage::class,
        StatusPage::PAGE => StatusPage::class,
        StatusComponentsPage::PAGE => StatusComponentsPage::class,
        StatusSubscribersPage::PAGE => StatusSubscribersPage::class,
        StatusWorksPage::PAGE => StatusWorksPage::class,
        StatusHistoryPage::PAGE => StatusHistoryPage::class,
    ];

    public const array GROUPS = [
        NotificationsGroup::GROUP => NotificationsGroup::class,
        LanguagesGroup::GROUP => LanguagesGroup::class,
        StringsGroup::GROUP => StringsGroup::class,
    ];

    public const array AGENTS = [
        DemoHilosChangeLogAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosChangeLogAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosChangeLogAgentDaemon::class,
        ],
        DemoHilosChangeLogArchiverAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosChangeLogArchiverAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosChangeLogArchiverAgentDaemon::class,
        ],
        OnlineTestingAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => OnlineTestingAgent::class,
            AgentRegistryKey::DAEMON => OnlineTestingAgentDaemon::class,
        ],
        DemoHilosAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosAgentDaemon::class,
        ],
        DemoHilosAnalyticsAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosAnalyticsAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosAnalyticsAgentDaemon::class,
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
        DemoHilosDaemonAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosDaemonAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosDaemonAgentDaemon::class,
        ],
        DemoHilosLogsAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosLogsAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosLogsAgentDaemon::class,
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
        NotificationsLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => NotificationsLibraryAgent::class,
            AgentRegistryKey::DAEMON => NotificationsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        SettingsLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => SettingsLibraryAgent::class,
            AgentRegistryKey::DAEMON => SettingsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        I18nLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => I18nLibraryAgent::class,
            AgentRegistryKey::DAEMON => I18nLibraryAgentDaemon::class,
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
        DaemonNodeAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DaemonNodeAgent::class,
            AgentRegistryKey::DAEMON => DaemonNodeAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::NODE,
        ],
        DaemonCollectorAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DaemonCollectorAgent::class,
            AgentRegistryKey::DAEMON => DaemonCollectorAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        StatusAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => StatusAgent::class,
            AgentRegistryKey::DAEMON => StatusAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::CLUSTER,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        LogAggregatorAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => LogAggregatorAgent::class,
            AgentRegistryKey::DAEMON => LogAggregatorAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        AuthThrottleAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => AuthThrottleAgent::class,
            AgentRegistryKey::DAEMON => AuthThrottleAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        ModerationAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => ModerationAgent::class,
            AgentRegistryKey::DAEMON => ModerationAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        ModerationRulesLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => ModerationRulesLibraryAgent::class,
            AgentRegistryKey::DAEMON => ModerationRulesLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        // The probes of this demo's cluster stand - scenario 24 reads the fleet, scenario 11
        // writes and reads through the database probe. A probe starts only on a clustered node of
        // a non-production environment, so this demo on one node, on its Playwright stand and in
        // production carries the rows and runs none of them (docs/agents/testing/cluster-stands.md, "The cluster
        // stands").
        HilosAgentType::HILOS_PROBE_FLEET => ClusterProbe::AGENTS[HilosAgentType::HILOS_PROBE_FLEET],
        HilosAgentType::HILOS_PROBE_DB => ClusterProbe::AGENTS[HilosAgentType::HILOS_PROBE_DB],
    ];

    public const array TABLES = [
        OnlineTestingTableContext::hilosModerationKinds => HilosModerationKindsTable::class,
        OnlineTestingTableContext::hilosModerationRules => HilosModerationRulesTable::class,
        OnlineTestingTableContext::hilosTermsHistory => HilosTermsHistoryTable::class,
        OnlineTestingTableContext::hilosPrivacyHistory => HilosPrivacyHistoryTable::class,
        OnlineTestingTableContext::hilosChangeLogFeed => HilosChangeLogFeedTable::class,
        OnlineTestingTableContext::hilosChangeLogHistory => HilosChangeLogHistoryTable::class,
        OnlineTestingTableContext::hilosChangeLogTableColumns => HilosChangeLogTableColumnsTable::class,
        OnlineTestingTableContext::hilosChangeLogTableTriggers => HilosChangeLogTableTriggersTable::class,
        OnlineTestingTableContext::hilosChangeLogBatches => HilosChangeLogBatchesTable::class,
        OnlineTestingTableContext::hilosChangeLogNoisyColumns => HilosChangeLogNoisyColumnsTable::class,
        OnlineTestingTableContext::hilosChangeLogTables => HilosChangeLogTablesTable::class,
        OnlineTestingTableContext::settings => HilosSettingsTable::class,
        OnlineTestingTableContext::hilosAppearanceSettings => HilosAppearanceSettingsTable::class,
        OnlineTestingTableContext::hilosUsers => HilosUsersTable::class,
        OnlineTestingTableContext::hilosVerifierCircle => HilosVerifierCircleTable::class,
        OnlineTestingTableContext::hilosMaintenanceNodes => HilosMaintenanceNodesTable::class,
        OnlineTestingTableContext::hilosMaintenanceWords => HilosMaintenanceWordsTable::class,
        OnlineTestingTableContext::hilosLogKeys => HilosLogKeysTable::class,
        OnlineTestingTableContext::hilosLogNodes => HilosLogNodesTable::class,
        OnlineTestingTableContext::hilosLogRotations => HilosLogRotationsTable::class,
        OnlineTestingTableContext::hilosLogWorkers => HilosLogWorkersTable::class,
        OnlineTestingTableContext::hilosDaemonCron => HilosDaemonCronTable::class,
        OnlineTestingTableContext::hilosDaemonWorkers => HilosDaemonWorkersTable::class,
        OnlineTestingTableContext::hilosDaemonEnvKeys => HilosDaemonEnvKeysTable::class,
        OnlineTestingTableContext::hilosDaemonEnvOrphans => HilosDaemonEnvOrphansTable::class,
        OnlineTestingTableContext::hilosDaemonAgents => HilosDaemonAgentsTable::class,
        OnlineTestingTableContext::hilosDaemonEnvMismatch => HilosDaemonEnvMismatchTable::class,
        OnlineTestingTableContext::hilosDaemonHttpRoutes => HilosDaemonHttpRoutesTable::class,
        OnlineTestingTableContext::hilosDaemonPlacement => HilosDaemonPlacementTable::class,
        OnlineTestingTableContext::hilosCommunicationsChannels => HilosCommunicationsChannelsTable::class,
        OnlineTestingTableContext::hilosCommunicationsChannelFields => HilosCommunicationsChannelFieldsTable::class,
        OnlineTestingTableContext::hilosNotificationDeliveries => HilosNotificationDeliveriesTable::class,
        OnlineTestingTableContext::hilosIntegrationsServiceKeys => HilosIntegrationsServiceKeysTable::class,
        OnlineTestingTableContext::hilosI18nLanguageNames => HilosI18nLanguageNamesTable::class,
        OnlineTestingTableContext::hilosI18nCountryNames => HilosI18nCountryNamesTable::class,
        OnlineTestingTableContext::hilosI18nLanguageLocales => HilosI18nLanguageLocalesTable::class,
        OnlineTestingTableContext::hilosI18nLanguages => HilosI18nLanguagesTable::class,
        OnlineTestingTableContext::hilosI18nCountries => HilosI18nCountriesTable::class,
        OnlineTestingTableContext::hilosAnalyticsActions => HilosAnalyticsActionsTable::class,
        OnlineTestingTableContext::hilosAnalyticsBrowserSessionList => HilosAnalyticsBrowserSessionListTable::class,
        OnlineTestingTableContext::hilosAnalyticsBrowserSessions => HilosAnalyticsBrowserSessionsTable::class,
        OnlineTestingTableContext::hilosAnalyticsPeople => HilosAnalyticsPeopleTable::class,
        HilosStatusComponentsTable::TABLE => HilosStatusComponentsTable::class,
        HilosStatusSubscribersTable::TABLE => HilosStatusSubscribersTable::class,
        HilosStatusWorksTable::TABLE => HilosStatusWorksTable::class,
        HilosStatusHistoryTable::TABLE => HilosStatusHistoryTable::class,
    ];

    public const array BROWSER_LISTS = [
        HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::class,
        HilosPublicContactsBrowserList::LIST => HilosPublicContactsBrowserList::class,
        HilosContactBlocksBrowserList::LIST => HilosContactBlocksBrowserList::class,
        HilosAdminContactsBrowserList::LIST => HilosAdminContactsBrowserList::class,
    ];

    public const array BROWSER_TABLES = [
        HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::class,
    ];

    public const array BROWSER_DATA = [
        LanguageCardBrowserData::DATA => LanguageCardBrowserData::class,
        CountryCardBrowserData::DATA => CountryCardBrowserData::class,
    ];

    public const array PAGE_LISTS = [
        ProfilePage::PAGE => [
            HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING,
        ],
        ProfileNotificationsPage::PAGE => [
            HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING,
        ],
        ProfileDataPage::PAGE => [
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

    public const array PAGE_DATA = [
        LanguageDetailPage::PAGE => [
            LanguageCardBrowserData::DATA => LanguageCardBrowserData::BINDING,
        ],
        LanguageNamesPage::PAGE => [
            LanguageCardBrowserData::DATA => LanguageCardBrowserData::BINDING,
        ],
        LanguageLocalesPage::PAGE => [
            LanguageCardBrowserData::DATA => LanguageCardBrowserData::BINDING,
        ],
        CountryDetailPage::PAGE => [
            CountryCardBrowserData::DATA => CountryCardBrowserData::BINDING,
        ],
        CountryNamesPage::PAGE => [
            CountryCardBrowserData::DATA => CountryCardBrowserData::BINDING,
        ],
    ];

    public const array PAGE_TABLES = [
        ModerationPage::PAGE => [
            OnlineTestingTableContext::hilosModerationKinds => [],
        ],
        ModerationKindPage::PAGE => [
            OnlineTestingTableContext::hilosModerationKinds => [],
        ],
        ModerationKindRulesPage::PAGE => [
            OnlineTestingTableContext::hilosModerationKinds => [],
            OnlineTestingTableContext::hilosModerationRules => [],
        ],
        TermsHistoryPage::PAGE => [
            OnlineTestingTableContext::hilosTermsHistory => [],
        ],
        PrivacyHistoryPage::PAGE => [
            OnlineTestingTableContext::hilosPrivacyHistory => [],
        ],
        BrowserSessionsPage::PAGE => [
            OnlineTestingTableContext::hilosAnalyticsBrowserSessionList => [],
        ],
        BrowserSessionPage::PAGE => [
            OnlineTestingTableContext::hilosAnalyticsActions => [],
        ],
        PeoplePage::PAGE => [
            OnlineTestingTableContext::hilosAnalyticsPeople => [],
        ],
        PersonPage::PAGE => [
            OnlineTestingTableContext::hilosAnalyticsBrowserSessions => [],
        ],
        ChangeLogFeedPage::PAGE => [
            OnlineTestingTableContext::hilosChangeLogFeed => [],
        ],
        ChangeLogTablesPage::PAGE => [
            OnlineTestingTableContext::hilosChangeLogTables => [],
        ],
        ChangeLogNoisyPage::PAGE => [
            OnlineTestingTableContext::hilosChangeLogNoisyColumns => [],
        ],
        ChangeLogArchivePage::PAGE => [
            OnlineTestingTableContext::hilosChangeLogBatches => [],
        ],
        ChangeLogTableHistoryPage::PAGE => [
            OnlineTestingTableContext::hilosChangeLogHistory => [],
        ],
        ChangeLogTableColumnsPage::PAGE => [
            OnlineTestingTableContext::hilosChangeLogTableColumns => [],
        ],
        ChangeLogTableTriggersPage::PAGE => [
            OnlineTestingTableContext::hilosChangeLogTableTriggers => [],
        ],
        SettingsPage::PAGE => [
            OnlineTestingTableContext::settings => [],
        ],
        AppearancePage::PAGE => [
            OnlineTestingTableContext::hilosAppearanceSettings => [],
        ],
        MaintenanceCirclePage::PAGE => [
            OnlineTestingTableContext::hilosVerifierCircle => [],
        ],
        MaintenanceWordsPage::PAGE => [
            OnlineTestingTableContext::hilosMaintenanceWords => [],
        ],
        MaintenanceNodesPage::PAGE => [
            OnlineTestingTableContext::hilosMaintenanceNodes => [],
        ],
        LogsOverviewPage::PAGE => [
            OnlineTestingTableContext::hilosLogNodes => [],
        ],
        LogsKeysPage::PAGE => [
            OnlineTestingTableContext::hilosLogKeys => [],
        ],
        LogsRotationsPage::PAGE => [
            OnlineTestingTableContext::hilosLogRotations => [],
        ],
        LogsWorkersPage::PAGE => [
            OnlineTestingTableContext::hilosLogWorkers => [],
        ],
        DaemonCronPage::PAGE => [
            OnlineTestingTableContext::hilosDaemonCron => [],
        ],
        DaemonWorkersPage::PAGE => [
            OnlineTestingTableContext::hilosDaemonWorkers => [],
        ],
        DaemonEnvPage::PAGE => [
            OnlineTestingTableContext::hilosDaemonEnvKeys => [],
        ],
        DaemonEnvOrphansPage::PAGE => [
            OnlineTestingTableContext::hilosDaemonEnvOrphans => [],
        ],
        DaemonPlacementPage::PAGE => [
            OnlineTestingTableContext::hilosDaemonPlacement => [],
        ],
        DaemonAgentsPage::PAGE => [
            OnlineTestingTableContext::hilosDaemonAgents => [],
        ],
        DaemonEnvMismatchPage::PAGE => [
            OnlineTestingTableContext::hilosDaemonEnvMismatch => [],
        ],
        DaemonHttpServerPage::PAGE => [
            OnlineTestingTableContext::hilosDaemonHttpRoutes => [],
        ],
        CommunicationsPage::PAGE => [
            OnlineTestingTableContext::hilosCommunicationsChannels => [],
        ],
        CommunicationsChannelConfigurationPage::PAGE => [
            OnlineTestingTableContext::hilosCommunicationsChannelFields => [],
        ],
        CommunicationsDeliveriesPage::PAGE => [
            OnlineTestingTableContext::hilosNotificationDeliveries => [],
        ],
        IntegrationsSecretsPage::PAGE => [
            OnlineTestingTableContext::hilosIntegrationsServiceKeys => [],
        ],
        UsersPage::PAGE => [
            OnlineTestingTableContext::hilosUsers => [],
        ],
        UserPage::PAGE => [
            HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::BINDING,
        ],
        LanguagesListPage::PAGE => [
            OnlineTestingTableContext::hilosI18nLanguages => [],
        ],
        CountriesListPage::PAGE => [
            OnlineTestingTableContext::hilosI18nCountries => [],
        ],
        LanguageNamesPage::PAGE => [
            OnlineTestingTableContext::hilosI18nLanguageNames => [],
        ],
        LanguageLocalesPage::PAGE => [
            OnlineTestingTableContext::hilosI18nLanguageLocales => [],
        ],
        CountryNamesPage::PAGE => [
            OnlineTestingTableContext::hilosI18nCountryNames => [],
        ],
        StatusComponentsPage::PAGE => [HilosStatusComponentsTable::TABLE => []],
        StatusSubscribersPage::PAGE => [HilosStatusSubscribersTable::TABLE => []],
        StatusWorksPage::PAGE => [HilosStatusWorksTable::TABLE => []],
        StatusHistoryPage::PAGE => [HilosStatusHistoryTable::TABLE => []],
    ];

    /**
     * Creates the online-testing database context.
     *
     * @return OnlineTestingDbContext Online-testing database context
     */
    protected static function createDb(): HilosDbContext
    {
        return new OnlineTestingDbContext();
    }

    /**
     * Creates the online-testing runtime context.
     *
     * @return ?OnlineTestingRtContext Online-testing runtime context
     */
    protected static function createRuntime(): ?RtContext
    {
        return new OnlineTestingRtContext();
    }

    /**
     * Creates the online-testing table context.
     *
     * @return ?OnlineTestingTableContext Online-testing table context
     */
    protected static function createTable(): ?TableContext
    {
        return new OnlineTestingTableContext();
    }

    /**
     * Creates the online-testing browser-facing context.
     *
     * @return ?OnlineTestingBrowserContext Online-testing browser context
     */
    protected static function createBrowser(): ?BrowserContext
    {
        return new OnlineTestingBrowserContext();
    }

    /**
     * @return ?OnlineTestingFsContext Project filesystem bindings
     */
    protected static function createFs(): ?FsContext
    {
        return new OnlineTestingFsContext();
    }
}
