<?php

declare(strict_types=1);

namespace Demo\OnlineTesting\Tests\Unit;

use Composer\InstalledVersions;
use Hilos\Users\DTO\UserIdentityAddDoneSignalData;
use Hilos\Users\DTO\UserIdentityAddSignalData;
use Demo\OnlineTesting\Pages\Hilos\Moderation\ModerationPage;
use Demo\OnlineTesting\Pages\Hilos\Moderation\ModerationKindPage;
use Demo\OnlineTesting\Pages\Hilos\Moderation\ModerationKindRulesPage;
use Hilos\Moderation\ModerationAgent;
use Hilos\Moderation\ModerationAgentDaemon;
use Hilos\Moderation\Library\ModerationRulesLibraryAgent;
use Hilos\Moderation\Library\ModerationRulesLibraryAgentDaemon;
use Hilos\Moderation\ModerationKindDirectory;
use Hilos\Moderation\ModerationKindKey;
use Hilos\Moderation\ModerationInput;
use Hilos\Moderation\ModerationSettingsCatalog;
use Hilos\Tables\Moderation\HilosModerationKindsTable;
use Hilos\Tables\Moderation\HilosModerationRulesTable;
use Hilos\Pages\Moderation\DTO\HilosModerationRuleAddActionDTO;
use Hilos\Pages\Moderation\DTO\HilosModerationRuleUpdateActionDTO;
use Hilos\Pages\Moderation\DTO\HilosModerationRuleDeleteActionDTO;
use Hilos\Runtime\View\Collection\HilosModerationChecks;
use Demo\OnlineTesting\Browser\OnlineTestingBrowserContext;
use Demo\OnlineTesting\Pages\Hilos\ProfileDataPage;
use Demo\OnlineTesting\Pages\Hilos\ProfilePage;
use Demo\OnlineTesting\Pages\Hilos\LicenseDependenciesPage;
use Demo\OnlineTesting\Database\Pages\PageCatalog;
use Hilos\Database\Pages\HilosPageCatalog;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageReach;
use Demo\OnlineTesting\Core\Daemon\OnlineTestingWorkerManager;
use Demo\OnlineTesting\Pages\Hilos\TermsHistoryPage;
use Demo\OnlineTesting\Pages\Hilos\PrivacyHistoryPage;
use Hilos\Tables\Legal\HilosTermsHistoryTable;
use Hilos\Tables\Legal\HilosPrivacyHistoryTable;
use Hilos\Core\Page\PageSignalRouter;
use ReflectionClass;
use ReflectionMethod;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Runtime\State\Item\HilosProfileNameChange;
use Demo\OnlineTesting\Agents\Hilos\DemoHilosAnalyticsAgent;
use Demo\OnlineTesting\Core\Agent\Daemon\Hilos\DemoHilosAnalyticsAgentDaemon;
use Demo\OnlineTesting\Pages\Hilos\AnalyticsPage;
use Demo\OnlineTesting\Pages\Hilos\Analytics\BrowserSessionsPage;
use Demo\OnlineTesting\Pages\Hilos\Analytics\BrowserSessionPage;
use Demo\OnlineTesting\Pages\Hilos\Analytics\PeoplePage;
use Demo\OnlineTesting\Pages\Hilos\Analytics\PersonPage;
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

