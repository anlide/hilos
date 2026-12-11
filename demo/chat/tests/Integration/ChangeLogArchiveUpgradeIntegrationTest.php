<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Demo\Chat\Agents\Hilos\DemoHilosChangeLogArchiverAgent;
use Demo\Chat\Tests\Fixtures\ChatDatabasePair;
use Demo\Chat\Tests\Fixtures\TriggerFixtureState;
use Hilos\Backup\BackupConnectionMeta;
use Hilos\Backup\BackupCreator;
use Hilos\Backup\BackupMetadata;
use Hilos\Backup\BackupRestorer;
use Hilos\Backup\BackupScope;
use Hilos\Backup\BackupStatus;
use Hilos\Backup\BackupVerifier;
use Hilos\Backup\RestoreEnvDecision;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\Archive\ChangeLogArchiveBoundary;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchFile;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturn;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchTransfer;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\Archive\ChangeLogNightlyTransfer;
use Hilos\Database\ChangeLog\Archive\ChangeLogRetention;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\ChangeLogPartitions;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Entity\Item\ChangeLogChange;
use Hilos\Database\Entity\Item\ChangeLogEntry;
use Hilos\Database\Entity\Item\ChangeLogField;
use Hilos\Database\Entity\Item\ChangeLogReceipt;
use Hilos\Database\Entity\Item\ChangeLogTable;
use Hilos\Database\Entity\Item\ChangeLogValue;
use Hilos\Database\Entity\Item\Contact;
use Hilos\Database\Entity\Item\ContactBlock;
use Hilos\Database\Migration;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\Log\AgentLogStream;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use Hilos\Utils\LogLevel;
use ReflectionProperty;

final class ChangeLogArchiveUpgradeIntegrationTest extends IntegrationTestCase
{
    private const int BEFORE_ARCHIVE = 178;
    private const string BACKUP_ID = '2026-10-12_00-00-00';
    private const string OWNER = 'archive-upgrade-test';
    private const string SETTINGS_OWNER = 'archive-upgrade-settings';

    /** A split operation follows its receipt month through archival and back into both live partitions. */
    public function testNightlyTransferAndReturnAfterUpgrade(): void
    {
        $monthChanged = false;
        $run = static function (
            ChatDatabasePair $pair, ChangeLogMonth $split, string $archive, string $plannedMonth, string $errorLog,
        ) use (&$monthChanged): void {
            $history = self::recordHistory($split);
            $kept = ChangeLogMonth::current($split->endMs());
            $due = $history;
            unset($due[$kept->toString()]);
            $before = self::partitions();
            self::assertPartitionRows($due, $history[$kept->toString()], $split, $kept);

            $pair->upgradeProject();
            self::assertSame(max(Migration::getAvailableMigrations()), Migration::getCurrentIndex());
            self::assertDefaultRetention();
            $partitions = self::partitions();
            foreach (ChangeLogPartitions::TABLES as $table) {
                // UP can extend the monthly sequence immediately before p_future.
                $monthly = array_slice($before[$table], 0, -1);
                self::assertSame($monthly, array_slice($partitions[$table], 0, count($monthly)), $table);
                self::assertSame(array_slice($before[$table], -1), array_slice($partitions[$table], -1), $table);
            }
            self::assertPartitionRows($due, $history[$kept->toString()], $split, $kept);
            self::assertJournalRows($history);
            OwnershipDeclaration::claimDb(DemoHilosChangeLogArchiverAgent::class, self::OWNER);
            $owner = new ExecutionFrame(self::OWNER);
            $agent = new DemoHilosChangeLogArchiverAgent();
            $agent->bindLongOperation(static function (): void {
            });
            ExecutionContext::run($owner, $agent->onStart(...));
            $runStep = static fn (Closure $step) => self::runArchiveStep($agent, $owner, $errorLog, $step);
            self::fireNight($agent, $runStep);
            $runStep($agent->onTick(...));
            self::assertSame([], self::batchMonths());
            self::assertSame([], FsPath::entries($archive));
            self::assertJournalRows($history);

            OwnershipDeclaration::claimDb(SettingsLibraryAgent::class, self::SETTINGS_OWNER);
            $setting = ExecutionContext::run(new ExecutionFrame(self::SETTINGS_OWNER), static fn () => Hilos::$db->settings->actions->add(
                ChangeLogRetention::SETTING_KEY, 3, Hilos::$setting->catalog(),
            ));
            self::assertSame(3, Hilos::$setting[ChangeLogRetention::SETTING_KEY]->int());
            $remaining = [...$history, self::settingCreateOperation($setting->id)];
            self::assertJournalRows($remaining);
            self::fireNight($agent, $runStep);
            $archived = [];
            foreach ($due as $month => $operation) {
                $runStep($agent->onTick(...));
                $archived[$month] = $operation;
                unset($remaining[$month]);
                self::assertNightlyArchive($archive, $archived, $remaining, $partitions);
            }

            [$beforeTick, $afterTick] = $runStep(static function () use ($agent): array {
                $beforeTick = ChangeLogMonth::current(TimeHelper::nowMs())->toString();
                $agent->onTick();
                return [$beforeTick, ChangeLogMonth::current(TimeHelper::nowMs())->toString()];
            });
            $monthChanged = $afterTick !== $plannedMonth;
            $keptMonth = $kept->toString();
            // Only a tick spanning the UTC boundary can legitimately produce either outcome.
            if ($beforeTick !== $plannedMonth || ($monthChanged && in_array($keptMonth, self::batchMonths(), true))) {
                $archived[$keptMonth] = $history[$keptMonth];
                unset($remaining[$keptMonth]);
            }
            self::assertNightlyArchive($archive, $archived, $remaining, $partitions);

            $returned = $runStep(static fn () => new ChangeLogBatchReturn()->returnMonth($split));
            self::assertInstanceOf(ChangeLogBatch::class, $returned);
            self::assertSame(ChangeLogBatchState::Returned->value, $returned->state);
            self::assertTrue($returned->protected_from_night);
            self::assertSame([['state' => ChangeLogBatchState::Returned->value, 'protected_from_night' => '1']], Database::sql(
                'SELECT state, protected_from_night FROM hilos_change_log_batch WHERE month = ?',
                [$split->toString()], index: ChangeLogDatabase::CONNECTION_INDEX,
            )->rows());
            self::assertJournalRows([$history[$split->toString()], ...$remaining]);
        };
        self::withHistoricalJournal($run);
        if ($monthChanged) {
            self::withHistoricalJournal($run);
            self::assertFalse($monthChanged, 'UTC month changed again during the second nightly pass');
        }
    }

