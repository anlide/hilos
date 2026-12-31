<?php

declare(strict_types=1);

namespace Demo\Polls;

use Demo\Polls\Pages\Hilos\Moderation\ModerationPage;
use Demo\Polls\Pages\Hilos\Moderation\ModerationKindPage;
use Demo\Polls\Pages\Hilos\Moderation\ModerationKindRulesPage;
use Hilos\Moderation\ModerationAgent;
use Hilos\Moderation\ModerationAgentDaemon;
use Hilos\Moderation\Library\ModerationRulesLibraryAgent;
use Hilos\Moderation\Library\ModerationRulesLibraryAgentDaemon;
use Hilos\Tables\Moderation\HilosModerationKindsTable;
use Hilos\Tables\Moderation\HilosModerationRulesTable;
use Demo\Polls\Agents\Hilos\DemoHilosLegalAgent;
use Demo\Polls\Core\Agent\Daemon\Hilos\DemoHilosLegalAgentDaemon;
use Demo\Polls\Pages\Hilos\Legal\LegalPage;
use Demo\Polls\Pages\Hilos\Legal\LegalDocumentsPage;
use Demo\Polls\Pages\Hilos\Legal\LegalDocumentPage;
use Demo\Polls\Pages\Hilos\Legal\LegalDocumentSetPage;
use Demo\Polls\Pages\Hilos\Legal\LegalDocumentDeviationsPage;
use Demo\Polls\Pages\Hilos\Legal\LegalDocumentRevisionsPage;
use Demo\Polls\Pages\Hilos\Legal\LegalRevisionPage;
use Demo\Polls\Pages\Hilos\Legal\LegalRevisionTextPage;
use Demo\Polls\Pages\Hilos\Legal\LegalAcceptancesPage;
use Demo\Polls\Pages\Hilos\Legal\LegalSettingsPage;
use Demo\Polls\Tables\HilosLegal\HilosLegalAcceptancesTable;
use Hilos\Tables\Analytics\HilosAnalyticsActionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionListTable;
use Hilos\Tables\Legal\HilosTermsHistoryTable;
use Hilos\Tables\Legal\HilosPrivacyHistoryTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsPeopleTable;
use Hilos\Tables\I18n\HilosI18nCountriesTable;
use Hilos\Tables\I18n\HilosI18nCountryNamesTable;
use Hilos\Tables\I18n\HilosI18nLanguageLocalesTable;
use Hilos\Tables\I18n\HilosI18nLanguageNamesTable;
use Hilos\Tables\I18n\HilosI18nLanguagesTable;
use Hilos\Tables\Legal\HilosLegalDocumentsTable;
use Hilos\Tables\Legal\HilosLegalDocumentSetTable;
use Hilos\Tables\Legal\HilosLegalDocumentDeviationsTable;
use Hilos\Tables\Legal\HilosLegalChecksTable;
use Hilos\Tables\Legal\HilosLegalRevisionsTable;
use Hilos\Tables\Legal\HilosLegalSettingsTable;

