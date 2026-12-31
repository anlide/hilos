<?php

declare(strict_types=1);

namespace Demo\Chat;

use Demo\Chat\Agents\Hilos\DemoHilosLegalAgent;
use Demo\Chat\Core\Agent\Daemon\Hilos\DemoHilosLegalAgentDaemon;
use Demo\Chat\Pages\Hilos\Legal\LegalPage;
use Demo\Chat\Pages\Hilos\Legal\LegalDocumentPage;
use Demo\Chat\Pages\Hilos\Legal\LegalDocumentSetPage;
use Demo\Chat\Pages\Hilos\Legal\LegalDocumentDeviationsPage;
use Demo\Chat\Pages\Hilos\Legal\LegalDocumentRevisionsPage;
use Demo\Chat\Pages\Hilos\Legal\LegalDocumentsPage;
use Demo\Chat\Pages\Hilos\Legal\LegalRevisionPage;
use Demo\Chat\Pages\Hilos\Legal\LegalRevisionTextPage;
use Demo\Chat\Pages\Hilos\Legal\LegalAcceptancesPage;
use Demo\Chat\Pages\Hilos\Legal\LegalSettingsPage;
use Demo\Chat\Tables\HilosLegal\HilosLegalAcceptancesTable;
use Hilos\Tables\Analytics\HilosAnalyticsActionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionListTable;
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
use Hilos\Tables\Legal\HilosTermsHistoryTable;
use Hilos\Tables\Legal\HilosPrivacyHistoryTable;
use Hilos\Tables\Legal\HilosLegalSettingsTable;

