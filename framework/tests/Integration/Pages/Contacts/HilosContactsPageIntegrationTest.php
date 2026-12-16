<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration\Pages\Contacts;

use Closure;
use Hilos\AdminViewMode\HiddenValue;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\ContactType;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\Exception\PageForbiddenException;
use Hilos\Core\Page\Exception\PageUnauthorizedException;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAccessGate;
use Hilos\Core\Page\PageAccessVerdict;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageResendOutcome;
use Hilos\Core\Page\PageResender;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Entity\Item\Contact as EntityContact;
use Hilos\Database\Entity\Item\ContactBlock as EntityContactBlock;
use Hilos\Database\Entity\Item\Setting as EntitySetting;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\Library\SettingsLibraryAgentDaemon;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Hilos;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;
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
use Hilos\Runtime\State\Item\AdminViewModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Integration\FrameworkIntegrationTestCase;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AccountStandingResolver;
use ReflectionProperty;

/**
 * Integration tests for live WebSocket delivery, access control, and admin view mode on `/hilos/contacts`.
 *
 * Uses the ordinary real-commit lifecycle outside an always-rollback scope because
 * committed writes drive SourceChangeBus fan-out and BrowserContext delivery.
 */
final class HilosContactsPageIntegrationTest extends FrameworkIntegrationTestCase
{
    private const string OWNER_AGENT_ID = 'admin-contacts-page-integration-owner';
    private const array TABLES = [
        'hilos_user',
        'hilos_user_merge',
        'hilos_account_deletion',
        EntitySetting::_table,
        EntityContactBlock::_table,
        EntityContact::_table,
    ];
    private const int ADMIN_USER_ID = 7;
    private const int MEMBER_USER_ID = 5;
    private const string ADMIN_A = 'admin-contacts-a';
    private const string ADMIN_B = 'admin-contacts-b';
    private const string VIEWER_GUEST = 'viewer-contacts-guest';
    private const string VIEWER_MEMBER = 'viewer-contacts-member';
    private const string UNRELATED_SETTING_KEY = 'contacts_admin_test.unrelated_flag';

    private ?DbContext $previousDb = null;
    private ?RtContext $previousRt = null;
    private ?SettingsAccessor $previousSetting = null;
    private ?SignalRouter $previousRouter = null;
    private ?BrowserContext $previousBrowser = null;
    /** @var class-string<Hilos> */
    private string $previousAppClass = Hilos::class;
    /** @var array<string, mixed> */
    private array $previousBus = [];
    /** @var array<string, mixed> */
    private array $previousInterests = [];
    /** @var array<string, mixed> */
    private array $previousStanding = [];
    private int $ownerToken;
    private AdminContactsPageIntegrationBrowser $browser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        $this->previousRt = Hilos::$rt;
        $this->previousSetting = Hilos::$setting;
        $this->previousRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        $this->previousAppClass = Hilos::appClass();
        foreach (['mirrors', 'reactions', 'provenance'] as $property) {
            $this->previousBus[$property] = new ReflectionProperty(SourceChangeBus::class, $property)->getValue();
        }
        foreach (['byConsumer', 'states', 'readsWhatIsDelivered'] as $property) {
            $this->previousInterests[$property] = new ReflectionProperty(SourceInterestRegistry::class, $property)->getValue();
        }
        foreach (['standings', 'lapsedUserIds', 'epoch'] as $property) {
            $this->previousStanding[$property] = new ReflectionProperty(AccountStandingResolver::class, $property)->getValue();
        }
        new ReflectionProperty(AccountStandingResolver::class, 'standings')->setValue(null, []);

        self::dropStubTables();
        self::createStubTables();
        Database::sqlRun("INSERT INTO hilos_user (id, name, admin) VALUES (7, 'Admin', 1), (5, 'Viewer', 0)");
        Schema::reset();
        Schema::initialize();

