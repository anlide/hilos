<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\HilosAgentType;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Hilos\AbstractHilosAgent;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Feature\Definition\ContactsFeature;
use Hilos\Core\Feature\Exception\IncompleteFeatureActivationException;
use Hilos\Core\Feature\FeatureActivationValidator;
use Hilos\Core\Feature\FeatureDefinition;
use Hilos\Core\Feature\FeatureRegistry;
use Hilos\Core\Feature\FeatureRequirements;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Database\Actions\Collection\ContactBlocksActions;
use Hilos\Database\Actions\Collection\ContactsActions;
use Hilos\Database\Actions\Item\ContactActions;
use Hilos\Database\Actions\Item\ContactBlockActions;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Item\Contact;
use Hilos\Database\Entity\Item\ContactBlock;
use Hilos\Database\Object\Objects;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\Library\SettingsLibraryAgentDaemon;
use Hilos\Database\View\Collection\ContactBlocks;
use Hilos\Database\View\Collection\Contacts;
use Hilos\Hilos;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;
use Hilos\Pages\Contacts\AbstractHilosPublicContactsPage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Contacts feature activation validation and conditional DB context mounts.
 */
final class ContactsFeatureActivationTest extends TestCase
{
    public const array CONTACTS_LIBRARY = [
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [
            AgentRegistryKey::WORKER => ContactsLibraryAgent::class,
            AgentRegistryKey::DAEMON => ContactsLibraryAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::CLUSTER,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
            AgentRegistryKey::INDEXED => false,
        ],
    ];

    public const array SETTINGS_LIBRARY = [
        HilosAgentType::HILOS_SETTINGS_LIBRARY => [
            AgentRegistryKey::WORKER => SettingsLibraryAgent::class,
            AgentRegistryKey::DAEMON => SettingsLibraryAgentDaemon::class,
        ],
    ];

    private string $previousApp;

    protected function setUp(): void
    {
        $this->previousApp = Hilos::appClass();
    }

