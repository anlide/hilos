<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\ContactType;
use Hilos\Contacts\DTO\ContactsContactUpdateSignalData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalNameInterface;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalTypeInterface;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\ChangeLog\JournalTriggerColumnTypes;
use Hilos\Database\ChangeLog\JournalTriggerRenderer;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Entity\Item\Contact as EntityContact;
use Hilos\Database\Entity\Item\ContactBlock as EntityContactBlock;
use Hilos\Database\Entity\Item\Setting as EntitySetting;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\Schema\JournalColumnPolicy;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\Library\SettingsLibraryAgentDaemon;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;
use Hilos\Pages\Contacts\AbstractHilosPublicContactsPage;
use Hilos\Pages\Contacts\HilosAdminContactsBrowserList;
use Hilos\Pages\Contacts\HilosContactBlocksBrowserList;
use Hilos\Pages\Contacts\HilosPublicContactsBrowserList;
use Hilos\Runtime\State\Item\AdminViewModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AccountStandingResolver;
use ReflectionProperty;
use RuntimeException;

/**
 * Production page → worker → ContactsLibraryAgent → page handover for `hilos_contacts_contact_update`.
 *
 * Uses the commit-capable lifecycle outside an always-rollback scope because committed writes
 * drive Change Log triggers, DbSyncUpdatedSignalData, and live `/hilos/contacts` and `/contacts`
 * browser fan-out.
 */
final class ContactsContactUpdateIntegrationTest extends FrameworkIntegrationTestCase
{
    private const array TABLES = [
        'hilos_user',
        'hilos_user_merge',
        'hilos_account_deletion',
        EntitySetting::_table,
        EntityContactBlock::_table,
        EntityContact::_table,
    ];
    private const string ADMIN_ACCEPT = 'contact-update-admin';
    private const string GUEST_ACCEPT = 'contact-update-guest';
    private const string RT_OWNER_AGENT_ID = 'contact-update-rt-owner';

