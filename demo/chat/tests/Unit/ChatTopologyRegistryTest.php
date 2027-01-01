<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Unit;

use Composer\InstalledVersions;
use Hilos\Tests\Fixtures\DatabaseFixtureScope;
use Hilos\Users\DTO\UserIdentityAddDoneSignalData;
use Hilos\Users\DTO\UserIdentityAddSignalData;
use Demo\Chat\Constants\ChatCommandConstants;
use Demo\Chat\CLI\DTO\BotAnswerNowCommandData;
use Demo\Chat\CLI\DTO\BotExtrasCreateCommandData;
use Demo\Chat\CLI\DTO\BotExtrasDeleteCommandData;
use Demo\Chat\CLI\DTO\SendPauseEndCommandData;
use Demo\Chat\CLI\DTO\SubmissionObserveCommandData;
use Demo\Chat\Core\Router\DTO\UserRenameFeedLinkSignalData;
use Demo\Chat\Core\Router\DTO\UserRenameFeedUnlinkSignalData;
use Demo\Chat\Core\Router\DTO\UserRenameFeedUnlinkedSignalData;
use Hilos\Auth\AccountOperation\DTO\AccountOperationAskSignalData;

use Demo\Chat\Pages\Hilos\LicenseDependenciesPage;
use Demo\Chat\Core\Daemon\ChatWorkerManager;
use Demo\Chat\Pages\Hilos\TermsHistoryPage;
use Demo\Chat\Pages\Hilos\PrivacyHistoryPage;
use Hilos\Tables\Legal\HilosTermsHistoryTable;
use Hilos\Tables\Legal\HilosPrivacyHistoryTable;
use Hilos\Core\Page\PageSignalRouter;
use ReflectionMethod;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Runtime\State\Item\HilosProfileNameChange;
use Demo\Chat\Pages\Hilos\Maintenance\MaintenanceCirclePage;
use Demo\Chat\Pages\Hilos\Maintenance\MaintenanceNodesPage;
use Demo\Chat\Pages\Hilos\Maintenance\MaintenanceWordsPage;
use Demo\Chat\Pages\Hilos\Maintenance\MaintenancePage;
use Hilos\Pages\Maintenance\DTO\MaintenancePassActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceRestoreCloseActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceRestoreOpenActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceRestorePassActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceDisableActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceEnableActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceCircleRemoveActionDTO;
use Hilos\Pages\Maintenance\DTO\MaintenanceCircleAddActionDTO;

use Demo\Chat\Pages\Hilos\Analytics\BrowserSessionPage;
use Demo\Chat\Pages\Hilos\Analytics\PersonPage;
use Demo\Chat\Pages\Hilos\Analytics\BrowserSessionsPage;
use Demo\Chat\Pages\Hilos\Analytics\PeoplePage;
use Demo\Chat\Pages\Hilos\AnalyticsPage;

use Demo\Chat\Agents\Hilos\DemoHilosLegalAgent;
use Demo\Chat\Agents\Hilos\DemoHilosDaemonAgent;
use Demo\Chat\Core\Agent\Daemon\Hilos\DemoHilosDaemonAgentDaemon;
use Demo\Chat\Core\Agent\Daemon\Hilos\DemoHilosLegalAgentDaemon;
use Demo\Chat\Pages\Hilos\Daemon\DaemonAgentsPage;
use Demo\Chat\Browser\ChatBrowserRef;
use Demo\Chat\Browser\Data\UserMergeBrowserData;
use Demo\Chat\Browser\Data\UserPhotoBrowserData;
use Demo\Chat\Browser\Data\UserPresenceBrowserData;
use Demo\Chat\Pages\DTO\UserPageSubscribeParams;
use Demo\Chat\Pages\UserPage as ChatUserPage;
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
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogArchivePage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogDashboardPage;
use Demo\Chat\Pages\Hilos\Logs\LogsOverviewPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogFeedPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogNoisyPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTablePage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTableColumnsPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTableTriggersPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTableHistoryPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTablesPage;
use Demo\Chat\Pages\Hilos\Moderation\ModerationPage;
use Demo\Chat\Pages\Hilos\Moderation\ModerationKindPage;
use Demo\Chat\Pages\Hilos\Moderation\ModerationKindRulesPage;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogBatchReturnActionDTO;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogBatchSendBackActionDTO;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogEntryReadActionDTO;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogReceiptReadActionDTO;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogRetentionSetActionDTO;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeyResetActionDTO;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeyResetInfoActionDTO;
use Demo\Chat\Agents\Hilos\DemoHilosChangeLogAgent;
use Demo\Chat\Agents\Hilos\DemoHilosChangeLogArchiverAgent;
use Demo\Chat\Core\Agent\Daemon\Hilos\DemoHilosChangeLogAgentDaemon;
use Demo\Chat\Core\Agent\Daemon\Hilos\DemoHilosChangeLogArchiverAgentDaemon;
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
use Demo\Chat\Pages\Hilos\AppearancePage;
use Hilos\Tables\Logs\HilosLogNodesTable;
use Hilos\Tables\Analytics\HilosAnalyticsActionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionListTable;
use Hilos\Tables\Analytics\HilosAnalyticsPeopleTable;
use Hilos\Tables\Legal\HilosLegalDocumentSetTable;
use Hilos\Tables\Legal\HilosLegalDocumentDeviationsTable;
use Hilos\Tables\Appearance\HilosAppearanceSettingsTable;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Pages\Appearance\DTO\HilosAppearanceDefaultThemeSetActionDTO;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Demo\Chat\Database\Settings\SettingsCatalog;
use Hilos\Legal\Export\LegalAcceptancesExportHttp;
use Hilos\Legal\LegalSettings;
use Hilos\Legal\LegalSettingsCatalog;
use Hilos\Theme\ThemeSettingsCatalog;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Notification\Delivery\DeliveryChannelSettings;

use Hilos\DataExport\DataExportHttp;
use Hilos\DataExport\DataExportAgentDaemon;
use Demo\Chat\Agents\Hilos\DataExportAgent;
use Closure;
use Demo\Chat\Agents\BotAgent;
use Demo\Chat\Agents\ChatContextAnalyzerAgent;
use Demo\Chat\Agents\Hilos\UserAgent;
use Demo\Chat\Core\Agent\Daemon\Hilos\UserAgentDaemon;
use Demo\Chat\Browser\ChatBrowserContext;
use Demo\Chat\CLI\ChatCliManager;
use Demo\Chat\Constants\AgentType;
use Demo\Chat\Constants\ChatSignalConstants;
use Demo\Chat\Constants\PageConstants;
use Demo\Chat\Core\Agent\Daemon\BotAgentDaemon;
use Demo\Chat\Core\Router\DTO\BotAgentSignalData;
use Demo\Chat\Core\Router\DTO\BotMessageSignalData;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Database\Pages\PageCatalog;
use Demo\Chat\Groups\Hilos\StringsGroup;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\Hilos\Status\StatusPage;
use Demo\Chat\Pages\Hilos\Status\StatusComponentsPage;
use Demo\Chat\Pages\Hilos\Status\StatusSubscribersPage;
use Demo\Chat\Pages\Hilos\Status\StatusWorksPage;
use Demo\Chat\Pages\Hilos\Status\StatusHistoryPage;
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
use Hilos\Tables\ProtectedMode\HilosMaintenanceNodesTable;
use Hilos\Tables\ProtectedMode\HilosMaintenanceWordsTable;
use Demo\Chat\Moderation\ChatModerationKindDirectory;
use Demo\Chat\Moderation\ChatModerationKindKey;
use Demo\Chat\Pages\Hilos\Communications\CommunicationsChannelConfigurationPage;
use Demo\Chat\Pages\Hilos\Communications\CommunicationsChannelFramePage;
use Demo\Chat\Pages\Hilos\Communications\CommunicationsChannelPage;
use Demo\Chat\Pages\Hilos\Communications\CommunicationsDeliveriesPage;
use Demo\Chat\Pages\Hilos\Communications\CommunicationsPage;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Demo\Chat\Tables\ChatTableContext;
use Hilos\Database\Pages\HilosPageCatalog;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Tables\Daemon\HilosDaemonCronTable;
use Hilos\Tables\Daemon\HilosDaemonWorkersTable;
use Hilos\Tables\Daemon\HilosDaemonEnvKeysTable;
use Hilos\Tables\Daemon\HilosDaemonEnvOrphansTable;
use Hilos\Tables\Daemon\HilosDaemonAgentsTable;
use Hilos\Tables\Daemon\HilosDaemonEnvMismatchTable;
use Hilos\Tables\Daemon\HilosDaemonHttpRoutesTable;
use Hilos\Tables\Daemon\HilosDaemonPlacementTable;
use Hilos\Tables\ChangeLog\HilosChangeLogFeedTable;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTableColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTableTriggersTable;
use Hilos\Tables\ChangeLog\HilosChangeLogBatchesTable;
use Hilos\Tables\ChangeLog\HilosChangeLogNoisyColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTablesTable;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Analytics\DTO\AnalyticsJournalLoadedSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadSignalData;
use Hilos\Core\Agent\DTO\AgentsGoneSignalData;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Daemon\DaemonCollectorAgentDaemon;
use Hilos\Core\Agent\Daemon\DaemonNodeAgentDaemon;
use Hilos\Core\Agent\Hilos\DaemonCollectorAgent;
use Hilos\Core\Agent\Hilos\DaemonNodeAgent;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Browser\Config\BrowserListConfigKey;
use Hilos\Core\Browser\Config\BrowserPageBindings;
use Hilos\Core\Browser\Config\BrowserPageConfig;
use Hilos\Core\Browser\Config\BrowserParamKey;
use Hilos\Core\Browser\Config\BrowserSourceConfig;
use Hilos\Core\Browser\Config\BrowserTableConfigKey;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Group\Config\GroupAddressSource;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Files\DTO\FilesPublishedSignalData;
use Hilos\Files\HilosFiles;
use Hilos\DaemonSection\DTO\DaemonClusterPicturePortionSignalData;
use Hilos\Status\DTO\StatusCancelPublicationSignalData;
use Hilos\Status\DTO\StatusPublishNowSignalData;
use Hilos\Status\DTO\StatusAddUpdateSignalData;
use Hilos\DaemonSection\DTO\DaemonPictureWatchSignalData;
use Hilos\Pages\Moderation\DTO\HilosModerationRuleAddActionDTO;
use Hilos\Pages\Moderation\DTO\HilosModerationRuleDeleteActionDTO;
use Hilos\Pages\Moderation\DTO\HilosModerationRuleUpdateActionDTO;
use Hilos\Moderation\Library\ModerationRulesLibraryAgent;
use Hilos\Moderation\Library\ModerationRulesLibraryAgentDaemon;
use Hilos\Moderation\ModerationAgent;
use Hilos\Moderation\ModerationAgentDaemon;
use Hilos\Moderation\ModerationInput;
use Hilos\Moderation\ModerationKind;
use Hilos\Moderation\ModerationKindDirectory;
use Hilos\Moderation\ModerationKindKey;
use Hilos\Moderation\ModerationSettingsCatalog;
use Hilos\Tables\Moderation\HilosModerationKindsTable;
use Hilos\Tables\Moderation\HilosModerationRulesTable;
use Hilos\Pages\Logs\DTO\LogsReadLinesActionDTO;
use Hilos\HilosException;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Database;
use Hilos\Database\Schema\FrameworkExtensionGuard;
use Hilos\Database\Schema\MountedCollectionKeyGuard;
use Demo\Chat\Pages\Hilos\I18nPage;
use Demo\Chat\Pages\Hilos\I18n\Lists\LanguagesListPage;
use Demo\Chat\Pages\Hilos\I18n\Details\CountryDetailPage;
use Demo\Chat\Pages\Hilos\I18n\Details\CountryNamesPage;
use Demo\Chat\Pages\Hilos\I18n\Details\LanguageDetailPage;
use Demo\Chat\Pages\Hilos\I18n\Details\LanguageLocalesPage;
use Demo\Chat\Pages\Hilos\I18n\Details\LanguageNamesPage;
use Demo\Chat\Pages\Hilos\I18n\Lists\CountriesListPage;
use Hilos\I18n\Library\I18nLibraryAgent;
use Hilos\I18n\Browser\CountryCardBrowserData;
use Hilos\I18n\Browser\LanguageCardBrowserData;
use Hilos\Tables\I18n\HilosI18nCountriesTable;
use Hilos\Tables\I18n\HilosI18nLanguageLocalesTable;
use Hilos\Tables\I18n\HilosI18nLanguagesTable;
use Hilos\I18n\Library\I18nLibraryAgentDaemon;
use Hilos\I18n\Update\I18nCatalogUpdateAgent;
use Hilos\I18n\Update\I18nCatalogUpdateAgentDaemon;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;
use Hilos\Pages\Contacts\AbstractHilosPublicContactsPage;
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
use Hilos\Tables\Users\HilosUserDetailBrowserTable;
use Hilos\Tables\Users\HilosUserPhotoBrowserTable;
use Demo\Chat\Pages\Hilos\Users\UserPage as HilosUserPage;
use Demo\Chat\Pages\Hilos\Users\UserSessionsPage;
use Demo\Chat\Pages\Hilos\ProfilePage;
use Demo\Chat\Pages\Hilos\ProfileSignInPage;
use Demo\Chat\Pages\Hilos\ProfileNotificationsPage;
use Demo\Chat\Pages\Hilos\ProfileSessionsPage;
use Demo\Chat\Pages\Hilos\ProfileDevicesPage;
use Demo\Chat\Pages\Hilos\ProfileSecurityPage;
use Demo\Chat\Pages\Hilos\ProfileAgreementsPage;
use Demo\Chat\Pages\Hilos\ProfileAgreementsHistoryPage;
use Demo\Chat\Pages\Hilos\ProfileDataPage;
use Demo\Chat\Pages\Hilos\Contacts\ContactsPage;
use Demo\Chat\Pages\Hilos\PublicContactsPage;
use Hilos\Tests\Unit\ProjectAgentRoutes;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use ReflectionClass;
use Hilos\Core\Agent\Daemon\StatusAgentDaemon;
use Hilos\Core\Agent\TopologyAgentFactory;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Analytics\AnalyticsVisitsAgentDaemon;
use Hilos\Core\Feature\FeatureRegistry;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\Settings\Validation\NonNegativeIntegerRule;
use Hilos\Status\DTO\StatusConfirmSubscriptionActionDTO;
use Hilos\Status\DTO\StatusSubscribeActionDTO;
use Hilos\Status\DTO\StatusUnsubscribeActionDTO;
use Hilos\Status\DTO\StatusUnsubscribePreviewActionDTO;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Runtime\State\Item\HilosUpload;
use Hilos\Status\StatusAgent;
use Hilos\Status\StatusSettingsCatalog;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockDeleteActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockMoveActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockUpdateActionDTO;
use Hilos\Core\Feature\Definition\ContactsFeature;
use Hilos\Database\Entity\Item\Contact;
use Hilos\Database\Entity\Item\ContactBlock;
use Hilos\Pages\Contacts\DTO\HilosContactAddActionDTO;