    protected function tearDown(): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
    }

    public function testDefinitionNamesLibrarySharedSettingsFragmentDependencyAndTables(): void
    {
        $definition = new FeatureRegistry()->definition(HilosFeature::CONTACTS);

        self::assertInstanceOf(ContactsFeature::class, $definition);
        self::assertFalse($definition->mountsRuntime());
        self::assertEquals(
            new FeatureRequirements(
                requiredPages: [
                    AbstractHilosPublicContactsPage::class,
                    AbstractHilosContactsPage::class,
                ],
                requiredAgents: [HilosAgentType::HILOS_CONTACTS_LIBRARY],
                requiredSharedAgents: [HilosAgentType::HILOS_SETTINGS_LIBRARY],
                requiredCatalogFragments: [ContactsSettingsCatalog::class],
                requires: [HilosFeature::SETTINGS],
                requiredDbTables: [ContactBlock::_table, Contact::_table],
            ),
            $definition->requirements(),
        );
    }

    /** @return iterable<string, array{class-string<Hilos>}> Accepted activation declarations */
    public static function accepted(): iterable
    {
        yield 'complete contacts activation' => [ContactsEnabledHilos::class];
        yield 'contacts activation with default cluster scope and unindexed flag' => [ContactsEnabledDefaultScopeHilos::class];
        yield 'contacts disabled' => [ContactsDisabledHilos::class];
        yield 'contacts disabled with shared settings library' => [ContactsDisabledWithSettingsLibraryHilos::class];
    }

    /** @param class-string<Hilos> $facade Valid feature declaration */
    #[DataProvider('accepted')]
    public function testCompleteAndDisabledDeclarationsPass(string $facade): void
    {
        new FeatureActivationValidator(new ContactsActivationRegistry())->validate($facade);

        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{class-string<Hilos>, string}> Broken declarations and expected refusal text */
    public static function refused(): iterable
    {
        yield 'missing settings feature' => [
            ContactsNoSettingsFeatureHilos::class,
            'HilosFeature::CONTACTS is declared but the HilosFeature::SETTINGS it is built on is not',
        ];
        yield 'missing public contacts page' => [
            ContactsMissingPublicPageHilos::class,
            'HilosFeature::CONTACTS is declared but no page in PAGES extends ' . AbstractHilosPublicContactsPage::class,
        ];
        yield 'missing admin contacts page' => [
            ContactsMissingAdminPageHilos::class,
            'HilosFeature::CONTACTS is declared but no page in PAGES extends ' . AbstractHilosContactsPage::class,
        ];
        yield 'missing contacts library agent' => [
            ContactsNoLibraryHilos::class,
            'HilosFeature::CONTACTS is declared but agent ' . HilosAgentType::HILOS_CONTACTS_LIBRARY . ' is not registered in AGENTS',
        ];
        yield 'contacts library without daemon' => [
            ContactsLibraryWithoutDaemonHilos::class,
            'HilosFeature::CONTACTS is declared but AGENTS[' . HilosAgentType::HILOS_CONTACTS_LIBRARY
                . '] does not declare both a worker and a daemon class',
        ];
        yield 'contacts library without worker' => [
            ContactsLibraryWithoutWorkerHilos::class,
            'HilosFeature::CONTACTS is declared but AGENTS[' . HilosAgentType::HILOS_CONTACTS_LIBRARY
                . '] does not declare both a worker and a daemon class',
        ];
        yield 'missing settings library agent' => [
            ContactsNoSettingsLibraryHilos::class,
            'HilosFeature::CONTACTS is declared but agent ' . HilosAgentType::HILOS_SETTINGS_LIBRARY . ' is not registered in AGENTS',
        ];
        yield 'missing settings catalog fragment' => [
            ContactsNoCatalogFragmentHilos::class,
            'HilosFeature::CONTACTS is declared but ' . ContactsEmptySettingsCatalog::class . ' does not fold in '
                . ContactsSettingsCatalog::class . ': ' . ContactsSettingsCatalog::INTRO_LINE_KEY,
        ];
        yield 'wrong worker class' => [
            ContactsWrongWorkerHilos::class,
            'HilosFeature::CONTACTS requires the ContactsLibraryAgent / ContactsLibraryAgentDaemon pair',
        ];
        yield 'wrong daemon class' => [
            ContactsWrongDaemonHilos::class,
            'HilosFeature::CONTACTS requires the ContactsLibraryAgent / ContactsLibraryAgentDaemon pair',
        ];
        yield 'node scope' => [
            ContactsNodeScopeHilos::class,
            'HilosFeature::CONTACTS requires CLUSTER / POLICY, a non-indexed permanent owner without IDLE_TIMEOUT',
        ];
        yield 'leader placement' => [
            ContactsLeaderPlacementHilos::class,
            'HilosFeature::CONTACTS requires CLUSTER / POLICY, a non-indexed permanent owner without IDLE_TIMEOUT',
        ];
        yield 'omitted placement defaults to leader' => [
            ContactsOmittedPlacementHilos::class,
            'HilosFeature::CONTACTS requires CLUSTER / POLICY, a non-indexed permanent owner without IDLE_TIMEOUT',
        ];
        yield 'indexed library' => [
            ContactsIndexedLibraryHilos::class,
            'HilosFeature::CONTACTS requires CLUSTER / POLICY, a non-indexed permanent owner without IDLE_TIMEOUT',
        ];
        yield 'idle timeout set' => [
            ContactsIdleTimeoutHilos::class,
            'HilosFeature::CONTACTS requires CLUSTER / POLICY, a non-indexed permanent owner without IDLE_TIMEOUT',
        ];
        yield 'null idle timeout key present' => [
            ContactsNullIdleTimeoutHilos::class,
            'HilosFeature::CONTACTS requires CLUSTER / POLICY, a non-indexed permanent owner without IDLE_TIMEOUT',
        ];
        yield 'contacts library registered without feature' => [
            ContactsUndeclaredLibraryHilos::class,
            'AGENTS registers ' . HilosAgentType::HILOS_CONTACTS_LIBRARY
                . ' but HilosFeature::CONTACTS is not declared in FEATURES',
        ];
    }

    /**
     * @param class-string<Hilos> $facade Invalid feature activation
     * @param string $reason Refusal fragment expected in the aggregate activation exception
     */
    #[DataProvider('refused')]
    public function testIncompleteActivationRefuses(string $facade, string $reason): void
    {
        $this->expectException(IncompleteFeatureActivationException::class);
        $this->expectExceptionMessage($reason);

        new FeatureActivationValidator(new ContactsActivationRegistry())->validate($facade);
    }

    public function testContactsTablesAreAbsentWhenDisabledAndMountedWithBothActionLayersWhenEnabled(): void
    {
        $binding = new ReflectionProperty(Hilos::class, 'appClass');
        $binding->setValue(null, ContactsDisabledHilos::class);
        $disabled = new ContactsFoundationDbContext();
        $disabled->configure();

        self::assertArrayNotHasKey(HilosDbContext::contactBlocks, $disabled->getMountedEntities());
        self::assertArrayNotHasKey(HilosDbContext::contacts, $disabled->getMountedEntities());
        self::assertArrayNotHasKey(HilosDbContext::contactBlocks, $disabled->frameworkRegistrations());
        self::assertArrayNotHasKey(HilosDbContext::contacts, $disabled->frameworkRegistrations());
        self::assertNotContains(HilosDbContext::contactBlocks, $disabled->processWideReadsForTest());
        self::assertNotContains(HilosDbContext::contacts, $disabled->processWideReadsForTest());

        $binding->setValue(null, ContactsEnabledHilos::class);
        $enabled = new ContactsFoundationDbContext();
        $enabled->configure();

        self::assertSame(ContactBlock::class, $enabled->getMountedEntities()[HilosDbContext::contactBlocks]);
        self::assertSame(Contact::class, $enabled->getMountedEntities()[HilosDbContext::contacts]);
        foreach ([HilosDbContext::contactBlocks, HilosDbContext::contacts] as $key) {
            self::assertSame(Objects::LAZY_STRATEGY_NONE, $enabled->mountedObjectCollection($key)->getLazyStrategy());
            self::assertFalse($enabled->mountedObjectCollection($key)->isAllLoaded());
            self::assertNotContains($key, $enabled->processWideReadsForTest());
        }

        $mounts = $enabled->frameworkRegistrations();
        self::assertSame(ContactBlocks::class, $mounts[HilosDbContext::contactBlocks]->collection);
        self::assertSame(ContactBlocksActions::class, $mounts[HilosDbContext::contactBlocks]->actions);
        self::assertSame(ContactBlockActions::class, $mounts[HilosDbContext::contactBlocks]->itemActions);
        self::assertSame(Contacts::class, $mounts[HilosDbContext::contacts]->collection);
        self::assertSame(ContactsActions::class, $mounts[HilosDbContext::contacts]->actions);
        self::assertSame(ContactActions::class, $mounts[HilosDbContext::contacts]->itemActions);
    }
}

