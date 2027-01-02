<?php

declare(strict_types=1);

namespace Demo\BinanceBtcTracker\Tests\Unit;

use Composer\InstalledVersions;
use Hilos\Tests\Fixtures\DatabaseFixtureScope;
use Hilos\Users\DTO\UserIdentityAddDoneSignalData;
use Hilos\Users\DTO\UserIdentityAddSignalData;
use Demo\BinanceBtcTracker\Pages\Hilos\LicenseDependenciesPage;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageReach;
use Demo\BinanceBtcTracker\Core\Daemon\BinanceBtcTrackerWorkerManager;
use Demo\BinanceBtcTracker\Pages\Hilos\TermsHistoryPage;
use Demo\BinanceBtcTracker\Pages\Hilos\PrivacyHistoryPage;
use Hilos\Tables\Legal\HilosTermsHistoryTable;
use Hilos\Tables\Legal\HilosPrivacyHistoryTable;
use Hilos\Core\Page\PageSignalRouter;
use ReflectionClass;
use ReflectionMethod;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Runtime\State\Item\HilosProfileNameChange;
use Demo\BinanceBtcTracker\Pages\Hilos\Analytics\BrowserSessionPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Analytics\PersonPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Analytics\BrowserSessionsPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Analytics\PeoplePage;

use Demo\BinanceBtcTracker\Agents\Hilos\DemoHilosAnalyticsAgent;
use Demo\BinanceBtcTracker\Agents\Hilos\DemoHilosChangeLogAgent;
use Demo\BinanceBtcTracker\Agents\Hilos\DemoHilosChangeLogArchiverAgent;
use Demo\BinanceBtcTracker\Core\Agent\Daemon\Hilos\DemoHilosAnalyticsAgentDaemon;
use Demo\BinanceBtcTracker\Core\Agent\Daemon\Hilos\DemoHilosChangeLogAgentDaemon;
use Demo\BinanceBtcTracker\Core\Agent\Daemon\Hilos\DemoHilosChangeLogArchiverAgentDaemon;
use Demo\BinanceBtcTracker\Pages\Hilos\AnalyticsPage;
use Hilos\Core\Analytics\AnalyticsCommandConstants;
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

use Demo\BinanceBtcTracker\Agents\BinanceBtcTrackerAgent;
use Demo\BinanceBtcTracker\Agents\Hilos\DataExportAgent;
use Demo\BinanceBtcTracker\Agents\Hilos\DemoHilosAgent;
use Demo\BinanceBtcTracker\Agents\Hilos\DemoHilosDaemonAgent;
use Demo\BinanceBtcTracker\Agents\Hilos\DemoHilosLogsAgent;
use Demo\BinanceBtcTracker\Agents\Hilos\NotificationsLibraryAgent;
use Demo\BinanceBtcTracker\Agents\Hilos\SessionsLibraryAgent;
use Demo\BinanceBtcTracker\Agents\Hilos\UserAgent;
use Demo\BinanceBtcTracker\Agents\Hilos\UsersLibraryAgent;
use Demo\BinanceBtcTracker\Constants\AgentType;
use Demo\BinanceBtcTracker\Constants\PageConstants;
use Demo\BinanceBtcTracker\Core\Agent\Daemon\BinanceBtcTrackerAgentDaemon;
use Demo\BinanceBtcTracker\Core\Agent\Daemon\Hilos\DemoHilosAgentDaemon;
use Demo\BinanceBtcTracker\Core\Agent\Daemon\Hilos\DemoHilosDaemonAgentDaemon;
use Demo\BinanceBtcTracker\Core\Agent\Daemon\Hilos\DemoHilosLogsAgentDaemon;
use Demo\BinanceBtcTracker\Core\Agent\Daemon\Hilos\NotificationsLibraryAgentDaemon;
use Demo\BinanceBtcTracker\Core\Agent\Daemon\Hilos\SessionsLibraryAgentDaemon;
use Demo\BinanceBtcTracker\Core\Agent\Daemon\Hilos\UserAgentDaemon;
use Demo\BinanceBtcTracker\Core\Agent\Daemon\Hilos\UsersLibraryAgentDaemon;
use Demo\BinanceBtcTracker\Database\BinanceBtcTrackerDbContext;
use Demo\BinanceBtcTracker\Database\Pages\PageCatalog;
use Demo\BinanceBtcTracker\Database\Settings\BinanceBtcTrackerSettingsCatalog;
use Demo\BinanceBtcTracker\Groups\Hilos\LanguagesGroup;
use Demo\BinanceBtcTracker\Groups\Hilos\NotificationsGroup;
use Demo\BinanceBtcTracker\Groups\Hilos\StringsGroup;
use Demo\BinanceBtcTracker\Hilos;
use Hilos\Tests\Unit\ProjectAgentRoutes;
use Demo\BinanceBtcTracker\Pages\Hilos\Status\StatusPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Status\StatusComponentsPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Status\StatusSubscribersPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Status\StatusWorksPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Status\StatusHistoryPage;
use Hilos\Pages\Status\AbstractHilosStatusPage;
use Hilos\Pages\Status\AbstractHilosStatusComponentsPage;
use Hilos\Pages\Status\AbstractHilosStatusSubscribersPage;
use Hilos\Pages\Status\AbstractHilosStatusWorksPage;
use Hilos\Pages\Status\AbstractHilosStatusHistoryPage;
use Hilos\Pages\Status\DTO\HilosStatusIncidentActionDTO;
use Hilos\Pages\Status\DTO\HilosStatusAddUpdateActionDTO;
use Hilos\Pages\Status\DTO\HilosStatusRemoveSubscriberActionDTO;
use Hilos\Pages\Status\DTO\HilosStatusCancelWorkActionDTO;
use Hilos\Pages\Status\DTO\HilosStatusChangeWorkActionDTO;
use Hilos\Pages\Status\DTO\HilosStatusScheduleWorkActionDTO;
use Hilos\Tables\Status\HilosStatusComponentsTable;
use Hilos\Tables\Status\HilosStatusSubscribersTable;
use Hilos\Tables\Status\HilosStatusWorksTable;
use Hilos\Tables\Status\HilosStatusHistoryTable;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Demo\BinanceBtcTracker\Notification\BinanceBtcTrackerDeliveryChannelRegistry;
use Demo\BinanceBtcTracker\Pages\Hilos\AboutPage;
use Demo\BinanceBtcTracker\Pages\Hilos\AppearancePage;
use Demo\BinanceBtcTracker\Pages\Hilos\Backup\BackupPage;
use Demo\BinanceBtcTracker\Pages\Hilos\ChangeLog\ChangeLogArchivePage;
use Demo\BinanceBtcTracker\Pages\Hilos\ChangeLog\ChangeLogDashboardPage;
use Demo\BinanceBtcTracker\Pages\Hilos\ChangeLog\ChangeLogFeedPage;
use Demo\BinanceBtcTracker\Pages\Hilos\ChangeLog\ChangeLogNoisyPage;
use Demo\BinanceBtcTracker\Pages\Hilos\ChangeLog\ChangeLogTablesPage;
use Demo\BinanceBtcTracker\Pages\Hilos\ChangeLog\ChangeLogTablePage;
use Demo\BinanceBtcTracker\Pages\Hilos\ChangeLog\ChangeLogTableColumnsPage;
use Demo\BinanceBtcTracker\Pages\Hilos\ChangeLog\ChangeLogTableTriggersPage;
use Demo\BinanceBtcTracker\Pages\Hilos\ChangeLog\ChangeLogTableHistoryPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Communications\CommunicationsChannelConfigurationPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Communications\CommunicationsChannelFramePage;
use Demo\BinanceBtcTracker\Pages\Hilos\Communications\CommunicationsChannelPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Communications\CommunicationsDeliveriesPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Contacts\ContactsPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Integrations\IntegrationsPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Integrations\IntegrationsSecretsPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Communications\CommunicationsPage;
use Demo\BinanceBtcTracker\Pages\Hilos\DashboardPage;
use Demo\BinanceBtcTracker\Pages\Hilos\LicensePage;
use Demo\BinanceBtcTracker\Pages\Hilos\Daemon\DaemonPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Daemon\DaemonPlacementPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Daemon\DaemonNodePage;
use Demo\BinanceBtcTracker\Pages\Hilos\Daemon\DaemonWorkersPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Daemon\DaemonAgentsPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Daemon\DaemonCronPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Daemon\DaemonWebsocketsPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Daemon\DaemonHttpServerPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Daemon\DaemonEnvPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Daemon\DaemonEnvOrphansPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Daemon\DaemonEnvMismatchPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Logs\LogsKeysPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Logs\LogsOverviewPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Logs\LogsRotationsPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Logs\LogsSettingsPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Logs\LogsViewPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Logs\LogsWorkersPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Maintenance\MaintenanceCirclePage;
use Demo\BinanceBtcTracker\Pages\Hilos\Maintenance\MaintenanceNodesPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Maintenance\MaintenanceWordsPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Maintenance\MaintenancePage;
use Hilos\Pages\Maintenance\DTO\MaintenancePassActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceRestoreCloseActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceRestoreOpenActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceRestorePassActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceDisableActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceEnableActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceCircleRemoveActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceCircleAddActionDTO;
use Demo\BinanceBtcTracker\Browser\BinanceBtcTrackerBrowserContext;
use Demo\BinanceBtcTracker\Pages\Hilos\PrivacyPage;
use Demo\BinanceBtcTracker\Pages\Hilos\ProfileDataPage;
use Demo\BinanceBtcTracker\Pages\Hilos\ProfileNotificationsPage;
use Demo\BinanceBtcTracker\Pages\Hilos\ProfilePage;
use Demo\BinanceBtcTracker\Pages\Hilos\PublicContactsPage;
use Demo\BinanceBtcTracker\Pages\Hilos\SettingsPage;
use Demo\BinanceBtcTracker\Pages\Hilos\TermsPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Users\UserPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Users\UserSessionsPage;
use Demo\BinanceBtcTracker\Pages\Hilos\Users\UsersPage;
use Demo\BinanceBtcTracker\Pages\MainPage;
use Demo\BinanceBtcTracker\Runtime\View\Context\BinanceBtcTrackerRtContext;
use Demo\BinanceBtcTracker\Tables\BinanceBtcTrackerTableContext;
use Demo\BinanceBtcTracker\Tables\HilosUser\HilosUsersTable;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Agent\BackupAgentDaemon;
use Hilos\Cluster\Probe\ClusterProbe;
use Hilos\Cluster\Probe\DTO\ProbePingSignalData;
use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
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
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Daemon\DaemonCollectorAgentDaemon;
use Hilos\Core\Agent\Daemon\DaemonNodeAgentDaemon;
use Hilos\Core\Agent\Hilos\DaemonCollectorAgent;
use Hilos\Core\Agent\Hilos\DaemonNodeAgent;
use Hilos\Core\CLI\CliManager;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Group\Config\GroupAddressSource;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Database;
use Hilos\Database\Schema\FrameworkExtensionGuard;
use Hilos\Database\Pages\HilosPageCatalog;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\DataExport\DataExportAgentDaemon;
use Hilos\DataExport\DataExportHttp;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\Library\SettingsLibraryAgentDaemon;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\HilosException;
use Hilos\Log\LogSettingsCatalog;
use Hilos\Theme\ThemeSettingsCatalog;
use Hilos\Notification\Delivery\DeliveryLogSettingsCatalog;
use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Notification\Delivery\DeliveryChannelSettings;
use Hilos\Sms\Delivery\SmsDeliveryChannelAgent;
use Hilos\Sms\Delivery\SmsDeliveryChannelAgentDaemon;
use Hilos\Tables\Analytics\HilosAnalyticsActionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionListTable;
use Hilos\Tables\Analytics\HilosAnalyticsPeopleTable;
use Hilos\Tables\Backup\HilosBackupHistoryTable;
use Hilos\Tables\ChangeLog\HilosChangeLogFeedTable;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTableColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTableTriggersTable;
use Hilos\Tables\ChangeLog\HilosChangeLogBatchesTable;
use Hilos\Tables\ChangeLog\HilosChangeLogNoisyColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTablesTable;
use Hilos\Tables\Appearance\HilosAppearanceSettingsTable;
use Hilos\Pages\Appearance\DTO\HilosAppearanceDefaultThemeSetActionDTO;
use Hilos\Tables\Communications\HilosCommunicationsChannelFieldsTable;
use Hilos\Tables\Communications\HilosCommunicationsChannelsTable;
use Hilos\Tables\Communications\HilosNotificationDeliveriesTable;
use Hilos\Tables\Logs\HilosLogKeysTable;
use Hilos\Tables\Logs\HilosLogNodesTable;
use Hilos\Tables\Logs\HilosLogRotationsTable;
use Hilos\Tables\Logs\HilosLogWorkersTable;
use Hilos\Tables\Daemon\HilosDaemonCronTable;
use Hilos\Tables\Daemon\HilosDaemonWorkersTable;
use Hilos\Tables\Daemon\HilosDaemonEnvKeysTable;
use Hilos\Tables\Daemon\HilosDaemonEnvOrphansTable;
use Hilos\Tables\Daemon\HilosDaemonAgentsTable;
use Hilos\Tables\Daemon\HilosDaemonEnvMismatchTable;
use Hilos\Tables\Daemon\HilosDaemonHttpRoutesTable;
use Hilos\Tables\Daemon\HilosDaemonPlacementTable;
use Hilos\Tables\ProtectedMode\HilosVerifierCircleTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceNodesTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceWordsTable;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Tables\Users\HilosUserDetailBrowserTable;
use Demo\BinanceBtcTracker\Pages\Hilos\I18nPage;
use Demo\BinanceBtcTracker\Pages\Hilos\I18n\Lists\LanguagesListPage;
use Demo\BinanceBtcTracker\Pages\Hilos\I18n\Details\CountryDetailPage;
use Demo\BinanceBtcTracker\Pages\Hilos\I18n\Details\CountryNamesPage;
use Demo\BinanceBtcTracker\Pages\Hilos\I18n\Details\LanguageDetailPage;
use Demo\BinanceBtcTracker\Pages\Hilos\I18n\Details\LanguageLocalesPage;
use Demo\BinanceBtcTracker\Pages\Hilos\I18n\Details\LanguageNamesPage;
use Demo\BinanceBtcTracker\Pages\Hilos\I18n\Lists\CountriesListPage;
use Hilos\I18n\Library\I18nLibraryAgent;
use Hilos\I18n\Browser\CountryCardBrowserData;
use Hilos\I18n\Browser\LanguageCardBrowserData;
use Hilos\Tables\I18n\HilosI18nCountriesTable;
use Hilos\Tables\I18n\HilosI18nLanguageLocalesTable;
use Hilos\Tables\I18n\HilosI18nLanguagesTable;
use Hilos\I18n\Library\I18nLibraryAgentDaemon;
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
use Hilos\Pages\Users\HilosUserActingSessionsBrowserList;
use Hilos\Pages\Users\HilosUserSessionsBrowserList;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogRetentionSetActionDTO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Hilos\Core\Agent\Daemon\StatusAgentDaemon;
use Hilos\Core\Agent\TopologyAgentFactory;
use Hilos\Core\Feature\FeatureRegistry;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\Settings\Validation\NonNegativeIntegerRule;
use Hilos\DaemonSection\DTO\DaemonClusterPicturePortionSignalData;
use Hilos\Status\DTO\StatusCancelPublicationSignalData;
use Hilos\Status\DTO\StatusPublishNowSignalData;
use Hilos\Status\DTO\StatusAddUpdateSignalData;
use Hilos\DaemonSection\DTO\DaemonPictureWatchSignalData;
use Hilos\DaemonSection\DTO\IntegrationsEnvPortionSignalData;
use Hilos\Status\DTO\StatusConfirmSubscriptionActionDTO;
use Hilos\Status\DTO\StatusSubscribeActionDTO;
use Hilos\Status\DTO\StatusUnsubscribeActionDTO;
use Hilos\Status\DTO\StatusUnsubscribePreviewActionDTO;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Status\StatusAgent;
use Hilos\Status\StatusSettingsCatalog;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\DTO\ContactsTestBlockClearCommandData;
use Hilos\Contacts\DTO\ContactsTestBlockCreateCommandData;
use Hilos\Contacts\DTO\ContactsTestContactClearCommandData;
use Hilos\Contacts\DTO\ContactsTestContactCreateCommandData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockDeleteActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockMoveActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockUpdateActionDTO;
use Hilos\Core\Feature\Definition\ContactsFeature;
use Hilos\Database\Entity\Item\Contact;
use Hilos\Database\Entity\Item\ContactBlock;

