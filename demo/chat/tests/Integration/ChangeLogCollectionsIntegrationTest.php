<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Closure;
use DateTimeImmutable;
use Demo\Chat\Agents\Hilos\DemoHilosChangeLogArchiverAgent;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Database\Database;
use Demo\Chat\Hilos;
use Demo\Chat\Moderation\ChatModerationKindKey;
use Demo\Chat\Tests\Fixtures\ChatDatabasePair;
use Demo\Chat\Tests\Fixtures\ChatDatabaseReader;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Constants\CliCommands;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReport;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\ChangeLog\Section\ChangeLogEntry;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedAnchor;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedFilter;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedItem;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedItemKind;
use Hilos\Database\ChangeLog\Section\ChangeLogOverview;
use Hilos\Database\ChangeLog\Section\ChangeLogHistoryAnchor;
use Hilos\Database\ChangeLog\Section\ChangeLogHistoryFilter;
use Hilos\Database\ChangeLog\Section\ChangeLogHistoryRow;
use Hilos\Database\ChangeLog\Section\ChangeLogReadCollection;
use Hilos\Database\ChangeLog\Section\ChangeLogReceipt;
use Hilos\Database\ChangeLog\Section\ChangeLogTableDetail;
use Hilos\Database\ChangeLog\Section\ChangeLogTriggerOwner;
use Hilos\Database\ConnectionReadBoundary;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Item\ChangeLogBatch;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Exception\SqlRuntime\TableNotFoundException;
use Hilos\Database\Exception\UnboundedCollectionReadException;
use Hilos\Database\Exception\UnplacedJournalColumnException;
use Hilos\Database\Exception\View\Collection\ItemNotFoundException;
use Hilos\Database\Object\Collection\ChangeLogEntries as ObjectChangeLogEntries;
use Hilos\Database\Object\Collection\ChangeLogReceipts as ObjectChangeLogReceipts;
use Hilos\Database\Object\Collection\ChangeLogTables as ObjectChangeLogTables;
use Hilos\Database\Object\Collection\Users as ObjectUsers;
use Hilos\Database\Object\Objects;
use Hilos\Database\PhpType;
use Hilos\Database\Schema\ChangeLogArchiveTablesWithoutEntity;
use Hilos\Database\Schema\EntitySchemaAudit;
use Hilos\Database\Schema\JournalColumnMode;
use Hilos\Database\Schema\JournaledTables;
use Hilos\Database\View\Collection\DbCollection;
use Hilos\Moderation\Library\ModerationRulesLibraryAgent;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Tables\ChangeLog\HilosChangeLogFeedTable;
use Hilos\Testing\BreaksOrmState;
use Hilos\Testing\IntegrationTest;
use Hilos\Testing\RollbackIntegrationTestCase;
use Hilos\Tests\Fixtures\FixtureCleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;

/** Schema and trigger DDL belong outside the managed rollback root; case rows never escape it. */
abstract class ChangeLogCollectionsEnvironment extends RollbackIntegrationTestCase
{
    private ?int $executionToken = null;
    private bool $previousDeliveryMode = false;
    private ?ChatDatabaseReader $databaseReader = null;
    private ?ChatDatabasePair $pair = null;

    /** Mounts real chat collections and grants the primary writer only, with explicit journal reader readiness. */
    protected function prepareIntegrationEnvironment(): void
    {
        $this->previousDeliveryMode = new ReflectionProperty(SourceInterestRegistry::class, 'readsWhatIsDelivered')->getValue();
        $this->databaseReader = new ChatDatabaseReader();
        $this->databaseReader->open(initHilos: false);
        $this->pair = new ChatDatabasePair();
        $this->pair->open();
        $this->pair->migrateProject();
        JournalTriggerInstaller::apply();
        SourceInterestRegistry::readsWhatIsDelivered();
        foreach ([
            HilosDbContext::users, HilosDbContext::changeLogTables, HilosDbContext::changeLogFields,
            HilosDbContext::changeLogReceipts, HilosDbContext::changeLogEntries,
            HilosDbContext::changeLogChanges, HilosDbContext::changeLogValues, HilosDbContext::changeLogBatches,
        ] as $key) {
            SourceInterestRegistry::register(SourceChange::KIND_DB, $key, 'change-log-collections-test');
            SourceInterestRegistry::markReady(SourceChange::KIND_DB, $key);
        }
        TruthSourceRegistry::register(HilosDbContext::users, TruthSourceKeys::all(), 'change-log-collections-test');
        $this->executionToken = ExecutionContext::push(new ExecutionFrame(agentId: 'change-log-collections-test'));
    }

    /** Releases claims and the disposable pair after managed rollback and ORM reset. */
    protected function releaseIntegrationEnvironment(): void
    {
        FixtureCleanup::run(
            static fn () => TruthSourceRegistry::unregisterAgent('change-log-collections-test'),
            static fn () => SourceInterestRegistry::releaseConsumer('change-log-collections-test'),
            fn () => $this->previousDeliveryMode ? SourceInterestRegistry::readsWhatIsDelivered() : SourceInterestRegistry::readsWhatItMounts(),
            function (): void {
                if ($this->executionToken !== null) {
                    ExecutionContext::pop($this->executionToken);
                }
            },
            fn () => $this->pair?->close(),
            fn () => $this->pair?->close(),
            fn () => $this->databaseReader?->restore(),
        );
    }
}

/** Keeps metadata fixture DDL outside the managed root, on the disposable schemas. */
abstract class ChangeLogCollectionsMetadataEnvironment extends ChangeLogCollectionsEnvironment
{
    /** @var array<string, int> Successfully acquired tables and their owning slots */
    private array $metadataTables = [];

    /** Adds finite schema fixtures before the managed rollback transaction starts. */
    protected function prepareIntegrationEnvironment(): void
    {
        parent::prepareIntegrationEnvironment();
        $this->createMetadataTable('hilos_collections_metadata_probe',
            '(`id` INT NOT NULL PRIMARY KEY, `noisy_counter` INT NOT NULL) ENGINE=InnoDB');
        $this->createMetadataTable('hilos_collections_metadata_dropped', '(`id` INT NOT NULL PRIMARY KEY) ENGINE=InnoDB');
        Database::sql('DROP TABLE `hilos_collections_metadata_dropped`', index: DatabaseConnectionDefaults::PRIMARY_INDEX);
        unset($this->metadataTables['hilos_collections_metadata_dropped']);
        $this->createMetadataTable('hilos_collections_unrelated_bytes', '(`body` LONGTEXT) ENGINE=InnoDB', ChangeLogDatabase::CONNECTION_INDEX);
        $this->createMetadataTable('hilos_collections_history_keys',
            '(`tiny` TINYINT NOT NULL, `small` SMALLINT NOT NULL, `medium` MEDIUMINT NOT NULL,'
            . ' `integer` INT NOT NULL, `big` BIGINT NOT NULL, `text` VARCHAR(64) NOT NULL,'
            . ' PRIMARY KEY (`text`, `tiny`, `small`, `medium`, `integer`, `big`)) ENGINE=InnoDB');
        $this->createMetadataTable('hilos_collections_history_string', '(`code` VARCHAR(64) NOT NULL PRIMARY KEY) ENGINE=InnoDB');
    }

    /** Removes schema fixtures only after the managed root and ORM reset have finished. */
    protected function releaseIntegrationEnvironment(): void
    {
        $drops = [];
        foreach ($this->metadataTables as $name => $index) {
            $drops[] = static fn () => Database::sql('DROP TABLE `' . $name . '`', index: $index);
        }
        FixtureCleanup::run(
            static fn () => FixtureCleanup::run(...$drops),
            fn () => parent::releaseIntegrationEnvironment(),
        );
    }

    /**
     * @param string $name Fixture table to acquire
     * @param string $definition Column definitions and options
     * @param int $index Connection owning the table
     */
    private function createMetadataTable(string $name, string $definition, int $index = DatabaseConnectionDefaults::PRIMARY_INDEX): void
    {
        Database::sql('CREATE TABLE `' . $name . '` ' . $definition, index: $index);
        $this->metadataTables[$name] = $index;
    }

    /** Uses the real collection bindings while adding only the current case's schema declarations. */
    protected function mountMetadataDeclarations(): void
    {
        $entities = Hilos::$db->getMountedEntities();
        $context = new CollectionsMetadataDbContext();
        $context->configure();
        $context->metadataEntities = $entities;
        $context->metadataEntities['metadataProbe'] = CollectionsMetadataProbeEntity::class;
        $context->metadataEntities['metadataDropped'] = CollectionsMetadataDroppedEntity::class;
        Hilos::$db = $context;
    }
}

/** Actual facade reads share the trigger writer's connection, without applying journal DB-sync frames. */
#[IntegrationTest]
final class ChangeLogCollectionsIntegrationTest extends ChangeLogCollectionsMetadataEnvironment implements BreaksOrmState
{
    private const array JOURNAL_TABLES = [
        'hilos_change_log_value', 'hilos_change_log_change', 'hilos_change_log',
        'hilos_change_log_receipt', 'hilos_change_log_field', 'hilos_change_log_table',
    ];

    /** @return iterable<string, array{bool, bool, bool, ?bool}> Ways to finish a snapshot with a deferred SELECT failure */
    public static function deferredSelectExitPaths(): iterable
    {
        yield 'callback failure' => [true, false, false, null];
        yield 'commit failure' => [false, false, false, null];
        yield 'deferred SELECT and unwritable log' => [true, true, false, null];
        yield 'undo failures and unwritable log' => [true, true, true, null];
        yield 'rollback finalizer fails before work' => [true, true, false, true];
        yield 'rollback finalizer fails after work' => [true, true, false, false];
        yield 'commit finalizer fails after work' => [false, false, false, false];
        yield 'commit cleanup has undo failures and an unwritable log' => [false, true, true, null];
    }

    /**
     * @param bool $callbackFails Whether the read throws before finalization
     * @param bool $logUnavailable Whether diagnostic writes raise a file warning
     * @param bool $undoFails Whether the last two registered undo steps fail
     * @param ?bool $finalizerThrowsBeforeWork When the finalizer throws, or null to omit it
     */
    #[DataProvider('deferredSelectExitPaths')]
    public function testDeferredSelectFailurePreservesTheOuterRollbackScope(
        bool $callbackFails,
        bool $logUnavailable,
        bool $undoFails,
        ?bool $finalizerThrowsBeforeWork,
    ): void {
        $insert = 'INSERT INTO hilos_collections_history_string (code) VALUES (?)';
        Database::sql($insert, ['outer']);
        $sessionId = Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
        $outerMemoryRestored = false;
        Database::onRollback(static function () use (&$outerMemoryRestored): void {
            $outerMemoryRestored = true;
        });
        $readFailure = $callbackFails ? new RuntimeException('Read interrupted') : null;
        $finalizerFailure = new RuntimeException('Finalizer interrupted');
        $commitFailure = null;
        $readCalls = 0;
        $undoOrder = [];
        $read = static function () use ($insert, $sessionId, $readFailure, $undoFails, &$readCalls, &$undoOrder): void {
            $readCalls++;
            Database::sql($insert, ['snapshot']);
            foreach (['oldest', 'middle', 'newest'] as $step) {
                Database::onRollback(static function () use ($undoFails, $step, &$undoOrder): void {
                    $undoOrder[] = $step;
                    if ($undoFails && $step !== 'oldest') {
                        throw new RuntimeException('Cannot restore ' . $step);
                    }
                });
            }
            self::assertSame($sessionId, Database::sql('SELECT CONNECTION_ID() AS id; SELECT missing_column')->field('id'));
            if ($readFailure !== null) {
                throw $readFailure;
            }
        };
        $finish = $finalizerThrowsBeforeWork === null ? null : static function (Closure $work) use (
            $finalizerThrowsBeforeWork,
            $finalizerFailure,
            &$commitFailure,
        ): void {
            if ($finalizerThrowsBeforeWork) {
                throw $finalizerFailure;
            }
            try {
                $work();
            } catch (DatabaseRuntimeException $failure) {
                $commitFailure = $failure;
                throw $failure;
            } finally {
                throw $finalizerFailure;
            }
        };
        $assertFailure = static function () use ($read, $finish, $readFailure, &$commitFailure): void {
            try {
                Database::readSnapshot(DatabaseNames::PRIMARY, $read, $finish);
                self::fail('Snapshot finalization must report a failure');
            } catch (RuntimeException | DatabaseRuntimeException $failure) {
                if ($readFailure !== null) {
                    self::assertSame($readFailure, $failure);
                } else {
                    self::assertInstanceOf(DatabaseRuntimeException::class, $failure);
                    self::assertStringContainsString('Unknown column', $failure->getMessage());
                    if ($finish !== null) {
                        self::assertSame($commitFailure, $failure);
                    }
                }
            }
        };

        if ($logUnavailable) {
            self::assertGreaterThan(0, SnapshotDiagnosticLog::withUnwritableFile($assertFailure));
        } else {
            $assertFailure();
        }

        self::assertSame(1, $readCalls);
        self::assertSame(['newest', 'middle', 'oldest'], $undoOrder);
        $session = Database::sql('SELECT CONNECTION_ID() AS id, @@in_transaction AS active')->row();
        self::assertSame($sessionId, $session['id']);
        self::assertSame(1, (int) $session['active']);
        self::assertSame([['code' => 'outer']], Database::sql('SELECT code FROM hilos_collections_history_string')->rows());
        self::assertFalse($outerMemoryRestored);
    }

    /** Deferred SQL errors leave both the delivery and its parent rollback scope usable. */
    public function testDeferredSelectErrorDoesNotCloseTheDelivery(): void
    {
        $index = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $boundary = new ConnectionReadBoundary();
        $query = 'SELECT CONNECTION_ID() AS id; SELECT missing_column';
        Database::withSqlReadBoundary($index, $boundary, static function () use ($index, $boundary, $query): void {
            Database::readSnapshot(DatabaseNames::PRIMARY, static function () use ($index, $boundary, $query): void {
                $result = Database::sql($query);
                $sessionId = $result->firstRow()['id'];
                try {
                    Database::nextResult($index);
                    self::fail('The deferred statement error must reach its reader');
                } catch (DatabaseRuntimeException $failure) {
                    self::assertSame($query, $failure->getQuery());
                    self::assertStringContainsString('Unknown column', $failure->getMessage());
                }
                self::assertNull($boundary->failure());
                self::assertFalse(Database::nextResult($index));

                Database::sql($query);
                $session = Database::sql('SELECT CONNECTION_ID() AS id, @@in_transaction AS active')->row();
                self::assertSame($sessionId, $session['id']);
                self::assertSame(1, (int) $session['active']);
                self::assertNull($boundary->failure());
            });
        });
    }

    /** A finalizer failure after RELEASE leaves the committed savepoint in the outer scope. */
    public function testFinalizerFailureAfterSuccessfulSnapshotCommitLeavesItsWorkInTheOuterScope(): void
    {
        $finalizerFailure = new RuntimeException('Finalizer interrupted');
        $readCalls = 0;
        $finishCalls = 0;
        $sessionId = Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
        try {
            Database::readSnapshot(DatabaseNames::PRIMARY, static function () use (&$readCalls): void {
                $readCalls++;
                Database::sql('INSERT INTO hilos_collections_history_string (code) VALUES (?)', ['snapshot']);
            }, static function (Closure $work) use ($finalizerFailure, &$finishCalls): never {
                $finishCalls++;
                $work();
                throw $finalizerFailure;
            });
            self::fail('The snapshot must propagate the finalizer failure');
        } catch (RuntimeException $failure) {
            self::assertSame($finalizerFailure, $failure);
        }

        self::assertSame(1, $readCalls);
        self::assertSame(1, $finishCalls);
        $session = Database::sql('SELECT CONNECTION_ID() AS id, @@in_transaction AS active')->row();
        self::assertSame($sessionId, $session['id']);
        self::assertSame(1, (int) $session['active']);
        self::assertSame([['code' => 'snapshot']], Database::sql('SELECT code FROM hilos_collections_history_string')->rows());
    }