/**
 * Guards the project-level chat topology registry.
 */
final class ChatTopologyRegistryTest extends TestCase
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
        foreach ([
            HilosSignalConstants::HILOS_OAUTH_IDENTITY_ADD_DONE => UserIdentityAddDoneSignalData::class,
            HilosSignalConstants::HILOS_OAUTH_AGENTS_GONE => AgentsGoneSignalData::class,
        ] as $signal => $dto) {
            self::assertSame(HilosAgentType::HILOS_OAUTH, Hilos::getAgentSignalRoutes()[$signal]);
            self::assertSame($dto, Hilos::getAgentSignalDtoRoutes()[$signal]);
            self::assertArrayNotHasKey($signal, Hilos::getAgentSignalIndexFields());
        }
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
            ProfileSignInPage::class,
            ProfileNotificationsPage::class,
            ProfileSessionsPage::class,
            ProfileDevicesPage::class,
            ProfileSecurityPage::class,
            ProfileAgreementsPage::class,
            ProfileAgreementsHistoryPage::class,
            ProfileDataPage::class,
        ] as $page) {
            self::assertSame([HilosProfileIdentitiesBrowserList::class], $page::REQUIRED_LISTS);
            self::assertSame(
                HilosProfileIdentitiesBrowserList::BINDING,
                Hilos::PAGE_LISTS[$page::PAGE][HilosProfileIdentitiesBrowserList::LIST],
            );
        }
    }

    public function testPublicLegalHistoryUsesIndexPagesAndSeparatePublicTables(): void
    {
        self::assertSame(TermsHistoryPage::class, Hilos::PAGES[TermsHistoryPage::PAGE]);
        self::assertSame(PrivacyHistoryPage::class, Hilos::PAGES[PrivacyHistoryPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[TermsHistoryPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[PrivacyHistoryPage::PAGE]);
        self::assertSame(HilosTermsHistoryTable::class, Hilos::TABLES[ChatTableContext::hilosTermsHistory]);
        self::assertSame(HilosPrivacyHistoryTable::class, Hilos::TABLES[ChatTableContext::hilosPrivacyHistory]);
        self::assertSame([ChatTableContext::hilosTermsHistory => []], Hilos::PAGE_TABLES[TermsHistoryPage::PAGE]);
        self::assertSame([ChatTableContext::hilosPrivacyHistory => []], Hilos::PAGE_TABLES[PrivacyHistoryPage::PAGE]);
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
        self::assertSame([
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
        ], Hilos::featuresOf(Hilos::class));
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
        $manager = new ReflectionClass(ChatWorkerManager::class)->newInstanceWithoutConstructor();
        $factory = new ReflectionMethod(ChatWorkerManager::class, 'createPageSignalRouter');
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
        ], SettingsCatalog::getCatalog()[StatusSettingsCatalog::PUBLISH_DELAY_SECONDS]);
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

        $catalog = SettingsCatalog::getCatalog();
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
        self::assertSame(HilosPageConstants::HILOS_CONTACTS, PageConstants::HILOS_CONTACTS);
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
        self::assertSame(
            HilosContactsBlockAddActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD],
        );
        self::assertSame(
            HilosContactsBlockDeleteActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE],
        );
        self::assertSame(
            HilosContactsBlockMoveActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE],
        );
        self::assertSame(
            HilosContactsBlockUpdateActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE],
        );
        self::assertSame(
            HilosContactsContactDeleteActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE],
        );
        self::assertSame(
            HilosContactsContactMoveActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE],
        );
        self::assertSame(
            HilosContactsContactUpdateActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE],
        );
        self::assertSame(
            HilosContactsContactVisibilitySetActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::HILOS_CONTACTS_CONTACT_VISIBILITY_SET],
        );
        self::assertSame(
            HilosAgentType::HILOS_CONTACTS_LIBRARY,
            Hilos::getAgentSignalRoutes()[HilosSignalConstants::CONTACTS_BLOCK_ADD],
        );
        self::assertSame(
            HilosAgentType::HILOS_CONTACTS_LIBRARY,
            Hilos::getAgentSignalRoutes()[HilosSignalConstants::CONTACTS_BLOCK_DELETE],
        );
        self::assertSame(
            HilosAgentType::HILOS_CONTACTS_LIBRARY,
            Hilos::getAgentSignalRoutes()[HilosSignalConstants::CONTACTS_BLOCK_MOVE],
        );
        self::assertSame(
            HilosAgentType::HILOS_CONTACTS_LIBRARY,
            Hilos::getAgentSignalRoutes()[HilosSignalConstants::CONTACTS_BLOCK_UPDATE],
        );
        self::assertSame(
            HilosAgentType::HILOS_CONTACTS_LIBRARY,
            Hilos::getAgentSignalRoutes()[HilosSignalConstants::CONTACTS_CONTACT_DELETE],
        );
        self::assertSame(
            HilosAgentType::HILOS_CONTACTS_LIBRARY,
            Hilos::getAgentSignalRoutes()[HilosSignalConstants::CONTACTS_CONTACT_MOVE],
        );
        self::assertSame(
            HilosAgentType::HILOS_CONTACTS_LIBRARY,
            Hilos::getAgentSignalRoutes()[HilosSignalConstants::CONTACTS_CONTACT_UPDATE],
        );
        self::assertSame(
            HilosAgentType::HILOS_CONTACTS_LIBRARY,
            Hilos::getAgentSignalRoutes()[HilosSignalConstants::CONTACTS_CONTACT_VISIBILITY_SET],
        );
        self::assertArrayNotHasKey(HilosSignalConstants::CONTACTS_BLOCK_ADD, Hilos::getActionAgentRoutes());
        self::assertArrayNotHasKey(HilosSignalConstants::CONTACTS_BLOCK_DELETE, Hilos::getActionAgentRoutes());
        self::assertArrayNotHasKey(HilosSignalConstants::CONTACTS_BLOCK_MOVE, Hilos::getActionAgentRoutes());
        self::assertArrayNotHasKey(HilosSignalConstants::CONTACTS_BLOCK_UPDATE, Hilos::getActionAgentRoutes());
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD, ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertArrayNotHasKey(HilosSignalConstants::CONTACTS_BLOCK_ADD, ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE, ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE, ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertArrayNotHasKey(HilosSignalConstants::CONTACTS_BLOCK_MOVE, ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE, ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertArrayNotHasKey(HilosSignalConstants::CONTACTS_BLOCK_UPDATE, ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertArrayNotHasKey(HilosSignalConstants::CONTACTS_CONTACT_DELETE, Hilos::getActionAgentRoutes());
        self::assertArrayNotHasKey(HilosSignalConstants::CONTACTS_CONTACT_MOVE, Hilos::getActionAgentRoutes());
        self::assertArrayNotHasKey(HilosSignalConstants::CONTACTS_CONTACT_UPDATE, Hilos::getActionAgentRoutes());
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE, ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE, ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertArrayNotHasKey(HilosSignalConstants::CONTACTS_CONTACT_MOVE, ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE, ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertArrayNotHasKey(HilosSignalConstants::CONTACTS_CONTACT_VISIBILITY_SET, Hilos::getActionAgentRoutes());
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_CONTACTS_CONTACT_VISIBILITY_SET, ContactsLibraryAgent::AGENT_ACTIONS);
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

    /** Pins the Daemon section's pages, owners and placement in the chat topology. */
    public function testDaemonSectionActivation(): void
    {
        self::assertContains(HilosFeature::DAEMON, Hilos::featuresOf(Hilos::class));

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
        self::assertSame(DaemonEnvOrphansPage::class, Hilos::PAGES[DaemonEnvOrphansPage::PAGE]);
        self::assertSame(HilosAgentType::HILOS_DAEMON_NODE, Hilos::getPageRoutes()[DaemonEnvOrphansPage::PAGE]);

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
        self::assertSame(HilosDaemonCronTable::class, Hilos::TABLES[ChatTableContext::hilosDaemonCron]);
        self::assertSame(HilosDaemonWorkersTable::class, Hilos::TABLES[ChatTableContext::hilosDaemonWorkers]);
        self::assertSame(HilosDaemonEnvKeysTable::class, Hilos::TABLES[ChatTableContext::hilosDaemonEnvKeys]);
        self::assertSame(HilosDaemonEnvOrphansTable::class, Hilos::TABLES[ChatTableContext::hilosDaemonEnvOrphans]);
        self::assertSame(HilosDaemonAgentsTable::class, Hilos::TABLES[ChatTableContext::hilosDaemonAgents]);
        self::assertSame(HilosDaemonEnvMismatchTable::class, Hilos::TABLES[ChatTableContext::hilosDaemonEnvMismatch]);
        self::assertSame(HilosDaemonHttpRoutesTable::class, Hilos::TABLES[ChatTableContext::hilosDaemonHttpRoutes]);
        self::assertSame(HilosDaemonPlacementTable::class, Hilos::TABLES[ChatTableContext::hilosDaemonPlacement]);
        self::assertSame([ChatTableContext::hilosDaemonCron => []], Hilos::PAGE_TABLES[DaemonCronPage::PAGE]);
        self::assertSame([ChatTableContext::hilosDaemonWorkers => []], Hilos::PAGE_TABLES[DaemonWorkersPage::PAGE]);
        self::assertSame([
            ChatTableContext::hilosDaemonEnvKeys => [],
        ], Hilos::PAGE_TABLES[DaemonEnvPage::PAGE]);
        self::assertSame([
            ChatTableContext::hilosDaemonEnvOrphans => [],
        ], Hilos::PAGE_TABLES[DaemonEnvOrphansPage::PAGE]);
        self::assertSame([ChatTableContext::hilosDaemonPlacement => []], Hilos::PAGE_TABLES[DaemonPlacementPage::PAGE]);
        self::assertSame([ChatTableContext::hilosDaemonAgents => []], Hilos::PAGE_TABLES[DaemonAgentsPage::PAGE]);
        self::assertSame([
            ChatTableContext::hilosDaemonEnvMismatch => [],
        ], Hilos::PAGE_TABLES[DaemonEnvMismatchPage::PAGE]);
        self::assertSame([ChatTableContext::hilosDaemonHttpRoutes => []], Hilos::PAGE_TABLES[DaemonHttpServerPage::PAGE]);
    }

    /** The change-log agent serves all three journal table viewports. */
    public function testChangeLogSectionTables(): void
    {
        self::assertTrue(Hilos::hasFeature(HilosFeature::CHANGE_LOG));
        self::assertSame(ChangeLogDashboardPage::class, Hilos::PAGES[ChangeLogDashboardPage::PAGE]);
        self::assertSame(ChangeLogTablesPage::class, Hilos::PAGES[ChangeLogTablesPage::PAGE]);
        self::assertSame(ChangeLogTablePage::class, Hilos::PAGES[ChangeLogTablePage::PAGE]);
        self::assertSame(DemoHilosChangeLogAgent::class, AgentRegistry::workerClass(Hilos::AGENTS[AgentType::HILOS_CHANGE_LOG]));
        self::assertSame(DemoHilosChangeLogAgentDaemon::class, AgentRegistry::daemonClass(Hilos::AGENTS[AgentType::HILOS_CHANGE_LOG]));
        self::assertTrue((new DemoHilosChangeLogAgentDaemon())->requiresMonopolisticProcess());
        self::assertSame([
            AgentRegistryKey::WORKER => DemoHilosChangeLogArchiverAgent::class,
            AgentRegistryKey::DAEMON => DemoHilosChangeLogArchiverAgentDaemon::class,
        ], Hilos::AGENTS[AgentType::HILOS_CHANGE_LOG_ARCHIVER]);
        self::assertSame(AgentScope::CLUSTER, AgentRegistry::scope(Hilos::AGENTS[AgentType::HILOS_CHANGE_LOG_ARCHIVER]));
        self::assertTrue((new DemoHilosChangeLogArchiverAgentDaemon())->requiresMonopolisticProcess());
        self::assertSame(HilosChangeLogFeedTable::class, Hilos::TABLES[ChatTableContext::hilosChangeLogFeed]);
        self::assertSame(HilosChangeLogHistoryTable::class, Hilos::TABLES[ChatTableContext::hilosChangeLogHistory]);
        self::assertSame(HilosChangeLogTablesTable::class, Hilos::TABLES[ChatTableContext::hilosChangeLogTables]);
        $this->assertSame(
            HilosAnalyticsActionsTable::class,
            Hilos::TABLES[ChatTableContext::hilosAnalyticsActions],
        );
        $this->assertSame(
            HilosAnalyticsBrowserSessionsTable::class,
            Hilos::TABLES[ChatTableContext::hilosAnalyticsBrowserSessions],
        );
        self::assertSame([ChatTableContext::hilosChangeLogFeed => []], Hilos::PAGE_TABLES[ChangeLogFeedPage::PAGE]);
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
        self::assertSame(ChangeLogFeedPage::class, Hilos::PAGES[ChangeLogFeedPage::PAGE]);
        self::assertSame(ChangeLogNoisyPage::class, Hilos::PAGES[ChangeLogNoisyPage::PAGE]);
        self::assertSame(ChangeLogArchivePage::class, Hilos::PAGES[ChangeLogArchivePage::PAGE]);
        self::assertSame(HilosChangeLogBatchesTable::class, Hilos::TABLES[ChatTableContext::hilosChangeLogBatches]);
        self::assertSame(HilosChangeLogNoisyColumnsTable::class, Hilos::TABLES[ChatTableContext::hilosChangeLogNoisyColumns]);
        self::assertSame([ChatTableContext::hilosChangeLogNoisyColumns => []], Hilos::PAGE_TABLES[ChangeLogNoisyPage::PAGE]);
        self::assertSame([ChatTableContext::hilosChangeLogBatches => []], Hilos::PAGE_TABLES[ChangeLogArchivePage::PAGE]);
        self::assertSame([ChatTableContext::hilosChangeLogHistory => []], Hilos::PAGE_TABLES[ChangeLogTableHistoryPage::PAGE]);
        self::assertArrayNotHasKey(ChangeLogTablePage::PAGE, Hilos::PAGE_TABLES);
        self::assertSame([ChatTableContext::hilosChangeLogTableColumns => []],
            Hilos::PAGE_TABLES[ChangeLogTableColumnsPage::PAGE]);
        self::assertSame(HilosChangeLogTableColumnsTable::class, Hilos::TABLES[ChatTableContext::hilosChangeLogTableColumns]);
        self::assertSame(AgentType::HILOS_CHANGE_LOG, ChangeLogTableColumnsPage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame([ChatTableContext::hilosChangeLogTableTriggers => []],
            Hilos::PAGE_TABLES[ChangeLogTableTriggersPage::PAGE]);
        self::assertSame(HilosChangeLogTableTriggersTable::class, Hilos::TABLES[ChatTableContext::hilosChangeLogTableTriggers]);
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
        self::assertSame([ChatTableContext::hilosChangeLogTables => []], Hilos::PAGE_TABLES[ChangeLogTablesPage::PAGE]);
        self::assertSame(AgentType::HILOS_CHANGE_LOG, ChangeLogDashboardPage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(AgentType::HILOS_CHANGE_LOG, ChangeLogTablePage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(AgentType::HILOS_CHANGE_LOG, ChangeLogTablesPage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame([
            HilosSignalConstants::HILOS_CHANGE_LOG_RETENTION_SET => HilosChangeLogRetentionSetActionDTO::class,
        ], ChangeLogDashboardPage::ACTIONS);
        self::assertSame(HilosChangeLogRetentionSetActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::HILOS_CHANGE_LOG_RETENTION_SET]);
        self::assertSame([
            HilosSignalConstants::HILOS_CHANGE_LOG_RECEIPT_READ => HilosChangeLogReceiptReadActionDTO::class,
            HilosSignalConstants::HILOS_CHANGE_LOG_ENTRY_READ => HilosChangeLogEntryReadActionDTO::class,
        ], ChangeLogFeedPage::ACTIONS);
        self::assertSame(HilosChangeLogReceiptReadActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::HILOS_CHANGE_LOG_RECEIPT_READ]);
        self::assertSame(HilosChangeLogEntryReadActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::HILOS_CHANGE_LOG_ENTRY_READ]);
        self::assertSame([
            HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN => HilosChangeLogBatchReturnActionDTO::class,
            HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_SEND_BACK => HilosChangeLogBatchSendBackActionDTO::class,
        ], ChangeLogArchivePage::ACTIONS);
        self::assertSame(HilosChangeLogBatchReturnActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN]);
        self::assertSame(HilosChangeLogBatchSendBackActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_SEND_BACK]);
    }

    /** Appearance reuses the index agent and the framework's self-snapshot table. */
    public function testAppearanceAdminFeatureIsActivated(): void
    {
        self::assertSame(AppearancePage::class, Hilos::PAGES[AppearancePage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, AppearancePage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(
            HilosPageConstants::HILOS_APPEARANCE,
            Hilos::getPageActionRoutes()[HilosSignalConstants::APPEARANCE_THEME_SWITCHING_SET],
        );
        self::assertSame(
            HilosPageConstants::HILOS_APPEARANCE,
            Hilos::getPageActionRoutes()[HilosSignalConstants::APPEARANCE_DEFAULT_THEME_SET],
        );
        self::assertSame(
            HilosAppearanceDefaultThemeSetActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::APPEARANCE_DEFAULT_THEME_SET],
        );
        self::assertSame(
            HilosAppearanceSettingsTable::class,
            Hilos::TABLES[ChatTableContext::hilosAppearanceSettings],
        );
        self::assertSame(
            [ChatTableContext::hilosAppearanceSettings => []],
            Hilos::PAGE_TABLES[AppearancePage::PAGE],
        );
    }

    /**
     * The chat user page is drawn from three data sources over the same person: the runtime
     * presence, the merge the account may have gone into (HIL-1292), and the person's photo
     * (HIL-1300) - each bound to the page by the same route parameter as the first.
     */
    public function testTheUserPageCarriesThePresenceTheMergeAndThePhotoData(): void
    {
        $this->assertSame(UserPresenceBrowserData::class, Hilos::BROWSER_DATA[UserPresenceBrowserData::DATA]);
        $this->assertSame(UserMergeBrowserData::class, Hilos::BROWSER_DATA[UserMergeBrowserData::DATA]);
        $this->assertSame(UserPhotoBrowserData::class, Hilos::BROWSER_DATA[UserPhotoBrowserData::DATA]);
        $binding = [
            BrowserParamKey::PARAMS => [
                UserPageSubscribeParams::USER_ID => ChatBrowserRef::USER_ID,
            ],
        ];
        $this->assertSame(
            [
                UserPresenceBrowserData::DATA => $binding,
                UserMergeBrowserData::DATA => $binding,
                UserPhotoBrowserData::DATA => $binding,
            ],
            Hilos::PAGE_DATA[ChatUserPage::PAGE],
        );
    }

    /**
     * A person's card reads the person's sessions on its Overview and on its Sessions tab, and nowhere
     * else (HIL-1662): the tab comes right after the Overview, since the activation check takes the
     * first registered page of the card for the card; it is served by the Overview's agent, draws the
     * same head out of the same two tables, and has no merge candidates, which belong to the Overview.
     */
    public function testThePersonsCardReadsTheirSessionsOnTheOverviewAndTheSessionsTab(): void
    {
        self::assertSame(HilosUserSessionsBrowserList::class, Hilos::BROWSER_LISTS[HilosUserSessionsBrowserList::LIST]);
        self::assertSame(HilosUserActingSessionsBrowserList::class, Hilos::BROWSER_LISTS[HilosUserActingSessionsBrowserList::LIST]);
        self::assertSame(UserSessionsPage::class, Hilos::PAGES[HilosPageConstants::HILOS_USER_SESSIONS]);
        $pages = array_keys(Hilos::PAGES);
        self::assertSame(
            array_search(HilosUserPage::PAGE, $pages, true) + 1,
            array_search(UserSessionsPage::PAGE, $pages, true),
        );
        self::assertSame(HilosUserPage::SUBSCRIPTION_AGENT_TYPE, UserSessionsPage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(PageAccessLevel::ADMIN, UserSessionsPage::ACCESS_LEVEL);
        self::assertSame([ChatDbContext::users, ChatDbContext::sessions], HilosUserPage::READS_DB);

        foreach ([HilosUserSessionsBrowserList::class, HilosUserActingSessionsBrowserList::class] as $listClass) {
            $readers = [];
            foreach (Hilos::PAGE_LISTS as $page => $lists) {
                if (isset($lists[$listClass::LIST])) {
                    self::assertSame($listClass::BINDING, $lists[$listClass::LIST], $page);
                    $readers[] = $page;
                }
            }
            self::assertSame([HilosUserPage::PAGE, UserSessionsPage::PAGE], $readers, $listClass);
        }
        self::assertSame(
            [
                HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::BINDING,
                HilosUserPhotoBrowserTable::TABLE => HilosUserPhotoBrowserTable::BINDING,
            ],
            Hilos::PAGE_TABLES[UserSessionsPage::PAGE],
        );
    }

    /** Legal administration is bound to its own worker, page routes and tables. */
    public function testLegalAdministrationUsesItsOwnMonopolisticAgentAndFrameworkTables(): void
    {
        $this->assertSame(DemoHilosLegalAgent::class, Hilos::AGENTS[AgentType::HILOS_LEGAL][AgentRegistryKey::WORKER]);
        $this->assertSame(DemoHilosLegalAgentDaemon::class, Hilos::AGENTS[AgentType::HILOS_LEGAL][AgentRegistryKey::DAEMON]);
        $this->assertTrue(new DemoHilosLegalAgentDaemon()->requiresMonopolisticProcess());
        foreach ([
            LegalPage::class, LegalDocumentsPage::class, LegalDocumentPage::class,
            LegalDocumentSetPage::class, LegalDocumentDeviationsPage::class, LegalDocumentRevisionsPage::class,
            LegalRevisionPage::class, LegalRevisionTextPage::class, LegalAcceptancesPage::class, LegalSettingsPage::class,
        ] as $page) {
            $this->assertSame($page, Hilos::PAGES[$page::PAGE]);
            $this->assertSame(AgentType::HILOS_LEGAL, $page::SUBSCRIPTION_AGENT_TYPE);
            $this->assertSame(AgentType::HILOS_LEGAL, Hilos::getPageRoutes()[$page::PAGE]);
        }
        $this->assertSame(HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LEGAL_DOCUMENTS, LegalDocumentsPage::BROWSER[BrowserConfigKey::SIGNAL]);
        $this->assertSame([], LegalDocumentsPage::ACTIONS);
        $this->assertSame([], LegalDocumentsPage::SIGNALS);
        $this->assertSame([], LegalDocumentsPage::READING_ACTIONS);
        foreach ([
            LegalDocumentSetPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LEGAL_DOCUMENT_SET,
            LegalDocumentDeviationsPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LEGAL_DOCUMENT_DEVIATIONS,
            LegalDocumentRevisionsPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LEGAL_DOCUMENT_REVISIONS,
            LegalRevisionTextPage::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LEGAL_REVISION_TEXT,
        ] as $page => $signal) {
            $this->assertSame([BrowserConfigKey::SIGNAL => $signal], $page::BROWSER);
            $this->assertSame([], $page::ACTIONS);
            $this->assertSame([], $page::SIGNALS);
            $this->assertSame([], $page::READING_ACTIONS);
        }
        $this->assertSame(HilosLegalDocumentSetTable::class, Hilos::TABLES[ChatTableContext::hilosLegalDocumentSet]);
        $this->assertSame(HilosLegalDocumentDeviationsTable::class, Hilos::TABLES[ChatTableContext::hilosLegalDocumentDeviations]);
        $this->assertSame(LegalSettingsPage::PAGE, Hilos::getPageActionRoutes()[HilosSignalConstants::LEGAL_SETTING_SET]);
        $this->assertSame(AgentType::HILOS_LEGAL, Hilos::getActionAgentRoutes()[HilosSignalConstants::LEGAL_SETTING_SET]);
        $this->assertSame(LegalAcceptancesPage::PAGE, Hilos::getPageActionRoutes()[HilosSignalConstants::LEGAL_ACCEPTANCES_EXPORT]);
        $this->assertSame(AgentType::HILOS_LEGAL, Hilos::getActionAgentRoutes()[HilosSignalConstants::LEGAL_ACCEPTANCES_EXPORT]);
        $this->assertSame([
            ChatTableContext::hilosLegalChecks => [],
            ChatTableContext::hilosLegalSettings => [],
        ], Hilos::PAGE_TABLES[LegalPage::PAGE]);
        $this->assertSame([
            ChatTableContext::hilosLegalDocuments => [],
            ChatTableContext::hilosLegalSettings => [],
        ], Hilos::PAGE_TABLES[LegalDocumentsPage::PAGE]);
        $this->assertSame([ChatTableContext::hilosLegalSettings => []], Hilos::PAGE_TABLES[LegalDocumentPage::PAGE]);
        $this->assertSame([ChatTableContext::hilosLegalDocumentSet => []], Hilos::PAGE_TABLES[LegalDocumentSetPage::PAGE]);
        $this->assertSame([ChatTableContext::hilosLegalDocumentDeviations => []], Hilos::PAGE_TABLES[LegalDocumentDeviationsPage::PAGE]);
        $this->assertSame([ChatTableContext::hilosLegalRevisions => []], Hilos::PAGE_TABLES[LegalDocumentRevisionsPage::PAGE]);
        $this->assertSame([ChatTableContext::hilosLegalRevisions => []], Hilos::PAGE_TABLES[LegalRevisionPage::PAGE]);
        $this->assertSame([], Hilos::PAGE_TABLES[LegalRevisionTextPage::PAGE]);
        $this->assertSame([ChatTableContext::hilosLegalAcceptances => []], Hilos::PAGE_TABLES[LegalAcceptancesPage::PAGE]);
        $this->assertSame([ChatTableContext::hilosLegalSettings => []], Hilos::PAGE_TABLES[LegalSettingsPage::PAGE]);
        $catalog = SettingsCatalog::getCatalog();
        foreach (LegalSettings::KEYS as $key) {
            $this->assertSame(LegalSettingsCatalog::getCatalog()[$key], $catalog[$key]);
        }
        foreach (ThemeSettingsCatalog::KEYS as $key) {
            $this->assertSame(ThemeSettingsCatalog::getCatalog()[$key], $catalog[$key]);
        }
    }

    public function testNotificationDeliverySettingsDefaults(): void
    {
        $catalog = SettingsCatalog::getCatalog();
        $emailKey = DeliveryChannelSettings::enabledKey(MailDeliveryChannel::NAME);
        $this->assertArrayHasKey($emailKey, $catalog);
        $this->assertTrue($catalog[$emailKey][SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE]);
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

    protected function tearDown(): void
    {
        Hilos::resetBrowser();

        parent::tearDown();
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
        $this->assertSame(HilosMaintenanceWordsTable::class, Hilos::TABLES[ChatTableContext::hilosMaintenanceWords]);
        $this->assertSame(HilosMaintenanceNodesTable::class, Hilos::TABLES[ChatTableContext::hilosMaintenanceNodes]);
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
            [ChatTableContext::hilosVerifierCircle => []],
            Hilos::PAGE_TABLES[MaintenanceCirclePage::PAGE],
        );
        $this->assertSame(
            [ChatTableContext::hilosMaintenanceWords => []],
            Hilos::PAGE_TABLES[MaintenanceWordsPage::PAGE],
        );
        $this->assertSame(
            [ChatTableContext::hilosMaintenanceNodes => []],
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
            ChatTableContext::hilosCommunicationsChannelFields => [],
        ], Hilos::PAGE_TABLES[CommunicationsChannelConfigurationPage::PAGE]);
        self::assertArrayNotHasKey(CommunicationsChannelPage::PAGE, Hilos::PAGE_TABLES);
        self::assertSame([
            ChatTableContext::hilosCommunicationsChannels => [],
        ], Hilos::PAGE_TABLES[CommunicationsPage::PAGE]);
        self::assertSame([
            ChatTableContext::hilosNotificationDeliveries => [],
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

    /** Catalog overrides retain every framework field of the adopted owners, including Security. */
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
        self::assertSame(
            array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_SECURITY],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ),
            $pages[HilosPageConstants::HILOS_SECURITY],
        );
        self::assertSame(
            array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ),
            $pages[HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER],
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
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Legal',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'What the project declares, and who accepted it.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Legal',
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ], $pages[HilosPageConstants::HILOS_LEGAL]);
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
            HilosPageConstants::HILOS_SECURITY,
            HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER,
            HilosPageConstants::HILOS_APPEARANCE,
            HilosPageConstants::HILOS_BACKUP,
            HilosPageConstants::HILOS_LEGAL,
            HilosPageConstants::HILOS_LEGAL_DOCUMENT,
            HilosPageConstants::HILOS_LEGAL_REVISION,
            PageConstants::ADMIN_BOTS,
        ], array_keys($pages));
        self::assertSame([
            PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Bots',
            PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Library bots: profiles, status, and behavior.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Bots',
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
        ], $pages[PageConstants::ADMIN_BOTS]);
        self::assertSame([[
            PageCatalogConstants::SECTION_TITLE => 'Chat administration',
            PageCatalogConstants::SECTION_DESCRIPTION => 'Application-specific admin areas for the chat demo.',
            PageCatalogConstants::SECTION_ITEMS => [PageConstants::ADMIN_BOTS],
        ]], PageCatalog::dashboardSections());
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
        self::assertSame([ChatTableContext::hilosAnalyticsActions => []], Hilos::PAGE_TABLES[BrowserSessionPage::PAGE]);
    }

    /** The period sessions list uses its own table without changing the person's sessions table. */
    public function testAnalyticsBrowserSessionsPageIsWired(): void
    {
        self::assertSame(BrowserSessionsPage::class, Hilos::PAGES[BrowserSessionsPage::PAGE]);
        self::assertSame(AgentType::HILOS_ANALYTICS, Hilos::getPageRoutes()[BrowserSessionsPage::PAGE]);
        self::assertSame([
            ChatTableContext::hilosAnalyticsBrowserSessionList => [],
        ], Hilos::PAGE_TABLES[BrowserSessionsPage::PAGE]);
        self::assertSame(
            HilosAnalyticsBrowserSessionListTable::class,
            Hilos::TABLES[ChatTableContext::hilosAnalyticsBrowserSessionList],
        );
        self::assertSame([
            ChatTableContext::hilosAnalyticsBrowserSessions => [],
        ], Hilos::PAGE_TABLES[PersonPage::PAGE]);
    }

    /** The People page binds its own table to the existing Analytics subscription owner. */
    public function testAnalyticsPeoplePageIsWired(): void
    {
        self::assertSame(PeoplePage::class, Hilos::PAGES[PeoplePage::PAGE]);
        self::assertSame(AgentType::HILOS_ANALYTICS, Hilos::getPageRoutes()[PeoplePage::PAGE]);
        self::assertSame([ChatTableContext::hilosAnalyticsPeople => []], Hilos::PAGE_TABLES[PeoplePage::PAGE]);
        self::assertSame(HilosAnalyticsPeopleTable::class, Hilos::TABLES[ChatTableContext::hilosAnalyticsPeople]);
        self::assertArrayNotHasKey(ChatTableContext::hilosAnalyticsPeople, Hilos::PAGE_TABLES[PersonPage::PAGE]);
        self::assertArrayNotHasKey(AnalyticsPage::PAGE, Hilos::PAGE_TABLES);
    }

    /** The person's sessions page uses the Analytics owner and its existing sessions table. */
    public function testAnalyticsPersonPageIsWired(): void
    {
        self::assertSame(PersonPage::class, Hilos::PAGES[PersonPage::PAGE]);
        self::assertSame(AgentType::HILOS_ANALYTICS, Hilos::getPageRoutes()[PersonPage::PAGE]);
        self::assertSame([ChatTableContext::hilosAnalyticsBrowserSessions => []], Hilos::PAGE_TABLES[PersonPage::PAGE]);
    }

    /**
     * The indexed profile pages name the person behind the connection, and the Daemon environment pages
     * name the node whose replica serves them.
     */
    public function testOnlyListedProfileAndDaemonEnvironmentPagesNameAnInstance(): void
    {
        $routes = Hilos::getPageAgentIndexRoutes();
        $this->assertSame(
            [
                ProfilePage::PAGE,
                ProfileSignInPage::PAGE,
                ProfileNotificationsPage::PAGE,
                ProfileSessionsPage::PAGE,
                ProfileDevicesPage::PAGE,
                DaemonEnvPage::PAGE,
                DaemonEnvOrphansPage::PAGE,
                ProfileSecurityPage::PAGE,
                ProfileAgreementsPage::PAGE,
                ProfileAgreementsHistoryPage::PAGE,
                ProfileDataPage::PAGE,
            ],
            array_keys($routes),
        );

        foreach ([
            ProfilePage::PAGE,
            ProfileSignInPage::PAGE,
            ProfileNotificationsPage::PAGE,
            ProfileSessionsPage::PAGE,
            ProfileDevicesPage::PAGE,
            ProfileSecurityPage::PAGE,
            ProfileAgreementsPage::PAGE,
            ProfileAgreementsHistoryPage::PAGE,
            ProfileDataPage::PAGE,
        ] as $page) {
            $this->assertSame(HilosAgentType::HILOS_USER, Hilos::getPageRoutes()[$page]);
            $this->assertSame('session_user', $routes[$page]->source->value);
            $this->assertNull($routes[$page]->param);
            $this->assertSame(HilosAgentType::HILOS_USERS_LIBRARY, $routes[$page]->fallbackAgentType);
        }
        $this->assertSame([HilosUpload::RT_COLLECTION], ProfilePage::READS_RT);
        $this->assertSame([HilosUpload::RT_COLLECTION], ProfileSessionsPage::READS_RT);
        $this->assertSame([], ProfileAgreementsPage::READS_RT);
        $this->assertSame([], ProfileDataPage::READS_RT);
        $this->assertSame([], ProfileSessionsPage::ACTIONS);
        $this->assertSame([], ProfileSessionsPage::SIGNALS);
        $this->assertSame([], ProfileSecurityPage::ACTIONS);
        $this->assertSame([], ProfileSecurityPage::SIGNALS);
        $this->assertSame([], ProfileAgreementsPage::ACTIONS);
        $this->assertSame([], ProfileAgreementsPage::SIGNALS);
        $this->assertSame([], ProfileDataPage::ACTIONS);
        $this->assertSame([], ProfileDataPage::SIGNALS);

        foreach ([DaemonEnvPage::PAGE, DaemonEnvOrphansPage::PAGE] as $page) {
            $this->assertSame('node_param', $routes[$page]->source->value);
            $this->assertSame('nodeId', $routes[$page]->param);
            $this->assertSame(HilosAgentType::HILOS_DAEMON, $routes[$page]->fallbackAgentType);
        }
    }

    public function testComputedGroupRoutesCoverEveryRegisteredGroup(): void
    {
        $this->assertSame(array_keys(Hilos::GROUPS), array_keys(Hilos::getGroupRoutes()));
        $this->assertSame(HilosAgentType::HILOS_I18N_LIBRARY, Hilos::getGroupRoutes()['hilos_strings']);
        $groupClass = Hilos::getGroupClasses()['hilos_strings'];
        $this->assertSame(StringsGroup::class, $groupClass);
        $this->assertSame(GroupAddressSource::PARAM, $groupClass::ADDRESS);
    }

    public function testRegistryValuesAreClassStrings(): void
    {
        foreach ([Hilos::PAGES, Hilos::GROUPS, Hilos::TABLES, $this->mergedBrowserSources()] as $registry) {
            foreach ($registry as $class) {
                $this->assertIsString($class);
                $this->assertTrue(class_exists($class), "{$class} must be a concrete class string");
            }
        }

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

    /** Every registered agent type in declaration order. */
    public function testAgentRegistryContainsExactlyTheExpectedTypes(): void
    {
        self::assertSame([
            HilosAgentType::HILOS_DATA_EXPORT,
            AgentType::CHAT,
            HilosAgentType::HILOS_USER,
            HilosAgentType::HILOS_USERS_LIBRARY,
            HilosAgentType::HILOS_SESSIONS_LIBRARY,
            HilosAgentType::HILOS_NOTIFICATIONS_LIBRARY,
            HilosAgentType::HILOS_FILES_LIBRARY,
            HilosAgentType::HILOS_UPLOADS,
            HilosAgentType::HILOS_IMAGES,
            HilosAgentType::HILOS_SETTINGS_LIBRARY,
            HilosAgentType::HILOS_I18N_LIBRARY,
            HilosAgentType::HILOS_I18N_CATALOG_UPDATE,
            HilosAgentType::HILOS_MODERATION_RULES_LIBRARY,
            HilosAgentType::HILOS_CONTACTS_LIBRARY,
            HilosAgentType::HILOS_MODERATOR,
            AgentType::LIBRARY,
            AgentType::CHAT_CONTEXT_ANALYZER,
            AgentType::BOT,
            HilosAgentType::HILOS_INDEX,
            HilosAgentType::HILOS_SUPERFANS,
            HilosAgentType::HILOS_ANALYTICS,
            HilosAgentType::HILOS_CHANGE_LOG,
            HilosAgentType::HILOS_CHANGE_LOG_ARCHIVER,
            HilosAgentType::HILOS_LOGS,
            HilosAgentType::HILOS_DAEMON,
            HilosAgentType::HILOS_LEGAL,
            HilosAgentType::HILOS_BACKUP,
            HilosAgentType::HILOS_OAUTH,
            HilosAgentType::HILOS_MAIL,
            HilosAgentType::HILOS_SMS,
            HilosAgentType::HILOS_PUSH,
            HilosAgentType::HILOS_LOG_STORE,
            HilosAgentType::HILOS_ANALYTICS_JOURNAL,
            HilosAgentType::HILOS_LOG_CARRIER,
            HilosAgentType::HILOS_LOG_AGGREGATOR,
            HilosAgentType::HILOS_DAEMON_NODE,
            HilosAgentType::HILOS_DAEMON_COLLECTOR,
            HilosAgentType::HILOS_STATUS,
            HilosAgentType::HILOS_ANALYTICS_WRITER,
            HilosAgentType::HILOS_ANALYTICS_VISITS,
            HilosAgentType::HILOS_AUTH_THROTTLE,
            HilosAgentType::HILOS_AUTH_CODE,
        ], array_keys(Hilos::AGENTS));
    }

    public function testAgentRegistryKeysMatchAgentClassConstants(): void
    {
        foreach (Hilos::AGENTS as $agentType => $registryEntry) {
            $workerClass = AgentRegistry::workerClass($registryEntry);
            $this->assertNotNull($workerClass);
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

    /**
     * Both placement axes of every registered agent, so a declaration cannot change in silence.
     *
     * Written as the two exceptions rather than as eighteen rows: everything absent from both
     * lists is a cluster singleton hosted by the leader, which is what an entry declaring
     * neither axis means.
     */
    public function testEveryAgentDeclaresTheExpectedPlacementCell(): void
    {
        $nodeScoped = [];
        $policyPlaced = [];
        foreach (Hilos::AGENTS as $agentType => $registryEntry) {
            if (AgentRegistry::scope($registryEntry) === AgentScope::NODE) {
                $nodeScoped[] = $agentType;
            }
            if (AgentRegistry::placement($registryEntry) === AgentPlacement::POLICY) {
                $policyPlaced[] = $agentType;
            }
        }

        // Node-local state, so one replica per node: the log directory itself, the analytics
        // journal of the node, the carrier that moves rotated log batches into the archive,
        // the code pool.
        $this->assertSame([
            HilosAgentType::HILOS_LOG_STORE,
            HilosAgentType::HILOS_ANALYTICS_JOURNAL,
            HilosAgentType::HILOS_LOG_CARRIER,
            HilosAgentType::HILOS_DAEMON_NODE,
            AgentType::HILOS_AUTH_CODE,
        ], $nodeScoped);

        // The seven libraries, the backup agent, the delivery shards, the log aggregator and the auth throttle: one
        // instance cluster-wide (per shard index, for the shards), on the node policy picks. An
        // entity library is placed rather than pinned by rule, and each has a reason
        // of its own besides: minting an account is a claim one process holds wherever it sits,
        // every handshake touches sessions, every worker emits into notifications, every published
        // file is bound and swept by one owner, every admin screen writes settings through one
        // hand, the i18n reference has one writer, and so do the moderation rules, and the checks
        // of everything people publish go through one moderator. The uploads and images agents are placed the same
        // way, beside the files library they hand files to through the cluster's tmp, on whatever
        // node each lands. The catalog update agent is placed so that the cluster carries one attempt
        // at a time, on any node. The backup agent owns a directory on one node's disk, so it has to stay
        // with it: following
        // leadership would move it on every master restart to a node whose directory holds none
        // of its archives. The aggregator is placed so that one holder of the merged log picture
        // survives a re-election instead of dying with the term, and the analytics writer so that
        // one loader of the journals does, wherever it stands. The auth throttle is placed too: its
        // counters are one runtime collection for the whole cluster, so one agent counts them, and
        // pinning it to the leader would buy the guard nothing (HIL-1280).
        $this->assertSame([
            HilosAgentType::HILOS_DATA_EXPORT,
            HilosAgentType::HILOS_USER,
            HilosAgentType::HILOS_USERS_LIBRARY,
            HilosAgentType::HILOS_SESSIONS_LIBRARY,
            HilosAgentType::HILOS_NOTIFICATIONS_LIBRARY,
            HilosAgentType::HILOS_FILES_LIBRARY,
            HilosAgentType::HILOS_UPLOADS,
            HilosAgentType::HILOS_IMAGES,
            HilosAgentType::HILOS_SETTINGS_LIBRARY,
            HilosAgentType::HILOS_I18N_LIBRARY,
            HilosAgentType::HILOS_I18N_CATALOG_UPDATE,
            HilosAgentType::HILOS_MODERATION_RULES_LIBRARY,
            HilosAgentType::HILOS_CONTACTS_LIBRARY,
            HilosAgentType::HILOS_MODERATOR,
            HilosAgentType::HILOS_BACKUP,
            AgentType::HILOS_MAIL,
            AgentType::HILOS_SMS,
            AgentType::HILOS_PUSH,
            HilosAgentType::HILOS_LOG_AGGREGATOR,
            HilosAgentType::HILOS_DAEMON_COLLECTOR,
            HilosAgentType::HILOS_STATUS,
            HilosAgentType::HILOS_ANALYTICS_WRITER,
            HilosAgentType::HILOS_ANALYTICS_VISITS,
            AgentType::HILOS_AUTH_THROTTLE,
        ], $policyPlaced);
    }

    /**
     * The chat switches moderation on (HIL-1625): the rules library of HIL-1624 and the cluster's one
     * moderator are the framework pairs themselves, without a project subclass, each placed once for
     * the cluster, and the moderation settings sit in the chat's own catalog because that is the one
     * the activation check reads. Chat messages and pictures consume that same moderator.
     */
    public function testModerationIsOnWithItsRulesLibraryAndItsModerator(): void
    {
        $this->assertContains(HilosFeature::MODERATION, Hilos::featuresOf(Hilos::class));
        $this->assertSame(HilosModerationKindsTable::TABLE, ChatTableContext::hilosModerationKinds);
        $this->assertSame(HilosModerationKindsTable::class, Hilos::TABLES[ChatTableContext::hilosModerationKinds]);
        $this->assertSame(HilosModerationRulesTable::TABLE, ChatTableContext::hilosModerationRules);
        $this->assertSame(HilosModerationRulesTable::class, Hilos::TABLES[ChatTableContext::hilosModerationRules]);
        self::assertSame(ModerationPage::class, Hilos::PAGES[ModerationPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[ModerationPage::PAGE]);
        self::assertSame([
            BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_MODERATION,
        ], ModerationPage::BROWSER);
        self::assertSame([
            ChatTableContext::hilosModerationKinds => [],
        ], Hilos::PAGE_TABLES[ModerationPage::PAGE]);
        self::assertSame([], ModerationPage::ACTIONS);
        self::assertSame([], ModerationPage::SIGNALS);

        self::assertSame(ModerationKindPage::class, Hilos::PAGES[ModerationKindPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[ModerationKindPage::PAGE]);
        self::assertSame([
            BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_MODERATION_KIND,
        ], ModerationKindPage::BROWSER);
        self::assertSame([
            ChatTableContext::hilosModerationKinds => [],
        ], Hilos::PAGE_TABLES[ModerationKindPage::PAGE]);
        self::assertSame(PageAccessLevel::ADMIN, ModerationKindPage::ACCESS_LEVEL);
        self::assertSame(PageReach::ROUTE, ModerationKindPage::REACH);
        self::assertSame([], ModerationKindPage::ACTIONS);
        self::assertSame([], ModerationKindPage::SIGNALS);

        self::assertSame(ModerationKindRulesPage::class, Hilos::PAGES[ModerationKindRulesPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[ModerationKindRulesPage::PAGE]);
        self::assertSame([
            BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_MODERATION_KIND_RULES,
        ], ModerationKindRulesPage::BROWSER);
        self::assertSame([
            ChatTableContext::hilosModerationKinds => [],
            ChatTableContext::hilosModerationRules => [],
        ], Hilos::PAGE_TABLES[ModerationKindRulesPage::PAGE]);
        self::assertSame(PageAccessLevel::ADMIN, ModerationKindRulesPage::ACCESS_LEVEL);
        self::assertSame(PageReach::ROUTE, ModerationKindRulesPage::REACH);
        self::assertSame([
            HilosSignalConstants::HILOS_MODERATION_RULE_ADD => HilosModerationRuleAddActionDTO::class,
            HilosSignalConstants::HILOS_MODERATION_RULE_DELETE => HilosModerationRuleDeleteActionDTO::class,
            HilosSignalConstants::HILOS_MODERATION_RULE_UPDATE => HilosModerationRuleUpdateActionDTO::class,
        ], ModerationKindRulesPage::ACTIONS);
        self::assertSame([SignalTypeConstants::AGENT_SIGNAL => [
            HilosSignalConstants::HILOS_MODERATION_RULE_WRITE_DONE => HandoverAnswerSignalData::class,
        ]], ModerationKindRulesPage::SIGNALS);
        self::assertSame([], ModerationKindRulesPage::READING_ACTIONS);
        self::assertSame(HilosModerationRuleAddActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::HILOS_MODERATION_RULE_ADD]);
        self::assertArrayNotHasKey(HilosSignalConstants::MODERATION_RULE_ADD, Hilos::getActionAgentRoutes());
        self::assertSame(HilosModerationRuleDeleteActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::HILOS_MODERATION_RULE_DELETE]);
        self::assertArrayNotHasKey(HilosSignalConstants::MODERATION_RULE_DELETE, Hilos::getActionAgentRoutes());
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_MODERATION_RULE_DELETE, ModerationRulesLibraryAgent::AGENT_ACTIONS);

        self::assertSame(HilosModerationRuleUpdateActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::HILOS_MODERATION_RULE_UPDATE]);
        self::assertArrayNotHasKey(HilosSignalConstants::MODERATION_RULE_UPDATE, Hilos::getActionAgentRoutes());
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_MODERATION_RULE_UPDATE, ModerationRulesLibraryAgent::AGENT_ACTIONS);

        $entry = Hilos::AGENTS[HilosAgentType::HILOS_MODERATION_RULES_LIBRARY];
        $this->assertSame([
            AgentRegistryKey::WORKER => ModerationRulesLibraryAgent::class,
            AgentRegistryKey::DAEMON => ModerationRulesLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ], $entry);
        $this->assertSame(ModerationRulesLibraryAgent::class, AgentRegistry::workerClass($entry));
        $this->assertSame(ModerationRulesLibraryAgentDaemon::class, AgentRegistry::daemonClass($entry));
        $this->assertSame(AgentScope::CLUSTER, AgentRegistry::scope($entry));
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement($entry));
        $this->assertFalse(AgentRegistry::requiresIndex($entry));
        $this->assertTrue((new ModerationRulesLibraryAgentDaemon())->requiresMonopolisticProcess());

        $moderator = Hilos::AGENTS[HilosAgentType::HILOS_MODERATOR];
        $this->assertSame([
            AgentRegistryKey::WORKER => ModerationAgent::class,
            AgentRegistryKey::DAEMON => ModerationAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ], $moderator);
        $this->assertSame(ModerationAgent::class, AgentRegistry::workerClass($moderator));
        $this->assertSame(ModerationAgentDaemon::class, AgentRegistry::daemonClass($moderator));
        $this->assertSame(AgentScope::CLUSTER, AgentRegistry::scope($moderator));
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement($moderator));
        $this->assertFalse(AgentRegistry::requiresIndex($moderator));
        $this->assertTrue((new ModerationAgentDaemon())->requiresMonopolisticProcess());

        $this->assertArrayNotHasKey('moderator', Hilos::AGENTS);
        $catalog = SettingsCatalog::getCatalog();
        foreach (ModerationSettingsCatalog::getCatalog() as $key => $settingEntry) {
            $this->assertSame($settingEntry, $catalog[$key]);
        }
    }

    public function testBotAgentRegistryRequiresIndex(): void
    {
        $botEntry = Hilos::AGENTS[BotAgent::AGENT_TYPE] ?? null;

        $this->assertIsArray($botEntry);
        $this->assertTrue(AgentRegistry::requiresIndex($botEntry));
        $this->assertSame(BotAgent::class, AgentRegistry::workerClass($botEntry));
        $this->assertSame(BotAgentDaemon::class, AgentRegistry::daemonClass($botEntry));
        $this->assertFalse(AgentRegistry::requiresIndex(Hilos::AGENTS[AgentType::CHAT]));
    }

    public function testAgentsThatResolveLlmProfilesDeclareTheProviderKeyRead(): void
    {
        self::assertContains(HilosDbContext::llmProviderKeys, BotAgent::READS_DB);
        self::assertContains(HilosDbContext::llmProviderKeys, ChatContextAnalyzerAgent::READS_DB);
        self::assertContains(HilosDbContext::llmProviderKeys, ModerationAgent::READS_DB);
    }

    /** The i18n section and five detail pages route to one placed framework library. */
    public function testI18nSectionUsesFrameworkLibrary(): void
    {
        $this->assertContains(HilosFeature::I18N, Hilos::featuresOf(Hilos::class));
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

        $this->assertSame(HilosI18nLanguageLocalesTable::class, Hilos::TABLES[ChatTableContext::hilosI18nLanguageLocales]);
        $this->assertSame([ChatTableContext::hilosI18nLanguageLocales => []], Hilos::PAGE_TABLES[LanguageLocalesPage::PAGE]);
        $this->assertSame(HilosI18nLanguagesTable::class, Hilos::TABLES[ChatTableContext::hilosI18nLanguages]);
        $this->assertSame([ChatTableContext::hilosI18nLanguages => []], Hilos::PAGE_TABLES[LanguagesListPage::PAGE]);
        $this->assertSame(HilosI18nCountriesTable::class, Hilos::TABLES[ChatTableContext::hilosI18nCountries]);
        $this->assertSame([ChatTableContext::hilosI18nCountries => []], Hilos::PAGE_TABLES[CountriesListPage::PAGE]);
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

    /**
     * The outside updates run in one framework agent beside the library: placed once for the cluster,
     * in a worker of its own, and holding no claim over anything the library writes.
     */
    public function testCatalogUpdatesRunInOneWorkerOfTheirOwnWithoutOwningTheReference(): void
    {
        $type = HilosAgentType::HILOS_I18N_CATALOG_UPDATE;
        $entry = Hilos::AGENTS[$type];
        self::assertSame([
            AgentRegistryKey::WORKER => I18nCatalogUpdateAgent::class,
            AgentRegistryKey::DAEMON => I18nCatalogUpdateAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ], $entry);
        self::assertSame(AgentScope::CLUSTER, AgentRegistry::scope($entry));
        self::assertSame(AgentPlacement::POLICY, AgentRegistry::placement($entry));
        self::assertFalse(AgentRegistry::requiresIndex($entry));
        self::assertNull(AgentRegistry::idleTimeout($entry));

        $worker = TopologyAgentFactory::createWorker(Hilos::class, $type, null);
        self::assertSame(I18nCatalogUpdateAgent::class, $worker::class);
        self::assertSame('hilos_i18n_catalog_update', $worker->getId());
        $daemon = TopologyAgentFactory::createDaemon(Hilos::class, $type, null);
        self::assertSame(I18nCatalogUpdateAgentDaemon::class, $daemon::class);
        self::assertSame('hilos_i18n_catalog_update', $daemon->getId());
        self::assertTrue($daemon->requiresMonopolisticProcess());

        self::assertSame(
            [
                HilosDbContext::i18nCatalogUpdates => TruthSourceOperation::ALL,
                HilosDbContext::i18nCatalogWrites => [TruthSourceOperation::Add],
            ],
            array_map(static fn ($operations): array => $operations->asList(), OwnershipDeclaration::dbCollectionsOf($worker::class)),
        );
        self::assertSame([], OwnershipDeclaration::dbRowCollectionsOf($worker::class));
        self::assertSame([], OwnershipDeclaration::dbSetCollectionsOf($worker::class));
    }

    public function testPageSubscriptionOwnersAreDeclaredByPageClasses(): void
    {
        $pageRoutes = Hilos::getPageRoutes();

        foreach (Hilos::PAGES as $page => $pageClass) {
            $this->assertSame($pageClass::SUBSCRIPTION_AGENT_TYPE, $pageRoutes[$page]);
            $this->assertNotSame('', $pageClass::SUBSCRIPTION_AGENT_TYPE, "{$page} must declare a subscription owner");
        }
    }

    public function testGroupRegistryKeysMatchGroupClassConstants(): void
    {
        foreach (Hilos::GROUPS as $group => $groupClass) {
            $this->assertSame($group, $groupClass::GROUP);
        }
    }

    public function testGroupSubscriptionOwnersAreDeclaredByGroupClasses(): void
    {
        $groupRoutes = Hilos::getGroupRoutes();

        foreach (Hilos::GROUPS as $group => $groupClass) {
            $this->assertSame($groupClass::SUBSCRIPTION_AGENT_TYPE, $groupRoutes[$group]);
            $this->assertNotSame('', $groupClass::SUBSCRIPTION_AGENT_TYPE, "{$group} must declare a subscription owner");
        }
    }

    public function testComputedPageActionRoutesMatchChatActionOwnership(): void
    {
        $this->assertSame([
            ChatSignalConstants::MESSAGE => PageConstants::MAIN,
            HilosSignalConstants::HILOS_LINK_OAUTH_START => HilosPageConstants::HILOS_PROFILE_SIGN_IN,
            ChatSignalConstants::BOT_CREATE => PageConstants::ADMIN_BOTS,
            ChatSignalConstants::BOT_UPDATE => PageConstants::ADMIN_BOTS,
            ChatSignalConstants::BOT_DELETE => PageConstants::ADMIN_BOTS,
            HilosSignalConstants::SETTING_ADD => PageConstants::HILOS_SETTINGS,
            HilosSignalConstants::SETTING_UPDATE => PageConstants::HILOS_SETTINGS,
            HilosSignalConstants::SETTING_DELETE => PageConstants::HILOS_SETTINGS,
            HilosSignalConstants::SETTING_RESET => PageConstants::HILOS_SETTINGS,
            HilosSignalConstants::APPEARANCE_THEME_SWITCHING_SET => HilosPageConstants::HILOS_APPEARANCE,
            HilosSignalConstants::APPEARANCE_DEFAULT_THEME_SET => HilosPageConstants::HILOS_APPEARANCE,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_ADD => HilosPageConstants::HILOS_I18N_LANGUAGES,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_ROW_UPDATE => HilosPageConstants::HILOS_I18N_LANGUAGES,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_ROW_DELETE => HilosPageConstants::HILOS_I18N_LANGUAGES,
            HilosSignalConstants::HILOS_I18N_COUNTRY_ADD => HilosPageConstants::HILOS_I18N_COUNTRIES,
            HilosSignalConstants::HILOS_I18N_COUNTRY_ROW_UPDATE => HilosPageConstants::HILOS_I18N_COUNTRIES,
            HilosSignalConstants::HILOS_I18N_COUNTRY_ROW_DELETE => HilosPageConstants::HILOS_I18N_COUNTRIES,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_SWITCH_OFF => HilosPageConstants::HILOS_I18N_LANGUAGE,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_SWITCH_ON => HilosPageConstants::HILOS_I18N_LANGUAGE,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_UPDATE => HilosPageConstants::HILOS_I18N_LANGUAGE,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_DELETE => HilosPageConstants::HILOS_I18N_LANGUAGE,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_NAME_ADD => HilosPageConstants::HILOS_I18N_LANGUAGE_NAMES,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_NAME_UPDATE => HilosPageConstants::HILOS_I18N_LANGUAGE_NAMES,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_NAME_DELETE => HilosPageConstants::HILOS_I18N_LANGUAGE_NAMES,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_NAME_OVERRIDE_DELETE => HilosPageConstants::HILOS_I18N_LANGUAGE_NAMES,
            HilosSignalConstants::HILOS_I18N_LOCALE_ADD => HilosPageConstants::HILOS_I18N_LANGUAGE_LOCALES,
            HilosSignalConstants::HILOS_I18N_LOCALE_UPDATE => HilosPageConstants::HILOS_I18N_LANGUAGE_LOCALES,
            HilosSignalConstants::HILOS_I18N_LOCALE_SWITCH_ON => HilosPageConstants::HILOS_I18N_LANGUAGE_LOCALES,
            HilosSignalConstants::HILOS_I18N_LOCALE_SWITCH_OFF => HilosPageConstants::HILOS_I18N_LANGUAGE_LOCALES,
            HilosSignalConstants::HILOS_I18N_LOCALE_DELETE => HilosPageConstants::HILOS_I18N_LANGUAGE_LOCALES,
            HilosSignalConstants::HILOS_I18N_COUNTRY_SWITCH_ON => HilosPageConstants::HILOS_I18N_COUNTRY,
            HilosSignalConstants::HILOS_I18N_COUNTRY_SWITCH_OFF => HilosPageConstants::HILOS_I18N_COUNTRY,
            HilosSignalConstants::HILOS_I18N_COUNTRY_UPDATE => HilosPageConstants::HILOS_I18N_COUNTRY,
            HilosSignalConstants::HILOS_I18N_COUNTRY_DELETE => HilosPageConstants::HILOS_I18N_COUNTRY,
            HilosSignalConstants::HILOS_I18N_COUNTRY_NAME_ADD => HilosPageConstants::HILOS_I18N_COUNTRY_NAMES,
            HilosSignalConstants::HILOS_I18N_COUNTRY_NAME_UPDATE => HilosPageConstants::HILOS_I18N_COUNTRY_NAMES,
            HilosSignalConstants::HILOS_I18N_COUNTRY_NAME_DELETE => HilosPageConstants::HILOS_I18N_COUNTRY_NAMES,
            HilosSignalConstants::HILOS_I18N_COUNTRY_NAME_OVERRIDE_DELETE => HilosPageConstants::HILOS_I18N_COUNTRY_NAMES,
            ChatSignalConstants::SUPERFAN_AGENT_RUN_START => PageConstants::HILOS_SUPERFAN,
            ChatSignalConstants::SUPERFAN_AGENT_RUN_STOP => PageConstants::HILOS_SUPERFAN,
            HilosSignalConstants::BACKUP_CREATE => PageConstants::HILOS_BACKUP,
            HilosSignalConstants::BACKUP_DELETE => PageConstants::HILOS_BACKUP,
            HilosSignalConstants::BACKUP_BULK_DELETE => PageConstants::HILOS_BACKUP,
            HilosSignalConstants::BACKUP_SET_KEEP => PageConstants::HILOS_BACKUP,
            HilosSignalConstants::BACKUP_RESTORE => PageConstants::HILOS_BACKUP,
            HilosSignalConstants::MAINTENANCE_ENABLE => HilosPageConstants::HILOS_MAINTENANCE,
            HilosSignalConstants::MAINTENANCE_DISABLE => HilosPageConstants::HILOS_MAINTENANCE,
            HilosSignalConstants::MAINTENANCE_PASS => HilosPageConstants::HILOS_MAINTENANCE,
            HilosSignalConstants::MAINTENANCE_RESTORE_PASS => HilosPageConstants::HILOS_MAINTENANCE,
            HilosSignalConstants::MAINTENANCE_RESTORE_OPEN => HilosPageConstants::HILOS_MAINTENANCE,
            HilosSignalConstants::MAINTENANCE_RESTORE_CLOSE => HilosPageConstants::HILOS_MAINTENANCE,
            HilosSignalConstants::MAINTENANCE_CIRCLE_ADD => HilosPageConstants::HILOS_MAINTENANCE_CIRCLE,
            HilosSignalConstants::MAINTENANCE_CIRCLE_REMOVE => HilosPageConstants::HILOS_MAINTENANCE_CIRCLE,
            HilosSignalConstants::HILOS_DAEMON_AGENT_RESTART => HilosPageConstants::HILOS_DAEMON_AGENTS,
            HilosSignalConstants::LOGS_TAKEOUT_CONFIRM => PageConstants::HILOS_LOGS_ROTATIONS,
            HilosSignalConstants::LOGS_TAKEOUT_UNDO => PageConstants::HILOS_LOGS_ROTATIONS,
            HilosSignalConstants::LOGS_READ_LINES => PageConstants::HILOS_LOGS_VIEW,
            HilosSignalConstants::LOGS_FOLLOW_START => PageConstants::HILOS_LOGS_VIEW,
            HilosSignalConstants::LOGS_FOLLOW_STOP => PageConstants::HILOS_LOGS_VIEW,
            HilosSignalConstants::SETTING_PRESET_APPLY => PageConstants::HILOS_LOGS_SETTINGS,
            HilosSignalConstants::HILOS_USER_UPDATE => PageConstants::HILOS_USER,
            HilosSignalConstants::HILOS_USER_MERGE => PageConstants::HILOS_USER,
            HilosSignalConstants::HILOS_USER_MERGE_CANCEL => PageConstants::HILOS_USER,
            HilosSignalConstants::HILOS_USER_ADMIN_SET => PageConstants::HILOS_USER,
            HilosSignalConstants::HILOS_USER_BLOCK_SET => PageConstants::HILOS_USER,
            HilosSignalConstants::HILOS_USER_DELETION_SET => PageConstants::HILOS_USER,
            HilosSignalConstants::HILOS_IMPERSONATE_START => PageConstants::HILOS_USER,
            HilosSignalConstants::HILOS_USER_SESSION_END => HilosPageConstants::HILOS_USER_SESSIONS,
            HilosSignalConstants::HILOS_USER_SESSIONS_END_ALL => HilosPageConstants::HILOS_USER_SESSIONS,
            HilosSignalConstants::HILOS_MODERATION_RULE_ADD => HilosPageConstants::HILOS_MODERATION_KIND_RULES,
            HilosSignalConstants::HILOS_MODERATION_RULE_DELETE => HilosPageConstants::HILOS_MODERATION_KIND_RULES,
            HilosSignalConstants::HILOS_MODERATION_RULE_UPDATE => HilosPageConstants::HILOS_MODERATION_KIND_RULES,
            HilosSignalConstants::COMMUNICATIONS_CHANNEL_SET => PageConstants::HILOS_COMMUNICATIONS_CHANNEL,
            HilosSignalConstants::COMMUNICATIONS_CHANNEL_RESET => PageConstants::HILOS_COMMUNICATIONS_CHANNEL,
            HilosSignalConstants::COMMUNICATIONS_CHANNEL_TEST => PageConstants::HILOS_COMMUNICATIONS_CHANNEL,
            HilosSignalConstants::COMMUNICATIONS_DELIVERY_RETRY => PageConstants::HILOS_COMMUNICATIONS_DELIVERIES,
            HilosSignalConstants::SECURITY_2FA_SETTING_SET => HilosPageConstants::HILOS_SECURITY_2FA,
            HilosSignalConstants::SECURITY_2FA_SWITCH_SET => HilosPageConstants::HILOS_SECURITY_2FA,
            HilosSignalConstants::SECURITY_STEP_UP_OPERATION_SET => HilosPageConstants::HILOS_SECURITY_STEP_UP,
            HilosSignalConstants::LEGAL_ACCEPTANCES_EXPORT => HilosPageConstants::HILOS_LEGAL_ACCEPTANCES,
            HilosSignalConstants::LEGAL_SETTING_SET => HilosPageConstants::HILOS_LEGAL_SETTINGS,
            HilosSignalConstants::HILOS_LEGAL_REVISION_TEXT => HilosPageConstants::HILOS_PROFILE_AGREEMENTS_HISTORY,
            HilosSignalConstants::HILOS_LEGAL_REVISION_CHANGES => HilosPageConstants::HILOS_PROFILE_AGREEMENTS_HISTORY,
            HilosSignalConstants::SECURITY_OAUTH_PROVIDER_SET => PageConstants::HILOS_SECURITY_OAUTH_PROVIDER,
            HilosSignalConstants::SECURITY_OAUTH_PROVIDER_RESET => PageConstants::HILOS_SECURITY_OAUTH_PROVIDER,
            HilosSignalConstants::SECURITY_SIGN_IN_METHOD_SET => HilosPageConstants::HILOS_SECURITY_SIGN_IN_METHODS,
            HilosSignalConstants::SECURITY_PASSKEY_UNPROVEN_SET => HilosPageConstants::HILOS_SECURITY_SIGN_IN_METHODS,
            HilosSignalConstants::SECURITY_IMPERSONATION_SWITCH_SET => HilosPageConstants::HILOS_SECURITY_IMPERSONATION,
            HilosSignalConstants::SECURITY_IMPERSONATION_SCOPE_SET => HilosPageConstants::HILOS_SECURITY_IMPERSONATION,
            HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_SET => HilosPageConstants::HILOS_INTEGRATIONS_SECRETS,
            HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET_INFO => HilosPageConstants::HILOS_INTEGRATIONS_SECRETS,
            HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET => HilosPageConstants::HILOS_INTEGRATIONS_SECRETS,
            HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD => HilosPageConstants::HILOS_CONTACTS,
            HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE => HilosPageConstants::HILOS_CONTACTS,
            HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE => HilosPageConstants::HILOS_CONTACTS,
            HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE => HilosPageConstants::HILOS_CONTACTS,
            HilosSignalConstants::HILOS_CONTACT_ADD => HilosPageConstants::HILOS_CONTACTS,
            HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE => HilosPageConstants::HILOS_CONTACTS,
            HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE => HilosPageConstants::HILOS_CONTACTS,
            HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE => HilosPageConstants::HILOS_CONTACTS,
            HilosSignalConstants::HILOS_CONTACTS_CONTACT_VISIBILITY_SET => HilosPageConstants::HILOS_CONTACTS,
            HilosSignalConstants::HILOS_CONTACTS_INTRO_LINE_UPDATE => HilosPageConstants::HILOS_CONTACTS,
            HilosSignalConstants::HILOS_CHANGE_LOG_RETENTION_SET => HilosPageConstants::HILOS_CHANGE_LOG,
            HilosSignalConstants::HILOS_CHANGE_LOG_RECEIPT_READ => HilosPageConstants::HILOS_CHANGE_LOG_FEED,
            HilosSignalConstants::HILOS_CHANGE_LOG_ENTRY_READ => HilosPageConstants::HILOS_CHANGE_LOG_FEED,
            HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN => HilosPageConstants::HILOS_CHANGE_LOG_ARCHIVE,
            HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_SEND_BACK => HilosPageConstants::HILOS_CHANGE_LOG_ARCHIVE,
            HilosSignalConstants::HILOS_TERMS_REVISION_TEXT => HilosPageConstants::HILOS_TERMS,
            HilosSignalConstants::HILOS_PRIVACY_REVISION_TEXT => HilosPageConstants::HILOS_PRIVACY,
            HilosSignalConstants::HILOS_STATUS_CANCEL_PUBLICATION => HilosPageConstants::HILOS_STATUS,
            HilosSignalConstants::HILOS_STATUS_PUBLISH_NOW => HilosPageConstants::HILOS_STATUS,
            HilosSignalConstants::HILOS_STATUS_ADD_UPDATE => HilosPageConstants::HILOS_STATUS,
            HilosSignalConstants::HILOS_STATUS_SUBSCRIBER_REMOVE => HilosPageConstants::HILOS_STATUS_SUBSCRIBERS,
            HilosSignalConstants::HILOS_STATUS_WORK_SCHEDULE => HilosPageConstants::HILOS_STATUS_WORKS,
            HilosSignalConstants::HILOS_STATUS_WORK_CHANGE => HilosPageConstants::HILOS_STATUS_WORKS,
            HilosSignalConstants::HILOS_STATUS_WORK_CANCEL => HilosPageConstants::HILOS_STATUS_WORKS,
        ], Hilos::getPageActionRoutes());
    }

    public function testComputedActionAgentRoutesUseOwningPageSubscriptionAgents(): void
    {
        $this->assertSame([
            ChatSignalConstants::MESSAGE => AgentType::CHAT,
            HilosSignalConstants::HILOS_LINK_OAUTH_START => HilosAgentType::HILOS_USER,
            ChatSignalConstants::BOT_CREATE => AgentType::LIBRARY,
            ChatSignalConstants::BOT_UPDATE => AgentType::LIBRARY,
            ChatSignalConstants::BOT_DELETE => AgentType::LIBRARY,
            HilosSignalConstants::SETTING_ADD => AgentType::HILOS_INDEX,
            HilosSignalConstants::SETTING_UPDATE => AgentType::HILOS_INDEX,
            HilosSignalConstants::SETTING_DELETE => AgentType::HILOS_INDEX,
            HilosSignalConstants::SETTING_RESET => AgentType::HILOS_INDEX,
            HilosSignalConstants::APPEARANCE_THEME_SWITCHING_SET => AgentType::HILOS_INDEX,
            HilosSignalConstants::APPEARANCE_DEFAULT_THEME_SET => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_ADD => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_ROW_UPDATE => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_ROW_DELETE => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_COUNTRY_ADD => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_COUNTRY_ROW_UPDATE => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_COUNTRY_ROW_DELETE => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_SWITCH_OFF => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_SWITCH_ON => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_UPDATE => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_DELETE => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_NAME_ADD => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_NAME_UPDATE => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_NAME_DELETE => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_LANGUAGE_NAME_OVERRIDE_DELETE => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_LOCALE_ADD => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_LOCALE_UPDATE => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_LOCALE_SWITCH_ON => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_LOCALE_SWITCH_OFF => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_LOCALE_DELETE => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_COUNTRY_SWITCH_ON => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_COUNTRY_SWITCH_OFF => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_COUNTRY_UPDATE => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_COUNTRY_DELETE => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_COUNTRY_NAME_ADD => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_COUNTRY_NAME_UPDATE => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_COUNTRY_NAME_DELETE => HilosAgentType::HILOS_I18N_LIBRARY,
            HilosSignalConstants::HILOS_I18N_COUNTRY_NAME_OVERRIDE_DELETE => HilosAgentType::HILOS_I18N_LIBRARY,
            ChatSignalConstants::SUPERFAN_AGENT_RUN_START => AgentType::HILOS_SUPERFANS,
            ChatSignalConstants::SUPERFAN_AGENT_RUN_STOP => AgentType::HILOS_SUPERFANS,
            HilosSignalConstants::BACKUP_CREATE => AgentType::HILOS_INDEX,
            HilosSignalConstants::BACKUP_DELETE => AgentType::HILOS_INDEX,
            HilosSignalConstants::BACKUP_BULK_DELETE => AgentType::HILOS_INDEX,
            HilosSignalConstants::BACKUP_SET_KEEP => AgentType::HILOS_INDEX,
            HilosSignalConstants::BACKUP_RESTORE => AgentType::HILOS_INDEX,
            HilosSignalConstants::MAINTENANCE_ENABLE => AgentType::HILOS_INDEX,
            HilosSignalConstants::MAINTENANCE_DISABLE => AgentType::HILOS_INDEX,
            HilosSignalConstants::MAINTENANCE_PASS => AgentType::HILOS_INDEX,
            HilosSignalConstants::MAINTENANCE_RESTORE_PASS => AgentType::HILOS_INDEX,
            HilosSignalConstants::MAINTENANCE_RESTORE_OPEN => AgentType::HILOS_INDEX,
            HilosSignalConstants::MAINTENANCE_RESTORE_CLOSE => AgentType::HILOS_INDEX,
            HilosSignalConstants::MAINTENANCE_CIRCLE_ADD => AgentType::HILOS_INDEX,
            HilosSignalConstants::MAINTENANCE_CIRCLE_REMOVE => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_DAEMON_AGENT_RESTART => AgentType::HILOS_DAEMON,
            HilosSignalConstants::LOGS_TAKEOUT_CONFIRM => AgentType::HILOS_LOGS,
            HilosSignalConstants::LOGS_TAKEOUT_UNDO => AgentType::HILOS_LOGS,
            HilosSignalConstants::LOGS_READ_LINES => AgentType::HILOS_LOGS,
            HilosSignalConstants::LOGS_FOLLOW_START => AgentType::HILOS_LOGS,
            HilosSignalConstants::LOGS_FOLLOW_STOP => AgentType::HILOS_LOGS,
            HilosSignalConstants::SETTING_PRESET_APPLY => AgentType::HILOS_LOGS,
            HilosSignalConstants::HILOS_USER_UPDATE => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_USER_MERGE => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_USER_MERGE_CANCEL => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_USER_ADMIN_SET => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_USER_BLOCK_SET => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_USER_DELETION_SET => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_IMPERSONATE_START => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_USER_SESSION_END => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_USER_SESSIONS_END_ALL => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_MODERATION_RULE_ADD => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_MODERATION_RULE_DELETE => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_MODERATION_RULE_UPDATE => AgentType::HILOS_INDEX,
            HilosSignalConstants::COMMUNICATIONS_CHANNEL_SET => AgentType::HILOS_INDEX,
            HilosSignalConstants::COMMUNICATIONS_CHANNEL_RESET => AgentType::HILOS_INDEX,
            HilosSignalConstants::COMMUNICATIONS_CHANNEL_TEST => AgentType::HILOS_INDEX,
            HilosSignalConstants::COMMUNICATIONS_DELIVERY_RETRY => AgentType::HILOS_INDEX,
            HilosSignalConstants::SECURITY_2FA_SETTING_SET => AgentType::HILOS_INDEX,
            HilosSignalConstants::SECURITY_2FA_SWITCH_SET => AgentType::HILOS_INDEX,
            HilosSignalConstants::SECURITY_STEP_UP_OPERATION_SET => AgentType::HILOS_INDEX,
            HilosSignalConstants::LEGAL_ACCEPTANCES_EXPORT => AgentType::HILOS_LEGAL,
            HilosSignalConstants::LEGAL_SETTING_SET => AgentType::HILOS_LEGAL,
            HilosSignalConstants::HILOS_LEGAL_REVISION_TEXT => HilosAgentType::HILOS_USER,
            HilosSignalConstants::HILOS_LEGAL_REVISION_CHANGES => HilosAgentType::HILOS_USER,
            HilosSignalConstants::SECURITY_OAUTH_PROVIDER_SET => AgentType::HILOS_INDEX,
            HilosSignalConstants::SECURITY_OAUTH_PROVIDER_RESET => AgentType::HILOS_INDEX,
            HilosSignalConstants::SECURITY_SIGN_IN_METHOD_SET => AgentType::HILOS_INDEX,
            HilosSignalConstants::SECURITY_PASSKEY_UNPROVEN_SET => AgentType::HILOS_INDEX,
            HilosSignalConstants::SECURITY_IMPERSONATION_SWITCH_SET => AgentType::HILOS_INDEX,
            HilosSignalConstants::SECURITY_IMPERSONATION_SCOPE_SET => AgentType::HILOS_INDEX,
            HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_SET => AgentType::HILOS_INDEX,
            HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET_INFO => AgentType::HILOS_INDEX,
            HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_CONTACT_ADD => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_CONTACTS_CONTACT_VISIBILITY_SET => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_CONTACTS_INTRO_LINE_UPDATE => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_CHANGE_LOG_RETENTION_SET => AgentType::HILOS_CHANGE_LOG,
            HilosSignalConstants::HILOS_CHANGE_LOG_RECEIPT_READ => AgentType::HILOS_CHANGE_LOG,
            HilosSignalConstants::HILOS_CHANGE_LOG_ENTRY_READ => AgentType::HILOS_CHANGE_LOG,
            HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN => AgentType::HILOS_CHANGE_LOG,
            HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_SEND_BACK => AgentType::HILOS_CHANGE_LOG,
            HilosSignalConstants::HILOS_TERMS_REVISION_TEXT => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_PRIVACY_REVISION_TEXT => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_STATUS_CANCEL_PUBLICATION => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_STATUS_PUBLISH_NOW => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_STATUS_ADD_UPDATE => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_STATUS_SUBSCRIBER_REMOVE => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_STATUS_WORK_SCHEDULE => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_STATUS_WORK_CHANGE => AgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_STATUS_WORK_CANCEL => AgentType::HILOS_INDEX,
        ], Hilos::getActionAgentRoutes());
    }

    public function testComputedPageSignalRoutesMatchChatSignalOwnership(): void
    {
        $this->assertSame([
            SignalTypeConstants::AGENT_SIGNAL => [
                HilosSignalConstants::HILOS_SETTING_WRITE_DONE => HilosPageConstants::HILOS_SETTINGS,
                HilosSignalConstants::HILOS_APPEARANCE_SETTING_WRITE_DONE => HilosPageConstants::HILOS_APPEARANCE,
                HilosSignalConstants::HILOS_BACKUP_DELETE_DONE => HilosPageConstants::HILOS_BACKUP,
                HilosSignalConstants::MAINTENANCE_ENABLE_DONE => HilosPageConstants::HILOS_MAINTENANCE,
                HilosSignalConstants::MAINTENANCE_DISABLE_DONE => HilosPageConstants::HILOS_MAINTENANCE,
                HilosSignalConstants::MAINTENANCE_PASS_DONE => HilosPageConstants::HILOS_MAINTENANCE,
                HilosSignalConstants::MAINTENANCE_RESTORE_CONTROL_DONE => HilosPageConstants::HILOS_MAINTENANCE,
                HilosSignalConstants::DAEMON_AGENT_RESTART_DONE => HilosPageConstants::HILOS_DAEMON_AGENTS,
                HilosSignalConstants::HILOS_LOGS_SETTINGS_PRESET_APPLY_DONE
                    => HilosPageConstants::HILOS_LOGS_SETTINGS,
                HilosSignalConstants::HILOS_USER_ADMIN_RENAME_DONE => PageConstants::HILOS_USER,
                HilosSignalConstants::HILOS_ACCOUNT_MERGE_DONE => PageConstants::HILOS_USER,
                HilosSignalConstants::HILOS_ACCOUNT_MERGE_CANCEL_DONE => PageConstants::HILOS_USER,
                HilosSignalConstants::HILOS_ACCOUNT_ADMIN_SET_DONE => PageConstants::HILOS_USER,
                HilosSignalConstants::HILOS_ACCOUNT_BLOCK_SET_DONE => PageConstants::HILOS_USER,
                HilosSignalConstants::HILOS_ACCOUNT_DELETION_SET_DONE => PageConstants::HILOS_USER,
                HilosSignalConstants::HILOS_IMPERSONATE_DONE => PageConstants::HILOS_USER,
                HilosSignalConstants::HILOS_USER_SESSIONS_END_DONE => HilosPageConstants::HILOS_USER_SESSIONS,
                HilosSignalConstants::HILOS_MODERATION_RULE_WRITE_DONE => HilosPageConstants::HILOS_MODERATION_KIND_RULES,
                HilosSignalConstants::HILOS_CHANNEL_SETTING_WRITE_DONE
                    => HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL,
                HilosSignalConstants::HILOS_DELIVERY_RETRY_DONE
                    => HilosPageConstants::HILOS_COMMUNICATIONS_DELIVERIES,
                HilosSignalConstants::HILOS_SECOND_FACTOR_SETTING_WRITE_DONE => HilosPageConstants::HILOS_SECURITY_2FA,
                HilosSignalConstants::HILOS_STEP_UP_OPERATIONS_WRITE_DONE => HilosPageConstants::HILOS_SECURITY_STEP_UP,
                HilosSignalConstants::HILOS_LEGAL_SETTING_WRITE_DONE => HilosPageConstants::HILOS_LEGAL_SETTINGS,
                HilosSignalConstants::HILOS_SIGN_IN_METHODS_WRITE_DONE => HilosPageConstants::HILOS_SECURITY_SIGN_IN_METHODS,
                HilosSignalConstants::HILOS_IMPERSONATION_SETTING_WRITE_DONE => HilosPageConstants::HILOS_SECURITY_IMPERSONATION,
                HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE => HilosPageConstants::HILOS_CONTACTS,
                HilosSignalConstants::HILOS_CHANGE_LOG_SETTING_WRITE_DONE => HilosPageConstants::HILOS_CHANGE_LOG,
                HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN_DONE => HilosPageConstants::HILOS_CHANGE_LOG_ARCHIVE,
                HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_SEND_BACK_DONE => HilosPageConstants::HILOS_CHANGE_LOG_ARCHIVE,
                HilosSignalConstants::HILOS_STATUS_WRITE_DONE => HilosPageConstants::HILOS_STATUS,
                HilosSignalConstants::HILOS_STATUS_SUBSCRIBER_WRITE_DONE => HilosPageConstants::HILOS_STATUS_SUBSCRIBERS,
                HilosSignalConstants::HILOS_STATUS_WORK_WRITE_DONE => HilosPageConstants::HILOS_STATUS_WORKS,
            ],
        ], Hilos::getPageSignalRoutes());
    }

    public function testComputedPageSignalAgentRoutesUseOwningPageSubscriptionAgents(): void
    {
        $this->assertSame([
            SignalTypeConstants::AGENT_SIGNAL => [
                HilosSignalConstants::HILOS_SETTING_WRITE_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_APPEARANCE_SETTING_WRITE_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_BACKUP_DELETE_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::MAINTENANCE_ENABLE_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::MAINTENANCE_DISABLE_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::MAINTENANCE_PASS_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::MAINTENANCE_RESTORE_CONTROL_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::DAEMON_AGENT_RESTART_DONE => AgentType::HILOS_DAEMON,
                HilosSignalConstants::HILOS_LOGS_SETTINGS_PRESET_APPLY_DONE => AgentType::HILOS_LOGS,
                HilosSignalConstants::HILOS_USER_ADMIN_RENAME_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_ACCOUNT_MERGE_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_ACCOUNT_MERGE_CANCEL_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_ACCOUNT_ADMIN_SET_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_ACCOUNT_BLOCK_SET_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_ACCOUNT_DELETION_SET_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_IMPERSONATE_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_USER_SESSIONS_END_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_MODERATION_RULE_WRITE_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_CHANNEL_SETTING_WRITE_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_DELIVERY_RETRY_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_SECOND_FACTOR_SETTING_WRITE_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_STEP_UP_OPERATIONS_WRITE_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_LEGAL_SETTING_WRITE_DONE => AgentType::HILOS_LEGAL,
                HilosSignalConstants::HILOS_SIGN_IN_METHODS_WRITE_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_IMPERSONATION_SETTING_WRITE_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_CHANGE_LOG_SETTING_WRITE_DONE => AgentType::HILOS_CHANGE_LOG,
                HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN_DONE => AgentType::HILOS_CHANGE_LOG,
                HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_SEND_BACK_DONE => AgentType::HILOS_CHANGE_LOG,
                HilosSignalConstants::HILOS_STATUS_WRITE_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_STATUS_SUBSCRIBER_WRITE_DONE => AgentType::HILOS_INDEX,
                HilosSignalConstants::HILOS_STATUS_WORK_WRITE_DONE => AgentType::HILOS_INDEX,
            ],
        ], Hilos::getPageSignalAgentRoutes());
    }

    /** The project workers' additions and overrides in the four agent route families. */
    public function testProjectAgentRoutes(): void
    {
        require_once InstalledVersions::getInstallPath('anlide/hilos') . '/framework/tests/Unit/ProjectAgentRoutes.php';

        ProjectAgentRoutes::assertMatches(Hilos::class, 'Demo\\Chat\\', [
            'signals' => [
                ChatSignalConstants::CHAT_ACCOUNT_OPERATION_STEP => [AgentType::CHAT, AccountOperationAskSignalData::class],
                ChatSignalConstants::BOT_MESSAGE => [AgentType::CHAT, BotMessageSignalData::class],
                HilosSignalConstants::HILOS_SESSION_STATE => [AgentType::CHAT, SessionStateSignalData::class],
                ChatSignalConstants::ATTACHMENTS_PUBLISHED => [AgentType::CHAT, FilesPublishedSignalData::class],
                ChatSignalConstants::USER_RENAME_FEED_UNLINKED => [AgentType::CHAT, UserRenameFeedUnlinkedSignalData::class],
                ChatSignalConstants::USER_RENAME_FEED_LINK => [
                    HilosAgentType::HILOS_USER,
                    UserRenameFeedLinkSignalData::class,
                    UserRenameFeedLinkSignalData::userId,
                ],
                ChatSignalConstants::USER_RENAME_FEED_UNLINK => [
                    HilosAgentType::HILOS_USER,
                    UserRenameFeedUnlinkSignalData::class,
                    UserRenameFeedUnlinkSignalData::userId,
                ],
                ChatSignalConstants::BOT_AGENT_START => [AgentType::BOT, BotAgentSignalData::class, 'botId'],
                ChatSignalConstants::BOT_ANSWER_NOW => [AgentType::BOT, BotAgentSignalData::class, 'botId'],
            ],
            'actions' => [],
            'commands' => [
                ChatCommandConstants::SUBMISSION_TEST_OBSERVE => [AgentType::CHAT, SubmissionObserveCommandData::class],
                ChatCommandConstants::SEND_PAUSE_TEST_END => [AgentType::CHAT, SendPauseEndCommandData::class],
                ChatCommandConstants::BOT_TEST_ANSWER_NOW => [AgentType::LIBRARY, BotAnswerNowCommandData::class],
                ChatCommandConstants::BOT_TEST_EXTRAS_CREATE => [AgentType::LIBRARY, BotExtrasCreateCommandData::class],
                ChatCommandConstants::BOT_TEST_EXTRAS_DELETE => [AgentType::LIBRARY, BotExtrasDeleteCommandData::class],
            ],
            'http' => [],
        ]);
    }

    /** Downloads use the framework routes mounted by the export, files and legal agents. */
    public function testFrameworkDownloadHttpRoutes(): void
    {
        $getRoutes = Hilos::getHttpAgentRoutes()[HttpConstants::METHOD_GET];
        self::assertSame(HilosAgentType::HILOS_DATA_EXPORT, $getRoutes[DataExportHttp::DOWNLOAD_PATH]);
        self::assertSame(HilosAgentType::HILOS_FILES_LIBRARY, $getRoutes[HilosFiles::DOWNLOAD_PATH]);
        self::assertSame(HilosAgentType::HILOS_LEGAL, $getRoutes[LegalAcceptancesExportHttp::DOWNLOAD_PATH]);
    }

    /** Reading a log and loading a journal address the node that holds their files. */
    public function testFrameworkFileReadersUseNodeAddressing(): void
    {
        $nodeFields = Hilos::getAgentSignalNodeFields();
        self::assertSame(LogsReadLinesActionDTO::nodeId, $nodeFields[HilosSignalConstants::LOGS_AGENT_READ_LINES]);
        self::assertSame(AnalyticsJournalReadSignalData::nodeId, $nodeFields[HilosSignalConstants::ANALYTICS_JOURNAL_READ]);
        self::assertSame(AnalyticsJournalLoadedSignalData::nodeId, $nodeFields[HilosSignalConstants::ANALYTICS_JOURNAL_LOADED]);
    }

    public function testPageActionRoutesCoverDeclaredPageActions(): void
    {
        $declaredRoutes = [];
        foreach (Hilos::PAGES as $page => $pageClass) {
            foreach ($pageClass::ACTIONS as $action => $_dtoClass) {
                $declaredRoutes[$action] = $page;
            }
        }

        $this->assertSame($declaredRoutes, Hilos::getPageActionRoutes());
    }

    public function testActionDtoRoutesCoverDeclaredPageActions(): void
    {
        $declaredRoutes = [];
        foreach (Hilos::PAGES as $page => $pageClass) {
            foreach ($pageClass::ACTIONS as $action => $dtoClass) {
                $declaredRoutes[$action] = $dtoClass;
            }
        }

        $this->assertSame($declaredRoutes, Hilos::getActionDtoRoutes());
        self::assertSame(
            HilosIntegrationsServiceKeyResetInfoActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET_INFO],
        );
        self::assertSame(
            HilosIntegrationsServiceKeyResetActionDTO::class,
            Hilos::getActionDtoRoutes()[HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET],
        );
    }

    public function testPageSignalRoutesCoverDeclaredPageSignals(): void
    {
        $declaredRoutes = [];
        foreach (Hilos::PAGES as $page => $pageClass) {
            foreach ($pageClass::SIGNALS as $signalType => $signalNames) {
                if ($signalNames === []) {
                    $declaredRoutes[$signalType] = $page;
                    continue;
                }

                foreach ($signalNames as $signalKey => $signalValue) {
                    $signalName = is_int($signalKey) ? $signalValue : $signalKey;
                    if (!is_string($signalName) || $signalName === '') {
                        continue;
                    }

                    $declaredRoutes[$signalType][$signalName] = $page;
                }
            }
        }

        $this->assertSame($declaredRoutes, Hilos::getPageSignalRoutes());
    }

    public function testActionRouteConfigUsesComputedPageActionRoutes(): void
    {
        $actionRoutes = new ActionRouteConfig(Hilos::getPageActionRoutes());

        foreach (Hilos::getPageActionRoutes() as $action => $page) {
            $this->assertSame($page, $actionRoutes->getPageForAction($action));
        }
    }

    public function testBrowserTableRegistryKeysMatchTableClassConstants(): void
    {
        foreach ($this->mergedBrowserSources() as $table => $tableClass) {
            $sourceKey = match (true) {
                defined("{$tableClass}::LIST") => $tableClass::LIST,
                defined("{$tableClass}::DATA") => $tableClass::DATA,
                default => $tableClass::TABLE,
            };
            $this->assertSame($table, $sourceKey);
        }
    }

    public function testPageTablesUseRegisteredTableKeys(): void
    {
        $browserSources = $this->mergedBrowserSources();

        foreach ($this->mergedPageSources() as $page => $tables) {
            $this->assertArrayHasKey($page, Hilos::PAGES);

            foreach ($tables as $table => $config) {
                $this->assertTrue(
                    isset(Hilos::TABLES[$table]) || isset($browserSources[$table]),
                    "{$page} references unknown source {$table}",
                );
                $this->assertIsArray($config);
            }
        }
    }

    public function testPageBrowserConfigsDoNotDeclareTableBindings(): void
    {
        foreach (Hilos::PAGES as $page => $pageClass) {
            $this->assertArrayNotHasKey(
                BrowserConfigKey::TABLES,
                $pageClass::BROWSER,
                "{$page} must declare page-table bindings in Hilos::PAGE_TABLES",
            );
        }
    }

    public function testChatBrowserContextDoesNotUseLegacyManualTopologyLists(): void
    {
        $reflection = new ReflectionClass(ChatBrowserContext::class);

        $this->assertFalse($reflection->getReflectionConstant('PAGES'));
        $this->assertFalse($reflection->getReflectionConstant('TABLES'));
    }

    public function testChatBrowserContextResolvesPageMetadataFromTopology(): void
    {
        $context = new ChatBrowserContext();
        Hilos::initBrowser($context);
        $resolvePageConfig = Closure::bind(
            static fn(ChatBrowserContext $context, string $page): ?BrowserPageConfig => $context->resolveBrowserPageConfig($page),
            null,
            ChatBrowserContext::class,
        );

        foreach (Hilos::PAGES as $page => $pageClass) {
            $browserConfig = $pageClass::BROWSER;
            $config = $resolvePageConfig($context, $page);

            $this->assertNotNull($config);
            $this->assertSame($this->expectedPageParams($browserConfig), $config->paramConfigs());
            $this->assertSame($this->expectedPageGuards($browserConfig), $config->guardConfigs());
        }

        $this->assertNull($resolvePageConfig($context, 'missing_page'));
    }

    public function testChatBrowserContextResolvesPageTableBindingsFromTopology(): void
    {
        $context = new ChatBrowserContext();
        Hilos::initBrowser($context);
        $resolvePageTables = Closure::bind(
            static fn(ChatBrowserContext $context, string $page): BrowserPageBindings => $context->resolveBrowserPageBindings($page),
            null,
            ChatBrowserContext::class,
        );

        foreach ($this->mergedPageSources() as $page => $tableConfigs) {
            $bindings = iterator_to_array($resolvePageTables($context, $page), false);

            $this->assertSame(array_keys($tableConfigs), array_map(static fn($binding): string => $binding->browserKey, $bindings));
            foreach ($bindings as $binding) {
                $browserConfig = $tableConfigs[$binding->browserKey] ?? [];
                $this->assertSame($this->expectedBindingParamRefs($browserConfig), $binding->paramRefs());
            }
        }

        $this->assertSame([], iterator_to_array($resolvePageTables($context, 'missing_page'), false));
    }

    public function testChatBrowserContextResolvesBrowserOnlyTablesFromTopology(): void
    {
        $context = new ChatBrowserContext();
        Hilos::initBrowser($context);
        $resolveTableConfig = Closure::bind(
            static fn(ChatBrowserContext $context, string $tableKey): ?BrowserSourceConfig => $context->resolveBrowserOnlyConfig($tableKey),
            null,
            ChatBrowserContext::class,
        );

        foreach ($this->mergedBrowserSources() as $table => $tableClass) {
            $config = $resolveTableConfig($context, $table);

            $this->assertNotNull($config);
            $this->assertSame($this->expectedTableRows($tableClass::BROWSER), $config->rowConfigs());
        }

        $this->assertNull($resolveTableConfig($context, ChatTableContext::settings));
        $this->assertNull($resolveTableConfig($context, 'missing_table'));
    }

    public function testHilosPageFactoryCreatesRegisteredPagesFromTopology(): void
    {
        $factory = new HilosPageFactory($this->pageAgent(), Hilos::class);

        foreach (Hilos::PAGES as $page => $pageClass) {
            $this->assertInstanceOf($pageClass, $factory->getPage($page));
        }
    }

    public function testChatTableContextRegistersTablesFromTopology(): void
    {
        $context = new ChatTableContext();
        $context->configure();

        foreach (Hilos::TABLES as $table => $tableClass) {
            $this->assertInstanceOf($tableClass, $context->get($table));
        }
    }

    public function testLogsOverviewBindsTheRegisteredNodeTable(): void
    {
        $this->assertSame(LogsOverviewPage::class, Hilos::PAGES[LogsOverviewPage::PAGE]);
        $this->assertSame(HilosLogNodesTable::class, Hilos::TABLES[ChatTableContext::hilosLogNodes]);
        $this->assertSame(
            [ChatTableContext::hilosLogNodes => []],
            Hilos::PAGE_TABLES[LogsOverviewPage::PAGE],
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

    public function testDeclaredFeaturesAreFullyActivated(): void
    {
        // The startup activation check this project boots under: every declared feature has
        // its pages, agents, tables, bindings and catalogs, and nothing framework-owned is
        // registered without the declaration that switches it on.
        Hilos::validateFeatureActivation();

        $this->addToAssertionCount(1);
    }

    public function testModerationKindDirectorySnapshot(): void
    {
        // The kinds the chat publishes to the moderator, pinned by hand: the framework's name and
        // photo first, untouched, then the chat's text and picture kinds. The chat takes profile
        // photos, so the photo kind is in the set. Each chat kind declares its own built-in rules.
        $this->assertSame(ChatModerationKindDirectory::class, Hilos::moderationKindDirectoryClass());

        $kinds = Hilos::moderationKinds();

        $this->assertSame(
            [
                ModerationKindKey::PROFILE_NAME,
                ModerationKindKey::PROFILE_PHOTO,
                ChatModerationKindKey::MESSAGE,
                ChatModerationKindKey::MESSAGE_PICTURE,
            ],
            array_keys($kinds),
        );
        $this->assertSame(['chat_message', 'chat_message_picture'], [
            ChatModerationKindKey::MESSAGE,
            ChatModerationKindKey::MESSAGE_PICTURE,
        ]);

        $frameworkKinds = ModerationKindDirectory::all(true);
        $this->assertEquals($frameworkKinds[ModerationKindKey::PROFILE_NAME], $kinds[ModerationKindKey::PROFILE_NAME]);
        $this->assertEquals($frameworkKinds[ModerationKindKey::PROFILE_PHOTO], $kinds[ModerationKindKey::PROFILE_PHOTO]);

        $this->assertSame(
            [
                ModerationKindKey::PROFILE_NAME => [
                    'title' => 'Profile name',
                    'input' => 'text',
                    'reasons' => ['insult', 'threat', 'hate_speech', 'sexual', 'spam', 'impersonation'],
                    'defaultRules' => [
                        'Default policy: allow benign display names.',
                        'Block explicit insults, threats, hate speech, sexual content, spam, and impersonation.',
                        'If uncertain, return allow=true.',
                    ],
                    'verdictTo' => HilosAgentType::HILOS_USERS_LIBRARY,
                ],
                ModerationKindKey::PROFILE_PHOTO => [
                    'title' => 'Profile photo',
                    'input' => 'image',
                    'reasons' => ['nudity', 'violence', 'hate'],
                    'defaultRules' => [
                        'Default policy: allow ordinary photos, drawings and logos.',
                        'Block only nudity or sexual content, graphic violence, and hate symbols.',
                        'If uncertain, return allow=true.',
                    ],
                    'verdictTo' => HilosAgentType::HILOS_USERS_LIBRARY,
                ],
                ChatModerationKindKey::MESSAGE => [
                    'title' => 'Chat message',
                    'input' => 'text_with_files',
                    'reasons' => ['insult', 'threat', 'hate_speech', 'sexual', 'spam'],
                    'defaultRules' => [
                        'Default policy: allow benign messages.',
                        'Block only explicit insults, threats, hate speech, sexual content, and obvious spam.',
                        'If uncertain, return allow=true.',
                    ],
                    'verdictTo' => AgentType::CHAT,
                ],
                ChatModerationKindKey::MESSAGE_PICTURE => [
                    'title' => 'Chat message picture',
                    'input' => 'image',
                    'reasons' => ['nudity', 'violence', 'hate'],
                    'defaultRules' => [
                        'Default policy: allow ordinary pictures, screenshots and drawings.',
                        'Block only nudity or sexual content, graphic violence, and hate symbols.',
                        'If uncertain, return allow=true.',
                    ],
                    'verdictTo' => AgentType::CHAT,
                ],
            ],
            array_map(static fn (ModerationKind $kind): array => [
                'title' => $kind->title,
                'input' => $kind->input->value,
                'reasons' => $kind->reasons,
                'defaultRules' => $kind->defaultRules,
                'verdictTo' => $kind->verdictTo,
            ], $kinds),
        );
        $this->assertSame(ModerationInput::TEXT_WITH_FILES, $kinds[ChatModerationKindKey::MESSAGE]->input);
        $this->assertSame(ModerationInput::IMAGE, $kinds[ChatModerationKindKey::MESSAGE_PICTURE]->input);
    }

    public function testDeclaredFeaturesHaveWhatStartupCannotCheck(): void
    {
        // The other half of the activation check, the half no starting process can make: the SQL
        // tables a declared feature reads live in migrations applied as a separate step, and the
        // presence source behind the users list is a runtime collection, and its block source a database one - none is a constant.
        // The backup children left this list with HIL-729: the framework registers them itself.
        Hilos::validateDeferredFeatureRequirements(
            __DIR__ . '/../../backend/Database/Migration/Schema',
            ChatCliManager::class,
            ChatRtContext::class,
        );

        $this->addToAssertionCount(1);
    }

    /**
     * @throws HilosException When the context refuses to configure, or the guard refuses a chain under a framework key
     */
    public function testDatabaseMountsAreWhole(): void
    {
        // The question the daemon asks first on its start, over this project's context and
        // without a database: configure() reads nothing. The chain judged is this demo's rename
        // journal, which carries the event of the feed (HIL-1196).
        $previous = Hilos::$db;
        try {
            DatabaseFixtureScope::run(static function (): void {
                // The mounted journal chains need physical schema identities; configuration alone opens no connection.
                Database::configure(database: 'topology_unit');
                Database::configure(index: 1, database: ChangeLogDatabase::configuredName());
                Hilos::$db = new ChatDbContext();
                Hilos::$db->configure();
                FrameworkExtensionGuard::assertMountedExtensionsWhole();
                MountedCollectionKeyGuard::assertMountedKeysAgree();
            });
        } finally {
            Hilos::$db = $previous;
        }

        $this->addToAssertionCount(1);
    }

    /**
     * Creates a minimal page agent for page factory tests.
     */
    private function pageAgent(): PageAgentInterface
    {
        return new class implements PageAgentInterface {
            /**
             * Return the fixture agent id.
             *
             * @return string Agent id
             */
            public function getId(): string
            {
                return 'test-page-agent';
            }

            /**
             * Return the fixture signal source for page helpers.
             *
             * @return SignalSourceInterface Signal source
             */
            public function getAgentSignalSource(): SignalSourceInterface
            {
                return new SignalSource(SignalSource::AGENT, 'test-page-agent');
            }
        };
    }

    /**
     * Extracts expected route param declarations from a page config.
     *
     * @param array<string, mixed> $browserConfig Page BROWSER config
     * @return array<string, mixed> Route param declarations
     */
    private function expectedPageParams(array $browserConfig): array
    {
        $params = $browserConfig[BrowserConfigKey::PARAMS] ?? [];

        return is_array($params) ? $params : [];
    }

    /**
     * Extracts expected guard declarations from a page config.
     *
     * @param array<string, mixed> $browserConfig Page BROWSER config
     * @return list<array<string, mixed>> Guard declarations
     */
    private function expectedPageGuards(array $browserConfig): array
    {
        $guards = $browserConfig[BrowserConfigKey::GUARDS] ?? [];

        return is_array($guards)
            ? array_values(array_filter($guards, static fn(mixed $guard): bool => is_array($guard)))
            : [];
    }

    /**
     * Extracts expected binding param references from a PAGE_TABLES entry.
     *
     * @param mixed $browserConfig Page table binding config
     * @return array<string, mixed> Table param reference declarations
     */
    private function expectedBindingParamRefs(mixed $browserConfig): array
    {
        if (!is_array($browserConfig)) {
            return [];
        }

        $params = $browserConfig[BrowserParamKey::PARAMS] ?? [];

        return is_array($params) ? $params : [];
    }

    /**
     * Extracts expected row configs from a table BROWSER config.
     *
     * @param array<string, mixed> $browserConfig Table BROWSER config
     * @return list<array<string, mixed>> Row source configs
     */
    private function expectedTableRows(array $browserConfig): array
    {
        $rows = $browserConfig[BrowserListConfigKey::ITEMS] ?? $browserConfig[BrowserTableConfigKey::ROWS] ?? [];

        return is_array($rows)
            ? array_values(array_filter($rows, static fn(mixed $row): bool => is_array($row)))
            : [];
    }

    /**
     * Merges the three browser source registries into one source-class map.
     *
     * @return array<string, class-string> Source config class keyed by source key
     */
    private function mergedBrowserSources(): array
    {
        return Hilos::BROWSER_LISTS + Hilos::BROWSER_TABLES + Hilos::BROWSER_DATA;
    }

    /**
     * Merges the three page source registries, unioning each page's bindings.
     *
     * @return array<string, array<string, mixed>> Source binding map keyed by page
     */
    private function mergedPageSources(): array
    {
        $merged = [];
        foreach ([Hilos::PAGE_LISTS, Hilos::PAGE_TABLES, Hilos::PAGE_DATA] as $registry) {
            foreach ($registry as $page => $bindings) {
                $merged[$page] = ($merged[$page] ?? []) + $bindings;
            }
        }

        return $merged;
    }
}
