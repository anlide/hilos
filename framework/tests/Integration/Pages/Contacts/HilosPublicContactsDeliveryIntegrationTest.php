<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration\Pages\Contacts;

use Closure;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\ContactType;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageResendOutcome;
use Hilos\Core\Page\PageResender;
use Hilos\Core\Page\PageRouteParams;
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
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\Library\SettingsLibraryAgentDaemon;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Hilos;
use Hilos\Pages\Contacts\AbstractHilosPublicContactsPage;
use Hilos\Pages\Contacts\HilosPublicContactsBrowserList;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Integration\FrameworkIntegrationTestCase;
use ReflectionProperty;

/**
 * Integration tests for live WebSocket delivery of the public `/contacts` page.
 *
 * Uses the ordinary real-commit lifecycle outside an always-rollback scope because
 * committed writes drive SourceChangeBus fan-out and BrowserContext delivery.
 */
final class HilosPublicContactsDeliveryIntegrationTest extends FrameworkIntegrationTestCase
{
    private const string OWNER_AGENT_ID = 'public-contacts-delivery-owner';
    private const string GUEST_A = 'guest-contacts-a';
    private const string GUEST_B = 'guest-contacts-b';
    private const string UNRELATED_SETTING_KEY = 'contacts_test.unrelated_flag';

    private ?DbContext $previousDb = null;
    private ?SettingsAccessor $previousSetting = null;
    private ?SignalRouter $previousRouter = null;
    private ?BrowserContext $previousBrowser = null;
    /** @var class-string<Hilos> */
    private string $previousAppClass = Hilos::class;
    /** @var array<string, mixed> */
    private array $previousBus = [];
    /** @var array<string, mixed> */
    private array $previousInterests = [];
    private int $ownerToken;
    private BrowserContext $browser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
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

        self::dropStubTables();
        self::createStubTables();
        Schema::reset();
        Schema::initialize();

