<?php

declare(strict_types=1);

namespace Demo\FileGalleryManager\Tests\Unit;

use Hilos\Users\DTO\UserIdentityAddDoneSignalData;
use Hilos\Users\DTO\UserIdentityAddSignalData;
use Demo\FileGalleryManager\Constants\AgentType;
use Demo\FileGalleryManager\Database\Pages\PageCatalog;
use Demo\FileGalleryManager\Groups\Hilos\StringsGroup;
use Demo\FileGalleryManager\Hilos;
use Demo\FileGalleryManager\Pages\Hilos\AboutPage;
use Demo\FileGalleryManager\Pages\Hilos\Analytics\BrowserSessionPage;
use Demo\FileGalleryManager\Pages\Hilos\Analytics\BrowserSessionsPage;
use Demo\FileGalleryManager\Pages\Hilos\Analytics\PeoplePage;
use Demo\FileGalleryManager\Pages\Hilos\Analytics\PersonPage;
use Demo\FileGalleryManager\Pages\Hilos\AnalyticsPage;
use Demo\FileGalleryManager\Pages\Hilos\ChangeLog\ChangeLogArchivePage;
use Demo\FileGalleryManager\Pages\Hilos\ChangeLog\ChangeLogDashboardPage;
use Demo\FileGalleryManager\Pages\Hilos\ChangeLog\ChangeLogFeedPage;
use Demo\FileGalleryManager\Pages\Hilos\ChangeLog\ChangeLogNoisyPage;
use Demo\FileGalleryManager\Pages\Hilos\ChangeLog\ChangeLogTableColumnsPage;
use Demo\FileGalleryManager\Pages\Hilos\ChangeLog\ChangeLogTableHistoryPage;
use Demo\FileGalleryManager\Pages\Hilos\ChangeLog\ChangeLogTablePage;
use Demo\FileGalleryManager\Pages\Hilos\ChangeLog\ChangeLogTablesPage;
use Demo\FileGalleryManager\Pages\Hilos\ChangeLog\ChangeLogTableTriggersPage;
use Demo\FileGalleryManager\Pages\Hilos\Communications\CommunicationsChannelConfigurationPage;
use Demo\FileGalleryManager\Pages\Hilos\Communications\CommunicationsChannelFramePage;
use Demo\FileGalleryManager\Pages\Hilos\Communications\CommunicationsChannelPage;
use Demo\FileGalleryManager\Pages\Hilos\Communications\CommunicationsDeliveriesPage;
use Demo\FileGalleryManager\Pages\Hilos\Communications\CommunicationsPage;
use Demo\FileGalleryManager\Pages\Hilos\Integrations\IntegrationsPage;
use Demo\FileGalleryManager\Pages\Hilos\Integrations\IntegrationsSecretsPage;
use Demo\FileGalleryManager\Pages\Hilos\Contacts\ContactsPage;
use Demo\FileGalleryManager\Pages\Hilos\PublicContactsPage;
use Demo\FileGalleryManager\Pages\Hilos\Daemon\DaemonAgentsPage;
use Demo\FileGalleryManager\Pages\Hilos\Daemon\DaemonCronPage;
use Demo\FileGalleryManager\Pages\Hilos\Daemon\DaemonEnvMismatchPage;
use Demo\FileGalleryManager\Pages\Hilos\Daemon\DaemonEnvOrphansPage;
use Demo\FileGalleryManager\Pages\Hilos\Daemon\DaemonEnvPage;
use Demo\FileGalleryManager\Pages\Hilos\Daemon\DaemonHttpServerPage;
use Demo\FileGalleryManager\Pages\Hilos\Daemon\DaemonNodePage;
use Demo\FileGalleryManager\Pages\Hilos\Daemon\DaemonPage;
use Demo\FileGalleryManager\Pages\Hilos\Daemon\DaemonPlacementPage;
use Demo\FileGalleryManager\Pages\Hilos\Daemon\DaemonWebsocketsPage;
use Demo\FileGalleryManager\Pages\Hilos\Daemon\DaemonWorkersPage;
use Demo\FileGalleryManager\Pages\Hilos\DashboardPage;
use Demo\FileGalleryManager\Pages\Hilos\I18n\Details\CountryDetailPage;
use Demo\FileGalleryManager\Pages\Hilos\I18n\Details\CountryNamesPage;
use Demo\FileGalleryManager\Pages\Hilos\I18n\Details\LanguageDetailPage;
use Demo\FileGalleryManager\Pages\Hilos\I18n\Details\LanguageLocalesPage;
use Demo\FileGalleryManager\Pages\Hilos\I18n\Details\LanguageNamesPage;
use Demo\FileGalleryManager\Pages\Hilos\I18n\Lists\CountriesListPage;
use Demo\FileGalleryManager\Pages\Hilos\I18n\Lists\LanguagesListPage;
use Demo\FileGalleryManager\Pages\Hilos\I18nPage;
use Demo\FileGalleryManager\Pages\Hilos\LicenseDependenciesPage;
use Demo\FileGalleryManager\Pages\Hilos\LicensePage;
use Demo\FileGalleryManager\Pages\Hilos\Logs\LogsKeysPage;
use Demo\FileGalleryManager\Pages\Hilos\Logs\LogsOverviewPage;
use Demo\FileGalleryManager\Pages\Hilos\Logs\LogsRotationsPage;
use Demo\FileGalleryManager\Pages\Hilos\Logs\LogsSettingsPage;
use Demo\FileGalleryManager\Pages\Hilos\Logs\LogsViewPage;
use Demo\FileGalleryManager\Pages\Hilos\Logs\LogsWorkersPage;
use Demo\FileGalleryManager\Browser\FileGalleryManagerBrowserContext;
use Demo\FileGalleryManager\Database\FileGalleryManagerDbContext;
use Demo\FileGalleryManager\Pages\Hilos\PrivacyHistoryPage;
use Demo\FileGalleryManager\Pages\Hilos\PrivacyPage;
use Demo\FileGalleryManager\Pages\Hilos\ProfileDataPage;
use Demo\FileGalleryManager\Pages\Hilos\ProfileNotificationsPage;
use Demo\FileGalleryManager\Pages\Hilos\ProfilePage;
use Hilos\Core\Page\PageAccessLevel;
use Demo\FileGalleryManager\Pages\Hilos\SettingsPage;
use Demo\FileGalleryManager\Pages\Hilos\TermsHistoryPage;
use Demo\FileGalleryManager\Pages\Hilos\TermsPage;
use Demo\FileGalleryManager\Pages\Hilos\Users\UserPage;
use Demo\FileGalleryManager\Pages\Hilos\Users\UsersPage;
use Demo\FileGalleryManager\Pages\MainPage;
use Demo\FileGalleryManager\Runtime\View\Context\FileGalleryManagerRtContext;
use Demo\FileGalleryManager\Tables\FileGalleryManagerTableContext;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogResolver;
use Hilos\Constants\HilosPageConstants;
use Hilos\Tables\Integrations\HilosIntegrationsServiceKeysTable;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\CLI\CliManager;
use Hilos\Core\Group\AbstractGroup;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Table\Definition\TableDefinition;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Migration\FrameworkMigrationStartupGuard;
use Hilos\I18n\Browser\CountryCardBrowserData;
use Hilos\I18n\Browser\LanguageCardBrowserData;
use Hilos\Notification\Delivery\DTO\NotificationDeliveryRetrySignalData;
use Hilos\Pages\Profile\HilosProfileIdentitiesBrowserList;
use Hilos\Tables\Users\HilosUserDetailBrowserTable;
use Hilos\Users\DTO\UserPushReleaseDoneSignalData;
use Hilos\Users\DTO\UserPushReleaseSignalData;
use Hilos\Users\DTO\UserPushSubscribeSignalData;
use Hilos\Users\DTO\UserSecondFactorTrustRestrictSignalData;
use Hilos\Constants\CliCommands;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\DTO\ContactsTestBlockClearCommandData;
use Hilos\Contacts\DTO\ContactsTestBlockCreateCommandData;
use Hilos\Contacts\DTO\ContactsTestContactClearCommandData;
use Hilos\Contacts\DTO\ContactsTestContactCreateCommandData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\TopologyAgentFactory;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Analytics\AnalyticsVisitsAgentDaemon;
use Hilos\Core\Feature\Definition\ContactsFeature;
use Hilos\Core\Feature\FeatureRegistry;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Group\Config\GroupAddressSource;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageReach;
use Hilos\Database\Entity\Item\Contact;
use Hilos\Database\Entity\Item\ContactBlock;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\Pages\HilosPageCatalog;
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
use Demo\FileGalleryManager\Database\Settings\FileGalleryManagerSettingsCatalog;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Database-free guards for the File Gallery Manager registries and their framework feature requirements. */
final class FileGalleryManagerTopologyRegistryTest extends TestCase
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

        $catalog = FileGalleryManagerSettingsCatalog::getCatalog();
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

    public function testIntegrationsPagesUseTheIndexAndOnlyServiceKeysBindsATable(): void
    {
        $catalog = PageCatalogResolver::catalogOf(PageCatalog::class);
        $routes = Hilos::getPageRoutes();
        foreach ([
            HilosPageConstants::HILOS_INTEGRATIONS => [
                IntegrationsPage::class,
                HilosPageConstants::HILOS_DASHBOARD,
                HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_INTEGRATIONS,
            ],
            HilosPageConstants::HILOS_INTEGRATIONS_SECRETS => [
                IntegrationsSecretsPage::class,
                HilosPageConstants::HILOS_INTEGRATIONS,
                HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_INTEGRATIONS_SECRETS,
            ],
        ] as $key => [$page, $parent, $signal]) {
            self::assertSame($parent, $catalog[$key][PageCatalogConstants::CATALOG_ENTRY_PARENT]);
            self::assertSame($page, Hilos::PAGES[$key]);
            self::assertSame(AgentType::HILOS_INDEX, $routes[$key]);
            self::assertSame(PageAccessLevel::ADMIN, $page::ACCESS_LEVEL);
            self::assertSame([BrowserConfigKey::SIGNAL => $signal], $page::BROWSER);
        }

        self::assertSame(
            HilosIntegrationsServiceKeysTable::class,
            Hilos::TABLES[FileGalleryManagerTableContext::hilosIntegrationsServiceKeys],
        );
        self::assertArrayNotHasKey(IntegrationsPage::PAGE, Hilos::PAGE_TABLES);
        self::assertSame(
            [FileGalleryManagerTableContext::hilosIntegrationsServiceKeys => []],
            Hilos::PAGE_TABLES[IntegrationsSecretsPage::PAGE],
        );
    }

    /** Every group key names a concrete group with that same declared identity. */
    public function testGroupRegistryEntriesAreConcreteAndConsistent(): void
    {
        self::assertNotEmpty(Hilos::GROUPS);
        self::assertSame(HilosAgentType::HILOS_I18N_LIBRARY, Hilos::getGroupRoutes()['hilos_strings']);
        $groupClass = Hilos::getGroupClasses()['hilos_strings'];
        self::assertSame(StringsGroup::class, $groupClass);
        self::assertSame(GroupAddressSource::PARAM, $groupClass::ADDRESS);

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
        self::assertSame('file_gallery_manager', AgentType::FILE_GALLERY_MANAGER);
        self::assertSame(AgentType::FILE_GALLERY_MANAGER, Hilos::getPageRoutes()[MainPage::PAGE]);
    }

    /** The inherited mail shard owner takes the delivery retry request by shard key; no other channel opens here. */
    public function testDeliveryRetryRouteIsOpenOnlyForTheRegisteredMailChannel(): void
    {
        self::assertSame(HilosAgentType::HILOS_MAIL, Hilos::getAgentSignalRoutes()[HilosSignalConstants::HILOS_MAIL_DELIVERY_RETRY]);
        self::assertSame(
            NotificationDeliveryRetrySignalData::shardKey,
            Hilos::getAgentSignalIndexFields()[HilosSignalConstants::HILOS_MAIL_DELIVERY_RETRY],
        );
        self::assertSame(
            NotificationDeliveryRetrySignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::HILOS_MAIL_DELIVERY_RETRY],
        );
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_SMS_DELIVERY_RETRY, Hilos::getAgentSignalRoutes());
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_PUSH_DELIVERY_RETRY, Hilos::getAgentSignalRoutes());
    }

    /**
     * Each page is served by the agent that owns its section and binds exactly the tables, cards
     * and lists its screen reads: the carrier's own shell on the project agent, the profile on the
     * agent of the person behind the connection, the public and admin pages on the index, every
     * other section on its own framework agent - the node's environment on the agent of the node
     * that answers it.
     */
    public function testPagesAreServedByTheirSectionOwnersWithTheirBindings(): void
    {
        $owners = [
            AgentType::FILE_GALLERY_MANAGER => [
                MainPage::class,
            ],
            HilosAgentType::HILOS_USER => [
                ProfilePage::class,
                ProfileNotificationsPage::class,
                ProfileDataPage::class,
            ],
            AgentType::HILOS_INDEX => [
                DashboardPage::class,
                SettingsPage::class,
                UsersPage::class,
                UserPage::class,
                CommunicationsPage::class,
                CommunicationsChannelPage::class,
                CommunicationsChannelConfigurationPage::class,
                CommunicationsChannelFramePage::class,
                CommunicationsDeliveriesPage::class,
                IntegrationsPage::class,
                IntegrationsSecretsPage::class,
                ContactsPage::class,
                AboutPage::class,
                PublicContactsPage::class,
                TermsPage::class,
                PrivacyPage::class,
                TermsHistoryPage::class,
                PrivacyHistoryPage::class,
                LicensePage::class,
                LicenseDependenciesPage::class,
            ],
            AgentType::HILOS_ANALYTICS => [
                AnalyticsPage::class,
                BrowserSessionsPage::class,
                PeoplePage::class,
                BrowserSessionPage::class,
                PersonPage::class,
            ],
            AgentType::HILOS_CHANGE_LOG => [
                ChangeLogDashboardPage::class,
                ChangeLogFeedPage::class,
                ChangeLogNoisyPage::class,
                ChangeLogArchivePage::class,
                ChangeLogTablesPage::class,
                ChangeLogTablePage::class,
                ChangeLogTableColumnsPage::class,
                ChangeLogTableTriggersPage::class,
                ChangeLogTableHistoryPage::class,
            ],
            HilosAgentType::HILOS_I18N_LIBRARY => [
                I18nPage::class,
                LanguagesListPage::class,
                CountriesListPage::class,
                LanguageDetailPage::class,
                LanguageNamesPage::class,
                LanguageLocalesPage::class,
                CountryDetailPage::class,
                CountryNamesPage::class,
            ],
            AgentType::HILOS_DAEMON => [
                DaemonPage::class,
                DaemonPlacementPage::class,
                DaemonNodePage::class,
                DaemonWorkersPage::class,
                DaemonAgentsPage::class,
                DaemonCronPage::class,
                DaemonWebsocketsPage::class,
                DaemonHttpServerPage::class,
                DaemonEnvMismatchPage::class,
            ],
            HilosAgentType::HILOS_DAEMON_NODE => [
                DaemonEnvPage::class,
                DaemonEnvOrphansPage::class,
            ],
            AgentType::HILOS_LOGS => [
                LogsOverviewPage::class,
                LogsKeysPage::class,
                LogsWorkersPage::class,
                LogsRotationsPage::class,
                LogsViewPage::class,
                LogsSettingsPage::class,
            ],
        ];
        $routes = Hilos::getPageRoutes();
        $served = [];
        foreach ($owners as $owner => $pageClasses) {
            foreach ($pageClasses as $pageClass) {
                self::assertSame($owner, $routes[$pageClass::PAGE], $pageClass);
                $served[] = $pageClass;
            }
        }
        $registered = array_values(Hilos::PAGES);
        sort($served);
        sort($registered);
        self::assertSame($registered, $served);

        $tables = [
            TermsHistoryPage::PAGE => [FileGalleryManagerTableContext::hilosTermsHistory => []],
            PrivacyHistoryPage::PAGE => [FileGalleryManagerTableContext::hilosPrivacyHistory => []],
            ChangeLogFeedPage::PAGE => [FileGalleryManagerTableContext::hilosChangeLogFeed => []],
            ChangeLogTablesPage::PAGE => [FileGalleryManagerTableContext::hilosChangeLogTables => []],
            ChangeLogNoisyPage::PAGE => [FileGalleryManagerTableContext::hilosChangeLogNoisyColumns => []],
            ChangeLogArchivePage::PAGE => [FileGalleryManagerTableContext::hilosChangeLogBatches => []],
            ChangeLogTableHistoryPage::PAGE => [FileGalleryManagerTableContext::hilosChangeLogHistory => []],
            ChangeLogTableColumnsPage::PAGE => [FileGalleryManagerTableContext::hilosChangeLogTableColumns => []],
            ChangeLogTableTriggersPage::PAGE => [FileGalleryManagerTableContext::hilosChangeLogTableTriggers => []],
            BrowserSessionPage::PAGE => [FileGalleryManagerTableContext::hilosAnalyticsActions => []],
            PersonPage::PAGE => [FileGalleryManagerTableContext::hilosAnalyticsBrowserSessions => []],
            BrowserSessionsPage::PAGE => [FileGalleryManagerTableContext::hilosAnalyticsBrowserSessionList => []],
            PeoplePage::PAGE => [FileGalleryManagerTableContext::hilosAnalyticsPeople => []],
            SettingsPage::PAGE => [FileGalleryManagerTableContext::settings => []],
            UsersPage::PAGE => [FileGalleryManagerTableContext::hilosUsers => []],
            LanguagesListPage::PAGE => [FileGalleryManagerTableContext::hilosI18nLanguages => []],
            CountriesListPage::PAGE => [FileGalleryManagerTableContext::hilosI18nCountries => []],
            LanguageNamesPage::PAGE => [FileGalleryManagerTableContext::hilosI18nLanguageNames => []],
            LanguageLocalesPage::PAGE => [FileGalleryManagerTableContext::hilosI18nLanguageLocales => []],
            CountryNamesPage::PAGE => [FileGalleryManagerTableContext::hilosI18nCountryNames => []],
            LogsOverviewPage::PAGE => [FileGalleryManagerTableContext::hilosLogNodes => []],
            LogsKeysPage::PAGE => [FileGalleryManagerTableContext::hilosLogKeys => []],
            LogsRotationsPage::PAGE => [FileGalleryManagerTableContext::hilosLogRotations => []],
            LogsWorkersPage::PAGE => [FileGalleryManagerTableContext::hilosLogWorkers => []],
            DaemonCronPage::PAGE => [FileGalleryManagerTableContext::hilosDaemonCron => []],
            DaemonWorkersPage::PAGE => [FileGalleryManagerTableContext::hilosDaemonWorkers => []],
            DaemonEnvPage::PAGE => [FileGalleryManagerTableContext::hilosDaemonEnvKeys => []],
            DaemonEnvOrphansPage::PAGE => [FileGalleryManagerTableContext::hilosDaemonEnvOrphans => []],
            DaemonPlacementPage::PAGE => [FileGalleryManagerTableContext::hilosDaemonPlacement => []],
            DaemonAgentsPage::PAGE => [FileGalleryManagerTableContext::hilosDaemonAgents => []],
            DaemonEnvMismatchPage::PAGE => [FileGalleryManagerTableContext::hilosDaemonEnvMismatch => []],
            DaemonHttpServerPage::PAGE => [FileGalleryManagerTableContext::hilosDaemonHttpRoutes => []],
            CommunicationsPage::PAGE => [FileGalleryManagerTableContext::hilosCommunicationsChannels => []],
            CommunicationsChannelConfigurationPage::PAGE => [FileGalleryManagerTableContext::hilosCommunicationsChannelFields => []],
            CommunicationsDeliveriesPage::PAGE => [FileGalleryManagerTableContext::hilosNotificationDeliveries => []],
            IntegrationsSecretsPage::PAGE => [FileGalleryManagerTableContext::hilosIntegrationsServiceKeys => []],
            UserPage::PAGE => [HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::BINDING],
        ];
        self::assertSame(self::byPage($tables), self::byPage(Hilos::PAGE_TABLES));

        $data = [
            LanguageDetailPage::PAGE => [LanguageCardBrowserData::DATA => LanguageCardBrowserData::BINDING],
            LanguageNamesPage::PAGE => [LanguageCardBrowserData::DATA => LanguageCardBrowserData::BINDING],
            LanguageLocalesPage::PAGE => [LanguageCardBrowserData::DATA => LanguageCardBrowserData::BINDING],
            CountryDetailPage::PAGE => [CountryCardBrowserData::DATA => CountryCardBrowserData::BINDING],
            CountryNamesPage::PAGE => [CountryCardBrowserData::DATA => CountryCardBrowserData::BINDING],
        ];
        self::assertSame(self::byPage($data), self::byPage(Hilos::PAGE_DATA));

        $lists = [
            ProfilePage::PAGE => [HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING],
            ProfileNotificationsPage::PAGE => [HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING],
            ProfileDataPage::PAGE => [HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING],
            PublicContactsPage::PAGE => [HilosPublicContactsBrowserList::LIST => HilosPublicContactsBrowserList::BINDING],
            ContactsPage::PAGE => [
                HilosContactBlocksBrowserList::LIST => HilosContactBlocksBrowserList::BINDING,
                HilosAdminContactsBrowserList::LIST => HilosAdminContactsBrowserList::BINDING,
            ],
        ];
        self::assertSame(self::byPage($lists), self::byPage(Hilos::PAGE_LISTS));
    }

    /** Every profile page goes to the agent of the person behind the tab. */
    public function testProfilePagesNameThePersonBehindTheConnection(): void
    {
        $routes = Hilos::getPageAgentIndexRoutes();
        foreach ([
            ProfilePage::PAGE,
            ProfileNotificationsPage::PAGE,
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

        $browser = new FileGalleryManagerBrowserContext();
        $browser->bindHilosFacade(Hilos::class);
        $dbSources = $browser->dbSourceKeysOfPage(ProfileDataPage::PAGE);
        self::assertContains(FileGalleryManagerDbContext::identities, $dbSources);
        self::assertContains(FileGalleryManagerDbContext::passkeyCredentials, $dbSources);
        self::assertSame([FileGalleryManagerRtContext::connections], $browser->rtSourceKeysOfPage(ProfileDataPage::PAGE));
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
            FileGalleryManagerRtContext::class,
        );

        $this->addToAssertionCount(1);
    }

    /** Verified source pairs cover the units and immutable changes selected by File Gallery Manager. */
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
     * Orders a page binding map by page and, within a page, by binding key, so the comparison
     * reads what is bound and not the order the registry declares it in.
     *
     * @param array<string, array<string, mixed>> $bindings Page key to its bindings by key
     * @return array<string, array<string, mixed>> The same bindings in key order
     */
    private static function byPage(array $bindings): array
    {
        ksort($bindings);
        foreach ($bindings as &$bound) {
            ksort($bound);
        }

        return $bindings;
    }
}
