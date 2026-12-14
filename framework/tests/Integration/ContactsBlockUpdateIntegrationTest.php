<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\ContactType;
use Hilos\Contacts\DTO\ContactsBlockUpdateSignalData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalNameInterface;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalTypeInterface;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\TruthSource\OwnershipDeclaration;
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
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockUpdateActionDTO;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Users\AccountStandingResolver;
use ReflectionProperty;

/**
 * Production `/hilos/contacts` page → worker → ContactsLibraryAgent → page handover for a block save,
 * including one real web receipt and raw SQL. Uses the commit-capable lifecycle: rollback-scoped
 * tests cannot release sync or prove commit.
 */
final class ContactsBlockUpdateIntegrationTest extends FrameworkIntegrationTestCase
{
    private const array TABLES = [
        'hilos_user',
        'hilos_user_merge',
        'hilos_account_deletion',
        EntitySetting::_table,
        EntityContactBlock::_table,
        EntityContact::_table,
    ];
    private const string ACCEPT = 'contacts-block-admin';
    private const string STORED_TITLE = 'General';
    private const string STORED_DESCRIPTION = 'Main desk';

    private ?HilosDbContext $previousDb = null;
    private ?RtContext $previousRt = null;
    private ?SignalRouter $previousRouter = null;
    private ?SettingsAccessor $previousSettings = null;
    private ?BrowserContext $previousBrowser = null;
    private string $previousApp = Hilos::class;
    /** @var array<string, mixed> Source bus restored after the isolated fixture */
    private array $previousBus = [];
    /** @var array<string, mixed> Account-standing memory of the previous context */
    private array $previousStanding = [];
    private ContactsLibraryAgent $owner;
    private ContactsBlockUpdateWorker $worker;
    private PageSignalRouter $gatekeeper;