        TruthSourceRegistry::register(HilosDbContext::contactBlocks, TruthSourceKeys::all(), self::OWNER_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::contacts, TruthSourceKeys::all(), self::OWNER_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::settings, TruthSourceKeys::all(), self::OWNER_AGENT_ID);
        $this->ownerToken = ExecutionContext::push(new ExecutionFrame(agentId: self::OWNER_AGENT_ID));

        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, PublicContactsDeliveryTestHilos::class);
        Hilos::$sr = new PublicContactsDeliveryTestRouter();
        Hilos::$db = new PublicContactsDeliveryTestDbContext();
        Hilos::$db->configure();
        Hilos::$setting = new SettingsAccessor(PublicContactsDeliverySettingsCatalog::class);
        $this->browser = new PublicContactsDeliveryTestBrowser();
        PublicContactsDeliveryTestHilos::initBrowser($this->browser);

        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        SourceChangeBus::subscribe(new PublicContactsDeliveryChangeForwarder());

        foreach ([HilosDbContext::contactBlocks, HilosDbContext::contacts, HilosDbContext::settings] as $key) {
            SourceInterestRegistry::register(SourceChange::KIND_DB, $key, SourceConsumer::page(HilosPageConstants::HILOS_PUBLIC_CONTACTS));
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
            ExecutionContext::pop($this->ownerToken);
            foreach ($this->previousBus as $property => $value) {
                new ReflectionProperty(SourceChangeBus::class, $property)->setValue(null, $value);
            }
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
    }

    public function testGuestSubscriptionOnEmptyAndPopulatedDatabaseFiltersHiddenContactsAndEmptyBlocks(): void
    {
        $emptySignal = $this->subscribeGuest(self::GUEST_A);
        $emptyResponse = $this->extractPageResponse($emptySignal);
        self::assertSame(HilosPageConstants::HILOS_PUBLIC_CONTACTS, $emptyResponse->pageKey);
        self::assertSame([AbstractHilosPublicContactsPage::DATA_INTRO_LINE => ''], $emptyResponse->payload->data);
        self::assertSame([HilosPublicContactsBrowserList::LIST => []], $emptyResponse->payload->lists);

        WireContract::read('page/hilos_public_contacts.json')->prove([
            'guest-empty' => static function (WireContractCase $case) use ($emptySignal): void {
                $case->assertSent(WireContractServer::frame($emptySignal));
            },
            'guest-populated' => function (WireContractCase $case): void {
                $general = Hilos::$db->contactBlocks->actions->create('General', 'Direct lines for the team.');
                $project = Hilos::$db->contactBlocks->actions->create('Project', null);
                $emptyBlock = Hilos::$db->contactBlocks->actions->create('Empty block', 'Still carries a description.');
                $hiddenOnlyBlock = Hilos::$db->contactBlocks->actions->create('Hidden only', 'Only hidden contacts.');

                Hilos::$db->contacts->actions->create($general->id, ContactType::EMAIL, 'support@example.com', 'Support', visible: true);
                Hilos::$db->contacts->actions->create($project->id, ContactType::GITHUB, 'hilos-dev/hilos', null, visible: true);
                Hilos::$db->contacts->actions->create($general->id, ContactType::PHONE, '+1 555 123 4567', 'Hidden phone', visible: false);
                Hilos::$db->contacts->actions->create(
                    $hiddenOnlyBlock->id,
                    ContactType::WEBSITE,
                    'https://example.com',
                    'Hidden site',
                    visible: false,
                );
                Hilos::$db->settings->actions->add(
                    ContactsSettingsCatalog::INTRO_LINE_KEY,
                    'Questions or ideas — reach out directly.',
                    Hilos::$setting->catalog(),
                );
                self::assertGreaterThan(0, $emptyBlock->id);

                $this->flushAndDrainBrowserFrames();
                $populatedSignal = $this->subscribeGuest(self::GUEST_B);
                $case->assertSent(WireContractServer::frame($populatedSignal));
            },
        ]);

        // Verify computed icon and href for all six closed ContactType values.
        $allTypesBlock = Hilos::$db->contactBlocks->actions->create('All types', 'Six built-in channels.');
        $phone = Hilos::$db->contacts->actions->create($allTypesBlock->id, ContactType::PHONE, '+1 (555) 123-4567', 'Desk');
        $site = Hilos::$db->contacts->actions->create($allTypesBlock->id, ContactType::WEBSITE, 'https://example.com/docs');
        $telegram = Hilos::$db->contacts->actions->create($allTypesBlock->id, ContactType::TELEGRAM, '@hilos_team', 'Channel');
        $linkedin = Hilos::$db->contacts->actions->create($allTypesBlock->id, ContactType::LINKEDIN, 'in/hilos-author');
        $this->flushAndDrainBrowserFrames();

        $allResponse = $this->extractPageResponse($this->subscribeGuest('guest-all-types'));
        $itemsByKey = array_column(
            $allResponse->payload->lists[HilosPublicContactsBrowserList::LIST][PagePayload::items],
            PagePayload::slots,
            PagePayload::itemKey,
        );
        self::assertSame('bi-telephone', $itemsByKey[$phone->id][HilosDbContext::contacts][HilosPublicContactsBrowserList::FIELD_ICON]);
        self::assertSame('tel:+15551234567', $itemsByKey[$phone->id][HilosDbContext::contacts][HilosPublicContactsBrowserList::FIELD_HREF]);
        self::assertSame('bi-globe', $itemsByKey[$site->id][HilosDbContext::contacts][HilosPublicContactsBrowserList::FIELD_ICON]);
        self::assertSame('https://example.com/docs', $itemsByKey[$site->id][HilosDbContext::contacts][HilosPublicContactsBrowserList::FIELD_HREF]);
        self::assertSame('bi-telegram', $itemsByKey[$telegram->id][HilosDbContext::contacts][HilosPublicContactsBrowserList::FIELD_ICON]);
        self::assertSame('https://t.me/hilos_team', $itemsByKey[$telegram->id][HilosDbContext::contacts][HilosPublicContactsBrowserList::FIELD_HREF]);
        self::assertSame('bi-linkedin', $itemsByKey[$linkedin->id][HilosDbContext::contacts][HilosPublicContactsBrowserList::FIELD_ICON]);
        self::assertSame(
            'https://www.linkedin.com/in/hilos-author',
            $itemsByKey[$linkedin->id][HilosDbContext::contacts][HilosPublicContactsBrowserList::FIELD_HREF],
        );
    }

    public function testLiveContactMutationsDeliverDeltasAndFilterHiddenRows(): void
    {
        $blockA = Hilos::$db->contactBlocks->actions->create('Block A', 'First block');
        $blockB = Hilos::$db->contactBlocks->actions->create('Block B', 'Second block');
        $this->flushAndDrainBrowserFrames();

        $this->subscribeGuest(self::GUEST_A);

        // Creating a hidden contact sends no guest frame.
        $hidden = Hilos::$db->contacts->actions->create($blockA->id, ContactType::EMAIL, 'hidden@example.com', 'Hidden', visible: false);
        self::assertSame([], $this->flushAndDrainBrowserFrames());

        // Creating a visible contact delivers an item with computed icon/href and joined block.
        $shown = Hilos::$db->contacts->actions->create($blockA->id, ContactType::EMAIL, 'hello@example.com', 'Hello', visible: true);
        $createdFrames = $this->flushAndDrainBrowserFrames();
        self::assertCount(1, $createdFrames);
        $createdList = $createdFrames[0]->payload->lists[HilosPublicContactsBrowserList::LIST];
        self::assertCount(1, $createdList[PagePayload::items]);
        self::assertSame($shown->id, $createdList[PagePayload::items][0][PagePayload::itemKey]);
        self::assertSame('bi-envelope', $createdList[PagePayload::items][0][PagePayload::slots][HilosDbContext::contacts]['icon']);
        self::assertSame('mailto:hello@example.com', $createdList[PagePayload::items][0][PagePayload::slots][HilosDbContext::contacts]['href']);
        self::assertSame('Block A', $createdList[PagePayload::items][0][PagePayload::slots][HilosDbContext::contactBlocks]['title']);
        self::assertArrayNotHasKey(PagePayload::deleted, $createdList);

        // Updating a hidden contact sends no guest frame.
        $hidden->actions->update($blockA->id, ContactType::GITHUB, 'octocat', 'Still hidden');
        self::assertSame([], $this->flushAndDrainBrowserFrames());

        // Moving and re-typing a visible contact recomputes icon, href, and joined block.
        $shown->actions->update($blockB->id, ContactType::TELEGRAM, '@hilos_support', null);
        $updatedFrames = $this->flushAndDrainBrowserFrames();
        self::assertCount(1, $updatedFrames);
        $updatedItem = $updatedFrames[0]->payload->lists[HilosPublicContactsBrowserList::LIST][PagePayload::items][0];
        self::assertSame($shown->id, $updatedItem[PagePayload::itemKey]);
        self::assertSame($blockB->id, $updatedItem[PagePayload::slots][HilosDbContext::contacts]['blockId']);
        self::assertNull($updatedItem[PagePayload::slots][HilosDbContext::contacts]['label']);
        self::assertSame('bi-telegram', $updatedItem[PagePayload::slots][HilosDbContext::contacts]['icon']);
        self::assertSame('https://t.me/hilos_support', $updatedItem[PagePayload::slots][HilosDbContext::contacts]['href']);
        self::assertSame('Block B', $updatedItem[PagePayload::slots][HilosDbContext::contactBlocks]['title']);

        // Hiding a visible contact sends deleted.
        $shown->actions->setVisible(false);
        $hideFrames = $this->flushAndDrainBrowserFrames();
        self::assertCount(1, $hideFrames);
        self::assertSame(
            [PagePayload::deleted => [$shown->id]],
            $hideFrames[0]->payload->lists[HilosPublicContactsBrowserList::LIST],
        );

        // Showing a hidden contact sends the item back.
        $hidden->actions->setVisible(true);
        $showFrames = $this->flushAndDrainBrowserFrames();
        self::assertCount(1, $showFrames);
        $shownItem = $showFrames[0]->payload->lists[HilosPublicContactsBrowserList::LIST][PagePayload::items][0];
        self::assertSame($hidden->id, $shownItem[PagePayload::itemKey]);
        self::assertSame('bi-github', $shownItem[PagePayload::slots][HilosDbContext::contacts]['icon']);
        self::assertSame('https://github.com/octocat', $shownItem[PagePayload::slots][HilosDbContext::contacts]['href']);

        // Deleting a hidden contact sends no guest frame.
        $shown->actions->delete();
        self::assertSame([], $this->flushAndDrainBrowserFrames());

        // Deleting the last visible contact of a block sends deleted.
        $hiddenId = $hidden->id;
        $hidden->actions->delete();
        $deleteFrames = $this->flushAndDrainBrowserFrames();
        self::assertCount(1, $deleteFrames);
        self::assertSame(
            [PagePayload::deleted => [$hiddenId]],
            $deleteFrames[0]->payload->lists[HilosPublicContactsBrowserList::LIST],
        );
    }

    public function testContactBlockUpdatesRebuildVisibleContactsViaAnchorFieldJoinAndSkipEmptyOrHiddenBlocks(): void
    {
        $mixedBlock = Hilos::$db->contactBlocks->actions->create('Support', 'Initial line', 1);
        $emptyBlock = Hilos::$db->contactBlocks->actions->create('Unused', 'No contacts', 2);
        $hiddenOnlyBlock = Hilos::$db->contactBlocks->actions->create('Private', 'Hidden contacts only', 3);

        $visibleA = Hilos::$db->contacts->actions->create($mixedBlock->id, ContactType::EMAIL, 'a@example.com', 'Primary', visible: true);
        $visibleB = Hilos::$db->contacts->actions->create($mixedBlock->id, ContactType::GITHUB, 'hilos/repo', 'Repo', visible: true);
        Hilos::$db->contacts->actions->create($mixedBlock->id, ContactType::PHONE, '+1 555 000 1111', 'Private', visible: false);
        Hilos::$db->contacts->actions->create($hiddenOnlyBlock->id, ContactType::EMAIL, 'secret@example.com', 'Secret', visible: false);
        $this->flushAndDrainBrowserFrames();

        $this->subscribeGuest(self::GUEST_A);

        // Creating a new empty block sends nothing.
        Hilos::$db->contactBlocks->actions->create('Brand new empty', 'No contacts yet');
        self::assertSame([], $this->flushAndDrainBrowserFrames());

        // Editing an empty block or a hidden-only block sends nothing.
        $emptyBlock->actions->update('Unused renamed', 'Still empty');
        $emptyBlock->actions->setPosition(5);
        $hiddenOnlyBlock->actions->update('Private renamed', 'Still hidden');
        $hiddenOnlyBlock->actions->setPosition(6);
        self::assertSame([], $this->flushAndDrainBrowserFrames());

        // Editing title and description of a block rebuilds only its visible contacts via anchorFieldJoin.
        $mixedBlock->actions->update('Team support', 'Updated description');
        $editFrames = $this->flushAndDrainBrowserFrames();
        self::assertCount(1, $editFrames);
        $itemsByKey = array_column(
            $editFrames[0]->payload->lists[HilosPublicContactsBrowserList::LIST][PagePayload::items],
            PagePayload::slots,
            PagePayload::itemKey,
        );
        self::assertSame([$visibleA->id, $visibleB->id], array_keys($itemsByKey));
        foreach ($itemsByKey as $slots) {
            self::assertSame('Team support', $slots[HilosDbContext::contactBlocks]['title']);
            self::assertSame('Updated description', $slots[HilosDbContext::contactBlocks]['description']);
        }

        // Changing block position also triggers anchorFieldJoin rebuild on its visible contacts.
        $mixedBlock->actions->setPosition(4);
        $posFrames = $this->flushAndDrainBrowserFrames();
        self::assertCount(1, $posFrames);
        $posItemsByKey = array_column(
            $posFrames[0]->payload->lists[HilosPublicContactsBrowserList::LIST][PagePayload::items],
            PagePayload::slots,
            PagePayload::itemKey,
        );
        self::assertSame([$visibleA->id, $visibleB->id], array_keys($posItemsByKey));
        foreach ($posItemsByKey as $slots) {
            self::assertSame(4, $slots[HilosDbContext::contactBlocks]['position']);
        }

        // Deleting the block deletes only its visible contacts from the guest list.
        $visibleIds = [$visibleA->id, $visibleB->id];
        $mixedBlock->actions->delete();
        $deleteFrames = $this->flushAndDrainBrowserFrames();
        self::assertCount(1, $deleteFrames);
        $deleted = $deleteFrames[0]->payload->lists[HilosPublicContactsBrowserList::LIST][PagePayload::deleted];
        sort($deleted);
        self::assertSame($visibleIds, $deleted);
        self::assertArrayNotHasKey(PagePayload::items, $deleteFrames[0]->payload->lists[HilosPublicContactsBrowserList::LIST]);
    }

    public function testIntroLineSettingChangesSendPageDataOnlyWithoutResettingList(): void
    {
        $block = Hilos::$db->contactBlocks->actions->create('General');
        Hilos::$db->contacts->actions->create($block->id, ContactType::EMAIL, 'team@example.com', 'Team', visible: true);
        $this->flushAndDrainBrowserFrames();

        $this->subscribeGuest(self::GUEST_A);

        // Creating contacts.intro_line delivers only data.introLine without touching lists.
        Hilos::$db->settings->actions->add(
            ContactsSettingsCatalog::INTRO_LINE_KEY,
            'Reach us anytime.',
            Hilos::$setting->catalog(),
        );
        $addFrames = $this->flushAndDrainBrowserFrames();
        self::assertCount(1, $addFrames);
        self::assertSame(HilosPageConstants::HILOS_PUBLIC_CONTACTS, $addFrames[0]->pageKey);
        self::assertSame([AbstractHilosPublicContactsPage::DATA_INTRO_LINE => 'Reach us anytime.'], $addFrames[0]->payload->data);
        self::assertSame([], $addFrames[0]->payload->lists);

        // Updating contacts.intro_line delivers only data.introLine.
        Hilos::$db->settings[ContactsSettingsCatalog::INTRO_LINE_KEY]->actions->updateValue('Updated intro.');
        $updateFrames = $this->flushAndDrainBrowserFrames();
        self::assertCount(1, $updateFrames);
        self::assertSame([AbstractHilosPublicContactsPage::DATA_INTRO_LINE => 'Updated intro.'], $updateFrames[0]->payload->data);
        self::assertSame([], $updateFrames[0]->payload->lists);

        // Clearing contacts.intro_line to empty string still delivers data.introLine = ''.
        Hilos::$db->settings[ContactsSettingsCatalog::INTRO_LINE_KEY]->actions->updateValue('');
        $clearFrames = $this->flushAndDrainBrowserFrames();
        self::assertCount(1, $clearFrames);
        self::assertSame([AbstractHilosPublicContactsPage::DATA_INTRO_LINE => ''], $clearFrames[0]->payload->data);
        self::assertSame([], $clearFrames[0]->payload->lists);

        // Creating an unrelated setting sends no frame to public contacts.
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
        $contact = Hilos::$db->contacts->actions->create($block->id, ContactType::EMAIL, 'help@example.com', 'Help', visible: true);
        Hilos::$db->settings->actions->add(
            ContactsSettingsCatalog::INTRO_LINE_KEY,
            'Initial intro.',
            Hilos::$setting->catalog(),
        );
        $this->flushAndDrainBrowserFrames();

        $resender = new PublicContactsDeliveryTestResender(function (string $acceptKey): void {
            $this->runPageSubscribe($acceptKey);
        });
        $this->browser->bindPageResender($resender);

        // Subscribe guest A, then mark it as owing a whole page.
        $this->subscribeGuest(self::GUEST_A);
        self::assertTrue(Hilos::$sr->markPageDeliveryFailure(self::GUEST_A));

        // Changing contacts.intro_line triggers resendPageWhole once and sends no duplicate partial data frame.
        Hilos::$db->settings[ContactsSettingsCatalog::INTRO_LINE_KEY]->actions->updateValue('Recovered intro.');
        $repaidFrames = $this->flushAndDrainBrowserFrames();
        self::assertSame([[HilosPageConstants::HILOS_PUBLIC_CONTACTS, self::GUEST_A]], $resender->resent);
        self::assertCount(1, $repaidFrames);
        self::assertSame([AbstractHilosPublicContactsPage::DATA_INTRO_LINE => 'Recovered intro.'], $repaidFrames[0]->payload->data);
        $repaidItems = $repaidFrames[0]->payload->lists[HilosPublicContactsBrowserList::LIST][PagePayload::items];
        self::assertCount(1, $repaidItems);
        self::assertSame($contact->id, $repaidItems[0][PagePayload::itemKey]);

        // Clear debt after the simulated answer left the worker, then test database recovery with one owed and one live guest.
        Hilos::$sr->clearPageDeliveryFailure(self::GUEST_A);
        $this->subscribeGuest(self::GUEST_B);
        self::assertTrue(Hilos::$sr->markPageDeliveryFailure(self::GUEST_A));
        $resender->resent = [];

        $this->browser->recordDatabaseBack();
        $recoveryFrames = $this->flushAndDrainBrowserFramesByTarget();
        self::assertSame([[HilosPageConstants::HILOS_PUBLIC_CONTACTS, self::GUEST_A]], $resender->resent);

        // Owed guest A receives one whole resend (data + list) and no second partial introLine frame.
        self::assertCount(1, $recoveryFrames[self::GUEST_A]);
        self::assertSame(
            [AbstractHilosPublicContactsPage::DATA_INTRO_LINE => 'Recovered intro.'],
            $recoveryFrames[self::GUEST_A][0]->payload->data,
        );
        self::assertCount(1, $recoveryFrames[self::GUEST_A][0]->payload->lists[HilosPublicContactsBrowserList::LIST][PagePayload::items]);

        // Live guest B receives the refreshed data.introLine without resetting its list.
        self::assertCount(1, $recoveryFrames[self::GUEST_B]);
        self::assertSame(
            [AbstractHilosPublicContactsPage::DATA_INTRO_LINE => 'Recovered intro.'],
            $recoveryFrames[self::GUEST_B][0]->payload->data,
        );
        self::assertSame([], $recoveryFrames[self::GUEST_B][0]->payload->lists);
    }

    /**
     * Subscribes a guest connection in the router mirror and runs the real page subscribe answer.
     *
     * @param string $acceptKey Subscribing guest connection
     * @return SignalDTO Queued page_response signal
     */
    private function subscribeGuest(string $acceptKey): SignalDTO
    {
        Hilos::$sr->subscribeToPage(
            HilosPageConstants::HILOS_PUBLIC_CONTACTS,
            new WebSocketPageSubscribeSignalDTO($acceptKey, HilosPageConstants::HILOS_PUBLIC_CONTACTS),
        );

        $this->runPageSubscribe($acceptKey);
        $frame = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($frame);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frame->signalName->getName());
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $frame;
    }

    /**
     * Runs the real page onSubscribe() so it queues its page_response frame in the router.
     *
     * @param string $acceptKey Subscribing guest connection
     */
    private function runPageSubscribe(string $acceptKey): void
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('public-contacts-delivery-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));
        (new PublicContactsDeliveryTestPage($agent))->onSubscribe($acceptKey, new PageRouteParams([]));
    }

    /** @return PageResponseSignalData Unwrapped page response from a queued signal */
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
        self::runStub(EntitySetting::_table, down: false);
        self::runStub(EntityContactBlock::_table, down: false);
        self::runStub(EntityContact::_table, down: false);
    }

    private static function dropStubTables(): void
    {
        self::runStub(EntityContact::_table, down: true);
        self::runStub(EntityContactBlock::_table, down: true);
        self::runStub(EntitySetting::_table, down: true);
    }

    private static function runStub(string $table, bool $down): void
    {
        // external-boundary: the up stub carries no suffix.
        $suffix = $down ? '_down' : '';
        $stub = dirname(__DIR__, 4) . "/backend/Database/Migration/Stub/create_{$table}{$suffix}.sql";
        Database::sqlRun((string) file_get_contents($stub));
    }
}