    private ?HilosDbContext $previousDb = null;
    private ?RtContext $previousRt = null;
    private ?SignalRouter $previousRouter = null;
    private ?SettingsAccessor $previousSettings = null;
    private ?BrowserContext $previousBrowser = null;
    /** @var class-string<Hilos> */
    private string $previousApp = Hilos::class;
    /** @var array<string, mixed> */
    private array $previousBus = [];
    /** @var array<string, mixed> */
    private array $previousInterests = [];
    /** @var array<string, mixed> */
    private array $previousStanding = [];
    private ContactsLibraryAgent $owner;
    private ContactsContactUpdateWorker $worker;
    private PageSignalRouter $gatekeeper;
    private ContactsContactUpdateBrowser $browser;
    private int $blockId;
    private int $targetBlockId;
    private int $emptyBlockId;
    private int $contactId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousApp = Hilos::appClass();
        $this->previousDb = Hilos::$db;
        $this->previousRt = Hilos::$rt;
        $this->previousRouter = Hilos::$sr;
        $this->previousSettings = Hilos::$setting;
        $this->previousBrowser = Hilos::$browser;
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
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, ContactsContactUpdateHilos::class);

        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        SourceChangeBus::subscribe(new ContactsContactUpdateChangeForwarder());

        foreach (array_reverse(self::TABLES) as $table) {
            $this->stub($table, true);
        }
        foreach (self::TABLES as $table) {
            $this->stub($table, false);
        }
        Database::sqlRun("INSERT INTO hilos_user (id, name, admin) VALUES (7, 'Admin', 1)");

        $primary = Database::getConnectionConfig(0);
        Database::configure(
            1,
            $primary->host,
            $primary->user,
            $primary->password,
            ChangeLogDatabase::configuredName(),
            $primary->port,
            $primary->charset,
        );
        $this->dropJournalTables();
        Database::sqlRun(str_replace(
            JournalTriggerRenderer::DATABASE_TOKEN,
            ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName()),
            (string)file_get_contents(dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/create_hilos_change_log.sql'),
        ));

        Schema::reset();
        Schema::initialize();
        Hilos::$db = new ContactsContactUpdateDbContext();
        Hilos::$db->configure();
        Hilos::$rt = new ContactsContactUpdateRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        Hilos::$setting = new SettingsAccessor(ContactsContactUpdateSettingsCatalog::class);

        RtTruthSourceRegistry::register(AdminViewModeRuntime::RT_ITEM, TruthSourceKeys::all(), self::RT_OWNER_AGENT_ID);
        $this->browser = new ContactsContactUpdateBrowser(
            identities: [
                self::ADMIN_ACCEPT => 7,
                self::GUEST_ACCEPT => null,
            ],
            adminUserIds: [7],
        );
        ContactsContactUpdateHilos::initBrowser($this->browser);

        $this->owner = new ContactsLibraryAgent();
        OwnershipDeclaration::claimAll($this->owner);
        $this->worker = new ContactsContactUpdateWorker($this->owner);
        $this->gatekeeper = ContactsContactUpdateWorker::pageRouter(new ContactsContactUpdateGatekeeperAgent());
        $this->switchAdminViewMode(false);

        foreach ([HilosPageConstants::HILOS_CONTACTS, HilosPageConstants::HILOS_PUBLIC_CONTACTS] as $page) {
            foreach ([HilosDbContext::contactBlocks, HilosDbContext::contacts, HilosDbContext::settings] as $key) {
                SourceInterestRegistry::register(SourceChange::KIND_DB, $key, SourceConsumer::page($page));
                SourceInterestRegistry::markReady(SourceChange::KIND_DB, $key);
            }
        }

        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->owner->getId()),
            function (): void {
                $this->blockId = (int)Hilos::$db->contactBlocks->actions->create('General')->id;
                $this->targetBlockId = (int)Hilos::$db->contactBlocks->actions->create('Help desk')->id;
                $this->emptyBlockId = (int)Hilos::$db->contactBlocks->actions->create('Archive')->id;
                $contact = Hilos::$db->contacts->actions->create($this->blockId, ContactType::EMAIL, 'support@example.com', 'Support');
                $contact->actions->setPosition(4);
                $this->contactId = (int)$contact->id;
                Hilos::$db->contacts->actions->create($this->targetBlockId, ContactType::EMAIL, 'team@example.com', null);
                $hidden = Hilos::$db->contacts->actions->create(
                    $this->targetBlockId,
                    ContactType::EMAIL,
                    'private@example.com',
                    null,
                    visible: false,
                );
                $hidden->actions->setPosition(5);
            },
        );
        $this->browser->flushToSignalRouter();
        $this->drain();

        $schema = LiveSchemaReader::read(0)[EntityContact::_table];
        foreach (JournalTriggerRenderer::render(
            $schema,
            JournalColumnPolicy::forTable(EntityContact::class, $schema, PiiRegistry::collect()),
            JournalTriggerColumnTypes::read(0),
            1,
        ) as $trigger) {
            Database::sqlRun($trigger->sql(ChangeLogDatabase::configuredName()));
        }
    }

    protected function tearDown(): void
    {
        try {
            Database::handlerEnd();
            Database::setJournalReceiptId(null);
            foreach (array_reverse(self::TABLES) as $table) {
                $this->stub($table, true);
            }
            $this->dropJournalTables();
        } finally {
            TruthSourceRegistry::unregisterAgent($this->owner->getId());
            RtTruthSourceRegistry::unregisterAgent(self::RT_OWNER_AGENT_ID);
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($this->owner->getId()));
            foreach ($this->previousBus as $property => $value) {
                new ReflectionProperty(SourceChangeBus::class, $property)->setValue(null, $value);
            }
            foreach ($this->previousInterests as $property => $value) {
                new ReflectionProperty(SourceInterestRegistry::class, $property)->setValue(null, $value);
            }
            foreach ($this->previousStanding as $property => $value) {
                new ReflectionProperty(AccountStandingResolver::class, $property)->setValue(null, $value);
            }
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
            Hilos::$db = $this->previousDb;
            Hilos::$rt = $this->previousRt;
            Hilos::$sr = $this->previousRouter;
            Hilos::$setting = $this->previousSettings;
            $this->previousApp::initBrowser($this->previousBrowser);
            if ($this->previousBrowser === null) {
                Hilos::resetBrowser();
            }
            parent::tearDown();
        }
    }

    public function testReplacingAndClearingTheLabelPreservesContactIdentityOrderAndVisibility(): void
    {
        $before = $this->rows();
        $this->submit($this->payload(['label' => '  Help desk  ']), 'replace-label');
        $before[0]['label'] = 'Help desk';
        self::assertSame($before, $this->rows());

        $this->submit($this->payload(['label' => null, 'expectedLabel' => 'Help desk']), 'clear-label');
        $before[0]['label'] = null;
        self::assertSame($before, $this->rows());

        $this->submit($this->payload(['label' => 'Support', 'expectedLabel' => null]), 'add-label');
        $before[0]['label'] = 'Support';
        self::assertSame($before, $this->rows());
        self::assertCount(3, $this->journalEntries());
    }

    public function testMoveAppendsAfterTheTargetContactsAndReachesBothLivePages(): void
    {
        $this->subscribePage(HilosPageConstants::HILOS_CONTACTS, self::ADMIN_ACCEPT);
        $this->subscribePage(HilosPageConstants::HILOS_PUBLIC_CONTACTS, self::GUEST_ACCEPT);

        $before = $this->rows();
        $body = $this->payload(['blockId' => $this->targetBlockId]);
        $ask = $this->forward($body, 'move-contact');
        self::assertSame($before, $this->rows());
        self::assertSame([], $this->journalEntries());
        self::assertInstanceOf(ContactsContactUpdateSignalData::class, $ask->data->data);
        self::assertSame($body + [
            'replySignal' => HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            'acceptKey' => self::ADMIN_ACCEPT,
            'requestId' => 'move-contact',
            'action' => HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE,
            'successMessage' => 'Contact saved.',
        ], $ask->data->data->toArray());

        $this->worker->deliver($ask);
        $frames = $this->drain();
        $done = $this->doneFrame($frames);
        self::assertNull($done->data->data->error);
        $updates = array_values(array_filter(
            $frames,
            static fn (SignalDTO $frame): bool => $frame->data instanceof DbSyncUpdatedSignalData,
        ));
        self::assertCount(1, $updates);
        $delta = $updates[0]->data;
        self::assertSame(HilosDbContext::contacts, $delta->collectionKey);
        self::assertSame((string)$this->contactId, $delta->idString);
        self::assertSame([EntityContact::block_id => $this->targetBlockId, EntityContact::position => 6], $delta->row);
        self::assertSame([EntityContact::block_id => $this->blockId, EntityContact::position => 4], $delta->previous);
        self::assertSame(self::ADMIN_ACCEPT, $delta->origin);
        self::assertSame('move-contact', $delta->originRequestId);
        self::assertSame($this->owner->getId(), $delta->writerAgentId);
        $before[0]['block_id'] = (string)$this->targetBlockId;
        $before[0]['position'] = '6';
        self::assertSame($before, $this->rows());

        $this->worker->deliver($done);
        $this->assertAck($this->drain(), true, 'move-contact');
        self::assertSame([], $this->browser->flushToSignalRouter());

        $byTarget = [];
        foreach ($this->drain() as $frame) {
            self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frame->signalName->getName());
            self::assertInstanceOf(WebSocketSignalData::class, $frame->data);
            self::assertInstanceOf(PageResponseSignalData::class, $frame->data->data);
            $byTarget[$frame->data->targetAcceptKey][] = $frame->data->data;
        }
        foreach ([
            self::ADMIN_ACCEPT => [HilosPageConstants::HILOS_CONTACTS, HilosAdminContactsBrowserList::LIST],
            self::GUEST_ACCEPT => [HilosPageConstants::HILOS_PUBLIC_CONTACTS, HilosPublicContactsBrowserList::LIST],
        ] as $acceptKey => [$page, $list]) {
            self::assertCount(1, $byTarget[$acceptKey]);
            $pageResponse = $byTarget[$acceptKey][0];
            self::assertSame($page, $pageResponse->pageKey);
            $items = $pageResponse->payload->lists[$list][PagePayload::items];
            self::assertCount(1, $items);
            $slots = $items[0][PagePayload::slots];
            $contact = $slots[HilosDbContext::contacts];
            self::assertSame($this->contactId, $contact['id']);
            self::assertSame($this->targetBlockId, $contact['blockId']);
            self::assertSame(6, $contact['position']);
            self::assertSame('support@example.com', $contact['value']);
            if ($acceptKey === self::GUEST_ACCEPT) {
                self::assertSame($this->targetBlockId, $slots[HilosDbContext::contactBlocks]['id']);
            }
        }
        self::assertCount(2, $byTarget);
    }

    public function testSwitchingTypeValidatesTheNewValueAndLabelBeforeWriting(): void
    {
        $before = $this->rows();
        $this->assertRefused(
            $this->forward($this->payload(['type' => ContactType::PHONE->value])),
            'Enter a valid phone number with 8 to 15 digits.',
        );
        $phone = '+1 555 123 4567';
        $this->assertRefused(
            $this->forward($this->payload(['type' => ContactType::PHONE->value, 'value' => $phone, 'label' => "Day\nNight"])),
            'Contact label must be a single line without control characters.',
        );
        self::assertSame($before, $this->rows());
        self::assertSame([], $this->journalEntries());

        $this->submit($this->payload(['type' => ContactType::PHONE->value, 'value' => '  ' . $phone . '  ']), 'switch-type');
        $before[0]['type'] = ContactType::PHONE->value;
        $before[0]['value'] = $phone;
        self::assertSame($before, $this->rows());
        self::assertCount(1, $this->journalEntries());
    }

    public function testSecondSaveFromTheSameSnapshotCannotOverwriteOrMoveTheContact(): void
    {
        $first = $this->forward($this->payload(['label' => 'First edit']), 'first-save');
        $second = $this->forward($this->payload(['blockId' => $this->targetBlockId, 'label' => 'Later edit']), 'stale-move');
        $this->worker->deliver($first);
        $done = $this->doneFrame($this->drain());
        self::assertNull($done->data->data->error);
        $this->worker->deliver($done);
        $this->assertAck($this->drain(), true, 'first-save');
        $saved = $this->rows();
        self::assertSame('First edit', $saved[0]['label']);
        self::assertSame((string)$this->blockId, $saved[0]['block_id']);

        $this->assertRefused($second, 'The contact changed elsewhere. Review the current values and save again.');
        self::assertSame($saved, $this->rows());
        self::assertCount(1, $this->journalEntries());
    }

    public function testDeletedTargetBlockAndDeletedContactAreRefused(): void
    {
        $move = $this->forward($this->payload(['blockId' => $this->emptyBlockId]), 'move-to-deleted');
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->owner->getId()),
            fn () => Hilos::$db->contactBlocks[$this->emptyBlockId]->actions->delete(),
        );
        $this->drain();
        $this->assertRefused($move, 'Contact block does not exist.');

        $edit = $this->forward($this->payload(['label' => 'New label']), 'edit-deleted');
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->owner->getId()),
            fn () => Hilos::$db->contacts[$this->contactId]->actions->delete(),
        );
        $this->drain();
        $this->assertRefused($edit, 'This contact no longer exists.');
    }

    public function testCommittedWriteCarriesTheWebReceiptAndCorrelation(): void
    {
        $ask = $this->forward($this->payload(['value' => 'help@example.com']), 'update-receipt');
        $receiptId = $ask->data->receiptId;
        self::assertNotNull($receiptId);
        $this->worker->deliver($ask);
        $frames = $this->drain();
        self::assertCount(2, $frames);
        self::assertInstanceOf(DbSyncUpdatedSignalData::class, $frames[0]->data);
        self::assertSame($receiptId, $frames[0]->data->receiptId);
        $done = $this->doneFrame($frames);
        self::assertSame($receiptId, $done->data->receiptId);
        self::assertSame('update-receipt', $done->data->data->requestId);
        self::assertNull($done->data->data->error);
        self::assertNull(ExecutionContext::currentAcceptKey());
        self::assertNull(ExecutionContext::currentRequestId());
        self::assertNull(JournalReceiptScope::currentId());
        self::assertFalse(Database::hasOpenTransactions());

        $this->worker->deliver($done);
        $acks = $this->drain();
        $this->assertAck($acks, true, 'update-receipt');
        self::assertSame('Contact saved.', $acks[0]->data->data->message);
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        self::assertSame([[
            'actor_user_id' => '7',
            'channel' => 'web',
            'action' => HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE,
            'open_handovers' => '0',
        ]], Database::sql(
            "SELECT actor_user_id, channel, action, open_handovers FROM {$database}.hilos_change_log_receipt WHERE id = ?",
            [$receiptId],
        )->rows());
        self::assertSame([['receipt_id' => (string)$receiptId]], $this->journalEntries());
    }

    public function testFailedAnswerDeliveryDoesNotRetryTheCommittedWrite(): void
    {
        $before = $this->rows();
        $ask = $this->forward($this->payload(['label' => 'Saved once']));
        $router = Hilos::$sr;
        self::assertInstanceOf(ContactsContactUpdateRouter::class, $router);
        $router->rejectAnswer = true;
        try {
            $this->worker->deliver($ask);
            self::fail('Transport failure must leave the write handler.');
        } catch (RuntimeException $failure) {
            self::assertSame('Answer transport failed', $failure->getMessage());
        }
        self::assertSame(1, $router->answerAttempts);
        $before[0]['label'] = 'Saved once';
        self::assertSame($before, $this->rows());
        $frames = $this->drain();
        self::assertCount(1, $frames);
        self::assertInstanceOf(DbSyncUpdatedSignalData::class, $frames[0]->data);
        self::assertSame([['receipt_id' => (string)$ask->data->receiptId]], $this->journalEntries());
    }

    public function testWriterFailureReturnsDiagnosticsToTheConfirmedAdmin(): void
    {
        $before = $this->rows();
        $ask = $this->forward($this->payload(['label' => 'New label']));
        TruthSourceRegistry::unregisterAgent($this->owner->getId());

        $this->worker->deliver($ask);
        $frames = $this->drain();
        self::assertCount(1, $frames);
        $done = $this->doneFrame($frames);
        self::assertSame(SignalConstants::ACTION_FAILED_REASON, $done->data->data->error);
        self::assertNotNull($done->data->data->errorType);
        self::assertNotNull($done->data->data->errorDetail);
        $this->worker->deliver($done);
        $acks = $this->drain();
        $this->assertAck($acks, false, $ask->data->data->requestId);
        self::assertSame($done->data->data->errorType, $acks[0]->data->data->errorType);
        self::assertSame($done->data->data->errorDetail, $acks[0]->data->data->errorDetail);
        self::assertSame($before, $this->rows());
        self::assertSame([], $this->journalEntries());
    }

    /**
     * @param array<string, int|string|null> $overrides Fields changed by the case
     * @return array<string, int|string|null> Browser edit against the original fixture contact
     */
    private function payload(array $overrides): array
    {
        return array_replace([
            'id' => $this->contactId,
            'blockId' => $this->blockId,
            'type' => ContactType::EMAIL->value,
            'value' => 'support@example.com',
            'label' => 'Support',
            'expectedBlockId' => $this->blockId,
            'expectedType' => ContactType::EMAIL->value,
            'expectedValue' => 'support@example.com',
            'expectedLabel' => 'Support',
        ], $overrides);
    }

    private function assertRefused(SignalDTO $ask, string $reason): void
    {
        $before = $this->rows();
        $entries = $this->journalEntries();
        $this->worker->deliver($ask);
        $frames = $this->drain();
        self::assertCount(1, $frames, 'Only the owner answer is queued on a domain refusal');
        $done = $this->doneFrame($frames);
        self::assertSame($reason, $done->data->data->error);
        self::assertNull($done->data->data->errorType);
        self::assertNull($done->data->data->errorDetail);
        $this->worker->deliver($done);
        $acks = $this->drain();
        $this->assertAck($acks, false, $ask->data->data->requestId);
        self::assertSame($reason, $acks[0]->data->data->reason);
        self::assertNull($acks[0]->data->data->errorType);
        self::assertNull($acks[0]->data->data->errorDetail);
        self::assertSame($before, $this->rows());
        self::assertSame($entries, $this->journalEntries());
    }

    /** @return list<array{receipt_id: string}> Journal rows written since fixture setup */
    private function journalEntries(): array
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());

        return Database::sql("SELECT receipt_id FROM {$database}.hilos_change_log ORDER BY id")->rows();
    }

    private function switchAdminViewMode(bool $enabled): void
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: self::RT_OWNER_AGENT_ID),
            static fn () => Hilos::$rt?->hilosAdminViewModeRuntime?->actions->set($enabled),
        );
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            self::assertSame(SignalSource::RT, $signal->signalSource->getSource());
        }
    }

    private function subscribePage(string $pageKey, string $acceptKey): void
    {
        Hilos::$sr->subscribeToPage($pageKey, new WebSocketPageSubscribeSignalDTO($acceptKey, $pageKey));
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('contact-update-sub-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));
        $page = $pageKey === HilosPageConstants::HILOS_CONTACTS
            ? new ContactsContactUpdateAdminPage($agent)
            : new ContactsContactUpdatePublicPage($agent);
        $page->onSubscribe($acceptKey, new PageRouteParams([]));
        $frame = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($frame);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frame->signalName->getName());
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /**
     * @param array<string, mixed> $payload Browser body
     * @param string $requestId Original correlation
     * @return SignalDTO Single internal ask; no early browser ack
     */
    private function forward(array $payload, string $requestId = 'req-update'): SignalDTO
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: HilosAgentType::HILOS_INDEX),
            fn () => $this->gatekeeper->dispatchAction(
                new WebSocketActionSignalDTO(self::ADMIN_ACCEPT, HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE, $payload, $requestId),
                SignalSource::WEBSOCKET,
            ),
        );
        $frames = $this->drain();
        self::assertCount(1, $frames, 'No success before the contacts library runs');
        self::assertSame(HilosSignalConstants::CONTACTS_CONTACT_UPDATE, $frames[0]->signalName->getName());
        $frame = SignalDTO::fromArray($frames[0]->toArray());
        $destinations = Hilos::$sr->getDestinations($frame);
        self::assertCount(1, $destinations);
        self::assertInstanceOf(AgentDestination::class, $destinations[0]);
        self::assertSame(HilosAgentType::HILOS_CONTACTS_LIBRARY, $destinations[0]->agentType);
        self::assertNull($destinations[0]->agentIndex);

        return $frame;
    }

    /**
     * @param array<string, mixed> $payload Valid browser body
     * @param string $requestId Original correlation
     */
    private function submit(array $payload, string $requestId): void
    {
        $this->worker->deliver($this->forward($payload, $requestId));
        $done = $this->doneFrame($this->drain());
        self::assertNull($done->data->data->error);
        $this->worker->deliver($done);
        $this->assertAck($this->drain(), true, $requestId);
    }

    /**
     * @param list<SignalDTO> $frames Writer output
     * @return SignalDTO Page-owned answer after all sync announcements
     */
    private function doneFrame(array $frames): SignalDTO
    {
        $answers = array_values(array_filter(
            $frames,
            static fn (SignalDTO $frame): bool => $frame->signalName->getName() === HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
        ));
        self::assertCount(1, $answers);
        self::assertSame($answers[0], $frames[array_key_last($frames)]);
        self::assertInstanceOf(AgentSignalData::class, $answers[0]->data);
        self::assertInstanceOf(HandoverAnswerSignalData::class, $answers[0]->data->data);
        foreach ($frames as $frame) {
            self::assertNotSame(SignalConstants::ACTION_SUCCESS, $frame->signalName->getName());
        }

        return SignalDTO::fromArray($answers[0]->toArray());
    }

    /**
     * @param list<SignalDTO> $frames Gatekeeper output
     * @param bool $success Expected outcome
     * @param string $requestId Original correlation
     */
    private function assertAck(array $frames, bool $success, string $requestId): void
    {
        self::assertCount(1, $frames);
        self::assertSame($success ? SignalConstants::ACTION_SUCCESS : SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
        self::assertSame($requestId, $frames[0]->data->data->requestId);
        self::assertSame(HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE, $frames[0]->data->data->action);
    }

    /** @return list<array<string, ?string>> Committed contact rows */
    private function rows(): array
    {
        return Database::sql('SELECT id, block_id, type, label, value, position, visible FROM hilos_contact ORDER BY id')->rows();
    }

    /** @return list<SignalDTO> Business sync and replies, excluding receipt bookkeeping sync */
    private function drain(): array
    {
        $frames = [];
        while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($frame->data instanceof DbSyncSignalDataInterface && $frame->data->collectionKey === HilosDbContext::changeLogReceipts) {
                continue;
            }
            $frames[] = $frame;
        }

        return $frames;
    }

    private function stub(string $table, bool $down): void
    {
        $name = 'create_' . $table;
        if ($down) {
            $name .= '_down';
        }
        Database::sqlRun((string)file_get_contents(dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/' . $name . '.sql'));
    }

    private function dropJournalTables(): void
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        foreach (array_reverse(FrameworkSchemaCatalog::CHANGE_LOG_TABLES) as $table) {
            Database::sqlRun("DROP TABLE IF EXISTS {$database}.`{$table}`");
        }
    }
}

final class ContactsContactUpdateSettingsCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> */
    public static function getCatalog(): array
    {
        return ContactsSettingsCatalog::getCatalog();
    }
}

abstract class ContactsContactUpdateHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::SETTINGS, HilosFeature::CONTACTS, HilosFeature::CHANGE_LOG];
    protected const string SETTINGS_CATALOG = ContactsContactUpdateSettingsCatalog::class;

    public const array AGENTS = [
        HilosAgentType::HILOS_INDEX => [AgentRegistryKey::WORKER => ContactsContactUpdateGatekeeperAgent::class],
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
        HilosPageConstants::HILOS_CONTACTS => ContactsContactUpdateAdminPage::class,
        HilosPageConstants::HILOS_PUBLIC_CONTACTS => ContactsContactUpdatePublicPage::class,
    ];

    public const array BROWSER_LISTS = [
        HilosContactBlocksBrowserList::LIST => HilosContactBlocksBrowserList::class,
        HilosAdminContactsBrowserList::LIST => HilosAdminContactsBrowserList::class,
        HilosPublicContactsBrowserList::LIST => HilosPublicContactsBrowserList::class,
    ];

    public const array PAGE_LISTS = [
        HilosPageConstants::HILOS_CONTACTS => [
            HilosContactBlocksBrowserList::LIST => HilosContactBlocksBrowserList::BINDING,
            HilosAdminContactsBrowserList::LIST => HilosAdminContactsBrowserList::BINDING,
        ],
        HilosPageConstants::HILOS_PUBLIC_CONTACTS => [
            HilosPublicContactsBrowserList::LIST => HilosPublicContactsBrowserList::BINDING,
        ],
    ];
}

