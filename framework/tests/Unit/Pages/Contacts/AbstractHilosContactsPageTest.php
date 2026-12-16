<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Pages\Contacts;

use Hilos\AdminViewMode\WireField;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Contacts\ContactsMoveDirection;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\ContactType;
use Hilos\Contacts\DTO\ContactsBlockAddSignalData;
use Hilos\Contacts\DTO\ContactsBlockMoveSignalData;
use Hilos\Contacts\DTO\ContactsBlockUpdateSignalData;
use Hilos\Contacts\DTO\ContactsContactAddSignalData;
use Hilos\Contacts\DTO\ContactsContactDeleteSignalData;
use Hilos\Contacts\DTO\ContactsContactMoveSignalData;
use Hilos\Contacts\DTO\ContactsContactUpdateSignalData;
use Hilos\Contacts\DTO\ContactsContactVisibilitySetSignalData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Action\ActionRefusal;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Browser\Config\BrowserListConfigKey;
use Hilos\Core\Browser\Config\BrowserListFieldKey;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Page\Exception\PageNotFoundException;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\DTO\UnknownActionPayloadDTO;
use Hilos\Core\Router\Exception\InvalidActionPayloadException;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\Topology\Exception\InvalidTopologyException;
use Hilos\Core\Topology\TopologyValidator;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseBinding;
use Hilos\Database\Entity\Item\Contact as EntityContact;
use Hilos\Database\Entity\Item\ContactBlock as EntityContactBlock;
use Hilos\Database\Entity\Item\Setting as EntitySetting;
use Hilos\Database\Object\Collection\ContactBlocks as ObjectContactBlocks;
use Hilos\Database\Object\Collection\Contacts as ObjectContacts;
use Hilos\Database\Object\Collection\Settings as ObjectSettings;
use Hilos\Database\Object\Item\Contact as ObjectContact;
use Hilos\Database\Object\Item\ContactBlock as ObjectContactBlock;
use Hilos\Database\Object\Item\Setting as ObjectSetting;
use Hilos\Database\Settings\Library\DTO\SettingWriteSignalData;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\Library\SettingsLibraryAgentDaemon;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Database\View\Collection\ContactBlocks;
use Hilos\Database\View\Collection\Contacts;
use Hilos\Database\View\Collection\Settings;
use Hilos\Hilos;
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
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\MaintenanceActionWireProof;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use Hilos\Users\AccountStandingResolver;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Unit tests for the admin `/hilos/contacts` page contract, browser list declarations, and wire sample.
 */