    /** Builds table stubs, one library-owned block with a contact, then journal triggers. */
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
        foreach (['standings', 'lapsedUserIds', 'epoch'] as $property) {
            $this->previousStanding[$property] = new ReflectionProperty(AccountStandingResolver::class, $property)->getValue();
        }
        new ReflectionProperty(AccountStandingResolver::class, 'standings')->setValue(null, []);
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, ContactsBlockUpdateHilos::class);
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        Hilos::$rt = null;
        Hilos::$setting = null;
        foreach (array_reverse(self::TABLES) as $table) {
            $this->stub($table, true);
        }
        foreach (self::TABLES as $table) {
            $this->stub($table, false);
        }
        Database::sqlRun("INSERT INTO hilos_user (id, name, admin) VALUES (7, 'Admin', 1), (5, 'Visitor', 0)");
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
            file_get_contents(dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/create_hilos_change_log.sql'),
        ));
        Schema::reset();
        Schema::initialize();
        Hilos::$db = new ContactsBlockUpdateDbContext();
        Hilos::$db->configure();
        ContactsBlockUpdateHilos::initBrowser(new ContactsBlockUpdateBrowser(7, true, false));
        $this->owner = new ContactsLibraryAgent();
        OwnershipDeclaration::claimAll($this->owner);
        $this->worker = new ContactsBlockUpdateWorker($this->owner);
        $this->gatekeeper = ContactsBlockUpdateWorker::pageRouter(new ContactsBlockUpdateGatekeeperAgent());
        // Library create runs before the triggers so the unfiltered receipt read sees only the save.
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->owner->getId()),
            static function (): void {
                $blockId = (int) Hilos::$db->contactBlocks->actions->create(self::STORED_TITLE, self::STORED_DESCRIPTION)->id;
                Hilos::$db->contacts->actions->create($blockId, ContactType::EMAIL, 'support@example.com', 'Support');
            },
        );
        $this->drain();
        $this->installBlockJournalTriggers();
    }

    /** Releases storage, source interests and process-global fixture state. */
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
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($this->owner->getId()));
            foreach ($this->previousBus as $property => $value) {
                new ReflectionProperty(SourceChangeBus::class, $property)->setValue(null, $value);
            }
            foreach ($this->previousStanding as $property => $value) {
                new ReflectionProperty(AccountStandingResolver::class, $property)->setValue(null, $value);
            }
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
            Hilos::$db = $this->previousDb;
            Hilos::$rt = $this->previousRt;
            Hilos::$sr = $this->previousRouter;
            Hilos::$setting = $this->previousSettings;
            Hilos::$browser = $this->previousBrowser;
            parent::tearDown();
        }
    }

    public function testCommittedBlockUpdateKeepsPositionContactsWebReceiptOriginAndDeferredSuccess(): void
    {
        $before = $this->rows();
        $contacts = $this->contacts();
        $ask = $this->forward(self::replacement('  Support  ', '  Direct lines for the team.  '), 'req-1');
        self::assertSame($before, $this->rows());
        self::assertSame($contacts, $this->contacts());
        self::assertInstanceOf(ContactsBlockUpdateSignalData::class, $ask->data->data);
        self::assertSame(1, $ask->data->data->id);
        self::assertSame(self::STORED_TITLE, $ask->data->data->expectedTitle);
        self::assertSame(self::STORED_DESCRIPTION, $ask->data->data->expectedDescription);
        self::assertSame('  Support  ', $ask->data->data->title);
        self::assertSame('  Direct lines for the team.  ', $ask->data->data->description);
        self::assertSame('Contact block saved.', $ask->data->data->successMessage);
        self::assertSame('req-1', $ask->data->data->requestId);
        self::assertSame(HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE, $ask->data->data->action);
        $receiptId = $ask->data->receiptId;
        self::assertNotNull($receiptId);

        $this->worker->deliver($ask);
        $frames = $this->drain();
        $done = $this->doneFrame($frames);
        self::assertNull($done->data->data->error);
        self::assertSame($receiptId, $done->data->receiptId);
        self::assertSame([[
            'id' => '1',
            'title' => 'Support',
            'description' => 'Direct lines for the team.',
            'position' => '1',
        ]], $this->rows());
        self::assertSame($contacts, $this->contacts());

        $updated = array_values(array_filter(
            $frames,
            static fn (SignalDTO $frame): bool => $frame->data instanceof DbSyncUpdatedSignalData,
        ));
        self::assertCount(1, $updated);
        self::assertSame(HilosDbContext::contactBlocks, $updated[0]->data->collectionKey);
        self::assertSame('1', $updated[0]->data->idString);
        self::assertSame([
            'title' => 'Support',
            'description' => 'Direct lines for the team.',
        ], $updated[0]->data->row);
        self::assertSame([
            'title' => self::STORED_TITLE,
            'description' => self::STORED_DESCRIPTION,
        ], $updated[0]->data->previous);
        self::assertSame(self::ACCEPT, $updated[0]->data->origin);
        self::assertSame('req-1', $updated[0]->data->originRequestId);
        self::assertSame($receiptId, $updated[0]->data->receiptId);
        self::assertSame($this->owner->getId(), $updated[0]->data->writerAgentId);
        self::assertNull(ExecutionContext::currentAcceptKey());
        self::assertNull(ExecutionContext::currentRequestId());
        self::assertNull(JournalReceiptScope::currentId());
        self::assertFalse(Database::hasOpenTransactions());

        $this->worker->deliver($done);
        $ackFrames = $this->drain();
        $this->assertAck($ackFrames, true, 'req-1');
        self::assertSame('Contact block saved.', $ackFrames[0]->data->data->message);
        $this->assertWebReceipt($receiptId);
    }

    public function testClearingDescriptionKeepsPositionContactsAndWritesTheJournal(): void
    {
        $before = $this->rows();
        $contacts = $this->contacts();
        $ask = $this->forward(self::replacement(self::STORED_TITLE, null), 'req-clear');
        self::assertSame($before, $this->rows());
        $receiptId = $ask->data->receiptId;
        self::assertNotNull($receiptId);
        $this->worker->deliver($ask);
        $done = $this->doneFrame($this->drain());
        self::assertNull($done->data->data->error);
        $this->worker->deliver($done);
        $acks = $this->drain();
        $this->assertAck($acks, true, 'req-clear');
        self::assertSame('Contact block saved.', $acks[0]->data->data->message);
        $expected = $before;
        $expected[0]['description'] = null;
        self::assertSame($expected, $this->rows());
        self::assertSame($contacts, $this->contacts());
        $this->assertWebReceipt($receiptId);
    }

    public function testEmptyTitleRefusesWithoutChangingTheBlockContactsOrJournal(): void
    {
        $this->assertRefused(
            self::replacement('', self::STORED_DESCRIPTION),
            'Block title cannot be empty.',
        );
        $this->assertJournalUntouched();
    }

    public function testMissingBlockRefusesWithoutCreatingARow(): void
    {
        $before = $this->rows();
        $this->assertRefused(
            array_replace(self::replacement('Support', self::STORED_DESCRIPTION), [
                HilosContactsBlockUpdateActionDTO::id => 999999,
            ]),
            'The contact block no longer exists.',
        );
        self::assertSame($before, $this->rows());
        $this->assertJournalUntouched();
    }

    public function testTwoQueuedUpdatesWithTheSameSavedPairCannotOverwriteTheFirst(): void
    {
        $contacts = $this->contacts();
        $first = $this->forward(self::replacement('  Support  ', '  Direct lines for the team.  '), 'first');
        $second = $this->forward(self::replacement('Later title', 'Later line.'), 'second');
        $this->worker->deliver($first);
        $done = $this->doneFrame($this->drain());
        self::assertNull($done->data->data->error);
        $this->worker->deliver($done);
        $this->assertAck($this->drain(), true, 'first');
        $saved = $this->rows();
        self::assertSame('Support', $saved[0]['title']);
        self::assertSame('Direct lines for the team.', $saved[0]['description']);
        self::assertSame('1', $saved[0]['position']);
        $this->worker->deliver($second);
        $frames = $this->drain();
        self::assertCount(1, $frames);
        $done = $this->doneFrame($frames);
        self::assertSame(
            'The contact block changed elsewhere. Review the current values and save again.',
            $done->data->data->error,
        );
        $this->worker->deliver($done);
        $this->assertAck($this->drain(), false, 'second');
        self::assertSame($saved, $this->rows());
        self::assertSame($contacts, $this->contacts());
        $receiptId = $first->data->receiptId;
        self::assertNotNull($receiptId);
        $this->assertWebReceipt($receiptId);
    }

    public function testTitleMatchWithAStaleDescriptionIsStillAStalePair(): void
    {
        $contacts = $this->contacts();
        $first = $this->forward(self::replacement(self::STORED_TITLE, 'Evening desk.'), 'first');
        $second = $this->forward(self::replacement('Renamed', 'Another line.'), 'second');
        self::assertSame(self::STORED_TITLE, $second->data->data->expectedTitle);
        self::assertSame(self::STORED_DESCRIPTION, $second->data->data->expectedDescription);
        $this->worker->deliver($first);
        $done = $this->doneFrame($this->drain());
        self::assertNull($done->data->data->error);
        $this->worker->deliver($done);
        $this->assertAck($this->drain(), true, 'first');
        $saved = $this->rows();
        self::assertSame(self::STORED_TITLE, $saved[0]['title']);
        self::assertSame('Evening desk.', $saved[0]['description']);
        self::assertSame($saved[0]['title'], $second->data->data->expectedTitle);
        self::assertNotSame($saved[0]['description'], $second->data->data->expectedDescription);
        $this->worker->deliver($second);
        $frames = $this->drain();
        self::assertCount(1, $frames);
        $done = $this->doneFrame($frames);
        self::assertSame(
            'The contact block changed elsewhere. Review the current values and save again.',
            $done->data->data->error,
        );
        $this->worker->deliver($done);
        $this->assertAck($this->drain(), false, 'second');
        self::assertSame($saved, $this->rows());
        self::assertSame($contacts, $this->contacts());
        $receiptId = $first->data->receiptId;
        self::assertNotNull($receiptId);
        $this->assertWebReceipt($receiptId);
    }

    public function testViewerGuestAndNonAdminCannotForwardToContactsLibrary(): void
    {
        $before = $this->rows();
        $contacts = $this->contacts();
        $cases = [
            ['userId' => null, 'viewer' => true, 'errorCode' => 'view_mode'],
            ['userId' => 5, 'viewer' => true, 'errorCode' => 'view_mode'],
            ['userId' => null, 'viewer' => false, 'errorCode' => 'unauthorized'],
            ['userId' => 5, 'viewer' => false, 'errorCode' => 'forbidden'],
        ];

        foreach ($cases as $case) {
            ContactsBlockUpdateHilos::initBrowser(new ContactsBlockUpdateBrowser($case['userId'], false, $case['viewer']));
            $this->dispatch(self::replacement('Support', 'Direct lines for the team.'));
            $frames = $this->drain();
            $this->assertAck($frames, false, 'block-request');
            self::assertSame($case['errorCode'], $frames[0]->data->data->errorCode);
        }

        self::assertSame($before, $this->rows());
        self::assertSame($contacts, $this->contacts());
        $this->assertJournalUntouched();
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE, ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertArrayNotHasKey(HilosSignalConstants::CONTACTS_BLOCK_UPDATE, ContactsBlockUpdateHilos::getActionAgentRoutes());
    }

    /**
     * @return array{id: int, title: string, description: ?string, expectedTitle: string, expectedDescription: string}
     */
    private static function replacement(string $title, ?string $description): array
    {
        return [
            HilosContactsBlockUpdateActionDTO::id => 1,
            HilosContactsBlockUpdateActionDTO::title => $title,
            HilosContactsBlockUpdateActionDTO::description => $description,
            HilosContactsBlockUpdateActionDTO::expectedTitle => self::STORED_TITLE,
            HilosContactsBlockUpdateActionDTO::expectedDescription => self::STORED_DESCRIPTION,
        ];
    }

    /**
     * @param array<string, mixed> $payload Browser body the writer must refuse
     * @param string $reason Domain refusal sentence
     */
    private function assertRefused(array $payload, string $reason): void
    {
        $before = $this->rows();
        $contacts = $this->contacts();
        $ask = $this->forward($payload);
        self::assertSame($before, $this->rows());
        self::assertSame($contacts, $this->contacts());
        $this->worker->deliver($ask);
        $frames = $this->drain();
        self::assertCount(1, $frames, 'No source update on a domain refusal');
        $done = $this->doneFrame($frames);
        self::assertSame($reason, $done->data->data->error);
        self::assertNull($done->data->data->errorType);
        self::assertNull($done->data->data->errorDetail);
        $this->worker->deliver($done);
        $acks = $this->drain();
        $this->assertAck($acks, false, 'block-request');
        self::assertSame($reason, $acks[0]->data->data->reason);
        self::assertNull($acks[0]->data->data->errorType);
        self::assertNull($acks[0]->data->data->errorDetail);
        self::assertSame($before, $this->rows());
        self::assertSame($contacts, $this->contacts());
    }

    /**
     * @param array<string, mixed> $payload Browser body
     * @param ?string $requestId Correlation, or null for an untracked action
     */
    private function dispatch(array $payload, ?string $requestId = 'block-request'): void
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: HilosAgentType::HILOS_INDEX),
            fn () => $this->gatekeeper->dispatchAction(
                new WebSocketActionSignalDTO(
                    self::ACCEPT,
                    HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE,
                    $payload,
                    $requestId,
                ),
                'websocket',
            ),
        );
    }

    /**
     * @param array<string, mixed> $payload Browser body
     * @param string $requestId Original correlation
     * @return SignalDTO Single internal ask; no early browser ack
     */
    private function forward(array $payload, string $requestId = 'block-request'): SignalDTO
    {
        $this->dispatch($payload, $requestId);
        $frames = $this->drain();
        self::assertCount(1, $frames, 'No success before the writer runs');
        self::assertSame(HilosSignalConstants::CONTACTS_BLOCK_UPDATE, $frames[0]->signalName->getName());
        $frame = SignalDTO::fromArray($frames[0]->toArray());
        $destinations = Hilos::$sr->getDestinations($frame);
        self::assertCount(1, $destinations);
        self::assertInstanceOf(AgentDestination::class, $destinations[0]);
        self::assertSame(HilosAgentType::HILOS_CONTACTS_LIBRARY, $destinations[0]->agentType);
        self::assertNull($destinations[0]->agentIndex);

        return $frame;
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
     * @param bool $success Expected result
     * @param string $requestId Original correlation
     */
    private function assertAck(array $frames, bool $success, string $requestId): void
    {
        self::assertCount(1, $frames);
        self::assertSame($success ? SignalConstants::ACTION_SUCCESS : SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
        self::assertSame($requestId, $frames[0]->data->data->requestId);
        self::assertSame(HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE, $frames[0]->data->data->action);
    }

    /** The add-block receipt read: one web receipt and its journal rows, with no extra filter. */
    private function assertWebReceipt(int $receiptId): void
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $receipts = Database::sql(
            "SELECT actor_user_id, channel, action, open_handovers FROM {$database}.hilos_change_log_receipt",
        )->rows();
        self::assertSame([[
            'actor_user_id' => '7',
            'channel' => 'web',
            'action' => HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE,
            'open_handovers' => '0',
        ]], $receipts);
        $entries = Database::sql("SELECT receipt_id FROM {$database}.hilos_change_log")->rows();
        self::assertSame([['receipt_id' => (string) $receiptId]], $entries);
    }

    /** Same receipt and journal reads, expecting the refused save to have left both empty. */
    private function assertJournalUntouched(): void
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        self::assertSame(
            [],
            Database::sql(
                "SELECT actor_user_id, channel, action, open_handovers FROM {$database}.hilos_change_log_receipt",
            )->rows(),
        );
        self::assertSame([], Database::sql("SELECT receipt_id FROM {$database}.hilos_change_log")->rows());
    }

    /** @return list<array<string, ?string>> Independently read committed contact block rows */
    private function rows(): array
    {
        return Database::sql('SELECT id, title, description, position FROM hilos_contact_block ORDER BY id')->rows();
    }

    /** @return list<array<string, ?string>> Independently read committed contacts */
    private function contacts(): array
    {
        return Database::sql(
            'SELECT id, block_id, type, label, value, position, visible FROM hilos_contact ORDER BY id',
        )->rows();
    }

    /** @return list<SignalDTO> Business sync and replies, excluding the receipt's own bookkeeping sync */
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

    /** Installs journal triggers for the contact block after the fixture rows exist. */
    private function installBlockJournalTriggers(): void
    {
        $schema = LiveSchemaReader::read(0)[EntityContactBlock::_table];
        foreach (JournalTriggerRenderer::render(
            $schema,
            JournalColumnPolicy::forTable(EntityContactBlock::class, $schema, PiiRegistry::collect()),
            JournalTriggerColumnTypes::read(0),
            1,
        ) as $trigger) {
            Database::sqlRun($trigger->sql(ChangeLogDatabase::configuredName()));
        }
    }

    /**
     * @param string $table Existing stub table
     * @param bool $down Whether to drop it
     */
    private function stub(string $table, bool $down): void
    {
        $name = 'create_' . $table;
        if ($down) {
            $name .= '_down';
        }
        Database::sqlRun(file_get_contents(dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/' . $name . '.sql'));
    }

    /** Drops only the isolated fixture's journal tables, after its source table and triggers. */
    private function dropJournalTables(): void
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        foreach (array_reverse(FrameworkSchemaCatalog::CHANGE_LOG_TABLES) as $table) {
            Database::sqlRun("DROP TABLE IF EXISTS {$database}.`{$table}`");
        }
    }
}

final class ContactsBlockUpdateSettingsCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> */
    public static function getCatalog(): array
    {
        return ContactsSettingsCatalog::getCatalog();
    }
}

/** Real production declarations for the Contacts admin page and library writer. */
abstract class ContactsBlockUpdateHilos extends Hilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [AgentRegistryKey::WORKER => ContactsLibraryAgent::class],
        HilosAgentType::HILOS_INDEX => [AgentRegistryKey::WORKER => ContactsBlockUpdateGatekeeperAgent::class],
    ];
    public const array PAGES = [ContactsBlockUpdatePage::PAGE => ContactsBlockUpdatePage::class];
    protected const array FEATURES = [HilosFeature::SETTINGS, HilosFeature::CONTACTS, HilosFeature::CHANGE_LOG];
    protected const string SETTINGS_CATALOG = ContactsBlockUpdateSettingsCatalog::class;
}

final class ContactsBlockUpdateDbContext extends HilosDbContext
{
}

/** No project forwarding implementation; the production base owns the action and DONE. */
final class ContactsBlockUpdatePage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ContactsBlockUpdateGatekeeperAgent extends AbstractAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_INDEX;

    /** No background fixture work. */
    public function onStop(): void
    {
    }
}

final class ContactsBlockUpdateBrowser extends IdentityTestBrowser
{
    public function __construct(
        ?int $userId,
        bool $admin,
        private readonly bool $viewer,
    ) {
        parent::__construct($userId, $admin);
    }