/**
 * Guards the project-level binance-btc-tracker topology registry.
 *
 * The smallest complete shape: an app agent with its home page, the Hilos index agent with the
 * dashboard, the four footer pages and the admin sections activated so far - Backup, its page,
 * the archive table and the backup agent (HIL-1220), Maintenance, its page and the verifier
 * circle table (HIL-1221), Settings, its page, table and library, Logs, the six section pages,
 * the section agent and the three per-node and cluster agents behind it (HIL-1222),
 * Communications, its four pages and three tables (HIL-1224, HIL-1667), and Users, the people list and a
 * person's card with their two tables (HIL-1219) - sign-in activated on the framework
 * libraries, and notifications with delivery by email and SMS: the notifications library, its
 * group, the SMS channel agent and the one profile page, the person's channel switches
 * (HIL-1224). The agent registry closes on the framework's fleet and runtime-set probes,
 * which only its cluster stand runs (HIL-1215). The page registry
 * below is a snapshot, so every leaf that moves another admin section here turns it red on
 * purpose and rewrites it with its own.
 */
final class BinanceBtcTrackerTopologyRegistryTest extends TestCase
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

    /** Every served profile section binds the common personal identity source once. */
    public function testEveryProfileSectionBindsTheIdentityList(): void
    {
        self::assertSame(
            HilosProfileIdentitiesBrowserList::class,
            Hilos::BROWSER_LISTS[HilosProfileIdentitiesBrowserList::LIST],
        );
        foreach ([
            ProfilePage::class,
            ProfileNotificationsPage::class,
            ProfileDataPage::class,
        ] as $page) {
            self::assertSame([HilosProfileIdentitiesBrowserList::class], $page::REQUIRED_LISTS);
            self::assertSame(
                HilosProfileIdentitiesBrowserList::BINDING,
                Hilos::PAGE_LISTS[$page::PAGE][HilosProfileIdentitiesBrowserList::LIST],
            );
        }
    }

    /** Every profile page goes to the agent of the person behind the tab. */
    public function testProfilePagesNameThePersonBehindTheConnection(): void
    {
        $routes = Hilos::getPageAgentIndexRoutes();
        foreach ([
            ProfileNotificationsPage::PAGE,
            ProfilePage::PAGE,
            ProfileDataPage::PAGE,
        ] as $page) {
            self::assertSame(HilosAgentType::HILOS_USER, Hilos::getPageRoutes()[$page]);
            self::assertSame('session_user', $routes[$page]->source->value);
            self::assertNull($routes[$page]->param);
            self::assertSame(HilosAgentType::HILOS_USERS_LIBRARY, $routes[$page]->fallbackAgentType);
        }
    }

    public function testProfileAndProfileDataPagesAreServedByThePersonsAgentWithTheirSources(): void
    {
        self::assertSame(ProfilePage::class, Hilos::PAGES[ProfilePage::PAGE]);
        self::assertSame(ProfileDataPage::class, Hilos::PAGES[ProfileDataPage::PAGE]);
        self::assertSame(HilosAgentType::HILOS_USER, ProfilePage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(HilosAgentType::HILOS_USER, ProfileDataPage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(HilosAgentType::HILOS_USER, Hilos::getPageRoutes()[ProfilePage::PAGE]);
        self::assertSame(HilosAgentType::HILOS_USER, Hilos::getPageRoutes()[ProfileDataPage::PAGE]);
        self::assertSame(PageAccessLevel::AUTHENTICATED, ProfilePage::ACCESS_LEVEL);
        self::assertSame(PageAccessLevel::AUTHENTICATED, ProfileDataPage::ACCESS_LEVEL);
        self::assertSame([HilosProfileIdentitiesBrowserList::class], ProfilePage::REQUIRED_LISTS);
        self::assertSame([HilosProfileIdentitiesBrowserList::class], ProfileDataPage::REQUIRED_LISTS);
        self::assertSame(
            [HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING],
            Hilos::PAGE_LISTS[ProfilePage::PAGE],
        );
        self::assertSame(
            [HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING],
            Hilos::PAGE_LISTS[ProfileDataPage::PAGE],
        );
        self::assertContains(HilosDbContext::accountDeletions, ProfilePage::READS_DB);
        self::assertContains(HilosDbContext::dataExports, ProfileDataPage::READS_DB);

        $browser = new BinanceBtcTrackerBrowserContext();
        $browser->bindHilosFacade(Hilos::class);

        $profileDbSources = $browser->dbSourceKeysOfPage(ProfilePage::PAGE);
        self::assertContains(BinanceBtcTrackerDbContext::identities, $profileDbSources);
        self::assertContains(BinanceBtcTrackerDbContext::passkeyCredentials, $profileDbSources);
        self::assertSame([BinanceBtcTrackerRtContext::connections], $browser->rtSourceKeysOfPage(ProfilePage::PAGE));

        $dataDbSources = $browser->dbSourceKeysOfPage(ProfileDataPage::PAGE);
        self::assertContains(BinanceBtcTrackerDbContext::identities, $dataDbSources);
        self::assertContains(BinanceBtcTrackerDbContext::passkeyCredentials, $dataDbSources);
        self::assertSame([BinanceBtcTrackerRtContext::connections], $browser->rtSourceKeysOfPage(ProfileDataPage::PAGE));
    }

    public function testPublicLegalHistoryUsesIndexPagesAndSeparatePublicTables(): void
    {
        self::assertSame(TermsHistoryPage::class, Hilos::PAGES[TermsHistoryPage::PAGE]);
        self::assertSame(PrivacyHistoryPage::class, Hilos::PAGES[PrivacyHistoryPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[TermsHistoryPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[PrivacyHistoryPage::PAGE]);
        self::assertSame(HilosTermsHistoryTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosTermsHistory]);
        self::assertSame(HilosPrivacyHistoryTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosPrivacyHistory]);
        self::assertSame([BinanceBtcTrackerTableContext::hilosTermsHistory => []], Hilos::PAGE_TABLES[TermsHistoryPage::PAGE]);
        self::assertSame([BinanceBtcTrackerTableContext::hilosPrivacyHistory => []], Hilos::PAGE_TABLES[PrivacyHistoryPage::PAGE]);
        self::assertSame([], TermsHistoryPage::ACTIONS);
        self::assertSame([], PrivacyHistoryPage::ACTIONS);
        self::assertSame('hilos_terms', Hilos::getPageActionRoutes()[HilosSignalConstants::HILOS_TERMS_REVISION_TEXT]);
        self::assertSame('hilos_privacy', Hilos::getPageActionRoutes()[HilosSignalConstants::HILOS_PRIVACY_REVISION_TEXT]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getActionAgentRoutes()[HilosSignalConstants::HILOS_TERMS_REVISION_TEXT]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getActionAgentRoutes()[HilosSignalConstants::HILOS_PRIVACY_REVISION_TEXT]);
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

    public function testLetterFrameUsesTheExistingIndexOwnerWithoutTablesOrMutations(): void
    {
        self::assertSame(CommunicationsChannelFramePage::class, Hilos::PAGES[CommunicationsChannelFramePage::PAGE]);
        self::assertSame(CommunicationsChannelConfigurationPage::SUBSCRIPTION_AGENT_TYPE,
            Hilos::getPageRoutes()[CommunicationsChannelFramePage::PAGE]);
        self::assertSame([
            BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_COMMUNICATIONS_CHANNEL_FRAME,
        ], CommunicationsChannelFramePage::BROWSER);
        self::assertSame([], CommunicationsChannelFramePage::ACTIONS);
        self::assertSame([], CommunicationsChannelFramePage::SIGNALS);
        self::assertArrayNotHasKey(CommunicationsChannelFramePage::PAGE, Hilos::PAGE_TABLES);
    }

    /** The shared Status owner is a permanent singleton placed on a regular worker. */
    public function testStatusOwnerUsesTheFrameworkPairAndFactories(): void
    {
        self::assertContains(HilosFeature::STATUS, Hilos::featuresOf(Hilos::class));
        $entry = Hilos::AGENTS[HilosAgentType::HILOS_STATUS];
        self::assertSame([
            AgentRegistryKey::WORKER => StatusAgent::class,
            AgentRegistryKey::DAEMON => StatusAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::CLUSTER,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ], $entry);
        self::assertFalse(AgentRegistry::requiresIndex($entry));
        self::assertNull(AgentRegistry::idleTimeout($entry));
        self::assertSame(StatusAgent::class, TopologyAgentFactory::createWorker(Hilos::class, HilosAgentType::HILOS_STATUS, null)::class);
        $daemon = TopologyAgentFactory::createDaemon(Hilos::class, HilosAgentType::HILOS_STATUS, null);
        self::assertSame(StatusAgentDaemon::class, $daemon::class);
        self::assertFalse($daemon->requiresMonopolisticProcess());
    }

    public function testWorkerFactoryReadsEachParkingAgentsVerdictDeclaration(): void
    {
        $manager = new ReflectionClass(BinanceBtcTrackerWorkerManager::class)->newInstanceWithoutConstructor();
        $factory = new ReflectionMethod(BinanceBtcTrackerWorkerManager::class, 'createPageSignalRouter');
        $name = new ReflectionProperty(PageSignalRouter::class, 'throttleVerdictSignal');
        $status = $factory->invoke($manager, new StatusAgent());
        $users = $factory->invoke($manager, TopologyAgentFactory::createWorker(Hilos::class, HilosAgentType::HILOS_USERS_LIBRARY, null));
        self::assertInstanceOf(PageSignalRouter::class, $status);
        self::assertInstanceOf(PageSignalRouter::class, $users);
        self::assertSame(HilosSignalConstants::STATUS_THROTTLE_VERDICT, $name->getValue($status));
        self::assertSame(HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT, $name->getValue($users));
    }

    public function testIntegrationsEnvironmentSignalsHaveTheirOwnTypedPayloads(): void
    {
        $dtos = [
            HilosSignalConstants::INTEGRATIONS_ENV_PORTION => IntegrationsEnvPortionSignalData::class,
            HilosSignalConstants::INTEGRATIONS_ENV_WATCH => DaemonPictureWatchSignalData::class,
        ];
        self::assertSame($dtos, array_intersect_key(Hilos::getAgentSignalDtoRoutes(), $dtos));
    }

    /** Status owns typed guest actions beside the collector response and internal writes. */
    public function testStatusConsumerAndInternalOperationsHaveTypedRoutes(): void
    {
        self::assertSame(DaemonPictureWatchSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::STATUS_DAEMON_PICTURE_WATCH]);
        self::assertSame(DaemonClusterPicturePortionSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::STATUS_DAEMON_PICTURE_PORTION]);
        self::assertSame(StatusCancelPublicationSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::STATUS_CANCEL_PUBLICATION]);
        self::assertArrayNotHasKey(HilosSignalConstants::STATUS_CANCEL_PUBLICATION, Hilos::getActionAgentRoutes());
        self::assertNotContains(HilosSignalConstants::STATUS_CANCEL_PUBLICATION, StatusAgent::AUTH_ACTIONS);
        self::assertSame(StatusPublishNowSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::STATUS_PUBLISH_NOW]);
        self::assertArrayNotHasKey(HilosSignalConstants::STATUS_PUBLISH_NOW, Hilos::getActionAgentRoutes());
        self::assertNotContains(HilosSignalConstants::STATUS_PUBLISH_NOW, StatusAgent::AUTH_ACTIONS);
        self::assertSame(StatusAddUpdateSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::STATUS_ADD_UPDATE]);
        self::assertArrayNotHasKey(HilosSignalConstants::STATUS_ADD_UPDATE, Hilos::getActionAgentRoutes());
        self::assertNotContains(HilosSignalConstants::STATUS_ADD_UPDATE, StatusAgent::AUTH_ACTIONS);
        self::assertSame([
            HilosSignalConstants::STATUS_SUBSCRIBE,
            HilosSignalConstants::STATUS_SUBSCRIPTION_CONFIRM,
            HilosSignalConstants::STATUS_UNSUBSCRIBE_PREVIEW,
            HilosSignalConstants::STATUS_UNSUBSCRIBE,
        ], StatusAgent::THROTTLED_ACTIONS);
        self::assertSame([], StatusAgent::AUTH_ACTIONS);
        self::assertSame([HilosDbContext::sessions], StatusAgent::READS_DB);
        self::assertSame([HilosClusterNode::RT_COLLECTION], StatusAgent::READS_RT);
        foreach ([
            HilosSignalConstants::STATUS_SUBSCRIBE => StatusSubscribeActionDTO::class,
            HilosSignalConstants::STATUS_SUBSCRIPTION_CONFIRM => StatusConfirmSubscriptionActionDTO::class,
            HilosSignalConstants::STATUS_UNSUBSCRIBE_PREVIEW => StatusUnsubscribePreviewActionDTO::class,
            HilosSignalConstants::STATUS_UNSUBSCRIBE => StatusUnsubscribeActionDTO::class,
        ] as $action => $dto) {
            self::assertSame(HilosAgentType::HILOS_STATUS, Hilos::getAgentActionRoutes()[$action]);
            self::assertSame($dto, Hilos::getAgentActionDtoRoutes()[$action]);
        }
    }

    /** The project inherits Service and merges the live publication-delay setting. */
    public function testStatusComponentsAndSettingsUseFrameworkDefaults(): void
    {
        $components = iterator_to_array(Hilos::statusComponentsOf(Hilos::class));
        self::assertSame(['service'], array_keys($components));
        $service = $components['service'];
        self::assertSame([
            'service', 'Service', null, HilosAgentType::HILOS_INDEX, AgentScope::CLUSTER, AgentPlacement::LEADER,
        ], [
            $service->componentKey, $service->name, $service->description, $service->agentType, $service->scope, $service->placement,
        ]);
        self::assertSame([
            SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_INTEGER,
            SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => 300,
            SettingsCatalogConstants::CATALOG_ENTRY_ADMIN_VIEW_VISIBLE => true,
            SettingsCatalogConstants::CATALOG_ENTRY_RULE => NonNegativeIntegerRule::class,
        ], BinanceBtcTrackerSettingsCatalog::getCatalog()[StatusSettingsCatalog::PUBLISH_DELAY_SECONDS]);
    }

    /** Status requires its storage and all project-bound admin pages. */
    public function testStatusRequirementsAndSchemaSelectionAreComplete(): void
    {
        $definition = (new FeatureRegistry())->definition(HilosFeature::STATUS);
        $requirements = $definition->requirements();
        self::assertSame(
            [HilosFeature::DAEMON, HilosFeature::NOTIFICATION_DELIVERY, HilosFeature::AUTH_THROTTLE], $requirements->requires,
        );
        self::assertSame([HilosAgentType::HILOS_STATUS], $requirements->requiredAgents);
        self::assertSame([HilosAgentType::HILOS_MAIL], $requirements->requiredSharedAgents);
        self::assertSame([StatusSettingsCatalog::class], $requirements->requiredCatalogFragments);
        self::assertSame([
            'hilos_status_incident', 'hilos_status_incident_update', 'hilos_status_subscriber',
            'hilos_status_work', 'hilos_status_work_component', 'hilos_status_maintenance_period', 'hilos_status_silence_period',
            'hilos_status_observed_component',
        ], $requirements->requiredDbTables);
        self::assertSame([AbstractHilosStatusPage::class, AbstractHilosStatusComponentsPage::class,
                AbstractHilosStatusSubscribersPage::class, AbstractHilosStatusWorksPage::class, AbstractHilosStatusHistoryPage::class],
            $requirements->requiredPages);
        self::assertSame([HilosStatusComponentsTable::class, HilosStatusSubscribersTable::class,
                HilosStatusWorksTable::class, HilosStatusHistoryTable::class],
            $requirements->requiredTables);
        self::assertSame([AbstractHilosStatusComponentsPage::class => HilosStatusComponentsTable::class,
            AbstractHilosStatusSubscribersPage::class => HilosStatusSubscribersTable::class,
            AbstractHilosStatusWorksPage::class => HilosStatusWorksTable::class,
            AbstractHilosStatusHistoryPage::class => HilosStatusHistoryTable::class], $requirements->requiredPageTables);
        self::assertTrue($definition->mountsRuntime());

        $statusUnits = [];
        foreach ((new FrameworkSchemaCatalog())->selectedUnits(Hilos::class) as $unit) {
            if (str_starts_with($unit->key, 'status_')) {
                $statusUnits[$unit->key] = [$unit->tables, $unit->dependencies, $unit->connection];
            }
        }
        self::assertSame([
            'status_incident' => [['hilos_status_incident'], [], 0],
            'status_incident_update' => [['hilos_status_incident_update'], ['status_incident'], 0],
            'status_subscriber' => [['hilos_status_subscriber'], [], 0],
            'status_work' => [['hilos_status_work'], [], 0],
            'status_work_component' => [['hilos_status_work_component'], ['status_work'], 0],
            'status_maintenance_period' => [['hilos_status_maintenance_period'], ['status_work'], 0],
            'status_silence_period' => [['hilos_status_silence_period'], [], 0],
            'status_observed_component' => [['hilos_status_observed_component'], [], 0],
        ], $statusUnits);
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

        $catalog = BinanceBtcTrackerSettingsCatalog::getCatalog();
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

    /** All three journal pages use the cluster reader and the framework tables. */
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
        self::assertSame(HilosChangeLogFeedTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosChangeLogFeed]);
        self::assertSame([BinanceBtcTrackerTableContext::hilosChangeLogFeed => []], Hilos::PAGE_TABLES[ChangeLogFeedPage::PAGE]);
        self::assertArrayNotHasKey(ChangeLogDashboardPage::PAGE, Hilos::PAGE_TABLES);
        self::assertSame(AgentType::HILOS_CHANGE_LOG, ChangeLogFeedPage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(AgentType::HILOS_CHANGE_LOG, ChangeLogNoisyPage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(AgentType::HILOS_CHANGE_LOG, ChangeLogArchivePage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_FEED,
            ChangeLogFeedPage::BROWSER[BrowserConfigKey::SIGNAL]);
        self::assertSame(HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_NOISY,
            ChangeLogNoisyPage::BROWSER[BrowserConfigKey::SIGNAL]);
        self::assertSame(HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_ARCHIVE,
            ChangeLogArchivePage::BROWSER[BrowserConfigKey::SIGNAL]);
        self::assertSame([
            HilosSignalConstants::HILOS_CHANGE_LOG_RETENTION_SET => HilosChangeLogRetentionSetActionDTO::class,
        ], ChangeLogDashboardPage::ACTIONS);
        self::assertSame(ChangeLogFeedPage::class, Hilos::PAGES[ChangeLogFeedPage::PAGE]);
        self::assertSame(ChangeLogNoisyPage::class, Hilos::PAGES[ChangeLogNoisyPage::PAGE]);
        self::assertSame(ChangeLogArchivePage::class, Hilos::PAGES[ChangeLogArchivePage::PAGE]);
        self::assertSame(HilosChangeLogBatchesTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosChangeLogBatches]);
        self::assertSame(HilosChangeLogNoisyColumnsTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosChangeLogNoisyColumns]);
        self::assertSame([BinanceBtcTrackerTableContext::hilosChangeLogNoisyColumns => []], Hilos::PAGE_TABLES[ChangeLogNoisyPage::PAGE]);
        self::assertSame([BinanceBtcTrackerTableContext::hilosChangeLogBatches => []], Hilos::PAGE_TABLES[ChangeLogArchivePage::PAGE]);
        self::assertSame(HilosChangeLogTablesTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosChangeLogTables]);
        self::assertSame([BinanceBtcTrackerTableContext::hilosChangeLogTables => []], Hilos::PAGE_TABLES[ChangeLogTablesPage::PAGE]);
        self::assertSame(HilosChangeLogHistoryTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosChangeLogHistory]);
        self::assertSame([BinanceBtcTrackerTableContext::hilosChangeLogHistory => []], Hilos::PAGE_TABLES[ChangeLogTableHistoryPage::PAGE]);
        self::assertArrayNotHasKey(ChangeLogTablePage::PAGE, Hilos::PAGE_TABLES);
        self::assertSame([BinanceBtcTrackerTableContext::hilosChangeLogTableColumns => []],
            Hilos::PAGE_TABLES[ChangeLogTableColumnsPage::PAGE]);
        self::assertSame(HilosChangeLogTableColumnsTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosChangeLogTableColumns]);
        self::assertSame(AgentType::HILOS_CHANGE_LOG, ChangeLogTableColumnsPage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame([BinanceBtcTrackerTableContext::hilosChangeLogTableTriggers => []],
            Hilos::PAGE_TABLES[ChangeLogTableTriggersPage::PAGE]);
        self::assertSame(HilosChangeLogTableTriggersTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosChangeLogTableTriggers]);
        self::assertSame(AgentType::HILOS_CHANGE_LOG, ChangeLogTableTriggersPage::SUBSCRIPTION_AGENT_TYPE);
        foreach ([
            ChangeLogTablePage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE,
            ChangeLogTableColumnsPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE_COLUMNS,
            ChangeLogTableTriggersPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE_TRIGGERS,
            ChangeLogTableHistoryPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE_HISTORY,
        ] as $page => $signal) {
            self::assertSame($page, Hilos::PAGES[$page::PAGE]);
            self::assertSame(AgentType::HILOS_CHANGE_LOG, Hilos::getPageRoutes()[$page::PAGE]);
            self::assertSame($signal, $page::BROWSER[BrowserConfigKey::SIGNAL]);
            self::assertSame([], $page::ACTIONS);
        }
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

    public function testPageRegistryIsTheHomeTheDashboardTheAdminSectionsAndTheFooter(): void
    {
        $this->assertSame([
            MainPage::PAGE => MainPage::class,
            DashboardPage::PAGE => DashboardPage::class,
            AnalyticsPage::PAGE => AnalyticsPage::class,
            BrowserSessionsPage::PAGE => BrowserSessionsPage::class,
            PeoplePage::PAGE => PeoplePage::class,
            BrowserSessionPage::PAGE => BrowserSessionPage::class,
            PersonPage::PAGE => PersonPage::class,
            BackupPage::PAGE => BackupPage::class,
            ChangeLogDashboardPage::PAGE => ChangeLogDashboardPage::class,
            ChangeLogFeedPage::PAGE => ChangeLogFeedPage::class,
            ChangeLogNoisyPage::PAGE => ChangeLogNoisyPage::class,
            ChangeLogArchivePage::PAGE => ChangeLogArchivePage::class,
            ChangeLogTablesPage::PAGE => ChangeLogTablesPage::class,
            ChangeLogTablePage::PAGE => ChangeLogTablePage::class,
            ChangeLogTableColumnsPage::PAGE => ChangeLogTableColumnsPage::class,
            ChangeLogTableTriggersPage::PAGE => ChangeLogTableTriggersPage::class,
            ChangeLogTableHistoryPage::PAGE => ChangeLogTableHistoryPage::class,
            MaintenancePage::PAGE => MaintenancePage::class,
            MaintenanceCirclePage::PAGE => MaintenanceCirclePage::class,
            MaintenanceNodesPage::PAGE => MaintenanceNodesPage::class,
            MaintenanceWordsPage::PAGE => MaintenanceWordsPage::class,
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
            UsersPage::PAGE => UsersPage::class,
            UserPage::PAGE => UserPage::class,
            UserSessionsPage::PAGE => UserSessionsPage::class,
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
        ], Hilos::PAGES);
    }

    /** Circle alone binds the verifier table and its mutations; Words binds the words table without actions; Overview keeps the manual actions. */
    public function testMaintenanceCircleUsesTheIndexAgentAndOwnsTheTableBinding(): void
    {
        $this->assertSame(MaintenanceCirclePage::class, Hilos::PAGES[HilosPageConstants::HILOS_MAINTENANCE_CIRCLE]);
        $this->assertSame(MaintenanceWordsPage::class, Hilos::PAGES[HilosPageConstants::HILOS_MAINTENANCE_WORDS]);
        $this->assertSame(MaintenanceNodesPage::class, Hilos::PAGES[HilosPageConstants::HILOS_MAINTENANCE_NODES]);
        $this->assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[MaintenanceCirclePage::PAGE]);
        $this->assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[MaintenanceWordsPage::PAGE]);
        $this->assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[MaintenanceNodesPage::PAGE]);
        $this->assertSame([], MaintenanceWordsPage::ACTIONS);
        $this->assertSame([], MaintenanceNodesPage::ACTIONS);
        $this->assertSame([
            HilosSignalConstants::MAINTENANCE_CIRCLE_ADD => MaintenanceCircleAddActionDTO::class,
            HilosSignalConstants::MAINTENANCE_CIRCLE_REMOVE => MaintenanceCircleRemoveActionDTO::class,
        ], MaintenanceCirclePage::ACTIONS);
        $this->assertSame([
            HilosSignalConstants::MAINTENANCE_ENABLE => MaintenanceEnableActionDTO::class,
            HilosSignalConstants::MAINTENANCE_DISABLE => MaintenanceDisableActionDTO::class,
            HilosSignalConstants::MAINTENANCE_PASS => MaintenancePassActionDTO::class,
            HilosSignalConstants::MAINTENANCE_RESTORE_PASS => MaintenanceRestorePassActionDTO::class,
            HilosSignalConstants::MAINTENANCE_RESTORE_OPEN => MaintenanceRestoreOpenActionDTO::class,
            HilosSignalConstants::MAINTENANCE_RESTORE_CLOSE => MaintenanceRestoreCloseActionDTO::class,
        ], MaintenancePage::ACTIONS);
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosVerifierCircle => []],
            Hilos::PAGE_TABLES[MaintenanceCirclePage::PAGE],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosMaintenanceWords => []],
            Hilos::PAGE_TABLES[MaintenanceWordsPage::PAGE],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosMaintenanceNodes => []],
            Hilos::PAGE_TABLES[MaintenanceNodesPage::PAGE],
        );
        $this->assertArrayNotHasKey(MaintenancePage::PAGE, Hilos::PAGE_TABLES);
    }

    /** Configuration owns only the field-table subscription; the existing channel page keeps mutation routing. */
    public function testCommunicationsConfigurationUsesTheIndexAgentAndOwnsOnlyTheFieldsBinding(): void
    {
        self::assertSame(CommunicationsChannelConfigurationPage::class, Hilos::PAGES[CommunicationsChannelConfigurationPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[CommunicationsChannelConfigurationPage::PAGE]);
        self::assertSame([
            BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION,
        ], CommunicationsChannelConfigurationPage::BROWSER);
        self::assertSame([], CommunicationsChannelConfigurationPage::ACTIONS);
        self::assertSame([], CommunicationsChannelConfigurationPage::SIGNALS);
        self::assertSame([
            BinanceBtcTrackerTableContext::hilosCommunicationsChannelFields => [],
        ], Hilos::PAGE_TABLES[CommunicationsChannelConfigurationPage::PAGE]);
        self::assertArrayNotHasKey(CommunicationsChannelPage::PAGE, Hilos::PAGE_TABLES);
        self::assertSame([
            BinanceBtcTrackerTableContext::hilosCommunicationsChannels => [],
        ], Hilos::PAGE_TABLES[CommunicationsPage::PAGE]);
        self::assertSame([
            BinanceBtcTrackerTableContext::hilosNotificationDeliveries => [],
        ], Hilos::PAGE_TABLES[CommunicationsDeliveriesPage::PAGE]);

        foreach ([
            HilosSignalConstants::COMMUNICATIONS_CHANNEL_SET,
            HilosSignalConstants::COMMUNICATIONS_CHANNEL_RESET,
            HilosSignalConstants::COMMUNICATIONS_CHANNEL_TEST,
        ] as $action) {
            self::assertSame(CommunicationsChannelPage::PAGE, Hilos::getPageActionRoutes()[$action]);
            self::assertSame(AgentType::HILOS_INDEX, Hilos::getActionAgentRoutes()[$action]);
        }
        self::assertSame(
            CommunicationsChannelPage::PAGE,
            Hilos::getPageSignalRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::HILOS_CHANNEL_SETTING_WRITE_DONE],
        );
        self::assertSame(
            CommunicationsDeliveriesPage::PAGE,
            Hilos::getPageActionRoutes()[HilosSignalConstants::COMMUNICATIONS_DELIVERY_RETRY],
        );
    }

    /** Catalog overrides retain every framework field for User, Person, Appearance and both Communications owners. */
    public function testCatalogAdoptsUserPersonAndBothCommunicationsOwnersWithCompleteEntries(): void
    {
        Hilos::initBrowser();
        try {
            self::assertSame(PageCatalog::class, Hilos::getPageCatalogClass());
        } finally {
            Hilos::resetBrowser();
        }
        $pages = PageCatalog::pages();
        self::assertSame(
            array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_LOGS],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ),
            $pages[HilosPageConstants::HILOS_LOGS],
        );
        self::assertSame(
            array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_CHANGE_LOG],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ),
            $pages[HilosPageConstants::HILOS_CHANGE_LOG],
        );
        self::assertSame(
            array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_CHANGE_LOG_TABLE],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ),
            $pages[HilosPageConstants::HILOS_CHANGE_LOG_TABLE],
        );
        self::assertSame([
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Communications',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Email, SMS, push, and chat delivery channels.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ], $pages[HilosPageConstants::HILOS_COMMUNICATIONS]);
        self::assertSame([
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Channel',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A single communication channel and its configuration.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_COMMUNICATIONS,
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Channel',
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ], $pages[HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL]);
        self::assertSame([
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Appearance',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Theme switching and the default theme.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Appearance',
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ], $pages[HilosPageConstants::HILOS_APPEARANCE]);
        self::assertSame(
            array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_BACKUP],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ),
            $pages[HilosPageConstants::HILOS_BACKUP],
        );
        self::assertSame([
            HilosPageConstants::HILOS_USERS,
            HilosPageConstants::HILOS_USER,
            HilosPageConstants::HILOS_LOGS,
            HilosPageConstants::HILOS_CHANGE_LOG,
            HilosPageConstants::HILOS_CHANGE_LOG_TABLE,
            HilosPageConstants::HILOS_ANALYTICS_PERSON,
            HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSION,
            HilosPageConstants::HILOS_COMMUNICATIONS,
            HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL,
            HilosPageConstants::HILOS_APPEARANCE,
            HilosPageConstants::HILOS_BACKUP,
        ], array_keys($pages));
        self::assertSame([], PageCatalog::dashboardSections());
    }

    /** Status uses the existing index agent, one read-only window and the ADMIN handover route. */
    public function testStatusPagesTablesActionsAndReplyAreWired(): void
    {
        self::assertSame(StatusPage::class, Hilos::PAGES[HilosPageConstants::HILOS_STATUS]);
        self::assertSame(StatusComponentsPage::class, Hilos::PAGES[HilosPageConstants::HILOS_STATUS_COMPONENTS]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[StatusPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[StatusComponentsPage::PAGE]);
        self::assertSame(HilosStatusComponentsTable::class, Hilos::TABLES[HilosStatusComponentsTable::TABLE]);
        self::assertSame([HilosStatusComponentsTable::TABLE => []], Hilos::PAGE_TABLES[StatusComponentsPage::PAGE]);
        self::assertArrayNotHasKey(StatusPage::PAGE, Hilos::PAGE_TABLES);
        self::assertSame([], StatusComponentsPage::ACTIONS);
        self::assertSame(StatusHistoryPage::class, Hilos::PAGES[HilosPageConstants::HILOS_STATUS_HISTORY]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[StatusHistoryPage::PAGE]);
        self::assertSame(HilosStatusHistoryTable::class, Hilos::TABLES[HilosStatusHistoryTable::TABLE]);
        self::assertSame([HilosStatusHistoryTable::TABLE => []], Hilos::PAGE_TABLES[StatusHistoryPage::PAGE]);
        self::assertSame([], StatusHistoryPage::ACTIONS);
        self::assertSame([], StatusHistoryPage::SIGNALS);
        self::assertSame(HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_STATUS_HISTORY,
            StatusHistoryPage::BROWSER[BrowserConfigKey::SIGNAL]);
        self::assertSame(StatusWorksPage::class, Hilos::PAGES[HilosPageConstants::HILOS_STATUS_WORKS]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[StatusWorksPage::PAGE]);
        self::assertSame(HilosStatusWorksTable::class, Hilos::TABLES[HilosStatusWorksTable::TABLE]);
        self::assertSame([HilosStatusWorksTable::TABLE => []], Hilos::PAGE_TABLES[StatusWorksPage::PAGE]);
        self::assertSame([
            HilosSignalConstants::HILOS_STATUS_WORK_SCHEDULE => HilosStatusScheduleWorkActionDTO::class,
            HilosSignalConstants::HILOS_STATUS_WORK_CHANGE => HilosStatusChangeWorkActionDTO::class,
            HilosSignalConstants::HILOS_STATUS_WORK_CANCEL => HilosStatusCancelWorkActionDTO::class,
        ], StatusWorksPage::ACTIONS);
        foreach (StatusWorksPage::ACTIONS as $action => $dto) {
            self::assertSame(StatusWorksPage::PAGE, Hilos::getPageActionRoutes()[$action]);
            self::assertSame(AgentType::HILOS_INDEX, Hilos::getActionAgentRoutes()[$action]);
            self::assertSame($dto, Hilos::getActionDtoRoutes()[$action]);
            self::assertNotContains($action, StatusWorksPage::READING_ACTIONS);
        }
        self::assertSame(HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_STATUS_WORKS,
            StatusWorksPage::BROWSER[BrowserConfigKey::SIGNAL]);
        self::assertSame(StatusWorksPage::PAGE,
            Hilos::getPageSignalRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::HILOS_STATUS_WORK_WRITE_DONE]);
        self::assertSame(AgentType::HILOS_INDEX,
            Hilos::getPageSignalAgentRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::HILOS_STATUS_WORK_WRITE_DONE]);
        self::assertSame(HandoverAnswerSignalData::class,
            Hilos::getPageSignalDtoRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::HILOS_STATUS_WORK_WRITE_DONE]);
        self::assertSame(StatusSubscribersPage::class, Hilos::PAGES[HilosPageConstants::HILOS_STATUS_SUBSCRIBERS]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[StatusSubscribersPage::PAGE]);
        self::assertSame(HilosStatusSubscribersTable::class, Hilos::TABLES[HilosStatusSubscribersTable::TABLE]);
        self::assertSame([HilosStatusSubscribersTable::TABLE => []], Hilos::PAGE_TABLES[StatusSubscribersPage::PAGE]);
        self::assertSame([
            HilosSignalConstants::HILOS_STATUS_SUBSCRIBER_REMOVE => HilosStatusRemoveSubscriberActionDTO::class,
        ], StatusSubscribersPage::ACTIONS);
        self::assertSame(StatusSubscribersPage::PAGE,
            Hilos::getPageActionRoutes()[HilosSignalConstants::HILOS_STATUS_SUBSCRIBER_REMOVE]);
        self::assertSame(AgentType::HILOS_INDEX,
            Hilos::getActionAgentRoutes()[HilosSignalConstants::HILOS_STATUS_SUBSCRIBER_REMOVE]);
        self::assertSame(HilosStatusRemoveSubscriberActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::HILOS_STATUS_SUBSCRIBER_REMOVE]);
        self::assertNotContains(HilosSignalConstants::HILOS_STATUS_SUBSCRIBER_REMOVE, StatusSubscribersPage::READING_ACTIONS);
        self::assertSame(HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_STATUS_SUBSCRIBERS,
            StatusSubscribersPage::BROWSER[BrowserConfigKey::SIGNAL]);
        self::assertSame(StatusSubscribersPage::PAGE,
            Hilos::getPageSignalRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::HILOS_STATUS_SUBSCRIBER_WRITE_DONE]);
        self::assertSame(AgentType::HILOS_INDEX,
            Hilos::getPageSignalAgentRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::HILOS_STATUS_SUBSCRIBER_WRITE_DONE]);
        self::assertSame(HandoverAnswerSignalData::class,
            Hilos::getPageSignalDtoRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::HILOS_STATUS_SUBSCRIBER_WRITE_DONE]);
        self::assertSame([
            HilosSignalConstants::HILOS_STATUS_CANCEL_PUBLICATION => HilosStatusIncidentActionDTO::class,
            HilosSignalConstants::HILOS_STATUS_PUBLISH_NOW => HilosStatusIncidentActionDTO::class,
            HilosSignalConstants::HILOS_STATUS_ADD_UPDATE => HilosStatusAddUpdateActionDTO::class,
        ], StatusPage::ACTIONS);
        foreach (StatusPage::ACTIONS as $action => $dto) {
            self::assertSame(StatusPage::PAGE, Hilos::getPageActionRoutes()[$action]);
            self::assertSame(AgentType::HILOS_INDEX, Hilos::getActionAgentRoutes()[$action]);
            self::assertSame($dto, Hilos::getActionDtoRoutes()[$action]);
            self::assertNotContains($action, StatusPage::READING_ACTIONS);
        }
        self::assertSame(HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_STATUS, StatusPage::BROWSER[BrowserConfigKey::SIGNAL]);
        self::assertSame(HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_STATUS_COMPONENTS,
            StatusComponentsPage::BROWSER[BrowserConfigKey::SIGNAL]);
        self::assertSame(StatusPage::PAGE,
            Hilos::getPageSignalRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::HILOS_STATUS_WRITE_DONE]);
        self::assertSame(AgentType::HILOS_INDEX,
            Hilos::getPageSignalAgentRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::HILOS_STATUS_WRITE_DONE]);
        self::assertSame(HandoverAnswerSignalData::class,
            Hilos::getPageSignalDtoRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::HILOS_STATUS_WRITE_DONE]);
    }

    public function testComputedPageRoutesCoverEveryRegisteredPage(): void
    {
        $this->assertSame(array_keys(Hilos::PAGES), array_keys(Hilos::getPageRoutes()));
    }

    /** The numeric browser-session page uses the Analytics owner and its existing action table. */
    public function testAnalyticsBrowserSessionPageIsWired(): void
    {
        self::assertSame(BrowserSessionPage::class, Hilos::PAGES[BrowserSessionPage::PAGE]);
        self::assertSame(AgentType::HILOS_ANALYTICS, Hilos::getPageRoutes()[BrowserSessionPage::PAGE]);
        self::assertSame([BinanceBtcTrackerTableContext::hilosAnalyticsActions => []], Hilos::PAGE_TABLES[BrowserSessionPage::PAGE]);
    }

    /** The period sessions list uses its own table without changing the person's sessions table. */
    public function testAnalyticsBrowserSessionsPageIsWired(): void
    {
        self::assertSame(BrowserSessionsPage::class, Hilos::PAGES[BrowserSessionsPage::PAGE]);
        self::assertSame(AgentType::HILOS_ANALYTICS, Hilos::getPageRoutes()[BrowserSessionsPage::PAGE]);
        self::assertSame([
            BinanceBtcTrackerTableContext::hilosAnalyticsBrowserSessionList => [],
        ], Hilos::PAGE_TABLES[BrowserSessionsPage::PAGE]);
        self::assertSame(
            HilosAnalyticsBrowserSessionListTable::class,
            Hilos::TABLES[BinanceBtcTrackerTableContext::hilosAnalyticsBrowserSessionList],
        );
        self::assertSame([
            BinanceBtcTrackerTableContext::hilosAnalyticsBrowserSessions => [],
        ], Hilos::PAGE_TABLES[PersonPage::PAGE]);
    }

    /** The People page binds its own table to the existing Analytics subscription owner. */
    public function testAnalyticsPeoplePageIsWired(): void
    {
        self::assertSame(PeoplePage::class, Hilos::PAGES[PeoplePage::PAGE]);
        self::assertSame(AgentType::HILOS_ANALYTICS, Hilos::getPageRoutes()[PeoplePage::PAGE]);
        self::assertSame([BinanceBtcTrackerTableContext::hilosAnalyticsPeople => []], Hilos::PAGE_TABLES[PeoplePage::PAGE]);
        self::assertSame(HilosAnalyticsPeopleTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosAnalyticsPeople]);
        self::assertArrayNotHasKey(BinanceBtcTrackerTableContext::hilosAnalyticsPeople, Hilos::PAGE_TABLES[PersonPage::PAGE]);
        self::assertArrayNotHasKey(AnalyticsPage::PAGE, Hilos::PAGE_TABLES);
    }

    /** The person's sessions page uses the Analytics owner and its existing sessions table. */
    public function testAnalyticsPersonPageIsWired(): void
    {
        self::assertSame(PersonPage::class, Hilos::PAGES[PersonPage::PAGE]);
        self::assertSame(AgentType::HILOS_ANALYTICS, Hilos::getPageRoutes()[PersonPage::PAGE]);
        self::assertSame([BinanceBtcTrackerTableContext::hilosAnalyticsBrowserSessions => []], Hilos::PAGE_TABLES[PersonPage::PAGE]);
    }

    /**
     * The profile pages name the person behind the connection, and the Daemon environment pages
     * name the node whose replica serves them.
     */
    public function testOnlyListedProfileAndDaemonEnvironmentPagesNameAnInstance(): void
    {
        $routes = Hilos::getPageAgentIndexRoutes();
        $this->assertSame([
            DaemonEnvPage::PAGE,
            DaemonEnvOrphansPage::PAGE,
            ProfileNotificationsPage::PAGE,
            ProfilePage::PAGE,
            ProfileDataPage::PAGE,
        ], array_keys($routes));
        foreach ([DaemonEnvPage::PAGE, DaemonEnvOrphansPage::PAGE] as $page) {
            $this->assertSame('node_param', $routes[$page]->source->value);
            $this->assertSame('nodeId', $routes[$page]->param);
            $this->assertSame(HilosAgentType::HILOS_DAEMON, $routes[$page]->fallbackAgentType);
        }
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

    public function testAgentRegistryIsTheAppTheIndexSignInTheAdminSectionsAndTheClusterProbes(): void
    {
        $this->assertSame([
            AgentType::BINANCE_BTC_TRACKER,
            AgentType::HILOS_INDEX,
            AgentType::HILOS_ANALYTICS,
            AgentType::HILOS_CHANGE_LOG,
            AgentType::HILOS_CHANGE_LOG_ARCHIVER,
            HilosAgentType::HILOS_ANALYTICS_JOURNAL,
            HilosAgentType::HILOS_ANALYTICS_WRITER,
            HilosAgentType::HILOS_ANALYTICS_VISITS,
            AgentType::HILOS_DAEMON,
            AgentType::HILOS_LOGS,
            HilosAgentType::HILOS_DATA_EXPORT,
            HilosAgentType::HILOS_SESSIONS_LIBRARY,
            HilosAgentType::HILOS_USER,
            HilosAgentType::HILOS_USERS_LIBRARY,
            AgentType::HILOS_NOTIFICATIONS_LIBRARY,
            HilosAgentType::HILOS_SETTINGS_LIBRARY,
            HilosAgentType::HILOS_I18N_LIBRARY,
            HilosAgentType::HILOS_CONTACTS_LIBRARY,
            HilosAgentType::HILOS_MAIL,
            HilosAgentType::HILOS_SMS,
            HilosAgentType::HILOS_AUTH_THROTTLE,
            HilosAgentType::HILOS_BACKUP,
            HilosAgentType::HILOS_LOG_STORE,
            HilosAgentType::HILOS_LOG_CARRIER,
            HilosAgentType::HILOS_DAEMON_NODE,
            HilosAgentType::HILOS_DAEMON_COLLECTOR,
            HilosAgentType::HILOS_STATUS,
            HilosAgentType::HILOS_LOG_AGGREGATOR,
            HilosAgentType::HILOS_PROBE_FLEET,
            HilosAgentType::HILOS_PROBE_RT_SET,
            HilosAgentType::HILOS_PROBE_DB,
            HilosAgentType::HILOS_PROBE_SENDER,
            HilosAgentType::HILOS_PROBE_ADDRESSEE,
        ], array_keys(Hilos::AGENTS));
    }

    public function testProjectAgentRoutes(): void
    {
        require_once InstalledVersions::getInstallPath('anlide/hilos') . '/framework/tests/Unit/ProjectAgentRoutes.php';

        ProjectAgentRoutes::assertMatches(Hilos::class, 'Demo\\BinanceBtcTracker\\', [
            'signals' => [
                HilosSignalConstants::HILOS_SESSION_STATE => [AgentType::BINANCE_BTC_TRACKER, SessionStateSignalData::class],
            ],
            'actions' => [],
            'commands' => [],
            'http' => [],
        ]);
    }

    public function testTheClusterProbesAreListedAsTheFrameworkWroteThem(): void
    {
        // The rows are the framework's records, not this demo's copy of them: the flags every
        // cluster scenario stands on are pinned once, in the framework's own registry test.
        foreach ([
            HilosAgentType::HILOS_PROBE_FLEET,
            HilosAgentType::HILOS_PROBE_RT_SET,
            HilosAgentType::HILOS_PROBE_DB,
            HilosAgentType::HILOS_PROBE_SENDER,
            HilosAgentType::HILOS_PROBE_ADDRESSEE,
        ] as $agentType) {
            $this->assertSame(ClusterProbe::AGENTS[$agentType], Hilos::AGENTS[$agentType], "{$agentType} is listed as the framework wrote it");
        }
    }

    public function testTheClusterProbeCommandAndPingRouteToTheirAgents(): void
    {
        self::assertSame(HilosAgentType::HILOS_PROBE_SENDER, Hilos::getCommandAgentRoutes()[CliCommands::CLUSTER_TEST_SIGNAL_SEND]);
        self::assertSame(HilosAgentType::HILOS_PROBE_ADDRESSEE, Hilos::getAgentSignalRoutes()[HilosSignalConstants::HILOS_PROBE_PING]);
        self::assertSame(ProbePingSignalData::index, Hilos::getAgentSignalIndexFields()[HilosSignalConstants::HILOS_PROBE_PING]);
        self::assertSame(ProbePingSignalData::class, Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::HILOS_PROBE_PING]);
    }

    /** The i18n section and five detail pages route to one placed framework library. */
    public function testI18nSectionUsesFrameworkLibrary(): void
    {
        $this->assertContains(HilosFeature::I18N, Hilos::features());
        $this->assertSame(HilosAgentType::HILOS_I18N_LIBRARY, Hilos::getGroupRoutes()['hilos_strings']);
        $groupClass = Hilos::getGroupClasses()['hilos_strings'];
        $this->assertSame(StringsGroup::class, $groupClass);
        $this->assertSame(GroupAddressSource::PARAM, $groupClass::ADDRESS);

        $this->assertSame([
            I18nPage::PAGE,
            LanguagesListPage::PAGE,
            CountriesListPage::PAGE,
            LanguageDetailPage::PAGE,
            LanguageNamesPage::PAGE,
            LanguageLocalesPage::PAGE,
            CountryDetailPage::PAGE,
            CountryNamesPage::PAGE,
        ], array_values(array_filter(
            array_keys(Hilos::PAGES),
            static fn (string $page): bool => str_starts_with($page, I18nPage::PAGE),
        )));

        foreach ([
            I18nPage::class, LanguagesListPage::class, CountriesListPage::class,
            LanguageDetailPage::class,
            LanguageNamesPage::class,
            LanguageLocalesPage::class,
            CountryDetailPage::class,
            CountryNamesPage::class,
        ] as $page) {
            $this->assertSame($page, Hilos::PAGES[$page::PAGE]);
            $this->assertSame(HilosAgentType::HILOS_I18N_LIBRARY, Hilos::getPageRoutes()[$page::PAGE]);
        }

        $this->assertSame(HilosI18nLanguageLocalesTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosI18nLanguageLocales]);
        $this->assertSame([BinanceBtcTrackerTableContext::hilosI18nLanguageLocales => []], Hilos::PAGE_TABLES[LanguageLocalesPage::PAGE]);
        $this->assertSame(HilosI18nLanguagesTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosI18nLanguages]);
        $this->assertSame([BinanceBtcTrackerTableContext::hilosI18nLanguages => []], Hilos::PAGE_TABLES[LanguagesListPage::PAGE]);
        $this->assertSame(HilosI18nCountriesTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosI18nCountries]);
        $this->assertSame([BinanceBtcTrackerTableContext::hilosI18nCountries => []], Hilos::PAGE_TABLES[CountriesListPage::PAGE]);
        $this->assertSame(LanguageCardBrowserData::class, Hilos::BROWSER_DATA[LanguageCardBrowserData::DATA]);
        $this->assertSame(
            [LanguageCardBrowserData::DATA => LanguageCardBrowserData::BINDING],
            Hilos::PAGE_DATA[LanguageDetailPage::PAGE],
        );
        $this->assertSame(
            [LanguageCardBrowserData::DATA => LanguageCardBrowserData::BINDING],
            Hilos::PAGE_DATA[LanguageNamesPage::PAGE],
        );
        $this->assertSame(
            [LanguageCardBrowserData::DATA => LanguageCardBrowserData::BINDING],
            Hilos::PAGE_DATA[LanguageLocalesPage::PAGE],
        );
        $this->assertSame(CountryCardBrowserData::class, Hilos::BROWSER_DATA[CountryCardBrowserData::DATA]);
        $this->assertSame(
            [CountryCardBrowserData::DATA => CountryCardBrowserData::BINDING],
            Hilos::PAGE_DATA[CountryDetailPage::PAGE],
        );
        $this->assertSame(
            [CountryCardBrowserData::DATA => CountryCardBrowserData::BINDING],
            Hilos::PAGE_DATA[CountryNamesPage::PAGE],
        );

        $entry = Hilos::AGENTS[HilosAgentType::HILOS_I18N_LIBRARY];
        $this->assertSame(I18nLibraryAgent::class, AgentRegistry::workerClass($entry));
        $this->assertSame(I18nLibraryAgentDaemon::class, AgentRegistry::daemonClass($entry));
        $this->assertSame(AgentScope::CLUSTER, AgentRegistry::scope($entry));
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement($entry));
        $this->assertTrue((new I18nLibraryAgentDaemon())->requiresMonopolisticProcess());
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
        $this->assertSame(AgentType::BINANCE_BTC_TRACKER, MainPage::SUBSCRIPTION_AGENT_TYPE);
        $entry = Hilos::AGENTS[AgentType::BINANCE_BTC_TRACKER];
        $this->assertSame(BinanceBtcTrackerAgent::class, AgentRegistry::workerClass($entry));
        $this->assertSame(BinanceBtcTrackerAgentDaemon::class, AgentRegistry::daemonClass($entry));
        $this->assertFalse(AgentRegistry::requiresIndex($entry));
        $this->assertTrue((new BinanceBtcTrackerAgentDaemon())->requiresMonopolisticProcess());
    }

    public function testHilosPagesAreOwnedByTheIndexAgent(): void
    {
        $hilosPages = [
            DashboardPage::class,
            BackupPage::class,
            MaintenancePage::class,
            MaintenanceCirclePage::class,
            MaintenanceWordsPage::class,
            SettingsPage::class,
            AppearancePage::class,
            UsersPage::class,
            UserPage::class,
            UserSessionsPage::class,
            CommunicationsPage::class,
            CommunicationsChannelPage::class,
            CommunicationsChannelConfigurationPage::class,
            CommunicationsChannelFramePage::class,
            CommunicationsDeliveriesPage::class,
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

    public function testBackupAdminFeatureIsActivated(): void
    {
        // Backup is a configure-only framework feature with a monopoly agent behind it. It is
        // activated here because the backup e2e moved onto this demo (HIL-1220): the page
        // answered by the index agent, the agent pair, and its archive table. The verifier
        // circle is drawn in Maintenance.
        $this->assertSame(BackupPage::class, Hilos::PAGES[BackupPage::PAGE]);
        $this->assertSame(AgentType::HILOS_INDEX, BackupPage::SUBSCRIPTION_AGENT_TYPE);
        $this->assertSame(BackupAgent::class, AgentRegistry::workerClass(
            Hilos::AGENTS[HilosAgentType::HILOS_BACKUP],
        ));
        $this->assertSame(BackupAgentDaemon::class, AgentRegistry::daemonClass(
            Hilos::AGENTS[HilosAgentType::HILOS_BACKUP],
        ));
        // Placed by policy, not hosted by the leader: the agent owns a directory on one node's
        // disk, and following leadership would move it away from its archives (HIL-940).
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement(
            Hilos::AGENTS[HilosAgentType::HILOS_BACKUP],
        ));
        $this->assertSame(
            HilosBackupHistoryTable::class,
            Hilos::TABLES[BinanceBtcTrackerTableContext::hilosBackups],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosBackups => []],
            Hilos::PAGE_TABLES[BackupPage::PAGE],
        );
    }

    /** Maintenance has no feature switch: page and table registration activate it (HIL-1221). */
    public function testMaintenanceSectionIsActivated(): void
    {
        $this->assertSame(MaintenancePage::class, Hilos::PAGES[MaintenancePage::PAGE]);
        $this->assertSame(AgentType::HILOS_INDEX, MaintenancePage::SUBSCRIPTION_AGENT_TYPE);
        $this->assertSame(
            HilosVerifierCircleTable::class,
            Hilos::TABLES[BinanceBtcTrackerTableContext::hilosVerifierCircle],
        );
        $this->assertSame(
            HilosMaintenanceWordsTable::class,
            Hilos::TABLES[BinanceBtcTrackerTableContext::hilosMaintenanceWords],
        );
        $this->assertSame(
            HilosMaintenanceNodesTable::class,
            Hilos::TABLES[BinanceBtcTrackerTableContext::hilosMaintenanceNodes],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosVerifierCircle => []],
            Hilos::PAGE_TABLES[MaintenanceCirclePage::PAGE],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosMaintenanceWords => []],
            Hilos::PAGE_TABLES[MaintenanceWordsPage::PAGE],
        );
        $this->assertSame(
            HilosPageConstants::HILOS_MAINTENANCE_CIRCLE,
            Hilos::getPageActionRoutes()[HilosSignalConstants::MAINTENANCE_CIRCLE_ADD],
        );
        $this->assertSame(
            HilosPageConstants::HILOS_MAINTENANCE_CIRCLE,
            Hilos::getPageActionRoutes()[HilosSignalConstants::MAINTENANCE_CIRCLE_REMOVE],
        );
        $this->assertSame(
            HilosPageConstants::HILOS_MAINTENANCE,
            Hilos::getPageActionRoutes()[HilosSignalConstants::MAINTENANCE_ENABLE],
        );
        $this->assertSame(
            HilosPageConstants::HILOS_MAINTENANCE,
            Hilos::getPageActionRoutes()[HilosSignalConstants::MAINTENANCE_DISABLE],
        );
        $this->assertSame(
            HilosPageConstants::HILOS_MAINTENANCE,
            Hilos::getPageActionRoutes()[HilosSignalConstants::MAINTENANCE_PASS],
        );
        foreach ([
            HilosSignalConstants::MAINTENANCE_RESTORE_PASS => MaintenanceRestorePassActionDTO::class,
            HilosSignalConstants::MAINTENANCE_RESTORE_OPEN => MaintenanceRestoreOpenActionDTO::class,
            HilosSignalConstants::MAINTENANCE_RESTORE_CLOSE => MaintenanceRestoreCloseActionDTO::class,
        ] as $action => $dto) {
            $this->assertSame(HilosPageConstants::HILOS_MAINTENANCE, Hilos::getPageActionRoutes()[$action]);
            $this->assertSame(AgentType::HILOS_INDEX, Hilos::getActionAgentRoutes()[$action]);
            $this->assertSame($dto, Hilos::getActionDtoRoutes()[$action]);
        }
    }

    /** Settings is configure-only; its catalog carries the example keys and the fragments activated features require. */
    public function testSettingsAdminFeatureIsActivated(): void
    {
        $this->assertSame(SettingsPage::class, Hilos::PAGES[SettingsPage::PAGE]);
        $this->assertSame(AgentType::HILOS_INDEX, SettingsPage::SUBSCRIPTION_AGENT_TYPE);
        $this->assertSame(SettingsLibraryAgent::class, AgentRegistry::workerClass(
            Hilos::AGENTS[HilosAgentType::HILOS_SETTINGS_LIBRARY],
        ));
        $this->assertSame(SettingsLibraryAgentDaemon::class, AgentRegistry::daemonClass(
            Hilos::AGENTS[HilosAgentType::HILOS_SETTINGS_LIBRARY],
        ));
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement(
            Hilos::AGENTS[HilosAgentType::HILOS_SETTINGS_LIBRARY],
        ));
        $this->assertSame(
            HilosSettingsTable::class,
            Hilos::TABLES[BinanceBtcTrackerTableContext::settings],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::settings => []],
            Hilos::PAGE_TABLES[SettingsPage::PAGE],
        );
        $this->assertSame(AppearancePage::class, Hilos::PAGES[AppearancePage::PAGE]);
        $this->assertSame(AgentType::HILOS_INDEX, AppearancePage::SUBSCRIPTION_AGENT_TYPE);
        $this->assertSame(
            HilosPageConstants::HILOS_APPEARANCE,
            Hilos::getPageActionRoutes()[HilosSignalConstants::APPEARANCE_THEME_SWITCHING_SET],
        );
        $this->assertSame(
            AgentType::HILOS_INDEX,
            Hilos::getActionAgentRoutes()[HilosSignalConstants::APPEARANCE_THEME_SWITCHING_SET],
        );
        $this->assertSame(
            HilosPageConstants::HILOS_APPEARANCE,
            Hilos::getPageActionRoutes()[HilosSignalConstants::APPEARANCE_DEFAULT_THEME_SET],
        );
        $this->assertSame(
            AgentType::HILOS_INDEX,
            Hilos::getActionAgentRoutes()[HilosSignalConstants::APPEARANCE_DEFAULT_THEME_SET],
        );
        $this->assertSame(
            HilosAppearanceDefaultThemeSetActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::APPEARANCE_DEFAULT_THEME_SET],
        );
        $this->assertSame(
            HilosAppearanceSettingsTable::class,
            Hilos::TABLES[BinanceBtcTrackerTableContext::hilosAppearanceSettings],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosAppearanceSettings => []],
            Hilos::PAGE_TABLES[AppearancePage::PAGE],
        );
        // The rotation spec writes its thresholds through the settings screen, and a key the
        // project catalog does not know is written and then treated as an orphan (HIL-857).
        $catalog = BinanceBtcTrackerSettingsCatalog::getCatalog();
        $this->assertSame(LogSettingsCatalog::getCatalog(), array_intersect_key($catalog, LogSettingsCatalog::getCatalog()));
        foreach (ThemeSettingsCatalog::KEYS as $key) {
            $this->assertSame(ThemeSettingsCatalog::getCatalog()[$key], $catalog[$key]);
        }
        // The toast spec writes an example key through the same screen (HIL-1224).
        $this->assertArrayHasKey(SettingsCatalogConstants::STUB_KEY_EXAMPLE_BOOLEAN, $catalog);
    }

    /** The people are a bound framework feature: the demo binds its presence source and the card's table (HIL-1219). */
    public function testHilosUsersAdminFeatureIsActivated(): void
    {
        $this->assertContains(HilosFeature::HILOS_USERS, Hilos::features());
        $this->assertSame(UsersPage::class, Hilos::PAGES[UsersPage::PAGE]);
        $this->assertSame(UserPage::class, Hilos::PAGES[UserPage::PAGE]);
        $this->assertSame(AgentType::HILOS_INDEX, UsersPage::SUBSCRIPTION_AGENT_TYPE);
        $this->assertSame(AgentType::HILOS_INDEX, UserPage::SUBSCRIPTION_AGENT_TYPE);
        $this->assertSame(
            HilosUsersTable::class,
            Hilos::TABLES[BinanceBtcTrackerTableContext::hilosUsers],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosUsers => []],
            Hilos::PAGE_TABLES[UsersPage::PAGE],
        );
        // The card is the framework's browser-only table, bound to the page's user id by its own binding;
        // no merge-candidates window is bound, because this demo wires no account merge.
        $this->assertSame(
            [
                HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::BINDING,
            ],
            Hilos::PAGE_TABLES[UserPage::PAGE],
        );
        $this->assertSame(
            [HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::class],
            Hilos::BROWSER_TABLES,
        );
    }

    /**
     * A person's card reads the person's sessions on its Overview and on its Sessions tab, and nowhere
     * else (HIL-1662): the tab comes right after the Overview, since the activation check takes the
     * first registered page of the card for the card; it is served by the Overview's agent and draws
     * the same head out of the same table. This demo has no photo table and no merge candidates, so
     * the tab binds the card's detail table alone. Both endings are the tab's, run on the index agent,
     * and their one reply comes back to the tab on the same agent.
     */
    public function testThePersonsCardReadsTheirSessionsOnTheOverviewAndTheSessionsTab(): void
    {
        $this->assertSame(HilosUserSessionsBrowserList::class, Hilos::BROWSER_LISTS[HilosUserSessionsBrowserList::LIST]);
        $this->assertSame(HilosUserActingSessionsBrowserList::class, Hilos::BROWSER_LISTS[HilosUserActingSessionsBrowserList::LIST]);
        $this->assertSame(UserSessionsPage::class, Hilos::PAGES[HilosPageConstants::HILOS_USER_SESSIONS]);
        $pages = array_keys(Hilos::PAGES);
        $this->assertSame(
            array_search(UserPage::PAGE, $pages, true) + 1,
            array_search(UserSessionsPage::PAGE, $pages, true),
        );
        $this->assertSame(UserPage::SUBSCRIPTION_AGENT_TYPE, UserSessionsPage::SUBSCRIPTION_AGENT_TYPE);
        $this->assertSame(PageAccessLevel::ADMIN, UserSessionsPage::ACCESS_LEVEL);
        $this->assertSame([BinanceBtcTrackerDbContext::users, BinanceBtcTrackerDbContext::sessions], UserPage::READS_DB);

        foreach ([HilosUserSessionsBrowserList::class, HilosUserActingSessionsBrowserList::class] as $listClass) {
            $readers = [];
            foreach (Hilos::PAGE_LISTS as $page => $lists) {
                if (isset($lists[$listClass::LIST])) {
                    $this->assertSame($listClass::BINDING, $lists[$listClass::LIST], $page);
                    $readers[] = $page;
                }
            }
            $this->assertSame([UserPage::PAGE, UserSessionsPage::PAGE], $readers, $listClass);
        }
        $this->assertSame(
            [HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::BINDING],
            Hilos::PAGE_TABLES[UserSessionsPage::PAGE],
        );

        foreach ([HilosSignalConstants::HILOS_USER_SESSION_END, HilosSignalConstants::HILOS_USER_SESSIONS_END_ALL] as $action) {
            $this->assertSame(UserSessionsPage::PAGE, Hilos::getPageActionRoutes()[$action], $action);
            $this->assertSame(AgentType::HILOS_INDEX, Hilos::getActionAgentRoutes()[$action], $action);
        }
        $this->assertSame(
            UserSessionsPage::PAGE,
            Hilos::getPageSignalRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::HILOS_USER_SESSIONS_END_DONE],
        );
        $this->assertSame(
            AgentType::HILOS_INDEX,
            Hilos::getPageSignalAgentRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::HILOS_USER_SESSIONS_END_DONE],
        );
    }

    /** Pins the Daemon feature, six page routes and all three agent placements. */
    public function testDaemonAdminFeatureIsActivated(): void
    {
        $this->assertContains(HilosFeature::DAEMON, Hilos::features());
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
            $this->assertSame($page, Hilos::PAGES[$page::PAGE]);
            $this->assertSame(AgentType::HILOS_DAEMON, Hilos::getPageRoutes()[$page::PAGE]);
        }
        $this->assertArrayNotHasKey(DaemonNodePage::PAGE, Hilos::PAGE_TABLES);
        $this->assertArrayNotHasKey(DaemonPage::PAGE, Hilos::PAGE_TABLES);
        $this->assertSame(DaemonEnvPage::class, Hilos::PAGES[DaemonEnvPage::PAGE]);
        $this->assertSame(HilosAgentType::HILOS_DAEMON_NODE, Hilos::getPageRoutes()[DaemonEnvPage::PAGE]);

        $pageAgent = Hilos::AGENTS[AgentType::HILOS_DAEMON];
        $this->assertSame(DemoHilosDaemonAgent::class, AgentRegistry::workerClass($pageAgent));
        $this->assertSame(DemoHilosDaemonAgentDaemon::class, AgentRegistry::daemonClass($pageAgent));
        $this->assertSame(AgentScope::CLUSTER, AgentRegistry::scope($pageAgent));
        $this->assertSame(AgentPlacement::LEADER, AgentRegistry::placement($pageAgent));
        $this->assertFalse((new DemoHilosDaemonAgentDaemon())->requiresMonopolisticProcess());

        $nodeAgent = Hilos::AGENTS[HilosAgentType::HILOS_DAEMON_NODE];
        $this->assertSame(DaemonNodeAgent::class, AgentRegistry::workerClass($nodeAgent));
        $this->assertSame(DaemonNodeAgentDaemon::class, AgentRegistry::daemonClass($nodeAgent));
        $this->assertSame(AgentScope::NODE, AgentRegistry::scope($nodeAgent));
        $this->assertFalse((new DaemonNodeAgentDaemon())->requiresMonopolisticProcess());

        $collector = Hilos::AGENTS[HilosAgentType::HILOS_DAEMON_COLLECTOR];
        $this->assertSame(DaemonCollectorAgent::class, AgentRegistry::workerClass($collector));
        $this->assertSame(DaemonCollectorAgentDaemon::class, AgentRegistry::daemonClass($collector));
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement($collector));
        $this->assertFalse((new DaemonCollectorAgentDaemon())->requiresMonopolisticProcess());
    }

    public function testLogsAdminFeatureIsActivated(): void
    {
        // The logs section is a configure-only framework feature, activated here because the log
        // e2e moved onto this demo (HIL-1222): the six section pages against their framework
        // abstracts, the section agent with the per-node store and carrier and the cluster
        // aggregator behind it, and the three browser tables the list screens read.
        $logPages = [
            LogsOverviewPage::PAGE => LogsOverviewPage::class,
            LogsKeysPage::PAGE => LogsKeysPage::class,
            LogsWorkersPage::PAGE => LogsWorkersPage::class,
            LogsRotationsPage::PAGE => LogsRotationsPage::class,
            LogsViewPage::PAGE => LogsViewPage::class,
            LogsSettingsPage::PAGE => LogsSettingsPage::class,
        ];
        $this->assertSame($logPages, array_intersect_key(Hilos::PAGES, $logPages));
        foreach ($logPages as $page) {
            $this->assertSame(AgentType::HILOS_LOGS, $page::SUBSCRIPTION_AGENT_TYPE);
        }

        $this->assertSame(DemoHilosLogsAgent::class, AgentRegistry::workerClass(
            Hilos::AGENTS[AgentType::HILOS_LOGS],
        ));
        $this->assertSame(DemoHilosLogsAgentDaemon::class, AgentRegistry::daemonClass(
            Hilos::AGENTS[AgentType::HILOS_LOGS],
        ));
        $this->assertTrue((new DemoHilosLogsAgentDaemon())->requiresMonopolisticProcess());

        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosLogNodes => []],
            Hilos::PAGE_TABLES[LogsOverviewPage::PAGE],
        );
        $this->assertSame(
            HilosLogNodesTable::class,
            Hilos::TABLES[BinanceBtcTrackerTableContext::hilosLogNodes],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosLogKeys => []],
            Hilos::PAGE_TABLES[LogsKeysPage::PAGE],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosLogRotations => []],
            Hilos::PAGE_TABLES[LogsRotationsPage::PAGE],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosLogWorkers => []],
            Hilos::PAGE_TABLES[LogsWorkersPage::PAGE],
        );
        $this->assertSame(HilosLogKeysTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosLogKeys]);
        $this->assertSame(HilosLogRotationsTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosLogRotations]);
        $this->assertSame(HilosLogWorkersTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosLogWorkers]);
        $this->assertSame(HilosDaemonCronTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosDaemonCron]);
        $this->assertSame(HilosDaemonWorkersTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosDaemonWorkers]);
        self::assertSame(HilosDaemonEnvKeysTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosDaemonEnvKeys]);
        self::assertSame(HilosDaemonEnvOrphansTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosDaemonEnvOrphans]);
        $this->assertSame(HilosDaemonAgentsTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosDaemonAgents]);
        $this->assertSame(HilosDaemonEnvMismatchTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosDaemonEnvMismatch]);
        $this->assertSame(HilosDaemonHttpRoutesTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosDaemonHttpRoutes]);
        self::assertSame(HilosDaemonPlacementTable::class, Hilos::TABLES[BinanceBtcTrackerTableContext::hilosDaemonPlacement]);
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosDaemonCron => []],
            Hilos::PAGE_TABLES[DaemonCronPage::PAGE],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosDaemonWorkers => []],
            Hilos::PAGE_TABLES[DaemonWorkersPage::PAGE],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosDaemonEnvKeys => []],
            Hilos::PAGE_TABLES[DaemonEnvPage::PAGE],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosDaemonEnvOrphans => []],
            Hilos::PAGE_TABLES[DaemonEnvOrphansPage::PAGE],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosDaemonPlacement => []],
            Hilos::PAGE_TABLES[DaemonPlacementPage::PAGE],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosDaemonAgents => []],
            Hilos::PAGE_TABLES[DaemonAgentsPage::PAGE],
        );
        $this->assertSame([
            BinanceBtcTrackerTableContext::hilosDaemonEnvMismatch => [],
        ], Hilos::PAGE_TABLES[DaemonEnvMismatchPage::PAGE]);
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosDaemonHttpRoutes => []],
            Hilos::PAGE_TABLES[DaemonHttpServerPage::PAGE],
        );
    }

    public function testNotificationsAndDeliveryAreActivated(): void
    {
        // Notifications and their delivery are an activation, not a build (HIL-1224): the demo
        // declares the two features, registers the library and its group, the channel agents
        // and the communications section, and every row and command behind them is the
        // framework's. The channels are exactly the two this demo's specs drive.
        $this->assertContains(HilosFeature::NOTIFICATIONS, Hilos::features());
        $this->assertContains(HilosFeature::NOTIFICATION_DELIVERY, Hilos::features());
        $this->assertSame([
            NotificationsGroup::GROUP => NotificationsGroup::class,
            LanguagesGroup::GROUP => LanguagesGroup::class,
            StringsGroup::GROUP => StringsGroup::class,
        ], Hilos::GROUPS);

        $library = Hilos::AGENTS[AgentType::HILOS_NOTIFICATIONS_LIBRARY];
        $this->assertSame(NotificationsLibraryAgent::class, AgentRegistry::workerClass($library));
        $this->assertSame(NotificationsLibraryAgentDaemon::class, AgentRegistry::daemonClass($library));
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement($library));
        $sms = Hilos::AGENTS[HilosAgentType::HILOS_SMS];
        $this->assertSame(SmsDeliveryChannelAgent::class, AgentRegistry::workerClass($sms));
        $this->assertSame(SmsDeliveryChannelAgentDaemon::class, AgentRegistry::daemonClass($sms));

        $channels = BinanceBtcTrackerDeliveryChannelRegistry::all();
        $this->assertSame(['email', 'sms'], array_keys($channels));
        $catalog = BinanceBtcTrackerSettingsCatalog::getCatalog();
        foreach ($channels as $channel => $descriptor) {
            // A notification queued from a worker has to find a live agent by the name the
            // channel descriptor gives its delivery frame.
            $this->assertArrayHasKey(
                $descriptor->deliverSignalName(),
                Hilos::getAgentSignalRoutes(),
                "Channel {$channel} lost its delivery route",
            );
            $this->assertArrayHasKey($descriptor->enabledSettingKey(), $catalog);
        }
        $this->assertSame([], array_diff_key(DeliveryLogSettingsCatalog::getCatalog(), $catalog));

        $emailKey = DeliveryChannelSettings::enabledKey(MailDeliveryChannel::NAME);
        $this->assertArrayHasKey($emailKey, $catalog);
        $this->assertTrue($catalog[$emailKey][SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE]);

        $this->assertSame(
            HilosCommunicationsChannelsTable::class,
            Hilos::TABLES[BinanceBtcTrackerTableContext::hilosCommunicationsChannels],
        );
        $this->assertSame(
            HilosCommunicationsChannelFieldsTable::class,
            Hilos::TABLES[BinanceBtcTrackerTableContext::hilosCommunicationsChannelFields],
        );
        $this->assertSame(
            HilosNotificationDeliveriesTable::class,
            Hilos::TABLES[BinanceBtcTrackerTableContext::hilosNotificationDeliveries],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosCommunicationsChannels => []],
            Hilos::PAGE_TABLES[CommunicationsPage::PAGE],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosCommunicationsChannelFields => []],
            Hilos::PAGE_TABLES[CommunicationsChannelConfigurationPage::PAGE],
        );
        $this->assertSame(
            [BinanceBtcTrackerTableContext::hilosNotificationDeliveries => []],
            Hilos::PAGE_TABLES[CommunicationsDeliveriesPage::PAGE],
        );

        // The stand seeds twenty-five people with no agent behind the write (test:user:seed),
        // and that command lays down the claim this constant declares.
        $this->assertSame(
            [BinanceBtcTrackerDbContext::users => TruthSourceOperation::BY_KIND],
            Hilos::OWNS_DB,
        );
    }

    public function testAppOwnSurfaceStaysTransportOnly(): void
    {
        // The application's OWN surface is transport-only: its main page and worker push no
        // server-driven data. The one browser table is the card of the framework's people
        // (HIL-1219). The framework also supplies the notification and i18n groups
        // and the admin sections' tables and page actions.
        //
        // The one frame the worker is addressed by is not its surface but the seam the sessions
        // moved behind (HIL-710): the library says what a session became, and this agent updates
        // the connection rows that belong to the project. The sweep frame is not declared, so the
        // library does not send it.
        $this->assertSame([
            NotificationsGroup::GROUP => NotificationsGroup::class,
            LanguagesGroup::GROUP => LanguagesGroup::class,
            StringsGroup::GROUP => StringsGroup::class,
        ], Hilos::GROUPS);
        $this->assertSame([HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::class], Hilos::BROWSER_TABLES);
        $this->assertSame([], MainPage::ACTIONS);
        $this->assertSame([], MainPage::SIGNALS);
    }

    public function testSignInIsActivatedOnTheFrameworkLibrary(): void
    {
        // Sign-in is an activation, not a build (HIL-623): the demo declares the two features
        // and registers the framework library pairs. The preference actions below retain
        // point checks for their framework owner and typed payloads.
        $this->assertSame(
            [
                HilosFeature::ANALYTICS,
                HilosFeature::AUTH,
                HilosFeature::AUTH_THROTTLE,
                HilosFeature::BACKUP,
                HilosFeature::CHANGE_LOG,
                HilosFeature::SETTINGS,
            HilosFeature::I18N,
                HilosFeature::HILOS_USERS,
                HilosFeature::LOGS,
                HilosFeature::DAEMON,
                HilosFeature::STATUS,
                HilosFeature::NOTIFICATIONS,
                HilosFeature::NOTIFICATION_DELIVERY,
                HilosFeature::CONTACTS,
            ],
            Hilos::features(),
        );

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
            AgentType::HILOS_ANALYTICS,
            Hilos::getCommandAgentRoutes()[AnalyticsCommandConstants::TEST_BROWSER_SESSION],
        );
        $this->assertSame(
            HilosAnalyticsActionsTable::class,
            Hilos::TABLES[BinanceBtcTrackerTableContext::hilosAnalyticsActions],
        );
        $this->assertSame(
            HilosAnalyticsBrowserSessionsTable::class,
            Hilos::TABLES[BinanceBtcTrackerTableContext::hilosAnalyticsBrowserSessions],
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
            BinanceBtcTrackerRtContext::class,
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
                Database::configure(index: 1, database: ChangeLogDatabase::configuredName());
                Hilos::$db = new BinanceBtcTrackerDbContext();
                Hilos::$db->configure();
                FrameworkExtensionGuard::assertMountedExtensionsWhole();
            });
        } finally {
            Hilos::$db = $previous;
        }

        $this->addToAssertionCount(1);
    }
}