use Demo\Polls\Agents\Hilos\DataExportAgent;
use Demo\Polls\Agents\Hilos\DemoHilosAgent;
use Demo\Polls\Agents\Hilos\DemoHilosAnalyticsAgent;
use Demo\Polls\Agents\Hilos\DemoHilosDaemonAgent;
use Demo\Polls\Agents\Hilos\DemoHilosLogsAgent;
use Demo\Polls\Agents\Hilos\FilesLibraryAgent;
use Demo\Polls\Agents\Hilos\NotificationsLibraryAgent;
use Demo\Polls\Agents\Hilos\SessionsLibraryAgent;
use Demo\Polls\Agents\Hilos\UserAgent;
use Demo\Polls\Agents\Hilos\UsersLibraryAgent;
use Demo\Polls\Agents\OAuthAgent;
use Demo\Polls\Agents\PollsAgent;
use Demo\Polls\Auth\PollsAccountDataOwnerDirectory;
use Demo\Polls\Auth\PollsAuthMethodDirectory;
use Demo\Polls\Auth\PollsCodeChannelRegistry;
use Demo\Polls\Auth\PollsOAuthProviderDirectory;
use Demo\Polls\Browser\PollsBrowserContext;
use Demo\Polls\Core\Agent\Daemon\Hilos\DemoHilosAgentDaemon;
use Demo\Polls\Core\Agent\Daemon\Hilos\DemoHilosAnalyticsAgentDaemon;
use Demo\Polls\Core\Agent\Daemon\Hilos\DemoHilosDaemonAgentDaemon;
use Demo\Polls\Core\Agent\Daemon\Hilos\DemoHilosLogsAgentDaemon;
use Demo\Polls\Core\Agent\Daemon\Hilos\FilesLibraryAgentDaemon;
use Demo\Polls\Core\Agent\Daemon\Hilos\NotificationsLibraryAgentDaemon;
use Demo\Polls\Core\Agent\Daemon\Hilos\SessionsLibraryAgentDaemon;
use Demo\Polls\Core\Agent\Daemon\Hilos\UserAgentDaemon;
use Demo\Polls\Core\Agent\Daemon\Hilos\UsersLibraryAgentDaemon;
use Demo\Polls\Core\Agent\Daemon\OAuthAgentDaemon;
use Demo\Polls\Core\Agent\Daemon\PollsAgentDaemon;
use Demo\Polls\Database\PollsDbContext;
use Demo\Polls\Database\Pages\PageCatalog;
use Demo\Polls\Database\Settings\PollsSettingsCatalog;
use Demo\Polls\Environment\PollsEnvCatalog;
use Demo\Polls\Fs\PollsFsContext;
use Demo\Polls\Legal\PollsLegalCatalog;
use Demo\Polls\Notification\PollsDeliveryChannelRegistry;
use Demo\Polls\Pages\Hilos\AboutPage;
use Demo\Polls\Pages\Hilos\PublicContactsPage;
use Demo\Polls\Pages\Hilos\Communications\CommunicationsChannelPage;
use Demo\Polls\Pages\Hilos\Communications\CommunicationsChannelConfigurationPage;
use Demo\Polls\Pages\Hilos\Communications\CommunicationsChannelFramePage;
use Demo\Polls\Pages\Hilos\Communications\CommunicationsDeliveriesPage;
use Demo\Polls\Pages\Hilos\Integrations\IntegrationsPage;
use Demo\Polls\Pages\Hilos\Integrations\IntegrationsSecretsPage;
use Demo\Polls\Pages\Hilos\Contacts\ContactsPage;
use Demo\Polls\Pages\Hilos\Communications\CommunicationsPage;
use Demo\Polls\Pages\Hilos\DashboardPage;
use Demo\Polls\Pages\Hilos\AnalyticsPage;
use Demo\Polls\Pages\Hilos\Analytics\BrowserSessionsPage;
use Demo\Polls\Pages\Hilos\Analytics\BrowserSessionPage;
use Demo\Polls\Pages\Hilos\Analytics\PeoplePage;
use Demo\Polls\Pages\Hilos\Analytics\PersonPage;
use Demo\Polls\Pages\Hilos\LicensePage;
use Demo\Polls\Pages\Hilos\LicenseDependenciesPage;
use Demo\Polls\Pages\Hilos\Daemon\DaemonPage;
use Demo\Polls\Pages\Hilos\Daemon\DaemonPlacementPage;
use Demo\Polls\Pages\Hilos\Daemon\DaemonNodePage;
use Demo\Polls\Pages\Hilos\Daemon\DaemonWorkersPage;
use Demo\Polls\Pages\Hilos\Daemon\DaemonAgentsPage;
use Demo\Polls\Pages\Hilos\Daemon\DaemonCronPage;
use Demo\Polls\Pages\Hilos\Daemon\DaemonWebsocketsPage;
use Demo\Polls\Pages\Hilos\Daemon\DaemonHttpServerPage;
use Demo\Polls\Pages\Hilos\Daemon\DaemonEnvPage;
use Demo\Polls\Pages\Hilos\Daemon\DaemonEnvOrphansPage;
use Demo\Polls\Pages\Hilos\Daemon\DaemonEnvMismatchPage;
use Demo\Polls\Pages\Hilos\Logs\LogsKeysPage;
use Demo\Polls\Pages\Hilos\Logs\LogsOverviewPage;
use Demo\Polls\Pages\Hilos\Logs\LogsRotationsPage;
use Demo\Polls\Pages\Hilos\Logs\LogsSettingsPage;
use Demo\Polls\Pages\Hilos\Logs\LogsViewPage;
use Demo\Polls\Pages\Hilos\Logs\LogsWorkersPage;
use Demo\Polls\Pages\Hilos\Maintenance\MaintenanceCirclePage;
use Demo\Polls\Pages\Hilos\Maintenance\MaintenanceNodesPage;
use Demo\Polls\Pages\Hilos\Maintenance\MaintenanceWordsPage;
use Demo\Polls\Pages\Hilos\Maintenance\MaintenancePage;
use Demo\Polls\Pages\Hilos\Status\StatusPage;
use Demo\Polls\Pages\Hilos\Status\StatusComponentsPage;
use Demo\Polls\Pages\Hilos\Status\StatusSubscribersPage;
use Demo\Polls\Pages\Hilos\Status\StatusWorksPage;
use Demo\Polls\Pages\Hilos\Status\StatusHistoryPage;
use Hilos\Tables\Status\HilosStatusComponentsTable;
use Hilos\Tables\Status\HilosStatusSubscribersTable;
use Hilos\Tables\Status\HilosStatusWorksTable;
use Hilos\Tables\Status\HilosStatusHistoryTable;
use Demo\Polls\Pages\Hilos\PrivacyPage;
use Demo\Polls\Pages\Hilos\PrivacyHistoryPage;
use Demo\Polls\Pages\Hilos\AppearancePage;
use Demo\Polls\Pages\Hilos\SettingsPage;
use Demo\Polls\Pages\Hilos\I18nPage;
use Demo\Polls\Pages\Hilos\I18n\Lists\LanguagesListPage;
use Demo\Polls\Pages\Hilos\I18n\Details\CountryDetailPage;
use Demo\Polls\Pages\Hilos\I18n\Details\CountryNamesPage;
use Demo\Polls\Pages\Hilos\I18n\Details\LanguageDetailPage;
use Demo\Polls\Pages\Hilos\I18n\Details\LanguageLocalesPage;
use Demo\Polls\Pages\Hilos\I18n\Details\LanguageNamesPage;
use Demo\Polls\Pages\Hilos\I18n\Lists\CountriesListPage;
use Demo\Polls\Pages\Hilos\TermsPage;
use Demo\Polls\Pages\Hilos\TermsHistoryPage;
use Demo\Polls\Groups\Hilos\LanguagesGroup;
use Demo\Polls\Groups\Hilos\NotificationsGroup;
use Demo\Polls\Groups\Hilos\StringsGroup;
use Demo\Polls\Pages\Hilos\Security\SecurityOAuthPage;
use Demo\Polls\Pages\Hilos\Security\SecurityOAuthProviderPage;
use Demo\Polls\Pages\Hilos\Security\SecurityImpersonationPage;
use Demo\Polls\Pages\Hilos\Security\SecuritySignInMethodsPage;
use Demo\Polls\Pages\Hilos\Security\SecurityPage;
use Demo\Polls\Pages\Hilos\ProfilePage;
use Demo\Polls\Pages\Hilos\ProfileSignInPage;
use Demo\Polls\Pages\Hilos\ProfileSessionsPage;
use Demo\Polls\Pages\Hilos\ProfileSecurityPage;
use Demo\Polls\Pages\Hilos\ProfileAgreementsPage;
use Demo\Polls\Pages\Hilos\ProfileAgreementsHistoryPage;
use Demo\Polls\Pages\Hilos\ProfileDataPage;
use Demo\Polls\Pages\Hilos\Security\SecurityStepUpPage;
use Demo\Polls\Pages\Hilos\Security\SecurityTwoFactorPage;
use Demo\Polls\Pages\Hilos\Users\UserPage;
use Demo\Polls\Pages\Hilos\Users\UsersPage;
use Demo\Polls\Pages\MainPage;
use Demo\Polls\Runtime\View\Context\PollsRtContext;
use Demo\Polls\Tables\HilosUser\HilosUsersTable;
use Demo\Polls\Tables\PollsTableContext;
use Hilos\Auth\Code\AuthCodeAgent;
use Hilos\Auth\Code\AuthCodeAgentDaemon;
use Hilos\Auth\Throttle\Agent\AuthThrottleAgent;
use Hilos\Auth\Throttle\Agent\AuthThrottleAgentDaemon;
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
use Demo\Polls\Browser\Data\SelfConnectionBrowserData;
use Demo\Polls\Browser\List\ProfileSessionsBrowserList;
use Demo\Polls\Browser\PollsBrowserRef;
use Hilos\Core\Browser\Config\BrowserParamKey;
use Hilos\Core\Browser\Config\BrowserRuntimeParam;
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
use Hilos\Files\Image\ImagesAgent;
use Hilos\Files\Image\ImagesAgentDaemon;
use Hilos\Files\Upload\UploadsAgent;
use Hilos\Files\Upload\UploadsAgentDaemon;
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
use Hilos\Mail\Delivery\MailDeliveryChannelAgent;
use Hilos\Mail\Delivery\MailDeliveryChannelAgentDaemon;
use Hilos\Pages\Contacts\HilosAdminContactsBrowserList;
use Hilos\Pages\Contacts\HilosContactBlocksBrowserList;
use Hilos\Pages\Contacts\HilosPublicContactsBrowserList;
use Hilos\Pages\Profile\HilosProfileIdentitiesBrowserList;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Sms\Delivery\SmsRawSendAgent;
use Hilos\Sms\Delivery\SmsDeliveryChannelAgentDaemon;
use Hilos\Tables\Communications\HilosCommunicationsChannelFieldsTable;
use Hilos\Tables\Communications\HilosCommunicationsChannelsTable;
use Hilos\Tables\Communications\HilosNotificationDeliveriesTable;
use Hilos\Tables\Integrations\HilosIntegrationsServiceKeysTable;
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
use Hilos\Tables\ProtectedMode\HilosVerifierCircleTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceNodesTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceWordsTable;
use Hilos\Tables\Security\HilosSecurityOAuthProviderFieldsTable;
use Hilos\Tables\Security\HilosSecurityOAuthProvidersTable;
use Hilos\Tables\Security\HilosSecurityOAuthRedirectTable;
use Hilos\Tables\Security\HilosSecuritySignInMethodsTable;
use Hilos\Tables\Security\HilosSecurityTwoFactorTable;
use Hilos\Tables\Security\HilosSecurityStepUpTable;
use Hilos\Tables\Security\HilosSecurityImpersonationTable;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Tables\Appearance\HilosAppearanceSettingsTable;
use Hilos\Tables\Users\HilosUserDetailBrowserTable;
use Hilos\Tables\Users\HilosUserPhotoBrowserTable;
use Demo\Polls\Agents\Hilos\DemoHilosChangeLogAgent;
use Demo\Polls\Agents\Hilos\DemoHilosChangeLogArchiverAgent;
use Demo\Polls\Core\Agent\Daemon\Hilos\DemoHilosChangeLogAgentDaemon;
use Demo\Polls\Core\Agent\Daemon\Hilos\DemoHilosChangeLogArchiverAgentDaemon;
use Demo\Polls\Pages\Hilos\ChangeLog\ChangeLogArchivePage;
use Demo\Polls\Pages\Hilos\ChangeLog\ChangeLogDashboardPage;
use Demo\Polls\Pages\Hilos\ChangeLog\ChangeLogFeedPage;
use Demo\Polls\Pages\Hilos\ChangeLog\ChangeLogNoisyPage;
use Demo\Polls\Pages\Hilos\ChangeLog\ChangeLogTablesPage;
use Demo\Polls\Pages\Hilos\ChangeLog\ChangeLogTablePage;
use Demo\Polls\Pages\Hilos\ChangeLog\ChangeLogTableColumnsPage;
use Demo\Polls\Pages\Hilos\ChangeLog\ChangeLogTableTriggersPage;
use Demo\Polls\Pages\Hilos\ChangeLog\ChangeLogTableHistoryPage;
use Hilos\Tables\ChangeLog\HilosChangeLogFeedTable;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTableColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTableTriggersTable;
use Hilos\Tables\ChangeLog\HilosChangeLogBatchesTable;
use Hilos\Tables\ChangeLog\HilosChangeLogNoisyColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTablesTable;
use Hilos\Core\Agent\Daemon\StatusAgentDaemon;
use Hilos\Status\StatusAgent;