use Demo\Chat\Agents\BotAgent;
use Demo\Chat\Agents\ChatAgent;
use Demo\Chat\Agents\ChatContextAnalyzerAgent;
use Demo\Chat\Agents\Hilos\DataExportAgent;
use Demo\Chat\Agents\Hilos\DemoHilosAgent;
use Demo\Chat\Agents\Hilos\DemoHilosAnalyticsAgent;
use Demo\Chat\Agents\Hilos\DemoHilosChangeLogAgent;
use Demo\Chat\Agents\Hilos\DemoHilosChangeLogArchiverAgent;
use Demo\Chat\Agents\Hilos\DemoHilosDaemonAgent;
use Demo\Chat\Agents\Hilos\DemoHilosSuperfanAgent;
use Demo\Chat\Agents\Hilos\DemoHilosLogsAgent;
use Demo\Chat\Agents\Hilos\FilesLibraryAgent;
use Demo\Chat\Agents\Hilos\NotificationsLibraryAgent;
use Demo\Chat\Agents\Hilos\SessionsLibraryAgent;
use Demo\Chat\Agents\Hilos\UserAgent;
use Demo\Chat\Agents\Hilos\UsersLibraryAgent;
use Demo\Chat\Agents\LibraryAgent;
use Demo\Chat\Agents\OAuthAgent;
use Demo\Chat\Core\Agent\Daemon\BotAgentDaemon;
use Demo\Chat\Core\Agent\Daemon\ChatAgentDaemon;
use Demo\Chat\Core\Agent\Daemon\ChatContextAnalyzerAgentDaemon;
use Demo\Chat\Core\Agent\Daemon\Hilos\DemoHilosAgentDaemon;
use Demo\Chat\Core\Agent\Daemon\Hilos\DemoHilosAnalyticsAgentDaemon;
use Demo\Chat\Core\Agent\Daemon\Hilos\DemoHilosChangeLogAgentDaemon;
use Demo\Chat\Core\Agent\Daemon\Hilos\DemoHilosChangeLogArchiverAgentDaemon;
use Demo\Chat\Core\Agent\Daemon\Hilos\DemoHilosDaemonAgentDaemon;
use Demo\Chat\Core\Agent\Daemon\Hilos\DemoHilosSuperfanAgentDaemon;
use Demo\Chat\Core\Agent\Daemon\Hilos\DemoHilosLogsAgentDaemon;
use Demo\Chat\Core\Agent\Daemon\Hilos\FilesLibraryAgentDaemon;
use Demo\Chat\Core\Agent\Daemon\Hilos\NotificationsLibraryAgentDaemon;
use Demo\Chat\Core\Agent\Daemon\Hilos\SessionsLibraryAgentDaemon;
use Demo\Chat\Core\Agent\Daemon\Hilos\UserAgentDaemon;
use Demo\Chat\Core\Agent\Daemon\Hilos\UsersLibraryAgentDaemon;
use Demo\Chat\Core\Agent\Daemon\LibraryAgentDaemon;
use Demo\Chat\Core\Agent\Daemon\OAuthAgentDaemon;
use Demo\Chat\Backup\BackupCatalog;
use Demo\Chat\Browser\ChatBrowserContext;
use Demo\Chat\Browser\ChatBrowserRef;
use Demo\Chat\Browser\Data\BotStatusBrowserData;
use Demo\Chat\Browser\Data\SelfConnectionBrowserData;
use Demo\Chat\Browser\Data\UserMergeBrowserData;
use Demo\Chat\Browser\Data\UserPhotoBrowserData;
use Demo\Chat\Browser\Data\UserPresenceBrowserData;
use Demo\Chat\Browser\List\BotProfileBrowserList;
use Demo\Chat\Browser\List\MainBotsBrowserList;
use Demo\Chat\Browser\List\MainEventsBrowserList;
use Demo\Chat\Browser\List\MainUsersBrowserList;
use Demo\Chat\Browser\List\ProfileDevicesBrowserList;
use Demo\Chat\Browser\List\ProfileSessionsBrowserList;
use Demo\Chat\Browser\List\UserProfileBrowserList;
use Demo\Chat\Browser\Table\SuperfanAgentStatusDetailBrowserTable;
use Demo\Chat\Browser\Table\SuperfanAgentStatusesBrowserTable;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Database\Pages\PageCatalog;
use Demo\Chat\Database\Settings\SettingsCatalog;
use Demo\Chat\Environment\ChatEnvCatalog;
use Demo\Chat\Environment\ChatLlmProfileCatalog;
use Demo\Chat\Environment\ChatLlmProfileOverrideSource;
use Demo\Chat\Files\ChatAttachmentUploadTarget;
use Demo\Chat\Fs\ChatFsContext;
use Demo\Chat\Groups\Hilos\LanguagesGroup;
use Demo\Chat\Groups\Hilos\NotificationsGroup;
use Demo\Chat\Groups\Hilos\StringsGroup;
use Demo\Chat\Groups\SessionGroup;
use Demo\Chat\Auth\ChatAccountDataOwnerDirectory;
use Demo\Chat\Auth\ChatAuthMethodDirectory;
use Demo\Chat\Auth\ChatCodeChannelRegistry;
use Demo\Chat\Auth\ChatOAuthProviderDirectory;
use Demo\Chat\Legal\LegalCatalog;
use Demo\Chat\Moderation\ChatModerationKindDirectory;
use Demo\Chat\Notification\ChatDeliveryChannelRegistry;
use Demo\Chat\Pages\AdminBotsPage;
use Demo\Chat\Pages\BotPage;
use Demo\Chat\Pages\DTO\BotPageSubscribeParams;
use Demo\Chat\Pages\DTO\UserPageSubscribeParams;
use Demo\Chat\Pages\Hilos\AboutPage;
use Demo\Chat\Pages\Hilos\AppearancePage;
use Demo\Chat\Pages\Hilos\AnalyticsPage;
use Demo\Chat\Pages\Hilos\Analytics\BrowserSessionPage;
use Demo\Chat\Pages\Hilos\Analytics\PersonPage;
use Demo\Chat\Pages\Hilos\Analytics\BrowserSessionsPage;
use Demo\Chat\Pages\Hilos\Analytics\PeoplePage;
use Demo\Chat\Pages\Hilos\Backup\BackupPage;
use Demo\Chat\Pages\Hilos\Billing\BillingPage;
use Demo\Chat\Pages\Hilos\Billing\BillingPaymentsPage;
use Demo\Chat\Pages\Hilos\Billing\BillingProviderPage;
use Demo\Chat\Pages\Hilos\Billing\BillingRefundsPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogArchivePage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogDashboardPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogFeedPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogNoisyPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTablePage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTableColumnsPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTableTriggersPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTableHistoryPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTablesPage;
use Hilos\Tables\ChangeLog\HilosChangeLogFeedTable;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTableColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTableTriggersTable;
use Hilos\Tables\ChangeLog\HilosChangeLogBatchesTable;
use Hilos\Tables\ChangeLog\HilosChangeLogNoisyColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTablesTable;
use Demo\Chat\Pages\Hilos\Communications\CommunicationsChannelConfigurationPage;
use Demo\Chat\Pages\Hilos\Communications\CommunicationsChannelFramePage;
use Demo\Chat\Pages\Hilos\Communications\CommunicationsChannelPage;
use Demo\Chat\Pages\Hilos\Communications\CommunicationsDeliveriesPage;
use Demo\Chat\Pages\Hilos\Communications\CommunicationsPage;
use Demo\Chat\Pages\Hilos\Daemon\DaemonAgentsPage;
use Demo\Chat\Pages\Hilos\Daemon\DaemonCronPage;
use Demo\Chat\Pages\Hilos\Daemon\DaemonHttpServerPage;
use Demo\Chat\Pages\Hilos\Daemon\DaemonEnvPage;
use Demo\Chat\Pages\Hilos\Daemon\DaemonEnvOrphansPage;
use Demo\Chat\Pages\Hilos\Daemon\DaemonEnvMismatchPage;
use Demo\Chat\Pages\Hilos\Daemon\DaemonPage;
use Demo\Chat\Pages\Hilos\Daemon\DaemonPlacementPage;
use Demo\Chat\Pages\Hilos\Daemon\DaemonNodePage;
use Demo\Chat\Pages\Hilos\Daemon\DaemonWebsocketsPage;
use Demo\Chat\Pages\Hilos\Daemon\DaemonWorkersPage;
use Demo\Chat\Pages\Hilos\DashboardPage;
use Demo\Chat\Pages\Hilos\Superfan\SuperfanPage;
use Demo\Chat\Pages\Hilos\SuperfansPage;
use Demo\Chat\Pages\Hilos\I18n\Details\CountryDetailPage;
use Demo\Chat\Pages\Hilos\I18n\Details\CountryNamesPage;
use Demo\Chat\Pages\Hilos\I18n\Details\LanguageDetailPage;
use Demo\Chat\Pages\Hilos\I18n\Details\LanguageLocalesPage;
use Demo\Chat\Pages\Hilos\I18n\Details\LanguageNamesPage;
use Demo\Chat\Pages\Hilos\I18n\Lists\CountriesListPage;
use Demo\Chat\Pages\Hilos\I18n\Lists\LanguagesListPage;
use Demo\Chat\Pages\Hilos\I18nPage;
use Demo\Chat\Pages\Hilos\LicensePage;
use Demo\Chat\Pages\Hilos\LicenseDependenciesPage;
use Demo\Chat\Pages\Hilos\Logs\LogsKeysPage;
use Demo\Chat\Pages\Hilos\Logs\LogsOverviewPage;
use Demo\Chat\Pages\Hilos\Logs\LogsRotationsPage;
use Demo\Chat\Pages\Hilos\Logs\LogsSettingsPage;
use Demo\Chat\Pages\Hilos\Logs\LogsViewPage;
use Demo\Chat\Pages\Hilos\Logs\LogsWorkersPage;
use Demo\Chat\Pages\Hilos\Maintenance\MaintenanceCirclePage;
use Demo\Chat\Pages\Hilos\Maintenance\MaintenanceNodesPage;
use Demo\Chat\Pages\Hilos\Maintenance\MaintenanceWordsPage;
use Demo\Chat\Pages\Hilos\Maintenance\MaintenancePage;
use Demo\Chat\Pages\Hilos\Status\StatusPage;
use Demo\Chat\Pages\Hilos\Status\StatusComponentsPage;
use Demo\Chat\Pages\Hilos\Status\StatusSubscribersPage;
use Demo\Chat\Pages\Hilos\Status\StatusWorksPage;
use Demo\Chat\Pages\Hilos\Status\StatusHistoryPage;
use Hilos\Tables\Status\HilosStatusComponentsTable;
use Hilos\Tables\Status\HilosStatusSubscribersTable;
use Hilos\Tables\Status\HilosStatusWorksTable;
use Hilos\Tables\Status\HilosStatusHistoryTable;
use Demo\Chat\Pages\Hilos\McpSkills\McpSkillsDashboardPage;
use Demo\Chat\Pages\Hilos\McpSkills\McpSkillsMcpLogsPage;
use Demo\Chat\Pages\Hilos\McpSkills\McpSkillsMcpLogsViewPage;
use Demo\Chat\Pages\Hilos\McpSkills\McpSkillsMcpPage;
use Demo\Chat\Pages\Hilos\PrivacyPage;
use Demo\Chat\Pages\Hilos\PrivacyHistoryPage;
use Demo\Chat\Pages\Hilos\ProfilePage;
use Demo\Chat\Pages\Hilos\ProfileSignInPage;
use Demo\Chat\Pages\Hilos\ProfileNotificationsPage;
use Demo\Chat\Pages\Hilos\ProfileDevicesPage;
use Demo\Chat\Pages\Hilos\ProfileSessionsPage;
use Demo\Chat\Pages\Hilos\Roles\RolesPage;
use Demo\Chat\Pages\Hilos\Moderation\ModerationPage;
use Demo\Chat\Pages\Hilos\Moderation\ModerationKindPage;
use Demo\Chat\Pages\Hilos\Moderation\ModerationKindRulesPage;
use Demo\Chat\Pages\Hilos\Security\SecurityOAuthPage;
use Demo\Chat\Pages\Hilos\Security\SecurityOAuthProviderPage;
use Demo\Chat\Pages\Hilos\Security\SecurityImpersonationPage;
use Demo\Chat\Pages\Hilos\Integrations\IntegrationsPage;
use Demo\Chat\Pages\Hilos\Integrations\IntegrationsSecretsPage;
use Demo\Chat\Pages\Hilos\Contacts\ContactsPage;
use Demo\Chat\Pages\Hilos\Security\SecuritySignInMethodsPage;
use Demo\Chat\Pages\Hilos\Security\SecurityPage;
use Demo\Chat\Pages\Hilos\ProfileSecurityPage;
use Demo\Chat\Pages\Hilos\ProfileDataPage;
use Demo\Chat\Pages\Hilos\ProfileAgreementsPage;
use Demo\Chat\Pages\Hilos\ProfileAgreementsHistoryPage;
use Demo\Chat\Pages\Hilos\PublicContactsPage;
use Demo\Chat\Pages\Hilos\Security\SecurityStepUpPage;
use Demo\Chat\Pages\Hilos\Security\SecurityTwoFactorPage;
use Demo\Chat\Pages\Hilos\SettingsPage;
use Demo\Chat\Pages\Hilos\Sil\SilDashboardPage;
use Demo\Chat\Pages\Hilos\Sil\SilRequestsPage;
use Demo\Chat\Pages\Hilos\Sil\SilUserHistoryPage;
use Demo\Chat\Pages\Hilos\TermsPage;
use Demo\Chat\Pages\Hilos\TermsHistoryPage;
use Demo\Chat\Pages\Hilos\Users\UserPage as HilosUserPage;
use Demo\Chat\Pages\Hilos\Users\UserSessionsPage;
use Demo\Chat\Pages\Hilos\Users\UsersPage as HilosUsersPage;
use Demo\Chat\Pages\MainPage;
use Demo\Chat\Pages\UserPage as ChatUserPage;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Demo\Chat\Tables\Bot\BotsTable;
use Demo\Chat\Tables\ChatTableContext;
use Demo\Chat\Tables\HilosUser\HilosUsersTable;
use Demo\Chat\TruthSource\DbWriterTransitionCatalog;
use Hilos\Auth\Code\AuthCodeAgent;
use Hilos\Auth\Code\AuthCodeAgentDaemon;
use Hilos\Auth\Throttle\Agent\AuthThrottleAgent;
use Hilos\Auth\Throttle\Agent\AuthThrottleAgentDaemon;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Agent\BackupAgentDaemon;
use Hilos\Constants\HilosPageRouteParams;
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
use Hilos\Core\Analytics\AnalyticsJournalAgent;
use Hilos\Core\Analytics\AnalyticsJournalAgentDaemon;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Analytics\AnalyticsVisitsAgentDaemon;
use Hilos\Core\Analytics\AnalyticsWriterAgent;
use Hilos\Core\Analytics\AnalyticsWriterAgentDaemon;
use Hilos\Core\Browser\Config\BrowserParamKey;
use Hilos\Core\Browser\Config\BrowserRuntimeParam;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\CLI\Commands\TestOnlyCommand;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\DataExport\DataExportAgentDaemon;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseGuarantee;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\Library\SettingsLibraryAgentDaemon;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Environment\EnvAccessor;
use Hilos\Files\Image\ImageFit;
use Hilos\Files\Image\ImageFormat;
use Hilos\Files\Image\ImagesAgent;
use Hilos\Files\Image\ImagesAgentDaemon;
use Hilos\Files\Image\ImageVariant;
use Hilos\Files\Upload\UploadsAgent;
use Hilos\Files\Upload\UploadsAgentDaemon;
use Hilos\Fs\Context\FsContext;
use Hilos\I18n\Browser\CountryCardBrowserData;
use Hilos\I18n\Browser\LanguageCardBrowserData;
use Hilos\I18n\Library\I18nLibraryAgent;
use Hilos\I18n\Library\I18nLibraryAgentDaemon;
use Hilos\I18n\Update\I18nCatalogUpdateAgent;
use Hilos\I18n\Update\I18nCatalogUpdateAgentDaemon;
use Hilos\Hilos as HilosFacade;
use Hilos\HilosException;
use Hilos\Log\LogAggregatorAgent;
use Hilos\Log\LogAggregatorAgentDaemon;
use Hilos\Log\LogCarrierAgent;
use Hilos\Log\LogCarrierAgentDaemon;
use Hilos\Log\LogStoreAgent;
use Hilos\Log\LogStoreAgentDaemon;
use Hilos\Mail\Delivery\MailDeliveryChannelAgent;
use Hilos\Mail\Delivery\MailDeliveryChannelAgentDaemon;
use Hilos\Moderation\Library\ModerationRulesLibraryAgent;
use Hilos\Moderation\Library\ModerationRulesLibraryAgentDaemon;
use Hilos\Moderation\ModerationAgent;
use Hilos\Moderation\ModerationAgentDaemon;
use Hilos\Pages\Contacts\HilosAdminContactsBrowserList;
use Hilos\Pages\Contacts\HilosContactBlocksBrowserList;
use Hilos\Pages\Contacts\HilosPublicContactsBrowserList;
use Hilos\Pages\Profile\HilosProfileIdentitiesBrowserList;
use Hilos\Pages\Users\HilosUserActingSessionsBrowserList;
use Hilos\Pages\Users\HilosUserSessionsBrowserList;
use Hilos\Push\Delivery\PushDeliveryChannelAgent;
use Hilos\Push\Delivery\PushDeliveryChannelAgentDaemon;
use Hilos\Sms\Delivery\SmsDeliveryChannelAgent;
use Hilos\Sms\Delivery\SmsDeliveryChannelAgentDaemon;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Tables\Appearance\HilosAppearanceSettingsTable;
use Hilos\Tables\Backup\HilosBackupHistoryTable;
use Hilos\Tables\Communications\HilosCommunicationsChannelFieldsTable;
use Hilos\Tables\Communications\HilosCommunicationsChannelsTable;
use Hilos\Tables\Communications\HilosNotificationDeliveriesTable;
use Hilos\Tables\Integrations\HilosIntegrationsServiceKeysTable;
use Hilos\Tables\Logs\HilosLogKeysTable;
use Hilos\Tables\Logs\HilosLogNodesTable;
use Hilos\Tables\Logs\HilosLogRotationsTable;
use Hilos\Tables\Moderation\HilosModerationKindsTable;
use Hilos\Tables\Moderation\HilosModerationRulesTable;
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
use Hilos\Tables\Users\HilosMergeCandidatesTable;
use Hilos\Tables\Users\HilosUserDetailBrowserTable;
use Hilos\Tables\Users\HilosUserPhotoBrowserTable;
use Hilos\Core\Agent\Daemon\StatusAgentDaemon;
use Hilos\Status\StatusAgent;