final class ContactsContactUpdateDbContext extends HilosDbContext
{
}

final class ContactsContactUpdateRtContext extends RtContext
{
    public function configure(): void
    {
    }
}

final class ContactsContactUpdateAdminPage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ContactsContactUpdatePublicPage extends AbstractHilosPublicContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ContactsContactUpdateGatekeeperAgent extends AbstractAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_INDEX;

    public function onStop(): void
    {
    }
}

final class ContactsContactUpdateBrowser extends BrowserContext
{
    /**
     * @param array<string, ?int> $identities Map of acceptKey to authenticated user id, or null for guests
     * @param list<int> $adminUserIds User ids recognized as administrators
     */
    public function __construct(
        private readonly array $identities,
        public array $adminUserIds,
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

final class ContactsContactUpdateChangeForwarder implements SourceChangeSubscriberInterface
{
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        Hilos::$browser?->record($change);
    }
}

final class ContactsContactUpdateWorker extends WorkerManager
{
    public function __construct(ContactsLibraryAgent $owner)
    {
        parent::__construct(1);
        $this->agentManager->addAgent($owner->getId(), $owner);
    }

    public function deliver(SignalDTO $frame): void
    {
        $agentId = $frame->signalName->getName() === HilosSignalConstants::CONTACTS_CONTACT_UPDATE
            ? HilosAgentType::HILOS_CONTACTS_LIBRARY
            : HilosAgentType::HILOS_INDEX;
        $dispatch = Closure::bind(static function (self $worker, string $agentId, SignalDTO $frame): void {
            $worker->handleAgentMessage(new DaemonAgentMessageDTO($agentId, $frame));
        }, null, WorkerManager::class);
        ExecutionContext::run(new ExecutionFrame(agentId: $agentId), fn () => $dispatch($this, $agentId, $frame));
    }