        TruthSourceRegistry::register(HilosDbContext::contactBlocks, TruthSourceKeys::all(), self::OWNER_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::contacts, TruthSourceKeys::all(), self::OWNER_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::settings, TruthSourceKeys::all(), self::OWNER_AGENT_ID);
        RtTruthSourceRegistry::register(AdminViewModeRuntime::RT_ITEM, TruthSourceKeys::all(), self::OWNER_AGENT_ID);
        $this->ownerToken = ExecutionContext::push(new ExecutionFrame(agentId: self::OWNER_AGENT_ID));

        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, AdminContactsPageIntegrationHilos::class);
        Hilos::$sr = new AdminContactsPageIntegrationRouter();
        Hilos::$db = new AdminContactsPageIntegrationDbContext();
        Hilos::$db->configure();
        Hilos::$rt = new AdminContactsPageIntegrationRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        Hilos::$setting = new SettingsAccessor(AdminContactsPageIntegrationSettingsCatalog::class);
        $this->browser = new AdminContactsPageIntegrationBrowser(
            identities: [
                self::ADMIN_A => self::ADMIN_USER_ID,
                self::ADMIN_B => self::ADMIN_USER_ID,
                self::VIEWER_GUEST => null,
                self::VIEWER_MEMBER => self::MEMBER_USER_ID,
            ],
            adminUserIds: [self::ADMIN_USER_ID],
        );
        AdminContactsPageIntegrationHilos::initBrowser($this->browser);
        $this->switchAdminViewMode(false);

        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        SourceChangeBus::subscribe(new AdminContactsPageIntegrationChangeForwarder());

        foreach ([HilosDbContext::contactBlocks, HilosDbContext::contacts, HilosDbContext::settings] as $key) {
            SourceInterestRegistry::register(SourceChange::KIND_DB, $key, SourceConsumer::page(HilosPageConstants::HILOS_CONTACTS));
            SourceInterestRegistry::markReady(SourceChange::KIND_DB, $key);
        }
    }

    protected function tearDown(): void
    {
        try {
            self::dropStubTables();
            Schema::reset();
        } finally {
            TruthSourceRegistry::unregisterAgent(self::OWNER_AGENT_ID);
            RtTruthSourceRegistry::unregisterAgent(self::OWNER_AGENT_ID);
            ExecutionContext::pop($this->ownerToken);
            foreach ($this->previousBus as $property => $value) {
                new ReflectionProperty(SourceChangeBus::class, $property)->setValue(null, $value);
            }
            foreach ($this->previousInterests as $property => $value) {
                new ReflectionProperty(SourceInterestRegistry::class, $property)->setValue(null, $value);
            }
            foreach ($this->previousStanding as $property => $value) {
                new ReflectionProperty(AccountStandingResolver::class, $property)->setValue(null, $value);
            }
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousAppClass);
            Hilos::$db = $this->previousDb;
            Hilos::$rt = $this->previousRt;
            Hilos::$setting = $this->previousSetting;
            Hilos::$sr = $this->previousRouter;
            $this->previousAppClass::initBrowser($this->previousBrowser);
            if ($this->previousBrowser === null) {
                Hilos::resetBrowser();
            }
            parent::tearDown();
        }
    }

    public function testAdminAndViewerSubscriptionsDeliverHeadEmptyBlocksHiddenContactsAndWireContract(): void
    {
        $emptySignal = $this->subscribeConnection(self::ADMIN_A);
        $emptyResponse = $this->extractPageResponse($emptySignal);
        self::assertSame(HilosPageConstants::HILOS_CONTACTS, $emptyResponse->pageKey);
        self::assertSame('', $emptyResponse->payload->data[AbstractHilosContactsPage::DATA_INTRO_LINE]);
        self::assertSame(ContactType::catalog(), $emptyResponse->payload->data[AbstractHilosContactsPage::DATA_CONTACT_TYPES]);
        self::assertSame('Contacts', $emptyResponse->payload->data[PageCatalogConstants::WIRE_PAGE_LABEL]);
        self::assertSame(
            'The public contacts page: blocks, contacts and their order.',
            $emptyResponse->payload->data[PageCatalogConstants::WIRE_PAGE_LEAD],
        );
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_CONTACTS, 'label' => 'Contacts'],
        ], $emptyResponse->payload->data[PageCatalogConstants::WIRE_PAGE_BREADCRUMB]);
        self::assertSame([], $emptyResponse->payload->data[PageCatalogConstants::WIRE_PAGE_CHILDREN]);
        self::assertSame([
            'page' => HilosPageConstants::HILOS_CONTACTS,
            'label' => 'Contacts',
            'lead' => 'The public contacts page: blocks, contacts and their order.',
        ], $emptyResponse->payload->data[PageCatalogConstants::WIRE_PAGE_HEAD_OWNER]);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_CONTACTS, 'label' => 'Overview'],
        ], $emptyResponse->payload->data[PageCatalogConstants::WIRE_PAGE_TABS]);
        self::assertSame([
            HilosContactBlocksBrowserList::LIST => [],
            HilosAdminContactsBrowserList::LIST => [],
        ], $emptyResponse->payload->lists);

        $general = Hilos::$db->contactBlocks->actions->create('General', 'Direct lines for the team.');
        $project = Hilos::$db->contactBlocks->actions->create('Project', null);
        $emptyBlock = Hilos::$db->contactBlocks->actions->create('Empty block', 'No contacts yet.');
        Hilos::$db->contacts->actions->create($general->id, ContactType::EMAIL, 'support@example.com', 'Support', visible: true);
        Hilos::$db->contacts->actions->create($project->id, ContactType::GITHUB, 'hilos-dev/hilos', null, visible: true);
        Hilos::$db->contacts->actions->create($general->id, ContactType::PHONE, '+1 555 123 4567', 'Private line', visible: false);
        Hilos::$db->settings->actions->add(
            ContactsSettingsCatalog::INTRO_LINE_KEY,
            'Questions or ideas — reach out directly.',
            Hilos::$setting->catalog(),
        );
        self::assertGreaterThan(0, $emptyBlock->id);
        $this->flushAndDrainBrowserFrames();

        $adminPopulatedSignal = $this->subscribeConnection(self::ADMIN_B);

        $this->switchAdminViewMode(true);
        self::assertSame(
            PageAccessVerdict::VIEW,
            PageAccessGate::verdict(AdminContactsPageIntegrationPage::class, self::VIEWER_GUEST),
        );
        self::assertSame(
            PageAccessVerdict::VIEW,
            PageAccessGate::verdict(AdminContactsPageIntegrationPage::class, self::VIEWER_MEMBER),
        );

        $viewerGuestSignal = $this->subscribeConnection(self::VIEWER_GUEST);
        $viewerMemberSignal = $this->subscribeConnection(self::VIEWER_MEMBER);
        $viewerGuestResponse = $this->extractPageResponse($viewerGuestSignal);
        $viewerMemberResponse = $this->extractPageResponse($viewerMemberSignal);
        self::assertSame(ContactType::catalog(), $viewerGuestResponse->payload->data[AbstractHilosContactsPage::DATA_CONTACT_TYPES]);
        self::assertSame(ContactType::catalog(), $viewerMemberResponse->payload->data[AbstractHilosContactsPage::DATA_CONTACT_TYPES]);
        $this->assertContainsNoHiddenValue($viewerGuestResponse->toArray());
        $this->assertContainsNoHiddenValue($viewerMemberResponse->toArray());

        WireContract::read('page/hilos_contacts.json')->prove([
            'admin-empty' => static function (WireContractCase $case) use ($emptySignal): void {
                $case->assertSent(WireContractServer::frame($emptySignal));
            },
            'admin-populated' => static function (WireContractCase $case) use ($adminPopulatedSignal): void {
                $case->assertSent(WireContractServer::frame($adminPopulatedSignal));
            },
            'viewer-populated' => static function (WireContractCase $case) use ($viewerGuestSignal, $viewerMemberSignal): void {
                $case->assertSent(WireContractServer::frame($viewerGuestSignal));
                $case->assertSent(WireContractServer::frame($viewerMemberSignal));
            },
        ]);

        // Verify computed icon, href, and typeLabel for all six closed ContactType values.
        $allTypesBlock = Hilos::$db->contactBlocks->actions->create('All types', 'Six built-in channels.');
        $email = Hilos::$db->contacts->actions->create($allTypesBlock->id, ContactType::EMAIL, 'team@example.com', 'Team');
        $phone = Hilos::$db->contacts->actions->create($allTypesBlock->id, ContactType::PHONE, '+1 (555) 123-4567', 'Desk');
        $site = Hilos::$db->contacts->actions->create($allTypesBlock->id, ContactType::WEBSITE, 'https://example.com/docs');
        $telegram = Hilos::$db->contacts->actions->create($allTypesBlock->id, ContactType::TELEGRAM, '@hilos_team', 'Channel');
        $linkedin = Hilos::$db->contacts->actions->create($allTypesBlock->id, ContactType::LINKEDIN, 'in/hilos-author');
        $github = Hilos::$db->contacts->actions->create($allTypesBlock->id, ContactType::GITHUB, 'hilos-dev/sdk');
        $this->flushAndDrainBrowserFrames();

        $allResponse = $this->extractPageResponse($this->subscribeConnection(self::ADMIN_A));
        $itemsByKey = array_column(
            $allResponse->payload->lists[HilosAdminContactsBrowserList::LIST][PagePayload::items],
            PagePayload::slots,
            PagePayload::itemKey,
        );
        self::assertSame(
            ['bi-envelope', 'mailto:team@example.com', 'Email'],
            $this->computedFields($itemsByKey[$email->id][HilosDbContext::contacts]),
        );
        self::assertSame(
            ['bi-telephone', 'tel:+15551234567', 'Phone'],
            $this->computedFields($itemsByKey[$phone->id][HilosDbContext::contacts]),
        );
        self::assertSame(
            ['bi-globe', 'https://example.com/docs', 'Website'],
            $this->computedFields($itemsByKey[$site->id][HilosDbContext::contacts]),
        );
        self::assertSame(
            ['bi-telegram', 'https://t.me/hilos_team', 'Telegram'],
            $this->computedFields($itemsByKey[$telegram->id][HilosDbContext::contacts]),
        );
        self::assertSame(
            ['bi-linkedin', 'https://www.linkedin.com/in/hilos-author', 'LinkedIn'],
            $this->computedFields($itemsByKey[$linkedin->id][HilosDbContext::contacts]),
        );
        self::assertSame(
            ['bi-github', 'https://github.com/hilos-dev/sdk', 'GitHub'],
            $this->computedFields($itemsByKey[$github->id][HilosDbContext::contacts]),
        );
    }

    public function testGuestAndNonAdminAreRefusedWhenAdminViewModeIsOff(): void
    {
        $this->switchAdminViewMode(false);
        $router = $this->createPageRouter();

        self::assertSame(
            PageResendOutcome::Refused,
            $router->resendPage(AdminContactsPageIntegrationPage::PAGE, self::VIEWER_GUEST, []),
        );
        $guestSignal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($guestSignal);
        self::assertNotSame(SignalTypeConstants::PAGE_RESPONSE, $guestSignal->signalName->getName());
        self::assertSame(HttpConstants::HTTP_UNAUTHORIZED, $guestSignal->data->data->httpCode);

        self::assertSame(
            PageResendOutcome::Refused,
            $router->resendPage(AdminContactsPageIntegrationPage::PAGE, self::VIEWER_MEMBER, []),
        );
        $memberSignal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($memberSignal);
        self::assertNotSame(SignalTypeConstants::PAGE_RESPONSE, $memberSignal->signalName->getName());
        self::assertSame(HttpConstants::HTTP_FORBIDDEN, $memberSignal->data->data->httpCode);

        try {
            PageAccessGate::assert(AdminContactsPageIntegrationPage::class, self::VIEWER_GUEST);
            self::fail('Guest must receive 401 when admin view mode is off.');
        } catch (PageUnauthorizedException) {
            self::assertTrue(true);
        }

        $this->expectException(PageForbiddenException::class);
        PageAccessGate::assert(AdminContactsPageIntegrationPage::class, self::VIEWER_MEMBER);
    }

    public function testPageDeclaresWriteActionsAndWriteDoneSignalWithoutReadingActions(): void
    {
        $expectedActions = [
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
        ];
        $expectedSignals = [
            SignalTypeConstants::AGENT_SIGNAL => [
                HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE => HandoverAnswerSignalData::class,
            ],
        ];

        self::assertSame($expectedActions, AbstractHilosContactsPage::ACTIONS);
        self::assertSame([], AbstractHilosContactsPage::READING_ACTIONS);
        self::assertSame($expectedSignals, AbstractHilosContactsPage::SIGNALS);
        self::assertSame($expectedActions, AdminContactsPageIntegrationPage::ACTIONS);
        self::assertSame([], AdminContactsPageIntegrationPage::READING_ACTIONS);
        self::assertSame($expectedSignals, AdminContactsPageIntegrationPage::SIGNALS);
    }

    public function testLiveBlockAndContactMutationsDeliverDeltasToAdminAndViewerWithoutMasking(): void
    {
        $this->switchAdminViewMode(true);
        $this->subscribeConnection(self::ADMIN_A);
        $this->subscribeConnection(self::VIEWER_GUEST);

        // Creating an empty block delivers on hilosContactBlocks to both admin and viewer.
        $blockA = Hilos::$db->contactBlocks->actions->create('Block A', 'First block');
        $blockB = Hilos::$db->contactBlocks->actions->create('Block B', null);
        $createdBlocksByTarget = $this->flushAndDrainBrowserFramesByTarget();
        foreach ([self::ADMIN_A, self::VIEWER_GUEST] as $target) {
            self::assertCount(1, $createdBlocksByTarget[$target]);
            $this->assertContainsNoHiddenValue($createdBlocksByTarget[$target][0]->toArray());
            $blockItems = array_column(
                $createdBlocksByTarget[$target][0]->payload->lists[HilosContactBlocksBrowserList::LIST][PagePayload::items],
                PagePayload::slots,
                PagePayload::itemKey,
            );
            self::assertSame('Block A', $blockItems[$blockA->id][HilosDbContext::contactBlocks]['title']);
            self::assertSame('Block B', $blockItems[$blockB->id][HilosDbContext::contactBlocks]['title']);
        }

        // Updating and reordering a block delivers updated fields on hilosContactBlocks.
        $blockA->actions->update('Block A edited', 'Updated subtitle');
        $blockA->actions->setPosition(3);
        $editedBlocks = $this->flushAndDrainBrowserFramesByTarget();
        $editedSlot = $editedBlocks[self::VIEWER_GUEST][0]
            ->payload->lists[HilosContactBlocksBrowserList::LIST][PagePayload::items][0][PagePayload::slots][HilosDbContext::contactBlocks];
        self::assertSame('Block A edited', $editedSlot['title']);
        self::assertSame('Updated subtitle', $editedSlot['description']);
        self::assertSame(3, $editedSlot['position']);

        // Creating a hidden contact still delivers on hilosAdminContacts with visible = false and computed fields.
        $contact = Hilos::$db->contacts->actions->create($blockA->id, ContactType::EMAIL, 'hidden@example.com', 'Hidden', visible: false);
        $createdContacts = $this->flushAndDrainBrowserFramesByTarget();
        foreach ([self::ADMIN_A, self::VIEWER_GUEST] as $target) {
            $slot = $createdContacts[$target][0]
                ->payload->lists[HilosAdminContactsBrowserList::LIST][PagePayload::items][0][PagePayload::slots][HilosDbContext::contacts];
            self::assertFalse($slot['visible']);
            self::assertSame($blockA->id, $slot['blockId']);
            self::assertSame(['bi-envelope', 'mailto:hidden@example.com', 'Email'], $this->computedFields($slot));
        }

        // Moving the contact to another block and changing type updates blockId and recomputes icon/href/typeLabel.
        $contact->actions->update($blockB->id, ContactType::TELEGRAM, '@hilos_desk', 'Desk');
        $movedContacts = $this->flushAndDrainBrowserFramesByTarget();
        $movedSlot = $movedContacts[self::ADMIN_A][0]
            ->payload->lists[HilosAdminContactsBrowserList::LIST][PagePayload::items][0][PagePayload::slots][HilosDbContext::contacts];
        self::assertSame($blockB->id, $movedSlot['blockId']);
        self::assertSame(['bi-telegram', 'https://t.me/hilos_desk', 'Telegram'], $this->computedFields($movedSlot));

        // Toggling visibility updates visible live without deleting the row from the admin list.
        $contact->actions->setVisible(true);
        $toggledContacts = $this->flushAndDrainBrowserFramesByTarget();
        $toggledList = $toggledContacts[self::VIEWER_GUEST][0]->payload->lists[HilosAdminContactsBrowserList::LIST];
        self::assertArrayNotHasKey(PagePayload::deleted, $toggledList);
        self::assertTrue($toggledList[PagePayload::items][0][PagePayload::slots][HilosDbContext::contacts]['visible']);

        // Deleting block B cascades deletion of its contact and sends deleted ids on both lists.
        $contactId = $contact->id;
        $blockBId = $blockB->id;
        $blockB->actions->delete();
        $deletedFrames = $this->flushAndDrainBrowserFramesByTarget();
        foreach ([self::ADMIN_A, self::VIEWER_GUEST] as $target) {
            $lists = $deletedFrames[$target][0]->payload->lists;
            self::assertSame([PagePayload::deleted => [$blockBId]], $lists[HilosContactBlocksBrowserList::LIST]);
            self::assertSame([PagePayload::deleted => [$contactId]], $lists[HilosAdminContactsBrowserList::LIST]);
        }
    }

    public function testIntroLineChangesSendUnmaskedPageDataToAdminAndViewerWithoutResettingLists(): void
    {
        $this->switchAdminViewMode(true);
        $block = Hilos::$db->contactBlocks->actions->create('General');
        Hilos::$db->contacts->actions->create($block->id, ContactType::EMAIL, 'team@example.com', 'Team', visible: true);
        $this->flushAndDrainBrowserFrames();

        $this->subscribeConnection(self::ADMIN_A);
        $this->subscribeConnection(self::VIEWER_GUEST);

        Hilos::$db->settings->actions->add(
            ContactsSettingsCatalog::INTRO_LINE_KEY,
            'Reach us anytime.',
            Hilos::$setting->catalog(),
        );
        $addFrames = $this->flushAndDrainBrowserFramesByTarget();
        foreach ([self::ADMIN_A, self::VIEWER_GUEST] as $target) {
            self::assertCount(1, $addFrames[$target]);
            self::assertSame(HilosPageConstants::HILOS_CONTACTS, $addFrames[$target][0]->pageKey);
            self::assertSame([AbstractHilosContactsPage::DATA_INTRO_LINE => 'Reach us anytime.'], $addFrames[$target][0]->payload->data);
            self::assertSame([], $addFrames[$target][0]->payload->lists);
            $this->assertContainsNoHiddenValue($addFrames[$target][0]->toArray());
        }

        Hilos::$db->settings[ContactsSettingsCatalog::INTRO_LINE_KEY]->actions->updateValue('Updated intro.');
        $updateFrames = $this->flushAndDrainBrowserFramesByTarget();
        foreach ([self::ADMIN_A, self::VIEWER_GUEST] as $target) {
            self::assertCount(1, $updateFrames[$target]);
            self::assertSame([AbstractHilosContactsPage::DATA_INTRO_LINE => 'Updated intro.'], $updateFrames[$target][0]->payload->data);
            self::assertSame([], $updateFrames[$target][0]->payload->lists);
        }

        Hilos::$db->settings[ContactsSettingsCatalog::INTRO_LINE_KEY]->actions->updateValue('');
        $clearFrames = $this->flushAndDrainBrowserFramesByTarget();
        foreach ([self::ADMIN_A, self::VIEWER_GUEST] as $target) {
            self::assertCount(1, $clearFrames[$target]);
            self::assertSame([AbstractHilosContactsPage::DATA_INTRO_LINE => ''], $clearFrames[$target][0]->payload->data);
            self::assertSame([], $clearFrames[$target][0]->payload->lists);
        }

        Hilos::$db->settings->actions->add(
            self::UNRELATED_SETTING_KEY,
            'ignored',
            Hilos::$setting->catalog(),
        );
        self::assertSame([], $this->flushAndDrainBrowserFrames());
    }

    public function testDeliveryDebtIsRepaidWholeOnIntroLineChangeAndDatabaseRecovery(): void
    {
        $block = Hilos::$db->contactBlocks->actions->create('General');
        $contact = Hilos::$db->contacts->actions->create($block->id, ContactType::EMAIL, 'help@example.com', 'Help', visible: false);
        Hilos::$db->settings->actions->add(
            ContactsSettingsCatalog::INTRO_LINE_KEY,
            'Initial intro.',
            Hilos::$setting->catalog(),
        );
        $this->flushAndDrainBrowserFrames();

        $resender = new AdminContactsPageIntegrationResender(function (string $acceptKey): void {
            $this->runPageSubscribe($acceptKey);
        });
        $this->browser->bindPageResender($resender);

        $this->subscribeConnection(self::ADMIN_A);
        self::assertTrue(Hilos::$sr->markPageDeliveryFailure(self::ADMIN_A));

        Hilos::$db->settings[ContactsSettingsCatalog::INTRO_LINE_KEY]->actions->updateValue('Recovered intro.');
        $repaidFrames = $this->flushAndDrainBrowserFrames();
        self::assertSame([[HilosPageConstants::HILOS_CONTACTS, self::ADMIN_A]], $resender->resent);
        self::assertCount(1, $repaidFrames);
        self::assertSame('Recovered intro.', $repaidFrames[0]->payload->data[AbstractHilosContactsPage::DATA_INTRO_LINE]);
        self::assertSame(
            $block->id,
            $repaidFrames[0]->payload->lists[HilosContactBlocksBrowserList::LIST][PagePayload::items][0][PagePayload::itemKey],
        );
        self::assertSame(
            $contact->id,
            $repaidFrames[0]->payload->lists[HilosAdminContactsBrowserList::LIST][PagePayload::items][0][PagePayload::itemKey],
        );

        Hilos::$sr->clearPageDeliveryFailure(self::ADMIN_A);
        $this->subscribeConnection(self::ADMIN_B);
        self::assertTrue(Hilos::$sr->markPageDeliveryFailure(self::ADMIN_A));
        $resender->resent = [];

        $this->browser->recordDatabaseBack();
        $recoveryFrames = $this->flushAndDrainBrowserFramesByTarget();
        self::assertSame([[HilosPageConstants::HILOS_CONTACTS, self::ADMIN_A]], $resender->resent);

        self::assertCount(1, $recoveryFrames[self::ADMIN_A]);
        self::assertSame('Recovered intro.', $recoveryFrames[self::ADMIN_A][0]->payload->data[AbstractHilosContactsPage::DATA_INTRO_LINE]);
        self::assertCount(1, $recoveryFrames[self::ADMIN_A][0]->payload->lists[HilosContactBlocksBrowserList::LIST][PagePayload::items]);
        self::assertCount(1, $recoveryFrames[self::ADMIN_A][0]->payload->lists[HilosAdminContactsBrowserList::LIST][PagePayload::items]);

        self::assertCount(1, $recoveryFrames[self::ADMIN_B]);
        self::assertSame([AbstractHilosContactsPage::DATA_INTRO_LINE => 'Recovered intro.'], $recoveryFrames[self::ADMIN_B][0]->payload->data);
        self::assertSame([], $recoveryFrames[self::ADMIN_B][0]->payload->lists);
    }

    private function switchAdminViewMode(bool $enabled): void
    {
        Hilos::$rt?->hilosAdminViewModeRuntime?->actions->set($enabled);
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            self::assertSame(SignalSource::RT, $signal->signalSource->getSource());
        }
    }

    /**
     * @param array<string, mixed> $slot Contact slot fields
     * @return array{0: mixed, 1: mixed, 2: mixed} Computed icon, href, and typeLabel tuple
     */
    private function computedFields(array $slot): array
    {
        return [
            $slot[HilosAdminContactsBrowserList::FIELD_ICON],
            $slot[HilosAdminContactsBrowserList::FIELD_HREF],
            $slot[HilosAdminContactsBrowserList::FIELD_TYPE_LABEL],
        ];
    }

    /**
     * Asserts that no nested field in a wire payload carries the viewer hidden mark.
     *
     * @param mixed $value Wire payload fragment
     */
    private function assertContainsNoHiddenValue(mixed $value): void
    {
        if (!is_array($value)) {
            return;
        }
        self::assertFalse(HiddenValue::isMark($value), 'Admin contacts wire payload must not hide non-personal fields.');
        foreach ($value as $nested) {
            $this->assertContainsNoHiddenValue($nested);
        }
    }

    /**
     * @param string $acceptKey Subscribing connection
     * @return SignalDTO Queued page_response signal
     */
    private function subscribeConnection(string $acceptKey): SignalDTO
    {
        Hilos::$sr->subscribeToPage(
            HilosPageConstants::HILOS_CONTACTS,
            new WebSocketPageSubscribeSignalDTO($acceptKey, HilosPageConstants::HILOS_CONTACTS),
        );

        $this->runPageSubscribe($acceptKey);
        $frame = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($frame);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frame->signalName->getName());
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $frame;
    }

    private function runPageSubscribe(string $acceptKey): void
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('admin-contacts-delivery-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));
        (new AdminContactsPageIntegrationPage($agent))->onSubscribe($acceptKey, new PageRouteParams([]));
    }

    private function createPageRouter(): PageSignalRouter
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('admin-contacts-router-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));
        $pageFactory = new HilosPageFactory($agent, AdminContactsPageIntegrationHilos::class);

        return new PageSignalRouter(
            $pageFactory,
            new ActionRouteConfig([]),
            new SignalRouteConfig([]),
        );
    }

    private function extractPageResponse(SignalDTO $signal): PageResponseSignalData
    {
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $signal->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertInstanceOf(PageResponseSignalData::class, $signal->data->data);

        return $signal->data->data;
    }

    /** @return list<PageResponseSignalData> Flushed browser page_response payloads, excluding DB sync frames */
    private function flushAndDrainBrowserFrames(): array
    {
        self::assertSame([], $this->browser->flushToSignalRouter());
        $responses = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalSource->getSource() === SignalSource::DB) {
                continue;
            }
            $responses[] = $this->extractPageResponse($signal);
        }

        return $responses;
    }

    /** @return array<string, list<PageResponseSignalData>> Flushed browser page_response payloads keyed by target accept key */
    private function flushAndDrainBrowserFramesByTarget(): array
    {
        self::assertSame([], $this->browser->flushToSignalRouter());
        $byTarget = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalSource->getSource() === SignalSource::DB) {
                continue;
            }
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            $byTarget[$signal->data->targetAcceptKey][] = $this->extractPageResponse($signal);
        }

        return $byTarget;
    }

    private static function createStubTables(): void
    {
        foreach (self::TABLES as $table) {
            self::runStub($table, down: false);
        }
    }

    private static function dropStubTables(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            self::runStub($table, down: true);
        }
    }

    private static function runStub(string $table, bool $down): void
    {
        // external-boundary: the up stub carries no suffix.
        $suffix = $down ? '_down' : '';
        $stub = dirname(__DIR__, 4) . "/backend/Database/Migration/Stub/create_{$table}{$suffix}.sql";
        Database::sqlRun((string) file_get_contents($stub));
    }
}

