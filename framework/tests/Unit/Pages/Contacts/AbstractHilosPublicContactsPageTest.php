<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Pages\Contacts;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\ContactType;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Browser\Config\BrowserListConfigKey;
use Hilos\Core\Browser\Config\BrowserListFieldKey;
use Hilos\Core\Browser\Config\BrowserSourceConfig;
use Hilos\Core\Browser\Config\BrowserSourceKey;
use Hilos\Core\Browser\Config\BrowserSourceType;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\Exception\PageNotFoundException;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\Topology\Exception\InvalidTopologyException;
use Hilos\Core\Topology\TopologyValidator;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Item\Contact as EntityContact;
use Hilos\Database\Entity\Item\ContactBlock as EntityContactBlock;
use Hilos\Database\Entity\Item\Setting as EntitySetting;
use Hilos\Database\Object\Collection\ContactBlocks as ObjectContactBlocks;
use Hilos\Database\Object\Collection\Contacts as ObjectContacts;
use Hilos\Database\Object\Collection\Settings as ObjectSettings;
use Hilos\Database\Object\Item\Contact as ObjectContact;
use Hilos\Database\Object\Item\ContactBlock as ObjectContactBlock;
use Hilos\Database\Object\Item\Setting as ObjectSetting;
use Hilos\Database\Pages\HilosPageCatalog;
use Hilos\Database\Settings\Exception\SettingAccessorUnavailableException;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\Library\SettingsLibraryAgentDaemon;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Database\View\Collection\ContactBlocks;
use Hilos\Database\View\Collection\Contacts;
use Hilos\Database\View\Collection\Settings;
use Hilos\Hilos;
use Hilos\Pages\Contacts\AbstractHilosPublicContactsPage;
use Hilos\Pages\Contacts\HilosPublicContactsBrowserList;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Unit tests for the public `/contacts` page contract, browser list declaration, and wire sample.
 */
