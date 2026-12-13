<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration\Pages\Contacts;

use Closure;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\ContactType;
use Hilos\Contacts\DTO\ContactsBlockDeleteSignalData;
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
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalReceiptData;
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
use Hilos\Runtime\State\Item\AdminViewModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Tests\Integration\FrameworkIntegrationTestCase;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AccountStandingResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;

/**
 * Production `/hilos/contacts` page → worker → ContactsLibraryAgent → page, including one real web receipt,
 * journal entries for both tables, DB sync deletions, and independent SQL verification.
 * Uses the commit-capable lifecycle: rollback-scoped tests cannot release sync or prove commit.
 */
final class ContactsBlockDeleteIntegrationTest extends FrameworkIntegrationTestCase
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
    private const string RT_OWNER_ID = 'contacts-block-delete-rt-owner';

    private ?HilosDbContext $previousDb = null;
    private ?RtContext $previousRt = null;
    private ?SignalRouter $previousRouter = null;
    private ?SettingsAccessor $previousSettings = null;
    private ?BrowserContext $previousBrowser = null;
    /** @var class-string<Hilos> */
    private string $previousApp = Hilos::class;
    /** @var array<string, mixed> Source bus restored after the isolated fixture */
    private array $previousBus = [];
    /** @var array<string, mixed> Account-standing memory of the previous context */
    private array $previousStanding = [];
    private ContactsLibraryAgent $owner;
    private ContactsBlockDeleteWorker $worker;
    private PageSignalRouter $gatekeeper;

    /** Builds only existing table stubs and real journal triggers for contact blocks and contacts. */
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
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, ContactsBlockDeleteHilos::class);
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());

        foreach (array_reverse(self::TABLES) as $table) {
            $this->stub($table, true);
        }
        foreach (self::TABLES as $table) {
            $this->stub($table, false);
        }
        Database::sqlRun("INSERT INTO hilos_user (id, name, admin) VALUES (7, 'Admin', 1), (5, 'Visitor', 0)");
        Database::sqlRun(
            'INSERT INTO hilos_contact_block (id, title, description, position) VALUES '
            . "(1, 'General', 'Main desk', 1), "
            . "(2, 'Project', NULL, 2), "
            . "(3, 'Empty block', 'No contacts yet.', 3)",
        );
        Database::sqlRun(
            'INSERT INTO hilos_contact (id, block_id, type, label, value, position, visible) VALUES '
            . "(1, 1, 'email', 'Support', 'support@example.com', 1, 1), "
            . "(2, 1, 'phone', 'Private line', '+1 555 123 4567', 2, 0), "
            . "(3, 2, 'github', NULL, 'hilos-dev/hilos', 1, 1)",
        );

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
            (string) file_get_contents(dirname(__DIR__, 4) . '/backend/Database/Migration/Stub/create_hilos_change_log.sql'),
        ));
        Schema::reset();
        Schema::initialize();

        Hilos::$db = new ContactsBlockDeleteDbContext();
        Hilos::$db->configure();
        Hilos::$rt = new ContactsBlockDeleteRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        Hilos::$setting = new SettingsAccessor(ContactsBlockDeleteSettingsCatalog::class);
        RtTruthSourceRegistry::register(AdminViewModeRuntime::RT_ITEM, TruthSourceKeys::all(), self::RT_OWNER_ID);

        $schemas = LiveSchemaReader::read(0);
        $pii = PiiRegistry::collect();
        $columnTypes = JournalTriggerColumnTypes::read(0);
        $journaledTables = [
            EntityContactBlock::class => EntityContactBlock::_table,
            EntityContact::class => EntityContact::_table,
        ];
        foreach ($journaledTables as $entityClass => $tableName) {
            $tableSchema = $schemas[$tableName];
            foreach (JournalTriggerRenderer::render(
                $tableSchema,
                JournalColumnPolicy::forTable($entityClass, $tableSchema, $pii),
                $columnTypes,
                1,
            ) as $trigger) {
                Database::sqlRun($trigger->sql(ChangeLogDatabase::configuredName()));
            }
        }

        ContactsBlockDeleteHilos::initBrowser(new IdentityTestBrowser(7, true));
        $this->owner = new ContactsLibraryAgent();
        OwnershipDeclaration::claimAll($this->owner);
        $this->worker = new ContactsBlockDeleteWorker($this->owner);
        $this->gatekeeper = ContactsBlockDeleteWorker::pageRouter(new ContactsBlockDeleteGatekeeperAgent());
        $this->switchAdminViewMode(false);
        $this->drain();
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
            RtTruthSourceRegistry::unregisterAgent(self::RT_OWNER_ID);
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
            $this->previousApp::initBrowser($this->previousBrowser);
            if ($this->previousBrowser === null) {
                Hilos::resetBrowser();
            }
            parent::tearDown();
        }
    }

    public function testCommittedDeleteRemovesBlockVisibleAndHiddenContactsUnderOneWebReceipt(): void
    {
        $beforeBlocks = $this->blockRows();
        $beforeContacts = $this->contactRows();
        $ask = $this->forward(self::generalTarget());
        self::assertSame($beforeBlocks, $this->blockRows());
        self::assertSame($beforeContacts, $this->contactRows());
        self::assertInstanceOf(ContactsBlockDeleteSignalData::class, $ask->data->data);
        self::assertSame(1, $ask->data->data->id);
        self::assertSame('General', $ask->data->data->expectedTitle);
        self::assertSame(2, $ask->data->data->expectedContactCount);
        self::assertSame('Block "General" deleted.', $ask->data->data->successMessage);
        $receiptId = $ask->data->receiptId;
        self::assertNotNull($receiptId);

        $this->worker->deliver($ask);
        $frames = $this->drain();
        $done = $this->doneFrame($frames);
        self::assertNull($done->data->data->error);
        self::assertSame($receiptId, $done->data->receiptId);

        self::assertSame(array_slice($beforeBlocks, 1), $this->blockRows());
        self::assertSame([$beforeContacts[2]], $this->contactRows());
        self::assertArrayNotHasKey(1, Hilos::$db->contactBlocks);
        self::assertArrayNotHasKey(1, Hilos::$db->contacts);
        self::assertArrayNotHasKey(2, Hilos::$db->contacts);
        self::assertArrayHasKey(2, Hilos::$db->contactBlocks);
        self::assertArrayHasKey(3, Hilos::$db->contacts);

        $deleted = array_values(array_filter($frames, static fn (SignalDTO $frame): bool => $frame->data instanceof DbSyncDeletedSignalData));
        self::assertCount(3, $deleted);
        self::assertSame(
            [
                [HilosDbContext::contacts, '1'],
                [HilosDbContext::contacts, '2'],
                [HilosDbContext::contactBlocks, '1'],
            ],
            array_map(static fn (SignalDTO $frame): array => [$frame->data->collectionKey, $frame->data->idString], $deleted),
        );
        foreach ($deleted as $syncFrame) {
            self::assertSame(self::ACCEPT, $syncFrame->data->origin);
            self::assertSame('block-delete-request', $syncFrame->data->originRequestId);
            self::assertSame($receiptId, $syncFrame->data->receiptId);
            self::assertSame($this->owner->getId(), $syncFrame->data->writerAgentId);
        }
        self::assertNull(ExecutionContext::currentAcceptKey());
        self::assertNull(ExecutionContext::currentRequestId());
        self::assertNull(JournalReceiptScope::currentId());
        self::assertFalse(Database::hasOpenTransactions());

        $this->worker->deliver($done);
        $acks = $this->drain();
        $this->assertAck($acks, true, 'block-delete-request');
        self::assertSame('Block "General" deleted.', $acks[0]->data->data->message);

        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $receipts = Database::sql("SELECT actor_user_id, channel, action, open_handovers FROM {$database}.hilos_change_log_receipt")->rows();
        self::assertSame([[
            'actor_user_id' => '7',
            'channel' => 'web',
            'action' => HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE,
            'open_handovers' => '0',
        ]], $receipts);
        $entries = Database::sql(
            'SELECT t.name AS table_name, l.receipt_id, l.mutation_type '
            . "FROM {$database}.hilos_change_log l "
            . "JOIN {$database}.hilos_change_log_table t ON t.id = l.table_id "
            . 'ORDER BY l.id',
        )->rows();
        self::assertCount(3, $entries);
        foreach ($entries as $entry) {
            self::assertSame((string) $receiptId, $entry['receipt_id']);
            self::assertSame('delete', $entry['mutation_type']);
        }
        self::assertSame(
            [EntityContact::_table, EntityContact::_table, EntityContactBlock::_table],
            array_column($entries, 'table_name'),
        );
    }

    public function testCommittedDeleteRemovesEmptyBlockWithoutTouchingNeighbors(): void
    {
        $beforeBlocks = $this->blockRows();
        $beforeContacts = $this->contactRows();
        $ask = $this->forward(['id' => 3, 'expectedTitle' => 'Empty block', 'expectedContactCount' => 0], 'empty-delete');
        $receiptId = $ask->data->receiptId;
        self::assertNotNull($receiptId);

        $this->worker->deliver($ask);
        $frames = $this->drain();
        $done = $this->doneFrame($frames);
        self::assertNull($done->data->data->error);

        self::assertSame(array_slice($beforeBlocks, 0, 2), $this->blockRows());
        self::assertSame($beforeContacts, $this->contactRows());
        $deleted = array_values(array_filter($frames, static fn (SignalDTO $frame): bool => $frame->data instanceof DbSyncDeletedSignalData));
        self::assertCount(1, $deleted);
        self::assertSame(HilosDbContext::contactBlocks, $deleted[0]->data->collectionKey);
        self::assertSame('3', $deleted[0]->data->idString);
        self::assertSame(self::ACCEPT, $deleted[0]->data->origin);
        self::assertSame('empty-delete', $deleted[0]->data->originRequestId);
        self::assertSame($receiptId, $deleted[0]->data->receiptId);

        $this->worker->deliver($done);
        $acks = $this->drain();
        $this->assertAck($acks, true, 'empty-delete');
        self::assertSame('Block "Empty block" deleted.', $acks[0]->data->data->message);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> Stale or mismatched captured block snapshots */
    public static function refusedSnapshots(): iterable
    {
        yield 'unknown id' => [
            ['id' => 999999, 'expectedTitle' => 'General', 'expectedContactCount' => 2],
            'The contact block no longer exists.',
        ];
        yield 'changed title' => [
            ['id' => 1, 'expectedTitle' => 'Former title', 'expectedContactCount' => 2],
            'The contact block or its contacts changed. Close this window and confirm again.',
        ];
        yield 'wrong contact count (too few)' => [
            ['id' => 1, 'expectedTitle' => 'General', 'expectedContactCount' => 1],
            'The contact block or its contacts changed. Close this window and confirm again.',
        ];
        yield 'wrong contact count (too many)' => [
            ['id' => 1, 'expectedTitle' => 'General', 'expectedContactCount' => 3],
            'The contact block or its contacts changed. Close this window and confirm again.',
        ];
    }

    /**
     * @param array<string, mixed> $payload Stale captured block snapshot
     * @param string $reason Domain refusal sentence
     */
    #[DataProvider('refusedSnapshots')]
    public function testWriterRefusesStaleSnapshotWithoutDeletingBlockOrContacts(array $payload, string $reason): void
    {
        $beforeBlocks = $this->blockRows();
        $beforeContacts = $this->contactRows();

        $this->worker->deliver($this->forward($payload));
        $frames = $this->drain();
        self::assertCount(1, $frames, 'No source deletion on a domain refusal');
        $done = $this->doneFrame($frames);
        self::assertSame($reason, $done->data->data->error);
        self::assertNull($done->data->data->errorType);
        self::assertNull($done->data->data->errorDetail);

        $this->worker->deliver($done);
        $acks = $this->drain();
        $this->assertAck($acks, false, 'block-delete-request');
        self::assertSame($reason, $acks[0]->data->data->reason);
        self::assertSame($beforeBlocks, $this->blockRows());
        self::assertSame($beforeContacts, $this->contactRows());
    }

    public function testRepeatedDeleteAndRecreatedBlockWithSameTitleRefuseOldRequest(): void
    {
        $old = self::generalTarget();
        $this->submit($old, 'remove-original');
        $afterFirstBlocks = $this->blockRows();
        $afterFirstContacts = $this->contactRows();

        $this->worker->deliver($this->forward($old, 'repeat'));
        $repeatFrames = $this->drain();
        self::assertCount(1, $repeatFrames);
        $repeatDone = $this->doneFrame($repeatFrames);
        self::assertSame('The contact block no longer exists.', $repeatDone->data->data->error);
        $this->worker->deliver($repeatDone);
        $this->assertAck($this->drain(), false, 'repeat');
        self::assertSame($afterFirstBlocks, $this->blockRows());
        self::assertSame($afterFirstContacts, $this->contactRows());

        $replacementId = ExecutionContext::run(
            new ExecutionFrame(agentId: $this->owner->getId()),
            fn () => JournalReceiptScope::run(
                JournalReceiptData::agent('fixture-create', $this->owner->getId()),
                static function (): int {
                    $block = Hilos::$db->contactBlocks->actions->create('General', 'Recreated');
                    Hilos::$db->contacts->actions->create($block->id, ContactType::EMAIL, 'a@example.com');
                    Hilos::$db->contacts->actions->create($block->id, ContactType::EMAIL, 'b@example.com');

                    return (int) $block->id;
                },
            ),
        );
        self::assertNotSame($old['id'], $replacementId);
        $this->drain();

        $beforeStaleBlocks = $this->blockRows();
        $beforeStaleContacts = $this->contactRows();
        $this->worker->deliver($this->forward($old, 'stale-recreate'));
        $staleFrames = $this->drain();
        self::assertCount(1, $staleFrames);
        $staleDone = $this->doneFrame($staleFrames);
        self::assertSame('The contact block no longer exists.', $staleDone->data->data->error);
        $this->worker->deliver($staleDone);
        $this->assertAck($this->drain(), false, 'stale-recreate');
        self::assertSame($beforeStaleBlocks, $this->blockRows());
        self::assertSame($beforeStaleContacts, $this->contactRows());
        self::assertArrayHasKey($replacementId, Hilos::$db->contactBlocks);
    }

    public function testTitleChangeAfterOpeningConfirmationRefusesAndKeepsAllRows(): void
    {
        $ask = $this->forward(self::generalTarget());
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->owner->getId()),
            fn () => JournalReceiptScope::run(
                JournalReceiptData::agent('fixture-rename', $this->owner->getId()),
                static fn () => Hilos::$db->contactBlocks[1]->actions->update('General renamed', 'Main desk'),
            ),
        );
        $this->drain();

        $beforeBlocks = $this->blockRows();
        $beforeContacts = $this->contactRows();
        $this->worker->deliver($ask);
        $frames = $this->drain();
        self::assertCount(1, $frames);
        $done = $this->doneFrame($frames);
        self::assertSame('The contact block or its contacts changed. Close this window and confirm again.', $done->data->data->error);
        $this->worker->deliver($done);
        $this->assertAck($this->drain(), false, 'block-delete-request');
        self::assertSame($beforeBlocks, $this->blockRows());
        self::assertSame($beforeContacts, $this->contactRows());
    }

    /** @return iterable<string, array{bool}> Whether a contact is added rather than removed after confirmation */
    public static function contactCountDrift(): iterable
    {
        yield 'contact added after confirmation' => [true];
        yield 'contact removed after confirmation' => [false];
    }

    /** @param bool $addContact True to add a contact to block 1; false to remove one */
    #[DataProvider('contactCountDrift')]
    public function testContactAddedOrRemovedAfterConfirmationRefusesAndKeepsAllRows(bool $addContact): void
    {
        $ask = $this->forward(self::generalTarget());
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->owner->getId()),
            fn () => JournalReceiptScope::run(
                JournalReceiptData::agent('fixture-contact-drift', $this->owner->getId()),
                static function () use ($addContact): void {
                    if ($addContact) {
                        Hilos::$db->contacts->actions->create(1, ContactType::WEBSITE, 'https://example.com');
                    } else {
                        Hilos::$db->contacts[2]->actions->delete();
                    }
                },
            ),
        );
        $this->drain();

        $beforeBlocks = $this->blockRows();
        $beforeContacts = $this->contactRows();
        $this->worker->deliver($ask);
        $frames = $this->drain();
        self::assertCount(1, $frames);
        $done = $this->doneFrame($frames);
        self::assertSame('The contact block or its contacts changed. Close this window and confirm again.', $done->data->data->error);
        $this->worker->deliver($done);
        $this->assertAck($this->drain(), false, 'block-delete-request');
        self::assertSame($beforeBlocks, $this->blockRows());
        self::assertSame($beforeContacts, $this->contactRows());
    }

    /** @return iterable<string, array{bool}> Infrastructure and ownership refusals */
    public static function failedWrites(): iterable
    {
        yield 'database' => [true];
        yield 'ownership' => [false];
    }

    /** @param bool $databaseFailure Whether to refuse SQL rather than remove the writer's claim */
    #[DataProvider('failedWrites')]
    public function testWriteFailureReturnsDiagnosticsToConfirmedAdminWithoutFalseSuccess(bool $databaseFailure): void
    {
        $beforeBlocks = $this->blockRows();
        $beforeContacts = $this->contactRows();
        $ask = $this->forward(self::generalTarget());
        if ($databaseFailure) {
            Database::sqlRun(
                "CREATE TRIGGER refuse_test_contact_block_delete BEFORE DELETE ON hilos_contact_block "
                . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Private storage failure'",
            );
        } else {
            TruthSourceRegistry::unregisterAgent($this->owner->getId());
        }

        $this->worker->deliver($ask);
        $frames = $this->drain();
        self::assertCount(1, $frames, 'No source deletion after a failed write');
        $done = $this->doneFrame($frames);
        self::assertNotNull($done->data->data->error);
        self::assertNotNull($done->data->data->errorType);
        self::assertNotNull($done->data->data->errorDetail);
        self::assertNotSame($done->data->data->errorDetail, $done->data->data->error);

        $this->worker->deliver($done);
        $acks = $this->drain();
        $this->assertAck($acks, false, 'block-delete-request');
        self::assertSame($done->data->data->errorType, $acks[0]->data->data->errorType);
        self::assertSame($done->data->data->errorDetail, $acks[0]->data->data->errorDetail);
        self::assertSame($beforeBlocks, $this->blockRows());
        self::assertSame($beforeContacts, $this->contactRows());

        if ($databaseFailure) {
            Database::sqlRun('DROP TRIGGER refuse_test_contact_block_delete');
        }
    }

    public function testAnswerTransportFailureDoesNotReportCommittedDeleteAsRefusedOrRepeatDelete(): void
    {
        $ask = $this->forward(self::generalTarget());
        $beforeBlocks = $this->blockRows();
        $beforeContacts = $this->contactRows();
        $router = Hilos::$sr;
        self::assertInstanceOf(ContactsBlockDeleteRouter::class, $router);
        $router->rejectAnswer = true;

        try {
            $this->worker->deliver($ask);
            self::fail('Transport failure must leave the write handler');
        } catch (RuntimeException $failure) {
            self::assertSame('Answer transport failed', $failure->getMessage());
        }

        self::assertSame(1, $router->answerAttempts);
        self::assertSame(array_slice($beforeBlocks, 1), $this->blockRows());
        self::assertSame([$beforeContacts[2]], $this->contactRows());
        $frames = $this->drain();
        self::assertCount(3, $frames);
        foreach ($frames as $frame) {
            self::assertInstanceOf(DbSyncDeletedSignalData::class, $frame->data);
        }
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        self::assertSame(3, (int) Database::sql("SELECT COUNT(*) AS total FROM {$database}.hilos_change_log")->rows()[0]['total']);
    }

    public function testGuestAndNonAdminAreRefusedAtPageGateBeforeForwardingInBothModes(): void
    {
        $beforeBlocks = $this->blockRows();
        $beforeContacts = $this->contactRows();

        foreach ([false, true] as $viewMode) {
            $this->switchAdminViewMode($viewMode);
            foreach ([null, 5] as $userId) {
                ContactsBlockDeleteHilos::initBrowser(new IdentityTestBrowser($userId, false));
                foreach ([null, 'gate-request'] as $requestId) {
                    $this->dispatch(self::generalTarget(), $requestId);
                    $frames = $this->drain();
                    self::assertCount(1, $frames, 'Only a gate refusal; no ask forwarded to ContactsLibraryAgent');
                    self::assertSame(SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
                    self::assertSame($requestId, $frames[0]->data->data->requestId);
                    self::assertSame(HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE, $frames[0]->data->data->action);
                    $expectedCode = $viewMode ? 'view_mode' : ($userId === null ? 'unauthorized' : 'forbidden');
                    self::assertSame(
                        $requestId === null && $expectedCode === 'forbidden' ? null : $expectedCode,
                        $frames[0]->data->data->errorCode,
                    );
                    self::assertNull($frames[0]->data->data->errorType);
                    self::assertNull($frames[0]->data->data->errorDetail);
                }
            }
        }

        self::assertSame($beforeBlocks, $this->blockRows());
        self::assertSame($beforeContacts, $this->contactRows());
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE, ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertArrayNotHasKey(HilosSignalConstants::CONTACTS_BLOCK_DELETE, ContactsBlockDeleteHilos::getActionAgentRoutes());
    }

    /** @return array{id: int, expectedTitle: string, expectedContactCount: int} Captured General block with 2 contacts */
    private static function generalTarget(): array
    {
        return ['id' => 1, 'expectedTitle' => 'General', 'expectedContactCount' => 2];
    }

    private function switchAdminViewMode(bool $enabled): void
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: self::RT_OWNER_ID),
            static fn () => Hilos::$rt?->hilosAdminViewModeRuntime?->actions->set($enabled),
        );
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            self::assertSame(SignalSource::RT, $signal->signalSource->getSource());
        }
    }

    /**
     * @param array<string, mixed> $payload Browser body
     * @param ?string $requestId Correlation, or null for an untracked action
     */
    private function dispatch(array $payload, ?string $requestId = 'block-delete-request'): void
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: HilosAgentType::HILOS_INDEX),
            fn () => $this->gatekeeper->dispatchAction(
                new WebSocketActionSignalDTO(self::ACCEPT, HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE, $payload, $requestId),
                'websocket',
            ),
        );
    }

    /**
     * @param array<string, mixed> $payload Browser body
     * @param string $requestId Original correlation
     * @return SignalDTO Single internal ask; no early browser ack
     */
    private function forward(array $payload, string $requestId = 'block-delete-request'): SignalDTO
    {
        $this->dispatch($payload, $requestId);
        $frames = $this->drain();
        self::assertCount(1, $frames, 'No success before the contacts writer runs');
        self::assertSame(HilosSignalConstants::CONTACTS_BLOCK_DELETE, $frames[0]->signalName->getName());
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
     * @param bool $success Expected result
     * @param string $requestId Original correlation
     */
    private function assertAck(array $frames, bool $success, string $requestId): void
    {
        self::assertCount(1, $frames);
        self::assertSame($success ? SignalConstants::ACTION_SUCCESS : SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
        self::assertSame($requestId, $frames[0]->data->data->requestId);
        self::assertSame(HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE, $frames[0]->data->data->action);
    }

    /** @return list<array<string, ?string>> Independently read committed contact block rows */
    private function blockRows(): array
    {
        return Database::sql('SELECT id, title, description, position FROM hilos_contact_block ORDER BY id')->rows();
    }

    /** @return list<array<string, ?string>> Independently read committed contact rows */
    private function contactRows(): array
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
        Database::sqlRun((string) file_get_contents(dirname(__DIR__, 4) . '/backend/Database/Migration/Stub/' . $name . '.sql'));
    }

    /** Drops only the isolated fixture's journal tables, after its source tables and triggers. */
    private function dropJournalTables(): void
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        foreach (array_reverse(FrameworkSchemaCatalog::CHANGE_LOG_TABLES) as $table) {
            Database::sqlRun("DROP TABLE IF EXISTS {$database}.`{$table}`");
        }
    }
}

final class ContactsBlockDeleteSettingsCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> */
    public static function getCatalog(): array
    {
        return ContactsSettingsCatalog::getCatalog();
    }
}

/** Real production declarations for Contacts block deletion with Change Log enabled. */
abstract class ContactsBlockDeleteHilos extends Hilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [AgentRegistryKey::WORKER => ContactsLibraryAgent::class],
        HilosAgentType::HILOS_INDEX => [AgentRegistryKey::WORKER => ContactsBlockDeleteGatekeeperAgent::class],
    ];
    public const array PAGES = [ContactsBlockDeletePage::PAGE => ContactsBlockDeletePage::class];
    protected const array FEATURES = [HilosFeature::SETTINGS, HilosFeature::CONTACTS, HilosFeature::CHANGE_LOG];
    protected const string SETTINGS_CATALOG = ContactsBlockDeleteSettingsCatalog::class;
}

final class ContactsBlockDeleteDbContext extends HilosDbContext
{
}

final class ContactsBlockDeleteRtContext extends RtContext
{
    public function configure(): void
    {
    }
}

/** No project forwarding implementation; the production base owns the action and DONE. */
final class ContactsBlockDeletePage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ContactsBlockDeleteGatekeeperAgent extends AbstractAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_INDEX;

    /** No background fixture work. */
    public function onStop(): void
    {
    }
}