/**
 * Hilos - Main app facade for data access.
 *
 * Usage:
 * - Hilos::$env[EnvConstants::HTTP_STATUS_HOST]->string()
 * - Hilos::$db->users
 * - Hilos::$setting[ChatSettingsConstants::CHAT_BOT_MODEL]->string()
 * - Hilos::$rt->connections
 * - Hilos::$rt->userStates
 * - Hilos::$table->users
 * - Hilos::$browser
 * - Hilos::$fs->files, Hilos::$fs->tmp
 *
 * @property-read ChatDbContext $db Database context (narrows parent's DbContext for IDE)
 * @property-read EnvAccessor $env Environment accessor (narrows parent's EnvAccessor for IDE)
 * @property-read SettingsAccessor $setting Settings accessor (narrows parent's SettingsAccessor for IDE)
 * @property-read ChatRtContext $rt Runtime context (narrows parent's RtContext for IDE)
 * @property-read ChatTableContext $table Table context (narrows parent's TableContext for IDE)
 * @property-read ChatBrowserContext $browser Browser context (narrows parent's BrowserContext for IDE)
 * @property-read ChatFsContext $fs Filesystem context (narrows parent's FsContext for IDE)
 */
final class Hilos extends HilosFacade
{
    /**
     * @var array<string, list<TruthSourceOperation>> The users collection, named here because
     *     only the project knows its name. The claim is laid by the runner of a test-only
     *     command ({@see TestOnlyCommand}), which is the only thing that writes this table
     *     with no agent behind it.
     */
    public const array OWNS_DB = [ChatDbContext::users => TruthSourceOperation::BY_KIND];