    /** A FULL from before archive storage restores its live journal and sets aside the target's later batch. */
    public function testPreArchiveFullRestoresOverArchivedBatch(): void
    {
        self::withHistoricalJournal(static function (ChatDatabasePair $pair, ChangeLogMonth $split, string $archive): void {
            $history = self::recordHistory($split);
            self::createPreArchiveFull($split);
            $pair->upgradeProject();
            self::assertSame(max(Migration::getAvailableMigrations()), Migration::getCurrentIndex());

            OwnershipDeclaration::claimDb(DemoHilosChangeLogArchiverAgent::class, self::OWNER);
            $batch = ExecutionContext::run(new ExecutionFrame(self::OWNER), static fn () => new ChangeLogBatchTransfer()->transfer($split));
            self::assertInstanceOf(ChangeLogBatch::class, $batch);
            self::assertSame(ChangeLogBatchState::Archived->value, $batch->state);
            self::assertJournalRows(array_diff_key($history, [$split->toString() => true]));
            $file = ChangeLogBatchFile::fileName($split, $batch->fileVersion);
            $digest = FsPath::hash(BackupVerifier::DIGEST_ALGO, $archive . '/' . $file);
            self::assertSame($batch->fileSha256, $digest);
            self::insertRow(ChangeLogEntry::_table, [
                'created_at' => $split->endMs(), 'receipt_id' => null, 'table_id' => $history[$split->toString()][ChangeLogEntry::_table]['table_id'],
                'record_key' => 'after the copy', 'mutation_type' => 'update',
            ]);

            new BackupRestorer()->restore(self::BACKUP_ID, BackupScope::FULL, RestoreEnvDecision::ALLOW);

            self::assertSame(max(Migration::getAvailableMigrations()), Migration::getCurrentIndex());
            self::assertSame([
                'hilos_cl_hilos_contact_after_delete',
                'hilos_cl_hilos_contact_after_insert',
                'hilos_cl_hilos_contact_after_update',
                'hilos_cl_hilos_contact_block_after_delete',
                'hilos_cl_hilos_contact_block_after_insert',
                'hilos_cl_hilos_contact_block_after_update',
            ], array_column(Database::sql(
                'SELECT TRIGGER_NAME FROM INFORMATION_SCHEMA.TRIGGERS'
                . ' WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE IN (?, ?)'
                . ' ORDER BY TRIGGER_NAME',
                [ContactBlock::_table, Contact::_table],
                index: DatabaseConnectionDefaults::PRIMARY_INDEX,
            )->rows(), 'TRIGGER_NAME'));
            self::assertJournalRows($history);
            self::assertDefaultRetention();
            self::assertSame([], self::batchMonths());
            self::assertSame([], Database::sql(
                'SELECT month FROM hilos_change_log_batch_return_chunk', index: ChangeLogDatabase::CONNECTION_INDEX,
            )->rows());
            self::assertSame(['superseded'], array_values(array_filter(
                FsPath::entries($archive), static fn (string $name): bool => !ChangeLogArchiveBoundary::isServiceFile($name),
            )));
            $superseded = $archive . '/superseded';
            $restores = FsPath::entries($superseded);
            self::assertCount(1, $restores);
            $directory = $superseded . '/' . $restores[0];
            self::assertSame([$file], FsPath::entries($directory));
            self::assertSame($digest, FsPath::hash(BackupVerifier::DIGEST_ALGO, $directory . '/' . $file));
        });
    }