/**
 * Hilos - Main app facade for data access.
 *
 * Usage:
 * - Hilos::$env[EnvConstants::HTTP_STATUS_HOST]->string()
 * - Hilos::$db->settings
 * - Hilos::$setting->catalog()
 * - Hilos::$rt->connections
 * - Hilos::$table->settings
 *
 * @property-read PollsDbContext $db Database context (narrows parent's DbContext for IDE)
 * @property-read EnvAccessor $env Environment accessor (narrows parent's EnvAccessor for IDE)
 * @property-read SettingsAccessor $setting Settings accessor (narrows parent's SettingsAccessor for IDE)
 * @property-read PollsRtContext $rt Runtime context (narrows parent's RtContext for IDE)
 * @property-read PollsTableContext $table Table context (narrows parent's TableContext for IDE)
 * @property-read PollsBrowserContext $browser Browser context (narrows parent's BrowserContext for IDE)
 */
final class Hilos extends HilosFacade
{
    protected const string ENV_CATALOG = PollsEnvCatalog::class;

    protected const string SETTINGS_CATALOG = PollsSettingsCatalog::class;

    protected const string PAGE_CATALOG = PageCatalog::class;

    protected const string NOTIFICATION_CHANNEL_REGISTRY = PollsDeliveryChannelRegistry::class;