    public function isAdminViewModeViewer(PageAccessLevel $level, string $acceptKey): bool
    {
        return $this->viewer;
    }
}

/** Runs the production worker dispatch, hydration, origin scope and receipt join in this process. */
final class ContactsBlockUpdateWorker extends WorkerManager
{
    /** @param ContactsLibraryAgent $owner Real contacts library writer */
    public function __construct(ContactsLibraryAgent $owner)
    {
        parent::__construct(1);
        $this->agentManager->addAgent($owner->getId(), $owner);
    }

    /** @param SignalDTO $frame Serialized ask or page-owned answer */
    public function deliver(SignalDTO $frame): void
    {
        $agentId = $frame->signalName->getName() === HilosSignalConstants::CONTACTS_BLOCK_UPDATE
            ? HilosAgentType::HILOS_CONTACTS_LIBRARY
            : HilosAgentType::HILOS_INDEX;
        $dispatch = Closure::bind(static function (self $worker, string $agentId, SignalDTO $frame): void {
            $worker->handleAgentMessage(new DaemonAgentMessageDTO($agentId, $frame));
        }, null, WorkerManager::class);
        ExecutionContext::run(new ExecutionFrame(agentId: $agentId), fn () => $dispatch($this, $agentId, $frame));
    }

    /**
     * @param AgentInterface $agent Page-serving agent
     * @return PageSignalRouter Normal topology-driven gatekeeper
     */
    public static function pageRouter(AgentInterface $agent): PageSignalRouter
    {
        return new PageSignalRouter(
            new HilosPageFactory($agent, ContactsBlockUpdateHilos::class),
            new ActionRouteConfig(ContactsBlockUpdateHilos::getPageActionRoutes()),
            new SignalRouteConfig(ContactsBlockUpdateHilos::getPageSignalRoutes()),
        );
    }