    /** @param ChangeLogMonth $split Historical partition to verify in the unmodified journal dump */
    private static function createPreArchiveFull(ChangeLogMonth $split): void
    {
        $store = Hilos::$env[EnvConstants::BACKUP_DIR]->string();
        $work = $store . '/dump';
        FsPath::ensureDirectory($work, 0700);
        $connections = [];
        $level = Migration::getCurrentIndex();
        self::assertSame(self::BEFORE_ARCHIVE, $level);
        $primary = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $journal = ChangeLogDatabase::CONNECTION_INDEX;
        $sqlFiles = [];
        foreach ([$primary, $journal] as $index) {
            $config = Database::getConnectionConfig($index);
            $connections[] = new BackupConnectionMeta($index, $config->database, $level);
            $ini = $store . '/client.cnf';
            FsPath::write($ini, BackupCreator::renderDefaultsIni($config));
            FsPath::chmod($ini, 0600);
            $sqlFiles[$index] = BackupCreator::SQL_FILE_PREFIX . $index . BackupCreator::SQL_FILE_SUFFIX;
            exec('mysqldump --defaults-extra-file=' . escapeshellarg($ini) . ' --single-transaction --no-tablespaces --skip-triggers '
                . escapeshellarg($config->database) . ' > ' . escapeshellarg($work . '/' . $sqlFiles[$index]), $output, $exit);
            self::assertSame(0, $exit, 'Dump of ' . $config->database);
            FsPath::delete($ini);
        }
        $appSql = FsPath::read($work . '/' . $sqlFiles[$primary]);
        self::assertMatchesRegularExpression('/INSERT INTO `migration` VALUES[^;]*\(178,0\)/', $appSql);
        $journalSql = FsPath::read($work . '/' . $sqlFiles[$journal]);
        self::assertMatchesRegularExpression('/PARTITION `?p' . str_replace('-', '', $split->toString()) . '`? VALUES LESS THAN/', $journalSql);
        self::assertStringContainsString('INSERT INTO `' . ChangeLogEntry::_table . '`', $journalSql);
        foreach (['migration', 'hilos_change_log_batch', 'hilos_change_log_batch_return_chunk'] as $absent) {
            self::assertStringNotContainsString('`' . $absent . '`', $journalSql);
        }

        $scope = BackupScope::FULL;
        $env = Hilos::$env[EnvConstants::APP_ENV]->string();
        $metadata = new BackupMetadata(
            id: self::BACKUP_ID, createdAt: '2026-10-12T00:00:00+00:00', env: $env, scope: $scope,
            connections: $connections, sizeBytes: 0, durationSeconds: 0, keep: false, status: BackupStatus::SUCCESS,
        )->toArray();
        self::assertArrayNotHasKey(BackupMetadata::journalArchive, $metadata);
        FsPath::write($work . '/' . BackupCreator::METADATA_FILENAME, json_encode($metadata, JSON_THROW_ON_ERROR));
        self::assertEqualsCanonicalizing([...$sqlFiles, BackupCreator::METADATA_FILENAME], FsPath::entries($work));

        $directory = $store . '/' . $scope->value;
        FsPath::ensureDirectory($directory, 0700);
        $base = $directory . '/' . BackupCreator::archiveBaseName(self::BACKUP_ID, $env, $scope);
        $archive = $base . BackupCreator::ARCHIVE_EXTENSION;
        exec('tar -czf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($work) . ' .', $output, $exit);
        self::assertSame(0, $exit, 'Pack the historical FULL');
        $metadata[BackupMetadata::sizeBytes] = FsPath::size($archive);
        $metadata[BackupMetadata::dumpBytes] = BackupCreator::measureWorkDir($work);
        $metadata[BackupMetadata::sha256] = FsPath::hash(BackupVerifier::DIGEST_ALGO, $archive);
        FsPath::write($base . BackupCreator::SIDECAR_EXTENSION, json_encode($metadata, JSON_THROW_ON_ERROR));
    }

    /**
     * @param ChangeLogMonth $split Last expired month, whose receipt finishes across the partition boundary
     * @return array<string, array<string, array<string, int|string|null>>> Expected operations keyed by logical month, then table
     */
    private static function recordHistory(ChangeLogMonth $split): array
    {
        $table = self::insertRow(ChangeLogTable::_table, ['name' => self::OWNER]);
        $field = self::insertRow(ChangeLogField::_table, ['table_id' => $table['id'], 'name' => 'body']);
        $entry = static fn (int $at, ?int $receipt, string $key): array => self::insertRow(ChangeLogEntry::_table, [
            'created_at' => $at, 'receipt_id' => $receipt, 'table_id' => $table['id'], 'record_key' => $key, 'mutation_type' => 'update',
        ]);
        $receipt = static fn (int $at): array => self::insertRow(ChangeLogReceipt::_table, [
            'created_at' => $at, 'channel' => 'agent', 'action' => self::OWNER, 'open_handovers' => 0,
        ]);
        $oldest = $split->monthsEarlier(2);
        $oldBare = $split->monthsEarlier(1);
        $kept = ChangeLogMonth::current($split->endMs());
        $oldReceipt = $receipt($oldest->startMs());
        $splitReceipt = $receipt($kept->startMs() - 1);
        $tail = $entry($kept->startMs(), $splitReceipt['id'], 'cross-month update');
        $change = self::insertRow(ChangeLogChange::_table, [
            'created_at' => $kept->startMs(), 'log_id' => $tail['id'], 'field_id' => $field['id'],
            'kind' => 'long', 'old_present' => 1, 'new_present' => 1,
        ]);
        $value = self::insertRow(ChangeLogValue::_table, [
            'created_at' => $kept->startMs(), 'change_id' => $change['id'], 'old_value' => 'before', 'new_value' => 'after',
        ]);

        return [
            $oldest->toString() => [
                ChangeLogReceipt::_table => $oldReceipt,
                ChangeLogEntry::_table => $entry($oldest->startMs(), $oldReceipt['id'], 'old update'),
            ],
            $oldBare->toString() => [ChangeLogEntry::_table => $entry($oldBare->startMs(), null, 'old bare update')],
            $split->toString() => [
                ChangeLogReceipt::_table => $splitReceipt, ChangeLogEntry::_table => $tail,
                ChangeLogChange::_table => $change, ChangeLogValue::_table => $value,
            ],
            $kept->toString() => [ChangeLogEntry::_table => $entry($kept->startMs(), null, 'retained bare update')],
        ];
    }

    /**
     * @param string $table Historical journal table
     * @param array<string, int|string|null> $columns Values present on the pre-archive schema
     * @return array<string, int|string|null> Historical columns including the generated key
     */
    private static function insertRow(string $table, array $columns): array
    {
        Database::sql(
            'INSERT INTO ' . ChangeLogDatabase::identifier($table) . ' (' . implode(', ', array_keys($columns)) . ')'
            . ' VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')',
            array_values($columns), index: ChangeLogDatabase::CONNECTION_INDEX,
        );
        return ['id' => Database::lastInsertId(ChangeLogDatabase::CONNECTION_INDEX), ...$columns];
    }