    public static function pageRouter(AgentInterface $agent): PageSignalRouter
    {
        return new PageSignalRouter(
            new HilosPageFactory($agent, ContactsContactUpdateHilos::class),
            new ActionRouteConfig(ContactsContactUpdateHilos::getPageActionRoutes()),
            new SignalRouteConfig(ContactsContactUpdateHilos::getPageSignalRoutes()),
        );
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new ContactsContactUpdateRouter();
    }

    protected function createAgentManager(): AgentManager
    {
        $manager = new ContactsContactUpdateAgentManager();
        $agent = new ContactsContactUpdateGatekeeperAgent();
        $manager->addAgent($agent->getId(), $agent);

        return $manager;
    }

    protected function createPageSignalRouter(AgentInterface $agent): PageSignalRouter
    {
        return self::pageRouter($agent);
    }
}

final class ContactsContactUpdateAgentManager extends AgentManager
{
    protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
    {
        return new ContactsLibraryAgent();
    }
}

final class ContactsContactUpdateRouter extends SignalRouter
{
    public bool $rejectAnswer = false;
    public int $answerAttempts = 0;

    /**
     * @param SignalSourceInterface $signalSource Original source
     * @param SignalTypeInterface $signalType Original type
     * @param SignalNameInterface $signalName Original name
     * @param SignalDataInterface $signalData Original payload
     */
    public function queueSignal(
        SignalSourceInterface $signalSource,
        SignalTypeInterface $signalType,
        SignalNameInterface $signalName,
        SignalDataInterface $signalData,
    ): void {
        if ($this->rejectAnswer && $signalName->getName() === HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE) {
            $this->answerAttempts++;
            throw new RuntimeException('Answer transport failed');
        }
        parent::queueSignal($signalSource, $signalType, $signalName, $signalData);
    }

    protected function hilosClass(): string
    {
        return ContactsContactUpdateHilos::class;
    }
}