final class AbstractHilosContactsPageTest extends TestCase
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
        AccountStandingResolver::forgetAll();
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
        AccountStandingResolver::forgetAll();
        parent::tearDown();
    }

    public function testPageAndBrowserListsDeclareAdminContactsContract(): void
    {
        self::assertSame('hilos_contacts', HilosPageConstants::HILOS_CONTACTS);
        self::assertSame('subscription_page_hilos_contacts', HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CONTACTS);
        self::assertSame(HilosPageConstants::HILOS_CONTACTS, AbstractHilosContactsPage::PAGE);
        self::assertSame(PageReach::ROUTE, AbstractHilosContactsPage::REACH);
        self::assertSame(PageAccessLevel::ADMIN, AbstractHilosContactsPage::ACCESS_LEVEL);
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
        ], AbstractHilosContactsPage::ACTIONS);
        self::assertSame([], AbstractHilosContactsPage::READING_ACTIONS);
        self::assertSame([
            SignalTypeConstants::AGENT_SIGNAL => [
                HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE => HandoverAnswerSignalData::class,
            ],
        ], AbstractHilosContactsPage::SIGNALS);
        self::assertSame(AbstractHilosPublicContactsPage::DATA_INTRO_LINE, AbstractHilosContactsPage::DATA_INTRO_LINE);
        self::assertSame('introLine', AbstractHilosContactsPage::DATA_INTRO_LINE);
        self::assertSame('contactTypes', AbstractHilosContactsPage::DATA_CONTACT_TYPES);
        self::assertSame(
            [BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CONTACTS],
            AbstractHilosContactsPage::BROWSER,
        );
        self::assertSame(
            [HilosContactBlocksBrowserList::class, HilosAdminContactsBrowserList::class],
            AbstractHilosContactsPage::REQUIRED_LISTS,
        );
        self::assertContains(HilosDbContext::settings, AbstractHilosContactsPage::READS_DB);
        self::assertEquals(
            [AbstractHilosContactsPage::DATA_INTRO_LINE => WireField::notPersonal()],
            AbstractHilosContactsPage::introLineWireFields(),
        );

        self::assertSame('hilosContactBlocks', HilosContactBlocksBrowserList::LIST);
        self::assertSame([], HilosContactBlocksBrowserList::BINDING);
        self::assertSame(
            [HilosContactBlocksBrowserList::DB_CONTACT_BLOCKS],
            HilosContactBlocksBrowserList::BROWSER[BrowserListConfigKey::SOURCES],
        );
        $blockItems = HilosContactBlocksBrowserList::BROWSER[BrowserListConfigKey::ITEMS];
        self::assertCount(1, $blockItems);
        self::assertSame(HilosContactBlocksBrowserList::DB_CONTACT_BLOCKS, $blockItems[0][BrowserListFieldKey::SOURCE]);
        self::assertSame(ObjectContactBlock::id, $blockItems[0][BrowserListFieldKey::ITEM_KEY]);
        self::assertArrayNotHasKey(BrowserListFieldKey::WHERE, $blockItems[0]);
        self::assertSame(
            [
                ObjectContactBlock::id,
                ObjectContactBlock::title,
                ObjectContactBlock::description,
                ObjectContactBlock::position,
            ],
            $blockItems[0][BrowserListFieldKey::FIELDS],
        );

        self::assertSame('hilosAdminContacts', HilosAdminContactsBrowserList::LIST);
        self::assertSame([], HilosAdminContactsBrowserList::BINDING);
        self::assertSame('icon', HilosAdminContactsBrowserList::FIELD_ICON);
        self::assertSame('href', HilosAdminContactsBrowserList::FIELD_HREF);
        self::assertSame('typeLabel', HilosAdminContactsBrowserList::FIELD_TYPE_LABEL);
        self::assertSame(
            [HilosAdminContactsBrowserList::DB_CONTACTS],
            HilosAdminContactsBrowserList::BROWSER[BrowserListConfigKey::SOURCES],
        );
        $contactItems = HilosAdminContactsBrowserList::BROWSER[BrowserListConfigKey::ITEMS];
        self::assertCount(1, $contactItems);
        self::assertSame(HilosAdminContactsBrowserList::DB_CONTACTS, $contactItems[0][BrowserListFieldKey::SOURCE]);
        self::assertSame(ObjectContact::id, $contactItems[0][BrowserListFieldKey::ITEM_KEY]);
        self::assertArrayNotHasKey(BrowserListFieldKey::WHERE, $contactItems[0]);
        self::assertSame(
            [
                ObjectContact::id,
                ObjectContact::blockId,
                ObjectContact::type,
                ObjectContact::label,
                ObjectContact::value,
                ObjectContact::position,
                ObjectContact::visible,
            ],
            $contactItems[0][BrowserListFieldKey::FIELDS],
        );
        self::assertSame(
            [
                HilosAdminContactsBrowserList::FIELD_ICON,
                HilosAdminContactsBrowserList::FIELD_HREF,
                HilosAdminContactsBrowserList::FIELD_TYPE_LABEL,
            ],
            $contactItems[0][BrowserListFieldKey::COMPUTED],
        );
        self::assertSame(
            [
                HilosAdminContactsBrowserList::FIELD_ICON,
                HilosAdminContactsBrowserList::FIELD_HREF,
                HilosAdminContactsBrowserList::FIELD_TYPE_LABEL,
            ],
            $contactItems[0][BrowserListFieldKey::NOT_PERSONAL],
        );
    }

    public function testFactoryKnowsAdminContactsAndRequiresProjectImplementation(): void
    {
        $factory = new HilosPageFactory($this->createStub(PageAgentInterface::class), Hilos::class);
        self::assertTrue($factory->hasPage(HilosPageConstants::HILOS_CONTACTS));

        $this->expectException(PageNotFoundException::class);
        $this->expectExceptionMessage("Hilos page 'hilos_contacts' requires implementation in project.");
        $factory->getPage(HilosPageConstants::HILOS_CONTACTS);
    }

    public function testTopologyValidatorAcceptsBoundListsAndRejectsMissingBlocksList(): void
    {
        $this->mountInMemoryEnvironment(blocks: [], contacts: [], introLine: null, viewer: false);

        $validator = new TopologyValidator();
        $validator->validate(AdminContactsUnitTestHilos::class);
        $validator->validateReferences(AdminContactsUnitTestHilos::class);

        self::assertSame(
            [HilosDbContext::contactBlocks, HilosDbContext::contacts],
            Hilos::$browser->dbSourceKeysOfPage(HilosPageConstants::HILOS_CONTACTS),
        );

        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(HilosContactBlocksBrowserList::LIST);
        $validator->validate(AdminContactsMissingBlocksListTestHilos::class);
    }

    public function testTopologyValidatorRejectsMissingAdminContactsList(): void
    {
        $this->mountInMemoryEnvironment(blocks: [], contacts: [], introLine: null, viewer: false);

        $validator = new TopologyValidator();
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage(HilosAdminContactsBrowserList::LIST);
        $validator->validate(AdminContactsMissingContactsListTestHilos::class);
    }

    public function testSendsThePageAnswersOfItsWireContractSample(): void
    {
        $populatedBlocks = [
            self::block(1, 'General', 'Direct lines for the team.', 1),
            self::block(2, 'Project', null, 2),
            self::block(3, 'Empty block', 'No contacts yet.', 3),
        ];
        $populatedContacts = [
            self::contact(1, 1, ContactType::EMAIL->value, 'Support', 'support@example.com', 1, true),
            self::contact(2, 2, ContactType::GITHUB->value, null, 'hilos-dev/hilos', 1, true),
            self::contact(3, 1, ContactType::PHONE->value, 'Private line', '+1 555 123 4567', 2, false),
        ];

        WireContract::read('page/hilos_contacts.json')->prove([
            'admin-populated' => function (WireContractCase $case) use ($populatedBlocks, $populatedContacts): void {
                $this->mountInMemoryEnvironment(
                    blocks: $populatedBlocks,
                    contacts: $populatedContacts,
                    introLine: 'Questions or ideas — reach out directly.',
                    viewer: false,
                );

                $case->assertSent(WireContractServer::frame($this->subscribeFrame('admin-populated')));
            },
            'admin-empty' => function (WireContractCase $case): void {
                $this->mountInMemoryEnvironment(
                    blocks: [],
                    contacts: [],
                    introLine: null,
                    viewer: false,
                );

                $case->assertSent(WireContractServer::frame($this->subscribeFrame('admin-empty')));
            },
            'viewer-populated' => function (WireContractCase $case) use ($populatedBlocks, $populatedContacts): void {
                $this->mountInMemoryEnvironment(
                    blocks: $populatedBlocks,
                    contacts: $populatedContacts,
                    introLine: 'Questions or ideas — reach out directly.',
                    viewer: true,
                );

                $case->assertSent(WireContractServer::frame($this->subscribeFrame('viewer-populated')));
            },
        ]);
    }

    public function testContactDeleteActionDtoAndSignalDtoContracts(): void
    {
        self::assertSame([], HilosContactsContactDeleteActionDTO::SECRET_FIELDS);

        $direct = HilosContactsContactDeleteActionDTO::fromArray([HilosContactsContactDeleteActionDTO::id => 7]);
        self::assertSame(7, $direct->id);
        self::assertSame(HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE, $direct->getAction());
        self::assertSame([HilosContactsContactDeleteActionDTO::id => 7], $direct->toArray());

        $wrapped = HilosContactsContactDeleteActionDTO::fromArray([
            SignalPayloadConstants::FIELD_DATA => [HilosContactsContactDeleteActionDTO::id => 9],
        ]);
        self::assertSame(9, $wrapped->id);

        foreach ([0, -1] as $invalidId) {
            try {
                new HilosContactsContactDeleteActionDTO($invalidId);
                self::fail('Non-positive contact id must be refused.');
            } catch (InvalidFormatException $failure) {
                self::assertSame('Contact id must be a positive integer.', $failure->getMessage());
            }
        }

        try {
            HilosContactsContactDeleteActionDTO::fromArray([HilosContactsContactDeleteActionDTO::id => '7']);
            self::fail('Non-integer contact id must be refused.');
        } catch (InvalidFormatException) {
            self::assertTrue(true);
        }

        $ask = new ContactsContactDeleteSignalData(
            id: 7,
            replySignal: HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            acceptKey: 'ak-contacts-unit',
            requestId: 'req-1',
            action: HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE,
            successMessage: 'Contact deleted.',
        );
        self::assertSame($ask->toArray(), ContactsContactDeleteSignalData::fromArray($ask->toArray())->toArray());
    }

    public function testContactDeleteHandoverForwardsAnswersAndRefusesInvalidDispatches(): void
    {
        $this->mountInMemoryEnvironment(blocks: [], contacts: [], introLine: null, viewer: false);
        $page = $this->createPage();

        $page->beginActionDispatch('req-delete');
        try {
            $reply = $page->onAction(
                'ak-admin',
                HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE,
                new HilosContactsContactDeleteActionDTO(12),
            );
            self::assertNull($reply);
            self::assertTrue($page->actionReplyDeferred());
        } finally {
            $page->endActionDispatch();
        }

        $forwarded = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($forwarded);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame(HilosSignalConstants::CONTACTS_CONTACT_DELETE, $forwarded->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $forwarded->data);
        self::assertInstanceOf(ContactsContactDeleteSignalData::class, $forwarded->data->data);
        $ask = $forwarded->data->data;
        self::assertSame(12, $ask->id);
        self::assertSame(HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE, $ask->replySignal);
        self::assertSame('ak-admin', $ask->acceptKey);
        self::assertSame('req-delete', $ask->requestId);
        self::assertSame(HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE, $ask->action);
        self::assertSame('Contact deleted.', $ask->successMessage);

        $page->onSignalAgent(
            new AgentSignalData(HandoverAnswerSignalData::to($ask, null)),
            HilosAgentType::HILOS_CONTACTS_LIBRARY,
            HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
        );
        $ack = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($ack);
        self::assertSame(SignalConstants::ACTION_SUCCESS, $ack->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $ack->data);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $ack->data->data);
        self::assertSame('req-delete', $ack->data->data->requestId);
        self::assertSame('Contact deleted.', $ack->data->data->message);

        $untrackedAsk = new ContactsContactDeleteSignalData(
            id: 12,
            replySignal: HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            acceptKey: 'ak-admin',
            requestId: null,
            action: HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE,
            successMessage: 'Contact deleted.',
        );
        $page->onSignalAgent(
            new AgentSignalData(HandoverAnswerSignalData::to($untrackedAsk, ActionRefusal::said('This contact no longer exists.'))),
            HilosAgentType::HILOS_CONTACTS_LIBRARY,
            HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
        );
        $untrackedError = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($untrackedError);
        self::assertSame(SignalConstants::ACTION_ERROR, $untrackedError->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $untrackedError->data);
        self::assertInstanceOf(PageActionErrorSignalData::class, $untrackedError->data->data);
        self::assertNull($untrackedError->data->data->requestId);
        self::assertSame('This contact no longer exists.', $untrackedError->data->data->reason);

        try {
            $page->onAction('ak-admin', 'unknown_contacts_action', new UnknownActionPayloadDTO('unknown_contacts_action', []));
            self::fail('Unknown action must be refused.');
        } catch (AgentUnknownActionException) {
            self::assertTrue(true);
        }

        try {
            $page->onAction(
                'ak-admin',
                HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE,
                new UnknownActionPayloadDTO(HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE, []),
            );
            self::fail('Wrong action DTO must be refused.');
        } catch (InvalidActionPayloadException) {
            self::assertTrue(true);
        }

        try {
            $page->onSignalAgent(new AgentSignalData(new SignalData([])), 'sender', 'unknown_contacts_reply');
            self::fail('Unknown reply signal must be refused.');
        } catch (AgentUnknownSignalException) {
            self::assertTrue(true);
        }

        $this->expectException(InvalidAgentSignalPayloadException::class);
        $page->onSignalAgent(
            new AgentSignalData(new SignalData([])),
            HilosAgentType::HILOS_CONTACTS_LIBRARY,
            HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
        );
    }

    public function testMoveActionsForwardEachStepAndAnswerWithoutSuccessWords(): void
    {
        $this->mountInMemoryEnvironment(blocks: [], contacts: [], introLine: null, viewer: false);
        $page = $this->createPage();
        $moves = [
            [
                HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE,
                new HilosContactsBlockMoveActionDTO(4, ContactsMoveDirection::Down),
                HilosSignalConstants::CONTACTS_BLOCK_MOVE,
                ContactsBlockMoveSignalData::class,
                ContactsMoveDirection::Down,
                'The contact block no longer exists.',
            ],
            [
                HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE,
                new HilosContactsContactMoveActionDTO(4, ContactsMoveDirection::Up),
                HilosSignalConstants::CONTACTS_CONTACT_MOVE,
                ContactsContactMoveSignalData::class,
                ContactsMoveDirection::Up,
                'This contact no longer exists.',
            ],
        ];

        foreach ($moves as [$action, $dto, $signal, $askClass, $direction, $reason]) {
            self::assertSame([], $dto::SECRET_FIELDS);
            self::assertSame($action, $dto->getAction());
            self::assertNotContains($action, AbstractHilosContactsPage::READING_ACTIONS);

            $page->beginActionDispatch('req-move');
            try {
                self::assertNull($page->onAction('ak-admin', $action, $dto));
                self::assertTrue($page->actionReplyDeferred());
            } finally {
                $page->endActionDispatch();
            }

            $forwarded = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($forwarded);
            self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'No browser ack before the contacts writer answers.');
            self::assertSame($signal, $forwarded->signalName->getName());
            self::assertInstanceOf(AgentSignalData::class, $forwarded->data);
            $ask = $forwarded->data->data;
            self::assertInstanceOf($askClass, $ask);
            self::assertSame(4, $ask->id);
            self::assertSame($direction, $ask->direction);
            self::assertSame(HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE, $ask->replySignal);
            self::assertSame('ak-admin', $ask->acceptKey);
            self::assertSame('req-move', $ask->requestId);
            self::assertSame($action, $ask->action);
            self::assertNull($ask->successMessage);

            $page->onSignalAgent(
                new AgentSignalData(HandoverAnswerSignalData::to($ask, null)),
                HilosAgentType::HILOS_CONTACTS_LIBRARY,
                HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            );
            $ack = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($ack);
            self::assertSame(SignalConstants::ACTION_SUCCESS, $ack->signalName->getName());
            self::assertInstanceOf(WebSocketSignalData::class, $ack->data);
            self::assertInstanceOf(PageActionSuccessSignalData::class, $ack->data->data);
            self::assertSame('req-move', $ack->data->data->requestId);
            self::assertSame($action, $ack->data->data->action);
            self::assertNull($ack->data->data->message);

            $page->onSignalAgent(
                new AgentSignalData(HandoverAnswerSignalData::to($ask, ActionRefusal::said($reason))),
                HilosAgentType::HILOS_CONTACTS_LIBRARY,
                HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            );
            $error = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($error);
            self::assertSame(SignalConstants::ACTION_ERROR, $error->signalName->getName());
            self::assertInstanceOf(WebSocketSignalData::class, $error->data);
            self::assertInstanceOf(PageActionErrorSignalData::class, $error->data->data);
            self::assertSame('req-move', $error->data->data->requestId);
            self::assertSame($reason, $error->data->data->reason);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());

            try {
                $page->onAction('ak-admin', $action, new UnknownActionPayloadDTO($action, []));
                self::fail("Wrong action DTO must be refused for {$action}.");
            } catch (InvalidActionPayloadException) {
                self::assertTrue(true);
            }
        }
    }

    public function testContactDeleteWireContractSample(): void
    {
        $this->mountInMemoryEnvironment(blocks: [], contacts: [], introLine: null, viewer: false);
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('admin-contacts-wire-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));
        $factory = new HilosPageFactory($agent, AdminContactsUnitTestHilos::class);
        $page = new AdminContactsUnitTestPage($agent);

        WireContract::read('action/hilos_contacts_contact_delete.json')->prove([
            'request' => static function (WireContractCase $case) use ($factory): void {
                MaintenanceActionWireProof::request(
                    $case,
                    $factory,
                    'ak-contacts-wire',
                    HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE,
                    HilosContactsContactDeleteActionDTO::class,
                    [HilosContactsContactDeleteActionDTO::id => 1],
                );
            },
            'reply' => static function (WireContractCase $case) use ($page): void {
                $ask = new ContactsContactDeleteSignalData(
                    id: 1,
                    replySignal: HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
                    acceptKey: 'ak-contacts-wire',
                    requestId: MaintenanceActionWireProof::REQUEST_ID,
                    action: HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE,
                    successMessage: 'Contact deleted.',
                );
                $page->onSignalAgent(
                    new AgentSignalData(HandoverAnswerSignalData::to($ask, null)),
                    HilosAgentType::HILOS_CONTACTS_LIBRARY,
                    HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
                );
                MaintenanceActionWireProof::answer($case, 'ak-contacts-wire');
            },
            'refused' => static function (WireContractCase $case) use ($page): void {
                $ask = new ContactsContactDeleteSignalData(
                    id: 1,
                    replySignal: HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
                    acceptKey: 'ak-contacts-wire',
                    requestId: MaintenanceActionWireProof::REQUEST_ID,
                    action: HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE,
                    successMessage: 'Contact deleted.',
                );
                $page->onSignalAgent(
                    new AgentSignalData(HandoverAnswerSignalData::to($ask, ActionRefusal::said('This contact no longer exists.'))),
                    HilosAgentType::HILOS_CONTACTS_LIBRARY,
                    HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
                );
                MaintenanceActionWireProof::answer($case, 'ak-contacts-wire');
            },
        ]);
    }

    public function testContactVisibilitySetOnlyForwardsFromAnAdmin(): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, AdminContactsUnitTestHilos::class);
        Hilos::$sr = new AdminContactsUnitTestRouter();
        Hilos::$db = null;
        AdminContactsUnitTestHilos::initBrowser(new AdminContactsUnitTestBrowser(viewer: false));

        $router = new PageSignalRouter(
            new HilosPageFactory(new AdminContactsUnitTestAgent(), AdminContactsUnitTestHilos::class),
            new ActionRouteConfig(AdminContactsUnitTestHilos::getPageActionRoutes()),
            new SignalRouteConfig(AdminContactsUnitTestHilos::getPageSignalRoutes()),
        );
        $action = HilosSignalConstants::HILOS_CONTACTS_CONTACT_VISIBILITY_SET;
        $request = ['id' => 12, 'visible' => false];

        $router->dispatchAction(new WebSocketActionSignalDTO('ak-admin', $action, $request, 'hide'), SignalSource::WEBSOCKET);
        $forwarded = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($forwarded);
        self::assertSame(HilosSignalConstants::CONTACTS_CONTACT_VISIBILITY_SET, $forwarded->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $forwarded->data);
        self::assertInstanceOf(ContactsContactVisibilitySetSignalData::class, $forwarded->data->data);
        self::assertSame($request + [
            'replySignal' => HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            'acceptKey' => 'ak-admin',
            'requestId' => 'hide',
            'action' => $action,
            'successMessage' => null,
        ], $forwarded->data->data->toArray());
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        AdminContactsUnitTestHilos::initBrowser(new AdminContactsUnitTestBrowser(viewer: true));
        $router->dispatchAction(new WebSocketActionSignalDTO('ak-viewer', $action, $request, 'view-hide'), SignalSource::WEBSOCKET);
        $refusal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($refusal);
        self::assertSame(SignalConstants::ACTION_ERROR, $refusal->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $refusal->data);
        self::assertSame('ak-viewer', $refusal->data->targetAcceptKey);
        self::assertInstanceOf(PageActionErrorSignalData::class, $refusal->data->data);
        self::assertSame($action, $refusal->data->data->action);
        self::assertSame('view-hide', $refusal->data->data->requestId);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testProvesBlockAddActionWireContractSample(): void
    {
        $acceptKey = 'contacts-block-add-admin';
        $action = HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, AdminContactsUnitTestHilos::class);
        Hilos::$sr = new AdminContactsUnitTestRouter();
        Hilos::$db = null;
        AdminContactsUnitTestHilos::initBrowser(new AdminContactsUnitTestBrowser(viewer: false));

        $agent = new AdminContactsUnitTestAgent();
        $factory = new HilosPageFactory($agent, AdminContactsUnitTestHilos::class);
        $router = new PageSignalRouter(
            $factory,
            new ActionRouteConfig(AdminContactsUnitTestHilos::getPageActionRoutes()),
            new SignalRouteConfig(AdminContactsUnitTestHilos::getPageSignalRoutes()),
        );

        WireContract::read('action/hilos_contacts_block_add.json')->prove([
            'request' => static fn (WireContractCase $case) => MaintenanceActionWireProof::request(
                $case,
                $factory,
                $acceptKey,
                $action,
                HilosContactsBlockAddActionDTO::class,
                ['title' => 'Support', 'description' => 'Direct lines for the team.'],
            ),
            'request-no-description' => static fn (WireContractCase $case) => MaintenanceActionWireProof::request(
                $case,
                $factory,
                $acceptKey,
                $action,
                HilosContactsBlockAddActionDTO::class,
                ['title' => 'Support', 'description' => null],
            ),
            'reply' => static function (WireContractCase $case) use ($router, $acceptKey, $action): void {
                $router->dispatchAction(
                    new WebSocketActionSignalDTO(
                        $acceptKey,
                        $action,
                        ['title' => 'Support', 'description' => 'Direct lines for the team.'],
                        MaintenanceActionWireProof::REQUEST_ID,
                    ),
                    SignalSource::WEBSOCKET,
                );
                $askFrame = Hilos::$sr->getNextQueuedSignal();
                self::assertNotNull($askFrame);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
                self::assertSame(HilosSignalConstants::CONTACTS_BLOCK_ADD, $askFrame->signalName->getName());
                self::assertInstanceOf(AgentSignalData::class, $askFrame->data);
                self::assertInstanceOf(ContactsBlockAddSignalData::class, $askFrame->data->data);

                $router->dispatchAgentSignal(
                    new AgentSignalData(HandoverAnswerSignalData::to($askFrame->data->data, null)),
                    HilosAgentType::HILOS_CONTACTS_LIBRARY,
                    HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
                );
                MaintenanceActionWireProof::answer($case, $acceptKey);
            },
            'refused' => static function (WireContractCase $case) use ($router, $acceptKey, $action): void {
                $router->dispatchAction(
                    new WebSocketActionSignalDTO(
                        $acceptKey,
                        $action,
                        ['title' => '', 'description' => null],
                        MaintenanceActionWireProof::REQUEST_ID,
                    ),
                    SignalSource::WEBSOCKET,
                );
                $askFrame = Hilos::$sr->getNextQueuedSignal();
                self::assertNotNull($askFrame);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
                self::assertInstanceOf(AgentSignalData::class, $askFrame->data);
                self::assertInstanceOf(ContactsBlockAddSignalData::class, $askFrame->data->data);

                try {
                    ObjectContactBlock::assertValidTitle($askFrame->data->data->title);
                    self::fail('Empty title must raise ValidationException.');
                } catch (ValidationException $failure) {
                    $refusal = ActionRefusal::fromThrowable($failure);
                }

                $router->dispatchAgentSignal(
                    new AgentSignalData(HandoverAnswerSignalData::to($askFrame->data->data, $refusal)),
                    HilosAgentType::HILOS_CONTACTS_LIBRARY,
                    HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
                );
                MaintenanceActionWireProof::answer($case, $acceptKey);
            },
        ]);
    }

    public function testProvesBlockUpdateActionWireContractSample(): void
    {
        $acceptKey = 'contacts-block-update-admin';
        $action = HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE;
        $saved = [
            'id' => 1,
            'title' => 'Support',
            'description' => 'Direct lines for the team.',
            'expectedTitle' => 'General',
            'expectedDescription' => 'Main desk',
        ];
        $cleared = [
            'id' => 1,
            'title' => 'Support',
            'description' => null,
            'expectedTitle' => 'General',
            'expectedDescription' => null,
        ];
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, AdminContactsUnitTestHilos::class);
        Hilos::$sr = new AdminContactsUnitTestRouter();
        Hilos::$db = null;
        AdminContactsUnitTestHilos::initBrowser(new AdminContactsUnitTestBrowser(viewer: false));

        $agent = new AdminContactsUnitTestAgent();
        $factory = new HilosPageFactory($agent, AdminContactsUnitTestHilos::class);
        $router = new PageSignalRouter(
            $factory,
            new ActionRouteConfig(AdminContactsUnitTestHilos::getPageActionRoutes()),
            new SignalRouteConfig(AdminContactsUnitTestHilos::getPageSignalRoutes()),
        );

        WireContract::read('action/hilos_contacts_block_update.json')->prove([
            'request' => static fn (WireContractCase $case) => MaintenanceActionWireProof::request(
                $case,
                $factory,
                $acceptKey,
                $action,
                HilosContactsBlockUpdateActionDTO::class,
                $saved,
            ),
            'request-clear-description' => static fn (WireContractCase $case) => MaintenanceActionWireProof::request(
                $case,
                $factory,
                $acceptKey,
                $action,
                HilosContactsBlockUpdateActionDTO::class,
                $cleared,
            ),
            'reply' => static function (WireContractCase $case) use ($router, $acceptKey, $action, $saved): void {
                $router->dispatchAction(
                    new WebSocketActionSignalDTO($acceptKey, $action, $saved, MaintenanceActionWireProof::REQUEST_ID),
                    SignalSource::WEBSOCKET,
                );
                $askFrame = Hilos::$sr->getNextQueuedSignal();
                self::assertNotNull($askFrame);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
                self::assertSame(HilosSignalConstants::CONTACTS_BLOCK_UPDATE, $askFrame->signalName->getName());
                self::assertInstanceOf(AgentSignalData::class, $askFrame->data);
                self::assertInstanceOf(ContactsBlockUpdateSignalData::class, $askFrame->data->data);
                self::assertSame(MaintenanceActionWireProof::REQUEST_ID, $askFrame->data->data->requestId);
                self::assertSame($action, $askFrame->data->data->action);
                self::assertSame('Contact block saved.', $askFrame->data->data->successMessage);

                $router->dispatchAgentSignal(
                    new AgentSignalData(HandoverAnswerSignalData::to($askFrame->data->data, null)),
                    HilosAgentType::HILOS_CONTACTS_LIBRARY,
                    HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
                );
                MaintenanceActionWireProof::answer($case, $acceptKey);
            },
            'refused-empty-title' => static function (WireContractCase $case) use ($router, $acceptKey, $action): void {
                $router->dispatchAction(
                    new WebSocketActionSignalDTO(
                        $acceptKey,
                        $action,
                        [
                            'id' => 1,
                            'title' => '',
                            'description' => null,
                            'expectedTitle' => 'General',
                            'expectedDescription' => null,
                        ],
                        MaintenanceActionWireProof::REQUEST_ID,
                    ),
                    SignalSource::WEBSOCKET,
                );
                $askFrame = Hilos::$sr->getNextQueuedSignal();
                self::assertNotNull($askFrame);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
                self::assertInstanceOf(AgentSignalData::class, $askFrame->data);
                self::assertInstanceOf(ContactsBlockUpdateSignalData::class, $askFrame->data->data);

                try {
                    ObjectContactBlock::assertValidTitle($askFrame->data->data->title);
                    self::fail('Empty title must raise ValidationException.');
                } catch (ValidationException $failure) {
                    $refusal = ActionRefusal::fromThrowable($failure);
                }

                $router->dispatchAgentSignal(
                    new AgentSignalData(HandoverAnswerSignalData::to($askFrame->data->data, $refusal)),
                    HilosAgentType::HILOS_CONTACTS_LIBRARY,
                    HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
                );
                MaintenanceActionWireProof::answer($case, $acceptKey);
            },
            'refused-stale' => static function (WireContractCase $case) use ($router, $acceptKey, $action, $saved): void {
                $router->dispatchAction(
                    new WebSocketActionSignalDTO($acceptKey, $action, $saved, MaintenanceActionWireProof::REQUEST_ID),
                    SignalSource::WEBSOCKET,
                );
                $askFrame = Hilos::$sr->getNextQueuedSignal();
                self::assertNotNull($askFrame);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
                self::assertInstanceOf(ContactsBlockUpdateSignalData::class, $askFrame->data->data);
                $router->dispatchAgentSignal(
                    new AgentSignalData(HandoverAnswerSignalData::to(
                        $askFrame->data->data,
                        ActionRefusal::said('The contact block changed elsewhere. Review the current values and save again.'),
                    )),
                    HilosAgentType::HILOS_CONTACTS_LIBRARY,
                    HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
                );
                MaintenanceActionWireProof::answer($case, $acceptKey);
            },
            'refused-missing' => static function (WireContractCase $case) use ($router, $acceptKey, $action, $saved): void {
                $router->dispatchAction(
                    new WebSocketActionSignalDTO($acceptKey, $action, $saved, MaintenanceActionWireProof::REQUEST_ID),
                    SignalSource::WEBSOCKET,
                );
                $askFrame = Hilos::$sr->getNextQueuedSignal();
                self::assertNotNull($askFrame);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
                self::assertInstanceOf(ContactsBlockUpdateSignalData::class, $askFrame->data->data);
                $router->dispatchAgentSignal(
                    new AgentSignalData(HandoverAnswerSignalData::to(
                        $askFrame->data->data,
                        ActionRefusal::said('The contact block no longer exists.'),
                    )),
                    HilosAgentType::HILOS_CONTACTS_LIBRARY,
                    HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
                );
                MaintenanceActionWireProof::answer($case, $acceptKey);
            },
        ]);
    }

    public function testIntroLineDtoReadsWrappedStringsAndRefusesIncompleteOrMistypedFields(): void
    {
        $clear = [
            HilosContactsIntroLineUpdateActionDTO::introLine => '',
            HilosContactsIntroLineUpdateActionDTO::expectedIntroLine => '  Earlier text.  ',
        ];
        self::assertSame($clear, HilosContactsIntroLineUpdateActionDTO::fromArray([
            SignalPayloadConstants::FIELD_DATA => $clear,
        ])->toArray());

        foreach ([
            [HilosContactsIntroLineUpdateActionDTO::introLine => 'New text.'],
            [HilosContactsIntroLineUpdateActionDTO::expectedIntroLine => ''],
            [HilosContactsIntroLineUpdateActionDTO::introLine => 123, HilosContactsIntroLineUpdateActionDTO::expectedIntroLine => ''],
            [HilosContactsIntroLineUpdateActionDTO::introLine => '', HilosContactsIntroLineUpdateActionDTO::expectedIntroLine => null],
        ] as $invalid) {
            try {
                HilosContactsIntroLineUpdateActionDTO::fromArray($invalid);
                self::fail('Both fields must carry strings.');
            } catch (InvalidFormatException $failure) {
                self::assertNotSame('', $failure->getMessage());
            }
        }
    }

    public function testProvesIntroLineUpdateActionWireContractSample(): void
    {
        $acceptKey = 'contacts-intro-admin';
        $action = HilosSignalConstants::HILOS_CONTACTS_INTRO_LINE_UPDATE;
        $introLine = '  Reach our team here.  ';
        $saved = [
            HilosContactsIntroLineUpdateActionDTO::introLine => $introLine,
            HilosContactsIntroLineUpdateActionDTO::expectedIntroLine => '',
        ];
        $cleared = [
            HilosContactsIntroLineUpdateActionDTO::introLine => '',
            HilosContactsIntroLineUpdateActionDTO::expectedIntroLine => $introLine,
        ];
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, AdminContactsUnitTestHilos::class);
        Hilos::$sr = new AdminContactsUnitTestRouter();
        Hilos::$db = null;
        AdminContactsUnitTestHilos::initBrowser(new AdminContactsUnitTestBrowser(viewer: false));

        $factory = new HilosPageFactory(new AdminContactsUnitTestAgent(), AdminContactsUnitTestHilos::class);
        $router = new PageSignalRouter(
            $factory,
            new ActionRouteConfig(AdminContactsUnitTestHilos::getPageActionRoutes()),
            new SignalRouteConfig(AdminContactsUnitTestHilos::getPageSignalRoutes()),
        );
        $answer = static function (WireContractCase $case, array $body, ?ActionRefusal $refusal) use ($router, $acceptKey, $action): void {
            $router->dispatchAction(
                new WebSocketActionSignalDTO($acceptKey, $action, $body, MaintenanceActionWireProof::REQUEST_ID),
                SignalSource::WEBSOCKET,
            );
            $frame = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($frame);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            self::assertSame(HilosSignalConstants::HILOS_SETTING_WRITE, $frame->signalName->getName());
            self::assertInstanceOf(AgentSignalData::class, $frame->data);
            $ask = $frame->data->data;
            self::assertInstanceOf(SettingWriteSignalData::class, $ask);
            self::assertSame(ContactsSettingsCatalog::INTRO_LINE_KEY, $ask->key);
            self::assertSame($body[HilosContactsIntroLineUpdateActionDTO::introLine], $ask->value);
            self::assertSame($body[HilosContactsIntroLineUpdateActionDTO::expectedIntroLine], $ask->expectedString);

            $router->dispatchAgentSignal(
                new AgentSignalData(HandoverAnswerSignalData::to($ask, $refusal)),
                HilosAgentType::HILOS_SETTINGS_LIBRARY,
                $ask->replySignal,
            );
            MaintenanceActionWireProof::answer($case, $acceptKey);
        };

        WireContract::read('action/hilos_contacts_intro_line_update.json')->prove([
            'request' => static fn (WireContractCase $case) => MaintenanceActionWireProof::request(
                $case, $factory, $acceptKey, $action, HilosContactsIntroLineUpdateActionDTO::class, $saved,
            ),
            'request-clear-intro-line' => static fn (WireContractCase $case) => MaintenanceActionWireProof::request(
                $case, $factory, $acceptKey, $action, HilosContactsIntroLineUpdateActionDTO::class, $cleared,
            ),
            'reply' => static fn (WireContractCase $case) => $answer($case, $saved, null),
            'refused-invalid-value' => static fn (WireContractCase $case) => $answer(
                $case,
                [
                    HilosContactsIntroLineUpdateActionDTO::introLine => "First line.\nSecond line.",
                    HilosContactsIntroLineUpdateActionDTO::expectedIntroLine => $introLine,
                ],
                ActionRefusal::said('Intro line must be a single line without control characters.'),
            ),
            'refused-stale' => static fn (WireContractCase $case) => $answer(
                $case,
                $cleared,
                ActionRefusal::said('This setting changed. Review the current value and try again.'),
            ),
        ]);
    }

    public function testProvesContactUpdateActionWireContractSample(): void
    {
        $acceptKey = 'contacts-contact-update-admin';
        $action = HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE;
        $saved = [
            'id' => 1,
            'blockId' => 2,
            'type' => ContactType::EMAIL->value,
            'value' => 'help@example.com',
            'label' => 'Help desk',
            'expectedBlockId' => 1,
            'expectedType' => ContactType::EMAIL->value,
            'expectedValue' => 'support@example.com',
            'expectedLabel' => 'Support',
        ];
        $cleared = array_replace($saved, ['label' => null]);
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, AdminContactsUnitTestHilos::class);
        Hilos::$sr = new AdminContactsUnitTestRouter();
        Hilos::$db = null;
        AdminContactsUnitTestHilos::initBrowser(new AdminContactsUnitTestBrowser(viewer: false));

        $factory = new HilosPageFactory(new AdminContactsUnitTestAgent(), AdminContactsUnitTestHilos::class);
        $router = new PageSignalRouter(
            $factory,
            new ActionRouteConfig(AdminContactsUnitTestHilos::getPageActionRoutes()),
            new SignalRouteConfig(AdminContactsUnitTestHilos::getPageSignalRoutes()),
        );
        $forward = static function (array $body) use ($router, $acceptKey, $action): ContactsContactUpdateSignalData {
            $router->dispatchAction(
                new WebSocketActionSignalDTO($acceptKey, $action, $body, MaintenanceActionWireProof::REQUEST_ID),
                SignalSource::WEBSOCKET,
            );
            $frame = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($frame);
            self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'The gatekeeper defers the browser reply');
            self::assertSame(HilosSignalConstants::CONTACTS_CONTACT_UPDATE, $frame->signalName->getName());
            self::assertInstanceOf(AgentSignalData::class, $frame->data);
            self::assertInstanceOf(ContactsContactUpdateSignalData::class, $frame->data->data);
            self::assertSame($body + [
                'replySignal' => HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
                'acceptKey' => $acceptKey,
                'requestId' => MaintenanceActionWireProof::REQUEST_ID,
                'action' => $action,
                'successMessage' => 'Contact saved.',
            ], $frame->data->data->toArray());

            return $frame->data->data;
        };
        $answer = static function (
            WireContractCase $case,
            ContactsContactUpdateSignalData $ask,
            ?ActionRefusal $refusal,
        ) use ($router, $acceptKey): void {
            $router->dispatchAgentSignal(
                new AgentSignalData(HandoverAnswerSignalData::to($ask, $refusal)),
                HilosAgentType::HILOS_CONTACTS_LIBRARY,
                $ask->replySignal,
            );
            MaintenanceActionWireProof::answer($case, $acceptKey);
        };

        WireContract::read('action/hilos_contacts_contact_update.json')->prove([
            'request' => static fn (WireContractCase $case) => MaintenanceActionWireProof::request(
                $case,
                $factory,
                $acceptKey,
                $action,
                HilosContactsContactUpdateActionDTO::class,
                $saved,
            ),
            'request-clear-label' => static fn (WireContractCase $case) => MaintenanceActionWireProof::request(
                $case,
                $factory,
                $acceptKey,
                $action,
                HilosContactsContactUpdateActionDTO::class,
                $cleared,
            ),
            'reply' => static fn (WireContractCase $case) => $answer($case, $forward($saved), null),
            'refused-invalid-value' => static function (WireContractCase $case) use ($forward, $answer, $saved): void {
                $ask = $forward(array_replace($saved, ['value' => 'help desk']));
                try {
                    ContactType::fromKey($ask->type)->normalizeValue($ask->value);
                    self::fail('An invalid address must be refused.');
                } catch (ValidationException $failure) {
                    $answer($case, $ask, ActionRefusal::fromThrowable($failure));
                }
            },
            'refused-stale' => static fn (WireContractCase $case) => $answer(
                $case,
                $forward($cleared),
                ActionRefusal::said('The contact changed elsewhere. Review the current values and save again.'),
            ),
            'refused-missing' => static fn (WireContractCase $case) => $answer(
                $case,
                $forward($saved),
                ActionRefusal::said('This contact no longer exists.'),
            ),
        ]);
    }

    public function testContactAddActionWireContractSample(): void
    {
        $this->mountInMemoryEnvironment(blocks: [], contacts: [], introLine: null, viewer: false);
        Hilos::$db = null;
        Hilos::$setting = null;
        AccountStandingResolver::forgetAll();
        $acceptKey = 'admin-contacts-add';
        $requestId = '1';
        $action = HilosSignalConstants::HILOS_CONTACT_ADD;
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('admin-contacts-unit-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));
        $factory = new HilosPageFactory($agent, AdminContactsUnitTestHilos::class);
        $router = new PageSignalRouter(
            $factory,
            new ActionRouteConfig(AdminContactsUnitTestHilos::getPageActionRoutes()),
            new SignalRouteConfig(AdminContactsUnitTestHilos::getPageSignalRoutes()),
        );

        WireContract::read('action/hilos_contact_add.json')->prove([
            'request' => function (WireContractCase $case) use ($acceptKey, $requestId, $action, $factory): void {
                $client = WebSocketClientTestProbe::createSocketless();
                $client->acceptKey = $acceptKey;
                $client->acceptedActions = [$action];
                $client->acceptJson($case->json());

                $signal = Hilos::$sr->getNextQueuedSignal();
                self::assertNotNull($signal);
                self::assertSame(SignalTypeConstants::ACTION, $signal->signalType->getType());
                self::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
                self::assertSame($acceptKey, $signal->data->acceptKey);
                self::assertSame($action, $signal->data->action);
                self::assertSame($requestId, $signal->data->requestId);
                $dto = $factory->createActionPayloadDTO($signal->data->action, $signal->data->data);
                self::assertInstanceOf(HilosContactAddActionDTO::class, $dto);
                self::assertSame(1, $dto->blockId);
                self::assertSame('email', $dto->type);
                self::assertSame('Support', $dto->label);
                self::assertSame('support@example.com', $dto->value);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
            },
            'saved' => function (WireContractCase $case) use ($acceptKey, $requestId, $action, $router): void {
                $router->dispatchAction(
                    new WebSocketActionSignalDTO(
                        $acceptKey,
                        $action,
                        [
                            HilosContactAddActionDTO::blockId => 1,
                            HilosContactAddActionDTO::type => 'email',
                            HilosContactAddActionDTO::label => 'Support',
                            HilosContactAddActionDTO::value => 'support@example.com',
                        ],
                        $requestId,
                    ),
                    'websocket',
                );

                $signal = Hilos::$sr->getNextQueuedSignal();
                self::assertNotNull($signal);
                self::assertSame(HilosSignalConstants::CONTACTS_CONTACT_ADD, $signal->signalName->getName());
                self::assertInstanceOf(AgentSignalData::class, $signal->data);
                $ask = $signal->data->data;
                self::assertInstanceOf(ContactsContactAddSignalData::class, $ask);
                self::assertSame(1, $ask->blockId);
                self::assertSame('email', $ask->type);
                self::assertSame('Support', $ask->label);
                self::assertSame('support@example.com', $ask->value);
                self::assertSame($acceptKey, $ask->acceptKey);
                self::assertSame($requestId, $ask->requestId);
                self::assertSame($action, $ask->action);
                self::assertSame('Contact added.', $ask->successMessage);
                self::assertSame(HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE, $ask->replySignal);
                self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'The reply waits for the contacts library.');

                $router->dispatchAgentSignal(new AgentSignalData(HandoverAnswerSignalData::to($ask, null)), 'writer', $ask->replySignal);
                $case->assertSent($this->contactAddReplyFrame($acceptKey));
            },
            'refused' => function (WireContractCase $case) use ($acceptKey, $requestId, $action, $router): void {
                $router->dispatchAction(
                    new WebSocketActionSignalDTO(
                        $acceptKey,
                        $action,
                        [
                            HilosContactAddActionDTO::blockId => 1,
                            HilosContactAddActionDTO::type => 'email',
                            HilosContactAddActionDTO::label => 'Support',
                            HilosContactAddActionDTO::value => 'not-an-email',
                        ],
                        $requestId,
                    ),
                    'websocket',
                );

                $signal = Hilos::$sr->getNextQueuedSignal();
                self::assertNotNull($signal);
                self::assertInstanceOf(AgentSignalData::class, $signal->data);
                $ask = $signal->data->data;
                self::assertInstanceOf(ContactsContactAddSignalData::class, $ask);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());

                $refusal = ActionRefusal::fromThrowable(new ValidationException('Enter a valid email address.'));
                $router->dispatchAgentSignal(new AgentSignalData(HandoverAnswerSignalData::to($ask, $refusal)), 'writer', $ask->replySignal);
                $case->assertSent($this->contactAddReplyFrame($acceptKey));
            },
        ]);
    }

    public function testOnActionAndOnSignalAgentRefuseWrongDtosAndUnknownNames(): void
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $page = new AdminContactsUnitTestPage($agent);
        $wrongDto = new class extends ActionPayloadDTO {
            public function getAction(): string
            {
                return 'other';
            }

            public static function fromArray(array $data): static
            {
                return new static();
            }

            public function toArray(): array
            {
                return [];
            }
        };

        foreach ([HilosSignalConstants::HILOS_CONTACT_ADD, HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE] as $action) {
            try {
                $page->onAction('conn', $action, $wrongDto);
                self::fail("Expected InvalidActionPayloadException for {$action}.");
            } catch (InvalidActionPayloadException) {
                self::assertTrue(true);
            }
        }

        try {
            $page->onAction('conn', 'unknown_contact_action', $wrongDto);
            self::fail('Expected AgentUnknownActionException.');
        } catch (AgentUnknownActionException) {
            self::assertTrue(true);
        }

        try {
            $page->onSignalAgent(new AgentSignalData(new SignalData([])), 'writer', HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE);
            self::fail('Expected InvalidAgentSignalPayloadException.');
        } catch (InvalidAgentSignalPayloadException) {
            self::assertTrue(true);
        }

        $this->expectException(AgentUnknownSignalException::class);
        $page->onSignalAgent(new AgentSignalData(new SignalData([])), 'writer', 'unknown_contacts_signal');
    }

    private function createPage(): AdminContactsUnitTestPage
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('admin-contacts-unit-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));

        return new AdminContactsUnitTestPage($agent);
    }

    /**
     * @param string $acceptKey Connection receiving the action acknowledgement
     * @return string Serialized action reply frame
     */
    private function contactAddReplyFrame(string $acceptKey): string
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame($acceptKey, $signal->data->targetAcceptKey);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return WireContractServer::frame($signal);
    }

    /**
     * @param list<ObjectContactBlock> $blocks In-memory contact block rows
     * @param list<ObjectContact> $contacts In-memory contact rows
     * @param ?string $introLine Persisted contacts.intro_line value, or null to fall back to catalog default
     * @param bool $viewer Whether the subscribing connection is an admin-view-mode viewer
     */
    private function mountInMemoryEnvironment(array $blocks, array $contacts, ?string $introLine, bool $viewer): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, AdminContactsUnitTestHilos::class);
        Hilos::$sr = new AdminContactsUnitTestRouter();

        $db = new AdminContactsInMemoryDbContext($blocks, $contacts, $introLine);
        $db->configure();
        Hilos::$db = $db;
        Hilos::$setting = new SettingsAccessor(AdminContactsUnitSettingsCatalog::class);

        $browser = new AdminContactsUnitTestBrowser(viewer: $viewer);
        AdminContactsUnitTestHilos::initBrowser($browser);

        foreach ([HilosDbContext::contacts, HilosDbContext::contactBlocks, HilosDbContext::settings] as $key) {
            SourceInterestRegistry::register(SourceChange::KIND_DB, $key, SourceConsumer::page(HilosPageConstants::HILOS_CONTACTS));
            SourceInterestRegistry::markReady(SourceChange::KIND_DB, $key);
        }
    }

    /**
     * @param string $acceptKey Subscribing connection
     * @return SignalDTO Queued page_response signal
     */
    private function subscribeFrame(string $acceptKey): SignalDTO
    {
        Hilos::$sr->subscribeToPage(
            HilosPageConstants::HILOS_CONTACTS,
            new WebSocketPageSubscribeSignalDTO($acceptKey, HilosPageConstants::HILOS_CONTACTS),
        );

        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('admin-contacts-unit-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));
        (new AdminContactsUnitTestPage($agent))->onSubscribe($acceptKey, new PageRouteParams([]));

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

final class AdminContactsUnitTestPage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AdminContactsUnitTestAgent::AGENT_TYPE;
}

final class AdminContactsUnitTestAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'admin_contacts_unit_agent';

    public function onStop(): void
    {
    }
}

final class AdminContactsUnitSettingsCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> */
    public static function getCatalog(): array
    {
        return ContactsSettingsCatalog::getCatalog();
    }
}

abstract class AdminContactsUnitTestHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::SETTINGS, HilosFeature::CONTACTS];
    protected const string SETTINGS_CATALOG = AdminContactsUnitSettingsCatalog::class;

    public const array AGENTS = [
        AdminContactsUnitTestAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => AdminContactsUnitTestAgent::class],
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
        HilosPageConstants::HILOS_CONTACTS => AdminContactsUnitTestPage::class,
    ];

    public const array BROWSER_LISTS = [
        HilosContactBlocksBrowserList::LIST => HilosContactBlocksBrowserList::class,
        HilosAdminContactsBrowserList::LIST => HilosAdminContactsBrowserList::class,
    ];

    public const array PAGE_LISTS = [
        HilosPageConstants::HILOS_CONTACTS => [
            HilosContactBlocksBrowserList::LIST => HilosContactBlocksBrowserList::BINDING,
            HilosAdminContactsBrowserList::LIST => HilosAdminContactsBrowserList::BINDING,
        ],
    ];
}

abstract class AdminContactsMissingBlocksListTestHilos extends AdminContactsUnitTestHilos
{
    public const array PAGE_LISTS = [
        HilosPageConstants::HILOS_CONTACTS => [
            HilosAdminContactsBrowserList::LIST => HilosAdminContactsBrowserList::BINDING,
        ],
    ];
}