    /**
     * @param array<string, array<string, array<string, int|string|null>>> $due Operations by expired receipt or entry month
     * @param array<string, array<string, int|string|null>> $retained Receiptless entry in the next physical partition
     * @param ChangeLogMonth $split First physical partition, containing the split receipt and all older rows
     * @param ChangeLogMonth $kept Next physical partition, containing the split receipt's tail
     */
    private static function assertPartitionRows(array $due, array $retained, ChangeLogMonth $split, ChangeLogMonth $kept): void
    {
        $operation = $due[$split->toString()];
        $due[$split->toString()] = [ChangeLogReceipt::_table => $operation[ChangeLogReceipt::_table]];
        unset($operation[ChangeLogReceipt::_table]);
        self::assertJournalRows($due, $split);
        self::assertJournalRows([$operation, $retained], $kept);
    }

    /**
     * @param int $settingId Persisted retention setting
     * @return array<string, array<string, int|string|null>> Its single receiptless create operation
     */
    private static function settingCreateOperation(int $settingId): array
    {
        $key = json_encode([$settingId], JSON_THROW_ON_ERROR);
        $rows = Database::sql(
            'SELECT e.id, e.created_at, t.id AS table_id FROM hilos_change_log e'
            . ' JOIN hilos_change_log_table t ON t.id = e.table_id WHERE t.name = ? AND e.record_key = ?',
            ['hilos_setting', $key], index: ChangeLogDatabase::CONNECTION_INDEX,
        )->rows();
        self::assertCount(1, $rows);
        return [ChangeLogEntry::_table => [
            'id' => $rows[0]['id'], 'created_at' => $rows[0]['created_at'], 'receipt_id' => null,
            'table_id' => $rows[0]['table_id'], 'record_key' => $key, 'mutation_type' => 'create',
        ]];
    }