use Demo\OnlineTesting\Agents\OnlineTestingAgent;
use Demo\OnlineTesting\Agents\Hilos\DataExportAgent;
use Demo\OnlineTesting\Agents\Hilos\DemoHilosAgent;
use Demo\OnlineTesting\Agents\Hilos\DemoHilosDaemonAgent;
use Demo\OnlineTesting\Agents\Hilos\DemoHilosLogsAgent;
use Demo\OnlineTesting\Agents\Hilos\NotificationsLibraryAgent;
use Demo\OnlineTesting\Agents\Hilos\SessionsLibraryAgent;
use Demo\OnlineTesting\Agents\Hilos\UserAgent;
use Demo\OnlineTesting\Agents\Hilos\UsersLibraryAgent;
use Demo\OnlineTesting\Constants\AgentType;
use Demo\OnlineTesting\Constants\PageConstants;
use Demo\OnlineTesting\Core\Agent\Daemon\OnlineTestingAgentDaemon;
use Demo\OnlineTesting\Core\Agent\Daemon\Hilos\DemoHilosAgentDaemon;
use Demo\OnlineTesting\Core\Agent\Daemon\Hilos\DemoHilosDaemonAgentDaemon;
use Demo\OnlineTesting\Core\Agent\Daemon\Hilos\DemoHilosLogsAgentDaemon;
use Demo\OnlineTesting\Core\Agent\Daemon\Hilos\NotificationsLibraryAgentDaemon;
use Demo\OnlineTesting\Core\Agent\Daemon\Hilos\SessionsLibraryAgentDaemon;
use Demo\OnlineTesting\Core\Agent\Daemon\Hilos\UserAgentDaemon;
use Demo\OnlineTesting\Core\Agent\Daemon\Hilos\UsersLibraryAgentDaemon;
use Demo\OnlineTesting\Database\OnlineTestingDbContext;
use Demo\OnlineTesting\Database\Settings\OnlineTestingSettingsCatalog;
use Demo\OnlineTesting\Hilos;
use Hilos\Tests\Unit\ProjectAgentRoutes;
use Demo\OnlineTesting\Pages\Hilos\Status\StatusPage;
use Demo\OnlineTesting\Pages\Hilos\Status\StatusComponentsPage;
use Demo\OnlineTesting\Pages\Hilos\Status\StatusSubscribersPage;
use Demo\OnlineTesting\Pages\Hilos\Status\StatusWorksPage;
use Demo\OnlineTesting\Pages\Hilos\Status\StatusHistoryPage;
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
use Demo\OnlineTesting\Groups\Hilos\LanguagesGroup;
use Demo\OnlineTesting\Groups\Hilos\NotificationsGroup;
use Demo\OnlineTesting\Groups\Hilos\StringsGroup;
use Demo\OnlineTesting\Pages\Hilos\AboutPage;
use Demo\OnlineTesting\Pages\Hilos\DashboardPage;
use Demo\OnlineTesting\Pages\Hilos\LicensePage;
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
use Demo\OnlineTesting\Pages\Hilos\Communications\CommunicationsChannelPage;
use Demo\OnlineTesting\Pages\Hilos\Communications\CommunicationsChannelConfigurationPage;
use Demo\OnlineTesting\Pages\Hilos\Communications\CommunicationsChannelFramePage;
use Demo\OnlineTesting\Pages\Hilos\Communications\CommunicationsDeliveriesPage;
use Demo\OnlineTesting\Pages\Hilos\Integrations\IntegrationsPage;
use Demo\OnlineTesting\Pages\Hilos\Integrations\IntegrationsSecretsPage;
use Demo\OnlineTesting\Pages\Hilos\Communications\CommunicationsPage;
use Demo\OnlineTesting\Pages\Hilos\Logs\LogsViewPage;
use Demo\OnlineTesting\Pages\Hilos\Logs\LogsWorkersPage;
use Demo\OnlineTesting\Pages\Hilos\Maintenance\MaintenanceCirclePage;
use Demo\OnlineTesting\Pages\Hilos\Maintenance\MaintenanceNodesPage;
use Demo\OnlineTesting\Pages\Hilos\Maintenance\MaintenanceWordsPage;
use Demo\OnlineTesting\Pages\Hilos\Maintenance\MaintenancePage;
use Hilos\Pages\Maintenance\DTO\MaintenancePassActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceRestoreCloseActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceRestoreOpenActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceRestorePassActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceDisableActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceEnableActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceCircleRemoveActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceCircleAddActionDTO;
use Demo\OnlineTesting\Pages\Hilos\PrivacyPage;
use Demo\OnlineTesting\Pages\Hilos\ProfileNotificationsPage;
use Demo\OnlineTesting\Pages\Hilos\SettingsPage;
use Demo\OnlineTesting\Pages\Hilos\AppearancePage;
use Demo\OnlineTesting\Pages\Hilos\TermsPage;
use Demo\OnlineTesting\Pages\Hilos\Users\UserPage;
use Demo\OnlineTesting\Pages\Hilos\Users\UsersPage;
use Demo\OnlineTesting\Pages\MainPage;
use Demo\OnlineTesting\Runtime\View\Context\OnlineTestingRtContext;
use Demo\OnlineTesting\Tables\HilosUser\HilosUsersTable;
use Demo\OnlineTesting\Tables\OnlineTestingTableContext;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Cluster\Probe\ClusterProbe;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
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
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\Library\SettingsLibraryAgentDaemon;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Database;
use Hilos\Database\Schema\FrameworkExtensionGuard;
use Hilos\DataExport\DataExportAgentDaemon;
use Hilos\DataExport\DataExportHttp;
use Hilos\HilosException;
use Hilos\Log\LogAggregatorAgent;
use Hilos\Log\LogCarrierAgent;
use Hilos\Log\LogSettingsCatalog;
use Hilos\Theme\ThemeSettingsCatalog;
use Hilos\Log\LogStoreAgent;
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
use Hilos\Tables\ProtectedMode\HilosVerifierCircleTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceNodesTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceWordsTable;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Tables\Appearance\HilosAppearanceSettingsTable;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Pages\Appearance\DTO\HilosAppearanceDefaultThemeSetActionDTO;
use Hilos\Pages\Appearance\DTO\HilosAppearanceThemeSwitchingSetActionDTO;
use Hilos\Pages\Communications\DTO\HilosChannelSettingResetActionDTO;
use Hilos\Pages\Communications\DTO\HilosChannelSettingUpdateActionDTO;
use Hilos\Pages\Communications\DTO\HilosChannelTestActionDTO;
use Hilos\Pages\Communications\DTO\HilosDeliveryRetryActionDTO;
use Hilos\Tables\Communications\HilosCommunicationsChannelFieldsTable;
use Hilos\Tables\Communications\HilosCommunicationsChannelsTable;
use Hilos\Tables\Communications\HilosNotificationDeliveriesTable;
use Hilos\Tables\Integrations\HilosIntegrationsServiceKeysTable;
use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Notification\Delivery\DeliveryChannelSettings;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Tables\Users\HilosUserDetailBrowserTable;
use Demo\OnlineTesting\Pages\Hilos\I18nPage;
use Demo\OnlineTesting\Pages\Hilos\I18n\Lists\LanguagesListPage;
use Demo\OnlineTesting\Pages\Hilos\I18n\Details\CountryDetailPage;
use Demo\OnlineTesting\Pages\Hilos\I18n\Details\CountryNamesPage;
use Demo\OnlineTesting\Pages\Hilos\I18n\Details\LanguageDetailPage;
use Demo\OnlineTesting\Pages\Hilos\I18n\Details\LanguageLocalesPage;
use Demo\OnlineTesting\Pages\Hilos\I18n\Details\LanguageNamesPage;
use Demo\OnlineTesting\Pages\Hilos\I18n\Lists\CountriesListPage;
use Hilos\I18n\Library\I18nLibraryAgent;
use Hilos\I18n\Browser\CountryCardBrowserData;
use Hilos\I18n\Browser\LanguageCardBrowserData;
use Hilos\I18n\Library\I18nLibraryAgentDaemon;
use Hilos\Pages\Profile\HilosProfileIdentitiesBrowserList;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogRetentionSetActionDTO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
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
use Hilos\Core\Agent\TopologyAgentFactory;
use Hilos\Core\Feature\FeatureRegistry;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\Settings\Validation\NonNegativeIntegerRule;
use Hilos\DaemonSection\DTO\DaemonClusterPicturePortionSignalData;
use Hilos\Status\DTO\StatusCancelPublicationSignalData;
use Hilos\Status\DTO\StatusPublishNowSignalData;
use Hilos\Status\DTO\StatusAddUpdateSignalData;
use Hilos\DaemonSection\DTO\DaemonPictureWatchSignalData;
use Hilos\Status\DTO\StatusConfirmSubscriptionActionDTO;
use Hilos\Status\DTO\StatusSubscribeActionDTO;
use Hilos\Status\DTO\StatusUnsubscribeActionDTO;
use Hilos\Status\DTO\StatusUnsubscribePreviewActionDTO;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Status\StatusAgent;
use Hilos\Status\StatusSettingsCatalog;
use Demo\OnlineTesting\Pages\Hilos\Contacts\ContactsPage;
use Demo\OnlineTesting\Pages\Hilos\PublicContactsPage;
use Hilos\Constants\CliCommands;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\DTO\ContactsTestBlockClearCommandData;
use Hilos\Contacts\DTO\ContactsTestBlockCreateCommandData;
use Hilos\Contacts\DTO\ContactsTestContactClearCommandData;
use Hilos\Contacts\DTO\ContactsTestContactCreateCommandData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Feature\Definition\ContactsFeature;
use Hilos\Database\Entity\Item\Contact;
use Hilos\Database\Entity\Item\ContactBlock;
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

/**
 * Guards the project-level online-testing topology registry.
 *
 * Guards the home, admin sections, notifications, sign-in and cluster probe registry.
 * Snapshots intentionally name every page and agent; a later activation must update them.
 */
