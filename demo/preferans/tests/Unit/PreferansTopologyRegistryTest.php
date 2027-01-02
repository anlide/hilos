<?php

declare(strict_types=1);

namespace Demo\Preferans\Tests\Unit;

use Composer\InstalledVersions;
use Hilos\Users\DTO\UserIdentityAddDoneSignalData;
use Hilos\Users\DTO\UserIdentityAddSignalData;
use Demo\Preferans\Browser\PreferansBrowserContext;
use Demo\Preferans\Pages\Hilos\ProfileDataPage;
use Demo\Preferans\Pages\Hilos\ProfilePage;
use Hilos\Database\Context\HilosDbContext;
use Demo\Preferans\Pages\Hilos\LicenseDependenciesPage;
use Demo\Preferans\Database\Pages\PageCatalog;
use Hilos\Database\Pages\HilosPageCatalog;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageReach;
use Demo\Preferans\Core\Daemon\PreferansWorkerManager;
use Demo\Preferans\Pages\Hilos\TermsHistoryPage;
use Demo\Preferans\Pages\Hilos\PrivacyHistoryPage;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Runtime\State\Item\HilosProfileNameChange;
use Demo\Preferans\Agents\Hilos\DemoHilosAnalyticsAgent;
use Demo\Preferans\Core\Agent\Daemon\Hilos\DemoHilosAnalyticsAgentDaemon;
use Demo\Preferans\Pages\Hilos\AnalyticsPage;
use Demo\Preferans\Pages\Hilos\Analytics\BrowserSessionsPage;
use Demo\Preferans\Pages\Hilos\Analytics\BrowserSessionPage;
use Demo\Preferans\Pages\Hilos\Analytics\PeoplePage;
use Demo\Preferans\Pages\Hilos\Analytics\PersonPage;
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