final class AdminContactsPageIntegrationPage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AdminContactsPageIntegrationAgent::AGENT_TYPE;
}

final class AdminContactsPageIntegrationAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'admin_contacts_page_integration_agent';

    public function onStop(): void
    {
    }
}

final class AdminContactsPageIntegrationSettingsCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> */
    public static function getCatalog(): array
    {
        return ContactsSettingsCatalog::getCatalog() + [
            'contacts_admin_test.unrelated_flag' => [
                SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_STRING,
                SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => '',
            ],
        ];
    }
}

abstract class AdminContactsPageIntegrationHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::SETTINGS, HilosFeature::CONTACTS];
    protected const string SETTINGS_CATALOG = AdminContactsPageIntegrationSettingsCatalog::class;

    public const array AGENTS = [
        AdminContactsPageIntegrationAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => AdminContactsPageIntegrationAgent::class],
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
        HilosPageConstants::HILOS_CONTACTS => AdminContactsPageIntegrationPage::class,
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

final class AdminContactsPageIntegrationDbContext extends HilosDbContext
{
}

final class AdminContactsPageIntegrationRtContext extends RtContext
{
    public function configure(): void
    {
    }
}

final class AdminContactsPageIntegrationRouter extends SignalRouter
{
    /** @return class-string<Hilos> */
    protected function hilosClass(): string
    {
        return Hilos::appClass();
    }
}

