<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Constants\ChatEventType;
use Demo\Chat\Tests\Fixtures\ChatDatabasePair;
use Demo\Chat\Tests\Fixtures\TriggerFixtureState;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Backup\Anonymization\AnonymizationStrategy;
use Hilos\Backup\Anonymization\AnonymizationStartupGuard;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Backup\BackupConstants;
use Hilos\Backup\BackupConnectionMeta;
use Hilos\Backup\BackupCreator;
use Hilos\Backup\BackupMetadata;
use Hilos\Backup\BackupRestorer;
use Hilos\Backup\BackupScope;
use Hilos\Backup\BackupStatus;
use Hilos\Backup\BackupVerifier;
use Hilos\Backup\Exception\RestoreFailedException;
use Hilos\Backup\RestoreEnvDecision;
use Hilos\Backup\RestoreEnvGuard;
use Hilos\Backup\RestorePhase;
use Hilos\Constants\AppEnv;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\ChangeLog\Archive\ChangeLogArchiveBoundary;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchFile;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\ChangeLog\JournalTriggerFile;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerGenerator;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionConfig;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Migration;
use Hilos\Database\Object\Collection\ChangeLogBatches;
use Hilos\Database\Schema\Schema;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\HilosException;
use Closure;
use Error;
use Hilos\Tests\Fixtures\TriggerCatalog;
use JsonException;
use mysqli;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/** Real dump/import of chat's two databases, with the original pair restored after every case. */
final class ChangeLogRestoreIntegrationTest extends IntegrationTestCase
{
    private const string BASELINE_ID = '2026-10-10_00-00-00';

    private const string ARCHIVE_ID = '2026-10-10_00-00-01';

    private const array VISIBILITY_PRIVILEGES = ['EVENT', 'SELECT', 'SHOW VIEW', 'TRIGGER'];

    private const string BATCH_MONTH = '2026-09';

    /** @var list<string> Exact journal schema, including tables that may carry no rows */
    private const array JOURNAL_TABLES = [
        'hilos_change_log',
        'hilos_change_log_batch',
        'hilos_change_log_batch_return_chunk',
        'hilos_change_log_change',
        'hilos_change_log_field',
        'hilos_change_log_receipt',
        'hilos_change_log_table',
        'hilos_change_log_value',
    ];

    /** Frozen verdicts from Code Base 2c7177fff: ChangeLogTablesWithoutEntity::pii(). */
    private const array LEGACY_PII = [
        'hilos_change_log_table' => [],
        'hilos_change_log_field' => [],
        'hilos_change_log_receipt' => [
            'actor_user_id' => AnonymizationStrategy::NULLIFY,
            'subject_user_id' => AnonymizationStrategy::NULLIFY,
            'session_id' => AnonymizationStrategy::NULLIFY,
            'agent' => AnonymizationStrategy::MASK,
            'source' => AnonymizationStrategy::MASK,
        ],
        'hilos_change_log' => [
            'record_key' => AnonymizationStrategy::MASK,
            'record_key_hash' => AnonymizationStrategy::NULLIFY,
        ],
        'hilos_change_log_change' => ['old_value' => AnonymizationStrategy::MASK, 'new_value' => AnonymizationStrategy::MASK],
        'hilos_change_log_value' => ['old_value' => AnonymizationStrategy::MASK, 'new_value' => AnonymizationStrategy::MASK],
    ];

    /** Non-personal columns from the pre-transfer provider, plus the custom trigger name. */
    private const array EXPECTED_NOT_PERSONAL = [
        'hilos_change_log_table' => ['id', 'name'],
        'hilos_change_log_field' => ['id', 'table_id', 'name'],
        'hilos_change_log_receipt' => ['id', 'created_at', 'channel', 'action', 'open_handovers'],
        'hilos_change_log' => ['id', 'created_at', 'receipt_id', 'table_id', 'mutation_type'],
        'hilos_change_log_change' => ['id', 'created_at', 'log_id', 'field_id', 'kind', 'old_present', 'new_present', 'custom_trigger_name'],
        'hilos_change_log_value' => ['id', 'created_at', 'change_id'],
    ];

    private string $storeRoot = '';

    private string|false $previousBackupDir = false;

    private ?FsContext $previousFs = null;

    private ?BackupMetadata $baseline = null;

    private ?TriggerFixtureState $triggerFixture = null;

    /** @var list<array<string, mixed>> Primary trigger definitions before the case */
    private array $originalTriggers = [];

    /** @var array<int, array<string, list<array<string, mixed>>>> Original rows in both databases */
    private array $originalContents = [];

    /** @var array<int, array<string, string>> Original table definitions in both physical schemas */
    private array $originalDefinitions = [];

    private ?DatabaseConnectionConfig $ordinaryJournal = null;

    private ?ChatDatabasePair $historicalPair = null;

    /**
     * Test-local DBA leases; neither database accounts nor these handles are application DB/RT rows.
     *
     * @var array<int, array{
     *     indices: list<int>, currentIndex: int, configs: array<int, DatabaseConnectionConfig>,
     *     connected: array<int, bool>, sessions: array<int, array<string, mixed>>,
     *     control: ?mysqli, account: ?string,
     *     prior: ?array{privileges: list<string>, clauses: list<string>}, added: list<string>, refresh: bool,
     *     rootPassword: string, grantsRestored: bool, restoredSlots: array<int, true>
     * }>
     */
    private array $visibilityLeases = [];