final class AbstractHilosPublicContactsPageTest extends TestCase
{
    private ?DbContext $previousDb;
    private ?SettingsAccessor $previousSetting;
    private ?SignalRouter $previousRouter;
    private ?BrowserContext $previousBrowser;
    /** @var class-string<Hilos> */
    private string $previousAppClass;
    /** @var array<string, mixed> */
    private array $previousInterests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        $this->previousSetting = Hilos::$setting;
        $this->previousRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        $this->previousAppClass = Hilos::appClass();
        foreach (['byConsumer', 'states', 'readsWhatIsDelivered'] as $property) {
            $this->previousInterests[$property] = new ReflectionProperty(SourceInterestRegistry::class, $property)->getValue();
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previousInterests as $property => $value) {
            new ReflectionProperty(SourceInterestRegistry::class, $property)->setValue(null, $value);
        }
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousAppClass);
        Hilos::$db = $this->previousDb;
        Hilos::$setting = $this->previousSetting;
        Hilos::$sr = $this->previousRouter;
        $this->previousAppClass::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }
        parent::tearDown();
    }

    public function testPageAndBrowserListDeclarePublicContactsContract(): void
    {
        self::assertSame('hilos_public_contacts', HilosPageConstants::HILOS_PUBLIC_CONTACTS);
        self::assertSame('subscription_page_hilos_public_contacts', HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_PUBLIC_CONTACTS);
        self::assertSame(HilosPageConstants::HILOS_PUBLIC_CONTACTS, AbstractHilosPublicContactsPage::PAGE);
        self::assertSame(PageReach::ROUTE, AbstractHilosPublicContactsPage::REACH);
        self::assertSame(PageAccessLevel::PUBLIC, AbstractHilosPublicContactsPage::ACCESS_LEVEL);
        self::assertSame('introLine', AbstractHilosPublicContactsPage::DATA_INTRO_LINE);
        self::assertSame(
            [BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_PUBLIC_CONTACTS],
            AbstractHilosPublicContactsPage::BROWSER,
        );
        self::assertSame([HilosPublicContactsBrowserList::class], AbstractHilosPublicContactsPage::REQUIRED_LISTS);
        self::assertContains(HilosDbContext::settings, AbstractHilosPublicContactsPage::READS_DB);

        self::assertSame('hilosPublicContacts', HilosPublicContactsBrowserList::LIST);
        self::assertSame([], HilosPublicContactsBrowserList::BINDING);
        self::assertSame('icon', HilosPublicContactsBrowserList::FIELD_ICON);
        self::assertSame('href', HilosPublicContactsBrowserList::FIELD_HREF);
        self::assertSame(
            [HilosPublicContactsBrowserList::DB_CONTACTS, HilosPublicContactsBrowserList::DB_CONTACT_BLOCKS],
            HilosPublicContactsBrowserList::BROWSER[BrowserListConfigKey::SOURCES],
        );

        $items = HilosPublicContactsBrowserList::BROWSER[BrowserListConfigKey::ITEMS];
        self::assertCount(2, $items);

        $anchor = $items[0];
        self::assertSame(HilosPublicContactsBrowserList::DB_CONTACTS, $anchor[BrowserListFieldKey::SOURCE]);
        self::assertSame(ObjectContact::id, $anchor[BrowserListFieldKey::ITEM_KEY]);
        self::assertSame([ObjectContact::visible => true], $anchor[BrowserListFieldKey::WHERE]);
        self::assertSame(
            [
                ObjectContact::id,
                ObjectContact::blockId,
                ObjectContact::type,
                ObjectContact::label,
                ObjectContact::value,
                ObjectContact::position,
            ],
            $anchor[BrowserListFieldKey::FIELDS],
        );
        self::assertSame(
            [HilosPublicContactsBrowserList::FIELD_ICON, HilosPublicContactsBrowserList::FIELD_HREF],
            $anchor[BrowserListFieldKey::COMPUTED],
        );
        self::assertSame(
            [HilosPublicContactsBrowserList::FIELD_ICON, HilosPublicContactsBrowserList::FIELD_HREF],
            $anchor[BrowserListFieldKey::NOT_PERSONAL],
        );

        $joinedBlock = $items[1];
        self::assertSame(HilosPublicContactsBrowserList::DB_CONTACT_BLOCKS, $joinedBlock[BrowserListFieldKey::SOURCE]);
        self::assertArrayNotHasKey(BrowserListFieldKey::ITEM_KEY, $joinedBlock);
        self::assertArrayNotHasKey(BrowserListFieldKey::MANY, $joinedBlock);
        self::assertSame([ObjectContactBlock::id => ObjectContact::blockId], $joinedBlock[BrowserListFieldKey::VIA]);
        self::assertSame([ObjectContactBlock::id, ObjectContact::blockId], BrowserSourceConfig::anchorFieldJoin($joinedBlock));
        self::assertSame(
            [
                ObjectContactBlock::id,
                ObjectContactBlock::title,
                ObjectContactBlock::description,
                ObjectContactBlock::position,
            ],
            $joinedBlock[BrowserListFieldKey::FIELDS],
        );
        self::assertSame(
            [
                ObjectContactBlock::title,
                ObjectContactBlock::description,
                ObjectContactBlock::position,
            ],
            $joinedBlock[BrowserListFieldKey::TRIGGERS],
        );
    }

    public function testFactoryKnowsPublicContactsWithoutAddingItToAdminCatalog(): void
    {
        self::assertArrayNotHasKey(HilosPageConstants::HILOS_PUBLIC_CONTACTS, HilosPageCatalog::CATALOG);

        $factory = new HilosPageFactory($this->createStub(PageAgentInterface::class), Hilos::class);
        self::assertTrue($factory->hasPage(HilosPageConstants::HILOS_PUBLIC_CONTACTS));

        $this->expectException(PageNotFoundException::class);
        $this->expectExceptionMessage("Hilos page 'hilos_public_contacts' requires implementation in project.");
        $factory->getPage(HilosPageConstants::HILOS_PUBLIC_CONTACTS);
    }

    public function testObservesIntroLineChangeFiltersBySourceKindCollectionAndSettingKey(): void
    {
        $introKey = ContactsSettingsCatalog::INTRO_LINE_KEY;

        self::assertTrue(AbstractHilosPublicContactsPage::observesIntroLineChange(
            SourceChange::dbCreated(HilosDbContext::settings, '1', [ObjectSetting::key => $introKey, ObjectSetting::value => 'Hi']),
        ));
        self::assertTrue(AbstractHilosPublicContactsPage::observesIntroLineChange(
            SourceChange::dbUpdated(HilosDbContext::settings, '1', [ObjectSetting::key => $introKey, ObjectSetting::value => 'Hi']),
        ));
        self::assertTrue(AbstractHilosPublicContactsPage::observesIntroLineChange(
            SourceChange::dbUpdated(
                HilosDbContext::settings,
                '1',
                [ObjectSetting::value => 'Renamed'],
                previous: [ObjectSetting::key => $introKey],
            ),
        ));
        self::assertTrue(AbstractHilosPublicContactsPage::observesIntroLineChange(
            SourceChange::dbUpdated(HilosDbContext::settings, '1', [ObjectSetting::value => 'Diff without key']),
        ));
        self::assertTrue(AbstractHilosPublicContactsPage::observesIntroLineChange(
            SourceChange::dbDeleted(HilosDbContext::settings, '1', [ObjectSetting::key => $introKey]),
        ));
        self::assertTrue(AbstractHilosPublicContactsPage::observesIntroLineChange(
            SourceChange::dbCleared(HilosDbContext::settings),
        ));

        self::assertFalse(AbstractHilosPublicContactsPage::observesIntroLineChange(
            SourceChange::dbCreated(HilosDbContext::settings, '2', [ObjectSetting::key => 'other.setting', ObjectSetting::value => 'x']),
        ));
        self::assertFalse(AbstractHilosPublicContactsPage::observesIntroLineChange(
            SourceChange::dbUpdated(
                HilosDbContext::settings,
                '2',
                [ObjectSetting::key => 'other.setting', ObjectSetting::value => 'x'],
                previous: [ObjectSetting::key => 'other.setting'],
            ),
        ));
        self::assertFalse(AbstractHilosPublicContactsPage::observesIntroLineChange(
            SourceChange::dbUpdated(
                HilosDbContext::settings,
                '2',
                [ObjectSetting::value => 'x'],
                previous: [ObjectSetting::key => 'other.setting'],
            ),
        ));
        self::assertFalse(AbstractHilosPublicContactsPage::observesIntroLineChange(
            SourceChange::dbDeleted(HilosDbContext::settings, '2', [ObjectSetting::key => 'other.setting']),
        ));
        self::assertFalse(AbstractHilosPublicContactsPage::observesIntroLineChange(
            SourceChange::dbUpdated(HilosDbContext::contacts, '1', [ObjectContact::value => 'hello@example.com']),
        ));
        self::assertFalse(AbstractHilosPublicContactsPage::observesIntroLineChange(
            SourceChange::dbCleared(HilosDbContext::contactBlocks),
        ));
        self::assertFalse(AbstractHilosPublicContactsPage::observesIntroLineChange(
            SourceChange::rtUpdated(HilosDbContext::settings, '1', [ObjectSetting::key => $introKey]),
        ));
    }

    public function testReadIntroLineRequiresSettingsAccessorAndReturnsDefaultOrPersistedValue(): void
    {
        Hilos::$setting = null;
        try {
            AbstractHilosPublicContactsPage::readIntroLine();
            self::fail('readIntroLine() must fail when Hilos::$setting is not initialized.');
        } catch (SettingAccessorUnavailableException) {
            self::assertTrue(true);
        }

        $this->mountInMemoryEnvironment(blocks: [], contacts: [], introLine: null);
        self::assertSame('', AbstractHilosPublicContactsPage::readIntroLine());

        $this->mountInMemoryEnvironment(blocks: [], contacts: [], introLine: 'Write to the team.');
        self::assertSame('Write to the team.', AbstractHilosPublicContactsPage::readIntroLine());
    }

    public function testTopologyValidatorAcceptsBoundContactsListAndRejectsMissingRequiredList(): void
    {
        $this->mountInMemoryEnvironment(blocks: [], contacts: [], introLine: null);

        $validator = new TopologyValidator();
        $validator->validate(PublicContactsUnitTestHilos::class);
        $validator->validateReferences(PublicContactsUnitTestHilos::class);

        self::assertSame(
            [HilosDbContext::contacts, HilosDbContext::contactBlocks],
            Hilos::$browser->dbSourceKeysOfPage(HilosPageConstants::HILOS_PUBLIC_CONTACTS),
        );

        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(HilosPublicContactsBrowserList::LIST);
        $validator->validate(PublicContactsMissingListTestHilos::class);
    }

    public function testSendsThePageAnswersOfItsWireContractSample(): void
    {
        WireContract::read('page/hilos_public_contacts.json')->prove([
            'guest-populated' => function (WireContractCase $case): void {
                $this->mountInMemoryEnvironment(
                    blocks: [
                        self::block(1, 'General', 'Direct lines for the team.', 1),
                        self::block(2, 'Project', null, 2),
                        self::block(3, 'Empty block', 'Hidden from guests.', 3),
                    ],
                    contacts: [
                        self::contact(1, 1, ContactType::EMAIL->value, 'Support', 'support@example.com', 1, true),
                        self::contact(2, 2, ContactType::GITHUB->value, null, 'hilos-dev/hilos', 1, true),
                        self::contact(3, 1, ContactType::PHONE->value, 'Private line', '+1 555 123 4567', 2, false),
                        self::contact(4, 3, ContactType::WEBSITE->value, 'Internal', 'https://example.com/internal', 1, false),
                    ],
                    introLine: 'Questions or ideas — reach out directly.',
                );

                $case->assertSent(WireContractServer::frame($this->subscribeGuestFrame('guest-populated')));
            },
            'guest-empty' => function (WireContractCase $case): void {
                $this->mountInMemoryEnvironment(
                    blocks: [
                        self::block(1, 'Empty block', 'No visible contacts.', 1),
                    ],
                    contacts: [
                        self::contact(1, 1, ContactType::EMAIL->value, 'Hidden', 'hidden@example.com', 1, false),
                    ],
                    introLine: null,
                );

                $case->assertSent(WireContractServer::frame($this->subscribeGuestFrame('guest-empty')));
            },
        ]);
    }

    /**
     * @param list<ObjectContactBlock> $blocks In-memory contact block rows
     * @param list<ObjectContact> $contacts In-memory contact rows
     * @param ?string $introLine Persisted contacts.intro_line value, or null to fall back to catalog default
     */
    private function mountInMemoryEnvironment(array $blocks, array $contacts, ?string $introLine): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, PublicContactsUnitTestHilos::class);
        Hilos::$sr = new PublicContactsUnitTestRouter();

        $db = new PublicContactsInMemoryDbContext($blocks, $contacts, $introLine);
        $db->configure();
        Hilos::$db = $db;
        Hilos::$setting = new SettingsAccessor(PublicContactsUnitSettingsCatalog::class);

        $browser = new PublicContactsUnitTestBrowser();
        PublicContactsUnitTestHilos::initBrowser($browser);

        foreach ([HilosDbContext::contacts, HilosDbContext::contactBlocks, HilosDbContext::settings] as $key) {
            SourceInterestRegistry::register(SourceChange::KIND_DB, $key, SourceConsumer::page(HilosPageConstants::HILOS_PUBLIC_CONTACTS));
            SourceInterestRegistry::markReady(SourceChange::KIND_DB, $key);
        }
    }

    /**
     * @param string $acceptKey Subscribing guest connection
     * @return SignalDTO Queued page_response signal
     */
    private function subscribeGuestFrame(string $acceptKey): SignalDTO
    {
        Hilos::$sr->subscribeToPage(
            HilosPageConstants::HILOS_PUBLIC_CONTACTS,
            new WebSocketPageSubscribeSignalDTO($acceptKey, HilosPageConstants::HILOS_PUBLIC_CONTACTS),
        );

        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('public-contacts-unit-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));
        (new PublicContactsUnitTestPage($agent))->onSubscribe($acceptKey, new PageRouteParams([]));

        $frame = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($frame);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frame->signalName->getName());
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $frame;
    }

    private static function block(int $id, string $title, ?string $description, int $position): ObjectContactBlock
    {
        $entity = new EntityContactBlock();
        $entity->id = $id;
        $entity->title = $title;
        $entity->description = $description;
        $entity->position = $position;
        $entity->flushRelated();

        return ObjectContactBlock::fromEntity($entity);
    }

    private static function contact(
        int $id,
        int $blockId,
        string $type,
        ?string $label,
        string $value,
        int $position,
        bool $visible,
    ): ObjectContact {
        $entity = new EntityContact();
        $entity->id = $id;
        $entity->block_id = $blockId;
        $entity->type = $type;
        $entity->label = $label;
        $entity->value = $value;
        $entity->position = $position;
        $entity->visible = $visible;
        $entity->flushRelated();

        return ObjectContact::fromEntity($entity);
    }
}