    protected const string ENV_CATALOG = ChatEnvCatalog::class;

    protected const string SETTINGS_CATALOG = SettingsCatalog::class;

    protected const string DB_WRITER_TRANSITION_CATALOG = DbWriterTransitionCatalog::class;

    protected const string PAGE_CATALOG = PageCatalog::class;

    protected const string LLM_PROFILE_CATALOG = ChatLlmProfileCatalog::class;

    protected const ?string LLM_PROFILE_OVERRIDE = ChatLlmProfileOverrideSource::class;

    protected const ?string BACKUP_CATALOG = BackupCatalog::class;

    protected const ?string LEGAL_CATALOG = LegalCatalog::class;

    protected const string NOTIFICATION_CHANNEL_REGISTRY = ChatDeliveryChannelRegistry::class;

    protected const string CODE_CHANNEL_REGISTRY = ChatCodeChannelRegistry::class;

    protected const string AUTH_METHOD_DIRECTORY = ChatAuthMethodDirectory::class;

    protected const string MODERATION_KIND_DIRECTORY = ChatModerationKindDirectory::class;

    protected const string ACCOUNT_DATA_OWNER_DIRECTORY = ChatAccountDataOwnerDirectory::class;

    protected const string OAUTH_PROVIDER_DIRECTORY = ChatOAuthProviderDirectory::class;

    protected const array FEATURES = [
        HilosFeature::SETTINGS,
        HilosFeature::I18N,
        HilosFeature::HILOS_USERS,
        HilosFeature::BACKUP,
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
        HilosFeature::ANALYTICS,
        HilosFeature::CHANGE_LOG,
        HilosFeature::CONTACTS,
    ];

    /** A file attached to a message - the chat's one kind of upload (HIL-144). */
    public const array UPLOAD_TARGETS = [
        ChatAttachmentUploadTarget::NAME => ChatAttachmentUploadTarget::class,
    ];

    /** The picture the feed shows in place of an attached image; a click opens the original. */
    public const array IMAGE_VARIANTS = [
        ChatAttachmentUploadTarget::THUMB_VARIANT => [
            ImageVariant::WIDTH => 384,
            ImageVariant::HEIGHT => 384,
            ImageVariant::FIT => ImageFit::CONTAIN,
            ImageVariant::FORMAT => ImageFormat::WEBP,
        ],
    ];

    protected const array DATABASE_GUARANTEES = [
        DatabaseGuarantee::ONE_LOGICAL_DATABASE,
        DatabaseGuarantee::READ_AFTER_WRITE,
    ];