/** Runs the production worker dispatch, hydration, origin scope and receipt join in this process. */
final class ContactsBlockDeleteWorker extends WorkerManager
{
    /** @param ContactsLibraryAgent $owner Real contacts writer */
    public function __construct(ContactsLibraryAgent $owner)
    {
        parent::__construct(1);
        $this->agentManager->addAgent($owner->getId(), $owner);
    }

    /** @param SignalDTO $frame Serialized ask or page-owned answer */
    public function deliver(SignalDTO $frame): void
    {
        $agentId = $frame->signalName->getName() === HilosSignalConstants::CONTACTS_BLOCK_DELETE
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
            new HilosPageFactory($agent, ContactsBlockDeleteHilos::class),
            new ActionRouteConfig(ContactsBlockDeleteHilos::getPageActionRoutes()),
            new SignalRouteConfig(ContactsBlockDeleteHilos::getPageSignalRoutes()),
        );
    }

    /** @return SignalRouter Fixture router with production signal declarations */
    protected function createSignalRouter(): SignalRouter
    {
        return new ContactsBlockDeleteRouter();
    }

    /** @return AgentManager Registry of the page's serving agent */
    protected function createAgentManager(): AgentManager
    {
        $manager = new ContactsBlockDeleteAgentManager();
        $agent = new ContactsBlockDeleteGatekeeperAgent();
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

final class ContactsBlockDeleteAgentManager extends AgentManager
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

final class ContactsBlockDeleteRouter extends SignalRouter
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

    /** @return class-string<Hilos> Isolated production declarations */
    protected function hilosClass(): string
    {
        return ContactsBlockDeleteHilos::class;
    }
}