final class AdminContactsPageIntegrationBrowser extends BrowserContext
{
    /**
     * @param array<string, ?int> $identities Map of acceptKey to authenticated user id, or null for guests
     * @param list<int> $adminUserIds User ids recognized as administrators
     */
    public function __construct(
        private readonly array $identities,
        private readonly array $adminUserIds,
    ) {
        parent::__construct();
    }

    public function isAdmin(int $userId): bool
    {
        return in_array($userId, $this->adminUserIds, true);
    }

    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return ConnectionIdentity::resolved($this->identities[$acceptKey] ?? null);
    }
}

final class AdminContactsPageIntegrationChangeForwarder implements SourceChangeSubscriberInterface
{
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        Hilos::$browser?->record($change);
    }
}

final class AdminContactsPageIntegrationResender implements PageResender
{
    /** @var list<array{0: string, 1: string}> */
    public array $resent = [];

    /**
     * @param Closure(string): void $answer Callback answering the page whole
     */
    public function __construct(
        private readonly Closure $answer,
    ) {
    }

    public function resendPage(string $page, string $acceptKey, array $params, bool $reportRefusal = false): PageResendOutcome
    {
        $this->resent[] = [$page, $acceptKey];
        ($this->answer)($acceptKey);

        return PageResendOutcome::Answered;
    }

    public function refuseDeletedResource(string $page, string $acceptKey): PageResendOutcome
    {
        return PageResendOutcome::Unserved;
    }

    public function moveRenamedResource(string $page, string $acceptKey, array $targetParams): PageResendOutcome
    {
        return PageResendOutcome::Unserved;
    }
}