use Demo\Preferans\Agents\PreferansAgent;
use Demo\Preferans\Agents\Hilos\DataExportAgent;
use Demo\Preferans\Agents\Hilos\DemoHilosAgent;
use Demo\Preferans\Agents\Hilos\NotificationsLibraryAgent;
use Demo\Preferans\Agents\Hilos\SessionsLibraryAgent;
use Demo\Preferans\Agents\Hilos\UserAgent;
use Demo\Preferans\Agents\Hilos\UsersLibraryAgent;
use Demo\Preferans\Constants\AgentType;
use Demo\Preferans\Constants\PageConstants;
use Demo\Preferans\Core\Agent\Daemon\PreferansAgentDaemon;
use Demo\Preferans\Core\Agent\Daemon\Hilos\DemoHilosAgentDaemon;
use Demo\Preferans\Core\Agent\Daemon\Hilos\NotificationsLibraryAgentDaemon;
use Demo\Preferans\Core\Agent\Daemon\Hilos\SessionsLibraryAgentDaemon;
use Demo\Preferans\Core\Agent\Daemon\Hilos\UserAgentDaemon;
use Demo\Preferans\Core\Agent\Daemon\Hilos\UsersLibraryAgentDaemon;
use Demo\Preferans\Database\PreferansDbContext;
use Demo\Preferans\Database\Settings\PreferansSettingsCatalog;
use Demo\Preferans\Hilos;
use Hilos\Tests\Unit\ProjectAgentRoutes;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Demo\Preferans\Groups\Hilos\LanguagesGroup;
use Demo\Preferans\Groups\Hilos\NotificationsGroup;
use Demo\Preferans\Groups\Hilos\StringsGroup;
use Demo\Preferans\Pages\Hilos\AboutPage;
use Demo\Preferans\Pages\Hilos\DashboardPage;
use Demo\Preferans\Pages\Hilos\LicensePage;
use Demo\Preferans\Pages\Hilos\Communications\CommunicationsDeliveriesPage;
use Demo\Preferans\Pages\Hilos\Integrations\IntegrationsPage;
use Demo\Preferans\Pages\Hilos\Integrations\IntegrationsSecretsPage;
use Demo\Preferans\Pages\Hilos\PrivacyPage;
use Demo\Preferans\Pages\Hilos\ProfileNotificationsPage;
use Demo\Preferans\Pages\Hilos\SettingsPage;
use Demo\Preferans\Pages\Hilos\AppearancePage;
use Demo\Preferans\Pages\Hilos\TermsPage;
use Demo\Preferans\Pages\Hilos\Users\UserPage;
use Demo\Preferans\Pages\Hilos\Users\UsersPage;
use Demo\Preferans\Pages\MainPage;
use Demo\Preferans\Runtime\View\Context\PreferansRtContext;
use Demo\Preferans\Tables\HilosUser\HilosUsersTable;
use Demo\Preferans\Tables\PreferansTableContext;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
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
use Hilos\Database\Database;
use Hilos\Database\Schema\FrameworkExtensionGuard;
use Hilos\DataExport\DataExportAgentDaemon;
use Hilos\DataExport\DataExportHttp;
use Hilos\HilosException;
use Hilos\Theme\ThemeSettingsCatalog;
use Hilos\Tables\Analytics\HilosAnalyticsActionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionListTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsPeopleTable;
use Hilos\Tables\I18n\HilosI18nCountriesTable;
use Hilos\Tables\I18n\HilosI18nCountryNamesTable;
use Hilos\Tables\I18n\HilosI18nLanguageLocalesTable;
use Hilos\Tables\I18n\HilosI18nLanguageNamesTable;
use Hilos\Tables\I18n\HilosI18nLanguagesTable;
use Hilos\Tables\Legal\HilosPrivacyHistoryTable;
use Hilos\Tables\Legal\HilosTermsHistoryTable;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Tables\Appearance\HilosAppearanceSettingsTable;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Pages\Appearance\DTO\HilosAppearanceDefaultThemeSetActionDTO;
use Hilos\Pages\Appearance\DTO\HilosAppearanceThemeSwitchingSetActionDTO;
use Hilos\Pages\Communications\DTO\HilosDeliveryRetryActionDTO;
use Hilos\Tables\Communications\HilosNotificationDeliveriesTable;
use Hilos\Tables\Integrations\HilosIntegrationsServiceKeysTable;
use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Notification\Delivery\DeliveryChannelSettings;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Tables\Users\HilosUserDetailBrowserTable;
use Demo\Preferans\Pages\Hilos\I18nPage;
use Demo\Preferans\Pages\Hilos\I18n\Lists\LanguagesListPage;
use Demo\Preferans\Pages\Hilos\I18n\Details\CountryDetailPage;
use Demo\Preferans\Pages\Hilos\I18n\Details\CountryNamesPage;
use Demo\Preferans\Pages\Hilos\I18n\Details\LanguageDetailPage;
use Demo\Preferans\Pages\Hilos\I18n\Details\LanguageLocalesPage;
use Demo\Preferans\Pages\Hilos\I18n\Details\LanguageNamesPage;
use Demo\Preferans\Pages\Hilos\I18n\Lists\CountriesListPage;
use Hilos\I18n\Library\I18nLibraryAgent;
use Hilos\I18n\Browser\CountryCardBrowserData;
use Hilos\I18n\Browser\LanguageCardBrowserData;
use Hilos\I18n\Library\I18nLibraryAgentDaemon;
use Hilos\Pages\Profile\HilosProfileIdentitiesBrowserList;
use PHPUnit\Framework\TestCase;
use Hilos\Core\Agent\TopologyAgentFactory;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Demo\Preferans\Pages\Hilos\Contacts\ContactsPage;
use Demo\Preferans\Pages\Hilos\PublicContactsPage;
use Hilos\Constants\CliCommands;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\DTO\ContactsTestBlockClearCommandData;
use Hilos\Contacts\DTO\ContactsTestBlockCreateCommandData;
use Hilos\Contacts\DTO\ContactsTestContactClearCommandData;
use Hilos\Contacts\DTO\ContactsTestContactCreateCommandData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Feature\Definition\ContactsFeature;
use Hilos\Core\Feature\FeatureRegistry;
use Hilos\Database\Entity\Item\Contact;
use Hilos\Database\Entity\Item\ContactBlock;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\Pages\PageCatalogConstants;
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
 * Guards the project-level preferans topology registry.
 *
 * Guards the home, admin sections, notifications, sign-in registry.
 * Snapshots intentionally name every page and agent; a later activation must update them.
 */