final class PublicContactsDeliveryTestPage extends AbstractHilosPublicContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = PublicContactsDeliveryTestAgent::AGENT_TYPE;
}

final class PublicContactsDeliveryTestAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'public_contacts_delivery_agent';

    public function onStop(): void
    {
    }
}

final class PublicContactsDeliverySettingsCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> */
    public static function getCatalog(): array
    {
        return ContactsSettingsCatalog::getCatalog() + [
            'contacts_test.unrelated_flag' => [
                SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_STRING,
                SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => '',
            ],
        ];
    }
}

abstract class PublicContactsDeliveryTestHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::SETTINGS, HilosFeature::CONTACTS];
    protected const string SETTINGS_CATALOG = PublicContactsDeliverySettingsCatalog::class;

    public const array AGENTS = [
        PublicContactsDeliveryTestAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => PublicContactsDeliveryTestAgent::class],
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
        HilosPageConstants::HILOS_PUBLIC_CONTACTS => PublicContactsDeliveryTestPage::class,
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

final class PublicContactsDeliveryTestDbContext extends HilosDbContext
{
}

final class PublicContactsDeliveryTestRouter extends SignalRouter
{
    /** @return class-string<Hilos> */
    protected function hilosClass(): string
    {
        return Hilos::appClass();
    }
}

final class PublicContactsDeliveryTestBrowser extends BrowserContext
{
}

final class PublicContactsDeliveryChangeForwarder implements SourceChangeSubscriberInterface
{
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        Hilos::$browser?->record($change);
    }
}

final class PublicContactsDeliveryTestResender implements PageResender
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