    /**
     * The journal rolls back with the data, without recording the anonymizer's writes.
     * Restore reinstalls the project trigger from its file alongside the service triggers.
     *
     * @throws HilosException When a dump, restore or database query fails
     */
    public function testFullRestoreAnonymizesBeforeInstallingTriggers(): void
    {
        $this->prepareStandBaseline();
        $this->assertInstalledTriggersMatchFiles();
        $previousTriggerPath = JournalTriggerFiles::path();
        $triggerPath = $this->storeRoot . '/triggers';
        $customTriggerName = 'custom_restore_probe';

        try {
            FsPath::ensureDirectory($triggerPath, 0700);
            foreach (FsPath::entries($previousTriggerPath) as $file) {
                FsPath::copy($previousTriggerPath . '/' . $file, $triggerPath . '/' . $file);
            }
            FsPath::write($triggerPath . '/' . $customTriggerName . '.sql', <<<SQL
                -- valid from migration #0
                CREATE TRIGGER `{$customTriggerName}` AFTER UPDATE ON `hilos_user`
                FOR EACH ROW BEGIN
                    DO 0;
                END;

                SQL);
            JournalTriggerFiles::setPath($triggerPath);
            JournalTriggerInstaller::apply();
            $this->assertInstalledTriggersMatchFiles($customTriggerName);

            $userId = JournalReceiptScope::run(JournalReceiptData::cli('test:change-log:restore', null), static function (): int {
                Database::sql('INSERT INTO `hilos_user` (`name`) VALUES (?)', ['Archive person']);
                $id = Database::lastInsertId();
                Database::sql('UPDATE `hilos_user` SET `name` = ? WHERE `id` = ?', ['Archived name', $id]);
                return $id;
            });
            $this->seedEveryJournalField();
            $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
            Database::sql("INSERT INTO {$journal}.`hilos_change_log_batch` (`month`, `state`, `file_bytes`) VALUES (?, ?, ?)",
                [self::BATCH_MONTH, ChangeLogBatchState::Archived->value, 8192]);
            $registry = PiiRegistry::collect();
            foreach (self::LEGACY_PII as $table => $strategies) {
                $this->assertSame($strategies, $registry->strategiesFor(ChangeLogDatabase::CONNECTION_INDEX, $table), $table);
                $this->assertSame(
                    self::EXPECTED_NOT_PERSONAL[$table],
                    $registry->notPersonalColumns(ChangeLogDatabase::CONNECTION_INDEX, $table),
                );
                $this->assertNull($registry->strategiesFor(DatabaseConnectionDefaults::PRIMARY_INDEX, $table), $table);
            }
            $archivedRows = $this->journalRows();
            new BackupCreator()->create(self::ARCHIVE_ID, BackupScope::FULL);
            $archivedCounts = $this->journalCounts();
            $this->assertGreaterThan(0, $archivedCounts['hilos_change_log']);
            $this->assertGreaterThan(0, $archivedCounts['hilos_change_log_change']);
            $this->assertGreaterThan(0, $archivedCounts['hilos_change_log_receipt']);
            $this->assertArchiveHasNoTriggers(BackupScope::FULL);

            Database::sql('UPDATE `hilos_user` SET `name` = ?, `admin` = 1 WHERE `id` = ?', ['Written after archive', $userId]);
            Database::sql("UPDATE {$journal}.`hilos_change_log_batch` SET `state` = ?, `file_bytes` = NULL WHERE `month` = ?",
                [ChangeLogBatchState::Returned->value, self::BATCH_MONTH]);
            $this->assertSame($archivedCounts['hilos_change_log'] + 1, $this->journalCounts()['hilos_change_log']);
            $phases = [];
            new BackupRestorer()->restore(
                self::ARCHIVE_ID,
                BackupScope::FULL,
                RestoreEnvDecision::REQUIRE_ANONYMIZATION,
                null,
                static function (RestorePhase $phase) use (&$phases): void {
                    $phases[] = $phase;
                },
            );
            Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);

            $this->assertSame($archivedCounts, $this->journalCounts());
            $batch = Hilos::$db->changeLogBatches[self::BATCH_MONTH];
            $this->assertSame(self::BATCH_MONTH, $batch->getIdString());
            $this->assertSame(ChangeLogBatchState::Archived->value, $batch->state);
            $this->assertSame(8192, $batch->file_bytes);
            $restoredRows = $this->journalRows();
            foreach ($archivedRows as $table => $rows) {
                $this->assertNotEmpty($rows, $table . ' must exercise real restore rows');
                foreach ($rows as $position => $row) {
                    $expected = $row;
                    foreach (self::LEGACY_PII[$table] as $column => $strategy) {
                        $expected[$column] = $strategy === AnonymizationStrategy::NULLIFY || $row[$column] === null
                            ? null : BackupConstants::ANONYMIZATION_MASK;
                    }
                    // Full row equality also pins every non-personal field, id and relationship.
                    $this->assertSame($expected, $restoredRows[$table][$position], $table . ' row ' . $row['id']);
                }
            }
            $restoredRegistry = PiiRegistry::collect();
            foreach (self::LEGACY_PII as $table => $strategies) {
                $this->assertSame($strategies, $restoredRegistry->strategiesFor(ChangeLogDatabase::CONNECTION_INDEX, $table));
                $this->assertSame(
                    self::EXPECTED_NOT_PERSONAL[$table],
                    $restoredRegistry->notPersonalColumns(ChangeLogDatabase::CONNECTION_INDEX, $table),
                );
            }
            Database::sql('SELECT `name`, `admin` FROM `hilos_user` WHERE `id` = ?', [$userId]);
            $person = Database::row();
            $this->assertNotNull($person);
            $this->assertSame('User ' . $userId, $person['name']);
            $this->assertSame(0, (int)$person['admin']);
            $this->assertSame([
                RestorePhase::VERIFYING,
                RestorePhase::EXTRACTING,
                RestorePhase::IMPORTING,
                RestorePhase::MIGRATING,
                RestorePhase::ANONYMIZING,
                RestorePhase::RESTORING_JOURNAL_ARCHIVE,
                RestorePhase::INSTALLING_TRIGGERS,
            ], $phases);
            $this->assertSame(self::JOURNAL_TABLES, $this->tableNames(ChangeLogDatabase::configuredName()));
            $this->assertInstalledTriggersMatchFiles($customTriggerName);

            Database::sql('UPDATE `hilos_user` SET `name` = ? WHERE `id` = ?', ['Written after restore', $userId]);
            $this->assertSame($archivedCounts['hilos_change_log'] + 1, $this->journalCounts()['hilos_change_log']);
            $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
            Database::sql("SELECT l.`mutation_type`, t.`name` FROM {$journal}.`hilos_change_log` l"
                . " JOIN {$journal}.`hilos_change_log_table` t ON t.`id` = l.`table_id`"
                . ' WHERE l.`record_key` = JSON_ARRAY(?) ORDER BY l.`id` DESC LIMIT 1', [$userId]);
            $this->assertSame(['mutation_type' => 'update', 'name' => 'hilos_user'], Database::row());
        } catch (Throwable $failure) {
            throw $failure;
        } finally {
            JournalTriggerFiles::setPath($previousTriggerPath);
            try {
                FixtureCleanup::removeTree($triggerPath);
            } catch (Throwable $cleanupFailure) {
                if (!isset($failure)) {
                    throw $cleanupFailure;
                }
            }
        }
    }

    /** A production archive predating retirement passes preflight and migrates before anonymization. */
    public function testFullProductionRestoreRetiresHistoricalModerationTable(): void
    {
        $this->assertOrdinaryVisibilityBoundary(onProbe: true);
        $pair = $this->historicalPair = new ChatDatabasePair();
        FixtureCleanup::run(
            function () use ($pair): void {
                $pair->open($this->rootPassword(), applicationUser: true);
                $pair->migrateProject();
                JournalTriggerInstaller::apply();
                $this->assertOrdinaryVisibilityBoundary();
                $lease = $this->acquireVisibility();
                FixtureCleanup::run(
                    $this->restoreHistoricalArchive(...),
                    fn () => $this->releaseVisibility($lease),
                );
            },
            $this->releaseVisibilityLeases(...),
            $this->closeHistoricalPair(...),
            $this->closeHistoricalPair(...),
        );
    }

    /** Rewinds, archives and restores only the disposable pair mounted by the case. */
    private function restoreHistoricalArchive(): void
    {
        $historicalIndex = 109;
        $availableMigrations = Migration::getAvailableMigrations();
        $latestIndex = max($availableMigrations);
        $migrationSteps = count(array_filter(
            $availableMigrations,
            static fn (int $index): bool => $index > $historicalIndex,
        ));

        $this->assertSame($latestIndex, Migration::getCurrentIndex());
        $this->assertSame($migrationSteps, Migration::migrateDown($historicalIndex));
        Schema::reset();
        // The current bot INSERT trigger writes epoch milliseconds to the pre-152 DATETIME journal.
        TriggerCatalog::replace([], ['hilos_cl_bot_after_insert']);
        Database::sql('INSERT INTO `moderator_prompt_piece` (`section`, `prompt_piece`) VALUES (?, ?)',
            ['message_rule', 'Historical non-personal moderation rule']);
        Database::sql('INSERT INTO `hilos_user` (`name`) VALUES (?)', ['Historical archive person']);
        $userId = Database::lastInsertId();
        $botIds = [];
        foreach (['First author', 'Second author', 'Silent bot'] as $name) {
            Database::sql('INSERT INTO `bot` (`name`) VALUES (?)', [$name]);
            $botIds[] = Database::lastInsertId();
        }
        foreach ([$botIds[0], $botIds[1], $botIds[0], null] as $author) {
            Database::sql('INSERT INTO `event` (`type`, `timestamp`) VALUES (?, ?)',
                [ChatEventType::MESSAGE_SENT->value, '2026-10-10 00:00:00']);
            Database::sql('INSERT INTO `event_message` (`event_id`, `author_user_id`, `author_bot_id`, `message`) VALUES (?, ?, ?, ?)',
                [Database::lastInsertId(), $author === null ? $userId : null, $author, 'Archived message']);
        }
        $this->seedEveryJournalField(legacy: true);
        $historicalTables = array_values(array_diff(self::JOURNAL_TABLES, ['hilos_change_log_batch', 'hilos_change_log_batch_return_chunk']));
        $this->assertSame($historicalTables, $this->tableNames(ChangeLogDatabase::configuredName()));
        $archivedCounts = $this->journalCounts($historicalTables);

        // Label only this test-data dump as production, then return to the test environment.
        // The level predates the archive's batch list, so the full copy's window finds no batch (HIL-2393).
        $previousEnv = getenv('APP_ENV');
        $batches = Hilos::$db->getDbItemCollection(HilosDbContext::changeLogBatches);
        $mounted = $batches->getObjectCollection();
        try {
            putenv('APP_ENV=prod');
            $batches->setObjectCollection(ChangeLogRestoreBatchesBeforeArchive::initEmpty());
            $archive = new BackupCreator()->create(self::ARCHIVE_ID, BackupScope::FULL);
        } finally {
            $batches->setObjectCollection($mounted);
            $previousEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $previousEnv);
        }
        $this->assertSame('prod', $archive->env);
        $this->assertSame([0, 1], array_column($archive->connections, 'index'));
        $this->assertSame($historicalIndex, $archive->connections[0]->migrationIndex);
        $this->assertNotNull($archive->sha256);
        $unpacked = $this->assertArchiveHasNoTriggers(BackupScope::FULL);
        $this->removeJournalArchiveList($unpacked);
        $this->assertStringContainsString('CREATE TABLE `moderator_prompt_piece`',
            file_get_contents($unpacked . '/db-0.sql'));
        foreach ($historicalTables as $table) {
            $this->assertStringContainsString('CREATE TABLE `' . $table . '`',
                file_get_contents($unpacked . '/db-1.sql'));
        }

        $this->assertSame($migrationSteps, Migration::migrateUp());
        Database::sql('UPDATE `hilos_user` SET `name` = ? WHERE `id` = ?', ['Written after historical archive', $userId]);
        $archiveDirectory = Hilos::$fs->getDirectory(FsContext::CHANGE_LOG_ARCHIVE);
        $activeFile = ChangeLogBatchFile::fileName(ChangeLogMonth::fromString(self::BATCH_MONTH), 1);
        $activeContents = 'Batch archived after the historical copy';
        FsPath::write($archiveDirectory[$activeFile]->getPath(), $activeContents);

        $decision = RestoreEnvGuard::decide(AppEnv::fromString($archive->env), AppEnv::TEST, false)->decision;
        $this->assertSame(RestoreEnvDecision::REQUIRE_ANONYMIZATION, $decision);
        new BackupRestorer()->restore(self::ARCHIVE_ID, BackupScope::FULL, $decision);
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);

        $entries = array_filter($archiveDirectory->entries(), static fn (string $name): bool =>
            !ChangeLogArchiveBoundary::isServiceFile($name));
        $this->assertSame(['superseded'], array_values($entries));
        $superseded = $archiveDirectory['superseded']->getPath();
        $runs = FsPath::entries($superseded);
        $this->assertCount(1, $runs);
        $this->assertSame($activeContents, FsPath::read($superseded . '/' . $runs[0] . '/' . $activeFile));

        $this->assertSame($latestIndex, Migration::getCurrentIndex());
        $botCounts = Database::sql('SELECT `message_count` FROM `bot` WHERE `id` IN (?, ?, ?) ORDER BY `id`', $botIds)->rows();
        $this->assertSame([2, 1, 0], array_map('intval', array_column($botCounts, 'message_count')));
        $schema = LiveSchemaReader::read(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $this->assertArrayNotHasKey('moderator_prompt_piece', $schema);
        $this->assertArrayHasKey('hilos_account_operation', $schema);
        $this->assertArrayHasKey('hilos_account_operation_assignment', $schema);
        $this->assertSame([], Database::sql('SELECT * FROM `hilos_account_operation`')->rows());
        $this->assertSame([], Database::sql('SELECT * FROM `hilos_account_operation_assignment`')->rows());
        $this->assertSame([], Database::sql('SELECT `key` FROM `hilos_setting` WHERE `key` IN (?, ?, ?, ?)', [
            'chat_moderation_model', 'chat_moderation_url', 'chat_moderation_provider', 'chat_moderation_timeout_sec',
        ])->rows());
        $this->assertSame('User ' . $userId, Database::sql('SELECT `name` FROM `hilos_user` WHERE `id` = ?', [$userId])->field('name'));
        $this->assertSame($archivedCounts, $this->journalCounts($historicalTables));
        $this->assertSame(0, $this->journalCounts()['hilos_change_log_batch']);
        $this->assertInstalledTriggersMatchFiles();
        AnonymizationStartupGuard::assertLiveSchemaClassified();
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
    }

    /** An exception in the elevated body still returns both sessions and the ordinary grants. */
    public function testVisibilityLeaseRestoresOrdinaryBoundaryAfterFailure(): void
    {
        $this->prepareStandBaseline();
        $this->assertOrdinaryVisibilityBoundary();
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        $lease = $this->acquireVisibility();
        $failure = new RuntimeException('Expected failure inside the visibility lease');
        try {
            FixtureCleanup::run(
                static fn () => throw $failure,
                fn () => $this->releaseVisibility($lease),
                $this->releaseVisibilityLeases(...),
            );
        } catch (RuntimeException $caught) {
            $this->assertTrue($caught === $failure, 'Cleanup must preserve the expected body failure');
        }
        $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
        $this->assertOrdinaryVisibilityBoundary();
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
    }

    /** A partial acquire owns its cleanup even when it cannot return a lease to the caller. */
    public function testVisibilityLeaseCleansUpWhenAcquireFailsAfterGrant(): void
    {
        $this->prepareStandBaseline();
        $this->assertOrdinaryVisibilityBoundary();
        $failure = new RuntimeException('Expected failure immediately after the visibility grant');
        try {
            $this->acquireVisibility(afterGrant: static function () use ($failure): void {
                throw $failure;
            });
            $this->fail('The acquire failure must reach its caller');
        } catch (RuntimeException $caught) {
            $this->assertTrue($caught === $failure, 'Partial acquire must preserve the expected failure');
        }
        $this->releaseVisibilityLeases();
        $this->assertTrue($this->visibilityLeases === [], 'Partial acquire must release its control handle and lease');
        $this->assertOrdinaryVisibilityBoundary();
    }

    /** A lost control connection cannot release the outer lease before the inner one is verified. */
    public function testVisibilityLeaseRetriesWithAReplacementControlConnection(): void
    {
        $this->prepareStandBaseline();
        $this->assertOrdinaryVisibilityBoundary();
        $outer = $this->acquireVisibility(['SELECT']);
        FixtureCleanup::run(
            function () use ($outer): void {
                $inner = $this->acquireVisibility();
                $this->visibilityLeases[$inner]['control']->close();
                try {
                    $this->releaseVisibility($inner);
                    $this->fail('The unavailable control connection must be reported');
                } catch (Error $failure) {
                    $this->assertStringContainsString('mysqli object is already closed', $failure->getMessage());
                }
                $this->assertSame([$outer, $inner], array_keys($this->visibilityLeases));
                $this->assertFalse(Database::isConnected(DatabaseConnectionDefaults::PRIMARY_INDEX));
                $this->assertFalse(Database::isConnected(ChangeLogDatabase::CONNECTION_INDEX));
                $this->assertNull(new ReflectionProperty(CustomTriggerWriteColumnSource::class, 'snapshot')->getValue());
                $this->releaseVisibilityLeases($inner);
                $this->assertSame([$outer], array_keys($this->visibilityLeases));
                $this->assertVisibilityGranted($outer);
            },
            fn () => $this->releaseVisibilityLeases($outer),
        );
        $this->assertOrdinaryVisibilityBoundary();
    }

    /** A link opened only for the lease must return to its original closed state. */
    public function testVisibilityLeaseRestoresOriginallyClosedJournalLink(): void
    {
        $this->prepareStandBaseline();
        $this->assertOrdinaryVisibilityBoundary();
        FixtureCleanup::run(
            function (): void {
                $this->ordinaryJournal = Database::getConnectionConfig(ChangeLogDatabase::CONNECTION_INDEX);
                Database::close(ChangeLogDatabase::CONNECTION_INDEX);
                $lease = $this->acquireVisibility();
                FixtureCleanup::run(
                    fn () => $this->assertTrue(Database::isConnected(ChangeLogDatabase::CONNECTION_INDEX)),
                    fn () => $this->releaseVisibility($lease),
                );
                $this->assertFalse(Database::isConnected(ChangeLogDatabase::CONNECTION_INDEX));
            },
            $this->releaseVisibilityLeases(...),
            $this->restoreOrdinaryJournal(...),
        );
        $this->assertOrdinaryVisibilityBoundary();
    }

    /** The inner lease may revoke only its missing subset; the outer fixture returns the stand. */
    public function testVisibilityLeasePreservesPreexistingGlobalPrivilege(): void
    {
        $this->prepareStandBaseline();
        $this->assertOrdinaryVisibilityBoundary();
        $outer = $this->acquireVisibility(['SELECT']);
        FixtureCleanup::run(
            function () use ($outer): void {
                $inner = $this->acquireVisibility();
                FixtureCleanup::run(
                    function () use ($inner): void {
                        $this->assertSame(['SELECT'], $this->visibilityLeases[$inner]['prior']['privileges']);
                        $this->assertSame(['EVENT', 'SHOW VIEW', 'TRIGGER'], $this->visibilityLeases[$inner]['added']);
                    },
                    fn () => $this->releaseVisibility($inner),
                );
                $this->assertVisibilityGranted($outer);
            },
            fn () => $this->releaseVisibilityLeases($outer),
        );
        $this->assertOrdinaryVisibilityBoundary();
    }

    /**
     * The journal receives neither migration bookkeeping nor rows on a schema restore.
     *
     * @throws HilosException When a dump, restore or schema query fails
     */
    public function testSchemaOnlyRestoreKeepsTheJournalEmptyAndUnmigrated(): void
    {
        $this->prepareStandBaseline();
        Database::sql('INSERT INTO `hilos_user` (`name`) VALUES (?)', ['Schema archive person']);
        $this->assertGreaterThan(0, $this->journalCounts()['hilos_change_log']);
        $archive = new BackupCreator()->create(self::ARCHIVE_ID, BackupScope::SCHEMA_ONLY);

        new BackupRestorer()->restore(self::ARCHIVE_ID, BackupScope::SCHEMA_ONLY, RestoreEnvDecision::REQUIRE_ANONYMIZATION);
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);

        $this->assertSame(self::JOURNAL_TABLES, $this->tableNames(ChangeLogDatabase::configuredName()));
        $this->assertSame(array_fill_keys(self::JOURNAL_TABLES, 0), $this->journalCounts());
        $this->assertSame($archive->connections[0]->migrationIndex, Migration::getCurrentIndex());
        $this->assertInstalledTriggersMatchFiles();
    }

    /**
     * A one-connection archive is refused before executing even its first SQL statement.
     *
     * @throws HilosException When fixture creation or the database snapshots fail
     * @throws JsonException When fixture metadata cannot be encoded
     */
    public function testArchiveWithoutJournalRefusesBeforeTouchingEitherDatabase(): void
    {
        $this->prepareStandBaseline();
        Database::sql('INSERT INTO `hilos_user` (`name`) VALUES (?)', ['Keep this person']);
        $this->publishArchiveWithoutJournal();
        $before = $this->databaseContents();
        $triggers = self::triggerCatalog();
        $phases = [];

        try {
            new BackupRestorer()->restore(
                self::ARCHIVE_ID,
                BackupScope::FULL,
                RestoreEnvDecision::ALLOW,
                null,
                static function (RestorePhase $phase) use (&$phases): void {
                    $phases[] = $phase;
                },
            );
            $this->fail('An archive without the journal must be refused');
        } catch (RestoreFailedException $failure) {
            $this->assertFalse($failure->databaseTouched());
            $this->assertStringContainsString(
                'connection 1: the archive carries no change-log database; the journal cannot roll back with the data',
                $failure->getMessage(),
            );
        }

        $this->assertNotContains(RestorePhase::IMPORTING, $phases);
        $this->assertSame($before, $this->databaseContents());
        $this->assertSame($triggers, self::triggerCatalog());
    }

    /** Sets the source track and private archive store before either pair is used. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousFs = Hilos::$fs;
        $this->triggerFixture = new TriggerFixtureState();
        $this->previousBackupDir = getenv('BACKUP_DIR');
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Migration::setMigrationListPath(dirname(__DIR__, 2) . '/backend/Database/Migration');
        Migration::setMigrationName('Schema');
        JournalTriggerFiles::setPath(dirname(__DIR__, 2) . '/backend/Database/Migration/Triggers');
        $this->storeRoot = sys_get_temp_dir() . '/hilos-chat-change-log-restore-' . bin2hex(random_bytes(6));
        putenv('BACKUP_DIR=' . $this->storeRoot);
        Hilos::$fs = new ChangeLogRestoreArchiveFsContext($this->storeRoot . '/archive');
        Hilos::$fs->configure();
    }

    /** Acquires the stand baseline only for cases whose body uses that pair. */
    private function prepareStandBaseline(): void
    {
        $this->originalTriggers = TriggerCatalog::read();
        $this->originalContents = $this->databaseContents();
        $this->originalDefinitions = $this->databaseDefinitions();
        $this->baseline = new BackupCreator()->create(self::BASELINE_ID, BackupScope::FULL);
        JournalTriggerInstaller::apply();
    }

    /**
     * Return both databases and the live trigger set, including an originally empty set.
     *
     * @throws HilosException When restoring the baseline or original triggers fails
     */
    protected function tearDown(): void
    {
        $databaseRestored = $this->baseline === null;
        FixtureCleanup::run(
            $this->releaseVisibilityLeases(...),
            $this->releaseVisibilityLeases(...),
            fn () => $this->closeHistoricalPair(final: true),
            fn () => $this->closeHistoricalPair(final: true),
            $this->restoreOrdinaryJournal(...),
            function () use (&$databaseRestored): void {
                if ($this->baseline === null || $this->visibilityLeases !== [] || $this->ordinaryJournal !== null) {
                    return;
                }
                FixtureCleanup::run(
                    function (): void {
                        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
                        new BackupRestorer()->restore($this->baseline->id, BackupScope::FULL, RestoreEnvDecision::ALLOW);
                    },
                    fn () => TriggerCatalog::replace($this->originalTriggers),
                    static function (): void {
                        Schema::reset(DatabaseConnectionDefaults::PRIMARY_INDEX);
                        Schema::initialize(DatabaseConnectionDefaults::PRIMARY_INDEX);
                    },
                    fn () => $this->assertSame($this->originalDefinitions, $this->databaseDefinitions(),
                        'Both schemas must return to their original table definitions and partitions'),
                    fn () => $this->assertSame($this->originalContents, $this->databaseContents(),
                        'Both schemas must return to their original rows, including the migration history'),
                );
                $databaseRestored = true;
            },
            function () use (&$databaseRestored): void {
                $this->triggerFixture?->restore($databaseRestored && $this->visibilityLeases === [] && $this->ordinaryJournal === null);
            },
            function (): void {
                Hilos::$fs = $this->previousFs;
            },
            function (): void {
                if ($this->storeRoot !== '') {
                    $this->previousBackupDir === false ? putenv('BACKUP_DIR') : putenv('BACKUP_DIR=' . $this->previousBackupDir);
                }
            },
            function (): void {
                if ($this->storeRoot !== '') {
                    FixtureCleanup::removeTree($this->storeRoot);
                }
            },
            fn () => parent::tearDown(),
        );
    }

    /** @param bool $final Whether to discard the disposable slots even with an unresolved server obligation */
    private function closeHistoricalPair(bool $final = false): void
    {
        if ($this->historicalPair === null || (!$final && $this->visibilityLeases !== [])) {
            return;
        }
        $this->historicalPair->close($this->visibilityLeases === []);
        $this->historicalPair = null;
    }

    /**
     * Root controls grants only; every dump, import and migration keeps its configured app identity.
     *
     * @param list<string> $privileges Required subset of the planner's visibility privileges
     * @param ?Closure(): void $afterGrant Failure injection before session renewal
     * @return int Lease registered before any connection or privilege mutation
     */
    private function acquireVisibility(array $privileges = self::VISIBILITY_PRIVILEGES, ?Closure $afterGrant = null): int
    {
        $this->assertFalse(Database::hasOpenTransactions(), 'Visibility renewal requires no open transaction');
        $indices = Database::getConfiguredIndices();
        $this->assertSame([0, 1], $indices);
        $this->assertSame([], array_values(array_diff($privileges, self::VISIBILITY_PRIVILEGES)));
        $leaseId = $this->visibilityLeases === [] ? 0 : max(array_keys($this->visibilityLeases)) + 1;
        $this->visibilityLeases[$leaseId] = [
            'indices' => $indices, 'currentIndex' => Database::getCurrentIndex(), 'configs' => [],
            'connected' => [], 'sessions' => [], 'control' => null, 'account' => null, 'prior' => null, 'added' => [], 'refresh' => false,
            'rootPassword' => $this->rootPassword(), 'grantsRestored' => false, 'restoredSlots' => [],
        ];
        $lease = &$this->visibilityLeases[$leaseId];
        foreach ($indices as $index) {
            $lease['configs'][$index] = Database::getConnectionConfig($index);
            $lease['connected'][$index] = Database::isConnected($index);
        }
        try {
            foreach ($indices as $index) {
                if (!Database::isConnected($index)) {
                    Database::connect($index);
                }
                $lease['sessions'][$index] = $this->visibilitySession($index);
            }
            $primary = $lease['sessions'][DatabaseConnectionDefaults::PRIMARY_INDEX];
            foreach ($lease['sessions'] as $session) {
                $this->assertTrue($session['account'] === $primary['account'], 'Both app links must use the same actual account');
                $this->assertTrue($this->visibilityServer($session) === $this->visibilityServer($primary), 'App links must share a server');
            }
            $control = $this->openVisibilityControl($leaseId);
            $separator = strrpos($primary['account'], '@');
            $this->assertNotFalse($separator, 'CURRENT_USER must identify both the user and host');
            $lease['account'] = "'" . $control->real_escape_string(substr($primary['account'], 0, $separator))
                . "'@'" . $control->real_escape_string(substr($primary['account'], $separator + 1)) . "'";
            $lease['prior'] = $this->visibilityGrants($control, $lease['account']);
            $lease['added'] = array_values(array_diff($privileges, $lease['prior']['privileges']));
            // Recording the missing subset first also covers an ambiguous GRANT outcome.
            $lease['refresh'] = true;
            if ($lease['added'] !== []) {
                $control->query('GRANT ' . implode(', ', $lease['added']) . ' ON *.* TO ' . $lease['account']);
            }
            if ($afterGrant !== null) {
                $afterGrant();
            }
            $this->renewVisibilitySessions($leaseId, false);
            $this->assertVisibilityGranted($leaseId);
            return $leaseId;
        } catch (Throwable $failure) {
            FixtureCleanup::run(
                static fn () => throw $failure,
                fn () => $this->releaseVisibility($leaseId),
            );
            throw $failure;
        }
    }

    /**
     * @param int $leaseId Lease whose config and server identity the control session must match
     * @return mysqli Control session on the leased server
     */
    private function openVisibilityControl(int $leaseId): mysqli
    {
        $lease = &$this->visibilityLeases[$leaseId];
        $index = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $config = $lease['configs'][$index];
        $control = new mysqli($config->host, 'root', $lease['rootPassword'], 'information_schema', $config->port, $config->socket);
        $lease['control'] = $control;
        $control->set_charset($config->charset);
        $server = $control->query('SELECT @@hostname AS host, @@port AS port, @@server_id AS server_id')->fetch_assoc();
        $this->assertTrue($server === $this->visibilityServer($lease['sessions'][$index]), 'Control must answer on the actual app server');
        return $control;
    }

    /** @param ?int $through Outermost lease owned by the caller, or null for the case teardown */
    private function releaseVisibilityLeases(?int $through = null): void
    {
        $steps = [];
        foreach (array_reverse(array_keys($this->visibilityLeases)) as $leaseId) {
            if ($through !== null && $leaseId < $through) {
                break;
            }
            $steps[] = function () use ($leaseId): void {
                if ($leaseId === array_key_last($this->visibilityLeases)) {
                    $this->releaseVisibility($leaseId);
                }
            };
        }
        FixtureCleanup::run(...$steps);
    }

    /** Returns the suite-owned journal link once the lease that inherited it closed has gone. */
    private function restoreOrdinaryJournal(): void
    {
        if ($this->ordinaryJournal === null || $this->visibilityLeases !== []) {
            return;
        }
        $index = ChangeLogDatabase::CONNECTION_INDEX;
        $this->assertSame($this->ordinaryJournal, Database::getConnectionConfig($index));
        try {
            if (!Database::isConnected($index)) {
                Database::connect($index);
            }
            $this->assertSame([], $this->appVisibilityGrants($index)['privileges']);
            $this->ordinaryJournal = null;
        } catch (Throwable $failure) {
            FixtureCleanup::run(static fn () => throw $failure, static fn () => Database::close($index));
        }
    }

    /** @param int $leaseId Innermost lease, retained until grants and both app slots are proven restored */
    private function releaseVisibility(int $leaseId): void
    {
        $lease = &$this->visibilityLeases[$leaseId];
        $sessionsRestored = false;
        FixtureCleanup::run(
            function () use ($leaseId, &$lease): void {
                if ($lease['grantsRestored'] || $lease['prior'] === null) {
                    $lease['grantsRestored'] = true;
                    return;
                }
                $control = $lease['control'] ?? $this->openVisibilityControl($leaseId);
                $steps = [];
                foreach ($lease['added'] as $privilege) {
                    $steps[] = function () use ($control, &$lease, $privilege): void {
                        $current = $this->visibilityGrants($control, $lease['account']);
                        if (in_array($privilege, $current['privileges'], true)) {
                            $control->query('REVOKE ' . $privilege . ' ON *.* FROM ' . $lease['account']);
                        }
                    };
                }
                $steps[] = function () use ($control, &$lease): void {
                    $this->assertTrue($lease['prior'] === $this->visibilityGrants($control, $lease['account']),
                        'Release must restore every prior global, schema, authentication and role clause');
                    $lease['grantsRestored'] = true;
                };
                FixtureCleanup::run(...$steps);
            },
            function () use ($leaseId, &$lease, &$sessionsRestored): void {
                $this->renewVisibilitySessions($leaseId, true, $lease['grantsRestored']);
                $sessionsRestored = $lease['grantsRestored'];
            },
            static function () use (&$lease): void {
                $control = $lease['control'];
                $lease['control'] = null;
                $control?->close();
            },
            function () use ($leaseId, &$sessionsRestored): void {
                if ($sessionsRestored) {
                    unset($this->visibilityLeases[$leaseId]);
                } else {
                    CustomTriggerWriteColumnSource::invalidate();
                }
            },
        );
    }

    /**
     * @param int $leaseId Snapshot of both app connections
     * @param bool $restoring Whether to restore the original open/closed states
     * @param bool $reopen Whether the grant state is confirmed and ordinary logins are allowed
     */
    private function renewVisibilitySessions(int $leaseId, bool $restoring, bool $reopen = true): void
    {
        $lease = &$this->visibilityLeases[$leaseId];
        $steps = [];
        foreach ($lease['indices'] as $index) {
            if ($restoring && isset($lease['restoredSlots'][$index])) {
                continue;
            }
            $steps[] = function () use (&$lease, $index, $restoring, $reopen): void {
                try {
                    // A refusal before GRANT must not destroy a preexisting raw transaction.
                    $renew = !$restoring || $lease['refresh'] || !$lease['connected'][$index];
                    if ($renew) {
                        Database::close($index);
                    }
                    $this->assertSame($lease['configs'][$index], Database::getConnectionConfig($index));
                    $shouldConnect = $reopen && (!$restoring || $lease['connected'][$index]);
                    if ($renew && $shouldConnect) {
                        Database::connect($index);
                        $session = $this->visibilitySession($index);
                        $before = $lease['sessions'][$index];
                        $this->assertTrue($session['account'] === $before['account'], 'Renewal must retain the actual app identity');
                        $this->assertTrue($this->visibilityServer($session) === $this->visibilityServer($before), 'Renewal must retain the server');
                        $this->assertNotSame($before['connection_id'], $session['connection_id'], 'Renewal must replace the physical session');
                        if (!$restoring) {
                            $lease['sessions'][$index] = $session;
                        } elseif ($lease['prior'] !== null) {
                            $this->assertTrue($lease['prior'] === $this->appVisibilityGrants($index),
                                'Each renewed app session must return to all of its prior grants');
                        }
                    }
                    $this->assertSame($shouldConnect, Database::isConnected($index));
                    if ($restoring && $reopen) {
                        $lease['restoredSlots'][$index] = true;
                    }
                } catch (Throwable $failure) {
                    FixtureCleanup::run(static fn () => throw $failure, static fn () => Database::close($index));
                }
            };
        }
        $steps[] = function () use (&$lease): void {
            Database::useConnection($lease['currentIndex']);
            $this->assertSame($lease['currentIndex'], Database::getCurrentIndex());
            $this->assertSame($lease['indices'], Database::getConfiguredIndices());
        };
        FixtureCleanup::run(...$steps);
    }

    /** @param int $leaseId Lease whose precise privilege delta and app sessions must be visible */
    private function assertVisibilityGranted(int $leaseId): void
    {
        $lease = $this->visibilityLeases[$leaseId];
        $expected = $lease['prior'];
        $expected['privileges'] = array_values(array_unique([...$expected['privileges'], ...$lease['added']]));
        sort($expected['privileges']);
        $this->assertTrue($expected === $this->visibilityGrants($lease['control'], $lease['account']), 'Only missing visibility grants may change');
        foreach ($lease['indices'] as $index) {
            $this->assertTrue($expected === $this->appVisibilityGrants($index),
                'Both renewed app sessions must see the exact leased grants');
        }
    }

    /** @param bool $onProbe Whether to leave the incoming application's SQL state untouched */
    private function assertOrdinaryVisibilityBoundary(bool $onProbe = false): void
    {
        foreach (Database::getConfiguredIndices() as $index) {
            $grants = $onProbe ? ChatDatabasePair::withAppProbe(
                Database::getConnectionConfig($index),
                fn (mysqli $probe) => $this->normalizeVisibilityGrants(array_column($probe->query('SHOW GRANTS')->fetch_all(), 0)),
            ) : $this->appVisibilityGrants($index);
            $this->assertTrue($grants['privileges'] === [], 'Ordinary app sessions must have no direct global elevation');
        }
    }

    /**
     * @param int $index App session whose effective direct grants are checked
     * @return array{privileges: list<string>, clauses: list<string>} Normalized evidence without exposing credentials
     */
    private function appVisibilityGrants(int $index): array
    {
        $rows = Database::sql('SHOW GRANTS', tryReconnect: false, index: $index)->rows();
        return $this->normalizeVisibilityGrants(array_column($rows, array_key_first($rows[0])));
    }

    /**
     * @param int $index App connection to identify without changing the active index
     * @return array<string, mixed> Actual account, server, schema and physical session
     */
    private function visibilitySession(int $index): array
    {
        $session = Database::sql('SELECT CURRENT_USER() AS account, @@hostname AS host, @@port AS port, @@server_id AS server_id,'
            . ' DATABASE() AS schema_name, CONNECTION_ID() AS connection_id, @@in_transaction AS in_transaction',
            tryReconnect: false, index: $index)->row();
        $this->assertNotNull($session);
        $this->assertSame(0, (int)$session['in_transaction'], 'A raw transaction must not be lost during renewal');
        $this->assertTrue($session['schema_name'] === Database::getConnectionConfig($index)->database, 'App schema must match its config');
        return $session;
    }

    /**
     * @param array<string, mixed> $session Server-reported app identity
     * @return array<string, mixed> Physical server identity independent of client aliases and session IDs
     */
    private function visibilityServer(array $session): array
    {
        return array_intersect_key($session, array_flip(['host', 'port', 'server_id']));
    }

    /**
     * @param mysqli $control Same-server DBA connection, never registered as an app connection
     * @param string $account Quoted actual CURRENT_USER account and host
     * @return array{privileges: list<string>, clauses: list<string>} Normalized evidence kept only in memory
     */
    private function visibilityGrants(mysqli $control, string $account): array
    {
        return $this->normalizeVisibilityGrants(array_column($control->query('SHOW GRANTS FOR ' . $account)->fetch_all(), 0));
    }

    /**
     * Preserve every schema, role and authentication clause without printing them on assertion failure.
     *
     * @param list<string> $rows Direct grant evidence from MariaDB
     * @return array{privileges: list<string>, clauses: list<string>} Sorted global privileges and untouched other clauses
     */
    private function normalizeVisibilityGrants(array $rows): array
    {
        $privileges = [];
        $clauses = [];
        foreach ($rows as $row) {
            if (preg_match('/^GRANT (.+) ON \*\.\* TO (.+)$/D', $row, $match) === 1) {
                $privileges = [...$privileges, ...array_diff(explode(', ', $match[1]), ['USAGE'])];
                $clauses[] = $match[2];
            } else {
                $clauses[] = $row;
            }
        }
        sort($privileges);
        sort($clauses);
        return ['privileges' => $privileges, 'clauses' => $clauses];
    }

    /**
     * Fixture SQL supplies historical personal values that today's privacy-aware triggers never capture.
     *
     * @param bool $legacy Whether the archived track predates journal milliseconds
     */
    private function seedEveryJournalField(bool $legacy = false): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $at = $legacy ? '2026-10-20 12:34:56.654321' : 1792499696654;
        Database::sql("INSERT INTO {$journal}.`hilos_change_log_table` (`name`) VALUES ('restore_fixture')");
        $tableId = Database::lastInsertId();
        Database::sql("INSERT INTO {$journal}.`hilos_change_log_field` (`table_id`, `name`) VALUES (?, 'historical_field')", [$tableId]);
        $fieldId = Database::lastInsertId();
        Database::sql("INSERT INTO {$journal}.`hilos_change_log_receipt`"
            . ' (`created_at`, `actor_user_id`, `subject_user_id`, `session_id`, `channel`, `action`, `agent`, `source`, `open_handovers`)'
            . " VALUES (?, 12, 13, 14, 'web', 'restore.fixture', 'private-agent', 'private-source', 3)", [$at]);
        $receiptId = Database::lastInsertId();
        Database::sql("INSERT INTO {$journal}.`hilos_change_log`"
            . ' (`created_at`, `receipt_id`, `table_id`, `record_key`, `record_key_hash`, `mutation_type`)'
            . " VALUES (?, ?, ?, 'private-key', ?, 'update')", [$at, $receiptId, $tableId, hash('sha256', 'private-key', true)]);
        $logId = Database::lastInsertId();
        foreach (['inline', 'long', 'fact'] as $kind) {
            Database::sql("INSERT INTO {$journal}.`hilos_change_log_change`"
                . ' (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)'
                . ' VALUES (?, ?, ?, ?, 0, 1, ?, ?)', [$at, $logId, $fieldId, $kind,
                    $kind === 'fact' ? null : 'private-old', $kind === 'fact' ? null : 'private-new']);
            if ($kind === 'long') {
                $changeId = Database::lastInsertId();
                Database::sql("INSERT INTO {$journal}.`hilos_change_log_value` (`created_at`, `change_id`, `old_value`, `new_value`)"
                    . ' VALUES (?, ?, ?, ?)', [$at, $changeId, str_repeat('old private ', 1000), str_repeat('new private ', 1000)]);
            }
        }
    }

    /** @return array<string, list<array<string, mixed>>> Rows governed by the frozen verdicts, in id order */
    private function journalRows(): array
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $rows = [];
        foreach (array_keys(self::LEGACY_PII) as $table) {
            Database::sql("SELECT * FROM {$journal}.`{$table}` ORDER BY `id`");
            $rows[$table] = Database::rows();
        }
        return $rows;
    }

    /**
     * @param list<string> $tables Tables present at the migration level under test
     * @return array<string, int> Row counts by table
     */
    private function journalCounts(array $tables = self::JOURNAL_TABLES): array
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $counts = [];
        foreach ($tables as $table) {
            Database::sql("SELECT COUNT(*) AS `count` FROM {$database}.`{$table}`");
            $counts[$table] = (int)Database::field('count');
        }
        return $counts;
    }

    /**
     * @param string $database Database whose table names are read
     * @return list<string> Alphabetized base tables
     */
    private function tableNames(string $database): array
    {
        Database::sql('SELECT TABLE_NAME AS `name` FROM INFORMATION_SCHEMA.TABLES'
            . ' WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ? ORDER BY TABLE_NAME', [$database, 'BASE TABLE']);
        return array_column(Database::rows(), 'name');
    }

    /** @return array<int, array<string, list<array<string, mixed>>>> Sorted rows of every table in the pair */
    private function databaseContents(): array
    {
        $contents = [];
        foreach ([DatabaseConnectionDefaults::PRIMARY_INDEX, ChangeLogDatabase::CONNECTION_INDEX] as $index) {
            $database = Database::getConnectionConfig($index)->database;
            foreach ($this->tableNames($database) as $table) {
                Database::sql('SELECT * FROM ' . ChangeLogDatabase::identifier($database) . '.`' . $table . '`');
                $rows = Database::rows();
                sort($rows);
                $contents[$index][$table] = $rows;
            }
        }
        return $contents;
    }

    /** @return array<int, array<string, string>> Physical definitions of the pair's tables */
    private function databaseDefinitions(): array
    {
        $definitions = [];
        foreach ([DatabaseConnectionDefaults::PRIMARY_INDEX, ChangeLogDatabase::CONNECTION_INDEX] as $index) {
            $database = Database::getConnectionConfig($index)->database;
            $definitions[$index] = [];
            foreach ($this->tableNames($database) as $table) {
                $definitions[$index][$table] = Database::sql(
                    'SHOW CREATE TABLE ' . ChangeLogDatabase::identifier($database) . '.`' . $table . '`',
                    index: DatabaseConnectionDefaults::PRIMARY_INDEX,
                )->field('Create Table');
            }
        }
        return $definitions;
    }

    /** @param ?string $customTriggerName Expected project trigger when the scenario adds one */
    private function assertInstalledTriggersMatchFiles(?string $customTriggerName = null): void
    {
        $migrationIndex = Migration::getCurrentIndex();
        $files = JournalTriggerFiles::readAll(JournalTriggerGenerator::plan(), $migrationIndex);
        $live = self::triggerCatalog();
        $names = array_map(static fn (JournalTriggerFile $file): string => $file->name, $files);
        $this->assertCount(24, $names);
        $customNames = ['chat_bot_message_count', 'chat_bot_message_count_reset'];
        if ($customTriggerName !== null) {
            $customNames[] = $customTriggerName;
        }
        $customFiles = JournalTriggerInstaller::verifyWithDeliveryKeys()[0];
        $this->assertSame($customNames, array_column($customFiles, 'name'));
        array_push($names, ...$customNames);

        sort($names);
        $this->assertSame($names, array_keys($live));
    }

    /** @return array<string, array<string, mixed>> Primary schema trigger definitions keyed by name */
    private static function triggerCatalog(): array
    {
        Database::sql('SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_TIMING, ACTION_STATEMENT'
            . ' FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME');
        return array_column(Database::rows(), null, 'TRIGGER_NAME');
    }

    /**
     * @param BackupScope $scope Scope of the archive to unpack
     * @return string Directory containing the unpacked copy
     */
    private function assertArchiveHasNoTriggers(BackupScope $scope): string
    {
        $archive = BackupRestorer::locateArchive($this->storeRoot, self::ARCHIVE_ID, $scope);
        $directory = $this->storeRoot . '/unpacked';
        mkdir($directory, 0700);
        exec('tar -xzf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($directory), $output, $exitCode);
        $this->assertSame(0, $exitCode, 'The real dump archive must unpack');
        foreach ([0, 1] as $index) {
            $path = $directory . '/db-' . $index . '.sql';
            $this->assertFileExists($path);
            $sql = file_get_contents($path);
            $this->assertIsString($sql);
            $normalized = (string)preg_replace('/\/\*M?!\d*\s*|\*\//', ' ', $sql);
            $this->assertDoesNotMatchRegularExpression(
                '/\b(?:CREATE\s+(?:OR\s+REPLACE\s+)?(?:DEFINER\s*=\s*\S+(?:\s*@\s*\S+)?\s+)?|DROP\s+)TRIGGER\b/i',
                $normalized,
                $path,
            );
        }

        return $directory;
    }

    /**
     * Repack the historical fixture in the format that predated the archive list.
     *
     * @param string $unpacked Directory containing the unpacked historical copy
     */
    private function removeJournalArchiveList(string $unpacked): void
    {
        $path = BackupRestorer::locateArchive($this->storeRoot, self::ARCHIVE_ID, BackupScope::FULL);
        $internal = $unpacked . '/' . BackupCreator::METADATA_FILENAME;
        $inside = json_decode(FsPath::read($internal), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey(BackupMetadata::journalArchive, $inside);
        unset($inside[BackupMetadata::journalArchive]);
        FsPath::write($internal, json_encode($inside, JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey(
            BackupMetadata::journalArchive,
            json_decode(FsPath::read($internal), true, flags: JSON_THROW_ON_ERROR),
        );

        exec('tar -czf ' . escapeshellarg($path) . ' -C ' . escapeshellarg($unpacked) . ' .', $output, $exitCode);
        $this->assertSame(0, $exitCode, 'The historical archive must repack');
        clearstatcache(true, $path);

        $sidecar = substr($path, 0, -strlen(BackupCreator::ARCHIVE_EXTENSION)) . BackupCreator::SIDECAR_EXTENSION;
        $outside = json_decode(FsPath::read($sidecar), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey(BackupMetadata::journalArchive, $outside);
        unset($outside[BackupMetadata::journalArchive]);
        $outside[BackupMetadata::sizeBytes] = FsPath::size($path);
        $outside[BackupMetadata::sha256] = FsPath::hash(BackupVerifier::DIGEST_ALGO, $path);
        FsPath::write($sidecar, json_encode($outside, JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey(
            BackupMetadata::journalArchive,
            json_decode(FsPath::read($sidecar), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    private function publishArchiveWithoutJournal(): void
    {
        $directory = $this->storeRoot . '/build';
        mkdir($directory, 0700);
        file_put_contents($directory . '/db-0.sql', "UPDATE `hilos_user` SET `name` = 'Unexpected import';\n");
        $base = BackupCreator::archiveBaseName(self::ARCHIVE_ID, 'test', BackupScope::FULL);
        $archive = $this->storeRoot . '/' . BackupScope::FULL->value . '/' . $base . BackupCreator::ARCHIVE_EXTENSION;
        exec('tar -czf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($directory) . ' .', $output, $exitCode);
        $this->assertSame(0, $exitCode, 'The one-connection fixture archive must build');
        $metadata = new BackupMetadata(
            id: self::ARCHIVE_ID,
            createdAt: '2026-10-10T00:00:01+00:00',
            env: 'test',
            scope: BackupScope::FULL,
            connections: [new BackupConnectionMeta(
                DatabaseConnectionDefaults::PRIMARY_INDEX,
                Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX)->database,
                Migration::getCurrentIndex(),
            )],
            sizeBytes: (int)filesize($archive),
            durationSeconds: 1,
            keep: false,
            status: BackupStatus::SUCCESS,
            sha256: (string)hash_file(BackupVerifier::DIGEST_ALGO, $archive),
        );
        file_put_contents(
            $this->storeRoot . '/' . BackupScope::FULL->value . '/' . $base . BackupCreator::SIDECAR_EXTENSION,
            json_encode($metadata->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
    }


}

/** Registers the test's private journal archive with the same scope as Chat. */
final class ChangeLogRestoreArchiveFsContext extends FsContext
{
    /** @param string $path Temporary archive directory */
    public function __construct(private readonly string $path)
    {
    }

    /** Registers the private archive directory for backup and restore. */
    public function configure(): void
    {
        $this->registerDirectory(self::CHANGE_LOG_ARCHIVE, $this->path, DirectoryScope::CLUSTER);
    }
}

/**
 * Batch list of a journal level that predates the archive: there is no batch table to read, so every page is empty.
 */
final class ChangeLogRestoreBatchesBeforeArchive extends ChangeLogBatches
{
    /**
     * @param TableQueryDTO $query Query parameters
     * @return array<string, mixed> An empty page: no objects, an exact count of none, no anchors and no frame
     */
    public function queryPage(TableQueryDTO $query): array
    {
        return [
            TableConstants::RESULT_KEY_OBJECTS => [],
            TableConstants::RESULT_KEY_TOTAL_COUNT => 0,
            TableConstants::RESULT_KEY_TOTAL_EXACT => true,
            TableConstants::RESULT_KEY_FIRST_ANCHOR => null,
            TableConstants::RESULT_KEY_LAST_ANCHOR => null,
            TableConstants::RESULT_KEY_ROWS_BEFORE => 0,
            TableConstants::RESULT_KEY_FRAME => null,
        ];
    }
}