abstract class AdminContactsMissingContactsListTestHilos extends AdminContactsUnitTestHilos
{
    public const array PAGE_LISTS = [
        HilosPageConstants::HILOS_CONTACTS => [
            HilosContactBlocksBrowserList::LIST => HilosContactBlocksBrowserList::BINDING,
        ],
    ];
}

final class AdminContactsUnitTestRouter extends SignalRouter
{
    /** @return class-string<Hilos> */
    protected function hilosClass(): string
    {
        return Hilos::appClass();
    }
}

final class AdminContactsUnitTestBrowser extends BrowserContext
{
    public function __construct(
        private readonly bool $viewer,
    ) {
        parent::__construct();
    }

    public function isAdminViewModeViewer(PageAccessLevel $level, string $acceptKey): bool
    {
        return $this->viewer;
    }

    public function isAdmin(int $userId): bool
    {
        return !$this->viewer;
    }

    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return ConnectionIdentity::resolved($this->viewer ? null : 1);
    }
}

final class AdminContactsInMemoryContactsObjects extends ObjectContacts
{
    public function getDatabase(): ?DatabaseBinding
    {
        return static::entityClass()::getDatabase();
    }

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

final class AdminContactsInMemoryBlocksObjects extends ObjectContactBlocks
{
    public function getDatabase(): ?DatabaseBinding
    {
        return static::entityClass()::getDatabase();
    }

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

final class AdminContactsInMemorySettingsObjects extends ObjectSettings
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

final class AdminContactsInMemoryDbContext extends HilosDbContext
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
        $blockCollection = AdminContactsInMemoryBlocksObjects::initEmpty();
        foreach ($this->blocks as $block) {
            $blockCollection[$block->id] = $block;
        }
        $contactCollection = AdminContactsInMemoryContactsObjects::initEmpty();
        foreach ($this->contacts as $contact) {
            $contactCollection[$contact->id] = $contact;
        }
        $settingCollection = AdminContactsInMemorySettingsObjects::initEmpty();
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