final class PublicContactsUnitTestPage extends AbstractHilosPublicContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = PublicContactsUnitTestAgent::AGENT_TYPE;
}

final class PublicContactsUnitTestAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'public_contacts_unit_agent';

    public function onStop(): void
    {
    }
}

final class PublicContactsUnitSettingsCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> */
    public static function getCatalog(): array
    {
        return ContactsSettingsCatalog::getCatalog();
    }
}

abstract class PublicContactsUnitTestHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::SETTINGS, HilosFeature::CONTACTS];
    protected const string SETTINGS_CATALOG = PublicContactsUnitSettingsCatalog::class;

    public const array AGENTS = [
        PublicContactsUnitTestAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => PublicContactsUnitTestAgent::class],
        ContactsLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => ContactsLibraryAgent::class,
            AgentRegistryKey::DAEMON => ContactsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        SettingsLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => SettingsLibraryAgent::class,
            AgentRegistryKey::DAEMON => SettingsLibraryAgentDaemon::class,
        ],
    ];

    public const array PAGES = [
        HilosPageConstants::HILOS_PUBLIC_CONTACTS => PublicContactsUnitTestPage::class,
    ];

    public const array BROWSER_LISTS = [
        HilosPublicContactsBrowserList::LIST => HilosPublicContactsBrowserList::class,
    ];

    public const array PAGE_LISTS = [
        HilosPageConstants::HILOS_PUBLIC_CONTACTS => [
            HilosPublicContactsBrowserList::LIST => HilosPublicContactsBrowserList::BINDING,
        ],
    ];
}