    public const array PAGES = [
        MainPage::PAGE => MainPage::class,
        ProfilePage::PAGE => ProfilePage::class,
        ProfileSignInPage::PAGE => ProfileSignInPage::class,
        ProfileNotificationsPage::PAGE => ProfileNotificationsPage::class,
        ProfileSessionsPage::PAGE => ProfileSessionsPage::class,
        ProfileDevicesPage::PAGE => ProfileDevicesPage::class,
        ChatUserPage::PAGE => ChatUserPage::class,
        BotPage::PAGE => BotPage::class,
        AdminBotsPage::PAGE => AdminBotsPage::class,
        DashboardPage::PAGE => DashboardPage::class,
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
        SuperfansPage::PAGE => SuperfansPage::class,
        SuperfanPage::PAGE => SuperfanPage::class,
        AnalyticsPage::PAGE => AnalyticsPage::class,
        BrowserSessionsPage::PAGE => BrowserSessionsPage::class,
        PeoplePage::PAGE => PeoplePage::class,
        BrowserSessionPage::PAGE => BrowserSessionPage::class,
        PersonPage::PAGE => PersonPage::class,
        BackupPage::PAGE => BackupPage::class,
        MaintenancePage::PAGE => MaintenancePage::class,
        MaintenanceCirclePage::PAGE => MaintenanceCirclePage::class,
        MaintenanceNodesPage::PAGE => MaintenanceNodesPage::class,
        MaintenanceWordsPage::PAGE => MaintenanceWordsPage::class,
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
        HilosUsersPage::PAGE => HilosUsersPage::class,
        HilosUserPage::PAGE => HilosUserPage::class,
        UserSessionsPage::PAGE => UserSessionsPage::class,
        RolesPage::PAGE => RolesPage::class,
        ModerationPage::PAGE => ModerationPage::class,
        ModerationKindPage::PAGE => ModerationKindPage::class,
        ModerationKindRulesPage::PAGE => ModerationKindRulesPage::class,
        McpSkillsDashboardPage::PAGE => McpSkillsDashboardPage::class,
        McpSkillsMcpPage::PAGE => McpSkillsMcpPage::class,
        McpSkillsMcpLogsPage::PAGE => McpSkillsMcpLogsPage::class,
        McpSkillsMcpLogsViewPage::PAGE => McpSkillsMcpLogsViewPage::class,
        SilDashboardPage::PAGE => SilDashboardPage::class,
        SilRequestsPage::PAGE => SilRequestsPage::class,
        SilUserHistoryPage::PAGE => SilUserHistoryPage::class,
        CommunicationsPage::PAGE => CommunicationsPage::class,
        CommunicationsChannelPage::PAGE => CommunicationsChannelPage::class,
        CommunicationsChannelConfigurationPage::PAGE => CommunicationsChannelConfigurationPage::class,
        CommunicationsChannelFramePage::PAGE => CommunicationsChannelFramePage::class,
        CommunicationsDeliveriesPage::PAGE => CommunicationsDeliveriesPage::class,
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
        ProfileSecurityPage::PAGE => ProfileSecurityPage::class,
        ProfileAgreementsPage::PAGE => ProfileAgreementsPage::class,
        ProfileAgreementsHistoryPage::PAGE => ProfileAgreementsHistoryPage::class,
        ProfileDataPage::PAGE => ProfileDataPage::class,
        SecurityOAuthPage::PAGE => SecurityOAuthPage::class,
        SecurityOAuthProviderPage::PAGE => SecurityOAuthProviderPage::class,
        SecuritySignInMethodsPage::PAGE => SecuritySignInMethodsPage::class,
        SecurityImpersonationPage::PAGE => SecurityImpersonationPage::class,
        IntegrationsPage::PAGE => IntegrationsPage::class,
        IntegrationsSecretsPage::PAGE => IntegrationsSecretsPage::class,
        ContactsPage::PAGE => ContactsPage::class,
        BillingPage::PAGE => BillingPage::class,
        BillingProviderPage::PAGE => BillingProviderPage::class,
        BillingPaymentsPage::PAGE => BillingPaymentsPage::class,
        BillingRefundsPage::PAGE => BillingRefundsPage::class,
        ChangeLogDashboardPage::PAGE => ChangeLogDashboardPage::class,
        ChangeLogFeedPage::PAGE => ChangeLogFeedPage::class,
        ChangeLogNoisyPage::PAGE => ChangeLogNoisyPage::class,
        ChangeLogArchivePage::PAGE => ChangeLogArchivePage::class,
        ChangeLogTablesPage::PAGE => ChangeLogTablesPage::class,
        ChangeLogTablePage::PAGE => ChangeLogTablePage::class,
        ChangeLogTableColumnsPage::PAGE => ChangeLogTableColumnsPage::class,
        ChangeLogTableTriggersPage::PAGE => ChangeLogTableTriggersPage::class,
        ChangeLogTableHistoryPage::PAGE => ChangeLogTableHistoryPage::class,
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
        SessionGroup::GROUP => SessionGroup::class,
        NotificationsGroup::GROUP => NotificationsGroup::class,
        LanguagesGroup::GROUP => LanguagesGroup::class,
        StringsGroup::GROUP => StringsGroup::class,
    ];