    /**
     * @param string $archive Directory holding published batch files
     * @param array<string, array<string, array<string, int|string|null>>> $archived Transferred operations by logical month
     * @param array<array<string, array<string, int|string|null>>> $remaining Expected live operations
     * @param array<string, array<string, string>> $partitions Partition names and bounds after upgrade
     */
    private static function assertNightlyArchive(string $archive, array $archived, array $remaining, array $partitions): void
    {
        self::assertSame(array_keys($archived), self::batchMonths());
        $files = [];
        foreach ($archived as $month => $operation) {
            $batch = Hilos::$db->changeLogBatches[$month];
            self::assertSame(ChangeLogBatchState::Archived->value, $batch->state);
            $filename = ChangeLogBatchFile::fileName(ChangeLogMonth::fromString($month), $batch->fileVersion);
            self::assertFileRows($archive . '/' . $filename, $operation);
            $files[] = $filename;
        }
        self::assertSame($files, array_values(array_filter(
            FsPath::entries($archive), static fn (string $file): bool => !ChangeLogArchiveBoundary::isServiceFile($file),
        )));
        self::assertJournalRows($remaining);
        self::assertSame($partitions, self::partitions());
    }

    /**
     * @param array<array<string, array<string, int|string|null>>> $operations All operations expected in the selected tables
     * @param ?ChangeLogMonth $partition Named physical partition, or null for the complete live tables
     */
    private static function assertJournalRows(array $operations, ?ChangeLogMonth $partition = null): void
    {
        foreach (ChangeLogPartitions::TABLES as $table) {
            $rows = array_column($operations, $table);
            usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
            $expected = [];
            foreach ($rows as $row) {
                $expected[] = array_map(static fn ($value) => $value === null ? null : (string)$value, $row);
            }
            $columns = $rows === [] ? ['id'] : array_keys($rows[0]);
            self::assertSame($expected, self::journalTableRows($table, $columns, $partition), $table . ' ' . $partition?->toString());
        }
    }

    /**
     * @param string $table Physical journal table
     * @param list<string> $columns Columns shared with the historical schema
     * @param ?ChangeLogMonth $partition Named physical partition, or null for the whole table
     * @return list<array<string, string|null>> Persisted rows in id order
     */
    private static function journalTableRows(string $table, array $columns, ?ChangeLogMonth $partition): array
    {
        $source = $partition === null ? '' : ' PARTITION (p' . str_replace('-', '', $partition->toString()) . ')';
        return Database::sql(
            'SELECT ' . implode(', ', $columns) . ' FROM ' . ChangeLogDatabase::identifier($table) . $source . ' ORDER BY id',
            index: ChangeLogDatabase::CONNECTION_INDEX,
        )->rows();
    }