abstract class PublicContactsMissingListTestHilos extends PublicContactsUnitTestHilos
{
    public const array PAGE_LISTS = [];
}

final class PublicContactsUnitTestRouter extends SignalRouter
{
    /** @return class-string<Hilos> */
    protected function hilosClass(): string
    {
        return Hilos::appClass();
    }
}

final class PublicContactsUnitTestBrowser extends BrowserContext
{
}

final class PublicContactsInMemoryContactsObjects extends ObjectContacts
{
    /**
     * @param TableQueryDTO $query Snapshot query
     * @return array<string, mixed> Held contact rows without database I/O
     */
    public function queryPage(TableQueryDTO $query): array
    {
        return [
            TableConstants::RESULT_KEY_OBJECTS => $this->objects,
            TableConstants::RESULT_KEY_TOTAL_COUNT => count($this->objects),
            TableConstants::RESULT_KEY_TOTAL_EXACT => true,
            TableConstants::RESULT_KEY_FIRST_ANCHOR => null,
            TableConstants::RESULT_KEY_LAST_ANCHOR => null,
            TableConstants::RESULT_KEY_ROWS_BEFORE => 0,
            TableConstants::RESULT_KEY_FRAME => null,
        ];
    }
}

final class PublicContactsInMemoryBlocksObjects extends ObjectContactBlocks
{
    /**
     * @param TableQueryDTO $query Snapshot query
     * @return array<string, mixed> Held contact block rows without database I/O
     */
    public function queryPage(TableQueryDTO $query): array
    {
        return [
            TableConstants::RESULT_KEY_OBJECTS => $this->objects,
            TableConstants::RESULT_KEY_TOTAL_COUNT => count($this->objects),
            TableConstants::RESULT_KEY_TOTAL_EXACT => true,
            TableConstants::RESULT_KEY_FIRST_ANCHOR => null,
            TableConstants::RESULT_KEY_LAST_ANCHOR => null,
            TableConstants::RESULT_KEY_ROWS_BEFORE => 0,
            TableConstants::RESULT_KEY_FRAME => null,
        ];
    }
}

