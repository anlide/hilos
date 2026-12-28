<?php

declare(strict_types=1);

namespace Demo\Pmd\Tests\Unit;

use Hilos\Core\Agent\DTO\AgentsGoneSignalData;
use Hilos\Users\DTO\UserIdentityAddDoneSignalData;
use Hilos\Users\DTO\UserIdentityAddSignalData;
use Demo\Pmd\Browser\Data\SelfConnectionBrowserData;
use Demo\Pmd\Browser\List\ProfileDevicesBrowserList;
use Demo\Pmd\Browser\List\ProfileSessionsBrowserList;
use Demo\Pmd\Browser\PmdBrowserContext;
use Demo\Pmd\Browser\PmdBrowserRef;
use Demo\Pmd\Browser\PmdBrowserSource;
use Demo\Pmd\Constants\AgentType;
use Demo\Pmd\Database\Pages\PageCatalog;
use Demo\Pmd\Database\PmdDbContext;
use Demo\Pmd\Database\Settings\PmdSettingsCatalog;
use Demo\Pmd\Hilos;
use Demo\Pmd\Pages\Hilos\Contacts\ContactsPage;
use Demo\Pmd\Pages\Hilos\ProfileAgreementsPage;
use Demo\Pmd\Pages\Hilos\ProfileDataPage;
use Demo\Pmd\Pages\Hilos\ProfileDevicesPage;
use Demo\Pmd\Pages\Hilos\ProfileNotificationsPage;
use Demo\Pmd\Pages\Hilos\ProfilePage;
use Demo\Pmd\Pages\Hilos\ProfileSecurityPage;
use Demo\Pmd\Pages\Hilos\ProfileSessionsPage;
use Demo\Pmd\Pages\Hilos\ProfileSignInPage;
use Demo\Pmd\Pages\Hilos\PublicContactsPage;
use Demo\Pmd\Pages\MainPage;
use Demo\Pmd\Runtime\State\Item\Connection;
use Demo\Pmd\Runtime\View\Context\PmdRtContext;
use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\DTO\ContactsTestBlockClearCommandData;
use Hilos\Contacts\DTO\ContactsTestBlockCreateCommandData;
use Hilos\Contacts\DTO\ContactsTestContactClearCommandData;
use Hilos\Contacts\DTO\ContactsTestContactCreateCommandData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockDeleteActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockMoveActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockUpdateActionDTO;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\TopologyAgentFactory;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Analytics\AnalyticsVisitsAgentDaemon;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Daemon\DaemonCollectorAgentDaemon;
use Hilos\Core\Agent\Daemon\DaemonNodeAgentDaemon;
use Hilos\Core\Agent\Hilos\DaemonCollectorAgent;
use Hilos\Core\Agent\Hilos\DaemonNodeAgent;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Browser\Config\BrowserDataConfigKey;
use Hilos\Core\Browser\Config\BrowserDataFieldKey;
use Hilos\Core\Browser\Config\BrowserListConfigKey;
use Hilos\Core\Browser\Config\BrowserListFieldKey;
use Hilos\Core\Browser\Config\BrowserParamKey;
use Hilos\Core\Browser\Config\BrowserParamType;
use Hilos\Core\Browser\Config\BrowserRefKey;
use Hilos\Core\Browser\Config\BrowserRefType;
use Hilos\Core\Browser\Config\BrowserRuntimeParam;
use Hilos\Core\CLI\CliManager;
use Hilos\Core\Feature\Definition\ContactsFeature;
use Hilos\Core\Feature\FeatureRegistry;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Group\AbstractGroup;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Table\Definition\TableDefinition;
use Hilos\DaemonSection\DTO\DaemonPictureWatchSignalData;
use Hilos\DaemonSection\DTO\IntegrationsEnvPortionSignalData;
use Hilos\Database\Entity\Item\Contact;
use Hilos\Database\Entity\Item\ContactBlock;
use Hilos\Database\Migration\FrameworkMigrationStartupGuard;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\Object\Item\PushSubscription;
use Hilos\Database\Object\Item\Session;
use Hilos\Database\Object\Item\User;
use Hilos\Database\Pages\HilosPageCatalog;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Moderation\ModerationSettingsCatalog;
use Hilos\Notification\Delivery\DTO\NotificationDeliveryRetrySignalData;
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
use Hilos\Users\DTO\UserPushEndpointGoneSignalData;
use Hilos\Users\DTO\UserPushReleaseDoneSignalData;
use Hilos\Users\DTO\UserPushReleaseSignalData;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Users\DTO\UserPushSubscribeSignalData;
use Hilos\Users\DTO\UserSecondFactorTrustRestrictSignalData;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Database-free guards for the PMD registries and their framework feature requirements. */
final class PmdTopologyRegistryTest extends TestCase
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

    /** Every group key names a concrete group with that same declared identity. */
    public function testGroupRegistryEntriesAreConcreteAndConsistent(): void
    {
        self::assertNotEmpty(Hilos::GROUPS);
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

    /** The Security section and OAuth provider use the adopted PMD heads. */
    public function testSecurityHeadsAreAdoptedInTheProjectCatalog(): void
    {
        $pages = PageCatalog::pages();

        foreach ([
            HilosPageConstants::HILOS_SECURITY,
            HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER,
        ] as $page) {
            self::assertSame(
                array_replace(
                    HilosPageCatalog::CATALOG[$page],
                    [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
                ),
                $pages[$page],
            );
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

    public function testIntegrationsUsesTheDaemonDataAgentsWithoutTheDaemonSection(): void
    {
        self::assertFalse(Hilos::hasFeature(HilosFeature::DAEMON));
        self::assertArrayNotHasKey(HilosAgentType::HILOS_DAEMON, Hilos::AGENTS);
        self::assertArrayNotHasKey(HilosPageConstants::HILOS_DAEMON, Hilos::PAGES);

        $node = Hilos::AGENTS[HilosAgentType::HILOS_DAEMON_NODE];
        self::assertSame(DaemonNodeAgent::class, AgentRegistry::workerClass($node));
        self::assertSame(DaemonNodeAgentDaemon::class, AgentRegistry::daemonClass($node));
        self::assertSame(AgentScope::NODE, AgentRegistry::scope($node));

        $collector = Hilos::AGENTS[HilosAgentType::HILOS_DAEMON_COLLECTOR];
        self::assertSame(DaemonCollectorAgent::class, AgentRegistry::workerClass($collector));
        self::assertSame(DaemonCollectorAgentDaemon::class, AgentRegistry::daemonClass($collector));
        self::assertSame(AgentPlacement::POLICY, AgentRegistry::placement($collector));

        $routes = [
            HilosSignalConstants::INTEGRATIONS_ENV_PORTION => HilosAgentType::HILOS_INDEX,
            HilosSignalConstants::INTEGRATIONS_ENV_WATCH => HilosAgentType::HILOS_DAEMON_COLLECTOR,
        ];
        self::assertSame($routes, array_intersect_key(Hilos::getAgentSignalRoutes(), $routes));
        self::assertSame([
            HilosSignalConstants::INTEGRATIONS_ENV_PORTION => IntegrationsEnvPortionSignalData::class,
            HilosSignalConstants::INTEGRATIONS_ENV_WATCH => DaemonPictureWatchSignalData::class,
        ], array_intersect_key(Hilos::getAgentSignalDtoRoutes(), $routes));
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

    /** Profile consumers retain their identities, sessions, devices and current-connection carriers. */
    public function testProfileCarriersAreRegisteredAndBoundToTheirConsumers(): void
    {
        self::assertSame(SelfConnectionBrowserData::class, Hilos::BROWSER_DATA['selfConnection']);
        self::assertSame(ProfileSessionsBrowserList::class, Hilos::BROWSER_LISTS['profileSessions']);
        self::assertSame(ProfileDevicesBrowserList::class, Hilos::BROWSER_LISTS['profileDevices']);
        self::assertSame([ProfilePage::PAGE, ProfileSessionsPage::PAGE], array_keys(Hilos::PAGE_DATA));

        foreach ([ProfilePage::PAGE, ProfileSessionsPage::PAGE] as $page) {
            self::assertSame(
                SelfConnectionBrowserData::BINDING,
                Hilos::PAGE_DATA[$page][SelfConnectionBrowserData::DATA],
            );
        }
        self::assertSame(
            ProfileSessionsBrowserList::BINDING,
            Hilos::PAGE_LISTS[ProfileSessionsPage::PAGE][ProfileSessionsBrowserList::LIST],
        );
        self::assertSame(
            ProfileDevicesBrowserList::BINDING,
            Hilos::PAGE_LISTS[ProfileDevicesPage::PAGE][ProfileDevicesBrowserList::LIST],
        );
        foreach ([ProfileDevicesPage::class, ProfileAgreementsPage::class] as $pageClass) {
            self::assertSame($pageClass, Hilos::PAGES[$pageClass::PAGE]);
            self::assertSame(HilosAgentType::HILOS_USER, Hilos::getPageRoutes()[$pageClass::PAGE]);
        }

        foreach ([
            ProfilePage::PAGE,
            ProfileSignInPage::PAGE,
            ProfileSecurityPage::PAGE,
            ProfileSessionsPage::PAGE,
            ProfileDevicesPage::PAGE,
            ProfileDataPage::PAGE,
            ProfileAgreementsPage::PAGE,
            ProfileNotificationsPage::PAGE,
        ] as $page) {
            self::assertSame(
                HilosProfileIdentitiesBrowserList::BINDING,
                Hilos::PAGE_LISTS[$page][HilosProfileIdentitiesBrowserList::LIST],
            );
        }
    }

    /** Every profile page goes to the agent of the person behind the tab, and the link start follows its page there. */
    public function testProfilePagesNameThePersonBehindTheConnection(): void
    {
        $routes = Hilos::getPageAgentIndexRoutes();
        foreach ([
            ProfileNotificationsPage::PAGE,
            ProfilePage::PAGE,
            ProfileSignInPage::PAGE,
            ProfileSecurityPage::PAGE,
            ProfileSessionsPage::PAGE,
            ProfileDevicesPage::PAGE,
            ProfileDataPage::PAGE,
            ProfileAgreementsPage::PAGE,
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

    /** The real page bindings subscribe to committed names, durable sessions, devices and live connections. */
    public function testProfileBindingsDeclareTheirDbAndRtSourceInterests(): void
    {
        $browser = new PmdBrowserContext();
        $browser->bindHilosFacade(Hilos::class);

        foreach ([ProfilePage::PAGE, ProfileSessionsPage::PAGE] as $page) {
            self::assertContains(PmdDbContext::users, $browser->dbSourceKeysOfPage($page));
            self::assertSame([PmdRtContext::connections], $browser->rtSourceKeysOfPage($page));
        }
        self::assertContains(PmdDbContext::sessions, $browser->dbSourceKeysOfPage(ProfileSessionsPage::PAGE));
        self::assertContains(PmdDbContext::pushSubscriptions, $browser->dbSourceKeysOfPage(ProfileDevicesPage::PAGE));
        foreach ([ProfileDevicesPage::PAGE, ProfileAgreementsPage::PAGE] as $page) {
            self::assertContains(PmdDbContext::identities, $browser->dbSourceKeysOfPage($page));
            self::assertSame([PmdRtContext::connections], $browser->rtSourceKeysOfPage($page));
        }
    }

    /** Profile carriers resolve the person from the server's accept key and select only safe fields. */
    public function testProfileCarriersAreSelfAnchoredAndSelectOnlyBrowserSafeFields(): void
    {
        self::assertSame([BrowserRefKey::TYPE => BrowserRefType::ACCEPT_KEY], PmdBrowserRef::ACCEPT_KEY);
        self::assertSame([
            BrowserRefKey::TYPE => BrowserRefType::TABLE_PARAM,
            BrowserRefKey::KEY => BrowserRuntimeParam::ACCEPT_KEY,
        ], PmdBrowserRef::TABLE_ACCEPT_KEY);
        foreach ([
            SelfConnectionBrowserData::BINDING,
            ProfileSessionsBrowserList::BINDING,
            ProfileDevicesBrowserList::BINDING,
        ] as $binding) {
            self::assertSame([
                BrowserParamKey::PARAMS => [BrowserRuntimeParam::ACCEPT_KEY => PmdBrowserRef::ACCEPT_KEY],
            ], $binding);
        }

        $selfRows = SelfConnectionBrowserData::BROWSER[BrowserDataConfigKey::ROWS];
        self::assertSame(
            [Connection::acceptKey => PmdBrowserRef::TABLE_ACCEPT_KEY],
            $selfRows[0][BrowserDataFieldKey::WHERE],
        );
        self::assertSame([User::id => Connection::userId], $selfRows[1][BrowserDataFieldKey::VIA]);
        self::assertSame([
            [Connection::acceptKey, Connection::userId, Connection::connectedAt, Connection::sessionId],
            [User::id, User::name],
        ], array_column($selfRows, BrowserDataFieldKey::FIELDS));
        self::assertSame([User::name], $selfRows[1][BrowserDataFieldKey::TRIGGERS]);

        $sessionItems = ProfileSessionsBrowserList::BROWSER[BrowserListConfigKey::ITEMS];
        self::assertSame(
            [Connection::acceptKey => PmdBrowserRef::TABLE_ACCEPT_KEY],
            $sessionItems[0][BrowserListFieldKey::WHERE],
        );
        self::assertSame([Session::userId => Connection::userId], $sessionItems[1][BrowserListFieldKey::VIA]);
        self::assertTrue($sessionItems[1][BrowserListFieldKey::MANY]);
        self::assertArrayNotHasKey(BrowserListFieldKey::TRIGGERS, $sessionItems[1]);
        self::assertSame([
            [Connection::userId],
            [
                Session::id,
                Session::userId,
                Session::deviceName,
                Session::browserTimeZone,
                Session::createdAt,
                Session::lastSeenAt,
                Session::expiresAt,
                Session::impersonatorUserId,
            ],
            [Connection::acceptKey, Connection::sessionId, Connection::connectedAt],
        ], array_column($sessionItems, BrowserListFieldKey::FIELDS));

        self::assertSame([
            BrowserRuntimeParam::ACCEPT_KEY => [
                BrowserParamKey::TYPE => BrowserParamType::STRING,
                BrowserParamKey::REQUIRED => true,
            ],
        ], ProfileDevicesBrowserList::BROWSER[BrowserListConfigKey::PARAMS]);
        self::assertSame([
            PmdBrowserSource::RT_CONNECTIONS,
            PmdBrowserSource::DB_PUSH_SUBSCRIPTIONS,
        ], ProfileDevicesBrowserList::BROWSER[BrowserListConfigKey::SOURCES]);
        $deviceItems = ProfileDevicesBrowserList::BROWSER[BrowserListConfigKey::ITEMS];
        self::assertSame([
            PmdBrowserSource::RT_CONNECTIONS,
            PmdBrowserSource::DB_PUSH_SUBSCRIPTIONS,
        ], array_column($deviceItems, BrowserListFieldKey::SOURCE));
        self::assertSame(
            [Connection::acceptKey => PmdBrowserRef::TABLE_ACCEPT_KEY],
            $deviceItems[0][BrowserListFieldKey::WHERE],
        );
        self::assertSame([Connection::userId], $deviceItems[0][BrowserListFieldKey::TRIGGERS]);
        self::assertSame(
            [Connection::userId, PushSubscription::userId],
            array_column($deviceItems, BrowserListFieldKey::ITEM_KEY),
        );
        self::assertSame([PushSubscription::userId => Connection::userId], $deviceItems[1][BrowserListFieldKey::VIA]);
        self::assertTrue($deviceItems[1][BrowserListFieldKey::MANY]);
        self::assertSame([
            [Connection::userId],
            [
                PushSubscription::id,
                PushSubscription::deviceName,
                PushSubscription::endpointHash,
                PushSubscription::createdAt,
                PushSubscription::goneAt,
            ],
        ], array_column($deviceItems, BrowserListFieldKey::FIELDS));
    }

    /** The project entry page belongs to its own agent type. */
    public function testMainPageIsOwnedByTheAppAgent(): void
    {
        self::assertSame('main', MainPage::PAGE);
        self::assertSame(MainPage::class, Hilos::PAGES[MainPage::PAGE]);
        self::assertSame('pmd', AgentType::PMD);
        self::assertSame(AgentType::PMD, Hilos::getPageRoutes()[MainPage::PAGE]);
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

        $catalog = PmdSettingsCatalog::getCatalog();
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

    /** The transport's report reaches the inherited personal owner with its strict payload and person index. */
    public function testDeadPushEndpointReportsAreAddressedToThePerson(): void
    {
        self::assertSame(HilosAgentType::HILOS_USER, Hilos::getAgentSignalRoutes()[HilosSignalConstants::HILOS_USER_PUSH_ENDPOINT_GONE]);
        self::assertSame('userId', Hilos::getAgentSignalIndexFields()[HilosSignalConstants::HILOS_USER_PUSH_ENDPOINT_GONE]);
        self::assertSame(
            UserPushEndpointGoneSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::HILOS_USER_PUSH_ENDPOINT_GONE],
        );
        self::assertArrayNotHasKey(PmdDbContext::pushSubscriptions, Hilos::SHARED_DB_OWNERS);
    }

    /** The library's ask to release an endpoint reaches the inherited personal owner of the prior subscriber by person index. */
    public function testPushReleaseAsksAreAddressedToThePriorOwner(): void
    {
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
    }

    /** The prior owner's answer to a release returns to the inherited notifications library, unindexed. */
    public function testPushReleaseAnswersReturnToTheNotificationsLibrary(): void
    {
        self::assertSame(
            HilosAgentType::HILOS_NOTIFICATIONS_LIBRARY,
            Hilos::getAgentSignalRoutes()[HilosSignalConstants::HILOS_USER_PUSH_RELEASE_DONE],
        );
        self::assertSame(
            UserPushReleaseDoneSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::HILOS_USER_PUSH_RELEASE_DONE],
        );
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_USER_PUSH_RELEASE_DONE, Hilos::getAgentSignalIndexFields());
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

    /** Startup validates this project's real registry rather than a synthetic facade. */
    public function testProjectTopologyPassesStartupValidation(): void
    {
        self::assertSame(HilosAgentType::HILOS_USER, Hilos::getAgentSignalRoutes()[HilosSignalConstants::HILOS_USER_PUSH_SUBSCRIBE]);
        self::assertSame('userId', Hilos::getAgentSignalIndexFields()[HilosSignalConstants::HILOS_USER_PUSH_SUBSCRIBE]);
        self::assertSame(
            UserPushSubscribeSignalData::class,
            Hilos::getAgentSignalDtoRoutes()[HilosSignalConstants::HILOS_USER_PUSH_SUBSCRIBE],
        );
        self::assertArrayNotHasKey(HilosDbContext::pushSubscriptions, Hilos::SHARED_DB_OWNERS);
        Hilos::validateTopology();

        self::assertArrayNotHasKey('notificationDeliveries', Hilos::SHARED_DB_OWNERS);
    }

    /** Every declared feature has its required project bindings. */
    public function testDeclaredFeaturesAreFullyActivated(): void
    {
        Hilos::validateFeatureActivation();

        $this->addToAssertionCount(1);
    }

    /** Both roles retain the framework defaults, validation rules and provider options in Settings. */
    public function testModerationSettingsUseFrameworkCatalog(): void
    {
        $catalog = PmdSettingsCatalog::getCatalog();
        foreach (ModerationSettingsCatalog::getCatalog() as $key => $settingEntry) {
            self::assertSame($settingEntry, $catalog[$key] ?? null, $key);
        }
    }

    /** Migrations, CLI commands and runtime presence satisfy the deferred feature obligations. */
    public function testDeclaredFeaturesHaveWhatStartupCannotCheck(): void
    {
        Hilos::validateDeferredFeatureRequirements(
            __DIR__ . '/../../backend/Database/Migration/Schema',
            CliManager::class,
            PmdRtContext::class,
        );

        $this->addToAssertionCount(1);
    }

    /** Verified source pairs cover the units and immutable changes selected by PMD. */
    public function testFrameworkMigrationSourcesCoverSelectedUnits(): void
    {
        try {
            FrameworkMigrationStartupGuard::prepare(Hilos::class, dirname(__DIR__, 2));

            $this->addToAssertionCount(1);
        } finally {
            FrameworkMigrationStartupGuard::resetForTests();
        }
    }
}