/** Isolates Contacts obligations beside a requirement-free Settings stand-in. */
final class ContactsActivationRegistry extends FeatureRegistry
{
    /** @return list<FeatureDefinition> Contacts and its Settings prerequisite stand-in */
    protected function buildDefinitions(): array
    {
        return [
            new ContactsFeature(),
            new ContactsSettingsPrerequisiteFeature(),
        ];
    }
}

final class ContactsSettingsPrerequisiteFeature extends FeatureDefinition
{
    /** @return HilosFeature Settings prerequisite case */
    public function feature(): HilosFeature
    {
        return HilosFeature::SETTINGS;
    }

    /** @return FeatureRequirements No obligations in this isolated fixture */
    public function requirements(): FeatureRequirements
    {
        return new FeatureRequirements();
    }
}

final class ContactsWrongWorkerAgent extends AbstractHilosAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_CONTACTS_LIBRARY;
}

final class ContactsWrongDaemon extends AbstractAgentDaemon
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_CONTACTS_LIBRARY;

    /** @return bool True so the test double matches the monopolistic contract */
    public function requiresMonopolisticProcess(): bool
    {
        return true;
    }
}

final class ContactsEmptySettingsCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Deliberately absent Contacts settings fragment */
    public static function getCatalog(): array
    {
        return [];
    }
}

final class ContactsPublicTestPage extends AbstractHilosPublicContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ContactsAdminTestPage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

abstract class ContactsEnabledHilos extends Hilos
{
    public const array PAGES = [
        ContactsPublicTestPage::PAGE => ContactsPublicTestPage::class,
        ContactsAdminTestPage::PAGE => ContactsAdminTestPage::class,
    ];

    public const array AGENTS = ContactsFeatureActivationTest::CONTACTS_LIBRARY
        + ContactsFeatureActivationTest::SETTINGS_LIBRARY;

    protected const array FEATURES = [HilosFeature::SETTINGS, HilosFeature::CONTACTS];

    protected const string SETTINGS_CATALOG = ContactsSettingsCatalog::class;
}

abstract class ContactsMissingPublicPageHilos extends ContactsEnabledHilos
{
    public const array PAGES = [
        ContactsAdminTestPage::PAGE => ContactsAdminTestPage::class,
    ];
}

abstract class ContactsMissingAdminPageHilos extends ContactsEnabledHilos
{
    public const array PAGES = [
        ContactsPublicTestPage::PAGE => ContactsPublicTestPage::class,
    ];
}

abstract class ContactsEnabledDefaultScopeHilos extends ContactsEnabledHilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [
            AgentRegistryKey::WORKER => ContactsLibraryAgent::class,
            AgentRegistryKey::DAEMON => ContactsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
    ] + ContactsFeatureActivationTest::SETTINGS_LIBRARY;
}

abstract class ContactsDisabledHilos extends Hilos
{
    public const array AGENTS = [];

    protected const array FEATURES = [];
}