final class PreferansTopologyRegistryTest extends TestCase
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

        $browser = new PreferansBrowserContext();
        $browser->bindHilosFacade(Hilos::class);
        $dbSources = $browser->dbSourceKeysOfPage(ProfileDataPage::PAGE);
        self::assertContains(PreferansDbContext::identities, $dbSources);
        self::assertContains(PreferansDbContext::passkeyCredentials, $dbSources);
        self::assertSame([PreferansRtContext::connections], $browser->rtSourceKeysOfPage(ProfileDataPage::PAGE));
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
        $manager = new ReflectionClass(PreferansWorkerManager::class)->newInstanceWithoutConstructor();
        $factory = new ReflectionMethod(PreferansWorkerManager::class, 'createPageSignalRouter');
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
            CommunicationsDeliveriesPage::PAGE => CommunicationsDeliveriesPage::class,
            IntegrationsPage::PAGE => IntegrationsPage::class,
            IntegrationsSecretsPage::PAGE => IntegrationsSecretsPage::class,
            ContactsPage::PAGE => ContactsPage::class,
            ProfileNotificationsPage::PAGE => ProfileNotificationsPage::class,
            ProfilePage::PAGE => ProfilePage::class,
            ProfileDataPage::PAGE => ProfileDataPage::class,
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
        ], Hilos::PAGES);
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
            Hilos::TABLES[PreferansTableContext::hilosIntegrationsServiceKeys],
        );
        self::assertSame(
            [PreferansTableContext::hilosIntegrationsServiceKeys => []],
            Hilos::PAGE_TABLES[IntegrationsSecretsPage::PAGE],
        );
        self::assertArrayNotHasKey(IntegrationsPage::PAGE, Hilos::PAGE_TABLES);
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

        $catalog = PreferansSettingsCatalog::getCatalog();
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
            AgentType::PREFERANS,
            AgentType::HILOS_INDEX,
            HilosAgentType::HILOS_DAEMON_NODE,
            HilosAgentType::HILOS_DAEMON_COLLECTOR,
            AgentType::HILOS_ANALYTICS,
            HilosAgentType::HILOS_ANALYTICS_JOURNAL,
            HilosAgentType::HILOS_ANALYTICS_WRITER,
            HilosAgentType::HILOS_ANALYTICS_VISITS,
            HilosAgentType::HILOS_DATA_EXPORT,
            HilosAgentType::HILOS_SESSIONS_LIBRARY,
            AgentType::HILOS_NOTIFICATIONS_LIBRARY,
            HilosAgentType::HILOS_SETTINGS_LIBRARY,
            HilosAgentType::HILOS_I18N_LIBRARY,
            HilosAgentType::HILOS_CONTACTS_LIBRARY,
            HilosAgentType::HILOS_USER,
            HilosAgentType::HILOS_USERS_LIBRARY,
            HilosAgentType::HILOS_MAIL,
        ], array_keys(Hilos::AGENTS));

        $node = Hilos::AGENTS[HilosAgentType::HILOS_DAEMON_NODE];
        $this->assertSame(DaemonNodeAgent::class, AgentRegistry::workerClass($node));
        $this->assertSame(DaemonNodeAgentDaemon::class, AgentRegistry::daemonClass($node));
        $this->assertSame(AgentScope::NODE, AgentRegistry::scope($node));

        $collector = Hilos::AGENTS[HilosAgentType::HILOS_DAEMON_COLLECTOR];
        $this->assertSame(DaemonCollectorAgent::class, AgentRegistry::workerClass($collector));
        $this->assertSame(DaemonCollectorAgentDaemon::class, AgentRegistry::daemonClass($collector));
        $this->assertSame(AgentScope::CLUSTER, AgentRegistry::scope($collector));
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement($collector));
        $this->assertFalse(AgentRegistry::requiresIndex($collector));
    }

    /** The i18n section and five detail pages route to one placed framework library. */
    public function testProjectAgentRoutes(): void
    {
        require_once InstalledVersions::getInstallPath('anlide/hilos') . '/framework/tests/Unit/ProjectAgentRoutes.php';

        ProjectAgentRoutes::assertMatches(Hilos::class, 'Demo\\Preferans\\', [
            'signals' => [
                HilosSignalConstants::HILOS_SESSION_STATE => [AgentType::PREFERANS, SessionStateSignalData::class],
            ],
            'actions' => [],
            'commands' => [],
            'http' => [],
        ]);
    }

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

        $this->assertSame(HilosI18nLanguageLocalesTable::class, Hilos::TABLES[PreferansTableContext::hilosI18nLanguageLocales]);
        $this->assertSame([PreferansTableContext::hilosI18nLanguageLocales => []], Hilos::PAGE_TABLES[LanguageLocalesPage::PAGE]);
        $this->assertSame(HilosI18nLanguagesTable::class, Hilos::TABLES[PreferansTableContext::hilosI18nLanguages]);
        $this->assertSame([PreferansTableContext::hilosI18nLanguages => []], Hilos::PAGE_TABLES[LanguagesListPage::PAGE]);
        $this->assertSame(HilosI18nCountriesTable::class, Hilos::TABLES[PreferansTableContext::hilosI18nCountries]);
        $this->assertSame([PreferansTableContext::hilosI18nCountries => []], Hilos::PAGE_TABLES[CountriesListPage::PAGE]);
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
        $this->assertSame(AgentType::PREFERANS, MainPage::SUBSCRIPTION_AGENT_TYPE);
        $entry = Hilos::AGENTS[AgentType::PREFERANS];
        $this->assertSame(PreferansAgent::class, AgentRegistry::workerClass($entry));
        $this->assertSame(PreferansAgentDaemon::class, AgentRegistry::daemonClass($entry));
        $this->assertFalse(AgentRegistry::requiresIndex($entry));
        $this->assertTrue((new PreferansAgentDaemon())->requiresMonopolisticProcess());
    }

    public function testHilosPagesAreOwnedByTheIndexAgent(): void
    {
        $hilosPages = [
            DashboardPage::class,
            SettingsPage::class,
            CommunicationsDeliveriesPage::class,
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
            HilosFeature::AUTH,
            HilosFeature::SETTINGS,
            HilosFeature::I18N,
            HilosFeature::ANALYTICS,
            HilosFeature::HILOS_USERS,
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

    public function testSettingsAndUsersAdminFeaturesAreActivated(): void
    {
        $this->assertSame([
            PreferansTableContext::settings => HilosSettingsTable::class,
            PreferansTableContext::hilosAppearanceSettings => HilosAppearanceSettingsTable::class,
            PreferansTableContext::hilosUsers => HilosUsersTable::class,
            PreferansTableContext::hilosNotificationDeliveries => HilosNotificationDeliveriesTable::class,
            PreferansTableContext::hilosIntegrationsServiceKeys => HilosIntegrationsServiceKeysTable::class,
            PreferansTableContext::hilosTermsHistory => HilosTermsHistoryTable::class,
            PreferansTableContext::hilosPrivacyHistory => HilosPrivacyHistoryTable::class,
            PreferansTableContext::hilosI18nLanguageNames => HilosI18nLanguageNamesTable::class,
            PreferansTableContext::hilosI18nCountryNames => HilosI18nCountryNamesTable::class,
            PreferansTableContext::hilosI18nLanguageLocales => HilosI18nLanguageLocalesTable::class,
            PreferansTableContext::hilosI18nLanguages => HilosI18nLanguagesTable::class,
            PreferansTableContext::hilosI18nCountries => HilosI18nCountriesTable::class,
            PreferansTableContext::hilosAnalyticsActions => HilosAnalyticsActionsTable::class,
            PreferansTableContext::hilosAnalyticsBrowserSessionList => HilosAnalyticsBrowserSessionListTable::class,
            PreferansTableContext::hilosAnalyticsBrowserSessions => HilosAnalyticsBrowserSessionsTable::class,
            PreferansTableContext::hilosAnalyticsPeople => HilosAnalyticsPeopleTable::class,
        ], Hilos::TABLES);
        $this->assertSame(
            [HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::class],
            Hilos::BROWSER_TABLES,
        );
        $this->assertSame([
            BrowserSessionsPage::PAGE,
            BrowserSessionPage::PAGE,
            PeoplePage::PAGE,
            PersonPage::PAGE,
            SettingsPage::PAGE,
            AppearancePage::PAGE,
            CommunicationsDeliveriesPage::PAGE,
            IntegrationsSecretsPage::PAGE,
            UsersPage::PAGE,
            UserPage::PAGE,
            LanguagesListPage::PAGE,
            CountriesListPage::PAGE,
            LanguageNamesPage::PAGE,
            LanguageLocalesPage::PAGE,
            CountryNamesPage::PAGE,
            TermsHistoryPage::PAGE,
            PrivacyHistoryPage::PAGE,
        ], array_keys(Hilos::PAGE_TABLES));
        $this->assertSame([PreferansTableContext::settings => []], Hilos::PAGE_TABLES[SettingsPage::PAGE]);
        $this->assertSame([PreferansTableContext::hilosUsers => []], Hilos::PAGE_TABLES[UsersPage::PAGE]);
        $this->assertSame([
            HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::BINDING,
        ], Hilos::PAGE_TABLES[UserPage::PAGE]);
        $this->assertSame([PreferansTableContext::hilosTermsHistory => []], Hilos::PAGE_TABLES[TermsHistoryPage::PAGE]);
        $this->assertSame([PreferansTableContext::hilosPrivacyHistory => []], Hilos::PAGE_TABLES[PrivacyHistoryPage::PAGE]);
        $this->assertSame(PreferansDbContext::users, UserPage::READS_DB[0]);

        $settingsLibrary = Hilos::AGENTS[HilosAgentType::HILOS_SETTINGS_LIBRARY];
        $this->assertSame(SettingsLibraryAgent::class, AgentRegistry::workerClass($settingsLibrary));
        $this->assertSame(SettingsLibraryAgentDaemon::class, AgentRegistry::daemonClass($settingsLibrary));
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement($settingsLibrary));
        $catalog = PreferansSettingsCatalog::getCatalog();
        foreach ([
            SettingsCatalogConstants::STUB_KEY_EXAMPLE_STRING,
            SettingsCatalogConstants::STUB_KEY_EXAMPLE_INTEGER,
            SettingsCatalogConstants::STUB_KEY_EXAMPLE_BOOLEAN,
        ] as $key) {
            $this->assertArrayHasKey($key, $catalog);
        }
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
            Hilos::TABLES[PreferansTableContext::hilosAppearanceSettings],
        );
        $this->assertSame(
            [PreferansTableContext::hilosAppearanceSettings => []],
            Hilos::PAGE_TABLES[AppearancePage::PAGE],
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

    /** Mail delivery retains the required server page without the optional channel administration. */
    public function testNotificationDeliveriesAreBoundToTheIndexAgent(): void
    {
        self::assertSame(CommunicationsDeliveriesPage::class, Hilos::PAGES[CommunicationsDeliveriesPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, CommunicationsDeliveriesPage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(
            [PreferansTableContext::hilosNotificationDeliveries => []],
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
        self::assertArrayNotHasKey(HilosSignalConstants::COMMUNICATIONS_CHANNEL_SET, Hilos::getPageActionRoutes());
        $key = DeliveryChannelSettings::enabledKey(MailDeliveryChannel::NAME);
        self::assertTrue(PreferansSettingsCatalog::getCatalog()[$key][SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE]);
    }

    /** Keeps public history pages bound to their index owner and existing text actions. */
    public function testPublicLegalHistoryUsesIndexPagesAndSeparatePublicTables(): void
    {
        self::assertSame(TermsHistoryPage::class, Hilos::PAGES[TermsHistoryPage::PAGE]);
        self::assertSame(PrivacyHistoryPage::class, Hilos::PAGES[PrivacyHistoryPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[TermsHistoryPage::PAGE]);
        self::assertSame(AgentType::HILOS_INDEX, Hilos::getPageRoutes()[PrivacyHistoryPage::PAGE]);
        self::assertSame(HilosTermsHistoryTable::class, Hilos::TABLES[PreferansTableContext::hilosTermsHistory]);
        self::assertSame(HilosPrivacyHistoryTable::class, Hilos::TABLES[PreferansTableContext::hilosPrivacyHistory]);
        self::assertSame([PreferansTableContext::hilosTermsHistory => []], Hilos::PAGE_TABLES[TermsHistoryPage::PAGE]);
        self::assertSame([PreferansTableContext::hilosPrivacyHistory => []], Hilos::PAGE_TABLES[PrivacyHistoryPage::PAGE]);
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
            Hilos::TABLES[PreferansTableContext::hilosAnalyticsActions],
        );
        $this->assertSame(
            HilosAnalyticsBrowserSessionsTable::class,
            Hilos::TABLES[PreferansTableContext::hilosAnalyticsBrowserSessions],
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
        self::assertSame([PreferansTableContext::hilosAnalyticsActions => []], Hilos::PAGE_TABLES[BrowserSessionPage::PAGE]);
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
            PreferansTableContext::hilosAnalyticsBrowserSessionList,
        );
        self::assertSame(
            HilosAnalyticsBrowserSessionListTable::class,
            Hilos::TABLES[PreferansTableContext::hilosAnalyticsBrowserSessionList],
        );
        self::assertSame(
            [PreferansTableContext::hilosAnalyticsBrowserSessionList => []],
            Hilos::PAGE_TABLES[BrowserSessionsPage::PAGE],
        );
        self::assertSame(
            [PreferansTableContext::hilosAnalyticsBrowserSessions => []],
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
        self::assertSame(HilosAnalyticsPeopleTable::TABLE, PreferansTableContext::hilosAnalyticsPeople);
        self::assertSame(
            HilosAnalyticsPeopleTable::class,
            Hilos::TABLES[PreferansTableContext::hilosAnalyticsPeople],
        );
        self::assertSame([
            PreferansTableContext::hilosAnalyticsPeople => [],
        ], Hilos::PAGE_TABLES[PeoplePage::PAGE]);
    }

    /** The person's sessions page uses the Analytics owner and its existing sessions table. */
    public function testAnalyticsPersonPageIsWired(): void
    {
        self::assertSame(PersonPage::class, Hilos::PAGES[PersonPage::PAGE]);
        self::assertSame(AgentType::HILOS_ANALYTICS, Hilos::getPageRoutes()[PersonPage::PAGE]);
        self::assertSame([PreferansTableContext::hilosAnalyticsBrowserSessions => []], Hilos::PAGE_TABLES[PersonPage::PAGE]);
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
            PreferansRtContext::class,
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
            Database::configure(database: 'topology_unit');
            Hilos::$db = new PreferansDbContext();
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