    /**
     * @param string $path File for one transferred logical month
     * @param array<string, array<string, int|string|null>> $operation Historical rows in parent-first file order
     */
    private static function assertFileRows(string $path, array $operation): void
    {
        $rows = iterator_to_array(ChangeLogBatchFile::read($path), false);
        self::assertSame(array_keys($operation), array_column($rows, ChangeLogBatchFile::TABLE_KEY));
        foreach ($rows as $record) {
            $expected = $operation[$record[ChangeLogBatchFile::TABLE_KEY]];
            self::assertSame($expected, array_intersect_key($record[ChangeLogBatchFile::ROW_KEY], $expected));
        }
    }

    /** The historical installation keeps the catalog default without a persisted override. */
    private static function assertDefaultRetention(): void
    {
        self::assertSame([], Database::sql(
            'SELECT `value` FROM hilos_setting WHERE `key` = ?', [ChangeLogRetention::SETTING_KEY],
        )->rows());
        self::assertSame(ChangeLogRetention::FOREVER, Hilos::$setting[ChangeLogRetention::SETTING_KEY]->int());
    }

    /** @return list<string> All batch months in chronological order */
    private static function batchMonths(): array
    {
        return array_column(Database::sql(
            'SELECT month FROM hilos_change_log_batch ORDER BY month', index: ChangeLogDatabase::CONNECTION_INDEX,
        )->rows(), 'month');
    }

    /** @return array<string, array<string, string>> Ordered physical partition names and bounds by journal table */
    private static function partitions(): array
    {
        $rows = Database::sql(
            'SELECT TABLE_NAME, PARTITION_NAME, PARTITION_DESCRIPTION FROM information_schema.PARTITIONS'
            . ' WHERE TABLE_SCHEMA = ? AND PARTITION_NAME IS NOT NULL ORDER BY TABLE_NAME, PARTITION_ORDINAL_POSITION',
            [ChangeLogDatabase::configuredName()],
        )->rows();
        $partitions = [];
        foreach ($rows as $row) {
            $partitions[$row['TABLE_NAME']][$row['PARTITION_NAME']] = $row['PARTITION_DESCRIPTION'];
        }
        return $partitions;
    }

    /**
     * @param DemoHilosChangeLogArchiverAgent $agent Running Chat archiver
     * @param Closure $runStep Runs the tick in its writer context and checks its diagnostics
     */
    private static function fireNight(DemoHilosChangeLogArchiverAgent $agent, Closure $runStep): void
    {
        $rule = $agent->armCronRuleForTest(ChangeLogNightlyTransfer::RULE_NAME);
        self::assertNotNull($rule);
        $runStep($agent->onTick(...));
        self::assertFalse($rule->isArmedForNextCheck());
    }

    /**
     * @template T
     * @param DemoHilosChangeLogArchiverAgent $agent Owner of the private agent streams
     * @param ExecutionFrame $owner Database writer context
     * @param string $errorLog General error stream used by return cleanup
     * @param Closure(): T $step Synchronous tick or return
     * @return T Result of the step
     */
    private static function runArchiveStep(DemoHilosChangeLogArchiverAgent $agent, ExecutionFrame $owner, string $errorLog, Closure $step): mixed
    {
        $directory = dirname($errorLog);
        $agentLog = AgentLogStream::pathFor($directory, $agent->getId(), false);
        $offsets = [];
        foreach ([$errorLog, AgentLogStream::pathFor($directory, $agent->getId(), true), $agentLog] as $path) {
            clearstatcache(true, $path);
            $offsets[$path] = is_file($path) ? FsPath::size($path) : 0;
        }

        $result = ExecutionContext::run($owner, $step);
        foreach ($offsets as $path => $offset) {
            if (!is_file($path)) {
                self::assertSame(0, $offset, $path);
                continue;
            }
            $added = file_get_contents($path, offset: $offset);
            self::assertIsString($added);
            if ($path === $agentLog) {
                self::assertDoesNotMatchRegularExpression(
                    '/\[' . Logger::LEVEL_WARNING . '\] Change log month \d{4}-\d{2} waits for the archive boundary/',
                    $added,
                );
            } else {
                self::assertSame('', $added, $path);
            }
        }
        return $result;
    }