final class PublicContactsInMemorySettingsObjects extends ObjectSettings
{
    /**
     * @param TableQueryDTO $query Snapshot query
     * @return array<string, mixed> Held settings rows without database I/O
     */
    public function queryPage(TableQueryDTO $query): array
    {
        return [
            TableConstants::RESULT_KEY_OBJECTS => $this->objects,
            TableConstants::RESULT_KEY_TOTAL_COUNT => count($this->objects),
            TableConstants::RESULT_KEY_TOTAL_EXACT => true,
            TableConstants::RESULT_KEY_FIRST_ANCHOR => null,
            TableConstants::RESULT_KEY_LAST_ANCHOR => null,
            TableConstants::RESULT_KEY_ROWS_BEFORE => 0,
            TableConstants::RESULT_KEY_FRAME => null,
        ];
    }
}

final class PublicContactsInMemoryDbContext extends HilosDbContext
{
    /**
     * @param list<ObjectContactBlock> $blocks Seeded in-memory blocks
     * @param list<ObjectContact> $contacts Seeded in-memory contacts
     * @param ?string $introLine Optional persisted intro-line value
     */
    public function __construct(
        private readonly array $blocks,
        private readonly array $contacts,
        private readonly ?string $introLine,
    ) {
    }

    public function configure(): void
    {
        $blockCollection = PublicContactsInMemoryBlocksObjects::initEmpty();
        foreach ($this->blocks as $block) {
            $blockCollection[$block->id] = $block;
        }
        $contactCollection = PublicContactsInMemoryContactsObjects::initEmpty();
        foreach ($this->contacts as $contact) {
            $contactCollection[$contact->id] = $contact;
        }
        $settingCollection = PublicContactsInMemorySettingsObjects::initEmpty();
        if ($this->introLine !== null) {
            $entity = new EntitySetting();
            $entity->id = 1;
            $entity->key = ContactsSettingsCatalog::INTRO_LINE_KEY;
            $entity->type = SettingsCatalogConstants::TYPE_STRING;
            $entity->value = $this->introLine;
            $entity->flushRelated();
            $settingCollection[$entity->id] = ObjectSetting::fromEntity($entity);
        }

        $this->_objectCollections[self::contactBlocks] = $blockCollection;
        $this->_objectCollections[self::contacts] = $contactCollection;
        $this->_objectCollections[self::settings] = $settingCollection;

        $this->setRepresent(self::contactBlocks, ContactBlocks::class);
        $this->setRepresent(self::contacts, Contacts::class);
        $this->setRepresent(self::settings, Settings::class);
    }
}