final class OnlineTestingTopologyRegistryTest extends TestCase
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
        self::assertSame(ProfilePage::class, Hilos::PAGES[ProfilePage::PAGE]);
        self::assertSame(HilosAgentType::HILOS_USER, ProfilePage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(HilosAgentType::HILOS_USER, Hilos::getPageRoutes()[ProfilePage::PAGE]);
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

        $browser = new OnlineTestingBrowserContext();
        $browser->bindHilosFacade(Hilos::class);
        $dbSources = $browser->dbSourceKeysOfPage(ProfileDataPage::PAGE);
        self::assertContains(OnlineTestingDbContext::identities, $dbSources);
        self::assertContains(OnlineTestingDbContext::passkeyCredentials, $dbSources);
        self::assertSame([OnlineTestingRtContext::connections], $browser->rtSourceKeysOfPage(ProfileDataPage::PAGE));
    }

    public function testPublicLegalHistoryUsesIndexPagesAndSeparatePublicTables(): void
    {
        self::assertSame(TermsHistoryPage::class, Hilos::PAGES[TermsHistoryPage::PAGE]);
        self::assertSame(PrivacyHistoryPage::class, Hilos::PAGES[PrivacyHistoryPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[TermsHistoryPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[PrivacyHistoryPage::PAGE]);
        self::assertSame(HilosTermsHistoryTable::class, Hilos::TABLES[OnlineTestingTableContext::hilosTermsHistory]);
        self::assertSame(HilosPrivacyHistoryTable::class, Hilos::TABLES[OnlineTestingTableContext::hilosPrivacyHistory]);
        self::assertSame([OnlineTestingTableContext::hilosTermsHistory => []], Hilos::PAGE_TABLES[TermsHistoryPage::PAGE]);
        self::assertSame([OnlineTestingTableContext::hilosPrivacyHistory => []], Hilos::PAGE_TABLES[PrivacyHistoryPage::PAGE]);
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
        $manager = new ReflectionClass(OnlineTestingWorkerManager::class)->newInstanceWithoutConstructor();
        $factory = new ReflectionMethod(OnlineTestingWorkerManager::class, 'createPageSignalRouter');
        $name = new ReflectionProperty(PageSignalRouter::class, 'throttleVerdictSignal');
        $status = $factory->invoke($manager, new StatusAgent());
        $users = $factory->invoke($manager, TopologyAgentFactory::createWorker(Hilos::class, HilosAgentType::HILOS_USERS_LIBRARY, null));
        self::assertInstanceOf(PageSignalRouter::class, $status);
        self::assertInstanceOf(PageSignalRouter::class, $users);
        self::assertSame(HilosSignalConstants::STATUS_THROTTLE_VERDICT, $name->getValue($status));
        self::assertSame(HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT, $name->getValue($users));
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
        ], OnlineTestingSettingsCatalog::getCatalog()[StatusSettingsCatalog::PUBLISH_DELAY_SECONDS]);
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

        $catalog = OnlineTestingSettingsCatalog::getCatalog();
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
        self::assertSame(HilosChangeLogFeedTable::class, Hilos::TABLES[OnlineTestingTableContext::hilosChangeLogFeed]);
        self::assertSame([OnlineTestingTableContext::hilosChangeLogFeed => []], Hilos::PAGE_TABLES[ChangeLogFeedPage::PAGE]);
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
        self::assertSame(HilosChangeLogBatchesTable::class, Hilos::TABLES[OnlineTestingTableContext::hilosChangeLogBatches]);
        self::assertSame(HilosChangeLogNoisyColumnsTable::class, Hilos::TABLES[OnlineTestingTableContext::hilosChangeLogNoisyColumns]);
        self::assertSame([OnlineTestingTableContext::hilosChangeLogNoisyColumns => []], Hilos::PAGE_TABLES[ChangeLogNoisyPage::PAGE]);
        self::assertSame([OnlineTestingTableContext::hilosChangeLogBatches => []], Hilos::PAGE_TABLES[ChangeLogArchivePage::PAGE]);
        self::assertSame(HilosChangeLogTablesTable::class, Hilos::TABLES[OnlineTestingTableContext::hilosChangeLogTables]);
        self::assertSame([OnlineTestingTableContext::hilosChangeLogTables => []], Hilos::PAGE_TABLES[ChangeLogTablesPage::PAGE]);
        self::assertSame(HilosChangeLogHistoryTable::class, Hilos::TABLES[OnlineTestingTableContext::hilosChangeLogHistory]);
        self::assertSame([OnlineTestingTableContext::hilosChangeLogHistory => []], Hilos::PAGE_TABLES[ChangeLogTableHistoryPage::PAGE]);
        self::assertArrayNotHasKey(ChangeLogTablePage::PAGE, Hilos::PAGE_TABLES);
        self::assertSame([OnlineTestingTableContext::hilosChangeLogTableColumns => []],
            Hilos::PAGE_TABLES[ChangeLogTableColumnsPage::PAGE]);
        self::assertSame(HilosChangeLogTableColumnsTable::class, Hilos::TABLES[OnlineTestingTableContext::hilosChangeLogTableColumns]);
        self::assertSame(AgentType::HILOS_CHANGE_LOG, ChangeLogTableColumnsPage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame([OnlineTestingTableContext::hilosChangeLogTableTriggers => []],
            Hilos::PAGE_TABLES[ChangeLogTableTriggersPage::PAGE]);
        self::assertSame(HilosChangeLogTableTriggersTable::class, Hilos::TABLES[OnlineTestingTableContext::hilosChangeLogTableTriggers]);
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

    public function testPageRegistryIncludesTheAdminSections(): void
    {
        $this->assertSame([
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
        ], Hilos::PAGES);
    }

    /** The framework moderation feature is active with the kinds this demo supports. */
    public function testModerationIsOnWithItsRulesLibraryAndItsModerator(): void
    {
        $this->assertContains(HilosFeature::MODERATION, Hilos::featuresOf(Hilos::class));
        self::assertSame(HilosModerationKindsTable::TABLE, OnlineTestingTableContext::hilosModerationKinds);
        self::assertSame(HilosModerationKindsTable::class, Hilos::TABLES[OnlineTestingTableContext::hilosModerationKinds]);
        self::assertSame(HilosModerationRulesTable::TABLE, OnlineTestingTableContext::hilosModerationRules);
        self::assertSame(HilosModerationRulesTable::class, Hilos::TABLES[OnlineTestingTableContext::hilosModerationRules]);

        foreach ([
            ModerationPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_MODERATION,
            ModerationKindPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_MODERATION_KIND,
            ModerationKindRulesPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_MODERATION_KIND_RULES,
        ] as $page => $signal) {
            self::assertSame($page, Hilos::PAGES[$page::PAGE]);
            self::assertSame(AgentType::HILOS_INDEX, $page::SUBSCRIPTION_AGENT_TYPE);
            self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[$page::PAGE]);
            self::assertSame([BrowserConfigKey::SIGNAL => $signal], $page::BROWSER);
        }

        self::assertSame([OnlineTestingTableContext::hilosModerationKinds => []],
            Hilos::PAGE_TABLES[ModerationPage::PAGE]);
        self::assertSame([OnlineTestingTableContext::hilosModerationKinds => []],
            Hilos::PAGE_TABLES[ModerationKindPage::PAGE]);
        self::assertSame([
            OnlineTestingTableContext::hilosModerationKinds => [],
            OnlineTestingTableContext::hilosModerationRules => [],
        ], Hilos::PAGE_TABLES[ModerationKindRulesPage::PAGE]);
        self::assertSame(PageAccessLevel::ADMIN, ModerationKindPage::ACCESS_LEVEL);
        self::assertSame(PageReach::ROUTE, ModerationKindPage::REACH);
        self::assertSame([], ModerationKindPage::ACTIONS);
        self::assertSame([], ModerationKindPage::SIGNALS);
        self::assertSame([
            HilosSignalConstants::HILOS_MODERATION_RULE_ADD => HilosModerationRuleAddActionDTO::class,
            HilosSignalConstants::HILOS_MODERATION_RULE_DELETE => HilosModerationRuleDeleteActionDTO::class,
            HilosSignalConstants::HILOS_MODERATION_RULE_UPDATE => HilosModerationRuleUpdateActionDTO::class,
        ], ModerationKindRulesPage::ACTIONS);
        self::assertSame([SignalTypeConstants::AGENT_SIGNAL => [
            HilosSignalConstants::HILOS_MODERATION_RULE_WRITE_DONE => HandoverAnswerSignalData::class,
        ]], ModerationKindRulesPage::SIGNALS);

        foreach (ModerationKindRulesPage::ACTIONS as $action => $dto) {
            self::assertSame(ModerationKindRulesPage::PAGE, Hilos::getPageActionRoutes()[$action]);
            self::assertSame(AgentType::HILOS_INDEX, Hilos::getActionAgentRoutes()[$action]);
            self::assertSame($dto, Hilos::getActionDtoRoutes()[$action]);
        }
        self::assertSame(ModerationKindRulesPage::PAGE,
            Hilos::getPageSignalRoutes()[SignalTypeConstants::AGENT_SIGNAL][HilosSignalConstants::HILOS_MODERATION_RULE_WRITE_DONE]);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_MODERATION_VERDICT, Hilos::getAgentSignalRoutes());

        foreach ([
            HilosAgentType::HILOS_MODERATION_RULES_LIBRARY => [
                ModerationRulesLibraryAgent::class,
                ModerationRulesLibraryAgentDaemon::class,
            ],
            HilosAgentType::HILOS_MODERATOR => [ModerationAgent::class, ModerationAgentDaemon::class],
        ] as $agentType => [$workerClass, $daemonClass]) {
            $entry = Hilos::AGENTS[$agentType];
            self::assertSame($workerClass, AgentRegistry::workerClass($entry));
            self::assertSame($daemonClass, AgentRegistry::daemonClass($entry));
            self::assertSame(AgentScope::CLUSTER, AgentRegistry::scope($entry));
            self::assertSame(AgentPlacement::POLICY, AgentRegistry::placement($entry));
            self::assertFalse(AgentRegistry::requiresIndex($entry));
        }
        self::assertTrue((new ModerationRulesLibraryAgentDaemon())->requiresMonopolisticProcess());
        self::assertTrue((new ModerationAgentDaemon())->requiresMonopolisticProcess());

        $catalog = OnlineTestingSettingsCatalog::getCatalog();
        foreach (ModerationSettingsCatalog::getCatalog() as $key => $settingEntry) {
            self::assertSame($settingEntry, $catalog[$key]);
        }
        self::assertSame(ModerationKindDirectory::class, Hilos::moderationKindDirectoryClass());
        $kinds = Hilos::moderationKinds();
        self::assertSame([ModerationKindKey::PROFILE_NAME], array_keys($kinds));
        self::assertSame(ModerationInput::TEXT, $kinds[ModerationKindKey::PROFILE_NAME]->input);
        self::assertSame(HilosAgentType::HILOS_USERS_LIBRARY, $kinds[ModerationKindKey::PROFILE_NAME]->verdictTo);

        $requirements = (new FeatureRegistry())->definition(HilosFeature::MODERATION)->requirements();
        self::assertSame([HilosAgentType::HILOS_MODERATOR], $requirements->requiredAgents);
        self::assertSame([HilosAgentType::HILOS_MODERATION_RULES_LIBRARY, HilosAgentType::HILOS_SETTINGS_LIBRARY],
            $requirements->requiredSharedAgents);
        self::assertSame([ModerationSettingsCatalog::class], $requirements->requiredCatalogFragments);
        self::assertSame(['hilos_moderation_rule', 'hilos_llm_provider_key'], $requirements->requiredDbTables);
        $previousRt = Hilos::$rt;
        try {
            Hilos::$rt = new OnlineTestingRtContext();
            $registry = new FeatureRegistry();
            Hilos::$rt->mountFeatureRuntime(array_map($registry->definition(...), Hilos::features()));
            Hilos::$rt->configure();
            Hilos::$rt->assertFeatureRuntimeIntact();
            self::assertInstanceOf(HilosModerationChecks::class, Hilos::$rt->hilosModerationChecks);
        } finally {
            Hilos::$rt = $previousRt;
        }
    }

    /** The Overview binds no verifier window, Circle owns it with its mutations, and Words binds the words table without actions. */
    public function testMaintenanceCircleUsesTheIndexAgentAndTheOverviewBindsNoTable(): void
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
            [OnlineTestingTableContext::hilosVerifierCircle => []],
            Hilos::PAGE_TABLES[MaintenanceCirclePage::PAGE],
        );
        $this->assertSame(
            [OnlineTestingTableContext::hilosMaintenanceWords => []],
            Hilos::PAGE_TABLES[MaintenanceWordsPage::PAGE],
        );
        $this->assertSame(
            [OnlineTestingTableContext::hilosMaintenanceNodes => []],
            Hilos::PAGE_TABLES[MaintenanceNodesPage::PAGE],
        );
        $this->assertArrayNotHasKey(MaintenancePage::PAGE, Hilos::PAGE_TABLES);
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

    public function testIntegrationsPagesUseTheIndexAgentAndServiceKeysTable(): void
    {
        foreach ([IntegrationsPage::class, IntegrationsSecretsPage::class] as $page) {
            self::assertSame($page, Hilos::PAGES[$page::PAGE]);
            self::assertSame(AgentType::HILOS_INDEX, $page::SUBSCRIPTION_AGENT_TYPE);
            self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[$page::PAGE]);
        }

        self::assertSame(
            HilosIntegrationsServiceKeysTable::class,
            Hilos::TABLES[OnlineTestingTableContext::hilosIntegrationsServiceKeys],
        );
        self::assertSame(
            [OnlineTestingTableContext::hilosIntegrationsServiceKeys => []],
            Hilos::PAGE_TABLES[IntegrationsSecretsPage::PAGE],
        );
        self::assertArrayNotHasKey(IntegrationsPage::PAGE, Hilos::PAGE_TABLES);
    }

    public function testComputedPageRoutesCoverEveryRegisteredPage(): void
    {
        $this->assertSame(array_keys(Hilos::PAGES), array_keys(Hilos::getPageRoutes()));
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

    public function testAgentRegistryIncludesTheAdminSectionsAndTheClusterProbes(): void
    {
        $this->assertSame([
            AgentType::HILOS_CHANGE_LOG,
            AgentType::HILOS_CHANGE_LOG_ARCHIVER,
            AgentType::ONLINE_TESTING,
            AgentType::HILOS_INDEX,
            AgentType::HILOS_ANALYTICS,
            HilosAgentType::HILOS_ANALYTICS_JOURNAL,
            HilosAgentType::HILOS_ANALYTICS_WRITER,
            HilosAgentType::HILOS_ANALYTICS_VISITS,
            AgentType::HILOS_DAEMON,
            AgentType::HILOS_LOGS,
            HilosAgentType::HILOS_DATA_EXPORT,
            HilosAgentType::HILOS_SESSIONS_LIBRARY,
            AgentType::HILOS_NOTIFICATIONS_LIBRARY,
            HilosAgentType::HILOS_SETTINGS_LIBRARY,
            HilosAgentType::HILOS_I18N_LIBRARY,
            HilosAgentType::HILOS_CONTACTS_LIBRARY,
            HilosAgentType::HILOS_USER,
            HilosAgentType::HILOS_USERS_LIBRARY,
            HilosAgentType::HILOS_MAIL,
            HilosAgentType::HILOS_LOG_STORE,
            HilosAgentType::HILOS_LOG_CARRIER,
            HilosAgentType::HILOS_DAEMON_NODE,
            HilosAgentType::HILOS_DAEMON_COLLECTOR,
            HilosAgentType::HILOS_STATUS,
            HilosAgentType::HILOS_LOG_AGGREGATOR,
            HilosAgentType::HILOS_AUTH_THROTTLE,
            HilosAgentType::HILOS_MODERATOR,
            HilosAgentType::HILOS_MODERATION_RULES_LIBRARY,
            HilosAgentType::HILOS_PROBE_FLEET,
            HilosAgentType::HILOS_PROBE_DB,
        ], array_keys(Hilos::AGENTS));
    }

    public function testProjectAgentRoutes(): void
    {
        require_once InstalledVersions::getInstallPath('anlide/hilos') . '/framework/tests/Unit/ProjectAgentRoutes.php';

        ProjectAgentRoutes::assertMatches(Hilos::class, 'Demo\\OnlineTesting\\', [
            'signals' => [
                HilosSignalConstants::HILOS_SESSION_STATE => [AgentType::ONLINE_TESTING, SessionStateSignalData::class],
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
        foreach ([HilosAgentType::HILOS_PROBE_FLEET, HilosAgentType::HILOS_PROBE_DB] as $agentType) {
            $this->assertSame(ClusterProbe::AGENTS[$agentType], Hilos::AGENTS[$agentType], "{$agentType} is listed as the framework wrote it");
        }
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

        $this->assertSame(HilosI18nLanguageLocalesTable::class, Hilos::TABLES[OnlineTestingTableContext::hilosI18nLanguageLocales]);
        $this->assertSame([OnlineTestingTableContext::hilosI18nLanguageLocales => []], Hilos::PAGE_TABLES[LanguageLocalesPage::PAGE]);
        $this->assertSame(HilosI18nLanguagesTable::class, Hilos::TABLES[OnlineTestingTableContext::hilosI18nLanguages]);
        $this->assertSame([OnlineTestingTableContext::hilosI18nLanguages => []], Hilos::PAGE_TABLES[LanguagesListPage::PAGE]);
        $this->assertSame(HilosI18nCountriesTable::class, Hilos::TABLES[OnlineTestingTableContext::hilosI18nCountries]);
        $this->assertSame([OnlineTestingTableContext::hilosI18nCountries => []], Hilos::PAGE_TABLES[CountriesListPage::PAGE]);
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
        $this->assertSame(AgentType::ONLINE_TESTING, MainPage::SUBSCRIPTION_AGENT_TYPE);
        $entry = Hilos::AGENTS[AgentType::ONLINE_TESTING];
        $this->assertSame(OnlineTestingAgent::class, AgentRegistry::workerClass($entry));
        $this->assertSame(OnlineTestingAgentDaemon::class, AgentRegistry::daemonClass($entry));
        $this->assertFalse(AgentRegistry::requiresIndex($entry));
        $this->assertTrue((new OnlineTestingAgentDaemon())->requiresMonopolisticProcess());
    }

    public function testHilosPagesAreOwnedByTheIndexAgent(): void
    {
        $hilosPages = [
            DashboardPage::class,
            SettingsPage::class,
            CommunicationsPage::class,
            CommunicationsChannelPage::class,
            CommunicationsChannelConfigurationPage::class,
            CommunicationsChannelFramePage::class,
            CommunicationsDeliveriesPage::class,
            MaintenancePage::class,
            MaintenanceCirclePage::class,
            MaintenanceWordsPage::class,
            UsersPage::class,
            UserPage::class,
            AboutPage::class,
            PublicContactsPage::class,
            ContactsPage::class,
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
        // server-driven data. The admin tables and notification group belong to their features.
        //
        // The one frame the worker is addressed by is not its surface but the seam the sessions
        // moved behind (HIL-710): the library says what a session became, and this agent updates
        // the connection rows that belong to the project. The sweep frame is not declared, so the
        // library does not send it.
        $this->assertSame([], MainPage::ACTIONS);
        $this->assertSame([], MainPage::SIGNALS);
    }

    public function testSignInIsActivatedOnTheFrameworkLibrary(): void
    {
        // Sign-in is an activation, not a build (HIL-623): the demo declares the two features
        // and registers the framework library pairs. The preference actions below retain
        // point checks for their framework owner and typed payloads.
        $this->assertSame([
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

    public function testSettingsAndUsersAdminFeaturesAreActivated(): void
    {
        $this->assertSame([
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
        ], Hilos::TABLES);
        $this->assertSame(
            [HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::class],
            Hilos::BROWSER_TABLES,
        );
        $this->assertSame([
            ModerationPage::PAGE,
            ModerationKindPage::PAGE,
            ModerationKindRulesPage::PAGE,
            TermsHistoryPage::PAGE,
            PrivacyHistoryPage::PAGE,
            BrowserSessionsPage::PAGE,
            BrowserSessionPage::PAGE,
            PeoplePage::PAGE,
            PersonPage::PAGE,
            ChangeLogFeedPage::PAGE,
            ChangeLogTablesPage::PAGE,
            ChangeLogNoisyPage::PAGE,
            ChangeLogArchivePage::PAGE,
            ChangeLogTableHistoryPage::PAGE,
            ChangeLogTableColumnsPage::PAGE,
            ChangeLogTableTriggersPage::PAGE,
            SettingsPage::PAGE,
            AppearancePage::PAGE,
            MaintenanceCirclePage::PAGE,
            MaintenanceWordsPage::PAGE,
            MaintenanceNodesPage::PAGE,
            LogsOverviewPage::PAGE,
            LogsKeysPage::PAGE,
            LogsRotationsPage::PAGE,
            LogsWorkersPage::PAGE,
            DaemonCronPage::PAGE,
            DaemonWorkersPage::PAGE,
            DaemonEnvPage::PAGE,
            DaemonEnvOrphansPage::PAGE,
            DaemonPlacementPage::PAGE,
            DaemonAgentsPage::PAGE,
            DaemonEnvMismatchPage::PAGE,
            DaemonHttpServerPage::PAGE,
            CommunicationsPage::PAGE,
            CommunicationsChannelConfigurationPage::PAGE,
            CommunicationsDeliveriesPage::PAGE,
            IntegrationsSecretsPage::PAGE,
            UsersPage::PAGE,
            UserPage::PAGE,
            LanguagesListPage::PAGE,
            CountriesListPage::PAGE,
            LanguageNamesPage::PAGE,
            LanguageLocalesPage::PAGE,
            CountryNamesPage::PAGE,
            StatusComponentsPage::PAGE,
            StatusSubscribersPage::PAGE,
            StatusWorksPage::PAGE,
            StatusHistoryPage::PAGE,
        ], array_keys(Hilos::PAGE_TABLES));
        $this->assertSame([OnlineTestingTableContext::settings => []], Hilos::PAGE_TABLES[SettingsPage::PAGE]);
        $this->assertSame([OnlineTestingTableContext::hilosUsers => []], Hilos::PAGE_TABLES[UsersPage::PAGE]);
        $this->assertSame([
            HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::BINDING,
        ], Hilos::PAGE_TABLES[UserPage::PAGE]);
        $this->assertSame(OnlineTestingDbContext::users, UserPage::READS_DB[0]);

        $settingsLibrary = Hilos::AGENTS[HilosAgentType::HILOS_SETTINGS_LIBRARY];
        $this->assertSame(SettingsLibraryAgent::class, AgentRegistry::workerClass($settingsLibrary));
        $this->assertSame(SettingsLibraryAgentDaemon::class, AgentRegistry::daemonClass($settingsLibrary));
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement($settingsLibrary));
        $catalog = OnlineTestingSettingsCatalog::getCatalog();
        foreach ([
            SettingsCatalogConstants::STUB_KEY_EXAMPLE_STRING,
            SettingsCatalogConstants::STUB_KEY_EXAMPLE_INTEGER,
            SettingsCatalogConstants::STUB_KEY_EXAMPLE_BOOLEAN,
        ] as $key) {
            $this->assertArrayHasKey($key, $catalog);
        }
        $this->assertSame([], array_diff_key(LogSettingsCatalog::getCatalog(), $catalog));
        foreach (ThemeSettingsCatalog::KEYS as $key) {
            $this->assertSame(ThemeSettingsCatalog::getCatalog()[$key], $catalog[$key]);
        }
        $this->assertSame(UserPage::PAGE, Hilos::getPageActionRoutes()[HilosSignalConstants::HILOS_USER_UPDATE]);
    }

    /** Appearance reuses the index agent; its actions, answer and admin level come from the framework page. */
    public function testAppearanceAdminFeatureIsActivated(): void
    {
        $this->assertSame(AppearancePage::class, Hilos::PAGES[AppearancePage::PAGE]);
        $this->assertSame(AgentType::HILOS_INDEX, AppearancePage::SUBSCRIPTION_AGENT_TYPE);
        $this->assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[AppearancePage::PAGE]);
        $this->assertSame(PageAccessLevel::ADMIN, AppearancePage::ACCESS_LEVEL);
        $this->assertSame(
            HilosPageConstants::HILOS_APPEARANCE,
            Hilos::getPageActionRoutes()[HilosSignalConstants::APPEARANCE_THEME_SWITCHING_SET],
        );
        $this->assertSame(
            HilosPageConstants::HILOS_APPEARANCE,
            Hilos::getPageActionRoutes()[HilosSignalConstants::APPEARANCE_DEFAULT_THEME_SET],
        );
        $this->assertSame(
            AgentType::HILOS_INDEX,
            Hilos::getActionAgentRoutes()[HilosSignalConstants::APPEARANCE_THEME_SWITCHING_SET],
        );
        $this->assertSame(
            AgentType::HILOS_INDEX,
            Hilos::getActionAgentRoutes()[HilosSignalConstants::APPEARANCE_DEFAULT_THEME_SET],
        );
        $this->assertSame(
            HilosAppearanceThemeSwitchingSetActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::APPEARANCE_THEME_SWITCHING_SET],
        );
        $this->assertSame(
            HilosAppearanceDefaultThemeSetActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::APPEARANCE_DEFAULT_THEME_SET],
        );
        $this->assertSame(
            HilosPageConstants::HILOS_APPEARANCE,
            Hilos::getPageSignalRoutes()[SignalTypeConstants::AGENT_SIGNAL]
                [HilosSignalConstants::HILOS_APPEARANCE_SETTING_WRITE_DONE],
        );
        $this->assertSame(
            HandoverAnswerSignalData::class,
            Hilos::getPageSignalDtoRoutes()[SignalTypeConstants::AGENT_SIGNAL]
                [HilosSignalConstants::HILOS_APPEARANCE_SETTING_WRITE_DONE],
        );
        $this->assertSame(
            AgentType::HILOS_INDEX,
            Hilos::getPageSignalAgentRoutes()[SignalTypeConstants::AGENT_SIGNAL]
                [HilosSignalConstants::HILOS_APPEARANCE_SETTING_WRITE_DONE],
        );
        $this->assertSame(
            HilosAppearanceSettingsTable::class,
            Hilos::TABLES[OnlineTestingTableContext::hilosAppearanceSettings],
        );
        $this->assertSame(
            [OnlineTestingTableContext::hilosAppearanceSettings => []],
            Hilos::PAGE_TABLES[AppearancePage::PAGE],
        );
    }

    /** Maintenance has no feature switch; its page and verifier table activate it, and the Overview binds no table. */
    public function testMaintenanceSectionIsActivated(): void
    {
        $this->assertSame(MaintenancePage::class, Hilos::PAGES[MaintenancePage::PAGE]);
        $this->assertSame(AgentType::HILOS_INDEX, MaintenancePage::SUBSCRIPTION_AGENT_TYPE);
        $this->assertSame(HilosMaintenanceNodesTable::class, Hilos::TABLES[OnlineTestingTableContext::hilosMaintenanceNodes]);
        $this->assertArrayNotHasKey(MaintenancePage::PAGE, Hilos::PAGE_TABLES);
        $this->assertSame(
            [OnlineTestingTableContext::hilosMaintenanceWords => []],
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
        $this->assertSame(DaemonEnvOrphansPage::class, Hilos::PAGES[DaemonEnvOrphansPage::PAGE]);
        $this->assertSame(HilosAgentType::HILOS_DAEMON_NODE, Hilos::getPageRoutes()[DaemonEnvOrphansPage::PAGE]);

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

    /** The project opts the complete Logs owner entry into the shared head. */
    public function testLogsCatalogAdoptsTheSharedHeadWithACompleteEntry(): void
    {
        Hilos::initBrowser();
        try {
            self::assertSame(PageCatalog::class, Hilos::getPageCatalogClass());
        } finally {
            Hilos::resetBrowser();
        }
        self::assertSame(
            array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_LOGS],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ),
            PageCatalog::pages()[HilosPageConstants::HILOS_LOGS],
        );
    }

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
        $this->assertSame($logPages, array_intersect_key(Hilos::PAGES, $logPages));
        foreach ($logPages as $page) {
            $this->assertSame(AgentType::HILOS_LOGS, $page::SUBSCRIPTION_AGENT_TYPE);
        }
        $this->assertSame(DemoHilosLogsAgent::class, AgentRegistry::workerClass(Hilos::AGENTS[AgentType::HILOS_LOGS]));
        $this->assertSame(DemoHilosLogsAgentDaemon::class, AgentRegistry::daemonClass(Hilos::AGENTS[AgentType::HILOS_LOGS]));
        $this->assertTrue((new DemoHilosLogsAgentDaemon())->requiresMonopolisticProcess());
        $this->assertSame(AgentScope::NODE, AgentRegistry::scope(Hilos::AGENTS[HilosAgentType::HILOS_LOG_STORE]));
        $this->assertSame(AgentScope::NODE, AgentRegistry::scope(Hilos::AGENTS[HilosAgentType::HILOS_LOG_CARRIER]));
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement(Hilos::AGENTS[HilosAgentType::HILOS_LOG_AGGREGATOR]));
        $this->assertSame(LogStoreAgent::class, AgentRegistry::workerClass(Hilos::AGENTS[HilosAgentType::HILOS_LOG_STORE]));
        $this->assertSame(LogCarrierAgent::class, AgentRegistry::workerClass(Hilos::AGENTS[HilosAgentType::HILOS_LOG_CARRIER]));
        $this->assertSame(LogAggregatorAgent::class, AgentRegistry::workerClass(Hilos::AGENTS[HilosAgentType::HILOS_LOG_AGGREGATOR]));
        $this->assertSame([OnlineTestingTableContext::hilosLogNodes => []], Hilos::PAGE_TABLES[LogsOverviewPage::PAGE]);
        $this->assertSame(HilosLogNodesTable::class, Hilos::TABLES[OnlineTestingTableContext::hilosLogNodes]);
        $this->assertSame([OnlineTestingTableContext::hilosLogKeys => []], Hilos::PAGE_TABLES[LogsKeysPage::PAGE]);
        $this->assertSame([OnlineTestingTableContext::hilosLogRotations => []], Hilos::PAGE_TABLES[LogsRotationsPage::PAGE]);
        $this->assertSame([OnlineTestingTableContext::hilosLogWorkers => []], Hilos::PAGE_TABLES[LogsWorkersPage::PAGE]);
        $this->assertSame([OnlineTestingTableContext::hilosDaemonCron => []], Hilos::PAGE_TABLES[DaemonCronPage::PAGE]);
        $this->assertSame([OnlineTestingTableContext::hilosDaemonWorkers => []], Hilos::PAGE_TABLES[DaemonWorkersPage::PAGE]);
        $this->assertSame([
            OnlineTestingTableContext::hilosDaemonEnvKeys => [],
        ], Hilos::PAGE_TABLES[DaemonEnvPage::PAGE]);
        $this->assertSame([
            OnlineTestingTableContext::hilosDaemonEnvOrphans => [],
        ], Hilos::PAGE_TABLES[DaemonEnvOrphansPage::PAGE]);
        $this->assertSame(
            [OnlineTestingTableContext::hilosDaemonPlacement => []],
            Hilos::PAGE_TABLES[DaemonPlacementPage::PAGE],
        );
        $this->assertSame([OnlineTestingTableContext::hilosDaemonAgents => []], Hilos::PAGE_TABLES[DaemonAgentsPage::PAGE]);
        $this->assertSame([
            OnlineTestingTableContext::hilosDaemonEnvMismatch => [],
        ], Hilos::PAGE_TABLES[DaemonEnvMismatchPage::PAGE]);
        $this->assertSame(
            [OnlineTestingTableContext::hilosDaemonHttpRoutes => []],
            Hilos::PAGE_TABLES[DaemonHttpServerPage::PAGE],
        );
    }

    public function testNotificationsAreActivated(): void
    {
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
    }

    public function testCommunicationsAdminFeatureIsActivated(): void
    {
        $this->assertContains(HilosFeature::NOTIFICATION_DELIVERY, Hilos::features());
        $this->assertSame(CommunicationsPage::class, Hilos::PAGES[CommunicationsPage::PAGE]);
        $this->assertSame(CommunicationsChannelPage::class, Hilos::PAGES[CommunicationsChannelPage::PAGE]);
        $this->assertSame(CommunicationsChannelConfigurationPage::class, Hilos::PAGES[CommunicationsChannelConfigurationPage::PAGE]);
        $this->assertSame(CommunicationsDeliveriesPage::class, Hilos::PAGES[CommunicationsDeliveriesPage::PAGE]);
        $this->assertArrayNotHasKey(CommunicationsChannelPage::PAGE, Hilos::PAGE_TABLES);
        $this->assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[CommunicationsChannelConfigurationPage::PAGE]);
        $this->assertSame(HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION,
            CommunicationsChannelConfigurationPage::BROWSER[BrowserConfigKey::SIGNAL]);
        $this->assertSame([], CommunicationsChannelConfigurationPage::ACTIONS);
        $this->assertSame([], CommunicationsChannelConfigurationPage::SIGNALS);
        $this->assertSame(ProfileNotificationsPage::class, Hilos::PAGES[ProfileNotificationsPage::PAGE]);

        $this->assertSame(AgentType::HILOS_INDEX, CommunicationsPage::SUBSCRIPTION_AGENT_TYPE);
        $this->assertSame(AgentType::HILOS_INDEX, CommunicationsChannelPage::SUBSCRIPTION_AGENT_TYPE);
        $this->assertSame(AgentType::HILOS_INDEX, CommunicationsChannelConfigurationPage::SUBSCRIPTION_AGENT_TYPE);
        $this->assertSame(AgentType::HILOS_INDEX, CommunicationsDeliveriesPage::SUBSCRIPTION_AGENT_TYPE);
        $this->assertSame(HilosAgentType::HILOS_USER, ProfileNotificationsPage::SUBSCRIPTION_AGENT_TYPE);

        $this->assertSame(
            [OnlineTestingTableContext::hilosCommunicationsChannels => []],
            Hilos::PAGE_TABLES[CommunicationsPage::PAGE],
        );
        $this->assertSame(
            [OnlineTestingTableContext::hilosCommunicationsChannelFields => []],
            Hilos::PAGE_TABLES[CommunicationsChannelConfigurationPage::PAGE],
        );
        $this->assertSame(
            [OnlineTestingTableContext::hilosNotificationDeliveries => []],
            Hilos::PAGE_TABLES[CommunicationsDeliveriesPage::PAGE],
        );

        $this->assertSame(
            HilosChannelSettingUpdateActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::COMMUNICATIONS_CHANNEL_SET],
        );
        $this->assertSame(
            HilosChannelSettingResetActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::COMMUNICATIONS_CHANNEL_RESET],
        );
        $this->assertSame(
            HilosChannelTestActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::COMMUNICATIONS_CHANNEL_TEST],
        );
        $this->assertSame(
            HilosDeliveryRetryActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::COMMUNICATIONS_DELIVERY_RETRY],
        );

        $this->assertSame(
            HandoverAnswerSignalData::class,
            Hilos::getPageSignalDtoRoutes()[SignalTypeConstants::AGENT_SIGNAL]
                [HilosSignalConstants::HILOS_CHANNEL_SETTING_WRITE_DONE],
        );
        $this->assertSame(
            HandoverAnswerSignalData::class,
            Hilos::getPageSignalDtoRoutes()[SignalTypeConstants::AGENT_SIGNAL]
                [HilosSignalConstants::HILOS_DELIVERY_RETRY_DONE],
        );

        foreach ([
            HilosSignalConstants::COMMUNICATIONS_CHANNEL_SET,
            HilosSignalConstants::COMMUNICATIONS_CHANNEL_RESET,
            HilosSignalConstants::COMMUNICATIONS_CHANNEL_TEST,
        ] as $action) {
            $this->assertSame(CommunicationsChannelPage::PAGE, Hilos::getPageActionRoutes()[$action]);
            $this->assertSame(AgentType::HILOS_INDEX, Hilos::getActionAgentRoutes()[$action]);
        }
        $this->assertSame(
            CommunicationsChannelPage::PAGE,
            Hilos::getPageSignalRoutes()[SignalTypeConstants::AGENT_SIGNAL]
                [HilosSignalConstants::HILOS_CHANNEL_SETTING_WRITE_DONE],
        );

        $catalog = OnlineTestingSettingsCatalog::getCatalog();
        $emailKey = DeliveryChannelSettings::enabledKey(MailDeliveryChannel::NAME);
        $this->assertArrayHasKey($emailKey, $catalog);
        $this->assertTrue($catalog[$emailKey][SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE]);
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
            Hilos::TABLES[OnlineTestingTableContext::hilosAnalyticsActions],
        );
        $this->assertSame(
            HilosAnalyticsBrowserSessionsTable::class,
            Hilos::TABLES[OnlineTestingTableContext::hilosAnalyticsBrowserSessions],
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
        self::assertSame([OnlineTestingTableContext::hilosAnalyticsActions => []], Hilos::PAGE_TABLES[BrowserSessionPage::PAGE]);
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
            OnlineTestingTableContext::hilosAnalyticsBrowserSessionList,
        );
        self::assertSame(
            HilosAnalyticsBrowserSessionListTable::class,
            Hilos::TABLES[OnlineTestingTableContext::hilosAnalyticsBrowserSessionList],
        );
        self::assertSame(
            [OnlineTestingTableContext::hilosAnalyticsBrowserSessionList => []],
            Hilos::PAGE_TABLES[BrowserSessionsPage::PAGE],
        );
        self::assertSame(
            [OnlineTestingTableContext::hilosAnalyticsBrowserSessions => []],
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
        self::assertSame(HilosAnalyticsPeopleTable::TABLE, OnlineTestingTableContext::hilosAnalyticsPeople);
        self::assertSame(
            HilosAnalyticsPeopleTable::class,
            Hilos::TABLES[OnlineTestingTableContext::hilosAnalyticsPeople],
        );
        self::assertSame([
            OnlineTestingTableContext::hilosAnalyticsPeople => [],
        ], Hilos::PAGE_TABLES[PeoplePage::PAGE]);
    }

    /** The person's sessions page uses the Analytics owner and its existing sessions table. */
    public function testAnalyticsPersonPageIsWired(): void
    {
        self::assertSame(PersonPage::class, Hilos::PAGES[PersonPage::PAGE]);
        self::assertSame(AgentType::HILOS_ANALYTICS, Hilos::getPageRoutes()[PersonPage::PAGE]);
        self::assertSame([OnlineTestingTableContext::hilosAnalyticsBrowserSessions => []], Hilos::PAGE_TABLES[PersonPage::PAGE]);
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
            OnlineTestingRtContext::class,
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
        $databaseMetadata = [];
        foreach (['configurations', 'databaseBindings'] as $property) {
            $databaseMetadata[$property] = new ReflectionProperty(Database::class, $property)->getValue();
        }
        try {
            // The mounted journal chains need physical schema identities; configuration alone opens no connection.
            Database::configure(database: 'topology_unit');
            Database::configure(index: 1, database: ChangeLogDatabase::configuredName());
            Hilos::$db = new OnlineTestingDbContext();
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