abstract class ContactsDisabledWithSettingsLibraryHilos extends ContactsDisabledHilos
{
    public const array AGENTS = ContactsFeatureActivationTest::SETTINGS_LIBRARY;
}

abstract class ContactsNoSettingsFeatureHilos extends ContactsEnabledHilos
{
    protected const array FEATURES = [HilosFeature::CONTACTS];
}

abstract class ContactsNoLibraryHilos extends ContactsEnabledHilos
{
    public const array AGENTS = ContactsFeatureActivationTest::SETTINGS_LIBRARY;
}

abstract class ContactsLibraryWithoutDaemonHilos extends ContactsEnabledHilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [
            AgentRegistryKey::WORKER => ContactsLibraryAgent::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
    ] + ContactsFeatureActivationTest::SETTINGS_LIBRARY;
}

abstract class ContactsLibraryWithoutWorkerHilos extends ContactsEnabledHilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [
            AgentRegistryKey::DAEMON => ContactsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
    ] + ContactsFeatureActivationTest::SETTINGS_LIBRARY;
}

abstract class ContactsNoSettingsLibraryHilos extends ContactsEnabledHilos
{
    public const array AGENTS = ContactsFeatureActivationTest::CONTACTS_LIBRARY;
}

abstract class ContactsNoCatalogFragmentHilos extends ContactsEnabledHilos
{
    protected const string SETTINGS_CATALOG = ContactsEmptySettingsCatalog::class;
}

abstract class ContactsWrongWorkerHilos extends ContactsEnabledHilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [
            AgentRegistryKey::WORKER => ContactsWrongWorkerAgent::class,
            AgentRegistryKey::DAEMON => ContactsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
    ] + ContactsFeatureActivationTest::SETTINGS_LIBRARY;
}

abstract class ContactsWrongDaemonHilos extends ContactsEnabledHilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [
            AgentRegistryKey::WORKER => ContactsLibraryAgent::class,
            AgentRegistryKey::DAEMON => ContactsWrongDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
    ] + ContactsFeatureActivationTest::SETTINGS_LIBRARY;
}

abstract class ContactsNodeScopeHilos extends ContactsEnabledHilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [
            AgentRegistryKey::WORKER => ContactsLibraryAgent::class,
            AgentRegistryKey::DAEMON => ContactsLibraryAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::NODE,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
    ] + ContactsFeatureActivationTest::SETTINGS_LIBRARY;
}

abstract class ContactsLeaderPlacementHilos extends ContactsEnabledHilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [
            AgentRegistryKey::WORKER => ContactsLibraryAgent::class,
            AgentRegistryKey::DAEMON => ContactsLibraryAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::CLUSTER,
            AgentRegistryKey::PLACEMENT => AgentPlacement::LEADER,
        ],
    ] + ContactsFeatureActivationTest::SETTINGS_LIBRARY;
}

abstract class ContactsOmittedPlacementHilos extends ContactsEnabledHilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [
            AgentRegistryKey::WORKER => ContactsLibraryAgent::class,
            AgentRegistryKey::DAEMON => ContactsLibraryAgentDaemon::class,
        ],
    ] + ContactsFeatureActivationTest::SETTINGS_LIBRARY;
}

abstract class ContactsIndexedLibraryHilos extends ContactsEnabledHilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [
            AgentRegistryKey::WORKER => ContactsLibraryAgent::class,
            AgentRegistryKey::DAEMON => ContactsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
            AgentRegistryKey::INDEXED => true,
        ],
    ] + ContactsFeatureActivationTest::SETTINGS_LIBRARY;
}

abstract class ContactsIdleTimeoutHilos extends ContactsEnabledHilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [
            AgentRegistryKey::WORKER => ContactsLibraryAgent::class,
            AgentRegistryKey::DAEMON => ContactsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
            AgentRegistryKey::IDLE_TIMEOUT => 240,
        ],
    ] + ContactsFeatureActivationTest::SETTINGS_LIBRARY;
}

abstract class ContactsNullIdleTimeoutHilos extends ContactsEnabledHilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [
            AgentRegistryKey::WORKER => ContactsLibraryAgent::class,
            AgentRegistryKey::DAEMON => ContactsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
            AgentRegistryKey::IDLE_TIMEOUT => null,
        ],
    ] + ContactsFeatureActivationTest::SETTINGS_LIBRARY;
}

abstract class ContactsUndeclaredLibraryHilos extends ContactsEnabledHilos
{
    public const array PAGES = [];

    protected const array FEATURES = [HilosFeature::SETTINGS];
}

final class ContactsFoundationDbContext extends HilosDbContext
{
    /** @return list<string> Framework process-wide DB read declarations */
    public function processWideReadsForTest(): array
    {
        return $this->processWideReadCollections();
    }
}