    /**
     * @param Closure(ChatDatabasePair, ChangeLogMonth, string, string, string): void $work Case on the pre-archive schema and private file store
     */
    private static function withHistoricalJournal(Closure $work): void
    {
        $at = new DateTimeImmutable('first day of this month 00:00:00', new DateTimeZone(TimeConstants::UTC_TIME_ZONE));
        $firstPartition = $at->modify('-4 months');
        $root = sys_get_temp_dir() . '/hilos-chat-archive-upgrade-' . bin2hex(random_bytes(6));
        $archive = $root . '/archive';
        $backups = $root . '/backups';
        $oldBackupDir = getenv(EnvConstants::BACKUP_DIR->name);
        $oldLogFile = getenv(EnvConstants::DAEMON_LOG_FILE->name);
        $logFileProperty = new ReflectionProperty(Logger::class, 'logFile');
        $errorLogProperty = new ReflectionProperty(Logger::class, 'errorLogFile');
        $previousLogFile = $logFileProperty->getValue();
        $previousErrorLog = $errorLogProperty->getValue();
        $previousLevel = Logger::writeLevel();
        $oldFs = Hilos::$fs;
        $oldRouter = Hilos::$sr;
        $pair = new ChatDatabasePair();
        $triggers = new TriggerFixtureState();
        FixtureCleanup::run(
            static function () use ($pair, $at, $firstPartition, $root, $archive, $backups, $work): void {
                FsPath::ensureDirectory($archive, 0700);
                FsPath::ensureDirectory($backups, 0700);
                putenv(EnvConstants::BACKUP_DIR->name . '=' . $backups);
                putenv(EnvConstants::DAEMON_LOG_FILE->name . '=' . $root . '/daemon.log');
                $errorLog = $root . '/daemon.error.log';
                Logger::setLogFile($root . '/daemon.log');
                Logger::setErrorLogFile($errorLog);
                Logger::setWriteLevel(LogLevel::Info);
                Hilos::$sr = null;
                Hilos::$fs = new UpgradeArchiveFsContext($archive);
                Hilos::$fs->configure();
                $pair->open();
                $pair->migrateProject(targetIndex: self::BEFORE_ARCHIVE, at: $firstPartition);
                self::assertSame(self::BEFORE_ARCHIVE, Migration::getCurrentIndex());
                self::assertSame([], Database::sql(
                    'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (?, ?)',
                    [ChangeLogDatabase::configuredName(), 'hilos_change_log_batch', 'hilos_change_log_batch_return_chunk'],
                )->rows());
                self::assertEqualsCanonicalizing(ChangeLogPartitions::TABLES, array_column(Database::sql(
                    'SELECT TABLE_NAME FROM information_schema.PARTITIONS'
                    . ' WHERE TABLE_SCHEMA = ? AND PARTITION_ORDINAL_POSITION = 1 AND PARTITION_NAME = ?',
                    [ChangeLogDatabase::configuredName(), 'p' . $firstPartition->format('Ym')],
                )->rows(), 'TABLE_NAME'));
                $work($pair, ChangeLogMonth::fromString($firstPartition->format('Y-m')), $archive, $at->format('Y-m'), $errorLog);
            },
            $pair->close(...),
            $pair->close(...),
            $triggers->restore(...),
            static function () use ($logFileProperty, $previousLogFile, $errorLogProperty, $previousErrorLog, $previousLevel): void {
                $logFileProperty->setValue(null, $previousLogFile);
                $errorLogProperty->setValue(null, $previousErrorLog);
                Logger::setWriteLevel($previousLevel);
            },
            static function () use ($oldFs, $oldRouter, $oldBackupDir, $oldLogFile): void {
                Hilos::$fs = $oldFs;
                Hilos::$sr = $oldRouter;
                $name = EnvConstants::BACKUP_DIR->name;
                $oldBackupDir === false ? putenv($name) : putenv($name . '=' . $oldBackupDir);
                $name = EnvConstants::DAEMON_LOG_FILE->name;
                $oldLogFile === false ? putenv($name) : putenv($name . '=' . $oldLogFile);
            },
            static fn () => FixtureCleanup::removeTree($root),
            static fn () => TruthSourceRegistry::unregisterAgent(self::OWNER),
            static fn () => TruthSourceRegistry::unregisterAgent(self::SETTINGS_OWNER),
        );
    }
}

/** Mounts the private archive at the address the running archiver uses. */
final class UpgradeArchiveFsContext extends FsContext
{
    /** @param string $archive Absolute path inside this case's temporary directory */
    public function __construct(private readonly string $archive)
    {
    }

    /** Registers the case directory with the cluster scope required for archive files. */
    public function configure(): void
    {
        $this->registerDirectory(self::CHANGE_LOG_ARCHIVE, $this->archive, DirectoryScope::CLUSTER);
    }
}