    protected const string CODE_CHANNEL_REGISTRY = PollsCodeChannelRegistry::class;

    protected const string AUTH_METHOD_DIRECTORY = PollsAuthMethodDirectory::class;

    protected const string OAUTH_PROVIDER_DIRECTORY = PollsOAuthProviderDirectory::class;

    protected const string ACCOUNT_DATA_OWNER_DIRECTORY = PollsAccountDataOwnerDirectory::class;

    protected const ?string LEGAL_CATALOG = PollsLegalCatalog::class;

    // TODO(HIL-1090): switch HilosFeature::BACKUP on in polls once more than six demos are implemented.
    // Until then, its page answers 404 and has no dashboard card.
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
        HilosFeature::CODE_CHANNELS,
        HilosFeature::FILES,
        HilosFeature::UPLOADS,
        HilosFeature::IMAGES,
        HilosFeature::PROFILE_PHOTO,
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
        SecurityPage::PAGE => SecurityPage::class,
        SecurityTwoFactorPage::PAGE => SecurityTwoFactorPage::class,
        SecurityStepUpPage::PAGE => SecurityStepUpPage::class,
        LegalPage::PAGE => LegalPage::class,
        LegalDocumentsPage::PAGE => LegalDocumentsPage::class,
        LegalDocumentPage::PAGE => LegalDocumentPage::class,
        LegalDocumentSetPage::PAGE => LegalDocumentSetPage::class,
        LegalDocumentDeviationsPage::PAGE => LegalDocumentDeviationsPage::class,
        LegalDocumentRevisionsPage::PAGE => LegalDocumentRevisionsPage::class,
        LegalRevisionPage::PAGE => LegalRevisionPage::class,
        LegalRevisionTextPage::PAGE => LegalRevisionTextPage::class,
        LegalAcceptancesPage::PAGE => LegalAcceptancesPage::class,
        LegalSettingsPage::PAGE => LegalSettingsPage::class,
        ProfilePage::PAGE => ProfilePage::class,
        ProfileSignInPage::PAGE => ProfileSignInPage::class,
        ProfileSessionsPage::PAGE => ProfileSessionsPage::class,
        ProfileSecurityPage::PAGE => ProfileSecurityPage::class,
        ProfileAgreementsPage::PAGE => ProfileAgreementsPage::class,
        ProfileAgreementsHistoryPage::PAGE => ProfileAgreementsHistoryPage::class,
        ProfileDataPage::PAGE => ProfileDataPage::class,
        SecurityOAuthPage::PAGE => SecurityOAuthPage::class,
        SecurityOAuthProviderPage::PAGE => SecurityOAuthProviderPage::class,
        SecuritySignInMethodsPage::PAGE => SecuritySignInMethodsPage::class,
        SecurityImpersonationPage::PAGE => SecurityImpersonationPage::class,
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
        FilesLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => FilesLibraryAgent::class,
            AgentRegistryKey::DAEMON => FilesLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        UploadsAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => UploadsAgent::class,
            AgentRegistryKey::DAEMON => UploadsAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        ImagesAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => ImagesAgent::class,
            AgentRegistryKey::DAEMON => ImagesAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        DemoHilosChangeLogAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosChangeLogAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosChangeLogAgentDaemon::class,
        ],
        DemoHilosChangeLogArchiverAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosChangeLogArchiverAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosChangeLogArchiverAgentDaemon::class,
        ],
        DataExportAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DataExportAgent::class,
            AgentRegistryKey::DAEMON => DataExportAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        PollsAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => PollsAgent::class,
            AgentRegistryKey::DAEMON => PollsAgentDaemon::class,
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
        DemoHilosLegalAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosLegalAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosLegalAgentDaemon::class,
        ],
        OAuthAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => OAuthAgent::class,
            AgentRegistryKey::DAEMON => OAuthAgentDaemon::class,
        ],
        MailDeliveryChannelAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => MailDeliveryChannelAgent::class,
            AgentRegistryKey::DAEMON => MailDeliveryChannelAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        SmsRawSendAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => SmsRawSendAgent::class,
            AgentRegistryKey::DAEMON => SmsDeliveryChannelAgentDaemon::class,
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
        AuthCodeAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => AuthCodeAgent::class,
            AgentRegistryKey::DAEMON => AuthCodeAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::NODE,
        ],
    ];

    public const array TABLES = [
        PollsTableContext::hilosModerationKinds => HilosModerationKindsTable::class,
        PollsTableContext::hilosModerationRules => HilosModerationRulesTable::class,
        PollsTableContext::hilosTermsHistory => HilosTermsHistoryTable::class,
        PollsTableContext::hilosPrivacyHistory => HilosPrivacyHistoryTable::class,
        PollsTableContext::hilosChangeLogFeed => HilosChangeLogFeedTable::class,
        PollsTableContext::hilosChangeLogHistory => HilosChangeLogHistoryTable::class,
        PollsTableContext::hilosChangeLogTableColumns => HilosChangeLogTableColumnsTable::class,
        PollsTableContext::hilosChangeLogTableTriggers => HilosChangeLogTableTriggersTable::class,
        PollsTableContext::hilosChangeLogBatches => HilosChangeLogBatchesTable::class,
        PollsTableContext::hilosChangeLogNoisyColumns => HilosChangeLogNoisyColumnsTable::class,
        PollsTableContext::hilosChangeLogTables => HilosChangeLogTablesTable::class,
        PollsTableContext::settings => HilosSettingsTable::class,
        PollsTableContext::hilosAppearanceSettings => HilosAppearanceSettingsTable::class,
        PollsTableContext::hilosUsers => HilosUsersTable::class,
        PollsTableContext::hilosVerifierCircle => HilosVerifierCircleTable::class,
        PollsTableContext::hilosMaintenanceNodes => HilosMaintenanceNodesTable::class,
        PollsTableContext::hilosMaintenanceWords => HilosMaintenanceWordsTable::class,
        PollsTableContext::hilosLogKeys => HilosLogKeysTable::class,
        PollsTableContext::hilosLogNodes => HilosLogNodesTable::class,
        PollsTableContext::hilosLogRotations => HilosLogRotationsTable::class,
        PollsTableContext::hilosLogWorkers => HilosLogWorkersTable::class,
        PollsTableContext::hilosDaemonCron => HilosDaemonCronTable::class,
        PollsTableContext::hilosDaemonWorkers => HilosDaemonWorkersTable::class,
        PollsTableContext::hilosDaemonEnvKeys => HilosDaemonEnvKeysTable::class,
        PollsTableContext::hilosDaemonEnvOrphans => HilosDaemonEnvOrphansTable::class,
        PollsTableContext::hilosDaemonAgents => HilosDaemonAgentsTable::class,
        PollsTableContext::hilosDaemonEnvMismatch => HilosDaemonEnvMismatchTable::class,
        PollsTableContext::hilosDaemonHttpRoutes => HilosDaemonHttpRoutesTable::class,
        PollsTableContext::hilosDaemonPlacement => HilosDaemonPlacementTable::class,
        PollsTableContext::hilosCommunicationsChannels => HilosCommunicationsChannelsTable::class,
        PollsTableContext::hilosCommunicationsChannelFields => HilosCommunicationsChannelFieldsTable::class,
        PollsTableContext::hilosNotificationDeliveries => HilosNotificationDeliveriesTable::class,
        PollsTableContext::hilosIntegrationsServiceKeys => HilosIntegrationsServiceKeysTable::class,
        PollsTableContext::hilosSecurityOauthProviders => HilosSecurityOAuthProvidersTable::class,
        PollsTableContext::hilosSecurityOauthProviderFields => HilosSecurityOAuthProviderFieldsTable::class,
        PollsTableContext::hilosSecurityOauthRedirect => HilosSecurityOAuthRedirectTable::class,
        PollsTableContext::hilosSecuritySignInMethods => HilosSecuritySignInMethodsTable::class,
        PollsTableContext::hilosSecurityTwoFactor => HilosSecurityTwoFactorTable::class,
        PollsTableContext::hilosSecurityImpersonation => HilosSecurityImpersonationTable::class,
        PollsTableContext::hilosLegalDocuments => HilosLegalDocumentsTable::class,
        PollsTableContext::hilosLegalDocumentSet => HilosLegalDocumentSetTable::class,
        PollsTableContext::hilosLegalDocumentDeviations => HilosLegalDocumentDeviationsTable::class,
        PollsTableContext::hilosLegalChecks => HilosLegalChecksTable::class,
        PollsTableContext::hilosLegalRevisions => HilosLegalRevisionsTable::class,
        PollsTableContext::hilosLegalAcceptances => HilosLegalAcceptancesTable::class,
        PollsTableContext::hilosLegalSettings => HilosLegalSettingsTable::class,
        PollsTableContext::hilosSecurityStepUp => HilosSecurityStepUpTable::class,
        PollsTableContext::hilosI18nLanguageNames => HilosI18nLanguageNamesTable::class,
        PollsTableContext::hilosI18nCountryNames => HilosI18nCountryNamesTable::class,
        PollsTableContext::hilosI18nLanguageLocales => HilosI18nLanguageLocalesTable::class,
        PollsTableContext::hilosI18nLanguages => HilosI18nLanguagesTable::class,
        PollsTableContext::hilosI18nCountries => HilosI18nCountriesTable::class,
        PollsTableContext::hilosAnalyticsActions => HilosAnalyticsActionsTable::class,
        PollsTableContext::hilosAnalyticsBrowserSessionList => HilosAnalyticsBrowserSessionListTable::class,
        PollsTableContext::hilosAnalyticsBrowserSessions => HilosAnalyticsBrowserSessionsTable::class,
        PollsTableContext::hilosAnalyticsPeople => HilosAnalyticsPeopleTable::class,
        HilosStatusComponentsTable::TABLE => HilosStatusComponentsTable::class,
        HilosStatusSubscribersTable::TABLE => HilosStatusSubscribersTable::class,
        HilosStatusWorksTable::TABLE => HilosStatusWorksTable::class,
        HilosStatusHistoryTable::TABLE => HilosStatusHistoryTable::class,
    ];

    public const array BROWSER_LISTS = [
        HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::class,
        ProfileSessionsBrowserList::LIST => ProfileSessionsBrowserList::class,
        HilosPublicContactsBrowserList::LIST => HilosPublicContactsBrowserList::class,
        HilosContactBlocksBrowserList::LIST => HilosContactBlocksBrowserList::class,
        HilosAdminContactsBrowserList::LIST => HilosAdminContactsBrowserList::class,
    ];

    public const array BROWSER_DATA = [
        LanguageCardBrowserData::DATA => LanguageCardBrowserData::class,
        CountryCardBrowserData::DATA => CountryCardBrowserData::class,
        SelfConnectionBrowserData::DATA => SelfConnectionBrowserData::class,
    ];

    public const array BROWSER_TABLES = [
        HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::class,
        HilosUserPhotoBrowserTable::TABLE => HilosUserPhotoBrowserTable::class,
    ];

    public const array PAGE_LISTS = [
        ProfilePage::PAGE => [
            HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING,
        ],
        ProfileSignInPage::PAGE => [
            HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING,
        ],
        ProfileSessionsPage::PAGE => [
            HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING,
            ProfileSessionsBrowserList::LIST => [
                BrowserParamKey::PARAMS => [
                    BrowserRuntimeParam::ACCEPT_KEY => PollsBrowserRef::ACCEPT_KEY,
                ],
            ],
        ],
        ProfileSecurityPage::PAGE => [
            HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING,
        ],
        ProfileAgreementsPage::PAGE => [
            HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING,
        ],
        ProfileAgreementsHistoryPage::PAGE => [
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
        ProfilePage::PAGE => [
            SelfConnectionBrowserData::DATA => [
                BrowserParamKey::PARAMS => [
                    BrowserRuntimeParam::ACCEPT_KEY => PollsBrowserRef::ACCEPT_KEY,
                ],
            ],
        ],
        ProfileSessionsPage::PAGE => [
            SelfConnectionBrowserData::DATA => [
                BrowserParamKey::PARAMS => [
                    BrowserRuntimeParam::ACCEPT_KEY => PollsBrowserRef::ACCEPT_KEY,
                ],
            ],
        ],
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
            PollsTableContext::hilosModerationKinds => [],
        ],
        ModerationKindPage::PAGE => [
            PollsTableContext::hilosModerationKinds => [],
        ],
        ModerationKindRulesPage::PAGE => [
            PollsTableContext::hilosModerationKinds => [],
            PollsTableContext::hilosModerationRules => [],
        ],
        TermsHistoryPage::PAGE => [
            PollsTableContext::hilosTermsHistory => [],
        ],
        PrivacyHistoryPage::PAGE => [
            PollsTableContext::hilosPrivacyHistory => [],
        ],
        BrowserSessionsPage::PAGE => [
            PollsTableContext::hilosAnalyticsBrowserSessionList => [],
        ],
        BrowserSessionPage::PAGE => [
            PollsTableContext::hilosAnalyticsActions => [],
        ],
        PeoplePage::PAGE => [
            PollsTableContext::hilosAnalyticsPeople => [],
        ],
        PersonPage::PAGE => [
            PollsTableContext::hilosAnalyticsBrowserSessions => [],
        ],
        ChangeLogFeedPage::PAGE => [
            PollsTableContext::hilosChangeLogFeed => [],
        ],
        ChangeLogTablesPage::PAGE => [
            PollsTableContext::hilosChangeLogTables => [],
        ],
        ChangeLogNoisyPage::PAGE => [
            PollsTableContext::hilosChangeLogNoisyColumns => [],
        ],
        ChangeLogArchivePage::PAGE => [
            PollsTableContext::hilosChangeLogBatches => [],
        ],
        ChangeLogTableHistoryPage::PAGE => [
            PollsTableContext::hilosChangeLogHistory => [],
        ],
        ChangeLogTableColumnsPage::PAGE => [
            PollsTableContext::hilosChangeLogTableColumns => [],
        ],
        ChangeLogTableTriggersPage::PAGE => [
            PollsTableContext::hilosChangeLogTableTriggers => [],
        ],
        SettingsPage::PAGE => [
            PollsTableContext::settings => [],
        ],
        AppearancePage::PAGE => [
            PollsTableContext::hilosAppearanceSettings => [],
        ],
        MaintenanceCirclePage::PAGE => [
            PollsTableContext::hilosVerifierCircle => [],
        ],
        MaintenanceWordsPage::PAGE => [
            PollsTableContext::hilosMaintenanceWords => [],
        ],
        MaintenanceNodesPage::PAGE => [
            PollsTableContext::hilosMaintenanceNodes => [],
        ],
        LogsOverviewPage::PAGE => [
            PollsTableContext::hilosLogNodes => [],
        ],
        LogsKeysPage::PAGE => [
            PollsTableContext::hilosLogKeys => [],
        ],
        LogsRotationsPage::PAGE => [
            PollsTableContext::hilosLogRotations => [],
        ],
        LogsWorkersPage::PAGE => [
            PollsTableContext::hilosLogWorkers => [],
        ],
        DaemonCronPage::PAGE => [
            PollsTableContext::hilosDaemonCron => [],
        ],
        DaemonWorkersPage::PAGE => [
            PollsTableContext::hilosDaemonWorkers => [],
        ],
        DaemonEnvPage::PAGE => [
            PollsTableContext::hilosDaemonEnvKeys => [],
        ],
        DaemonEnvOrphansPage::PAGE => [
            PollsTableContext::hilosDaemonEnvOrphans => [],
        ],
        DaemonPlacementPage::PAGE => [
            PollsTableContext::hilosDaemonPlacement => [],
        ],
        DaemonAgentsPage::PAGE => [
            PollsTableContext::hilosDaemonAgents => [],
        ],
        DaemonEnvMismatchPage::PAGE => [
            PollsTableContext::hilosDaemonEnvMismatch => [],
        ],
        DaemonHttpServerPage::PAGE => [
            PollsTableContext::hilosDaemonHttpRoutes => [],
        ],
        CommunicationsPage::PAGE => [
            PollsTableContext::hilosCommunicationsChannels => [],
        ],
        CommunicationsChannelConfigurationPage::PAGE => [
            PollsTableContext::hilosCommunicationsChannelFields => [],
        ],
        CommunicationsDeliveriesPage::PAGE => [
            PollsTableContext::hilosNotificationDeliveries => [],
        ],
        IntegrationsSecretsPage::PAGE => [
            PollsTableContext::hilosIntegrationsServiceKeys => [],
        ],
        SecurityOAuthPage::PAGE => [
            PollsTableContext::hilosSecurityOauthRedirect => [],
            PollsTableContext::hilosSecurityOauthProviders => [],
        ],
        SecurityOAuthProviderPage::PAGE => [
            PollsTableContext::hilosSecurityOauthProviders => [],
            PollsTableContext::hilosSecurityOauthProviderFields => [],
        ],
        SecuritySignInMethodsPage::PAGE => [
            PollsTableContext::hilosSecuritySignInMethods => [],
        ],
        SecurityTwoFactorPage::PAGE => [
            PollsTableContext::hilosSecurityTwoFactor => [],
        ],
        SecurityStepUpPage::PAGE => [
            PollsTableContext::hilosSecurityStepUp => [],
        ],
        SecurityImpersonationPage::PAGE => [
            PollsTableContext::hilosSecurityImpersonation => [],
        ],
        LegalPage::PAGE => [
            PollsTableContext::hilosLegalChecks => [],
            PollsTableContext::hilosLegalSettings => [],
        ],
        LegalDocumentsPage::PAGE => [
            PollsTableContext::hilosLegalDocuments => [],
            PollsTableContext::hilosLegalSettings => [],
        ],
        LegalDocumentPage::PAGE => [
            PollsTableContext::hilosLegalSettings => [],
        ],
        LegalDocumentSetPage::PAGE => [
            PollsTableContext::hilosLegalDocumentSet => [],
        ],
        LegalDocumentDeviationsPage::PAGE => [
            PollsTableContext::hilosLegalDocumentDeviations => [],
        ],
        LegalDocumentRevisionsPage::PAGE => [
            PollsTableContext::hilosLegalRevisions => [],
        ],
        LegalRevisionPage::PAGE => [
            PollsTableContext::hilosLegalRevisions => [],
        ],
        LegalRevisionTextPage::PAGE => [],
        LegalAcceptancesPage::PAGE => [
            PollsTableContext::hilosLegalAcceptances => [],
        ],
        LegalSettingsPage::PAGE => [
            PollsTableContext::hilosLegalSettings => [],
        ],
        UsersPage::PAGE => [
            PollsTableContext::hilosUsers => [],
        ],
        UserPage::PAGE => [
            HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::BINDING,
            HilosUserPhotoBrowserTable::TABLE => HilosUserPhotoBrowserTable::BINDING,
        ],
        LanguagesListPage::PAGE => [
            PollsTableContext::hilosI18nLanguages => [],
        ],
        CountriesListPage::PAGE => [
            PollsTableContext::hilosI18nCountries => [],
        ],
        LanguageNamesPage::PAGE => [
            PollsTableContext::hilosI18nLanguageNames => [],
        ],
        LanguageLocalesPage::PAGE => [
            PollsTableContext::hilosI18nLanguageLocales => [],
        ],
        CountryNamesPage::PAGE => [
            PollsTableContext::hilosI18nCountryNames => [],
        ],
        StatusComponentsPage::PAGE => [HilosStatusComponentsTable::TABLE => []],
        StatusSubscribersPage::PAGE => [HilosStatusSubscribersTable::TABLE => []],
        StatusWorksPage::PAGE => [HilosStatusWorksTable::TABLE => []],
        StatusHistoryPage::PAGE => [HilosStatusHistoryTable::TABLE => []],
    ];

    /**
     * Creates the polls database context.
     *
     * @return PollsDbContext Polls database context
     */
    protected static function createDb(): HilosDbContext
    {
        return new PollsDbContext();
    }

    /**
     * Creates the polls runtime context.
     *
     * @return ?PollsRtContext Polls runtime context
     */
    protected static function createRuntime(): ?RtContext
    {
        return new PollsRtContext();
    }

    /**
     * Creates the polls table context.
     *
     * @return ?PollsTableContext Polls table context
     */
    protected static function createTable(): ?TableContext
    {
        return new PollsTableContext();
    }

    /**
     * Creates the polls browser-facing context.
     *
     * @return ?PollsBrowserContext Polls browser context
     */
    protected static function createBrowser(): ?BrowserContext
    {
        return new PollsBrowserContext();
    }

    /**
     * @return ?PollsFsContext Project filesystem bindings
     */
    protected static function createFs(): ?FsContext
    {
        return new PollsFsContext();
    }
}