    /** @return SignalRouter Fixture router with production signal declarations */
    protected function createSignalRouter(): SignalRouter
    {
        return new ContactsBlockUpdateRouter();
    }

    /** @return AgentManager Registry of the page's serving agent */
    protected function createAgentManager(): AgentManager
    {
        $manager = new ContactsBlockUpdateAgentManager();
        $agent = new ContactsBlockUpdateGatekeeperAgent();
        $manager->addAgent($agent->getId(), $agent);

        return $manager;
    }

    /**
     * @param AgentInterface $agent Page-serving agent
     * @return PageSignalRouter Normal fixture page router
     */
    protected function createPageSignalRouter(AgentInterface $agent): PageSignalRouter
    {
        return self::pageRouter($agent);
    }
}

final class ContactsBlockUpdateAgentManager extends AgentManager
{
    /**
     * @param string $agentType Requested fixture type
     * @param ?string $agentIndex Unused singleton index
     * @return AgentInterface Real contacts owner
     */
    protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
    {
        return new ContactsLibraryAgent();
    }
}

final class ContactsBlockUpdateRouter extends SignalRouter
{
    /** @return class-string<Hilos> Isolated production declarations */
    protected function hilosClass(): string
    {
        return ContactsBlockUpdateHilos::class;
    }
}