    public const array AGENTS = [
        DataExportAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DataExportAgent::class,
            AgentRegistryKey::DAEMON => DataExportAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        ChatAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => ChatAgent::class,
            AgentRegistryKey::DAEMON => ChatAgentDaemon::class,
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
        I18nCatalogUpdateAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => I18nCatalogUpdateAgent::class,
            AgentRegistryKey::DAEMON => I18nCatalogUpdateAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        ModerationRulesLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => ModerationRulesLibraryAgent::class,
            AgentRegistryKey::DAEMON => ModerationRulesLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        ContactsLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => ContactsLibraryAgent::class,
            AgentRegistryKey::DAEMON => ContactsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        ModerationAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => ModerationAgent::class,
            AgentRegistryKey::DAEMON => ModerationAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        LibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => LibraryAgent::class,
            AgentRegistryKey::DAEMON => LibraryAgentDaemon::class,
        ],
        ChatContextAnalyzerAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => ChatContextAnalyzerAgent::class,
            AgentRegistryKey::DAEMON => ChatContextAnalyzerAgentDaemon::class,
        ],
        BotAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => BotAgent::class,
            AgentRegistryKey::DAEMON => BotAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
        DemoHilosAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosAgentDaemon::class,
        ],
        DemoHilosSuperfanAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosSuperfanAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosSuperfanAgentDaemon::class,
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
        DemoHilosLegalAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => DemoHilosLegalAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosLegalAgentDaemon::class,
        ],
        BackupAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => BackupAgent::class,
            AgentRegistryKey::DAEMON => BackupAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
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
        SmsDeliveryChannelAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => SmsDeliveryChannelAgent::class,
            AgentRegistryKey::DAEMON => SmsDeliveryChannelAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        PushDeliveryChannelAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => PushDeliveryChannelAgent::class,
            AgentRegistryKey::DAEMON => PushDeliveryChannelAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        LogStoreAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => LogStoreAgent::class,
            AgentRegistryKey::DAEMON => LogStoreAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::NODE,
        ],
        AnalyticsJournalAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => AnalyticsJournalAgent::class,
            AgentRegistryKey::DAEMON => AnalyticsJournalAgentDaemon::class,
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
        ChatTableContext::hilosUsers => HilosUsersTable::class,
        ChatTableContext::hilosMergeCandidates => HilosMergeCandidatesTable::class,
        ChatTableContext::bots => BotsTable::class,
        ChatTableContext::settings => HilosSettingsTable::class,
        ChatTableContext::hilosAppearanceSettings => HilosAppearanceSettingsTable::class,
        ChatTableContext::hilosBackups => HilosBackupHistoryTable::class,
        ChatTableContext::hilosVerifierCircle => HilosVerifierCircleTable::class,
        ChatTableContext::hilosMaintenanceNodes => HilosMaintenanceNodesTable::class,
        ChatTableContext::hilosMaintenanceWords => HilosMaintenanceWordsTable::class,
        ChatTableContext::hilosCommunicationsChannels => HilosCommunicationsChannelsTable::class,
        ChatTableContext::hilosCommunicationsChannelFields => HilosCommunicationsChannelFieldsTable::class,
        ChatTableContext::hilosNotificationDeliveries => HilosNotificationDeliveriesTable::class,
        ChatTableContext::hilosIntegrationsServiceKeys => HilosIntegrationsServiceKeysTable::class,
        ChatTableContext::hilosLogKeys => HilosLogKeysTable::class,
        ChatTableContext::hilosLogNodes => HilosLogNodesTable::class,
        ChatTableContext::hilosLogRotations => HilosLogRotationsTable::class,
        ChatTableContext::hilosLogWorkers => HilosLogWorkersTable::class,
        ChatTableContext::hilosDaemonCron => HilosDaemonCronTable::class,
        ChatTableContext::hilosDaemonWorkers => HilosDaemonWorkersTable::class,
        ChatTableContext::hilosDaemonEnvKeys => HilosDaemonEnvKeysTable::class,
        ChatTableContext::hilosDaemonEnvOrphans => HilosDaemonEnvOrphansTable::class,
        ChatTableContext::hilosDaemonAgents => HilosDaemonAgentsTable::class,
        ChatTableContext::hilosDaemonEnvMismatch => HilosDaemonEnvMismatchTable::class,
        ChatTableContext::hilosDaemonHttpRoutes => HilosDaemonHttpRoutesTable::class,
        ChatTableContext::hilosDaemonPlacement => HilosDaemonPlacementTable::class,
        ChatTableContext::hilosSecurityOauthProviders => HilosSecurityOAuthProvidersTable::class,
        ChatTableContext::hilosSecurityOauthProviderFields => HilosSecurityOAuthProviderFieldsTable::class,
        ChatTableContext::hilosSecurityOauthRedirect => HilosSecurityOAuthRedirectTable::class,
        ChatTableContext::hilosSecuritySignInMethods => HilosSecuritySignInMethodsTable::class,
        ChatTableContext::hilosSecurityTwoFactor => HilosSecurityTwoFactorTable::class,
        ChatTableContext::hilosSecurityImpersonation => HilosSecurityImpersonationTable::class,
        ChatTableContext::hilosLegalDocuments => HilosLegalDocumentsTable::class,
        ChatTableContext::hilosLegalDocumentSet => HilosLegalDocumentSetTable::class,
        ChatTableContext::hilosLegalDocumentDeviations => HilosLegalDocumentDeviationsTable::class,
        ChatTableContext::hilosLegalChecks => HilosLegalChecksTable::class,
        ChatTableContext::hilosLegalRevisions => HilosLegalRevisionsTable::class,
        ChatTableContext::hilosTermsHistory => HilosTermsHistoryTable::class,
        ChatTableContext::hilosPrivacyHistory => HilosPrivacyHistoryTable::class,
        ChatTableContext::hilosLegalAcceptances => HilosLegalAcceptancesTable::class,
        ChatTableContext::hilosLegalSettings => HilosLegalSettingsTable::class,
        ChatTableContext::hilosSecurityStepUp => HilosSecurityStepUpTable::class,
        ChatTableContext::hilosI18nLanguageNames => HilosI18nLanguageNamesTable::class,
        ChatTableContext::hilosI18nCountryNames => HilosI18nCountryNamesTable::class,
        ChatTableContext::hilosI18nLanguageLocales => HilosI18nLanguageLocalesTable::class,
        ChatTableContext::hilosI18nLanguages => HilosI18nLanguagesTable::class,
        ChatTableContext::hilosI18nCountries => HilosI18nCountriesTable::class,
        ChatTableContext::hilosChangeLogFeed => HilosChangeLogFeedTable::class,
        ChatTableContext::hilosChangeLogHistory => HilosChangeLogHistoryTable::class,
        ChatTableContext::hilosChangeLogTableColumns => HilosChangeLogTableColumnsTable::class,
        ChatTableContext::hilosChangeLogTableTriggers => HilosChangeLogTableTriggersTable::class,
        ChatTableContext::hilosChangeLogBatches => HilosChangeLogBatchesTable::class,
        ChatTableContext::hilosChangeLogNoisyColumns => HilosChangeLogNoisyColumnsTable::class,
        ChatTableContext::hilosChangeLogTables => HilosChangeLogTablesTable::class,
        ChatTableContext::hilosAnalyticsActions => HilosAnalyticsActionsTable::class,
        ChatTableContext::hilosAnalyticsBrowserSessions => HilosAnalyticsBrowserSessionsTable::class,
        ChatTableContext::hilosAnalyticsBrowserSessionList => HilosAnalyticsBrowserSessionListTable::class,
        ChatTableContext::hilosAnalyticsPeople => HilosAnalyticsPeopleTable::class,
        ChatTableContext::hilosModerationKinds => HilosModerationKindsTable::class,
        ChatTableContext::hilosModerationRules => HilosModerationRulesTable::class,
        HilosStatusComponentsTable::TABLE => HilosStatusComponentsTable::class,
        HilosStatusSubscribersTable::TABLE => HilosStatusSubscribersTable::class,
        HilosStatusWorksTable::TABLE => HilosStatusWorksTable::class,
        HilosStatusHistoryTable::TABLE => HilosStatusHistoryTable::class,
    ];

    public const array BROWSER_LISTS = [
        MainEventsBrowserList::LIST => MainEventsBrowserList::class,
        MainUsersBrowserList::LIST => MainUsersBrowserList::class,
        MainBotsBrowserList::LIST => MainBotsBrowserList::class,
        HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::class,
        ProfileSessionsBrowserList::LIST => ProfileSessionsBrowserList::class,
        ProfileDevicesBrowserList::LIST => ProfileDevicesBrowserList::class,
        BotProfileBrowserList::LIST => BotProfileBrowserList::class,
        UserProfileBrowserList::LIST => UserProfileBrowserList::class,
        HilosUserSessionsBrowserList::LIST => HilosUserSessionsBrowserList::class,
        HilosUserActingSessionsBrowserList::LIST => HilosUserActingSessionsBrowserList::class,
        HilosPublicContactsBrowserList::LIST => HilosPublicContactsBrowserList::class,
        HilosContactBlocksBrowserList::LIST => HilosContactBlocksBrowserList::class,
        HilosAdminContactsBrowserList::LIST => HilosAdminContactsBrowserList::class,
    ];

    public const array BROWSER_DATA = [
        SelfConnectionBrowserData::DATA => SelfConnectionBrowserData::class,
        BotStatusBrowserData::DATA => BotStatusBrowserData::class,
        UserPresenceBrowserData::DATA => UserPresenceBrowserData::class,
        UserMergeBrowserData::DATA => UserMergeBrowserData::class,
        UserPhotoBrowserData::DATA => UserPhotoBrowserData::class,
        LanguageCardBrowserData::DATA => LanguageCardBrowserData::class,
        CountryCardBrowserData::DATA => CountryCardBrowserData::class,
    ];

    public const array BROWSER_TABLES = [
        HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::class,
        HilosUserPhotoBrowserTable::TABLE => HilosUserPhotoBrowserTable::class,
        SuperfanAgentStatusesBrowserTable::TABLE => SuperfanAgentStatusesBrowserTable::class,
        SuperfanAgentStatusDetailBrowserTable::TABLE => SuperfanAgentStatusDetailBrowserTable::class,
    ];

    public const array PAGE_LISTS = [
        MainPage::PAGE => [
            MainEventsBrowserList::LIST => [],
            MainUsersBrowserList::LIST => [],
            MainBotsBrowserList::LIST => [],
        ],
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
                    BrowserRuntimeParam::ACCEPT_KEY => ChatBrowserRef::ACCEPT_KEY,
                ],
            ],
        ],
        ProfileDevicesPage::PAGE => [
            HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING,
            ProfileDevicesBrowserList::LIST => [
                BrowserParamKey::PARAMS => [
                    BrowserRuntimeParam::ACCEPT_KEY => ChatBrowserRef::ACCEPT_KEY,
                ],
            ],
        ],
        BotPage::PAGE => [
            BotProfileBrowserList::LIST => [
                BrowserParamKey::PARAMS => [
                    BotPageSubscribeParams::BOT_ID => ChatBrowserRef::BOT_ID,
                ],
            ],
        ],
        ChatUserPage::PAGE => [
            UserProfileBrowserList::LIST => [
                BrowserParamKey::PARAMS => [
                    UserPageSubscribeParams::USER_ID => ChatBrowserRef::USER_ID,
                ],
            ],
        ],
        ProfileNotificationsPage::PAGE => [
            HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING,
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
        HilosUserPage::PAGE => [
            HilosUserSessionsBrowserList::LIST => HilosUserSessionsBrowserList::BINDING,
            HilosUserActingSessionsBrowserList::LIST => HilosUserActingSessionsBrowserList::BINDING,
        ],
        UserSessionsPage::PAGE => [
            HilosUserSessionsBrowserList::LIST => HilosUserSessionsBrowserList::BINDING,
            HilosUserActingSessionsBrowserList::LIST => HilosUserActingSessionsBrowserList::BINDING,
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
        MainPage::PAGE => [
            SelfConnectionBrowserData::DATA => [
                BrowserParamKey::PARAMS => [
                    BrowserRuntimeParam::ACCEPT_KEY => ChatBrowserRef::ACCEPT_KEY,
                ],
            ],
        ],
        ProfilePage::PAGE => [
            SelfConnectionBrowserData::DATA => [
                BrowserParamKey::PARAMS => [
                    BrowserRuntimeParam::ACCEPT_KEY => ChatBrowserRef::ACCEPT_KEY,
                ],
            ],
        ],
        ProfileSessionsPage::PAGE => [
            SelfConnectionBrowserData::DATA => [
                BrowserParamKey::PARAMS => [
                    BrowserRuntimeParam::ACCEPT_KEY => ChatBrowserRef::ACCEPT_KEY,
                ],
            ],
        ],
        ChatUserPage::PAGE => [
            UserPresenceBrowserData::DATA => [
                BrowserParamKey::PARAMS => [
                    UserPageSubscribeParams::USER_ID => ChatBrowserRef::USER_ID,
                ],
            ],
            UserMergeBrowserData::DATA => [
                BrowserParamKey::PARAMS => [
                    UserPageSubscribeParams::USER_ID => ChatBrowserRef::USER_ID,
                ],
            ],
            UserPhotoBrowserData::DATA => [
                BrowserParamKey::PARAMS => [
                    UserPageSubscribeParams::USER_ID => ChatBrowserRef::USER_ID,
                ],
            ],
        ],
        BotPage::PAGE => [
            BotStatusBrowserData::DATA => [
                BrowserParamKey::PARAMS => [
                    BotPageSubscribeParams::BOT_ID => ChatBrowserRef::BOT_ID,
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
        TermsHistoryPage::PAGE => [
            ChatTableContext::hilosTermsHistory => [],
        ],
        PrivacyHistoryPage::PAGE => [
            ChatTableContext::hilosPrivacyHistory => [],
        ],
        BrowserSessionPage::PAGE => [
            ChatTableContext::hilosAnalyticsActions => [],
        ],
        PersonPage::PAGE => [
            ChatTableContext::hilosAnalyticsBrowserSessions => [],
        ],
        BrowserSessionsPage::PAGE => [
            ChatTableContext::hilosAnalyticsBrowserSessionList => [],
        ],
        PeoplePage::PAGE => [
            ChatTableContext::hilosAnalyticsPeople => [],
        ],
        AdminBotsPage::PAGE => [
            ChatTableContext::bots => [],
        ],
        SettingsPage::PAGE => [
            ChatTableContext::settings => [],
        ],
        AppearancePage::PAGE => [
            ChatTableContext::hilosAppearanceSettings => [],
        ],
        BackupPage::PAGE => [
            ChatTableContext::hilosBackups => [],
        ],
        MaintenanceCirclePage::PAGE => [
            ChatTableContext::hilosVerifierCircle => [],
        ],
        MaintenanceWordsPage::PAGE => [
            ChatTableContext::hilosMaintenanceWords => [],
        ],
        MaintenanceNodesPage::PAGE => [
            ChatTableContext::hilosMaintenanceNodes => [],
        ],
        CommunicationsPage::PAGE => [
            ChatTableContext::hilosCommunicationsChannels => [],
        ],
        CommunicationsChannelConfigurationPage::PAGE => [
            ChatTableContext::hilosCommunicationsChannelFields => [],
        ],
        CommunicationsDeliveriesPage::PAGE => [
            ChatTableContext::hilosNotificationDeliveries => [],
        ],
        IntegrationsSecretsPage::PAGE => [
            ChatTableContext::hilosIntegrationsServiceKeys => [],
        ],
        SecurityOAuthPage::PAGE => [
            ChatTableContext::hilosSecurityOauthRedirect => [],
            ChatTableContext::hilosSecurityOauthProviders => [],
        ],
        SecurityOAuthProviderPage::PAGE => [
            ChatTableContext::hilosSecurityOauthProviders => [],
            ChatTableContext::hilosSecurityOauthProviderFields => [],
        ],
        SecuritySignInMethodsPage::PAGE => [
            ChatTableContext::hilosSecuritySignInMethods => [],
        ],
        SecurityTwoFactorPage::PAGE => [
            ChatTableContext::hilosSecurityTwoFactor => [],
        ],
        SecurityStepUpPage::PAGE => [
            ChatTableContext::hilosSecurityStepUp => [],
        ],
        SecurityImpersonationPage::PAGE => [
            ChatTableContext::hilosSecurityImpersonation => [],
        ],
        LegalPage::PAGE => [
            ChatTableContext::hilosLegalChecks => [],
            ChatTableContext::hilosLegalSettings => [],
        ],
        LegalDocumentsPage::PAGE => [
            ChatTableContext::hilosLegalDocuments => [],
            ChatTableContext::hilosLegalSettings => [],
        ],
        LegalDocumentPage::PAGE => [
            ChatTableContext::hilosLegalSettings => [],
        ],
        LegalDocumentSetPage::PAGE => [
            ChatTableContext::hilosLegalDocumentSet => [],
        ],
        LegalDocumentDeviationsPage::PAGE => [
            ChatTableContext::hilosLegalDocumentDeviations => [],
        ],
        LegalDocumentRevisionsPage::PAGE => [
            ChatTableContext::hilosLegalRevisions => [],
        ],
        LegalRevisionPage::PAGE => [
            ChatTableContext::hilosLegalRevisions => [],
        ],
        LegalRevisionTextPage::PAGE => [],
        LegalAcceptancesPage::PAGE => [
            ChatTableContext::hilosLegalAcceptances => [],
        ],
        LegalSettingsPage::PAGE => [
            ChatTableContext::hilosLegalSettings => [],
        ],
        LogsOverviewPage::PAGE => [
            ChatTableContext::hilosLogNodes => [],
        ],
        LogsKeysPage::PAGE => [
            ChatTableContext::hilosLogKeys => [],
        ],
        LogsRotationsPage::PAGE => [
            ChatTableContext::hilosLogRotations => [],
        ],
        LogsWorkersPage::PAGE => [
            ChatTableContext::hilosLogWorkers => [],
        ],
        DaemonCronPage::PAGE => [
            ChatTableContext::hilosDaemonCron => [],
        ],
        DaemonWorkersPage::PAGE => [
            ChatTableContext::hilosDaemonWorkers => [],
        ],
        DaemonEnvPage::PAGE => [
            ChatTableContext::hilosDaemonEnvKeys => [],
        ],
        DaemonEnvOrphansPage::PAGE => [
            ChatTableContext::hilosDaemonEnvOrphans => [],
        ],
        DaemonPlacementPage::PAGE => [
            ChatTableContext::hilosDaemonPlacement => [],
        ],
        DaemonAgentsPage::PAGE => [
            ChatTableContext::hilosDaemonAgents => [],
        ],
        DaemonEnvMismatchPage::PAGE => [
            ChatTableContext::hilosDaemonEnvMismatch => [],
        ],
        DaemonHttpServerPage::PAGE => [
            ChatTableContext::hilosDaemonHttpRoutes => [],
        ],
        SuperfansPage::PAGE => [
            SuperfanAgentStatusesBrowserTable::TABLE => [],
        ],
        SuperfanPage::PAGE => [
            SuperfanAgentStatusDetailBrowserTable::TABLE => [
                BrowserParamKey::PARAMS => [
                    HilosPageRouteParams::HILOS_SUPERFAN_AGENT_ID => ChatBrowserRef::HILOS_SUPERFAN_AGENT_ID,
                ],
            ],
        ],
        HilosUsersPage::PAGE => [
            ChatTableContext::hilosUsers => [],
        ],
        HilosUserPage::PAGE => [
            HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::BINDING,
            HilosUserPhotoBrowserTable::TABLE => HilosUserPhotoBrowserTable::BINDING,
            ChatTableContext::hilosMergeCandidates => [],
        ],
        UserSessionsPage::PAGE => [
            HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::BINDING,
            HilosUserPhotoBrowserTable::TABLE => HilosUserPhotoBrowserTable::BINDING,
        ],
        LanguagesListPage::PAGE => [
            ChatTableContext::hilosI18nLanguages => [],
        ],
        CountriesListPage::PAGE => [
            ChatTableContext::hilosI18nCountries => [],
        ],
        LanguageNamesPage::PAGE => [
            ChatTableContext::hilosI18nLanguageNames => [],
        ],
        LanguageLocalesPage::PAGE => [
            ChatTableContext::hilosI18nLanguageLocales => [],
        ],
        CountryNamesPage::PAGE => [
            ChatTableContext::hilosI18nCountryNames => [],
        ],
        ChangeLogFeedPage::PAGE => [
            ChatTableContext::hilosChangeLogFeed => [],
        ],
        ChangeLogTablesPage::PAGE => [
            ChatTableContext::hilosChangeLogTables => [],
        ],
        ChangeLogNoisyPage::PAGE => [
            ChatTableContext::hilosChangeLogNoisyColumns => [],
        ],
        ChangeLogArchivePage::PAGE => [
            ChatTableContext::hilosChangeLogBatches => [],
        ],
        ChangeLogTableHistoryPage::PAGE => [
            ChatTableContext::hilosChangeLogHistory => [],
        ],
        ChangeLogTableColumnsPage::PAGE => [
            ChatTableContext::hilosChangeLogTableColumns => [],
        ],
        ChangeLogTableTriggersPage::PAGE => [
            ChatTableContext::hilosChangeLogTableTriggers => [],
        ],
        ModerationPage::PAGE => [
            ChatTableContext::hilosModerationKinds => [],
        ],
        ModerationKindPage::PAGE => [
            ChatTableContext::hilosModerationKinds => [],
        ],
        ModerationKindRulesPage::PAGE => [
            ChatTableContext::hilosModerationKinds => [],
            ChatTableContext::hilosModerationRules => [],
        ],
        StatusComponentsPage::PAGE => [HilosStatusComponentsTable::TABLE => []],
        StatusSubscribersPage::PAGE => [HilosStatusSubscribersTable::TABLE => []],
        StatusWorksPage::PAGE => [HilosStatusWorksTable::TABLE => []],
        StatusHistoryPage::PAGE => [HilosStatusHistoryTable::TABLE => []],
    ];

    /**
     * Creates a fixture user in the chat users collection and returns its id.
     *
     * Project side of the {@see HilosFacade::createFixtureUser()} seam (test-only user
     * seeding): the framework does not know the project's users collection, so this creates
     * the row through the existing name-only create path. Owning that collection while the
     * row is written is not this method's work any more - the class declares it in
     * {@see self::OWNS_DB} and the runner of the command lays the claim down.
     *
     * @param string $displayName Display name for the seeded user
     * @return ?int Created user id
     * @throws HilosException When the user write fails, including a blank display name
     */
    public static function createFixtureUser(string $displayName): ?int
    {
        return (int)Hilos::$db->users->actions->createWithName($displayName)->id;
    }

    /**
     * Creates the chat database context.
     *
     * @return ChatDbContext Chat database context
     */
    protected static function createDb(): HilosDbContext
    {
        return new ChatDbContext();
    }

    /**
     * Creates the chat runtime context.
     *
     * @return ?ChatRtContext Chat runtime context
     */
    protected static function createRuntime(): ?RtContext
    {
        return new ChatRtContext();
    }

    /**
     * Creates the chat table context.
     *
     * @return ?ChatTableContext Chat table context
     */
    protected static function createTable(): ?TableContext
    {
        return new ChatTableContext();
    }

    /**
     * Creates the chat browser-facing context.
     *
     * @return ?ChatBrowserContext Chat browser context
     */
    protected static function createBrowser(): ?BrowserContext
    {
        return new ChatBrowserContext();
    }

    /**
     * Creates the chat filesystem context.
     *
     * @return ?ChatFsContext Chat filesystem context
     */
    protected static function createFs(): ?FsContext
    {
        return new ChatFsContext();
    }

}