    /** Empty reads become fresh after real writes; earlier typed snapshots and empty ORM maps stay unchanged. */
    public function testOverviewCatalogAndActivitySeeTriggerWritesWithoutSync(): void
    {
        $this->mountMetadataDeclarations();
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        foreach (self::JOURNAL_TABLES as $table) {
            Database::sql("DELETE FROM {$journal}.`{$table}`", index: 0);
        }
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        try {
            $empty = Hilos::$db->changeLogTables->sectionOverview();
            $tables = Hilos::$db->changeLogTables->sectionTables();
            $before = array_column($tables->toArray(), null, 'name');
            $this->assertSame(0, $empty->journalEntries);
            $this->assertNull($empty->oldestAt);
            $this->assertNull(Hilos::$db->changeLogEntries->oldestCreatedAt());
            $this->assertNull(Hilos::$db->changeLogTables->sectionIdByName('hilos_user'));
            $this->assertSame(0, $before['hilos_user']->changesLast24h);
            $this->assertNull($before['hilos_user']->lastChangeAt);
            $this->assertSame(0, $before['hilos_collections_metadata_probe']->changesLast24h);
            $this->assertNull($before['hilos_collections_metadata_probe']->lastChangeAt);
            $this->assertNull($before['event']->changesLast24h);
            $this->assertNull($before['event']->lastChangeAt);
            $this->assertSame('framework', $before['hilos_user']->owner->value);
            $this->assertSame('framework', $before['hilos_moderation_rule']->owner->value);
            $this->assertTrue($before['hilos_moderation_rule']->journaled);
            $this->assertSame(['record_key' => 1, 'value' => 2], $before['hilos_moderation_rule']->modeCounts);
            $live = EntitySchemaAudit::liveTables(0);
            $this->assertGreaterThan(50, count($live));
            $this->assertSame($live, array_keys($before));
            $this->assertSame(range(0, count($live) - 1), array_keys($tables->toArray()));
            $this->assertSame(count($live), $empty->liveTables);
            $expectedJournaled = array_values(array_intersect($live, array_map(
                static fn (string $entity): string => $entity::_table, JournaledTables::mounted(),
            )));
            $this->assertSame($expectedJournaled, $empty->journaledTables);
            $this->assertNotContains('hilos_collections_metadata_dropped', $empty->journaledTables);

            $receiptId = JournalReceiptScope::run(JournalReceiptData::cli('metadata.fresh', 'metadata-test'), function (): int {
                $id = JournalReceiptScope::currentId();
                $emptyEntries = Hilos::$db->changeLogEntries->receiptEntries($id, null, 50);
                $this->assertTrue($emptyEntries->isEmpty());
                for ($i = 0; $i < 55; $i++) {
                    Hilos::$db->users->actions->createWithName('Metadata fresh person ' . $i);
                }
                $this->assertCount(50, Hilos::$db->changeLogEntries->receiptEntries($id, null, 50));
                $this->assertTrue($emptyEntries->isEmpty());
                return $id;
            });
            $after = Hilos::$db->changeLogTables->sectionOverview();
            $fresh = array_column(Hilos::$db->changeLogTables->sectionTables()->toArray(), null, 'name');
            $this->assertSame(55, $after->journalEntries);
            $this->assertSame(55, $fresh['hilos_user']->changesLast24h);
            $this->assertNotNull($fresh['hilos_user']->lastChangeAt);
            $this->assertIsInt($after->oldestAt);
            $this->assertEquals($after->oldestAt, Hilos::$db->changeLogEntries->oldestCreatedAt());
            $this->assertSame(0, $empty->journalEntries);
            $this->assertNull($empty->oldestAt);
            $this->assertSame(0, $before['hilos_user']->changesLast24h);
            $this->assertNull($before['hilos_user']->lastChangeAt);
            $entry = Hilos::$db->changeLogEntries->receiptEntries($receiptId, null, 1)->first();
            $tableId = Hilos::$db->changeLogTables->sectionIdByName('hilos_user');
            $this->assertSame('hilos_user', Hilos::$db->changeLogTables[$tableId]->name);
            $this->assertEquals($entry, Hilos::$db->changeLogEntries->sectionEntry($entry->id));
            foreach ([Hilos::$db->changeLogEntries, Hilos::$db->changeLogTables] as $collection) {
                $this->assertSame([], new ReflectionProperty(Objects::class, 'objects')->getValue($collection->getObjectCollection()));
            }
            $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
        } finally {
            Database::useConnection(0);
        }
    }

    /** Oldest follows journal id, activity follows MAX time, and the recent count excludes old rows. */
    public function testOldestUsesIdOrderAndPreservesUtcMicroseconds(): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql("DELETE FROM {$journal}.`hilos_change_log`", index: 0);
        $tableId = Hilos::$db->changeLogTables->sectionIdByName('hilos_user');
        if ($tableId === null) {
            Database::sql("INSERT INTO {$journal}.`hilos_change_log_table` (`name`) VALUES (?)", ['hilos_user'], index: 0);
            $tableId = Database::lastInsertId(0);
        }
        foreach ([1012615322123, 978310861654] as $moment) {
            Database::sql("INSERT INTO {$journal}.`hilos_change_log`"
                . ' (`created_at`, `table_id`, `record_key`, `mutation_type`) VALUES (?, ?, ?, ?)',
                [$moment, $tableId, '[1]', 'create'], index: 0);
        }
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        try {
            $oldest = Hilos::$db->changeLogEntries->oldestCreatedAt();
            $this->assertSame(1012615322123, $oldest);
            $this->assertIsInt($oldest);
            $tables = array_column(Hilos::$db->changeLogTables->sectionTables()->toArray(), null, 'name');
            $this->assertEquals($oldest, $tables['hilos_user']->lastChangeAt);
            $this->assertSame(0, $tables['hilos_user']->changesLast24h);
            $this->assertEquals($oldest, Hilos::$db->changeLogTables->sectionOverview()->oldestAt);
            $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
        } finally {
            Database::useConnection(0);
        }
    }

    /** Live columns keep schema order, policy storage, and migration headers without trigger SQL bodies. */
    public function testTableDetailAndNoiseUseLiveMetadata(): void
    {
        $this->mountMetadataDeclarations();
        $schemas = LiveSchemaReader::read(0);
        $expectedNoise = [];
        foreach (JournaledTables::mounted() as $entity) {
            if (isset($schemas[$entity::_table])) {
                foreach ($entity::_journalNoise as $column => $reason) {
                    $expectedNoise[$entity::_table . '.' . $column] = ['table' => $entity::_table, 'column' => $column, 'reason' => $reason];
                }
            }
        }
        ksort($expectedNoise, SORT_STRING);
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        try {
            $noise = Hilos::$db->changeLogTables->sectionNoisyColumns();
            $this->assertSame(array_values($expectedNoise), array_map(get_object_vars(...), $noise->toArray()));
            $this->assertSame(range(0, count($noise) - 1), array_keys($noise->toArray()));
            $detail = Hilos::$db->changeLogTables->sectionTable('hilos_user');
            $this->assertSame(array_keys($schemas['hilos_user']->columns), array_column($detail->columns, 'name'));
            $columns = array_column($detail->columns, null, 'name');
            $this->assertSame(JournalColumnMode::RECORD_KEY, $columns['id']->mode);
            $this->assertNull($columns['id']->storage);
            $this->assertSame(JournalColumnMode::PERSONAL, $columns['name']->mode);
            $this->assertSame('fact', $columns['name']->storage);
            $this->assertSame(JournalColumnMode::NOISE, $columns['last_activity']->mode);
            $this->assertSame('ignored', $columns['last_activity']->storage);
            $this->assertNotEmpty($columns['last_activity']->noiseReason);
            $this->assertSame(['INSERT', 'UPDATE', 'DELETE'], array_column($detail->triggers, 'event'));
            foreach ($detail->triggers as $trigger) {
                $this->assertSame(JournalTriggerFiles::validFrom($trigger->name), $trigger->validFromMigration);
                $this->assertGreaterThan(0, $trigger->validFromMigration);
                $this->assertSame(
                    ['name', 'owner', 'timing', 'event', 'table', 'writes', 'validFromMigration'],
                    array_keys(get_object_vars($trigger)),
                );
            }
            $framework = Hilos::$db->changeLogTables->sectionTable('hilos_moderation_rule');
            $this->assertSame('framework', $framework->summary->owner->value);
            $this->assertSame('long', array_column($framework->columns, null, 'name')['rule']->storage);
            $this->assertSame('project', Hilos::$db->changeLogTables->sectionTable('bot')->summary->owner->value);
            $untracked = Hilos::$db->changeLogTables->sectionTable('event');
            $this->assertFalse($untracked->summary->journaled);
            $this->assertCount(1, $untracked->triggers);
            $this->assertSame('chat_bot_message_count_reset', $untracked->triggers[0]->name);
            $this->assertSame(ChangeLogTriggerOwner::CUSTOM, $untracked->triggers[0]->owner);
            $this->assertSame('AFTER', $untracked->triggers[0]->timing);
            $this->assertSame('INSERT', $untracked->triggers[0]->event);
            $this->assertSame('event', $untracked->triggers[0]->table);
            $this->assertSame(['bot' => ['message_count']], $untracked->triggers[0]->writes->writes);
            $this->assertSame([], $untracked->triggers[0]->writes->inserts);
            $this->assertSame([], $untracked->triggers[0]->writes->deletes);
            $this->assertSame(183, $untracked->triggers[0]->validFromMigration);
            foreach ($untracked->columns as $column) {
                $this->assertNull($column->mode);
                $this->assertNull($column->storage);
            }
            $triggerless = Hilos::$db->changeLogTables->sectionTable('hilos_session');
            $this->assertFalse($triggerless->summary->journaled);
            $this->assertSame([], $triggerless->triggers);
            foreach ($triggerless->columns as $column) {
                $this->assertNull($column->mode);
                $this->assertNull($column->storage);
            }
            $this->assertNull(Hilos::$db->changeLogTables->sectionTable('hilos_collections_metadata_dropped'));
            $this->assertNull(Hilos::$db->changeLogTables->sectionTable('unknown metadata table'));
            $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
        } finally {
            Database::useConnection(0);
        }
    }

    /** Declarations absent from the mounted set produce an empty dense snapshot; invalid live policy propagates. */
    public function testNoNoiseAndPolicyFailuresRestoreTheAmbientConnection(): void
    {
        $this->mountMetadataDeclarations();
        $context = Hilos::$db;
        $entities = $context->metadataEntities;
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        try {
            $context->metadataEntities = [];
            $this->assertTrue(Hilos::$db->changeLogTables->sectionNoisyColumns()->isEmpty());
            $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
            $context->metadataEntities = $entities;
            $context->metadataEntities['metadataProbe'] = CollectionsInvalidMetadataProbeEntity::class;
            foreach ([
                static fn (): ChangeLogReadCollection => Hilos::$db->changeLogTables->sectionNoisyColumns(),
                static fn (): ChangeLogReadCollection => Hilos::$db->changeLogTables->sectionTables(),
                static fn (): ?ChangeLogTableDetail => Hilos::$db->changeLogTables->sectionTable('hilos_collections_metadata_probe'),
            ] as $read) {
                try {
                    $read();
                    $this->fail('Invalid live metadata must propagate a policy failure');
                } catch (UnplacedJournalColumnException $failure) {
                    $this->assertStringContainsString('hilos_collections_metadata_probe.absent_column', $failure->getMessage());
                }
                $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
            }
        } finally {
            $context->metadataEntities = $entities;
            Database::useConnection(0);
        }
    }

    /** A formerly journaled name remains a fresh dictionary lookup while disappearing from live metadata. */
    public function testDroppedDictionaryNamesAndFreshNameLookups(): void
    {
        $this->mountMetadataDeclarations();
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $name = 'hilos_collections_metadata_dropped';
        $this->assertNull(Hilos::$db->changeLogTables->sectionIdByName($name));
        Database::sql("INSERT INTO {$journal}.`hilos_change_log_table` (`name`) VALUES (?)", [$name], index: 0);
        $id = Database::lastInsertId(0);
        $this->assertSame($id, Hilos::$db->changeLogTables->sectionIdByName($name));
        $this->assertSame($name, Hilos::$db->changeLogTables[$id]->name);
        $this->assertNotContains($name, array_column(Hilos::$db->changeLogTables->sectionTables()->toArray(), 'name'));
        $this->assertNotContains($name, Hilos::$db->changeLogTables->sectionOverview()->journaledTables);
        $this->assertNull(Hilos::$db->changeLogTables->sectionTable($name));
        Database::sql("DELETE FROM {$journal}.`hilos_change_log_table` WHERE `id` = ?", [$id], index: 0);
        $this->assertNull(Hilos::$db->changeLogTables->sectionIdByName($name));
    }

    /** Weight uses only the six physical journal tables and leaves the caller's connection selected. */
    public function testApproximateBytesMatchesItsSixMetadataTables(): void
    {
        foreach ([0, ChangeLogDatabase::CONNECTION_INDEX] as $index) {
            Database::useConnection($index);
            $expected = (int)Database::sql(
                'SELECT COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) AS bytes FROM information_schema.TABLES'
                . ' WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (?, ?, ?, ?, ?, ?)',
                array_merge([ChangeLogDatabase::configuredName()], self::JOURNAL_TABLES),
                index: ChangeLogDatabase::CONNECTION_INDEX,
            )->field('bytes');
            $this->assertSame($expected, ChangeLogDatabase::approximateBytes());
            $other = (int)Database::sql(
                'SELECT DATA_LENGTH + INDEX_LENGTH AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                [ChangeLogDatabase::configuredName(), 'hilos_collections_unrelated_bytes'],
                index: ChangeLogDatabase::CONNECTION_INDEX,
            )->field('bytes');
            $this->assertGreaterThan(0, $other);
            $batch = (int)Database::sql(
                'SELECT DATA_LENGTH + INDEX_LENGTH AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                [ChangeLogDatabase::configuredName(), ChangeLogBatch::_table],
                index: ChangeLogDatabase::CONNECTION_INDEX,
            )->field('bytes');
            $this->assertGreaterThan(0, $batch);
            $returnChunk = (int)Database::sql(
                'SELECT DATA_LENGTH + INDEX_LENGTH AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                [ChangeLogDatabase::configuredName(), ChangeLogArchiveTablesWithoutEntity::RETURN_CHUNK_TABLE],
                index: ChangeLogDatabase::CONNECTION_INDEX,
            )->field('bytes');
            $this->assertGreaterThan(0, $returnChunk);
            $all = (int)Database::sql(
                'SELECT SUM(DATA_LENGTH + INDEX_LENGTH) AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?',
                [ChangeLogDatabase::configuredName()], index: ChangeLogDatabase::CONNECTION_INDEX,
            )->field('bytes');
            $this->assertSame($expected + $other + $batch + $returnChunk, $all);
            $this->assertSame($index, Database::getCurrentIndex());
        }
    }

    /** Catalog and detail reads refuse real SQL failures instead of manufacturing empty success. */
    public function testTableSqlFailuresPreserveTheAmbientConnection(): void
    {
        $original = Hilos::$db->changeLogTables->getObjectCollection();
        Hilos::$db->changeLogTables->setObjectCollection(MissingSectionTableObjects::initDB(Objects::LAZY_STRATEGY_KEY));
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        try {
            foreach ([
                static fn (): ChangeLogReadCollection => Hilos::$db->changeLogTables->sectionTables(),
                static fn (): ?ChangeLogTableDetail => Hilos::$db->changeLogTables->sectionTable('hilos_user'),
                static fn (): ?int => Hilos::$db->changeLogTables->sectionIdByName('hilos_user'),
            ] as $read) {
                try {
                    $read();
                    $this->fail('A table read must propagate SQL failure');
                } catch (TableNotFoundException $failure) {
                    $this->assertStringContainsString('hilos_missing_section_table', $failure->getMessage());
                }
                $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
            }
        } finally {
            Hilos::$db->changeLogTables->setObjectCollection($original);
            Database::useConnection(0);
        }
    }

    /** A fresh bounded read sees trigger inserts after an earlier empty window and a missing key. */
    public function testTriggerWritesAppearWithoutJournalSync(): void
    {
        $query = new TableQueryDTO(limit: 3, sort: TableSortOrderDTO::of(new TableSortDTO('id', TableConstants::ORDER_DESC)));
        $before = Hilos::$db->changeLogEntries->queryPageItems($query);
        $count = count(Hilos::$db->changeLogEntries);
        Database::sql('SELECT AUTO_INCREMENT AS `next_id` FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [ChangeLogDatabase::configuredName(), 'hilos_change_log']);
        $nextId = (int)Database::field('next_id');
        $this->assertArrayNotHasKey($nextId, Hilos::$db->changeLogEntries);
        $this->assertNull(Hilos::$db->changeLogEntries[$nextId] ?? null);

        $person = Hilos::$db->users->actions->createWithName('Facade trigger fixture');
        $this->assertArrayHasKey($nextId, Hilos::$db->changeLogEntries);
        $entry = Hilos::$db->changeLogEntries[$nextId];
        $this->assertSame('[' . $person->id . ']', $entry->record_key);
        $this->assertNull($entry->receipt_id);
        $this->assertSame($count + 1, count(Hilos::$db->changeLogEntries));
        $after = Hilos::$db->changeLogEntries->queryPageItems($query);
        $this->assertSame($nextId, $after[TableConstants::RESULT_KEY_ROWS][0]->id);
        $this->assertNotContains($nextId, array_map(static fn ($row): int => $row->id, $before[TableConstants::RESULT_KEY_ROWS]));
        $this->assertSame($before[TableConstants::RESULT_KEY_TOTAL_COUNT] + 1, $after[TableConstants::RESULT_KEY_TOTAL_COUNT]);
        $this->assertSame($count, $before[TableConstants::RESULT_KEY_TOTAL_COUNT]);

        $table = Hilos::$db->changeLogTables[$entry->table_id];
        $this->assertSame('hilos_user', $table->name);
        $this->assertSame((string)$entry->id, $entry->getIdString());
        // The trigger emits no journal frame; all these reads used the mounted collection directly.
        $this->assertSame([], new ReflectionProperty(Objects::class, 'objects')->getValue(
            Hilos::$db->changeLogEntries->getObjectCollection(),
        ));
    }

    /** A repeated key/page returns new snapshots, while an already handed-out item keeps its fields. */
    public function testReceiptMissUpdateDeleteAndRepeatedPageAreFresh(): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql('SELECT AUTO_INCREMENT AS `next_id` FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [ChangeLogDatabase::configuredName(), 'hilos_change_log_receipt']);
        $missingReceiptId = (int)Database::field('next_id');
        $this->assertArrayNotHasKey($missingReceiptId, Hilos::$db->changeLogReceipts);
        $receiptId = JournalReceiptScope::run(
            JournalReceiptData::web(12, 13, 14, 'facade.receipt', 'fixture-agent'),
            static function (): ?int {
                Hilos::$db->users->actions->createWithName('Receipt trigger fixture');
                return JournalReceiptScope::currentId();
            },
        );
        $this->assertSame($missingReceiptId, $receiptId);
        $this->assertArrayHasKey($receiptId, Hilos::$db->changeLogReceipts);
        $query = new TableQueryDTO(limit: 10, search: 'facade.receipt', searchableFields: ['action' => 'action']);
        $first = Hilos::$db->changeLogReceipts->queryPageItems($query)[TableConstants::RESULT_KEY_ROWS][0];
        $keySnapshot = Hilos::$db->changeLogReceipts[$receiptId];
        Database::sql("UPDATE {$journal}.`hilos_change_log_receipt` SET `agent` = ?, `open_handovers` = 7 WHERE `id` = ?",
            ['changed-agent', $receiptId]);
        $second = Hilos::$db->changeLogReceipts->queryPageItems($query)[TableConstants::RESULT_KEY_ROWS][0];
        $this->assertSame($receiptId, $second->id);
        $this->assertSame('changed-agent', $second->agent);
        $this->assertSame(7, Hilos::$db->changeLogReceipts[$receiptId]->open_handovers);
        $this->assertNotSame($first, $second);
        $this->assertSame('fixture-agent', $first->agent);
        $this->assertSame('fixture-agent', $keySnapshot->agent);
        $this->assertSame(0, $first->open_handovers);

        Database::sql("DELETE FROM {$journal}.`hilos_change_log_receipt` WHERE `id` = ?", [$receiptId]);
        $this->assertArrayNotHasKey($receiptId, Hilos::$db->changeLogReceipts);
        $this->assertNull(Hilos::$db->changeLogReceipts[$receiptId] ?? null);
        $this->assertSame([], Hilos::$db->changeLogReceipts->queryPageItems($query)[TableConstants::RESULT_KEY_ROWS]);
        $this->expectException(ItemNotFoundException::class);
        Hilos::$db->changeLogReceipts[$receiptId];
    }

    /** All six mounted chains preserve exact bytes, nulls, booleans and epoch milliseconds, without row/page retention or N+1. */
    public function testRoundTripAndManyWindowsDoNotCacheOrReloadEachRow(): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $at = 1792499696123;
        $hash = "\0\xff" . str_repeat("\x80a", 15);
        Database::sql("INSERT INTO {$journal}.`hilos_change_log_table` (`name`) VALUES ('facade_fixture')");
        $tableId = Database::lastInsertId();
        Database::sql("INSERT INTO {$journal}.`hilos_change_log_field` (`table_id`, `name`) VALUES (?, 'fixture_field')", [$tableId]);
        $fieldId = Database::lastInsertId();
        Database::sql("INSERT INTO {$journal}.`hilos_change_log_receipt` (`created_at`, `channel`, `action`) VALUES (?, 'cli', 'roundtrip')", [$at]);
        $receiptId = Database::lastInsertId();
        Database::sql("INSERT INTO {$journal}.`hilos_change_log`"
            . ' (`created_at`, `receipt_id`, `table_id`, `record_key`, `record_key_hash`, `mutation_type`)'
            . " VALUES (?, ?, ?, '[123]', ?, 'update')", [$at, $receiptId, $tableId, $hash]);
        $entryId = Database::lastInsertId();
        Database::sql("INSERT INTO {$journal}.`hilos_change_log_change`"
            . ' (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)'
            . " VALUES (?, ?, ?, 'long', 0, 1, NULL, 'inline bytes')", [$at, $entryId, $fieldId]);
        $changeId = Database::lastInsertId();
        $longValue = str_repeat('Long UTF-8 value Я ', 1000);
        Database::sql("INSERT INTO {$journal}.`hilos_change_log_value` (`created_at`, `change_id`, `old_value`, `new_value`)"
            . ' VALUES (?, ?, NULL, ?)', [$at, $changeId, $longValue]);
        $valueId = Database::lastInsertId();
        for ($i = 0; $i < 30; $i++) {
            Database::sql("INSERT INTO {$journal}.`hilos_change_log_receipt` (`created_at`, `channel`, `action`)"
                . " VALUES (?, 'cli', 'roundtrip')", [$at]);
        }
        // Ambient connection 1 must not redirect any of the facade's reads away from its Entity binding.
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        try {
            $this->assertSame('facade_fixture', Hilos::$db->changeLogTables[$tableId]->name);
            $this->assertSame($tableId, Hilos::$db->changeLogFields[$fieldId]->table_id);
            $this->assertSame('fixture_field', Hilos::$db->changeLogFields[$fieldId]->name);
            $this->assertSame($at, Hilos::$db->changeLogReceipts[$receiptId]->created_at);
            $this->assertNull(Hilos::$db->changeLogReceipts[$receiptId]->actor_user_id);
            $this->assertNull(Hilos::$db->changeLogReceipts[$receiptId]->subject_user_id);
            $this->assertNull(Hilos::$db->changeLogReceipts[$receiptId]->session_id);
            $this->assertNull(Hilos::$db->changeLogReceipts[$receiptId]->agent);
            $this->assertNull(Hilos::$db->changeLogReceipts[$receiptId]->source);
            $this->assertSame($hash, Hilos::$db->changeLogEntries[$entryId]->record_key_hash);
            $this->assertSame($at, Hilos::$db->changeLogEntries[$entryId]->created_at);
            $entrySnapshot = Hilos::$db->changeLogEntries[$entryId];
            Database::sql("UPDATE {$journal}.`hilos_change_log` SET `record_key_hash` = NULL WHERE `id` = ?", [$entryId], index: 0);
            $this->assertNull(Hilos::$db->changeLogEntries[$entryId]->record_key_hash);
            $this->assertSame($hash, $entrySnapshot->record_key_hash);
            $this->assertSame($at, Hilos::$db->changeLogChanges[$changeId]->created_at);
            $this->assertFalse(Hilos::$db->changeLogChanges[$changeId]->old_present);
            $this->assertTrue(Hilos::$db->changeLogChanges[$changeId]->new_present);
            $this->assertNull(Hilos::$db->changeLogChanges[$changeId]->old_value);
            $this->assertSame('inline bytes', Hilos::$db->changeLogChanges[$changeId]->new_value);
            $this->assertSame($at, Hilos::$db->changeLogValues[$valueId]->created_at);
            $this->assertSame($longValue, Hilos::$db->changeLogValues[$valueId]->new_value);
            $this->assertNull(Hilos::$db->changeLogValues[$valueId]->old_value);
            foreach ([
                HilosDbContext::changeLogTables => $tableId, HilosDbContext::changeLogFields => $fieldId,
                HilosDbContext::changeLogReceipts => $receiptId, HilosDbContext::changeLogEntries => $entryId,
                HilosDbContext::changeLogChanges => $changeId, HilosDbContext::changeLogValues => $valueId,
            ] as $key => $id) {
                $collection = Hilos::$db->{$key};
                $this->assertSame((string)$id, $collection[$id]->getIdString());
                $beforeLookup = self::selectCount();
                $collection[$id];
                // Each statement has a SQL-mode SELECT from the rollback guard; the trailing counter has one too.
                $this->assertSame(3, self::selectCount() - $beforeLookup, $key . ' one key lookup plus guard probes');
                $beforeSmall = self::selectCount();
                $collection->queryPageItems(new TableQueryDTO(limit: 1));
                $smallQueries = self::selectCount() - $beforeSmall;
                $beforeLarge = self::selectCount();
                $page = $collection->queryPageItems(new TableQueryDTO(limit: 30));
                $this->assertSame($smallQueries, self::selectCount() - $beforeLarge, $key . ' page has no N+1');
                $this->assertSame(5, $smallQueries, $key . ' count plus bounded SELECT and guard probes');
                $this->assertNotEmpty($page[TableConstants::RESULT_KEY_ROWS]);
                for ($window = 0; $window < 40; $window++) {
                    $windowQuery = new TableQueryDTO(limit: 3, pageIndex: $window % 10);
                    $snapshot = $collection->queryPageItems($windowQuery)[TableConstants::RESULT_KEY_ROWS];
                    if ($key === HilosDbContext::changeLogReceipts && $snapshot !== []) {
                        Database::sql("UPDATE {$journal}.`hilos_change_log_receipt` SET `open_handovers` = ? WHERE `id` = ?",
                            [$window + 1, $snapshot[0]->id], index: 0);
                        $fresh = $collection->queryPageItems($windowQuery)[TableConstants::RESULT_KEY_ROWS][0];
                        $this->assertSame($snapshot[0]->id, $fresh->id);
                        $this->assertSame($window + 1, $fresh->open_handovers);
                        $this->assertNotSame($snapshot[0], $fresh);
                    }
                    $this->assertSame([], new ReflectionProperty(DbCollection::class, 'items')->getValue($collection), $key);
                    $this->assertSame([], new ReflectionProperty(Objects::class, 'objects')->getValue($collection->getObjectCollection()), $key);
                    $this->assertFalse(new ReflectionProperty(Objects::class, '_allLoaded')->getValue($collection->getObjectCollection()), $key);
                }
            }
        } finally {
            Database::useConnection(0);
        }
        $this->expectException(UnboundedCollectionReadException::class);
        Hilos::$db->changeLogEntries->queryPageItems(new TableQueryDTO());
    }

    /** Scalar projections follow SQL rename/delete without changing warmed items or earlier snapshots. */
    public function testUserNamesAreFreshWithoutChangingTheItemCacheOrAmbientConnection(): void
    {
        $renamed = Hilos::$db->users->actions->createWithName('Projection original name');
        $deleted = Hilos::$db->users->actions->createWithName('Projection deleted name');
        $renamed = Hilos::$db->users[$renamed->id];
        $deleted = Hilos::$db->users[$deleted->id];
        $binding = Hilos::$db->users->getObjectCollection()->getDatabase();
        $table = $binding->getSqlTableName(Hilos::$db->users->getObjectCollection()->getTableName());
        $cachedObjects = new ReflectionProperty(Objects::class, 'objects')->getValue(Hilos::$db->users->getObjectCollection());

        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        try {
            Database::sql("SELECT -77 AS `id`, 'Wrong connection' AS `name`");
            $beforeEmpty = self::selectCount();
            $this->assertSame([], Hilos::$db->users->namesByIds([]));
            // Only the trailing counter's rollback-guard probe is a SELECT.
            $this->assertSame(1, self::selectCount() - $beforeEmpty);
            $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());

            $before = Hilos::$db->users->namesByIds([$renamed->id, $deleted->id, PHP_INT_MAX, $renamed->id]);
            $this->assertEquals([
                $renamed->id => 'Projection original name',
                $deleted->id => 'Projection deleted name',
            ], $before);
            $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());

            Database::sql("UPDATE {$table} SET `name` = ? WHERE `id` = ?",
                ["Projection renamed !%_ O'Neil", $renamed->id], index: $binding->connectionIndex);
            Database::sql("DELETE FROM {$table} WHERE `id` = ?", [$deleted->id], index: $binding->connectionIndex);
            $this->assertSame([
                $renamed->id => "Projection renamed !%_ O'Neil",
            ], Hilos::$db->users->namesByIds([$renamed->id, $deleted->id, PHP_INT_MAX]));
            $this->assertSame([], Hilos::$db->users->namesByIds([$deleted->id, PHP_INT_MAX]));
            $this->assertSame([$renamed->id], Hilos::$db->users->idsMatchingName("renamed !%_ O'Neil"));
            $this->assertSame([], Hilos::$db->users->idsMatchingName('Projection original name'));
            $this->assertSame([], Hilos::$db->users->idsMatchingName('Projection deleted name'));
            $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());

            $this->assertEquals([
                $renamed->id => 'Projection original name',
                $deleted->id => 'Projection deleted name',
            ], $before);
            $this->assertSame($renamed, Hilos::$db->users[$renamed->id]);
            $this->assertSame($deleted, Hilos::$db->users[$deleted->id]);
            $this->assertSame('Projection original name', Hilos::$db->users[$renamed->id]->name);
            $this->assertSame('Projection deleted name', Hilos::$db->users[$deleted->id]->name);
            $this->assertSame($cachedObjects,
                new ReflectionProperty(Objects::class, 'objects')->getValue(Hilos::$db->users->getObjectCollection()));
        } finally {
            Database::useConnection(0);
        }
    }

    /** LIKE operators remain literal while case and accent matching retain the name column's SQL collation. */
    public function testUserNameSearchPreservesLiteralCharactersAndSqlCollation(): void
    {
        $bang = Hilos::$db->users->actions->createWithName('Projection ! mark')->id;
        $percent = Hilos::$db->users->actions->createWithName('Projection % mark')->id;
        $underscore = Hilos::$db->users->actions->createWithName('Projection _ mark')->id;
        $combined = Hilos::$db->users->actions->createWithName('Projection !%_ mark')->id;
        $accent = Hilos::$db->users->actions->createWithName('Projection Élodie')->id;
        $backslash = Hilos::$db->users->actions->createWithName('Projection \\ mark')->id;
        Hilos::$db->users->actions->createWithName('Projection X mark');

        $this->assertEqualsCanonicalizing([$bang, $combined], Hilos::$db->users->idsMatchingName('!'));
        $this->assertEqualsCanonicalizing([$percent, $combined], Hilos::$db->users->idsMatchingName('%'));
        $this->assertEqualsCanonicalizing([$underscore, $combined], Hilos::$db->users->idsMatchingName('_'));
        $this->assertSame([$combined], Hilos::$db->users->idsMatchingName('!%_'));
        $this->assertSame([$accent], Hilos::$db->users->idsMatchingName('projection eLODIE'));
        $this->assertSame([$backslash], Hilos::$db->users->idsMatchingName('\\'));
        $this->assertSame([], Hilos::$db->users->idsMatchingName("' OR 1=1 --"));
        $this->assertSame([], Hilos::$db->users->idsMatchingName('Projection missing'));
    }

    /** Search includes every match beyond the table count ceiling and never hydrates the matching users. */
    public function testUserNameSearchDoesNotTruncateOrHydrateMatches(): void
    {
        $binding = Hilos::$db->users->getObjectCollection()->getDatabase();
        $table = $binding->getSqlTableName(Hilos::$db->users->getObjectCollection()->getTableName());
        $this->assertSame([], Hilos::$db->users->idsMatchingName('Unbounded projection person '));
        $ids = [];
        for ($i = 0; $i <= TableConstants::COUNT_CEILING; $i++) {
            Database::sql("INSERT INTO {$table} (`name`) VALUES (?)", ['Unbounded projection person ' . $i],
                index: $binding->connectionIndex);
            $ids[] = Database::lastInsertId($binding->connectionIndex);
        }
        $this->assertCount(501, $ids);
        $this->assertSame([], new ReflectionProperty(Objects::class, 'objects')->getValue(Hilos::$db->users->getObjectCollection()));
        $beforeSearch = self::selectCount();
        $this->assertEqualsCanonicalizing($ids, Hilos::$db->users->idsMatchingName('Unbounded projection person '));
        $this->assertSame(3, self::selectCount() - $beforeSearch, 'One id projection, with rollback-guard probes');
        $beforeNames = self::selectCount();
        $this->assertEquals([
            $ids[0] => 'Unbounded projection person 0',
            $ids[250] => 'Unbounded projection person 250',
            $ids[500] => 'Unbounded projection person 500',
        ], Hilos::$db->users->namesByIds([$ids[0], $ids[250], $ids[500]]));
        $this->assertSame(3, self::selectCount() - $beforeNames, 'One batch projection, with rollback-guard probes');
        $this->assertSame([], new ReflectionProperty(Objects::class, 'objects')->getValue(Hilos::$db->users->getObjectCollection()));
    }

    /** Real SQL refusals from both inherited reads leave the foreign ambient connection selected. */
    public function testUserProjectionSqlFailuresPreserveTheAmbientConnection(): void
    {
        $originalUsers = Hilos::$db->users->getObjectCollection();
        Hilos::$db->users->setObjectCollection(MissingUserProjectionObjects::initDB(Objects::LAZY_STRATEGY_KEY));
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        try {
            foreach ([
                static fn (): array => Hilos::$db->users->namesByIds([1]),
                static fn (): array => Hilos::$db->users->idsMatchingName('anything'),
            ] as $read) {
                try {
                    $read();
                    $this->fail('The projection must propagate its SQL failure');
                } catch (TableNotFoundException $failure) {
                    $this->assertStringContainsString('hilos_missing_users_projection', $failure->getMessage());
                }
                $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
            }
        } finally {
            Hilos::$db->users->setObjectCollection($originalUsers);
            Database::useConnection(0);
        }
    }

    /** Section snapshots observe trigger inserts without sync and never acquire later membership or values. */
    public function testSectionEntriesSeeNewTriggerRowsWithoutChangingEarlierSnapshots(): void
    {
        JournalReceiptScope::run(
            JournalReceiptData::web(12, 13, 14, 'section.fresh', 'fixture-agent'),
            function (): void {
                $receiptId = JournalReceiptScope::currentId();
                $this->assertNotNull($receiptId);
                $empty = Hilos::$db->changeLogEntries->receiptEntries($receiptId, null, 50);
                $this->assertTrue($empty->isEmpty());
                $nextId = (int)Database::sql(
                    'SELECT AUTO_INCREMENT AS `next_id` FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                    [ChangeLogDatabase::configuredName(), 'hilos_change_log'], index: 0,
                )->field('next_id');
                $missing = Hilos::$db->changeLogEntries->sectionEntriesByIds([$nextId], true);
                $this->assertTrue($missing->isEmpty());
                $this->assertNull(Hilos::$db->changeLogEntries->sectionEntry($nextId));
                $this->assertTrue(Hilos::$db->changeLogEntries->sectionEntriesByIds([], false)->isEmpty());

                $personId = Hilos::$db->users->actions->createWithName('Section fresh person')->id;
                Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
                try {
                    Database::sql("SELECT -77 AS `id`, 'Wrong connection result' AS `name`");
                    $entry = Hilos::$db->changeLogEntries->sectionEntry($nextId);
                    $this->assertNotNull($entry);
                    $this->assertSame($nextId, $entry->id);
                    $this->assertSame($receiptId, $entry->receiptId);
                    $this->assertSame('hilos_user', $entry->table);
                    $this->assertSame([$personId], $entry->recordKey);
                    $this->assertSame('create', $entry->mutation);
                    $this->assertSame([], $entry->changes);
                    $this->assertIsInt($entry->createdAt);
                    $row = Database::sql('SELECT `created_at` FROM '
                        . ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName()) . '.`hilos_change_log` WHERE `id` = ?',
                        [$nextId], index: 0)->row();
                    $this->assertSame((int)$row['created_at'], $entry->createdAt);
                    $first = Hilos::$db->changeLogEntries->receiptEntries($receiptId, null, 50);
                    $this->assertSame([0], array_keys($first->toArray()));
                    $this->assertEquals($entry, $first->first());
                    $map = Hilos::$db->changeLogEntries->sectionEntriesByIds([$nextId, PHP_INT_MAX, $nextId], true);
                    $this->assertSame([$nextId], array_keys($map->toArray()));
                    $this->assertEquals($entry, $map->get($nextId));
                    $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
                } finally {
                    Database::useConnection(0);
                }

                Hilos::$db->users->actions->createWithName('Section later person');
                $this->assertCount(2, Hilos::$db->changeLogEntries->receiptEntries($receiptId, null, 50));
                $this->assertCount(1, $first);
                $this->assertTrue($empty->isEmpty());
                $this->assertTrue($missing->isEmpty());
                $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
                Database::sql("UPDATE {$journal}.`hilos_change_log` SET `record_key` = '[redacted]' WHERE `id` = ?", [$nextId], index: 0);
                $this->assertNull(Hilos::$db->changeLogEntries->sectionEntry($nextId)->recordKey);
                $this->assertSame([$personId], $entry->recordKey);
                $this->assertSame([$personId], $first->first()->recordKey);
                $this->assertSame([], new ReflectionProperty(Objects::class, 'objects')->getValue(
                    Hilos::$db->changeLogEntries->getObjectCollection(),
                ));
            },
        );
    }

    /** Receipt portions retain complete time/id ordering, enforce cursor ownership, and cap only the window. */
    public function testSectionReceiptPortionsAndFiniteIdBatches(): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $receiptId = self::receiptWithPeople(55);
        $ids = array_map(static fn(array $row): int => (int)$row['id'], Database::sql(
            "SELECT `id` FROM {$journal}.`hilos_change_log` WHERE `receipt_id` = ? ORDER BY `id`", [$receiptId], index: 0,
        )->rows());
        $this->assertCount(55, $ids);
        Database::sql("UPDATE {$journal}.`hilos_change_log` SET `created_at` = 1792499696123 WHERE `receipt_id` = ?",
            [$receiptId], index: 0);
        Database::sql("UPDATE {$journal}.`hilos_change_log` SET `created_at` = 1792499695999 WHERE `id` = ?",
            [$ids[54]], index: 0);
        $expectedOrder = [$ids[54], ...array_slice($ids, 0, 54)];

        $first = Hilos::$db->changeLogEntries->receiptEntries($receiptId, null, 999);
        $this->assertCount(50, $first);
        $this->assertSame(range(0, 49), array_keys($first->toArray()));
        $this->assertSame(array_slice($expectedOrder, 0, 50), array_column($first->toArray(), 'id'));
        $this->assertSame(1792499695999, $first->first()->createdAt);
        $this->assertSame(1792499696123, $first->last()->createdAt);
        $next = Hilos::$db->changeLogEntries->receiptEntries($receiptId, $first->last()->id, 50);
        $this->assertCount(5, $next);
        $this->assertSame(range(0, 4), array_keys($next->toArray()));
        $this->assertSame(array_slice($expectedOrder, 50), array_column($next->toArray(), 'id'));
        $this->assertTrue(Hilos::$db->changeLogEntries->receiptEntries($receiptId, $next->last()->id, 50)->isEmpty());
        $this->assertSame([$expectedOrder[1]], array_column(
            Hilos::$db->changeLogEntries->receiptEntries($receiptId, $first->first()->id, 1)->toArray(), 'id',
        ));
        foreach ([0, -1] as $limit) {
            $this->assertTrue(Hilos::$db->changeLogEntries->receiptEntries($receiptId, null, $limit)->isEmpty());
        }
        $this->assertTrue(Hilos::$db->changeLogEntries->receiptEntries($receiptId, PHP_INT_MAX, 50)->isEmpty());
        $this->assertTrue(Hilos::$db->changeLogEntries->receiptEntries(PHP_INT_MAX, null, 50)->isEmpty());

        $singleReceipt = self::receiptWithPeople(1);
        $single = Hilos::$db->changeLogEntries->receiptEntries($singleReceipt, null, 50);
        $this->assertCount(1, $single);
        $this->assertTrue(Hilos::$db->changeLogEntries->receiptEntries($singleReceipt, $single->last()->id, 50)->isEmpty());
        $this->assertTrue(Hilos::$db->changeLogEntries->receiptEntries($receiptId, $single->first()->id, 50)->isEmpty());
        $this->assertTrue(Hilos::$db->changeLogEntries->receiptEntries($singleReceipt, $first->first()->id, 50)->isEmpty());
        $exactReceipt = self::receiptWithPeople(50);
        $exact = Hilos::$db->changeLogEntries->receiptEntries($exactReceipt, null, 50);
        $this->assertCount(50, $exact);
        $this->assertTrue(Hilos::$db->changeLogEntries->receiptEntries($exactReceipt, $exact->last()->id, 50)->isEmpty());

        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        try {
            $before = self::selectCount();
            $map = Hilos::$db->changeLogEntries->sectionEntriesByIds([...array_reverse($ids), $ids[0], PHP_INT_MAX], false);
            $this->assertSame(11, self::selectCount() - $before, 'One archive map and two bounded batches with two reads each, with guard probes');
            $this->assertCount(55, $map);
            $this->assertEqualsCanonicalizing($ids, array_keys($map->toArray()));
            $this->assertNull($map->get(PHP_INT_MAX));
            foreach ($map as $id => $entry) {
                $this->assertSame($id, $entry->id);
                $this->assertSame($receiptId, $entry->receiptId);
                $this->assertSame('create', $entry->mutation);
                $this->assertSame([], $entry->changes);
            }
            $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
        } finally {
            Database::useConnection(0);
        }
    }

    /** Full detail distinguishes long/inline/fact and absent/NULL/empty sides, without truncating fields. */
    public function testSectionEntryPreservesAllFieldValuesAndCompositeJoinKeys(): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $receiptId = self::receiptWithPeople(1);
        $source = Database::sql("SELECT `id`, `created_at`, `table_id` FROM {$journal}.`hilos_change_log` WHERE `receipt_id` = ?",
            [$receiptId], index: 0)->row();
        $entryId = (int)$source['id'];
        $at = $source['created_at'];
        $tableId = (int)$source['table_id'];
        $oldLong = str_repeat('Before Я ', 1000);
        $newLong = str_repeat('After Ж ', 1000);
        $expected = [
            ['section_null_empty', 'inline', true, true, null, '', false, 'Inline-MiXeD'],
            ['section_absent_null', 'inline', false, true, null, null, false, null],
            ['section_deleted_empty', 'inline', true, false, '', null, false, null],
            ['section_fact', 'fact', true, true, null, null, false, 'FaCt-MiXeD'],
            ['section_long', 'long', true, true, $oldLong, $newLong, false, 'LONG-MiXeD'],
            ['section_long_null_empty', 'long', true, true, null, '', false, null],
            ['section_long_absent', 'long', false, true, null, null, false, null],
        ];
        for ($i = 0; $i < 60; $i++) {
            $expected[] = ['section_extra_' . $i, 'inline', true, true, 'old ' . $i, 'new ' . $i, false, null];
        }
        foreach ($expected as [$name, $kind, $oldPresent, $newPresent, $oldValue, $newValue, , $customTriggerName]) {
            Database::sql("INSERT INTO {$journal}.`hilos_change_log_field` (`table_id`, `name`) VALUES (?, ?)", [$tableId, $name], index: 0);
            $fieldId = Database::lastInsertId(0);
            Database::sql("INSERT INTO {$journal}.`hilos_change_log_change`"
                . ' (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$at, $entryId, $fieldId, $kind, (int)$oldPresent, (int)$newPresent,
                    $kind === 'long' ? 'inline decoy old' : $oldValue, $kind === 'long' ? 'inline decoy new' : $newValue,
                    $customTriggerName], index: 0);
            $changeId = Database::lastInsertId(0);
            if ($kind === 'long') {
                Database::sql("INSERT INTO {$journal}.`hilos_change_log_value` (`created_at`, `change_id`, `old_value`, `new_value`)"
                    . ' VALUES (?, ?, ?, ?)', [$at, $changeId, $oldValue, $newValue], index: 0);
                Database::sql("INSERT INTO {$journal}.`hilos_change_log_value` (`created_at`, `change_id`, `old_value`, `new_value`)"
                    . " VALUES (1792371600000, ?, 'wrong old time', 'wrong new time')", [$changeId], index: 0);
            }
        }
        Database::sql("INSERT INTO {$journal}.`hilos_change_log_change`"
            . ' (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)'
            . " VALUES (1792371600000, ?, ?, 'inline', 1, 1, 'wrong old entry time', 'wrong new entry time')",
            [$entryId, $fieldId], index: 0);

        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        try {
            $detail = Hilos::$db->changeLogEntries->sectionEntry($entryId);
            $this->assertNotNull($detail);
            $this->assertSame($receiptId, $detail->receiptId);
            $this->assertSame('hilos_user', $detail->table);
            $this->assertSame((int)$at, $detail->createdAt);
            $this->assertCount(67, $detail->changes);
            $summary = Hilos::$db->changeLogReceipts->sectionReceipt($receiptId);
            $this->assertSame(1, $summary->entryCount);
            $this->assertSame(67, $summary->touched[0]->single->changedFields);
            foreach ($detail->changes as $index => $change) {
                $this->assertSame($expected[$index], array_values(get_object_vars($change)));
            }
            $this->assertEquals($detail, Hilos::$db->changeLogEntries->sectionEntriesByIds([$entryId], true)->get($entryId));
            $this->assertEquals($detail, Hilos::$db->changeLogEntries->receiptEntries($receiptId, null, 1)->first());
            $brief = Hilos::$db->changeLogEntries->sectionEntriesByIds([$entryId], false)->get($entryId);
            $this->assertCount(67, $brief->changes);
            foreach ($brief->changes as $index => $change) {
                $wanted = $expected[$index];
                if ($wanted[1] === 'long') {
                    $wanted[4] = null;
                    $wanted[5] = null;
                    $wanted[6] = true;
                }
                $this->assertSame($wanted, array_values(get_object_vars($change)));
            }
            $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
        } finally {
            Database::useConnection(0);
        }
    }

    /** Real create/update/delete triggers retain the saved long body after the business row has gone. */
    public function testSectionEntriesReadRealLongValueTriggers(): void
    {
        $old = str_repeat('Original prompt Я ', 1000);
        $new = str_repeat('Changed prompt Ж ', 1000);
        $ruleId = null;
        $receiptId = JournalReceiptScope::run(
            JournalReceiptData::web(12, 13, 14, 'section.real.long', ModerationRulesLibraryAgent::AGENT_TYPE),
            static function () use ($old, $new, &$ruleId): ?int {
                Database::sql('INSERT INTO `hilos_moderation_rule` (`kind`, `rule`) VALUES (?, ?)',
                    [ChatModerationKindKey::MESSAGE, $old], index: 0);
                $ruleId = Database::lastInsertId(0);
                Database::sql('UPDATE `hilos_moderation_rule` SET `rule` = ? WHERE `id` = ?', [$new, $ruleId], index: 0);
                Database::sql('DELETE FROM `hilos_moderation_rule` WHERE `id` = ?', [$ruleId], index: 0);
                return JournalReceiptScope::currentId();
            },
        );
        $this->assertNotNull($receiptId);
        $entries = Hilos::$db->changeLogEntries->receiptEntries($receiptId, null, 50);
        $this->assertCount(3, $entries);
        $this->assertSame(['create', 'update', 'delete'], array_column($entries->toArray(), 'mutation'));
        foreach ($entries as $entry) {
            $this->assertSame('hilos_moderation_rule', $entry->table);
            $this->assertSame([$ruleId], $entry->recordKey);
            $this->assertSame($receiptId, $entry->receiptId);
            $this->assertEquals($entry, Hilos::$db->changeLogEntries->sectionEntry($entry->id));
        }
        $this->assertSame([], $entries->first()->changes);
        $update = $entries->get(1);
        $this->assertCount(1, $update->changes);
        $this->assertSame(['rule', 'long', true, true, $old, $new, false, null], array_values(get_object_vars($update->changes[0])));
        $omitted = Hilos::$db->changeLogEntries->sectionEntriesByIds([$update->id], false)->get($update->id);
        $this->assertSame(['rule', 'long', true, true, null, null, true, null], array_values(get_object_vars($omitted->changes[0])));
        $deleted = array_column($entries->last()->changes, null, 'field');
        $this->assertSame(['kind', 'rule'], array_keys($deleted));
        $this->assertSame(['rule', 'long', true, false, $new, null, false, null], array_values(get_object_vars($deleted['rule'])));
        $this->assertSame(['kind', 'inline', true, false, ChatModerationKindKey::MESSAGE, null, false, null],
            array_values(get_object_vars($deleted['kind'])));
        $this->assertSame(0, (int)Database::sql('SELECT COUNT(*) AS `n` FROM `hilos_moderation_rule` WHERE `id` = ?',
            [$ruleId], index: 0)->field('n'));
    }

    /** Stored keys retain large integer strings and legacy scalar conversion; malformed or masked keys stay null. */
    public function testSectionEntryRecordKeysAndBareRows(): void
    {
        $personId = Hilos::$db->users->actions->createWithName('Bare section person')->id;
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $entryId = (int)Database::sql("SELECT `id` FROM {$journal}.`hilos_change_log` WHERE `record_key` = ? AND `receipt_id` IS NULL",
            ['[' . $personId . ']'], index: 0)->field('id');
        $original = Hilos::$db->changeLogEntries->sectionEntry($entryId);
        $this->assertNotNull($original);
        $this->assertNull($original->receiptId);
        $this->assertSame([$personId], $original->recordKey);
        foreach ([
            ['[9223372036854775808,"0007",null,true,false,1.25]', ['9223372036854775808', '0007', null, 1, 0, '1.25']],
            ['[]', []], ['[redacted]', null], ['{broken', null], ['{"id": 1}', null],
            ['[[1]]', null], ['[{}]', null], ['null', null],
        ] as [$stored, $decoded]) {
            Database::sql("UPDATE {$journal}.`hilos_change_log` SET `record_key` = ? WHERE `id` = ?", [$stored, $entryId], index: 0);
            $this->assertSame($decoded, Hilos::$db->changeLogEntries->sectionEntry($entryId)->recordKey, $stored);
        }
        $this->assertSame([$personId], $original->recordKey);
        Database::sql("DELETE FROM {$journal}.`hilos_change_log` WHERE `id` = ?", [$entryId], index: 0);
        $this->assertNull(Hilos::$db->changeLogEntries->sectionEntry($entryId));
        $this->assertTrue(Hilos::$db->changeLogEntries->sectionEntriesByIds([$entryId], true)->isEmpty());
        $this->assertSame([$personId], $original->recordKey);
    }

    /** Entry reads and their overview caller keep the ambient connection selected when real journal SQL fails. */
    public function testSectionEntrySqlFailuresPreserveTheAmbientConnection(): void
    {
        $originalEntries = Hilos::$db->changeLogEntries->getObjectCollection();
        Hilos::$db->changeLogEntries->setObjectCollection(MissingSectionEntryObjects::initDB(Objects::LAZY_STRATEGY_KEY));
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        try {
            foreach ([
                static fn (): ?ChangeLogEntry => Hilos::$db->changeLogEntries->sectionEntry(1),
                static fn (): ChangeLogReadCollection => Hilos::$db->changeLogEntries->sectionEntriesByIds([1], true),
                static fn (): ChangeLogReadCollection => Hilos::$db->changeLogEntries->receiptEntries(1, null, 50),
                static fn (): ChangeLogReadCollection => Hilos::$db->changeLogEntries->receiptEntries(1, 1, 50),
                static fn (): ?int => Hilos::$db->changeLogEntries->oldestCreatedAt(),
                static fn (): ChangeLogOverview => Hilos::$db->changeLogTables->sectionOverview(),
            ] as $read) {
                try {
                    $read();
                    $this->fail('Section read must propagate its SQL failure');
                } catch (TableNotFoundException $failure) {
                    $this->assertStringContainsString('hilos_missing_section_entry', $failure->getMessage());
                }
                $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
            }
        } finally {
            Hilos::$db->changeLogEntries->setObjectCollection($originalEntries);
            Database::useConnection(0);
        }
    }

    /** An empty receipt becomes visible after a real trigger insert; previous Section snapshots stay unchanged. */
    public function testSectionFeedAndReceiptSnapshotsSeeTriggerInsertsWithoutSync(): void
    {
        $filter = new ChangeLogFeedFilter(who: '#940001');
        $empty = Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::After, 50);
        $this->assertTrue($empty->isEmpty());
        $this->assertSame(0, Hilos::$db->changeLogReceipts->feedCount($filter));
        $this->assertNull(Hilos::$db->changeLogReceipts->sectionReceipt(PHP_INT_MAX));
        $this->assertTrue(Hilos::$db->changeLogReceipts->sectionReceiptsByIds([])->isEmpty());
        $this->assertTrue(Hilos::$db->changeLogReceipts->sectionHeadersByIds([])->isEmpty());
        JournalReceiptScope::run(
            JournalReceiptData::web(940001, null, 35, 'receipts.fresh', 'receipt-writer'),
            function () use ($filter, $empty): void {
                $id = JournalReceiptScope::currentId();
                $this->assertNotNull($id);
                $this->assertNull(Hilos::$db->changeLogReceipts->sectionReceipt($id));
                $emptySummary = Hilos::$db->changeLogReceipts->sectionReceiptsByIds([$id])->get($id);
                $this->assertSame(0, $emptySummary->entryCount);
                $this->assertSame([], $emptySummary->touched);
                $this->assertSame(0, Hilos::$db->changeLogReceipts->feedCount($filter));
                $person = Hilos::$db->users->actions->createWithName('Receipt fresh person');
                Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
                try {
                    Database::sql("SELECT -77 AS `id`, 'Wrong ambient result' AS `name`");
                    $window = Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::After, 50);
                    $this->assertSame(['receipt:' . $id], self::feedKeys($window));
                    $this->assertSame([0], array_keys($window->toArray()));
                    $receipt = Hilos::$db->changeLogReceipts->sectionReceipt($id);
                    $this->assertEquals($receipt, $window->first()->receipt);
                    $this->assertSame(ChangeLogFeedItemKind::RECEIPT, $window->first()->kind);
                    $this->assertNull($window->first()->entry);
                    $this->assertEquals($receipt->createdAt, $window->first()->createdAt);
                    $this->assertIsInt($window->first()->createdAt);
                    $this->assertSame('Deleted user #940001', $receipt->actor->label);
                    $this->assertSame(940001, $receipt->actor->userId);
                    $this->assertTrue($receipt->actor->deleted);
                    $this->assertNull($receipt->subject);
                    $this->assertSame(35, $receipt->sessionId);
                    $this->assertSame('web', $receipt->channel);
                    $this->assertSame('receipts.fresh', $receipt->action);
                    $this->assertSame('receipt-writer', $receipt->agent);
                    $this->assertSame('session #35', $receipt->source);
                    $this->assertSame(1, $receipt->entryCount);
                    $this->assertSame('hilos_user', $receipt->touched[0]->table);
                    $this->assertSame(1, $receipt->touched[0]->records);
                    $this->assertSame([$person->id], $receipt->touched[0]->single->recordKey);
                    $this->assertSame('create', $receipt->touched[0]->single->mutation);
                    $this->assertSame(0, $receipt->touched[0]->single->changedFields);
                    $headers = Hilos::$db->changeLogReceipts->sectionHeadersByIds([$id, PHP_INT_MAX, $id]);
                    $this->assertSame([$id], array_keys($headers->toArray()));
                    $this->assertEquals(get_object_vars($headers->get($id)), array_intersect_key(
                        get_object_vars($receipt), get_object_vars($headers->get($id)),
                    ));
                    $anchor = new ChangeLogFeedAnchor($window->first()->createdAt, ChangeLogFeedItemKind::RECEIPT, $id);
                    $this->assertSame(1, Hilos::$db->changeLogReceipts->feedCount($filter));
                    $this->assertSame(0, Hilos::$db->changeLogReceipts->feedCountBefore($filter, $anchor));
                    $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
                } finally {
                    Database::useConnection(0);
                }
                Hilos::$db->users->actions->createWithName('Receipt second person');
                $this->assertSame(2, Hilos::$db->changeLogReceipts->sectionReceipt($id)->entryCount);
                $this->assertSame(1, $receipt->entryCount);
                $this->assertSame(1, $window->first()->receipt->entryCount);
                $this->assertSame(0, $emptySummary->entryCount);
                $this->assertTrue($empty->isEmpty());
                $this->assertSame([], new ReflectionProperty(Objects::class, 'objects')->getValue(
                    Hilos::$db->changeLogReceipts->getObjectCollection(),
                ));
            },
        );
    }

    /** The table emits dense row lists and fresh counts while earlier windows remain frozen. */
    public function testFeedTableReadsFreshFacadeWindowsAndKeepsPaginationMetadata(): void
    {
        $table = new HilosChangeLogFeedTable();
        $filter = [HilosChangeLogFeedTable::FILTER_TABLE => 'hilos_user', HilosChangeLogFeedTable::FILTER_CHANNEL => 'web'];
        $empty = $table->getPage(new TableQueryDTO(search: '#950001', filter: $filter));
        $this->assertSame([], $empty->rows);
        $this->assertSame(0, $empty->totalCount);
        $this->assertTrue($empty->totalExact);
        $this->assertSame(50, $empty->limit);
        $this->assertSame(0, $empty->rowsBefore);
        $this->assertNull($empty->firstAnchor);
        $this->assertNull($empty->lastAnchor);

        $firstId = self::attributedReceipt(JournalReceiptData::web(950001, null, 35, 'table.fresh', 'table-writer'));
        $single = $table->getPage(new TableQueryDTO(search: '#950001', limit: 2, filter: $filter));
        $this->assertSame(['receipt:' . $firstId], array_map(static fn($row): string => $row->rowKey, $single->rows));
        $this->assertSame([0], array_keys($single->rows));
        $this->assertSame(1, $single->totalCount);
        $this->assertSame(0, $single->rowsBefore);
        $this->assertEquals($single->firstAnchor, $single->lastAnchor);
        $this->assertSame($firstId, $single->firstAnchor->values['id']);
        $this->assertSame('receipt', $single->firstAnchor->values['kind']);
        $this->assertIsInt($single->firstAnchor->values['createdAt']);
        $this->assertSame('Deleted user #950001', $single->rows[0]->actorLabel);
        $this->assertSame('hilos_user', $single->rows[0]->touched[0]['table']);
        $this->assertSame(1, $single->rows[0]->touched[0]['records']);

        $secondId = self::attributedReceipt(JournalReceiptData::web(950001, null, 35, 'table.second', 'table-writer'));
        $thirdId = self::attributedReceipt(JournalReceiptData::web(950001, null, 35, 'table.third', 'table-writer'));
        $first = $table->getPage(new TableQueryDTO(search: '#950001', limit: 2, filter: $filter));
        $this->assertSame(['receipt:' . $thirdId, 'receipt:' . $secondId], array_map(static fn($row): string => $row->rowKey, $first->rows));
        $this->assertSame([0, 1], array_keys($first->rows));
        $this->assertSame(3, $first->totalCount);
        $this->assertTrue($first->totalExact);
        $this->assertSame(2, $first->limit);
        $this->assertSame(0, $first->rowsBefore);
        $next = $table->getPage(new TableQueryDTO(search: '#950001', limit: 2, filter: $filter, anchor: $first->lastAnchor));
        $this->assertSame(['receipt:' . $firstId], array_map(static fn($row): string => $row->rowKey, $next->rows));
        $this->assertSame(2, $next->rowsBefore);
        $this->assertEquals($single->firstAnchor, $next->firstAnchor);
        $previous = $table->getPage(new TableQueryDTO(
            search: '#950001', limit: 2, filter: $filter, anchor: $next->firstAnchor, anchorDirection: TableAnchorDirection::Before,
        ));
        $this->assertSame($first->toArray(), $previous->toArray());
        $this->assertNotNull($first->appliedQuery);
        $this->assertNotNull($previous->appliedQuery);
        $this->assertEquals($first->appliedQuery->sort, $previous->appliedQuery->sort);
        $numbered = $table->getPage(new TableQueryDTO(search: '#950001', limit: 2, filter: $filter, pageIndex: 1));
        $this->assertSame($next->toArray(), $numbered->toArray());
        $this->assertNotNull($next->appliedQuery);
        $this->assertNotNull($numbered->appliedQuery);
        $this->assertEquals($next->appliedQuery->sort, $numbered->appliedQuery->sort);
        $outside = $table->getPage(new TableQueryDTO(search: '#950001', limit: 2, filter: $filter, pageIndex: 2));
        $this->assertSame([], $outside->rows);
        $this->assertSame(3, $outside->totalCount);
        $this->assertSame(4, $outside->rowsBefore);
        $this->assertSame([], $empty->rows);
        $this->assertSame(0, $empty->totalCount);
        $this->assertSame(1, $single->totalCount);
        $this->assertSame(['receipt:' . $firstId], array_map(static fn($row): string => $row->rowKey, $single->rows));
    }

    /** Equal millisecond timestamps and equal ids across kinds remain distinct in both directions and counts. */
    public function testSectionFeedFullAnchorsEdgesAndSkip(): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $receipt = self::receiptWithPeople(1);
        $otherReceipt = self::receiptWithPeople(1);
        $bareIds = [];
        for ($i = 0; $i < 3; $i++) {
            $person = Hilos::$db->users->actions->createWithName('Full anchor bare ' . $i);
            $bareIds[] = (int)Database::sql("SELECT `id` FROM {$journal}.`hilos_change_log` WHERE `receipt_id` IS NULL AND `record_key` = ?",
                ['[' . $person->id . ']'], index: 0)->field('id');
        }
        $sharedId = max($receipt, $otherReceipt, ...$bareIds) + 1000;
        foreach ([[$receipt, $sharedId], [$otherReceipt, $sharedId + 1]] as [$old, $new]) {
            Database::sql("UPDATE {$journal}.`hilos_change_log_receipt` SET `id` = ?, `created_at` = 1893501296123"
                . ' WHERE `id` = ?', [$new, $old], index: 0);
            Database::sql("UPDATE {$journal}.`hilos_change_log` SET `receipt_id` = ? WHERE `receipt_id` = ?", [$new, $old], index: 0);
        }
        Database::sql("UPDATE {$journal}.`hilos_change_log` SET `id` = ? WHERE `id` = ?", [$sharedId, $bareIds[0]], index: 0);
        Database::sql("UPDATE {$journal}.`hilos_change_log` SET `created_at` = 1893501296123 WHERE `id` IN (?, ?, ?)",
            [$sharedId, $bareIds[1], $bareIds[2]], index: 0);
        Database::sql("UPDATE {$journal}.`hilos_change_log` SET `created_at` = 1893501296124 WHERE `id` = ?",
            [$bareIds[2]], index: 0);
        $filter = new ChangeLogFeedFilter(
            since: new DateTimeImmutable('2030-01-01T14:34:56.123+02:00'),
            until: new DateTimeImmutable('2030-01-01T12:34:57Z'),
        );
        $expected = ['entry:' . $bareIds[2], 'entry:' . $sharedId, 'entry:' . $bareIds[1],
            'receipt:' . ($sharedId + 1), 'receipt:' . $sharedId];
        $all = Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::After, 50);
        $this->assertSame($expected, self::feedKeys($all));
        $this->assertSame(1893501296124, $all->first()->createdAt);
        $this->assertSame(array_slice($expected, -2), self::feedKeys(
            Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::Before, 2),
        ));
        $this->assertSame(array_slice($expected, 2, 2), self::feedKeys(
            Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::After, 2, 2),
        ));
        $this->assertSame(array_slice($expected, 1, 2), self::feedKeys(
            Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::Before, 2, 2),
        ));
        $this->assertSame($expected, self::feedKeys(
            Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::After, 50, -10),
        ));
        foreach ($all as $position => $row) {
            $anchor = new ChangeLogFeedAnchor($row->createdAt, $row->kind, $row->receipt?->id ?? $row->entry->id);
            $this->assertSame(array_slice($expected, $position + 1), self::feedKeys(
                Hilos::$db->changeLogReceipts->feedWindow($filter, $anchor, TableAnchorDirection::After, 50),
            ));
            $this->assertSame(array_slice($expected, 0, $position), self::feedKeys(
                Hilos::$db->changeLogReceipts->feedWindow($filter, $anchor, TableAnchorDirection::Before, 50),
            ));
            $this->assertSame($position, Hilos::$db->changeLogReceipts->feedCountBefore($filter, $anchor));
            $this->assertSame(min($position, 2), Hilos::$db->changeLogReceipts->feedCountBefore($filter, $anchor, 1));
        }
        $this->assertSame(5, Hilos::$db->changeLogReceipts->feedCount($filter));
        foreach ([0, -1] as $limit) {
            $this->assertTrue(Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::After, $limit)->isEmpty());
        }
        $this->assertTrue(Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::After, 50, 501)->isEmpty());
        $last = $all->last();
        $this->expectException(InvalidArgumentException::class);
        Hilos::$db->changeLogReceipts->feedWindow($filter,
            new ChangeLogFeedAnchor($last->createdAt, $last->kind, $sharedId), TableAnchorDirection::After, 1, -1);
    }

    /** Signed millisecond bounds select both receipt and bare-entry sources, including the exact -1 ms boundary. */
    public function testFeedPeriodBoundsPreserveNegativeFractionalSeconds(): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $receipts = [];
        $bareIds = [];
        foreach ([-1500, -1, 0] as $time) {
            $receipt = self::receiptWithPeople(1);
            $receipts[] = $receipt;
            Database::sql("UPDATE {$journal}.`hilos_change_log_receipt` SET `created_at` = ? WHERE `id` = ?",
                [$time, $receipt], index: 0);
            $person = Hilos::$db->users->actions->createWithName('Signed period bare ' . $time);
            $bareId = (int)Database::sql(
                "SELECT `id` FROM {$journal}.`hilos_change_log` WHERE `receipt_id` IS NULL AND `record_key` = ?",
                ['[' . $person->id . ']'], index: 0,
            )->field('id');
            $bareIds[] = $bareId;
            Database::sql("UPDATE {$journal}.`hilos_change_log` SET `created_at` = ? WHERE `id` = ?", [$time, $bareId], index: 0);
        }
        foreach ([
            ['1969-12-31T23:59:59.999Z', '1970-01-01T00:00:00Z',
                ['entry:' . $bareIds[1], 'receipt:' . $receipts[1]], 2],
            ['1969-12-31T23:59:58Z', '1969-12-31T23:59:59.999Z',
                ['entry:' . $bareIds[0], 'receipt:' . $receipts[0]], 2],
            ['1969-12-31T23:59:58.500Z', '1970-01-01T00:00:00.001Z',
                ['entry:' . $bareIds[2], 'receipt:' . $receipts[2], 'entry:' . $bareIds[1], 'receipt:' . $receipts[1],
                    'entry:' . $bareIds[0], 'receipt:' . $receipts[0]], 6],
        ] as [$since, $until, $expected, $count]) {
            $filter = new ChangeLogFeedFilter(table: 'hilos_user',
                since: new DateTimeImmutable($since), until: new DateTimeImmutable($until));
            $this->assertSame($expected, self::feedKeys(
                Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::After, 50),
            ), $since . ' / ' . $until);
            $this->assertSame($count, Hilos::$db->changeLogReceipts->feedCount($filter), $since . ' / ' . $until);
        }
    }

    /** Table filtering retains full summaries; names refresh after a raw rename without changing warmed user items. */
    public function testSectionReceiptSummariesAndLightweightHeadersKeepTheirFields(): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $actor = Hilos::$db->users->actions->createWithName('Receipt original actor');
        $actor = Hilos::$db->users[$actor->id];
        Database::sql("INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES ('receipt.summary.key', 'string', 'before')", index: 0);
        $settingId = Database::lastInsertId(0);
        $id = JournalReceiptScope::run(JournalReceiptData::web($actor->id, 940002, 42, 'receipt.summary', 'summary-writer'),
            static function (): int {
                Database::sql("UPDATE `hilos_setting` SET `value` = 'after' WHERE `key` = 'receipt.summary.key'", index: 0);
                Hilos::$db->users->actions->createWithName('Summary first person');
                Hilos::$db->users->actions->createWithName('Summary second person');
                return JournalReceiptScope::currentId();
            });
        $before = Hilos::$db->changeLogReceipts->sectionReceipt($id);
        $this->assertSame(3, $before->entryCount);
        $this->assertSame(['hilos_setting', 'hilos_user'], array_column($before->touched, 'table'));
        $this->assertSame([1, 2], array_column($before->touched, 'records'));
        $this->assertSame([$settingId], $before->touched[0]->single->recordKey);
        $this->assertSame('update', $before->touched[0]->single->mutation);
        $this->assertSame(1, $before->touched[0]->single->changedFields);
        $this->assertNull($before->touched[1]->single);
        $filter = new ChangeLogFeedFilter(who: '#' . $actor->id, table: 'hilos_user', channel: 'web');
        $window = Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::After, 50);
        $this->assertSame(['receipt:' . $id], self::feedKeys($window));
        $this->assertEquals($before, $window->first()->receipt);
        $this->assertSame(1, Hilos::$db->changeLogReceipts->feedCount($filter));
        $this->assertSame(0, Hilos::$db->changeLogReceipts->feedCount(new ChangeLogFeedFilter(who: '#' . $actor->id, table: 'absent')));
        Database::sql("UPDATE `hilos_user` SET `name` = 'Receipt fresh actor' WHERE `id` = ?", [$actor->id], index: 0);
        $fresh = Hilos::$db->changeLogReceipts->sectionReceipt($id);
        $this->assertSame('Receipt fresh actor', $fresh->actor->label);
        $this->assertFalse($fresh->actor->deleted);
        $this->assertSame('Receipt original actor', $before->actor->label);
        $this->assertSame('Receipt original actor', Hilos::$db->users[$actor->id]->name);
        $this->assertSame(940002, $fresh->subject->userId);
        $this->assertSame('Deleted user #940002', $fresh->subject->label);
        $this->assertTrue($fresh->subject->deleted);
        $settingEntry = (int)Database::sql("SELECT l.`id` FROM {$journal}.`hilos_change_log` l"
            . " JOIN {$journal}.`hilos_change_log_table` t ON t.`id` = l.`table_id`"
            . " WHERE l.`receipt_id` = ? AND t.`name` = 'hilos_setting'", [$id], index: 0)->field('id');
        foreach ([['[9223372036854775808,"0007",null]', ['9223372036854775808', '0007', null]],
            ['[redacted]', null], ['{broken', null]] as [$stored, $decoded]) {
            Database::sql("UPDATE {$journal}.`hilos_change_log` SET `record_key` = ? WHERE `id` = ?", [$stored, $settingEntry], index: 0);
            $this->assertSame($decoded, Hilos::$db->changeLogReceipts->sectionReceipt($id)->touched[0]->single->recordKey);
        }
        $beforeHeader = self::selectCount();
        $headers = Hilos::$db->changeLogReceipts->sectionHeadersByIds([$id]);
        $this->assertSame(5, self::selectCount() - $beforeHeader, 'One header query and one person projection, with guard probes');
        $this->assertSame('Receipt fresh actor', $headers->get($id)->actor->label);
        $this->assertSame('receipt.summary', $headers->get($id)->action);
        $this->assertFalse(property_exists($headers->get($id), 'entryCount'));
        $this->assertFalse(property_exists($headers->get($id), 'touched'));
    }

    /** Numeric, deleted and literal name filters match actor OR subject and exclude bare entries. */
    public function testSectionFeedPersonFiltersPreserveSoftIdsAndLiteralSqlSearch(): void
    {
        $actor = Hilos::$db->users->actions->createWithName('Receipt Élodie !%_ actor')->id;
        $subject = Hilos::$db->users->actions->createWithName('Receipt subject')->id;
        $actorReceipt = self::attributedReceipt(JournalReceiptData::web($actor, null, null, 'who.actor', null));
        $subjectReceipt = self::attributedReceipt(JournalReceiptData::web(null, $actor, null, 'who.subject', null));
        self::attributedReceipt(JournalReceiptData::web($subject, null, null, 'who.other', null));
        $expected = ['receipt:' . $subjectReceipt, 'receipt:' . $actorReceipt];
        foreach ([(string)$actor, '#' . $actor, '000' . $actor, '#000' . $actor,
            'receipt eLODIE', '!', '%', '_', '!%_'] as $who) {
            $filter = new ChangeLogFeedFilter(who: $who);
            $this->assertSame($expected, self::feedKeys(
                Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::After, 50),
            ), $who);
            $this->assertSame(2, Hilos::$db->changeLogReceipts->feedCount($filter), $who);
        }
        foreach (['9223372036854775808', '#999999999999999999999999', 'Receipt absent person', "' OR 1=1 --"] as $who) {
            $filter = new ChangeLogFeedFilter(who: $who);
            $this->assertSame(0, Hilos::$db->changeLogReceipts->feedCount($filter));
            $this->assertTrue(Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::After, 50)->isEmpty());
        }
        Database::sql('DELETE FROM `hilos_user` WHERE `id` = ?', [$actor], index: 0);
        $this->assertSame($expected, self::feedKeys(Hilos::$db->changeLogReceipts->feedWindow(
            new ChangeLogFeedFilter(who: '#000' . $actor), null, TableAnchorDirection::After, 50,
        )));
        $this->assertSame('Deleted user #' . $actor, Hilos::$db->changeLogReceipts->sectionReceipt($actorReceipt)->actor->label);
        $this->assertSame(0, Hilos::$db->changeLogReceipts->feedCount(new ChangeLogFeedFilter(who: '!%_')));
        $ids = [];
        for ($i = 0; $i <= TableConstants::COUNT_CEILING; $i++) {
            Database::sql('INSERT INTO `hilos_user` (`name`) VALUES (?)', ['Receipt many matches ' . $i], index: 0);
            $ids[] = Database::lastInsertId(0);
        }
        $lastMatch = self::attributedReceipt(JournalReceiptData::web(null, $ids[500], null, 'who.last-match', null));
        $filter = new ChangeLogFeedFilter(who: 'Receipt many matches');
        $this->assertSame(['receipt:' . $lastMatch], self::feedKeys(
            Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::After, 50),
        ));
        $this->assertSame(1, Hilos::$db->changeLogReceipts->feedCount($filter));
    }

    /** A count probes only ceiling+1 rows, while windows and batch maps remain finite and dense/keyed as promised. */
    public function testSectionFeedBoundedCountsWindowsAndReceiptBatches(): void
    {
        $ids = [];
        for ($i = 0; $i < 505; $i++) {
            $ids[] = self::attributedReceipt(JournalReceiptData::cli('receipt.bounded', null));
        }
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        Database::sql("UPDATE {$journal}.`hilos_change_log_receipt` SET `created_at` = 1896134400001"
            . " WHERE `id` IN ({$placeholders})", $ids, index: 0);
        $filter = new ChangeLogFeedFilter(channel: 'cli', table: 'hilos_user',
            since: new DateTimeImmutable('2030-02-01T00:00:00.001Z'), until: new DateTimeImmutable('2030-02-01T00:00:00.002Z'));
        foreach ([[500, 501], [999, 501], [2, 3], [0, 1], [-5, 1]] as [$ceiling, $expected]) {
            $beforeCount = self::selectCount();
            $this->assertSame($expected, Hilos::$db->changeLogReceipts->feedCount($filter, $ceiling));
            $this->assertSame(5, self::selectCount() - $beforeCount, 'Archive map and count only, with guard probes');
        }
        $first = Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::After, 999);
        $this->assertCount(50, $first);
        $this->assertSame(range(0, 49), array_keys($first->toArray()));
        $this->assertSame(array_map(static fn(int $id): string => 'receipt:' . $id, array_slice(array_reverse($ids), 0, 50)),
            self::feedKeys($first));
        $last = $first->last();
        $anchor = new ChangeLogFeedAnchor($last->createdAt, $last->kind, $last->receipt->id);
        $next = Hilos::$db->changeLogReceipts->feedWindow($filter, $anchor, TableAnchorDirection::After, 50);
        $this->assertCount(50, $next);
        $this->assertSame($ids[454], $next->first()->receipt->id);
        $tail = Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::After, 50, 500);
        $this->assertCount(5, $tail);
        $this->assertSame($ids[0], $tail->last()->receipt->id);
        $oldestAnchor = new ChangeLogFeedAnchor($tail->last()->createdAt, $tail->last()->kind, $ids[0]);
        $this->assertSame(501, Hilos::$db->changeLogReceipts->feedCountBefore($filter, $oldestAnchor));
        $this->assertSame(3, Hilos::$db->changeLogReceipts->feedCountBefore($filter, $oldestAnchor, 2));
        $this->assertSame(0, Hilos::$db->changeLogReceipts->feedCount(new ChangeLogFeedFilter(channel: 'web', since: $filter->since)));
        $this->assertSame(0, Hilos::$db->changeLogReceipts->feedCount(new ChangeLogFeedFilter(since: $filter->until)));
        $selected = [...array_slice($ids, 0, 55), $ids[0], PHP_INT_MAX];
        $beforeHeaders = self::selectCount();
        $headers = Hilos::$db->changeLogReceipts->sectionHeadersByIds($selected);
        $this->assertSame(5, self::selectCount() - $beforeHeaders, 'Two bounded header queries without entry queries');
        $beforeSummaries = self::selectCount();
        $summaries = Hilos::$db->changeLogReceipts->sectionReceiptsByIds($selected);
        $this->assertSame(13, self::selectCount() - $beforeSummaries, 'Two batches of header, aggregate and single-record queries');
        $this->assertCount(55, $headers);
        $this->assertCount(55, $summaries);
        $this->assertEqualsCanonicalizing(array_slice($ids, 0, 55), array_keys($summaries->toArray()));
        $this->assertNull($summaries->get(PHP_INT_MAX));
        foreach ($summaries as $id => $summary) {
            $this->assertSame($id, $summary->id);
            $this->assertSame(1, $summary->entryCount);
            $this->assertNull($summary->actor);
            $this->assertNull($summary->subject);
            $this->assertNull($summary->sessionId);
            $this->assertNull($summary->agent);
            $this->assertSame('receipt.bounded', $summary->action);
            $this->assertSame('receipt.bounded', $summary->source);
            $this->assertSame('cli', $summary->channel);
            $this->assertEquals($headers->get($id)->createdAt, $summary->createdAt);
            $this->assertSame('create', $summary->touched[0]->single->mutation);
        }
        $bigReceipt = self::receiptWithPeople(55);
        $this->assertSame(55, Hilos::$db->changeLogReceipts->sectionReceipt($bigReceipt)->entryCount);
        $this->assertSame(55, Hilos::$db->changeLogReceipts->sectionReceipt($bigReceipt)->touched[0]->records);
        $this->assertNull(Hilos::$db->changeLogReceipts->sectionReceipt($bigReceipt)->touched[0]->single);
    }

    /** Bare-entry feed reads omit long bodies and preserve saved values after deletion of the business row. */
    public function testSectionBareFeedRetainsEntryShapeWithoutReadingLongBodies(): void
    {
        $old = str_repeat('Bare original Я ', 1000);
        $new = str_repeat('Bare changed Ж ', 1000);
        Database::sql('INSERT INTO `hilos_moderation_rule` (`kind`, `rule`) VALUES (?, ?)',
            [ChatModerationKindKey::MESSAGE, $old], index: 0);
        $ruleId = Database::lastInsertId(0);
        Database::sql('UPDATE `hilos_moderation_rule` SET `rule` = ? WHERE `id` = ?', [$new, $ruleId], index: 0);
        Database::sql('DELETE FROM `hilos_moderation_rule` WHERE `id` = ?', [$ruleId], index: 0);
        $filter = new ChangeLogFeedFilter(table: 'hilos_moderation_rule');
        $before = self::selectCount();
        $feed = Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::After, 50);
        $this->assertSame(9, self::selectCount() - $before, 'Archive map, feed, entry and field queries only, with guard probes');
        $this->assertCount(3, $feed);
        $this->assertSame(['delete', 'update', 'create'], array_map(
            static fn(ChangeLogFeedItem $row): string => $row->entry->mutation, $feed->toArray(),
        ));
        foreach ($feed as $row) {
            $this->assertSame(ChangeLogFeedItemKind::ENTRY, $row->kind);
            $this->assertNull($row->receipt);
            $this->assertNull($row->entry->receiptId);
            $this->assertSame([$ruleId], $row->entry->recordKey);
            $this->assertSame('hilos_moderation_rule', $row->entry->table);
            $this->assertEquals($row->createdAt, $row->entry->createdAt);
        }
        $update = $feed->get(1)->entry;
        $this->assertSame(['rule', 'long', true, true, null, null, true, null],
            array_values(get_object_vars($update->changes[0])));
        $this->assertSame(['rule', 'long', true, true, $old, $new, false, null], array_values(get_object_vars(
            Hilos::$db->changeLogEntries->sectionEntry($update->id)->changes[0],
        )));
        $deletedFields = array_column($feed->first()->entry->changes, null, 'field');
        $this->assertSame(['kind', 'rule'], array_keys($deletedFields));
        $this->assertSame(['kind', 'inline', true, false, ChatModerationKindKey::MESSAGE, null, false, null],
            array_values(get_object_vars($deletedFields['kind'])));
        $this->assertSame(['rule', 'long', true, false, null, null, true, null],
            array_values(get_object_vars($deletedFields['rule'])));
        $this->assertSame([], $feed->last()->entry->changes);
        $this->assertSame(3, Hilos::$db->changeLogReceipts->feedCount($filter));
        $this->assertSame(0, Hilos::$db->changeLogReceipts->feedCount(
            new ChangeLogFeedFilter(table: 'hilos_moderation_rule', channel: 'web'),
        ));
    }

    /** Every Receipts facade read propagates real SQL failure and leaves the caller's ambient connection unchanged. */
    public function testSectionReceiptSqlFailuresPreserveTheAmbientConnection(): void
    {
        $originalReceipts = Hilos::$db->changeLogReceipts->getObjectCollection();
        Hilos::$db->changeLogReceipts->setObjectCollection(MissingSectionReceiptObjects::initDB(Objects::LAZY_STRATEGY_KEY));
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        try {
            $filter = new ChangeLogFeedFilter();
            $anchor = new ChangeLogFeedAnchor(1893456000000, ChangeLogFeedItemKind::RECEIPT, 1);
            foreach ([
                static fn (): ChangeLogReadCollection => Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::After, 1),
                static fn (): int => Hilos::$db->changeLogReceipts->feedCount($filter),
                static fn (): int => Hilos::$db->changeLogReceipts->feedCountBefore($filter, $anchor),
                static fn (): ?ChangeLogReceipt => Hilos::$db->changeLogReceipts->sectionReceipt(1),
                static fn (): ChangeLogReadCollection => Hilos::$db->changeLogReceipts->sectionReceiptsByIds([1]),
                static fn (): ChangeLogReadCollection => Hilos::$db->changeLogReceipts->sectionHeadersByIds([1]),
            ] as $read) {
                try {
                    $read();
                    $this->fail('Receipt read must propagate its SQL failure');
                } catch (TableNotFoundException $failure) {
                    $this->assertStringContainsString('hilos_missing_section_receipt', $failure->getMessage());
                }
                $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
            }
        } finally {
            Hilos::$db->changeLogReceipts->setObjectCollection($originalReceipts);
            Database::useConnection(0);
        }
    }

    /** Fresh bounded reads observe trigger inserts without changing prior snapshots or retaining journal rows. */
    public function testHistorySnapshotsAndMissingDictionaryValidationOrder(): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        foreach (self::JOURNAL_TABLES as $table) {
            Database::sql("DELETE FROM {$journal}.`{$table}`", index: 0);
        }
        $filter = new ChangeLogHistoryFilter();
        $anchor = new ChangeLogHistoryAnchor(1893456000123, 1);
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        try {
            $empty = Hilos::$db->changeLogEntries->historyWindow('hilos_user', $filter, true, null, TableAnchorDirection::After, 50);
            $this->assertTrue($empty->isEmpty());
            $this->assertSame(0, Hilos::$db->changeLogEntries->historyCount('hilos_user', $filter));
            foreach (['hilos_user', 'event', 'absent_history_table'] as $table) {
                $invalidKey = new ChangeLogHistoryFilter(recordKey: []);
                $this->assertSame(0, Hilos::$db->changeLogEntries->historyCount($table, $invalidKey));
                $this->assertSame(0, Hilos::$db->changeLogEntries->historyCountBefore($table, $invalidKey, true, $anchor));
                $this->assertTrue(Hilos::$db->changeLogEntries->historyWindow(
                    $table, $invalidKey, true, null, TableAnchorDirection::After, 50,
                )->isEmpty());
            }
            Database::sql("INSERT INTO `hilos_user` (`name`) VALUES ('Fresh history person')", index: 0);
            $person = Database::lastInsertId(0);
            $one = Hilos::$db->changeLogEntries->historyWindow('hilos_user', $filter, true, null, TableAnchorDirection::After, 50);
            $this->assertCount(1, $one);
            $this->assertSame([0], array_keys($one->toArray()));
            $this->assertSame([$person], $one->first()->entry->recordKey);
            $this->assertNull($one->first()->receipt);
            $this->assertSame(1, Hilos::$db->changeLogEntries->historyCount('hilos_user', $filter));
            $this->assertSame(1, Hilos::$db->changeLogTables->sectionOverview()->journalEntries);
            $this->assertSame(1, Hilos::$db->changeLogTables->sectionTable('hilos_user')->summary->changesLast24h);
            Database::sql('UPDATE `hilos_user` SET `block` = 1 WHERE `id` = ?', [$person], index: 0);
            $two = Hilos::$db->changeLogEntries->historyWindow('hilos_user', $filter, true, null, TableAnchorDirection::After, 50);
            $this->assertSame(['update', 'create'], array_map(
                static fn(ChangeLogHistoryRow $row): string => $row->entry->mutation, $two->toArray(),
            ));
            $this->assertTrue($empty->isEmpty());
            $this->assertCount(1, $one);
            $this->assertSame('create', $one->first()->entry->mutation);
            foreach (['hilos_user', 'hilos_collections_metadata_dropped'] as $table) {
                if ($table !== 'hilos_user') {
                    Database::sql("INSERT INTO {$journal}.`hilos_change_log_table` (`name`) VALUES (?)", [$table], index: 0);
                }
                $invalidKey = new ChangeLogHistoryFilter(recordKey: []);
                $this->assertTrue(Hilos::$db->changeLogEntries->historyWindow(
                    $table, $invalidKey, true, null, TableAnchorDirection::After, 0,
                )->isEmpty(), 'A zero window skips record validation after dictionary lookup');
                foreach ([
                    static fn () => Hilos::$db->changeLogEntries->historyCount($table, $invalidKey),
                    static fn () => Hilos::$db->changeLogEntries->historyCountBefore($table, $invalidKey, true, $anchor),
                    static fn () => Hilos::$db->changeLogEntries->historyWindow(
                        $table, $invalidKey, true, null, TableAnchorDirection::After, 50,
                    ),
                ] as $read) {
                    try {
                        $read();
                        $this->fail('A known dictionary name requires valid live PK metadata for a record filter');
                    } catch (InvalidArgumentException $failure) {
                        $this->assertSame("Record key does not match the live primary key of {$table}", $failure->getMessage());
                    }
                    $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
                }
            }
            foreach ([HilosDbContext::changeLogEntries, HilosDbContext::changeLogTables, HilosDbContext::changeLogReceipts] as $key) {
                $collection = Hilos::$db->{$key};
                $this->assertSame([], new ReflectionProperty(Objects::class, 'objects')->getValue($collection->getObjectCollection()));
                $this->assertSame([], new ReflectionProperty(DbCollection::class, 'items')->getValue($collection));
                $this->assertFalse(new ReflectionProperty(Objects::class, '_allLoaded')->getValue($collection->getObjectCollection()));
            }
        } finally {
            Database::useConnection(0);
        }
    }

    /** Tied millisecond moments retain every id in both directions, both orders and numbered edge pages. */
    public function testHistoryFullAnchorsBoundedCountsAndNumberedPages(): void
    {
        $receipt = self::receiptWithPeople(505);
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $ids = array_map(static fn(array $row): int => (int)$row['id'], Database::sql(
            "SELECT `id` FROM {$journal}.`hilos_change_log` WHERE `receipt_id` = ? ORDER BY `id`", [$receipt], index: 0,
        )->rows());
        $this->assertCount(505, $ids);
        Database::sql("UPDATE {$journal}.`hilos_change_log` SET `created_at` = 1896134400123 WHERE `receipt_id` = ?",
            [$receipt], index: 0);
        foreach ([[$ids[0], 1896134400122], [$ids[504], 1896134400124]] as [$id, $time]) {
            Database::sql("UPDATE {$journal}.`hilos_change_log` SET `created_at` = ? WHERE `id` = ?", [$time, $id], index: 0);
        }
        $filter = new ChangeLogHistoryFilter(since: new DateTimeImmutable('2030-02-01T02:00:00.122+02:00'),
            until: new DateTimeImmutable('2030-02-01T00:00:00.125Z'));
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        try {
            foreach ([[500, 501], [999, 501], [2, 3], [0, 1], [-5, 1]] as [$ceiling, $expected]) {
                $before = self::selectCount();
                $this->assertSame($expected, Hilos::$db->changeLogEntries->historyCount('hilos_user', $filter, $ceiling));
                $this->assertSame(5, self::selectCount() - $before, 'Only dictionary and bounded count SQL, with guard probes');
            }
            foreach ([true, false] as $newestFirst) {
                $expected = $newestFirst ? array_reverse($ids) : $ids;
                foreach ([TableAnchorDirection::After, TableAnchorDirection::Before] as $direction) {
                    $anchor = null;
                    $seen = [];
                    do {
                        $window = Hilos::$db->changeLogEntries->historyWindow('hilos_user', $filter, $newestFirst, $anchor, $direction, 999);
                        $this->assertLessThanOrEqual(50, count($window));
                        if ($window->isEmpty()) {
                            break;
                        }
                        $this->assertSame(range(0, count($window) - 1), array_keys($window->toArray()));
                        $selected = self::historyIds($window);
                        $seen = $direction === TableAnchorDirection::After ? [...$seen, ...$selected] : [...$selected, ...$seen];
                        $edge = ($direction === TableAnchorDirection::After ? $window->last() : $window->first())->entry;
                        $anchor = new ChangeLogHistoryAnchor($edge->createdAt, $edge->id);
                    } while (true);
                    $this->assertSame($expected, $seen, ($newestFirst ? 'DESC' : 'ASC') . ' ' . $direction->value);
                }
                foreach ([0, 1, 50, 450, 500] as $skip) {
                    $this->assertSame(array_slice($expected, $skip, 50), self::historyIds(Hilos::$db->changeLogEntries->historyWindow(
                        'hilos_user', $filter, $newestFirst, null, TableAnchorDirection::After, 50, $skip,
                    )));
                    $this->assertSame(array_reverse(array_slice(array_reverse($expected), $skip, 50)), self::historyIds(
                        Hilos::$db->changeLogEntries->historyWindow(
                            'hilos_user', $filter, $newestFirst, null, TableAnchorDirection::Before, 50, $skip,
                        ),
                    ));
                }
                foreach ([0, 1, 49, 50, 504] as $position) {
                    $entry = Hilos::$db->changeLogEntries->sectionEntry($expected[$position]);
                    $anchor = new ChangeLogHistoryAnchor($entry->createdAt, $entry->id);
                    foreach ([[500, min($position, 501)], [999, min($position, 501)], [2, min($position, 3)],
                        [0, min($position, 1)], [-1, min($position, 1)]] as [$ceiling, $count]) {
                        $this->assertSame($count, Hilos::$db->changeLogEntries->historyCountBefore(
                            'hilos_user', $filter, $newestFirst, $anchor, $ceiling,
                        ));
                    }
                }
            }
            foreach ([0, -1] as $limit) {
                $this->assertTrue(Hilos::$db->changeLogEntries->historyWindow(
                    'hilos_user', $filter, true, null, TableAnchorDirection::After, $limit,
                )->isEmpty());
            }
            $this->assertSame([$ids[504]], self::historyIds(Hilos::$db->changeLogEntries->historyWindow(
                'hilos_user', $filter, true, null, TableAnchorDirection::After, 1, -10,
            )));
            $this->assertTrue(Hilos::$db->changeLogEntries->historyWindow(
                'hilos_user', new ChangeLogHistoryFilter(recordKey: []), true, null, TableAnchorDirection::After, 50, 501,
            )->isEmpty());
            foreach ([1, -1, 501] as $skip) {
                try {
                    Hilos::$db->changeLogEntries->historyWindow('absent_table', $filter, true, $anchor, TableAnchorDirection::After, 0, $skip);
                    $this->fail('Anchor plus original nonzero skip must refuse before any other validation');
                } catch (InvalidArgumentException $failure) {
                    $this->assertSame('Change log skip requires an edge', $failure->getMessage());
                }
            }
            $middle = new ChangeLogHistoryFilter(since: new DateTimeImmutable('2030-02-01T00:00:00.123Z'),
                until: new DateTimeImmutable('2030-02-01T00:00:00.124Z'));
            $this->assertSame(array_reverse(array_slice($ids, 1, 50)), self::historyIds(Hilos::$db->changeLogEntries->historyWindow(
                'hilos_user', $middle, true, null, TableAnchorDirection::Before, 50,
            )));
            $this->assertSame(501, Hilos::$db->changeLogEntries->historyCount('hilos_user', $middle, 5000),
                'The 503 matching rows produce the capped 501 count');
            foreach ([
                [$ids[0], '2030-02-01T00:00:00.122Z', '2030-02-01T00:00:00.123Z'],
                [$ids[504], '2030-02-01T00:00:00.124Z', '2030-02-01T00:00:00.125Z'],
            ] as [$id, $since, $until]) {
                $period = new ChangeLogHistoryFilter(since: new DateTimeImmutable($since), until: new DateTimeImmutable($until));
                $this->assertSame([$id], self::historyIds(Hilos::$db->changeLogEntries->historyWindow(
                    'hilos_user', $period, true, null, TableAnchorDirection::After, 50,
                )));
                $this->assertSame(1, Hilos::$db->changeLogEntries->historyCount('hilos_user', $period));
            }
            $this->assertSame(0, Hilos::$db->changeLogEntries->historyCount('hilos_user', new ChangeLogHistoryFilter(since: $filter->until)));
            $this->assertSame(0, Hilos::$db->changeLogEntries->historyCount('hilos_user', new ChangeLogHistoryFilter(until: $filter->since)));
            $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
            $this->assertSame([], new ReflectionProperty(Objects::class, 'objects')->getValue(Hilos::$db->changeLogEntries->getObjectCollection()));
        } finally {
            Database::useConnection(0);
        }
    }

    /** Negative fractional-second bounds keep since inclusive and until exclusive across the Unix epoch. */
    public function testHistoryPeriodBoundsPreserveNegativeFractionalSeconds(): void
    {
        $receipt = self::receiptWithPeople(3);
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $ids = array_map(static fn(array $row): int => (int)$row['id'], Database::sql(
            "SELECT `id` FROM {$journal}.`hilos_change_log` WHERE `receipt_id` = ? ORDER BY `id`", [$receipt], index: 0,
        )->rows());
        foreach ([[$ids[0], -1500], [$ids[1], -1], [$ids[2], 0]] as [$id, $time]) {
            Database::sql("UPDATE {$journal}.`hilos_change_log` SET `created_at` = ? WHERE `id` = ?", [$time, $id], index: 0);
        }
        foreach ([
            ['1969-12-31T23:59:59.999Z', '1970-01-01T00:00:00Z', [$ids[1]], 1],
            ['1969-12-31T23:59:58Z', '1969-12-31T23:59:59.999Z', [$ids[0]], 1],
            ['1969-12-31T23:59:58.500Z', '1970-01-01T00:00:00.001Z', [$ids[2], $ids[1], $ids[0]], 3],
        ] as [$since, $until, $expected, $count]) {
            $filter = new ChangeLogHistoryFilter(since: new DateTimeImmutable($since), until: new DateTimeImmutable($until));
            $this->assertSame($expected, self::historyIds(Hilos::$db->changeLogEntries->historyWindow(
                'hilos_user', $filter, true, null, TableAnchorDirection::After, 50,
            )), $since . ' / ' . $until);
            $this->assertSame($count, Hilos::$db->changeLogEntries->historyCount('hilos_user', $filter), $since . ' / ' . $until);
        }
    }

    /** Live PK order and types normalize decimal integers, while string bytes and the stored hash remain authoritative. */
    public function testHistoryRecordKeysUseLiveTypesOrderAndStoredHash(): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $integerKey = [-7, -300, 17, -90000, PHP_INT_MIN];
        $tables = [
            ['hilos_collections_history_keys', ['0007', ...$integerKey], ['0007', '-0007', '-00300', '00017', '-00090000', (string)PHP_INT_MIN]],
            ['hilos_collections_history_string', ['0007'], ['0007']],
        ];
        foreach ($tables as [$table, $key, $normalized]) {
            Database::sql("INSERT INTO {$journal}.`hilos_change_log_table` (`name`) VALUES (?)", [$table], index: 0);
            $tableId = Database::lastInsertId(0);
            $placeholders = implode(', ', array_fill(0, count($key), '?'));
            Database::sql("INSERT INTO {$journal}.`hilos_change_log`"
                . ' (`created_at`, `table_id`, `record_key`, `record_key_hash`, `mutation_type`)'
                . " VALUES (1896220800123, ?, ?, UNHEX(SHA2(JSON_ARRAY({$placeholders}), 256)), 'delete')",
                [$tableId, json_encode($key), ...$key], index: 0);
            $entryId = Database::lastInsertId(0);
            Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
            try {
                foreach ([$key, $normalized] as $candidate) {
                    $filter = new ChangeLogHistoryFilter(recordKey: $candidate);
                    $this->assertSame([$entryId], self::historyIds(Hilos::$db->changeLogEntries->historyWindow(
                        $table, $filter, true, null, TableAnchorDirection::After, 50,
                    )));
                    $this->assertSame(1, Hilos::$db->changeLogEntries->historyCount($table, $filter));
                    $this->assertSame(1, Hilos::$db->changeLogEntries->historyCountBefore($table, $filter, true,
                        new ChangeLogHistoryAnchor(1896220800122, $entryId)));
                    $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
                }
                $differentString = $normalized;
                $differentString[0] = '7';
                $this->assertSame(0, Hilos::$db->changeLogEntries->historyCount($table, new ChangeLogHistoryFilter(recordKey: $differentString)));
                Database::sql("UPDATE {$journal}.`hilos_change_log` SET `record_key` = '[\"decoy stored JSON\"]' WHERE `id` = ?",
                    [$entryId], index: 0);
                $this->assertSame(1, Hilos::$db->changeLogEntries->historyCount($table, new ChangeLogHistoryFilter(recordKey: $normalized)));
                Database::sql("UPDATE {$journal}.`hilos_change_log` SET `record_key_hash` = NULL WHERE `id` = ?", [$entryId], index: 0);
                $this->assertSame(0, Hilos::$db->changeLogEntries->historyCount($table, new ChangeLogHistoryFilter(recordKey: $normalized)));
                $this->assertSame([$entryId], self::historyIds(Hilos::$db->changeLogEntries->historyWindow(
                    $table, new ChangeLogHistoryFilter(), true, null, TableAnchorDirection::After, 50,
                )), 'No current business row is needed to read its saved history');
            } finally {
                Database::useConnection(0);
            }
        }
        $person = Hilos::$db->users->actions->createWithName('History integer PK')->id;
        foreach ([[$person], [(string)$person], ['000' . $person]] as $key) {
            $this->assertSame(1, Hilos::$db->changeLogEntries->historyCount('hilos_user', new ChangeLogHistoryFilter(recordKey: $key)));
        }
        foreach ([[], [1, 2], ['9223372036854775808'], ['-9223372036854775809'], ['+1'], ['1.0'], ['1e0'], [' 1'], ['']] as $key) {
            Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
            try {
                Hilos::$db->changeLogEntries->historyCount('hilos_user', new ChangeLogHistoryFilter(recordKey: $key));
                $this->fail('Invalid live integer key must refuse');
            } catch (InvalidArgumentException $failure) {
                $this->assertSame(count($key) !== 1 ? 'Record key does not match the live primary key of hilos_user'
                    : 'Record key hilos_user.id is not an integer', $failure->getMessage());
                $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
            } finally {
                Database::useConnection(0);
            }
        }
        foreach (['0', '-0000', '-0007', (string)PHP_INT_MAX] as $key) {
            $this->assertSame(0, Hilos::$db->changeLogEntries->historyCount('hilos_user', new ChangeLogHistoryFilter(recordKey: [$key])));
        }
    }

    /** Field filters admit updates only, bind literal names and require both parts of the partitioned entry key. */
    public function testHistoryFieldPredicateAndPresenceValues(): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql("INSERT INTO {$journal}.`hilos_change_log_table` (`name`) VALUES ('history_field_fixture')", index: 0);
        $tableId = Database::lastInsertId(0);
        $ids = [];
        foreach (['create', 'update', 'delete', 'update'] as $mutation) {
            Database::sql("INSERT INTO {$journal}.`hilos_change_log` (`created_at`, `table_id`, `record_key`, `mutation_type`)"
                . " VALUES (1896307200123, ?, '[7]', ?)", [$tableId, $mutation], index: 0);
            $ids[] = Database::lastInsertId(0);
        }
        $field = "literal !%_ ' OR 1=1 --";
        Database::sql("INSERT INTO {$journal}.`hilos_change_log_field` (`table_id`, `name`) VALUES (?, ?)", [$tableId, $field], index: 0);
        $fieldId = Database::lastInsertId(0);
        foreach ($ids as $i => $id) {
            Database::sql("INSERT INTO {$journal}.`hilos_change_log_change`"
                . ' (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)'
                . " VALUES (?, ?, ?, 'inline', 1, 1, NULL, '', ?)",
                [$i === 3 ? 1896307200122 : 1896307200123, $id, $fieldId, 'history-InLine'], index: 0);
        }
        $expected = [
            [$field, 'inline', true, true, null, '', false, 'history-InLine'],
            ['absent_null', 'inline', false, true, null, null, false, null],
            ['empty_absent', 'inline', true, false, '', null, false, null],
            ['personal_fact', 'fact', true, true, null, null, false, null],
            ['omitted_long', 'long', true, true, null, null, true, 'history-LONG'],
        ];
        foreach (array_slice($expected, 1) as [$name, $kind, $oldPresent, $newPresent, $old, $new, , $customTriggerName]) {
            Database::sql("INSERT INTO {$journal}.`hilos_change_log_field` (`table_id`, `name`) VALUES (?, ?)", [$tableId, $name], index: 0);
            $nextField = Database::lastInsertId(0);
            Database::sql("INSERT INTO {$journal}.`hilos_change_log_change`"
                . ' (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)'
                . " VALUES (1896307200123, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$ids[1], $nextField, $kind, (int)$oldPresent, (int)$newPresent, $old, $new, $customTriggerName], index: 0);
            if ($kind === 'long') {
                $change = Database::lastInsertId(0);
                Database::sql("INSERT INTO {$journal}.`hilos_change_log_value` (`created_at`, `change_id`, `old_value`, `new_value`)"
                    . " VALUES (1896307200123, ?, ?, ?)", [$change, str_repeat('Old ', 3000), str_repeat('New ', 3000)], index: 0);
            }
        }
        $filter = new ChangeLogHistoryFilter(field: $field);
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        try {
            $window = Hilos::$db->changeLogEntries->historyWindow('history_field_fixture', $filter, true, null, TableAnchorDirection::After, 50);
            $this->assertSame([$ids[1]], self::historyIds($window));
            $this->assertSame($expected, array_map(
                static fn($change): array => array_values(get_object_vars($change)), $window->first()->entry->changes,
            ));
            $this->assertNull($window->first()->receipt);
            $this->assertSame(1, Hilos::$db->changeLogEntries->historyCount('history_field_fixture', $filter));
            $anchor = new ChangeLogHistoryAnchor($window->first()->entry->createdAt, $ids[1]);
            foreach ([true, false] as $newestFirst) {
                $this->assertSame(0, Hilos::$db->changeLogEntries->historyCountBefore('history_field_fixture', $filter, $newestFirst, $anchor));
            }
            $this->assertSame(0, Hilos::$db->changeLogEntries->historyCount('history_field_fixture', new ChangeLogHistoryFilter(field: 'literal')));
            $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
        } finally {
            Database::useConnection(0);
        }
    }

    /** Actor and subject soft ids survive deletion; literal name search and labels reread warmed people afresh. */
    public function testHistoryPersonFiltersUseFreshNamesAndAllMatches(): void
    {
        $actor = Hilos::$db->users->actions->createWithName('History Élodie !%_ actor')->id;
        $other = Hilos::$db->users->actions->createWithName('History unrelated person')->id;
        $warmed = Hilos::$db->users[$actor];
        $actorReceipt = self::attributedReceipt(JournalReceiptData::web($actor, null, null, 'history.actor', null));
        $subjectReceipt = self::attributedReceipt(JournalReceiptData::web(null, $actor, null, 'history.subject', null));
        self::attributedReceipt(JournalReceiptData::web($other, null, null, 'history.other', null));
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $expected = array_map(static fn(array $row): int => (int)$row['id'], Database::sql(
            "SELECT `id` FROM {$journal}.`hilos_change_log` WHERE `receipt_id` IN (?, ?) ORDER BY `created_at` DESC, `id` DESC",
            [$actorReceipt, $subjectReceipt], index: 0,
        )->rows());
        $this->assertCount(2, $expected);
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        try {
            foreach ([(string)$actor, '#' . $actor, '000' . $actor, '#000' . $actor,
                'history eLODIE', '!', '%', '_', '!%_'] as $who) {
                $filter = new ChangeLogHistoryFilter(who: $who);
                $window = Hilos::$db->changeLogEntries->historyWindow('hilos_user', $filter, true, null, TableAnchorDirection::After, 50);
                $this->assertSame($expected, self::historyIds($window), $who);
                $this->assertSame(2, Hilos::$db->changeLogEntries->historyCount('hilos_user', $filter), $who);
                $this->assertSame(1, Hilos::$db->changeLogEntries->historyCountBefore('hilos_user', $filter, true,
                    new ChangeLogHistoryAnchor($window->last()->entry->createdAt, $window->last()->entry->id)), $who);
            }
            foreach (['9223372036854775808', '#999999999999999999999999', 'Absent history person', "' OR 1=1 --"] as $who) {
                $filter = new ChangeLogHistoryFilter(who: $who);
                $this->assertSame(0, Hilos::$db->changeLogEntries->historyCount('hilos_user', $filter));
                $this->assertTrue(Hilos::$db->changeLogEntries->historyWindow(
                    'hilos_user', $filter, true, null, TableAnchorDirection::After, 50,
                )->isEmpty());
            }
            $beforeRename = Hilos::$db->changeLogEntries->historyWindow('hilos_user', new ChangeLogHistoryFilter(who: (string)$actor),
                true, null, TableAnchorDirection::After, 50);
            Database::sql("UPDATE `hilos_user` SET `name` = 'History renamed person' WHERE `id` = ?", [$actor], index: 0);
            $this->assertSame(0, Hilos::$db->changeLogEntries->historyCount('hilos_user', new ChangeLogHistoryFilter(who: '!%_')));
            $renamed = Hilos::$db->changeLogEntries->historyWindow('hilos_user', new ChangeLogHistoryFilter(who: 'History renamed'),
                true, null, TableAnchorDirection::After, 50);
            $this->assertSame($expected, self::historyIds($renamed));
            $this->assertSame('History renamed person', $renamed->last()->receipt->actor->label);
            $this->assertSame('History Élodie !%_ actor', $beforeRename->last()->receipt->actor->label);
            $this->assertSame('History Élodie !%_ actor', $warmed->name);
            Database::sql('DELETE FROM `hilos_user` WHERE `id` = ?', [$actor], index: 0);
            $deleted = Hilos::$db->changeLogEntries->historyWindow('hilos_user', new ChangeLogHistoryFilter(who: '#000' . $actor),
                true, null, TableAnchorDirection::After, 50);
            $this->assertSame($expected, self::historyIds($deleted));
            $this->assertSame('Deleted user #' . $actor, $deleted->last()->receipt->actor->label);
            $this->assertTrue($deleted->last()->receipt->actor->deleted);
            $this->assertSame('Deleted user #' . $actor, $deleted->first()->receipt->subject->label);
            $this->assertSame(0, Hilos::$db->changeLogEntries->historyCount('hilos_user', new ChangeLogHistoryFilter(who: 'History renamed')));
            for ($i = 0; $i <= 500; $i++) {
                Database::sql('INSERT INTO `hilos_user` (`name`) VALUES (?)', ['History many matches ' . $i], index: 0);
            }
            $lastMatch = Database::lastInsertId(0);
            $lastReceipt = self::attributedReceipt(JournalReceiptData::web(null, $lastMatch, null, 'history.last-match', null));
            $lastEntry = (int)Database::sql("SELECT `id` FROM {$journal}.`hilos_change_log` WHERE `receipt_id` = ?",
                [$lastReceipt], index: 0)->field('id');
            $filter = new ChangeLogHistoryFilter(who: 'History many matches');
            $this->assertSame([$lastEntry], self::historyIds(Hilos::$db->changeLogEntries->historyWindow(
                'hilos_user', $filter, true, null, TableAnchorDirection::After, 50,
            )));
            $this->assertSame(1, Hilos::$db->changeLogEntries->historyCount('hilos_user', $filter));
            $this->assertSame($expected, self::historyIds(Hilos::$db->changeLogEntries->historyWindow(
                'hilos_user', new ChangeLogHistoryFilter(who: (string)$actor), true, null, TableAnchorDirection::After, 50,
            )), 'Person filtering precedes the window limit even after more than 500 newer nonmatching rows');
            $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
        } finally {
            Database::useConnection(0);
        }
    }

    /** Real long-value trigger entries remain readable after business deletion, without retrieving their bodies. */
    public function testHistoryOmitsLongBodiesAndKeepsBareAndMissingReceiptRows(): void
    {
        $old = str_repeat('History old Я ', 1000);
        $new = str_repeat('History new Ж ', 1000);
        $receipt = JournalReceiptScope::run(JournalReceiptData::cli('history.long', null), static function () use ($old, $new): int {
            Database::sql('INSERT INTO `hilos_moderation_rule` (`kind`, `rule`) VALUES (?, ?)', [ChatModerationKindKey::MESSAGE, $old], index: 0);
            $ruleId = Database::lastInsertId(0);
            Database::sql('UPDATE `hilos_moderation_rule` SET `rule` = ? WHERE `id` = ?', [$new, $ruleId], index: 0);
            Database::sql('DELETE FROM `hilos_moderation_rule` WHERE `id` = ?', [$ruleId], index: 0);
            return JournalReceiptScope::currentId();
        });
        $filter = new ChangeLogHistoryFilter();
        $window = Hilos::$db->changeLogEntries->historyWindow('hilos_moderation_rule', $filter, false, null, TableAnchorDirection::After, 50);
        $this->assertSame(['create', 'update', 'delete'], array_map(
            static fn(ChangeLogHistoryRow $row): string => $row->entry->mutation, $window->toArray(),
        ));
        $this->assertSame([], $window->first()->entry->changes);
        $this->assertSame(['rule', 'long', true, true, null, null, true, null], array_values(get_object_vars($window->get(1)->entry->changes[0])));
        $this->assertSame(['rule', 'long', true, true, $old, $new, false, null], array_values(get_object_vars(
            Hilos::$db->changeLogEntries->sectionEntry($window->get(1)->entry->id)->changes[0],
        )));
        $fields = array_column($window->last()->entry->changes, null, 'field');
        $this->assertSame(['kind', 'inline', true, false, ChatModerationKindKey::MESSAGE, null, false, null],
            array_values(get_object_vars($fields['kind'])));
        $this->assertSame(['rule', 'long', true, false, null, null, true, null], array_values(get_object_vars($fields['rule'])));
        foreach ($window as $row) {
            $this->assertSame($receipt, $row->receipt->id);
            $this->assertSame('history.long', $row->receipt->action);
            $this->assertFalse(property_exists($row->receipt, 'entryCount'));
        }
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql("UPDATE {$journal}.`hilos_change_log` SET `receipt_id` = NULL WHERE `id` = ?", [$window->first()->entry->id], index: 0);
        Database::sql("DELETE FROM {$journal}.`hilos_change_log_receipt` WHERE `id` = ?", [$receipt], index: 0);
        $withoutHeaders = Hilos::$db->changeLogEntries->historyWindow(
            'hilos_moderation_rule', $filter, false, null, TableAnchorDirection::After, 50,
        );
        $this->assertSame(self::historyIds($window), self::historyIds($withoutHeaders));
        foreach ($withoutHeaders as $index => $row) {
            $this->assertNull($row->receipt);
            $this->assertSame($index === 0 ? null : $receipt, $row->entry->receiptId);
        }
        $this->assertSame(3, Hilos::$db->changeLogEntries->historyCount('hilos_moderation_rule', $filter));
        $this->assertSame(0, Hilos::$db->changeLogEntries->historyCount('hilos_moderation_rule', new ChangeLogHistoryFilter(who: '0')));
    }

    /** A row disappearing after selection leaves a dense snapshot of the remaining selected ids. */
    public function testHistorySkipsRowsThatVanishBeforeHydration(): void
    {
        self::receiptWithPeople(3);
        $original = Hilos::$db->changeLogEntries->getObjectCollection();
        $before = Hilos::$db->changeLogEntries->historyWindow(
            'hilos_user', new ChangeLogHistoryFilter(), true, null, TableAnchorDirection::After, 50,
        );
        Hilos::$db->changeLogEntries->setObjectCollection(VanishingHistoryEntryObjects::initDB(Objects::LAZY_STRATEGY_KEY));
        try {
            $window = Hilos::$db->changeLogEntries->historyWindow(
                'hilos_user', new ChangeLogHistoryFilter(), true, null, TableAnchorDirection::After, 50,
            );
            $this->assertSame(array_slice(self::historyIds($before), 1), self::historyIds($window));
            $this->assertSame(range(0, count($window) - 1), array_keys($window->toArray()));
            $this->assertCount(count($before) - 1, $window);
        } finally {
            Hilos::$db->changeLogEntries->setObjectCollection($original);
        }
    }

    /** Selection, dictionary, person filtering and header SQL failures propagate with the ambient index preserved. */
    public function testHistorySqlFailuresPreserveTheAmbientConnection(): void
    {
        $person = Hilos::$db->users->actions->createWithName('History SQL failure person')->id;
        self::attributedReceipt(JournalReceiptData::web($person, null, null, 'history.failure', null));
        $anchor = new ChangeLogHistoryAnchor(1893456000123, 1);
        foreach ([
            [HilosDbContext::changeLogEntries, MissingSectionEntryObjects::class, 'hilos_missing_section_entry', null],
            [HilosDbContext::changeLogTables, MissingSectionTableObjects::class, 'hilos_missing_section_table', null],
            [HilosDbContext::users, MissingUserProjectionObjects::class, 'hilos_missing_users_projection', 'History SQL failure'],
            [HilosDbContext::users, MissingUserProjectionObjects::class, 'hilos_missing_users_projection', (string)$person],
            [HilosDbContext::changeLogReceipts, MissingSectionReceiptObjects::class, 'hilos_missing_section_receipt', (string)$person],
        ] as [$key, $objects, $missingTable, $who]) {
            $original = Hilos::$db->{$key}->getObjectCollection();
            Hilos::$db->{$key}->setObjectCollection($objects::initDB(Objects::LAZY_STRATEGY_KEY));
            Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
            try {
                $filter = new ChangeLogHistoryFilter(who: $who);
                foreach ([
                    static fn () => Hilos::$db->changeLogEntries->historyWindow('hilos_user', $filter, true, null, TableAnchorDirection::After, 50),
                    static fn () => Hilos::$db->changeLogEntries->historyCount('hilos_user', $filter),
                    static fn () => Hilos::$db->changeLogEntries->historyCountBefore('hilos_user', $filter, true, $anchor),
                ] as $index => $read) {
                    if (($key === HilosDbContext::changeLogReceipts || ($key === HilosDbContext::users && $who === (string)$person))
                        && $index !== 0) {
                        continue; // Counts use the binding's receipt table, while hydration uses the receipt collection.
                    }
                    try {
                        $read();
                        $this->fail('History must expose its real SQL refusal');
                    } catch (TableNotFoundException $failure) {
                        $this->assertStringContainsString($missingTable, $failure->getMessage());
                    }
                    $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
                }
            } finally {
                Hilos::$db->{$key}->setObjectCollection($original);
                Database::useConnection(0);
            }
        }
    }

    /** The archive batch report sorts rows by month ascending, formats filenames, and answers through the owner. */
    public function testChangeLogBatchReportOrdersRowsAndAnswersThroughOwner(): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql("DELETE FROM {$journal}.`hilos_change_log_batch`", index: 0);
        foreach ([
            ['2026-03', ChangeLogBatchState::Returned->value, 1, 2],
            ['2026-01', ChangeLogBatchState::Archived->value, 0, 1],
            ['2026-02', ChangeLogBatchState::Transferring->value, 0, 1],
            ['2026-04', ChangeLogBatchState::Returning->value, 0, 0],
        ] as [$month, $state, $protectedFromNight, $fileVersion]) {
            Database::sql(
                "INSERT INTO {$journal}.`hilos_change_log_batch`"
                . ' (`month`, `state`, `protected_from_night`, `entries`, `database_bytes`, `file_version`, `open_receipts`)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$month, $state, $protectedFromNight, 0, 0, $fileVersion, '[]'],
                index: 0,
            );
        }

        $expectedJson = '{"batches":['
            . '{"month":"2026-01","state":"archived","protectedFromNight":false,"file":"2026-01.v1.jsonl.gz"},'
            . '{"month":"2026-02","state":"transferring","protectedFromNight":false,"file":"2026-02.v1.jsonl.gz"},'
            . '{"month":"2026-03","state":"returned","protectedFromNight":true,"file":"2026-03.v2.jsonl.gz"},'
            . '{"month":"2026-04","state":"returning","protectedFromNight":false,"file":null}'
            . '],"liveMonths":[]}';

        $rows = Hilos::$db->changeLogBatches->queryPageItems(new TableQueryDTO())[TableConstants::RESULT_KEY_ROWS];
        $directPayload = ChangeLogBatchReport::payload($rows, []);
        $this->assertSame($expectedJson, json_encode($directPayload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $previousRouter = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
        try {
            $agent = new DemoHilosChangeLogArchiverAgent();
            $agent->onSignalCommand(
                new CommandRequestDTO('cid', CliCommands::CHANGE_LOG_TEST_BATCHES),
                '',
                CliCommands::CHANGE_LOG_TEST_BATCHES,
            );
            $reply = self::consumeSingleCommandReply('cid');
            $this->assertTrue($reply->isOk());
            $this->assertSame($directPayload, $reply->payload);
            $this->assertSame($expectedJson, json_encode($reply->payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            Database::sql("DELETE FROM {$journal}.`hilos_change_log_batch`", index: 0);
            $emptyRows = Hilos::$db->changeLogBatches->queryPageItems(new TableQueryDTO())[TableConstants::RESULT_KEY_ROWS];
            $emptyPayload = ChangeLogBatchReport::payload($emptyRows, []);
            $this->assertSame('{"batches":[],"liveMonths":[]}', json_encode($emptyPayload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            $agent->onSignalCommand(
                new CommandRequestDTO('cid-empty', CliCommands::CHANGE_LOG_TEST_BATCHES),
                '',
                CliCommands::CHANGE_LOG_TEST_BATCHES,
            );
            $emptyReply = self::consumeSingleCommandReply('cid-empty');
            $this->assertTrue($emptyReply->isOk());
            $this->assertSame($emptyPayload, $emptyReply->payload);
            $this->assertSame('{"batches":[],"liveMonths":[]}', json_encode($emptyReply->payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } finally {
            Hilos::$sr = $previousRouter;
        }
    }

    /**
     * @param string $correlationId Expected command correlation identifier
     * @return CommandReplyDTO The single COMMAND_REPLY queued for the command
     */
    private static function consumeSingleCommandReply(string $correlationId): CommandReplyDTO
    {
        $signals = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $signals[] = $signal;
        }
        self::assertCount(1, $signals);
        self::assertSame(SignalTypeConstants::COMMAND_REPLY, $signals[0]->signalType->getType());
        self::assertSame($correlationId, $signals[0]->signalName->getName());
        self::assertInstanceOf(CommandReplyDTO::class, $signals[0]->data);
        self::assertSame($correlationId, $signals[0]->data->correlationId);

        return $signals[0]->data;
    }

    /**
     * @param ChangeLogReadCollection<ChangeLogHistoryRow> $window Dense history snapshot
     * @return list<int> Selected entry ids in canonical order
     */
    private static function historyIds(ChangeLogReadCollection $window): array
    {
        $ids = [];
        foreach ($window as $row) {
            $ids[] = $row->entry->id;
        }
        return $ids;
    }

    /**
     * @param ChangeLogReadCollection<ChangeLogFeedItem> $window Selected feed snapshot
     * @return list<string> Complete source identities in window order
     */
    private static function feedKeys(ChangeLogReadCollection $window): array
    {
        $keys = [];
        foreach ($window as $row) {
            $keys[] = $row->kind->value . ':' . ($row->receipt?->id ?? $row->entry->id);
        }
        return $keys;
    }

    /**
     * @param JournalReceiptData $attribution Fixture attribution
     * @return int Receipt with one real trigger-written user entry
     */
    private static function attributedReceipt(JournalReceiptData $attribution): int
    {
        return JournalReceiptScope::run($attribution, static function (): int {
            Hilos::$db->users->actions->createWithName('Receipt attributed person');
            return JournalReceiptScope::currentId();
        });
    }

    /**
     * @param int $count Number of real trigger-written create entries
     * @return int Nonempty receipt whose users and journal rows share the managed rollback root
     */
    private static function receiptWithPeople(int $count): int
    {
        return JournalReceiptScope::run(
            JournalReceiptData::web(12, 13, 14, 'section.portions', 'fixture-agent'),
            static function () use ($count): int {
                for ($i = 0; $i < $count; $i++) {
                    Hilos::$db->users->actions->createWithName('Section portion person ' . $i);
                }
                return JournalReceiptScope::currentId();
            },
        );
    }

    /** @return int SELECT statements actually executed on the Entity's row connection */
    private static function selectCount(): int
    {
        return (int)Database::sql("SHOW SESSION STATUS LIKE 'Com_select'", index: 0)->field('Value');
    }
}

/** Preserves the real Entity binding while directing inherited projections at an absent table. */
final class MissingUserProjectionObjects extends ObjectUsers
{
    /** @return string Absent table used to provoke a real SQL failure without DDL */
    public function getTableName(): string
    {
        return 'hilos_missing_users_projection';
    }
}

/** Deletes one selected row at the hydration boundary to exercise concurrent disappearance. */
final class VanishingHistoryEntryObjects extends ObjectChangeLogEntries
{
    /**
     * @param list<int> $ids Selected entry ids
     * @param bool $includeLong Whether to include long-value bodies
     * @param ?array<int, string> $openReceiptMonths Archive facts from the enclosing snapshot
     * @return ChangeLogReadCollection<ChangeLogEntry> Remaining entries keyed by id
     */
    public function sectionEntriesByIds(array $ids, bool $includeLong, ?array $openReceiptMonths = null): ChangeLogReadCollection
    {
        if ($ids !== []) {
            $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
            Database::sql("DELETE FROM {$journal}.`hilos_change_log` WHERE `id` = ?", [$ids[0]], index: 0);
        }
        return parent::sectionEntriesByIds($ids, $includeLong, $openReceiptMonths);
    }
}

/** Keeps the real journal Entity binding while provoking an inherited section read failure without DDL. */
final class MissingSectionEntryObjects extends ObjectChangeLogEntries
{
    /** @return string Absent journal table used for a real SQL refusal */
    public function getTableName(): string
    {
        return 'hilos_missing_section_entry';
    }
}

/** Uses the real journal Entity binding while provoking SQL failure without fixture DDL. */
final class MissingSectionReceiptObjects extends ObjectChangeLogReceipts
{
    /** @return string Absent journal receipt table used for real SQL refusal */
    public function getTableName(): string
    {
        return 'hilos_missing_section_receipt';
    }
}

/** Uses real mounted collections while substituting only the Entity declarations inspected by metadata readers. */
final class CollectionsMetadataDbContext extends HilosDbContext
{
    /** @var ?array<string, class-string<Entity>> Explicit declarations, or the real mounted registry */
    public ?array $metadataEntities = null;

    /** @return array<string, class-string<Entity>> The case's schema declarations */
    public function getMountedEntities(): array
    {
        return $this->metadataEntities ?? parent::getMountedEntities();
    }
}

/** A live never-written project table whose noise column is fully classified. */
class CollectionsMetadataProbeEntity extends Entity
{
    public const string _table = 'hilos_collections_metadata_probe';
    public const bool _journaled = true;
    public const string _primary = 'id';
    public const array _columns = ['id', 'noisy_counter'];
    public const array _types = ['id' => PhpType::INTEGER->value, 'noisy_counter' => PhpType::INTEGER->value];
    public const array _journalNoise = ['noisy_counter' => 'Fixture counter changes automatically'];
    public const array _pii = [];
    public const array _piiNotPersonal = ['id', 'noisy_counter'];

    public int $id;
    public int $noisy_counter;
}

/** The dropped table still has a mounted declaration and may have a historical dictionary name. */
final class CollectionsMetadataDroppedEntity extends CollectionsMetadataProbeEntity
{
    public const string _table = 'hilos_collections_metadata_dropped';
}

/** A declaration whose nonexistent noise column must fail after the metadata reader selects primary. */
final class CollectionsInvalidMetadataProbeEntity extends CollectionsMetadataProbeEntity
{
    public const array _journalNoise = ['absent_column' => 'Invalid fixture declaration'];
}

/** Uses the actual journal binding but directs catalog activity reads to an absent table. */
final class MissingSectionTableObjects extends ObjectChangeLogTables
{
    /** @return string Missing dictionary table used to provoke a real SQL failure */
    public function getTableName(): string
    {
        return 'hilos_missing_section_table';
    }
}
