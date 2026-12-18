<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Demo\Chat\Agents\Hilos\DemoHilosChangeLogArchiverAgent;
use Demo\Chat\Database\Database;
use Demo\Chat\Hilos as ChatHilos;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogFeedPage;
use Demo\Chat\Tests\Fixtures\ChatDatabasePair;
use Demo\Chat\Tests\Fixtures\TriggerFixtureState;
use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceOperations;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\Archive\ChangeLogArchiveBoundary;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchFile;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchForget;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReport;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturn;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchRows;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchTransfer;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\Archive\ChangeLogNightlyTransfer;
use Hilos\Database\ChangeLog\Archive\ChangeLogRetention;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\ChangeLogPartitions;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedAnchor;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedFilter;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedItem;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedItemKind;
use Hilos\Database\ChangeLog\Section\ChangeLogHistoryFilter;
use Hilos\Database\ChangeLog\Section\ChangeLogHistoryRow;
use Hilos\Database\ChangeLog\Section\ChangeLogReceipt as SectionReceipt;
use Hilos\Database\ConnectionReadBoundary;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database as FrameworkDatabase;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseNames;
use Hilos\Database\DatabaseSql;
use Hilos\Database\Entity\Item\ChangeLogBatch;
use Hilos\Database\Entity\Item\ChangeLogChange;
use Hilos\Database\Entity\Item\ChangeLogEntry;
use Hilos\Database\Entity\Item\ChangeLogField;
use Hilos\Database\Entity\Item\ChangeLogReceipt;
use Hilos\Database\Entity\Item\ChangeLogTable;
use Hilos\Database\Entity\Item\ChangeLogValue;
use Hilos\Database\Exception\DatabaseParamsException;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Exception\SqlRuntime\GoneAwayException;
use Hilos\Database\Exception\SqlRuntime\LostConnectionException;
use Hilos\Database\Exception\SqlRuntime\TableNotFoundException;
use Hilos\Database\Exception\TestRollbackRefusedException;
use Hilos\Database\Exception\TestRollbackSqlRefusedException;
use Hilos\Database\Exception\Transaction\NestedTransactionRefusedException;
use Hilos\Database\Exception\Transaction\TransactionNotOpenException;
use Hilos\Database\Migration;
use Hilos\Database\Object\Collection\ChangeLogEntries as ObjectChangeLogEntries;
use Hilos\Database\Object\Collection\ChangeLogReceipts as ObjectChangeLogReceipts;
use Hilos\Database\Object\Item\ChangeLogReceipt as ObjectChangeLogReceipt;
use Hilos\Database\Object\Objects;
use Hilos\Database\ResultSet\ResultSetCollection;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\View\Collection\ChangeLogEntries as ViewChangeLogEntries;
use Hilos\Database\View\Item\ChangeLogBatch as BatchView;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogEntryReadActionDTO;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogReceiptReadActionDTO;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Tables\ChangeLog\HilosChangeLogFeedTable;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTable;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Utils\Helpers\TimeHelper;
use mysqli;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;

/** Uses real commits and a second connection to observe the transfer between its phases. */
final class ChangeLogArchiveTransferIntegrationTest extends IntegrationTestCase
{
    private const string OWNER = 'archive-transfer-test';
    private const string EARLIER = '2001-02';
    private const string MONTH = '2001-03';
    private const string NEIGHBOR = '2001-04';
    private const string EMPTY = '2001-05';
    private const string SETTING = 'journal.archive.transfer.setting';
    private const string RUN_ACTION = 'archive.test.run';
    private const string AGE_OWNER = 'archive-transfer-aging';
    private const string RETENTION_OWNER = 'archive-transfer-retention';
    private const int BARRIER_TIMEOUT_SECONDS = 10;
    private const string PENDING_READ = 'SELECT CONNECTION_ID() AS id; SELECT GET_LOCK(?, ?)';

    /** @var list<int> */
    private array $receipts = [];
    /** @var list<int> */
    private array $entries = [];
    private ?int $tableId = null;
    private ?int $fieldId = null;

    /** Claims the archive owner for cases in either journal. */
    protected function setUp(): void
    {
        parent::setUp();
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        OwnershipDeclaration::claimDb(DemoHilosChangeLogArchiverAgent::class, self::OWNER);
    }

    private function createJournalMetadata(): void
    {
        Database::sql('INSERT INTO ' . $this->table(ChangeLogTable::_table) . ' (name) VALUES (?)', [self::OWNER]);
        $this->tableId = Database::lastInsertId();
        Database::sql('INSERT INTO ' . $this->table(ChangeLogField::_table) . ' (table_id, name) VALUES (?, ?)', [$this->tableId, 'body']);
        $this->fieldId = Database::lastInsertId();
    }

    /** Cleans journal rows and files owned by cases that use the shared archive. */
    protected function tearDown(): void
    {
        try {
            if ($this->tableId === null) {
                return;
            }

            foreach ($this->entries as $entry) {
                Database::sql(
                    'DELETE v FROM ' . $this->table(ChangeLogValue::_table) . ' v JOIN ' . $this->table(ChangeLogChange::_table)
                    . ' c ON c.id = v.change_id AND c.created_at = v.created_at WHERE c.log_id = ?',
                    [$entry],
                );
                Database::sql('DELETE FROM ' . $this->table(ChangeLogChange::_table) . ' WHERE log_id = ?', [$entry]);
                Database::sql('DELETE FROM ' . $this->table(ChangeLogEntry::_table) . ' WHERE id = ?', [$entry]);
            }
            foreach ($this->receipts as $receipt) {
                Database::sql('DELETE FROM ' . $this->table(ChangeLogReceipt::_table) . ' WHERE id = ?', [$receipt]);
            }
            if ($this->fieldId !== null) {
                foreach ([self::EARLIER, self::MONTH, self::NEIGHBOR, self::EMPTY] as $month) {
                    Database::sql('DELETE FROM ' . $this->table(ChangeLogBatch::_table) . ' WHERE month = ?', [$month]);
                    foreach ([1, 2] as $version) {
                        $path = $this->path($month, $version);
                        FsPath::delete($path);
                        FsPath::delete($path . '.part');
                    }
                }
                Database::sql('DELETE FROM ' . $this->table(ChangeLogField::_table) . ' WHERE id = ?', [$this->fieldId]);
            }
            Database::sql('DELETE FROM ' . $this->table(ChangeLogTable::_table) . ' WHERE id = ?', [$this->tableId]);
            // SQL fixtures dispose of the batches outside their ORM action path.
            Hilos::$db->forgetLoadedDataForTest();
        } finally {
            TruthSourceRegistry::unregisterAgent(self::OWNER);
            parent::tearDown();
        }
    }

    public function testSelectsReceiptOperationsAndBareEntriesAtTheUtcBoundary(): void
    {
        $this->createJournalMetadata();
        $month = ChangeLogMonth::fromString(self::MONTH);
        $receipt = $this->receipt($month->startMs() + 1, 2);
        $earlierReceipt = $this->receipt($month->startMs(), 1);
        $closedReceipt = $this->receipt($month->startMs() + 2);
        $neighbor = $this->receipt($month->endMs());
        $openInArchive = $this->receipt($month->startMs() - 1, 1);
        $this->batchState(self::EARLIER, ChangeLogBatchState::Archived, openReceipts: [$openInArchive]);
        Database::sql('DELETE FROM ' . $this->table(ChangeLogReceipt::_table) . ' WHERE id = ?', [$openInArchive]);

        $crossMonth = $this->entry($month->endMs(), $receipt, withValue: true);
        $neighborTail = $this->entry($month->startMs(), $neighbor);
        $bare = $this->entry($month->startMs(), null);
        $late = $this->entry($month->endMs() - 1, $openInArchive);
        $nextBare = $this->entry($month->endMs(), null);

        $batch = $this->transfer(self::MONTH, new ChangeLogBatchTransfer(portionRows: 4));

        self::assertSame(ChangeLogBatchState::Archived->value, $batch->state);
        self::assertSame(1, $batch->fileVersion);
        self::assertSame(3, $batch->entries);
        self::assertGreaterThan(0, $batch->database_bytes);
        $file = $this->path(self::MONTH);
        self::assertSame(FsPath::size($file), $batch->file_bytes);
        self::assertSame(FsPath::hash('sha256', $file), $batch->fileSha256);
        self::assertSame([$receipt, $earlierReceipt], $batch->openReceipts);
        self::assertSame([
            $openInArchive => self::EARLIER, $receipt => self::MONTH, $earlierReceipt => self::MONTH,
        ], Hilos::$db->changeLogBatches->openReceiptMonths());
        self::assertSame($batch->fileSha256, $this->transfer(self::MONTH, new ChangeLogBatchTransfer())->fileSha256);

        $fileRows = iterator_to_array(ChangeLogBatchFile::read($file));
        self::assertSame([
            ChangeLogReceipt::_table,
            ChangeLogReceipt::_table, ChangeLogEntry::_table, ChangeLogChange::_table, ChangeLogValue::_table,
            ChangeLogReceipt::_table, ChangeLogEntry::_table, ChangeLogEntry::_table,
        ], array_column($fileRows, ChangeLogBatchFile::TABLE_KEY));
        [$first, $open, $entry, $change, $value, $closed, $withoutReceipt, $lateEntry] = array_column($fileRows, ChangeLogBatchFile::ROW_KEY);
        self::assertSame($earlierReceipt, $first[ChangeLogReceipt::id]);
        self::assertSame($receipt, $open[ChangeLogReceipt::id]);
        self::assertSame(2, $open[ChangeLogReceipt::open_handovers]);
        self::assertSame($crossMonth, $entry[ChangeLogEntry::id]);
        self::assertSame($receipt, $entry[ChangeLogEntry::receipt_id]);
        self::assertSame(hash('sha256', 'archive fixture', true), $entry[ChangeLogEntry::record_key_hash]);
        self::assertSame($crossMonth, $change[ChangeLogChange::log_id]);
        self::assertSame(1, $change[ChangeLogChange::old_present]);
        self::assertSame($change[ChangeLogChange::id], $value[ChangeLogValue::change_id]);
        self::assertIsInt($value[ChangeLogValue::change_id]);
        self::assertSame('9007199254740993', $value[ChangeLogValue::old_value]);
        self::assertSame('after', $value[ChangeLogValue::new_value]);
        self::assertSame($closedReceipt, $closed[ChangeLogReceipt::id]);
        self::assertSame($bare, $withoutReceipt[ChangeLogEntry::id]);
        self::assertSame($late, $lateEntry[ChangeLogEntry::id]);
        foreach ([$crossMonth, $bare, $late] as $removed) {
            self::assertFalse($this->exists(ChangeLogEntry::_table, $removed));
        }
        foreach ([$neighborTail, $nextBare] as $retained) {
            self::assertTrue($this->exists(ChangeLogEntry::_table, $retained));
        }
        self::assertTrue($this->exists(ChangeLogReceipt::_table, $neighbor));
    }

    public function testWideUnsignedKeysStayExactAndOpenReceiptsMustFitMetadata(): void
    {
        $this->createJournalMetadata();
        $month = ChangeLogMonth::fromString(self::MONTH);
        $neighbor = $this->receipt($month->endMs());
        $wideReceipt = '9223372036854775808';
        $firstEntry = '9223372036854775808';
        $neighborEntry = '9223372036854775809';
        $lastEntry = '18446744073709551615';
        $receiptTable = $this->table(ChangeLogReceipt::_table);
        $entryTable = $this->table(ChangeLogEntry::_table);
        $nextIds = Database::sql(
            'SELECT TABLE_NAME, AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (?, ?)',
            [ChangeLogDatabase::configuredName(), ChangeLogReceipt::_table, ChangeLogEntry::_table],
        )->rows();
        try {
            Database::sql(
                "INSERT INTO {$receiptTable} (id, created_at, channel, action, open_handovers) VALUES (?, ?, ?, ?, 1)",
                [$wideReceipt, $month->startMs(), 'agent', self::OWNER],
            );
            foreach ([[$firstEntry, $wideReceipt], [$neighborEntry, $neighbor], [$lastEntry, $wideReceipt]] as [$id, $receipt]) {
                Database::sql(
                    "INSERT INTO {$entryTable} (id, receipt_id, created_at, table_id, record_key, mutation_type) VALUES (?, ?, ?, ?, ?, ?)",
                    [$id, $receipt, $month->startMs(), $this->tableId, 'archive fixture', 'update'],
                );
            }

            $transfer = new ChangeLogBatchTransfer(portionRows: 1);
            try {
                $this->transfer(self::MONTH, $transfer);
                self::fail('An open receipt outside the metadata integer range cannot be archived');
            } catch (FileWriteException $failure) {
                self::assertStringContainsString($wideReceipt . ' exceeds the batch metadata integer range', $failure->getMessage());
            }
            self::assertFileDoesNotExist($this->path(self::MONTH));
            self::assertCount(3, Database::sql("SELECT id FROM {$entryTable} WHERE table_id = ?", [$this->tableId])->rows());

            Database::sql("UPDATE {$receiptTable} SET open_handovers = 0 WHERE id = CAST(? AS UNSIGNED)", [$wideReceipt]);
            $batch = $this->transfer(self::MONTH, $transfer);
            self::assertSame(ChangeLogBatchState::Archived->value, $batch->state);
            self::assertSame([], $batch->openReceipts);
            $path = $this->path(self::MONTH);
            $rows = array_column(iterator_to_array(ChangeLogBatchFile::read($path)), ChangeLogBatchFile::ROW_KEY);
            self::assertSame([$wideReceipt, $firstEntry, $lastEntry], array_column($rows, ChangeLogEntry::id));
            $jsonl = gzdecode(FsPath::read($path));
            self::assertStringContainsString('"id":' . $lastEntry . ',', $jsonl);
            self::assertStringContainsString('"receipt_id":' . $wideReceipt . ',', $jsonl);
            self::assertSame(
                [['id' => $neighborEntry]],
                Database::sql("SELECT id FROM {$entryTable} WHERE table_id = ?", [$this->tableId])->rows(),
            );
        } finally {
            Database::sql("DELETE FROM {$entryTable} WHERE table_id = ?", [$this->tableId]);
            Database::sql("DELETE FROM {$receiptTable} WHERE id = CAST(? AS UNSIGNED)", [$wideReceipt]);
            foreach ($nextIds as $row) {
                Database::sql('ALTER TABLE ' . $this->table($row['TABLE_NAME']) . ' AUTO_INCREMENT = ?', [(int)$row['AUTO_INCREMENT']]);
            }
        }
    }

    public function testShortStorageWriteAfterReadbackLeavesTheWholeOperationLive(): void
    {
        $this->createJournalMetadata();
        $month = ChangeLogMonth::fromString(self::MONTH);
        $receipt = $this->receipt($month->startMs(), 1);
        $entry = $this->entry($month->startMs(), $receipt, withValue: true);
        $path = $this->path(self::MONTH);
        $shortened = false;
        $afterReadback = static function (string $label, int $seconds, Closure $work) use ($path, &$shortened): mixed {
            self::assertSame('archive change log ' . self::MONTH . ': write', $label);
            $result = $work();
            if (!$shortened && !Database::hasOpenTransactions() && $result === [null, null, null, null]) {
                $part = $path . '.part';
                FsPath::write($part, substr(FsPath::read($part), 0, -1));
                $shortened = true;
            }
            return $result;
        };

        try {
            $this->transfer(self::MONTH, new ChangeLogBatchTransfer($afterReadback));
            self::fail('A short write after readback must stop the transfer');
        } catch (FileReadException $failure) {
            self::assertStringContainsString('SHA-256 differs', $failure->getMessage());
        }

        self::assertTrue($shortened);
        self::assertFileDoesNotExist($path);
        self::assertFalse(isset(Hilos::$db->changeLogBatches[self::MONTH]));
        self::assertTrue($this->exists(ChangeLogReceipt::_table, $receipt));
        self::assertTrue($this->exists(ChangeLogEntry::_table, $entry));
        $change = Database::sql('SELECT id FROM ' . $this->table(ChangeLogChange::_table) . ' WHERE log_id = ?', [$entry])->field('id');
        self::assertNotNull($change);
        self::assertNotNull(Database::sql(
            'SELECT id FROM ' . $this->table(ChangeLogValue::_table) . ' WHERE change_id = ?',
            [(int)$change],
        )->field('id'));
    }

    public function testDiscardedSnapshotAndOrphanFileAreSafeToRetry(): void
    {
        $this->createJournalMetadata();
        $month = ChangeLogMonth::fromString(self::MONTH);
        $receipt = $this->receipt($month->startMs(), 1);
        $entry = $this->entry($month->startMs(), $receipt, withValue: true);
        $path = $this->path(self::MONTH);
        $failure = new RuntimeException('Stopped before publication');
        $sawCommit = false;
        $interrupted = false;
        $interrupt = static function (string $label, int $seconds, Closure $work) use ($path, $failure, &$sawCommit, &$interrupted): mixed {
            self::assertSame('archive change log ' . self::MONTH . ': write', $label);
            self::assertSame(120, $seconds);
            if ($sawCommit && !$interrupted) {
                $interrupted = true;
                self::assertFalse(Database::hasOpenTransactions());
                self::assertFileExists($path . '.part');
                self::assertFileDoesNotExist($path);
                throw $failure;
            }
            $wasOpen = Database::hasOpenTransactions();
            $result = $work();
            $sawCommit = $sawCommit || ($wasOpen && !Database::hasOpenTransactions());
            return $result;
        };

        try {
            $this->transfer(self::MONTH, new ChangeLogBatchTransfer($interrupt));
            self::fail('The snapshot callback must stop the transfer before publication');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
        self::assertTrue($sawCommit);
        self::assertTrue($this->exists(ChangeLogReceipt::_table, $receipt));
        self::assertTrue($this->exists(ChangeLogEntry::_table, $entry));
        self::assertArrayNotHasKey(self::MONTH, Hilos::$db->changeLogBatches);
        self::assertFileDoesNotExist($path);
        self::assertFileDoesNotExist($path . '.part');

        FsPath::write($path, 'unrecorded publication');
        FsPath::write($path . '.part', 'unfinished write');
        $batch = $this->transfer(self::MONTH, new ChangeLogBatchTransfer());
        self::assertSame(1, $batch->fileVersion);
        self::assertSame(ChangeLogBatchState::Archived->value, $batch->state);
        self::assertFileDoesNotExist($path . '.part');
        self::assertFalse($this->exists(ChangeLogEntry::_table, $entry));
    }

    /** @return array<string, array{bool}> Direct retry and the first pass of the real owner */
    public static function recoveryPaths(): array
    {
        return ['direct retry' => [false], 'owner first tick' => [true]];
    }

    /** @param bool $firstTick Whether the retry goes through the archive owner */
    #[DataProvider('recoveryPaths')]
    public function testResumesTheSameVersionAfterOneWholeOperationCommits(bool $firstTick): void
    {
        $this->createJournalMetadata();
        $partitions = $this->partitions();
        $month = ChangeLogMonth::fromString(self::MONTH);
        $first = $this->receipt($month->startMs());
        $second = $this->receipt($month->startMs() + 1);
        $firstEntry = $this->entry($month->startMs(), $first, withValue: true);
        $secondEntry = $this->entry($month->startMs() + 1, $second, withValue: true);
        $path = $this->path(self::MONTH);
        $failure = new RuntimeException('Stopped after first deletion');
        $interrupt = function (string $label, int $seconds, Closure $work) use (
            $first, $firstEntry, $second, $secondEntry, $path, $failure, $firstTick,
        ): mixed {
            self::assertSame(120, $seconds);
            $result = $work();
            if ($label === 'archive change log ' . self::MONTH . ': delete') {
                self::assertFalse(Database::hasOpenTransactions());
                self::assertFileExists($path);
                self::assertSame(ChangeLogBatchState::Transferring->value, $this->storedBatchState(self::MONTH));
                if (!$this->exists(ChangeLogReceipt::_table, $first)) {
                    self::assertFalse($this->exists(ChangeLogEntry::_table, $firstEntry));
                    self::assertTrue($this->exists(ChangeLogReceipt::_table, $second));
                    self::assertTrue($this->exists(ChangeLogEntry::_table, $secondEntry));
                    throw $failure;
                }
                if (!$firstTick) {
                    self::assertTrue($this->exists(ChangeLogEntry::_table, $firstEntry));
                }
            }
            return $result;
        };
        try {
            $this->transfer(self::MONTH, new ChangeLogBatchTransfer($interrupt, $firstTick ? 1 : 4));
            self::fail('The first whole operation should have committed before interruption');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }

        $digest = FsPath::hash('sha256', $path);
        $setDigest = 'UPDATE ' . $this->table(ChangeLogBatch::_table) . ' SET file_sha256 = ? WHERE month = ?';
        Database::sql($setDigest, [str_repeat('0', 64), self::MONTH]);
        try {
            $this->transfer(self::MONTH, new ChangeLogBatchTransfer());
            self::fail('A digest mismatch must stop further deletion');
        } catch (FileReadException $caught) {
            self::assertStringContainsString('SHA-256 differs', $caught->getMessage());
        }
        self::assertTrue($this->exists(ChangeLogEntry::_table, $secondEntry));
        self::assertSame(ChangeLogBatchState::Transferring->value, $this->storedBatchState(self::MONTH));
        Database::sql($setDigest, [$digest, self::MONTH]);

        $this->batchState(self::EARLIER, ChangeLogBatchState::Transferring);
        try {
            $this->transfer(self::EARLIER, new ChangeLogBatchTransfer());
            self::fail('An interrupted batch with no file must be refused');
        } catch (FileReadException $caught) {
            self::assertStringContainsString(self::EARLIER, $caught->getMessage());
        }

        if ($firstTick) {
            $agent = new DemoHilosChangeLogArchiverAgent();
            $declarations = [];
            $agent->bindLongOperation(static function (string $what, float $seconds) use (&$declarations): void {
                self::assertSame(120.0, $seconds);
                $declarations[] = $what;
            });
            $this->underOwner($agent->onStart(...));
            self::assertSame([], $declarations);
            self::assertSame(ChangeLogBatchState::Transferring->value, $this->storedBatchState(self::MONTH));

            $this->underOwner($agent->onTick(...));
            self::assertSame('archive change log: list interrupted months', $declarations[0]);
            self::assertContains('archive change log ' . self::EARLIER . ': delete', $declarations);
            self::assertContains('archive change log ' . self::MONTH . ': delete', $declarations);
            $afterFirstPass = $declarations;
            $this->underOwner($agent->onTick(...));
            self::assertSame($afterFirstPass, $declarations);
        } else {
            $transfer = new ChangeLogBatchTransfer(portionRows: 4);
            self::assertSame([self::MONTH], $this->underOwner($transfer->resumeInterrupted(...)));
        }

        self::assertSame(ChangeLogBatchState::Transferring->value, $this->storedBatchState(self::EARLIER));
        self::assertSame(ChangeLogBatchState::Archived->value, $this->storedBatchState(self::MONTH));
        $batch = Hilos::$db->changeLogBatches->readForTransfer(self::MONTH);
        self::assertSame(1, $batch->fileVersion);
        self::assertSame($digest, $batch->fileSha256);
        self::assertSame($digest, FsPath::hash('sha256', $path));
        self::assertFileDoesNotExist($this->path(self::MONTH, 2));
        foreach (ChangeLogBatchFile::read($path) as $row) {
            self::assertFalse($this->exists($row[ChangeLogBatchFile::TABLE_KEY], (int)$row[ChangeLogBatchFile::ROW_KEY]['id']));
        }
        self::assertSame($partitions, $this->partitions());
    }

    public function testOversizedOperationKeepsParentsUntilTheirChildrenAreDeleted(): void
    {
        $this->createJournalMetadata();
        $month = ChangeLogMonth::fromString(self::MONTH);
        $receipt = $this->receipt($month->startMs(), 1);
        $entry = $this->entry($month->startMs(), $receipt, withValue: true);
        $change = (int)Database::sql('SELECT id FROM ' . $this->table(ChangeLogChange::_table) . ' WHERE log_id = ?', [$entry])->field('id');
        $value = (int)Database::sql('SELECT id FROM ' . $this->table(ChangeLogValue::_table) . ' WHERE change_id = ?', [$change])->field('id');
        $deletions = [];
        $observe = function (string $label, int $seconds, Closure $work) use ($receipt, $entry, $change, $value, &$deletions): mixed {
            $result = $work();
            if (str_ends_with($label, ': delete')) {
                $deletions[] = [
                    $this->exists(ChangeLogValue::_table, $value),
                    $this->exists(ChangeLogChange::_table, $change),
                    $this->exists(ChangeLogEntry::_table, $entry),
                    $this->exists(ChangeLogReceipt::_table, $receipt),
                ];
            }
            return $result;
        };

        $batch = $this->transfer(self::MONTH, new ChangeLogBatchTransfer($observe, 1));
        self::assertSame(ChangeLogBatchState::Archived->value, $batch->state);
        self::assertSame([
            [true, true, true, true],
            [false, true, true, true],
            [false, false, true, true],
            [false, false, false, true],
            [false, false, false, false],
        ], array_values(array_unique($deletions, SORT_REGULAR)));
    }

    public function testEmptyAndReturnedMonthsAndExactRefusals(): void
    {
        $this->createJournalMetadata();
        $transfer = new ChangeLogBatchTransfer();
        self::assertNull($this->transfer(self::EMPTY, $transfer));
        self::assertArrayNotHasKey(self::EMPTY, Hilos::$db->changeLogBatches);
        self::assertFileDoesNotExist($this->path(self::EMPTY));
        self::assertFileDoesNotExist($this->path(self::EMPTY) . '.part');

        $this->batchState(self::EARLIER, ChangeLogBatchState::Returned, protected: true);
        $this->batchState(self::NEIGHBOR, ChangeLogBatchState::Returning);
        foreach ([
            ChangeLogMonth::current(TimeHelper::nowMs())->toString() => 'Only a past month can move to the archive',
            self::EARLIER => 'Month ' . self::EARLIER . ' was returned and stays in the database until it is sent back',
            self::NEIGHBOR => 'Month ' . self::NEIGHBOR . ' is being returned',
        ] as $month => $message) {
            try {
                $this->transfer($month, $transfer);
                self::fail('The month must be refused in its current state');
            } catch (ValidationException $caught) {
                self::assertSame($message, $caught->getMessage());
            }
        }

        $this->batchState(self::MONTH, ChangeLogBatchState::Returned);
        FsPath::write($this->path(self::MONTH), 'previous file version');
        $this->receipt(ChangeLogMonth::fromString(self::MONTH)->startMs(), 1);
        $batch = $this->transfer(self::MONTH, $transfer);
        self::assertSame(2, $batch->fileVersion);
        self::assertSame(0, $batch->entries);
        self::assertGreaterThan(0, $batch->database_bytes);
        self::assertSame('previous file version', FsPath::read($this->path(self::MONTH)));
    }

    /** An entry follows its live receipt's month or uses its own month when its open receipt is in the archive. */
    public function testOperationMonthsUseReceiptAndEntryDatesBeforeTheExclusiveLimit(): void
    {
        $this->withIsolatedArchive(function (): void {
            $receiptMonth = ChangeLogMonth::fromString(self::EARLIER);
            $archivedReceipt = $this->receipt($receiptMonth->startMs(), 1);
            $batch = $this->transfer(self::EARLIER, new ChangeLogBatchTransfer());
            self::assertSame([$archivedReceipt], $batch->openReceipts);

            $liveReceipt = $this->receipt($receiptMonth->startMs());
            $bareMonth = ChangeLogMonth::fromString(self::MONTH);
            $continuationMonth = ChangeLogMonth::fromString(self::NEIGHBOR);
            $lateEntryMonth = ChangeLogMonth::fromString(self::EMPTY);
            $bareEntry = $this->entry($bareMonth->startMs(), null);
            $continuation = $this->entry($continuationMonth->startMs(), $archivedReceipt);
            $lateEntry = $this->entry($lateEntryMonth->startMs(), $liveReceipt);

            $limit = ChangeLogMonth::current($lateEntryMonth->endMs());
            $this->receipt($limit->startMs());
            $archivedOpenReceipts = array_keys(Hilos::$db->changeLogBatches->openReceiptMonths());
            self::assertSame([$archivedReceipt], $archivedOpenReceipts);
            $rows = ChangeLogBatchRows::forJournal();
            $entriesFor = static function (ChangeLogMonth $month) use ($rows, $archivedOpenReceipts): array {
                $ids = [];
                foreach ($rows->operations($month, $archivedOpenReceipts, 1) as $item) {
                    if ($item[ChangeLogBatchFile::TABLE_KEY] === ChangeLogEntry::_table) {
                        $ids[] = (int)$item[ChangeLogBatchFile::ROW_KEY][ChangeLogEntry::id];
                    }
                }
                return $ids;
            };

            self::assertSame(
                [self::EARLIER, self::MONTH, self::NEIGHBOR],
                $rows->operationMonthsBefore($limit, $archivedOpenReceipts),
            );
            self::assertSame([$lateEntry], $entriesFor($receiptMonth));
            self::assertSame([$bareEntry], $entriesFor($bareMonth));
            self::assertSame([$continuation], $entriesFor($continuationMonth));
            self::assertSame([], $entriesFor($lateEntryMonth));

            $this->underOwner(static fn () => (new ChangeLogBatchReturn())->returnMonth($receiptMonth));
            // Keep the original open id in both readers to exercise the live receipt check.
            self::assertSame([self::EARLIER, self::MONTH], $rows->operationMonthsBefore($limit, $archivedOpenReceipts));
            self::assertSame([$continuation, $lateEntry], $entriesFor($receiptMonth));
            self::assertSame([$bareEntry], $entriesFor($bareMonth));
            self::assertSame([], $entriesFor($continuationMonth));
            self::assertSame([], $entriesFor($lateEntryMonth));
        });
    }

    public function testLiveMonthReportFollowsTheReceiptAcrossTransferAndReturn(): void
    {
        $this->withIsolatedArchive(function (): void {
            $month = ChangeLogMonth::fromString(self::MONTH);
            $now = TimeHelper::nowMs();
            $receipt = $this->receipt($now);
            $this->entry($now, $receipt);
            $this->ageReceipt($receipt, split: true);
            $this->receipt($now);

            self::assertSame([self::MONTH], $this->reportLiveMonths());
            $this->transfer(self::MONTH, new ChangeLogBatchTransfer());
            self::assertSame([], $this->reportLiveMonths());
            $this->underOwner(static fn () => (new ChangeLogBatchReturn())->returnMonth($month));
            self::assertSame([self::MONTH], $this->reportLiveMonths());
        });
    }

    /** A returned month becomes due again when its protection is removed. */
    public function testDueMonthsRespectArchiveStateAndReturnProtection(): void
    {
        $this->withIsolatedArchive(function (): void {
            $transferring = '2000-12';
            $oldestDue = '2001-01';
            foreach ([$transferring, $oldestDue, self::EARLIER, self::MONTH, self::NEIGHBOR, self::EMPTY] as $month) {
                $this->entry(ChangeLogMonth::fromString($month)->startMs(), null);
            }
            $this->batchState($transferring, ChangeLogBatchState::Transferring);
            $this->batchState(self::EARLIER, ChangeLogBatchState::Archived);
            $this->batchState(self::MONTH, ChangeLogBatchState::Returning);
            $this->batchState(self::NEIGHBOR, ChangeLogBatchState::Returned, protected: true);
            $this->batchState(self::EMPTY, ChangeLogBatchState::Returned);

            $midnight = ChangeLogMonth::fromString('2002-06')->startMs();
            $monthKey = static fn (ChangeLogMonth $month): string => $month->toString();
            self::assertSame([$oldestDue], array_map($monthKey, ChangeLogNightlyTransfer::dueMonths(12, $midnight - 1)));
            self::assertSame([$oldestDue, self::EMPTY], array_map(
                $monthKey,
                ChangeLogNightlyTransfer::dueMonths(12, $midnight),
            ));
        });
    }

    /** One scan for every finite term answers each term exactly as its own due-month search does. */
    public function testDueMonthsByRetentionMatchDueMonthsOfEveryFiniteTerm(): void
    {
        $this->withIsolatedArchive(function (): void {
            $transferring = '2000-12';
            $oldestDue = '2001-01';
            foreach ([$transferring, $oldestDue, self::EARLIER, self::MONTH, self::NEIGHBOR, self::EMPTY] as $month) {
                $this->entry(ChangeLogMonth::fromString($month)->startMs(), null);
            }
            $this->batchState($transferring, ChangeLogBatchState::Transferring);
            $this->batchState(self::EARLIER, ChangeLogBatchState::Archived);
            $this->batchState(self::MONTH, ChangeLogBatchState::Returning);
            $this->batchState(self::NEIGHBOR, ChangeLogBatchState::Returned, protected: true);
            $this->batchState(self::EMPTY, ChangeLogBatchState::Returned);

            $monthKeys = static fn (array $months): array => array_map(
                static fn (ChangeLogMonth $month): string => $month->toString(),
                $months,
            );
            foreach (['2001-08', '2001-09', '2002-06', '2003-02', '2006-07'] as $evaluated) {
                $atMs = ChangeLogMonth::fromString($evaluated)->startMs();
                $byTerm = ChangeLogNightlyTransfer::dueMonthsByRetention($atMs);
                self::assertSame([3, 6, 12, 24, 60], array_keys($byTerm), $evaluated);
                foreach ($byTerm as $term => $months) {
                    self::assertSame(
                        $monthKeys(ChangeLogNightlyTransfer::dueMonths($term, $atMs)),
                        $monthKeys($months),
                        "{$term} months at {$evaluated}",
                    );
                }
            }
            self::assertSame(
                [[$oldestDue, self::EMPTY], [$oldestDue], [], [], []],
                array_map($monthKeys, array_values(
                    ChangeLogNightlyTransfer::dueMonthsByRetention(ChangeLogMonth::fromString('2001-09')->startMs()),
                )),
            );
        });
    }

    /** The nightly pass archives eligible months one at a time, oldest first. */
    public function testNightlyTransferKeepsYoungAndProtectedMonthsInTheDatabase(): void
    {
        $this->withIsolatedArchive(function (): void {
            $oldReceipt = $this->receipt(ChangeLogMonth::fromString(self::EARLIER)->startMs());
            $oldEntry = $this->entry(ChangeLogMonth::fromString(self::MONTH)->startMs(), null);
            $protectedEntry = $this->entry(ChangeLogMonth::fromString(self::NEIGHBOR)->startMs(), null);
            $this->batchState(self::NEIGHBOR, ChangeLogBatchState::Returned, protected: true);
            $youngMonth = ChangeLogMonth::current(TimeHelper::nowMs())->monthsEarlier(1);
            $youngEntry = $this->entry($youngMonth->startMs(), null);

            $this->withRetention(3, function () use ($oldReceipt, $oldEntry, $protectedEntry, $youngMonth, $youngEntry): void {
                $beforeSearch = null;
                $selectionReads = null;
                $agent = $this->fireNightlyTransfer(static function (string $operation) use (&$beforeSearch, &$selectionReads): void {
                    if ($selectionReads !== null) {
                        return;
                    }
                    if ($operation === 'archive change log: list due months') {
                        $beforeSearch = self::primarySelectCount();
                    } elseif ($operation === 'archive change log ' . self::EARLIER . ': write') {
                        self::assertNotNull($beforeSearch);
                        $selectionReads = self::primarySelectCount() - $beforeSearch;
                    }
                });
                self::assertTrue($this->exists(ChangeLogReceipt::_table, $oldReceipt));

                $this->underOwner($agent->onTick(...));
                self::assertSame(3, $selectionReads, 'Selection reads two batch facts and seeks only the first eligible month');
                self::assertSame(ChangeLogBatchState::Archived->value, $this->storedBatchState(self::EARLIER));
                self::assertFalse($this->exists(ChangeLogReceipt::_table, $oldReceipt));
                self::assertTrue($this->exists(ChangeLogEntry::_table, $oldEntry));

                $this->underOwner($agent->onTick(...));
                self::assertSame(ChangeLogBatchState::Archived->value, $this->storedBatchState(self::MONTH));
                self::assertFalse($this->exists(ChangeLogEntry::_table, $oldEntry));

                $this->underOwner($agent->onTick(...));
                self::assertSame(ChangeLogBatchState::Returned->value, $this->storedBatchState(self::NEIGHBOR));
                self::assertTrue($this->exists(ChangeLogEntry::_table, $protectedEntry));
                self::assertNull(Hilos::$db->changeLogBatches->readForTransfer($youngMonth->toString()));
                self::assertTrue($this->exists(ChangeLogEntry::_table, $youngEntry));
            });
        });
    }

    /** A fired nightly rule leaves old operations in the database with unlimited retention. */
    public function testNightlyTransferKeepsOldOperationsForever(): void
    {
        $this->withIsolatedArchive(function (): void {
            $receipt = $this->receipt(ChangeLogMonth::fromString(self::MONTH)->startMs());
            $entry = $this->entry(ChangeLogMonth::fromString(self::MONTH)->startMs(), $receipt);

            $this->withRetention(ChangeLogRetention::FOREVER, function () use ($receipt, $entry): void {
                $agent = $this->fireNightlyTransfer();
                $this->underOwner($agent->onTick(...));
                $this->underOwner($agent->onTick(...));

                self::assertNull(Hilos::$db->changeLogBatches->readForTransfer(self::MONTH));
                self::assertTrue($this->exists(ChangeLogReceipt::_table, $receipt));
                self::assertTrue($this->exists(ChangeLogEntry::_table, $entry));
            });
        });
    }

    public function testForgettingAnArchivedMonthRemovesItsFilesBatchAndLateEntry(): void
    {
        $this->withIsolatedArchive(function (): void {
            $month = ChangeLogMonth::fromString(self::MONTH);
            $receipt = $this->receipt($month->startMs(), openHandovers: 1);
            $entry = $this->entry($month->endMs(), $receipt, withValue: true);
            $this->transfer(self::MONTH, new ChangeLogBatchTransfer());
            self::assertContains($entry, $this->fileEntryIds());

            $late = $this->entry($month->startMs(), $receipt, withValue: true);
            $neighbor = $this->entry($month->endMs(), null);
            $secondVersion = $this->path(self::MONTH, 2);
            $part = $this->path(self::MONTH, 3) . '.part';
            $neighborFile = $this->path(self::NEIGHBOR);
            $unrelated = $secondVersion . '.notes';
            foreach ([$secondVersion, $part, $neighborFile, $unrelated] as $path) {
                FsPath::write($path, 'archive fixture');
            }

            self::assertSame(['entries' => 1, 'files' => 3, 'batch' => true], $this->underOwner(
                static fn (): array => (new ChangeLogBatchForget())->forget($month),
            ));

            self::assertFalse($this->exists(ChangeLogReceipt::_table, $receipt));
            self::assertFalse($this->exists(ChangeLogEntry::_table, $entry));
            self::assertFalse($this->exists(ChangeLogEntry::_table, $late));
            self::assertTrue($this->exists(ChangeLogEntry::_table, $neighbor));
            self::assertFileDoesNotExist($this->path(self::MONTH));
            self::assertFileDoesNotExist($secondVersion);
            self::assertFileDoesNotExist($part);
            self::assertFileExists($neighborFile);
            self::assertFileExists($unrelated);
            self::assertArrayNotHasKey(self::MONTH, Hilos::$db->changeLogBatches);
        });
    }

    public function testForgettingWhileAnotherProcessHoldsTheArchiveBoundaryRemovesNothing(): void
    {
        $this->withIsolatedArchive(function (): void {
            $month = ChangeLogMonth::fromString(self::MONTH);
            $receipt = $this->receipt($month->startMs(), openHandovers: 1);
            $this->entry($month->endMs(), $receipt, withValue: true);
            $this->transfer(self::MONTH, new ChangeLogBatchTransfer());
            $late = $this->entry($month->startMs(), $receipt, withValue: true);
            $forget = static fn (): array => (new ChangeLogBatchForget())->forget($month);

            ChangeLogArchiveBoundary::tryHold(function () use ($forget): void {
                try {
                    $this->underOwner($forget);
                    self::fail('A forget behind a held archive boundary must be refused');
                } catch (ValidationException $failure) {
                    self::assertSame(ChangeLogBatchForget::BOUNDARY_HELD_REFUSAL, $failure->getMessage());
                }
            });

            self::assertTrue($this->exists(ChangeLogEntry::_table, $late));
            self::assertFileExists($this->path(self::MONTH));
            self::assertArrayHasKey(self::MONTH, Hilos::$db->changeLogBatches);
            self::assertSame(['entries' => 1, 'files' => 1, 'batch' => true], $this->underOwner($forget));
        });
    }

    public function testForgettingAMonthRemovesAContinuationOfAnEarlierArchivedReceipt(): void
    {
        $this->withIsolatedArchive(function (): void {
            $earlier = ChangeLogMonth::fromString(self::EARLIER);
            $month = ChangeLogMonth::fromString(self::MONTH);
            $receipt = $this->receipt($earlier->startMs(), openHandovers: 1);
            $batch = $this->transfer(self::EARLIER, new ChangeLogBatchTransfer());
            self::assertSame([$receipt], $batch->openReceipts);

            $this->entry($month->startMs(), null);
            $this->transfer(self::MONTH, new ChangeLogBatchTransfer());
            $continuation = $this->entry($month->startMs(), $receipt, withValue: true);
            $neighbor = $this->entry($month->endMs(), $receipt);
            $forget = static fn (): array => (new ChangeLogBatchForget())->forget($month);

            self::assertSame(['entries' => 1, 'files' => 1, 'batch' => true], $this->underOwner($forget));
            self::assertFalse($this->exists(ChangeLogEntry::_table, $continuation));
            self::assertTrue($this->exists(ChangeLogEntry::_table, $neighbor));
            self::assertFileExists($this->path(self::EARLIER));
            self::assertSame(ChangeLogBatchState::Archived->value, $this->storedBatchState(self::EARLIER));
            self::assertSame(['entries' => 0, 'files' => 0, 'batch' => false], $this->underOwner($forget));
        });
    }

    public function testDeletingAMissingEntryReportsZeroAffectedRows(): void
    {
        $this->withIsolatedArchive(function (): void {
            $month = ChangeLogMonth::fromString(self::MONTH);
            $entry = $this->entry($month->startMs(), null);
            $this->transfer(self::MONTH, new ChangeLogBatchTransfer());
            self::assertFalse($this->exists(ChangeLogEntry::_table, $entry));

            $rows = ChangeLogBatchRows::forJournal();
            self::assertSame([ChangeLogEntry::_table => 0], $this->underOwner(
                static fn () => $rows->delete([ChangeLogEntry::_table => [[$entry, $month->startMs()]]]),
            ));
        });
    }

    public function testForgettingAReturnedMonthRemovesItsCrossMonthEntries(): void
    {
        $this->withIsolatedArchive(function (): void {
            $month = ChangeLogMonth::fromString(self::MONTH);
            $receipt = $this->receipt($month->startMs());
            $firstEntry = $this->entry($month->startMs(), $receipt);
            $laterEntry = $this->entry($month->endMs(), $receipt, withValue: true);
            $this->transfer(self::MONTH, new ChangeLogBatchTransfer());
            $this->underOwner(static fn () => (new ChangeLogBatchReturn())->returnMonth($month));
            self::assertTrue($this->exists(ChangeLogEntry::_table, $laterEntry));

            self::assertSame(['entries' => 2, 'files' => 1, 'batch' => true], $this->underOwner(
                static fn (): array => (new ChangeLogBatchForget())->forget($month),
            ));
            self::assertFalse($this->exists(ChangeLogReceipt::_table, $receipt));
            self::assertFalse($this->exists(ChangeLogEntry::_table, $firstEntry));
            self::assertFalse($this->exists(ChangeLogEntry::_table, $laterEntry));
            self::assertFileDoesNotExist($this->path(self::MONTH));
            self::assertArrayNotHasKey(self::MONTH, Hilos::$db->changeLogBatches);
        });
    }

    public function testForgettingLiveRowsWithNoBatchCanBeRepeated(): void
    {
        $this->withIsolatedArchive(function (): void {
            $month = ChangeLogMonth::fromString(self::MONTH);
            $receipt = $this->receipt($month->startMs());
            $heldEntry = $this->entry($month->endMs(), $receipt);
            $bareEntry = $this->entry($month->startMs(), null);
            $forget = static fn (): array => (new ChangeLogBatchForget())->forget($month);

            self::assertSame(['entries' => 2, 'files' => 0, 'batch' => false], $this->underOwner($forget));
            self::assertFalse($this->exists(ChangeLogReceipt::_table, $receipt));
            self::assertFalse($this->exists(ChangeLogEntry::_table, $heldEntry));
            self::assertFalse($this->exists(ChangeLogEntry::_table, $bareEntry));
            self::assertSame(['entries' => 0, 'files' => 0, 'batch' => false], $this->underOwner($forget));
        });
    }

    public function testForgettingTheCurrentUtcMonthLeavesItIntact(): void
    {
        $this->withIsolatedArchive(function (): void {
            $month = ChangeLogMonth::current(TimeHelper::nowMs());
            $receipt = $this->receipt($month->startMs());
            $entry = $this->entry($month->startMs(), $receipt);

            try {
                $this->underOwner(static fn (): array => (new ChangeLogBatchForget())->forget($month));
                self::fail('The current month must be refused');
            } catch (ValidationException $failure) {
                self::assertSame('Only a past month can be forgotten: ' . $month->toString(), $failure->getMessage());
            }

            self::assertTrue($this->exists(ChangeLogReceipt::_table, $receipt));
            self::assertTrue($this->exists(ChangeLogEntry::_table, $entry));
        });
    }

    public function testForgettingWithoutRemovePermissionLeavesJournalAndArchiveIntact(): void
    {
        $this->withIsolatedArchive(function (): void {
            $month = ChangeLogMonth::fromString(self::MONTH);
            $receipt = $this->receipt($month->startMs());
            $entry = $this->entry($month->startMs(), $receipt, withValue: true);
            $this->transfer(self::MONTH, new ChangeLogBatchTransfer());
            $this->underOwner(static fn () => (new ChangeLogBatchReturn())->returnMonth($month));
            $part = $this->path(self::MONTH) . '.part';
            FsPath::write($part, 'unfinished archive');

            TruthSourceRegistry::register(
                HilosDbContext::changeLogBatches,
                TruthSourceKeys::all(),
                self::OWNER,
                TruthSourceOperations::of(TruthSourceOperation::Update),
            );
            try {
                $this->underOwner(static fn (): array => (new ChangeLogBatchForget())->forget($month));
                self::fail('Forgetting requires the Remove operation');
            } catch (WriteNotAllowedException $failure) {
                self::assertStringContainsString('may not remove rows across the whole table', $failure->getMessage());
            } finally {
                OwnershipDeclaration::claimDb(DemoHilosChangeLogArchiverAgent::class, self::OWNER);
            }

            self::assertTrue($this->exists(ChangeLogReceipt::_table, $receipt));
            self::assertTrue($this->exists(ChangeLogEntry::_table, $entry));
            self::assertFileExists($this->path(self::MONTH));
            self::assertFileExists($part);
            self::assertSame(ChangeLogBatchState::Returned->value, $this->storedBatchState(self::MONTH));
        });
    }

    public function testForgettingCanResumeWhenOneReceiptSpansDeletionPortions(): void
    {
        $this->withIsolatedArchive(function (): void {
            $month = ChangeLogMonth::fromString(self::MONTH);
            $receipt = $this->receipt($month->startMs());
            $childRows = ChangeLogBatchTransfer::PORTION_ROWS + 1;
            Database::sql(
                'INSERT INTO ' . $this->table(ChangeLogEntry::_table)
                . ' (created_at, receipt_id, table_id, record_key, record_key_hash, mutation_type)'
                . ' SELECT ?, ?, ?, ?, UNHEX(?), ? FROM seq_1_to_' . $childRows,
                [$month->endMs(), $receipt, $this->tableId, 'archive fixture', hash('sha256', 'archive fixture'), 'update'],
            );
            $this->batchState(self::MONTH, ChangeLogBatchState::Transferring);
            $part = $this->path(self::MONTH) . '.part';
            FsPath::write($part, 'unfinished archive');

            $interruption = new RuntimeException('Stopped after the first deletion commit');
            $forget = new ChangeLogBatchForget(static function (string $label, int $seconds, Closure $work) use ($interruption): mixed {
                $result = $work();
                if (str_ends_with($label, ': delete rows')) {
                    throw $interruption;
                }
                return $result;
            });
            try {
                $this->underOwner(static fn (): array => $forget->forget($month));
                self::fail('The deletion commit must be interrupted');
            } catch (RuntimeException $failure) {
                self::assertSame($interruption, $failure);
            }
            self::assertTrue($this->exists(ChangeLogReceipt::_table, $receipt));
            self::assertFileExists($part);
            self::assertSame(ChangeLogBatchState::Transferring->value, $this->storedBatchState(self::MONTH));

            self::assertSame(['entries' => 1, 'files' => 1, 'batch' => true], $this->underOwner(
                static fn (): array => (new ChangeLogBatchForget())->forget($month),
            ));
            self::assertFalse($this->exists(ChangeLogReceipt::_table, $receipt));
            self::assertFileDoesNotExist($part);
            self::assertArrayNotHasKey(self::MONTH, Hilos::$db->changeLogBatches);
        });
    }

    /** A later part still writes under the receipt after its row has moved to the file. */
    public function testLocalPartsKeepTheirArchivedReceipt(): void
    {
        $this->createJournalMetadata();
        $this->withSettingJournal(function (): void {
            $closed = JournalReceiptScope::run(
                JournalReceiptData::agent('archive.test.age', self::OWNER),
                static function (): ?int {
                    self::insertSetting();
                    return JournalReceiptScope::currentId();
                },
            );
            self::assertNotNull($closed);
            $closedEntry = $this->settingEntry($closed);
            $this->ageReceipt($closed);

            $open = JournalReceiptScope::start(JournalReceiptData::agent('archive.test.parts', self::OWNER));
            self::assertNotNull($open);
            try {
                try {
                    $this->ageReceipt($open);
                    self::fail('Normal aging must refuse an open receipt');
                } catch (ValidationException $failure) {
                    self::assertSame("Journal receipt {$open} is still open", $failure->getMessage());
                }

                Database::sql(
                    'UPDATE ' . $this->table(ChangeLogReceipt::_table) . ' SET created_at = ? WHERE id = ?',
                    [ChangeLogMonth::fromString(self::MONTH)->startMs(), $open],
                );
                $batch = $this->transfer(self::MONTH, new ChangeLogBatchTransfer());
                self::assertSame(ChangeLogBatchState::Archived->value, $batch->state);
                self::assertSame([$open], $batch->openReceipts);
                self::assertSame(1, $this->fileReceiptHandovers($open));
                self::assertSame(0, $this->fileReceiptHandovers($closed));
                self::assertContains($closedEntry, $this->fileEntryIds());
                self::assertFalse($this->exists(ChangeLogEntry::_table, $closedEntry));
                self::assertFalse($this->exists(ChangeLogReceipt::_table, $open));

                JournalReceiptScope::runPart($open, self::OWNER, self::updateSetting(...));
                self::assertSame(self::MONTH, Hilos::$db->changeLogBatches->openReceiptMonths()[$open]);
                $late = $this->settingEntry($open);
                self::assertNotContains($late, $this->fileEntryIds());
                self::assertSettingJournalReads($late, self::MONTH);
            } finally {
                JournalReceiptScope::finish($open);
            }
            self::assertNull(JournalReceiptScope::currentId());
        });
    }

    /** @return array<string, array{bool}> The two possible commit orders */
    public static function receiptCommitOrders(): array
    {
        return ['close after the snapshot' => [true], 'close before the snapshot' => [false]];
    }

    /**
     * The isolated writer commits on its own primary connection while the archive's
     * primary connection keeps the original read view open.
     *
     * A fixture trigger stores the writer's receipt at the start of the archived month, and the
     * writer's receipt collection takes that stored moment back, so the receipt it holds keys the
     * same row the archive reads.
     *
     * @param bool $afterSnapshot Whether the change and hold release follow the first snapshot SELECT
     */
    #[DataProvider('receiptCommitOrders')]
    public function testOrdinaryReceiptUsesTheHandoverCountFromTheSnapshot(bool $afterSnapshot): void
    {
        $this->createJournalMetadata();
        $this->withSettingJournal(function () use ($afterSnapshot): void {
            $when = ChangeLogMonth::fromString(self::MONTH)->startMs();
            $trigger = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName()) . '.`archive_test_receipt_month`';
            Database::sql(
                "CREATE TRIGGER {$trigger} BEFORE INSERT ON " . $this->table(ChangeLogReceipt::_table)
                . ' FOR EACH ROW SET NEW.created_at = IF(NEW.action = ?, ?, NEW.created_at)',
                [self::RUN_ACTION, $when],
            );
            try {
                $this->archiveWithSettingWriter($afterSnapshot, $when);
            } finally {
                Database::sql("DROP TRIGGER {$trigger}");
            }
        });
    }

    /** A successful snapshot closes after a read leaves a second result pending. */
    public function testSnapshotCommitsWithAnUnreadResult(): void
    {
        try {
            $result = Database::readSnapshot(
                DatabaseNames::PRIMARY,
                static fn () => Database::sql('SELECT CONNECTION_ID() AS id; SELECT 1; SELECT 2'),
            );

            $session = Database::sql('SELECT CONNECTION_ID() AS id, @@in_transaction AS active')->row();
            self::assertSame((int) $result->field('id'), (int) $session['id']);
            self::assertSame(0, (int) $session['active']);
        } finally {
            // Let the fixture clean up even when the regression leaves SQL open.
            Database::sql(DatabaseSql::ROLLBACK);
        }
    }

    /** A rollback drains unread results and keeps the read failure while ending the old read view. */
    public function testSnapshotRollsBackWithAnUnreadResult(): void
    {
        $this->createJournalMetadata();
        $field = $this->table(ChangeLogField::_table);
        $read = 'SELECT name, CONNECTION_ID() AS connection_id FROM ' . $field . ' WHERE id = ?';
        $writer = self::openSecondSession();
        $refusal = new RuntimeException('Read interrupted');
        $connection = (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
        try {
            Database::readSnapshot(DatabaseNames::PRIMARY, function () use ($field, $read, $writer, $refusal): never {
                self::assertSame('body', Database::sql($read . '; SELECT 1', [$this->fieldId])->field('name'));
                $writer->begin_transaction();
                $writer->execute_query('UPDATE ' . $field . ' SET name = ? WHERE id = ?', ['updated', $this->fieldId]);
                $writer->commit();
                throw $refusal;
            });
            self::fail('The snapshot must propagate the read failure');
        } catch (RuntimeException $failure) {
            self::assertSame($refusal, $failure);
        } finally {
            $writer->close();
        }

        $active = (int) Database::sql('SELECT @@in_transaction AS active')->field('active');
        if ($active !== 0) {
            Database::sql(DatabaseSql::ROLLBACK);
        }
        self::assertSame(0, $active);
        $row = Database::readSnapshot(DatabaseNames::PRIMARY, fn (): ?array => Database::sql($read, [$this->fieldId])->row());
        self::assertSame('updated', $row['name']);
        self::assertSame($connection, (int) $row['connection_id']);
    }

    /** @return iterable<string, array{string}> Operations that can find the pending result's loss */
    public static function pendingReadLossPaths(): iterable
    {
        yield 'explicit continuation after a parameter error' => ['continuation'];
        yield 'drain before an independent statement' => ['statement'];
        yield 'drain before commit' => ['commit'];
        yield 'drain before rollback' => ['rollback'];
    }

    /**
     * The lock keeps the second result on the server while the first result is already buffered.
     *
     * @param string $operation Operation that first requests the unread result
     */
    #[DataProvider('pendingReadLossPaths')]
    public function testLossOfAnUnreadResultKeepsItsOriginalQuery(string $operation): void
    {
        $index = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $control = self::openSecondSession();
        $boundary = new ConnectionReadBoundary();
        $refusal = new RuntimeException('Read interrupted');
        $connectionId = null;
        $undoCalls = 0;
        try {
            Database::withSqlReadBoundary($index, $boundary, static function () use (
                $index, $control, $boundary, $operation, $refusal, &$connectionId, &$undoCalls,
            ): void {
                try {
                    Database::readSnapshot(DatabaseNames::PRIMARY, static function () use (
                        $control, $operation, $refusal, &$connectionId, &$undoCalls,
                    ): void {
                        Database::onRollback(static function () use (&$undoCalls): void {
                            $undoCalls++;
                        });
                        $results = self::startPendingRead($control);
                        $connectionId = (int) $results->firstRow()['id'];
                        $control->query('KILL CONNECTION ' . $connectionId);

                        if ($operation === 'continuation') {
                            try {
                                Database::sql('SELECT 1', [1]);
                                self::fail('Mismatched parameters must fail before draining the previous result');
                            } catch (DatabaseParamsException) {
                                $previousIndex = Database::getCurrentIndex();
                                Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
                                try {
                                    $results->collectAll();
                                } finally {
                                    Database::useConnection($previousIndex);
                                    self::assertSame($connectionId, (int) $results->firstRow()['id']);
                                }
                            }
                        } elseif ($operation === 'statement') {
                            Database::sql('SELECT 2');
                        } elseif ($operation === 'rollback') {
                            throw $refusal;
                        }
                    }, static fn (Closure $work) => $work());
                    self::fail('The snapshot must fail on the lost session');
                } catch (DatabaseRuntimeException $failure) {
                    self::assertNotSame('rollback', $operation);
                    self::assertSame($failure, $boundary->failure());
                } catch (RuntimeException $failure) {
                    self::assertSame('rollback', $operation);
                    self::assertSame($refusal, $failure);
                }
                self::assertDeliveryRetainsLoss($index, $boundary, self::PENDING_READ);
            });
        } finally {
            $control->close();
        }

        self::assertSame(1, $undoCalls);
        self::assertFalse(Database::hasOpenTransactions());
        $recovered = Database::withSqlReadBoundary(
            $index,
            new ConnectionReadBoundary(),
            static fn (): int => (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id'),
        );
        self::assertNotSame($connectionId, $recovered);
    }

    /** A fresh statement can replace the lost session outside a transaction and a delivery. */
    public function testImplicitDrainReconnectsOutsideTheDelivery(): void
    {
        $control = self::openSecondSession();
        try {
            $result = self::startPendingRead($control);
            $connectionId = (int) $result->firstRow()['id'];
            $control->query('KILL CONNECTION ' . $connectionId);

            $recovered = (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
            self::assertNotSame($connectionId, $recovered);
        } finally {
            $control->close();
        }
    }

    /** The failed commit stays primary when its fallback rollback discovers a later loss. */
    public function testCommitFailureStaysPrimaryWhenItsFallbackDrainLosesTheSession(): void
    {
        $index = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $control = self::openSecondSession();
        $boundary = new ConnectionReadBoundary();
        $query = 'SELECT 1; SELECT missing_column';
        $commitFailure = null;
        $undoCalls = 0;
        try {
            Database::withSqlReadBoundary($index, $boundary, static function () use (
                $index, $control, $boundary, $query, &$commitFailure, &$undoCalls,
            ): void {
                try {
                    Database::readSnapshot(DatabaseNames::PRIMARY, static function () use ($control, $query, &$undoCalls): void {
                        Database::sql($query);
                        Database::onRollback(static function () use ($control, &$undoCalls): void {
                            $undoCalls++;
                            $result = self::startPendingRead($control);
                            $control->query('KILL CONNECTION ' . (int) $result->firstRow()['id']);
                        });
                    }, static function (Closure $work) use (&$commitFailure): void {
                        try {
                            $work();
                        } catch (DatabaseRuntimeException $failure) {
                            $commitFailure = $failure;
                        } finally {
                            throw new RuntimeException('Finalizer interrupted');
                        }
                    });
                    self::fail('The snapshot must report the original commit failure');
                } catch (DatabaseRuntimeException $failure) {
                    self::assertSame($commitFailure, $failure);
                    self::assertSame($query, $failure->getQuery());
                    self::assertStringContainsString('Unknown column', $failure->getMessage());
                }
                self::assertDeliveryRetainsLoss($index, $boundary, self::PENDING_READ);
            });
        } finally {
            $control->close();
        }
        self::assertSame(1, $undoCalls);
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** SQL from undo sees the driver's first failure even after the slot was cleared. */
    public function testSnapshotStatementLossReachesUndoBeforeTheSlotCloses(): void
    {
        $index = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $control = self::openSecondSession();
        $boundary = new ConnectionReadBoundary();
        $sql = 'SELECT ? AS interrupted';
        $undoFailures = [];
        try {
            Database::withSqlReadBoundary($index, $boundary, static function () use ($index, $control, $boundary, $sql, &$undoFailures): void {
                try {
                    Database::readSnapshot(DatabaseNames::PRIMARY, static function () use ($control, $sql, &$undoFailures): void {
                        $connectionId = (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
                        Database::onRollback(static function () use (&$undoFailures): void {
                            try {
                                Database::sql('SELECT 1 AS undo_probe');
                                self::fail('Undo must receive the first loss');
                            } catch (DatabaseRuntimeException $failure) {
                                $undoFailures[] = $failure;
                            }
                        });
                        $control->query('KILL CONNECTION ' . $connectionId);
                        Database::sql($sql, [1]);
                    });
                    self::fail('The snapshot must report the statement failure');
                } catch (DatabaseRuntimeException $failure) {
                    self::assertSame($failure, $boundary->failure());
                    self::assertSame([$failure], $undoFailures);
                }
                self::assertDeliveryRetainsLoss($index, $boundary, $sql);
            });
        } finally {
            $control->close();
        }
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** @return array<string, array{bool}> Ways an open snapshot reaches SQL finalization */
    public static function lostSnapshotExitPaths(): array
    {
        return ['commit' => [false], 'rollback' => [true]];
    }

    /** @param bool $rollback Whether the read exits with its own failure */
    #[DataProvider('lostSnapshotExitPaths')]
    public function testNextSnapshotReopensAfterLosingTheSessionAtFinalization(bool $rollback): void
    {
        $index = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $control = self::openSecondSession();
        $boundary = new ConnectionReadBoundary();
        $connectionId = static fn (): int => (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
        $killed = $connectionId();
        $refusal = $rollback ? new RuntimeException('Read interrupted') : null;
        try {
            Database::withSqlReadBoundary($index, $boundary, static function () use (
                $index, $control, $boundary, $connectionId, $killed, $refusal,
            ): void {
                try {
                    Database::readSnapshot(DatabaseNames::PRIMARY, static function () use ($control, $connectionId, $killed, $refusal): void {
                        self::assertSame($killed, $connectionId());
                        $control->query('KILL CONNECTION ' . $killed);
                        if ($refusal !== null) {
                            throw $refusal;
                        }
                    });
                    self::fail('The snapshot must fail on the lost session');
                } catch (DatabaseRuntimeException $failure) {
                    self::assertNull($refusal);
                    self::assertStringContainsString('Query: ' . DatabaseSql::COMMIT, $failure->getMessage());
                    self::assertSame($failure, $boundary->failure());
                } catch (RuntimeException $failure) {
                    self::assertSame($refusal, $failure);
                }
                self::assertDeliveryRetainsLoss($index, $boundary, $refusal === null ? DatabaseSql::COMMIT : DatabaseSql::ROLLBACK);
            });
        } finally {
            $control->close();
        }

        self::assertFalse(Database::hasOpenTransactions());
        self::assertNotSame($killed, Database::readSnapshot(DatabaseNames::PRIMARY, $connectionId));
    }

    /** @return array<string, array{bool}> Ways to reach the direct rollback */
    public static function directSnapshotRollbackPaths(): array
    {
        return ['direct' => [false], 'finalizer refusal' => [true]];
    }

    /**
     * Undo stays on the snapshot's session even when the server could already accept a new connection.
     *
     * @param bool $finalizerRefuses Whether to reach the direct rollback through the fallback
     */
    #[DataProvider('directSnapshotRollbackPaths')]
    public function testSnapshotUndoDoesNotReconnectAfterSessionLoss(bool $finalizerRefuses): void
    {
        $control = self::openSecondSession();
        $connectionId = static fn (): int => (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
        $killed = $connectionId();
        $refusal = new RuntimeException('Read interrupted');
        $undoConnectionId = null;
        $undoLoss = null;
        $finish = $finalizerRefuses ? static function (Closure $work): never {
            throw new RuntimeException('Finalizer interrupted before rollback');
        } : null;
        try {
            Database::readSnapshot(DatabaseNames::PRIMARY, static function () use (
                $control,
                $connectionId,
                $killed,
                $refusal,
                &$undoConnectionId,
                &$undoLoss,
            ): never {
                self::assertSame($killed, $connectionId());
                Database::onRollback(static function () use ($control, $connectionId, $killed, &$undoConnectionId, &$undoLoss): void {
                    $control->query('KILL CONNECTION ' . $killed);
                    try {
                        $undoConnectionId = $connectionId();
                    } catch (GoneAwayException | LostConnectionException $loss) {
                        $undoLoss = $loss;
                        throw $loss;
                    }
                });
                throw $refusal;
            }, $finish);
            self::fail('The snapshot must propagate the read failure');
        } catch (RuntimeException $failure) {
            self::assertSame($refusal, $failure);
        } finally {
            $control->close();
        }

        self::assertNull($undoConnectionId, 'Undo must never execute the read on a replacement session');
        self::assertNotNull($undoLoss);
        self::assertFalse(Database::isConnected(DatabaseConnectionDefaults::PRIMARY_INDEX));
        self::assertFalse(Database::hasOpenTransactions());
        self::assertNotSame($killed, Database::readSnapshot(DatabaseNames::PRIMARY, $connectionId));
    }

    /** @return iterable<string, array{bool}> Whether SQL first finds the loss before or during undo */
    public static function rollbackScopeLossPaths(): iterable
    {
        yield 'during undo' => [false];
        yield 'before undo' => [true];
    }

    /**
     * Session loss restores both journals and reaches the delivery boundary.
     *
     * @param bool $loseBeforeUndo Whether the snapshot's SQL reaches the lost probe first
     */
    #[DataProvider('rollbackScopeLossPaths')]
    public function testSnapshotUndoLossRestoresTheFailedRollbackScope(bool $loseBeforeUndo): void
    {
        $index = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $control = self::openSecondSession();
        $scope = Database::beginRollbackScopeForTest();
        $boundary = new ConnectionReadBoundary();
        $refusal = new RuntimeException('Read interrupted');
        $undoOrder = [];
        $announced = false;
        try {
            $killed = (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
            foreach (['root oldest', 'root middle', 'root newest'] as $step) {
                Database::onRollback(static function () use ($step, &$undoOrder): void {
                    $undoOrder[] = $step;
                    if ($step !== 'root oldest') {
                        throw new RuntimeException('Cannot restore ' . $step);
                    }
                });
            }
            $announce = static function () use (&$announced): void {
                $announced = true;
            };
            Database::afterCommit($announce);
            $undoLoss = null;
            $read = static function () use ($control, $killed, $refusal, $announce, $loseBeforeUndo, &$undoLoss, &$undoOrder): never {
                self::assertSame($killed, (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id'));
                Database::afterCommit($announce);
                Database::onRollback(static function () use (&$undoOrder): void {
                    $undoOrder[] = 'snapshot oldest';
                });
                Database::onRollback(static function () use ($control, $killed, $loseBeforeUndo, &$undoLoss, &$undoOrder): void {
                    $undoOrder[] = 'snapshot newest';
                    if (!$loseBeforeUndo) {
                        $control->query('KILL CONNECTION ' . $killed);
                    }
                    try {
                        Database::sql('SELECT 1 AS undo_probe');
                    } catch (DatabaseRuntimeException $failure) {
                        $undoLoss = $failure;
                        throw $failure;
                    }
                });
                if ($loseBeforeUndo) {
                    $control->query('KILL CONNECTION ' . $killed);
                    Database::sql('SELECT 1 AS interrupted');
                }
                throw $refusal;
            };
            $failedWrites = SnapshotDiagnosticLog::withUnwritableFile(static function () use (
                $boundary, $index, $read, $refusal, $loseBeforeUndo,
            ): void {
                try {
                    Database::withSqlReadBoundary(
                        $index,
                        $boundary,
                        static fn (): mixed => Database::readSnapshot(DatabaseNames::PRIMARY, $read),
                    );
                    self::fail('The snapshot must propagate the read failure');
                } catch (DatabaseRuntimeException $failure) {
                    self::assertTrue($loseBeforeUndo);
                    self::assertSame($failure, $boundary->failure());
                } catch (RuntimeException $failure) {
                    self::assertFalse($loseBeforeUndo);
                    self::assertSame($refusal, $failure);
                }
            });

            self::assertGreaterThan(0, $failedWrites);
            $loss = $boundary->failure();
            self::assertTrue($loss instanceof GoneAwayException || $loss instanceof LostConnectionException);
            self::assertSame($loss, $undoLoss);
            self::assertSame('SELECT @@SESSION.sql_mode', $loss->getQuery());
            self::assertSame(['snapshot newest', 'snapshot oldest', 'root newest', 'root middle', 'root oldest'], $undoOrder);
            self::assertFalse(Database::isConnected($index));
            try {
                Database::sql('SELECT 1');
                self::fail('The failed rollback scope must refuse SQL');
            } catch (TestRollbackSqlRefusedException $failure) {
                self::assertStringContainsString('failed test rollback scope', $failure->getMessage());
            }
        } finally {
            $control->close();
            try {
                $scope->rollback();
                self::fail('The rollback scope must report its lost root');
            } catch (TestRollbackRefusedException $failure) {
                $rootFailure = $failure->getPrevious();
                self::assertInstanceOf(TestRollbackRefusedException::class, $rootFailure);
                self::assertStringContainsString('Test rollback root failed', $rootFailure->getMessage());
            }
        }
        self::assertFalse(Database::hasOpenTransactions());
        self::assertFalse($announced);
    }

    /** Exercises the retained mysqli handle of an ordinary transaction, including a lazy child level. */
    public function testReceiptReadRefusesAKnownLostApplicationSessionBeforeSql(): void
    {
        $this->createJournalMetadata();
        $createdAt = ChangeLogMonth::fromString(self::MONTH)->startMs();
        $receipt = $this->receipt($createdAt);
        $committedEntry = $this->entry($createdAt, $receipt);
        $index = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $lastSql = new ReflectionProperty(FrameworkDatabase::class, 'lastSql');
        $returns = Database::returnsAfterLoss();
        $control = self::openSecondSession();
        Database::transactionStartNestable();
        try {
            $this->entry($createdAt, $receipt);
            $session = (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
            $control->query('KILL CONNECTION ' . $session);
            $probe = 'SELECT 1';
            try {
                Database::sql($probe);
                self::fail('The ordinary application session must report the loss');
            } catch (GoneAwayException | LostConnectionException $loss) {
                self::assertSame($probe, $loss->getQuery());
                self::assertTrue(Database::isConnected($index), 'The handle of the lost session must still be held');
            }

            $assertReadRefused = static function () use ($receipt, $probe, $index, $lastSql, $returns): void {
                try {
                    Hilos::$db->changeLogEntries->receiptEntries($receipt, null, 10);
                    self::fail('The lost application session must refuse receipt reads');
                } catch (NestedTransactionRefusedException) {
                    self::assertSame($probe, $lastSql->getValue()[$index]);
                    self::assertTrue(Database::isConnected($index));
                    self::assertSame($returns, Database::returnsAfterLoss());
                }
            };
            $assertReadRefused();
            Database::transactionStartNestable();
            try {
                $assertReadRefused();
            } finally {
                Database::transactionRollback();
            }

            try {
                Database::transactionCommit();
                self::fail('The application commit must still report the loss');
            } catch (GoneAwayException | LostConnectionException $loss) {
                self::assertSame(DatabaseSql::COMMIT, $loss->getQuery());
            }
            try {
                Database::transactionCommit();
                self::fail('The failed level must stay on the stack until rollback');
            } catch (TransactionNotOpenException $failure) {
                self::assertStringContainsString('already rolled back', $failure->getMessage());
            }
        } finally {
            try {
                Database::transactionRollbackSilent();
            } finally {
                $control->close();
            }
        }

        self::assertFalse(Database::hasOpenTransactions());
        self::assertNotSame($session, (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id'));
        self::assertSame($returns + 1, Database::returnsAfterLoss());
        $entries = Hilos::$db->changeLogEntries->receiptEntries($receipt, null, 10);
        self::assertSame([$committedEntry], array_column($entries->toArray(), 'id'));
    }

    public function testReceiptReadReusesTheReconnectedApplicationSessionAfterAStatementError(): void
    {
        $this->createJournalMetadata();
        $createdAt = ChangeLogMonth::fromString(self::MONTH)->startMs();
        $receipt = $this->receipt($createdAt);
        $entry = $this->entry($createdAt, $receipt);
        $index = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $oldSession = (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
        $returns = Database::returnsAfterLoss();
        $control = self::openSecondSession();
        try {
            $control->query('KILL CONNECTION ' . $oldSession);
            try {
                Database::sql('SELECT 1', tryReconnect: false);
                self::fail('The previous session must report its loss');
            } catch (GoneAwayException | LostConnectionException) {
                Database::close($index);
                Database::connect($index);
            }
        } finally {
            $control->close();
        }

        // Inspect the handle without sending a successful statement that would count the return.
        $connections = new ReflectionProperty(FrameworkDatabase::class, 'connections');
        $session = $connections->getValue()[$index]->thread_id;
        self::assertNotSame($oldSession, $session);
        Database::transactionStartNestable();
        try {
            try {
                Database::sql('SELECT * FROM missing_receipt_fixture');
                self::fail('The first statement in the new transaction must report the missing table');
            } catch (TableNotFoundException) {
                self::assertSame($returns, Database::returnsAfterLoss());
            }
            $entries = Hilos::$db->changeLogEntries->receiptEntries($receipt, null, 10);
            self::assertSame([$entry], array_column($entries->toArray(), 'id'));
            self::assertSame($returns + 1, Database::returnsAfterLoss());
            self::assertSame($session, (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id'));
        } finally {
            Database::transactionRollback();
        }
    }

    /** Uses project savepoints to exercise a read from undo before MySQL has rolled back the child. */
    public function testReceiptReadRefusesAnUndoOfAnOpenApplicationSavepointBeforeSql(): void
    {
        $this->createJournalMetadata();
        $createdAt = ChangeLogMonth::fromString(self::MONTH)->startMs();
        $receipt = $this->receipt($createdAt);
        $undoRead = null;
        Database::transactionStartNestable();
        try {
            $parentEntry = $this->entry($createdAt, $receipt);
            $session = (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
            Database::transactionStartNestable();
            try {
                $childEntry = $this->entry($createdAt, $receipt);
                $sql = 'SELECT missing_column';
                try {
                    Database::sql($sql);
                    self::fail('The invalid SELECT must fail on the live session');
                } catch (DatabaseRuntimeException $failure) {
                    self::assertSame($sql, $failure->getQuery());
                }
                $entries = Hilos::$db->changeLogEntries->receiptEntries($receipt, null, 10);
                self::assertSame([$parentEntry, $childEntry], array_column($entries->toArray(), 'id'));
                self::assertSame($session, (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id'));
                $result = Database::getCachedResultSet();
                self::assertNotNull($result);

                Database::onRollback(static function () use ($receipt, &$undoRead): void {
                    try {
                        $entries = Hilos::$db->changeLogEntries->receiptEntries($receipt, null, 10);
                        $undoRead = array_column($entries->toArray(), 'id');
                    } catch (NestedTransactionRefusedException $refusal) {
                        $undoRead = $refusal;
                    }
                });
            } finally {
                Database::transactionRollback();
            }

            self::assertInstanceOf(
                NestedTransactionRefusedException::class,
                $undoRead,
                is_array($undoRead) ? 'Undo read returned entries ' . implode(', ', $undoRead) : 'Undo must refuse the receipt read',
            );
            self::assertSame($result, Database::getCachedResultSet(), 'The refused read must leave the last SQL result intact');
            self::assertSame($session, (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id'));
            $entries = Hilos::$db->changeLogEntries->receiptEntries($receipt, null, 10);
            self::assertSame([$parentEntry], array_column($entries->toArray(), 'id'));
        } finally {
            Database::transactionRollback();
        }
    }

    /** Reads the journal from an undo of the application's root transaction, before MySQL has rolled it back. */
    public function testReceiptReadRefusesAnUndoOfAnOpenApplicationRootBeforeSql(): void
    {
        $this->createJournalMetadata();
        $createdAt = ChangeLogMonth::fromString(self::MONTH)->startMs();
        $receipt = $this->receipt($createdAt);
        $undoRead = null;
        $rollbackFailure = null;
        Database::transactionStart();
        try {
            $this->entry($createdAt, $receipt);
            $session = (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
            $result = Database::getCachedResultSet();
            self::assertNotNull($result);

            Database::onRollback(static function () use ($receipt, &$undoRead): void {
                try {
                    $entries = Hilos::$db->changeLogEntries->receiptEntries($receipt, null, 10);
                    $undoRead = array_column($entries->toArray(), 'id');
                } catch (NestedTransactionRefusedException $refusal) {
                    $undoRead = $refusal;
                } catch (HilosException $failure) {
                    $undoRead = $failure;
                }
            });
            try {
                Database::transactionRollback();
            } catch (HilosException $failure) {
                // Read after the undo's own outcome: a read let through from the undo is what can break the rollback
                $rollbackFailure = $failure;
            }

            self::assertInstanceOf(
                NestedTransactionRefusedException::class,
                $undoRead,
                match (true) {
                    is_array($undoRead) => 'Undo read returned entries ' . implode(', ', $undoRead),
                    $undoRead instanceof HilosException => 'Undo read failed with ' . $undoRead::class . ': ' . $undoRead->getMessage(),
                    default => 'Undo must refuse the receipt read',
                },
            );
            self::assertNull($rollbackFailure?->getMessage(), 'The rollback must pass after the refused read');
            self::assertSame($result, Database::getCachedResultSet(), 'The refused read must leave the last SQL result intact');
            self::assertSame($session, (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id'));
            $entries = Hilos::$db->changeLogEntries->receiptEntries($receipt, null, 10);
            self::assertSame([], array_column($entries->toArray(), 'id'), 'The rolled back entry must not stay in the journal');
        } finally {
            Database::transactionRollbackSilent();
        }
    }

    /** @return array<string, array{string}> Journal browser responses that span multiple reads */
    public static function journalReaders(): array
    {
        return ['feed' => ['feed'], 'history' => ['history'], 'receipt detail' => ['receipt']];
    }

    /** @param string $reader Response to hold across the deletion commit */
    #[DataProvider('journalReaders')]
    public function testJournalReadKeepsItsSnapshotThroughReceiptDeletion(string $reader): void
    {
        $this->createJournalMetadata();
        $month = ChangeLogMonth::fromString(self::MONTH);
        $receipt = $this->receipt($month->startMs(), 1);
        $retainedCount = ViewChangeLogEntries::MAX_WINDOW_ROWS + 2;
        for ($i = 0; $i < $retainedCount; $i++) {
            $this->entry($month->startMs(), $receipt);
        }
        $cursor = $this->entries[0];
        $late = $this->entry($month->endMs(), $receipt);
        $bare = $this->entry($month->endMs() + 1, null);
        $this->batchState(self::MONTH, ChangeLogBatchState::Transferring, openReceipts: [$receipt]);
        self::assertSame(self::MONTH, Hilos::$db->changeLogBatches->openReceiptMonths()[$receipt]);
        $live = Hilos::$db->changeLogEntries->sectionEntry($late);
        self::assertSame($receipt, $live->receiptId);
        self::assertNull($live->archivedReceiptMonth);

        $writer = self::openSecondSession();
        $commit = function () use ($writer, $receipt, $late, $retainedCount): void {
            $writer->begin_transaction();
            $writer->execute_query(
                'DELETE FROM ' . $this->table(ChangeLogEntry::_table) . ' WHERE receipt_id = ? AND id <> ?',
                [$receipt, $late],
            );
            self::assertSame($retainedCount, $writer->affected_rows);
            $writer->execute_query('DELETE FROM ' . $this->table(ChangeLogReceipt::_table) . ' WHERE id = ?', [$receipt]);
            self::assertSame(1, $writer->affected_rows);
            $writer->commit();
        };

        try {
            if ($reader === 'receipt') {
                $this->assertReceiptReadSurvivesDeletion($receipt, $cursor, $late, $commit);
            } else {
                $this->assertTableReadSurvivesDeletion($reader, $receipt, $bare, $late, $retainedCount, $commit);
            }
            self::assertFalse($this->exists(ChangeLogReceipt::_table, $receipt));
            self::assertNull(Hilos::$db->changeLogEntries->sectionEntry($cursor));
            self::assertSame(self::MONTH, Hilos::$db->changeLogEntries->sectionEntry($late)->archivedReceiptMonth);
        } finally {
            $writer->close();
        }
    }

    /**
     * @param string $reader Feed or history table under test
     * @param int $receipt Receipt still visible in the first table response
     * @param int $bare Unrelated row before the addressed window
     * @param int $late Entry left in the database on deletion
     * @param int $retainedCount Entries removed with the receipt
     * @param Closure(): void $commit Deletion on the second connection
     */
    private function assertTableReadSurvivesDeletion(
        string $reader, int $receipt, int $bare, int $late, int $retainedCount, Closure $commit,
    ): void {
        $feed = $reader === 'feed';
        $table = $feed ? new HilosChangeLogFeedTable() : new HilosChangeLogHistoryTable();
        $filter = ['table' => self::OWNER];
        $edge = $table->getPage(new TableQueryDTO(filter: $filter, limit: 1));
        self::assertSame($bare, $edge->lastAnchor->values['id']);
        $query = new TableQueryDTO(filter: $filter, limit: 1, anchor: $edge->lastAnchor);
        $before = $table->getPage($query);
        self::assertSame($feed ? 2 : $retainedCount + 2, $before->totalCount);
        self::assertSame(1, $before->rowsBefore);
        self::assertSame($receipt, $before->rows[0]->receiptId);
        self::assertNull($before->rows[0]->archivedReceiptMonth);

        $collection = $feed ? Hilos::$db->changeLogReceipts : Hilos::$db->changeLogEntries;
        $original = $collection->getObjectCollection();
        $blocked = $feed
            ? ArchiveReceiptReadBarrier::initDB(Objects::LAZY_STRATEGY_KEY)
            : ArchiveHistoryReadBarrier::initDB(Objects::LAZY_STRATEGY_KEY);
        $blocked->afterCount = $commit;
        $collection->setObjectCollection($blocked);
        try {
            self::assertSame($before->toArray(), $table->getPage($query)->toArray());
        } finally {
            $collection->setObjectCollection($original);
        }

        $fresh = $table->getPage($query);
        self::assertSame(2, $fresh->totalCount);
        self::assertSame(1, $fresh->rowsBefore);
        self::assertSame($late, $fresh->firstAnchor->values['id']);
        self::assertSame($late, $fresh->lastAnchor->values['id']);
        self::assertNull($fresh->rows[0]->receiptId);
        self::assertSame(self::MONTH, $fresh->rows[0]->archivedReceiptMonth);
    }

    /**
     * @param int $receipt Receipt still visible in the first detail response
     * @param int $cursor Entry anchoring the next receipt portion
     * @param int $late Entry left in the database on deletion
     * @param Closure(): void $commit Deletion on the second connection
     */
    private function assertReceiptReadSurvivesDeletion(int $receipt, int $cursor, int $late, Closure $commit): void
    {
        $page = new ChangeLogFeedPage($this->createStub(PageAgentInterface::class));
        $browser = Hilos::$browser;
        ChatHilos::initBrowser();
        try {
            $read = static fn () => $page->onAction(
                self::OWNER,
                HilosSignalConstants::HILOS_CHANGE_LOG_RECEIPT_READ,
                new HilosChangeLogReceiptReadActionDTO($receipt, $cursor),
            );
            $before = $read();
            self::assertCount(ViewChangeLogEntries::MAX_WINDOW_ROWS, $before->entries);
            self::assertSame($before->entries[array_key_last($before->entries)]['entryId'], $before->nextAfterEntryId);
            self::assertNull($before->entries[0]['archivedReceiptMonth']);

            $collection = Hilos::$db->changeLogReceipts;
            $original = $collection->getObjectCollection();
            $blocked = ArchiveReceiptReadBarrier::initDB(Objects::LAZY_STRATEGY_KEY);
            $blocked->afterHeader = $commit;
            $collection->setObjectCollection($blocked);
            try {
                self::assertSame($before->toArray(), $read()->toArray());
            } finally {
                $collection->setObjectCollection($original);
            }

            $fresh = $page->onAction(
                self::OWNER,
                HilosSignalConstants::HILOS_CHANGE_LOG_ENTRY_READ,
                new HilosChangeLogEntryReadActionDTO($late),
            )->toArray();
            self::assertSame($late, $fresh['entry']['entryId']);
            self::assertNull($fresh['entry']['receiptId']);
            self::assertSame(self::MONTH, $fresh['entry']['archivedReceiptMonth']);
        } finally {
            if ($browser === null) {
                Hilos::resetBrowser();
            } else {
                ChatHilos::initBrowser($browser);
            }
        }
    }

    /**
     * Writes a setting under the ordinary receipt path on a separate primary connection.
     *
     * The receipt collection is the stored-moment one, so the receipt this process closes carries
     * the creation moment the fixture trigger stored, not the one the insert sent.
     */
    public static function runSettingWriter(): void
    {
        Database::initialize(initHilos: true);
        Hilos::$db->getDbItemCollection(HilosDbContext::changeLogReceipts)
            ->setObjectCollection(ArchiveReceiptStoredMoment::initDB(Objects::LAZY_STRATEGY_KEY));
        JournalReceiptScope::run(JournalReceiptData::agent(self::RUN_ACTION, self::OWNER), static function (): void {
            echo JournalReceiptScope::currentId() . PHP_EOL;
            if (fgets(STDIN) !== "write\n") {
                throw new RuntimeException('The archive test did not release its writer');
            }
            self::insertSetting();
        });
        echo 'closed' . PHP_EOL;
    }

    /** @param Closure(): void $work Setting journal fixture */
    private function withSettingJournal(Closure $work): void
    {
        $migration = dirname(__DIR__, 2) . '/backend/Database/Migration';
        Migration::setMigrationListPath($migration);
        Migration::setMigrationName('Schema');
        JournalTriggerFiles::setPath($migration . '/Triggers');
        $original = $this->triggerCatalog();
        $baseline = [];
        foreach ([
            ChangeLogValue::_table, ChangeLogChange::_table, ChangeLogEntry::_table,
            ChangeLogReceipt::_table, ChangeLogField::_table, ChangeLogTable::_table,
        ] as $table) {
            $baseline[$table] = (int)Database::sql('SELECT COALESCE(MAX(id), 0) AS id FROM ' . $this->table($table))->field('id');
        }

        try {
            JournalTriggerInstaller::apply();
            $work();
        } finally {
            Database::setJournalReceiptId(null);
            Database::sql('DELETE FROM `hilos_setting` WHERE `key` = ?', [self::SETTING]);
            foreach ($baseline as $table => $id) {
                Database::sql('DELETE FROM ' . $this->table($table) . ' WHERE id > ?', [$id]);
            }
            $installed = $this->triggerCatalog();
            if ($installed !== $original) {
                foreach ($installed as $row) {
                    Database::sql('DROP TRIGGER ' . ChangeLogDatabase::identifier($row['TRIGGER_NAME']));
                }
                foreach ($original as $row) {
                    Database::sql('CREATE TRIGGER ' . ChangeLogDatabase::identifier($row['TRIGGER_NAME']) . ' ' . $row['ACTION_TIMING']
                        . ' ' . $row['EVENT_MANIPULATION'] . ' ON ' . ChangeLogDatabase::identifier($row['EVENT_OBJECT_TABLE'])
                        . ' FOR EACH ROW ' . $row['ACTION_STATEMENT']);
                }
            }
        }
    }

    /** @return list<array<string, string>> Definitions before or after installing the journal triggers */
    private function triggerCatalog(): array
    {
        return Database::sql(
            'SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_TIMING, ACTION_STATEMENT'
            . ' FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME',
        )->rows();
    }

    /**
     * @param int $receipt Closed receipt to age through the supported test action
     * @param bool $split Place the entries in the following UTC month
     */
    private function ageReceipt(int $receipt, bool $split = false): void
    {
        OwnershipDeclaration::claimDb(JournalReceiptScope::class, self::AGE_OWNER);
        try {
            ExecutionContext::run(new ExecutionFrame(self::AGE_OWNER), static function () use ($receipt, $split): void {
                Hilos::$db->changeLogReceipts->actions->ageForTest(
                    [$receipt],
                    new DateTimeImmutable(self::MONTH . '-01', new DateTimeZone('UTC')),
                    $split,
                );
            });
        } finally {
            TruthSourceRegistry::unregisterAgent(self::AGE_OWNER);
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent(self::AGE_OWNER));
        }
    }

    /**
     * @param bool $afterSnapshot Whether to release the writer only after the snapshot reads
     * @param int $when Past moment the fixture trigger stores and the writer's receipt takes back
     */
    private function archiveWithSettingWriter(bool $afterSnapshot, int $when): void
    {
        $process = proc_open(
            [
                PHP_BINARY, '-r', 'require $argv[1]; ' . self::class . '::runSettingWriter();',
                dirname(__DIR__, 2) . '/backend/Bootstrap/phpunit.php',
            ],
            [['pipe', 'r'], ['pipe', 'w'], STDERR],
            $pipes,
        );
        self::assertIsResource($process);
        try {
            $receipt = (int)$this->readWriter($pipes[1]);
            self::assertGreaterThan(0, $receipt);
            $stored = $this->storedReceipt($receipt);
            self::assertSame($when, (int)$stored['created_at']);
            self::assertSame(1, (int)$stored['open_handovers']);

            $finish = function () use ($pipes, $receipt): int {
                fwrite($pipes[0], "write\n");
                self::assertSame('closed', $this->readWriter($pipes[1]));
                self::assertSame(0, (int)$this->storedReceipt($receipt)['open_handovers']);
                return $this->settingEntry($receipt);
            };
            $entry = $afterSnapshot ? null : $finish();
            $afterFirstRead = static function (string $label, int $seconds, Closure $work) use (&$entry, $finish): mixed {
                $inSnapshot = Database::hasOpenTransactions();
                $result = $work();
                if ($inSnapshot && $entry === null) {
                    // This is the first peek into the row generator, after its consistent SELECTs.
                    self::assertTrue(Database::hasOpenTransactions());
                    self::assertTrue($result);
                    $entry = $finish();
                }
                return $result;
            };

            $batch = $this->transfer(self::MONTH, new ChangeLogBatchTransfer($afterFirstRead));
            self::assertNotNull($entry);
            self::assertSame(ChangeLogBatchState::Archived->value, $batch->state);
            self::assertSame($afterSnapshot ? [$receipt] : [], $batch->openReceipts);
            self::assertSame((int)$afterSnapshot, $this->fileReceiptHandovers($receipt));
            self::assertSame(!$afterSnapshot, in_array($entry, $this->fileEntryIds(), true));
            self::assertSame($afterSnapshot, $this->exists(ChangeLogEntry::_table, $entry));
            self::assertSame($afterSnapshot ? self::MONTH : null, Hilos::$db->changeLogBatches->openReceiptMonths()[$receipt] ?? null);
            self::assertFalse($this->exists(ChangeLogReceipt::_table, $receipt));
            self::assertSettingJournalReads($entry, $afterSnapshot ? self::MONTH : null);
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            $exit = proc_close($process);
        }
        self::assertSame(0, $exit);
    }

    /**
     * @param int $entryId Change written by a real journal trigger
     * @param ?string $archiveMonth Owning archived month, or null when the change left with its receipt
     */
    private static function assertSettingJournalReads(int $entryId, ?string $archiveMonth): void
    {
        $table = 'hilos_setting';
        $since = new DateTimeImmutable(self::NEIGHBOR . '-01T00:00:00Z');
        $filter = new ChangeLogFeedFilter(table: $table, since: $since);
        $feed = Hilos::$db->changeLogReceipts->feedWindow($filter, null, TableAnchorDirection::After, 50);
        $history = Hilos::$db->changeLogEntries->historyWindow(
            $table, new ChangeLogHistoryFilter(since: $since), true, null, TableAnchorDirection::After, 50,
        );
        $feedItems = array_values(array_filter($feed->toArray(), static fn (ChangeLogFeedItem $item): bool => $item->entry?->id === $entryId));
        $historyRows = array_values(array_filter($history->toArray(), static fn (ChangeLogHistoryRow $row): bool => $row->entry->id === $entryId));
        $detail = Hilos::$db->changeLogEntries->sectionEntry($entryId);
        if ($archiveMonth === null) {
            self::assertSame([], $feedItems);
            self::assertSame([], $historyRows);
            self::assertNull($detail);
            return;
        }

        self::assertCount(1, $feedItems);
        self::assertCount(1, $historyRows);
        self::assertSame(ChangeLogFeedItemKind::ENTRY, $feedItems[0]->kind);
        self::assertNull($historyRows[0]->receipt);
        foreach ([$feedItems[0]->entry, $historyRows[0]->entry, $detail] as $entry) {
            self::assertSame($entryId, $entry->id);
            self::assertNull($entry->receiptId);
            self::assertSame($archiveMonth, $entry->archivedReceiptMonth);
        }
        self::assertSame($detail->createdAt, $feedItems[0]->createdAt);
        $anchor = new ChangeLogFeedAnchor($detail->createdAt, ChangeLogFeedItemKind::ENTRY, $entryId);
        self::assertSame(0, Hilos::$db->changeLogReceipts->feedCountBefore($filter, $anchor));
        self::assertSame(1, Hilos::$db->changeLogReceipts->feedCount($filter));
        foreach ([new ChangeLogFeedFilter(table: $table, since: $since, who: 'Ada'),
            new ChangeLogFeedFilter(table: $table, since: $since, channel: 'agent')] as $filtered) {
            self::assertSame(0, Hilos::$db->changeLogReceipts->feedCount($filtered));
            self::assertTrue(Hilos::$db->changeLogReceipts->feedWindow($filtered, null, TableAnchorDirection::After, 50)->isEmpty());
        }
    }

    /**
     * @param resource $pipe Child stdout
     * @return string The next barrier message
     */
    private function readWriter($pipe): string
    {
        $read = [$pipe];
        $write = $except = null;
        self::assertSame(1, stream_select($read, $write, $except, self::BARRIER_TIMEOUT_SECONDS), 'Timed out waiting for the setting writer');
        $line = fgets($pipe);
        self::assertIsString($line, 'The setting writer exited before reaching its barrier');
        return trim($line);
    }

    /** @param int $receipt Receipt from the independent writer */
    private function storedReceipt(int $receipt): array
    {
        $row = Database::sql(
            'SELECT created_at, open_handovers FROM ' . $this->table(ChangeLogReceipt::_table) . ' WHERE id = ?',
            [$receipt],
            index: ChangeLogDatabase::CONNECTION_INDEX,
        )->row();
        self::assertNotNull($row);
        return $row;
    }

    /** @return int The setting entry's live key, observed independently of the snapshot */
    private function settingEntry(int $receipt): int
    {
        $rows = Database::sql(
            'SELECT id FROM ' . $this->table(ChangeLogEntry::_table) . ' WHERE receipt_id = ?',
            [$receipt],
            index: ChangeLogDatabase::CONNECTION_INDEX,
        )->rows();
        self::assertCount(1, $rows);
        return (int)$rows[0]['id'];
    }

    /** @return list<int> Entry keys in the published file */
    private function fileEntryIds(): array
    {
        $ids = [];
        foreach (ChangeLogBatchFile::read($this->path(self::MONTH)) as $row) {
            if ($row[ChangeLogBatchFile::TABLE_KEY] === ChangeLogEntry::_table) {
                $ids[] = (int)$row[ChangeLogBatchFile::ROW_KEY][ChangeLogEntry::id];
            }
        }
        return $ids;
    }

    /**
     * @param int $receipt Archived receipt
     * @return int Counter from the receipt row in the published file
     */
    private function fileReceiptHandovers(int $receipt): int
    {
        foreach (ChangeLogBatchFile::read($this->path(self::MONTH)) as $row) {
            if ($row[ChangeLogBatchFile::TABLE_KEY] === ChangeLogReceipt::_table && (int)$row[ChangeLogBatchFile::ROW_KEY]['id'] === $receipt) {
                return (int)$row[ChangeLogBatchFile::ROW_KEY][ChangeLogReceipt::open_handovers];
            }
        }
        self::fail("Receipt {$receipt} is absent from the archive");
    }

    /** @return list<array<string, string>> Journal partition names and boundaries in order */
    private function partitions(): array
    {
        return Database::sql(
            'SELECT TABLE_NAME, PARTITION_NAME, PARTITION_DESCRIPTION FROM INFORMATION_SCHEMA.PARTITIONS'
            . ' WHERE TABLE_SCHEMA = ? AND PARTITION_NAME IS NOT NULL ORDER BY TABLE_NAME, PARTITION_ORDINAL_POSITION',
            [ChangeLogDatabase::configuredName()],
        )->rows();
    }

    private static function insertSetting(): void
    {
        Database::sql('INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES (?, ?, ?)', [self::SETTING, 'string', 'before']);
    }

    private static function updateSetting(): void
    {
        Database::sql('UPDATE `hilos_setting` SET `value` = ? WHERE `key` = ?', ['after', self::SETTING]);
    }

    private function underOwner(Closure $work): mixed
    {
        return ExecutionContext::run(new ExecutionFrame(self::OWNER), $work);
    }

    /** @return list<string> Past UTC months in the archive owner's command reply */
    private function reportLiveMonths(): array
    {
        $previousRouter = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
        try {
            $agent = new DemoHilosChangeLogArchiverAgent();
            $request = new CommandRequestDTO('live-months', CliCommands::CHANGE_LOG_TEST_BATCHES);
            $this->underOwner(static fn () => $agent->onSignalCommand($request, 'command', $request->command));

            $reply = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($reply);
            self::assertSame(SignalTypeConstants::COMMAND_REPLY, $reply->signalType->getType());
            self::assertInstanceOf(CommandReplyDTO::class, $reply->data);
            self::assertSame($request->correlationId, $reply->data->correlationId);
            self::assertTrue($reply->data->isOk());
            self::assertNull(Hilos::$sr->getNextQueuedSignal());

            return $reply->data->payload[ChangeLogBatchReport::liveMonths];
        } finally {
            Hilos::$sr = $previousRouter;
        }
    }

    /** @param Closure(): void $work Case run with a disposable journal and archive */
    private function withIsolatedArchive(Closure $work): void
    {
        $journalRows = [$this->tableId, $this->fieldId, $this->entries, $this->receipts];
        $previousFs = Hilos::$fs;
        $previousRouter = Hilos::$sr;
        $pair = new ChatDatabasePair();
        $fixtureState = new TriggerFixtureState();
        $path = sys_get_temp_dir() . '/hilos-nightly-archive-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($path, 0700));
        FixtureCleanup::run(
            function () use ($pair, $path, $work): void {
                // There is no DB sync consumer for the disposable schemas.
                Hilos::$sr = null;
                Hilos::$fs = new NightlyArchiveFsContext($path);
                Hilos::$fs->configure();
                $pair->open();
                $pair->migrateProject();
                JournalTriggerInstaller::apply();
                $this->entries = $this->receipts = [];
                $this->createJournalMetadata();
                $work();
            },
            function () use ($previousFs, $journalRows): void {
                Hilos::$fs = $previousFs;
                [$this->tableId, $this->fieldId, $this->entries, $this->receipts] = $journalRows;
            },
            static fn () => FixtureCleanup::removeTree($path),
            $pair->close(...),
            $pair->close(...),
            $fixtureState->restore(...),
            static fn () => Hilos::$sr = $previousRouter,
        );
    }

    /** @return int SELECTs on the connection used for batch facts and journal seeks */
    private static function primarySelectCount(): int
    {
        return (int)Database::sql(
            "SHOW SESSION STATUS LIKE 'Com_select'",
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->field('Value');
    }

    /**
     * @param int $months Persisted retention for the case
     * @param Closure(): void $work Case run with the retention override in place
     */
    private function withRetention(int $months, Closure $work): void
    {
        OwnershipDeclaration::claimDb(SettingsLibraryAgent::class, self::RETENTION_OWNER);
        $writer = new ExecutionFrame(self::RETENTION_OWNER);
        try {
            $setting = ExecutionContext::run($writer, static fn () => Hilos::$db->settings->actions->add(
                ChangeLogRetention::SETTING_KEY,
                $months,
                Hilos::$setting->catalog(),
            ));
            try {
                $work();
            } finally {
                ExecutionContext::run($writer, $setting->actions->delete(...));
            }
        } finally {
            TruthSourceRegistry::unregisterAgent(self::RETENTION_OWNER);
        }
    }

    /**
     * @param ?Closure(string, float): void $declare Observer for watchdog declarations
     * @return DemoHilosChangeLogArchiverAgent Archive owner after the forced cron tick
     */
    private function fireNightlyTransfer(?Closure $declare = null): DemoHilosChangeLogArchiverAgent
    {
        $agent = new DemoHilosChangeLogArchiverAgent();
        $agent->bindLongOperation($declare ?? static function (): void {
        });
        $this->underOwner($agent->onStart(...));
        $rule = $agent->armCronRuleForTest(ChangeLogNightlyTransfer::RULE_NAME);
        self::assertNotNull($rule);
        $this->underOwner($agent->onTick(...));
        self::assertNotNull($rule->lastFiredAt);

        return $agent;
    }

    private function transfer(string $month, ChangeLogBatchTransfer $transfer): ?BatchView
    {
        return $this->underOwner(static fn (): ?BatchView => $transfer->transfer(ChangeLogMonth::fromString($month)));
    }

    /** @return mysqli Independent session on the primary server */
    private static function openSecondSession(): mysqli
    {
        $primary = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);

        return new mysqli($primary->host, $primary->user, $primary->password, $primary->database, $primary->port, $primary->socket);
    }

    /** Leaves the next result waiting on a lock owned by the independent session. */
    private static function startPendingRead(mysqli $control): ResultSetCollection
    {
        $lock = 'archive-transfer-pending-read';
        self::assertSame(1, (int) $control->execute_query('SELECT GET_LOCK(?, ?)', [$lock, 0])->fetch_row()[0]);

        return Database::sql(self::PENDING_READ, [$lock, self::BARRIER_TIMEOUT_SECONDS]);
    }

    /** Checks both entrances after a driver failure seals the delivery. */
    private static function assertDeliveryRetainsLoss(int $index, ConnectionReadBoundary $boundary, string $sql): void
    {
        $loss = $boundary->failure();
        self::assertTrue($loss instanceof GoneAwayException || $loss instanceof LostConnectionException);
        self::assertSame($loss::MYSQL_ERROR_CODE, $loss->getCode());
        self::assertSame($loss->getCode(), $loss->getMysqlErrorCode());
        self::assertSame($sql, $loss->getQuery());
        self::assertFalse(Database::isConnected($index));
        foreach ([
            static fn (): bool => Database::nextResult($index),
            static fn (): ResultSetCollection => Database::sql('SELECT 3', index: $index),
        ] as $read) {
            try {
                $read();
                self::fail('A new read must receive the retained loss');
            } catch (DatabaseRuntimeException $failure) {
                self::assertSame($loss, $failure);
            }
        }
        self::assertFalse(Database::isConnected($index));
    }

    private function table(string $name): string
    {
        return ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName()) . '.' . ChangeLogDatabase::identifier($name);
    }

    private function path(string $month, int $version = 1): string
    {
        $name = ChangeLogBatchFile::fileName(ChangeLogMonth::fromString($month), $version);
        return Hilos::$fs->getDirectory(FsContext::CHANGE_LOG_ARCHIVE)[$name]->getPath();
    }

    private function exists(string $table, int $id): bool
    {
        return Database::sql(
            'SELECT id FROM ' . $this->table($table) . ' WHERE id = ?',
            [$id],
            index: ChangeLogDatabase::CONNECTION_INDEX,
        )->row() !== null;
    }

    private function storedBatchState(string $month): string
    {
        return Database::sql(
            'SELECT state FROM ' . $this->table(ChangeLogBatch::_table) . ' WHERE month = ?',
            [$month],
            index: ChangeLogDatabase::CONNECTION_INDEX,
        )->field('state');
    }

    private function receipt(int $createdAt, int $openHandovers = 0): int
    {
        Database::sql(
            'INSERT INTO ' . $this->table(ChangeLogReceipt::_table) . ' (created_at, channel, action, open_handovers) VALUES (?, ?, ?, ?)',
            [$createdAt, 'agent', self::OWNER, $openHandovers],
        );
        $id = Database::lastInsertId();
        $this->receipts[] = $id;
        return $id;
    }

    private function entry(int $createdAt, ?int $receipt, bool $withValue = false): int
    {
        Database::sql(
            'INSERT INTO ' . $this->table(ChangeLogEntry::_table)
            . ' (created_at, receipt_id, table_id, record_key, record_key_hash, mutation_type) VALUES (?, ?, ?, ?, UNHEX(?), ?)',
            [$createdAt, $receipt, $this->tableId, 'archive fixture', hash('sha256', 'archive fixture'), 'update'],
        );
        $id = Database::lastInsertId();
        $this->entries[] = $id;
        if ($withValue) {
            Database::sql(
                'INSERT INTO ' . $this->table(ChangeLogChange::_table)
                . ' (created_at, log_id, field_id, kind, old_present, new_present) VALUES (?, ?, ?, ?, 1, 1)',
                [$createdAt, $id, $this->fieldId, 'long'],
            );
            Database::sql(
                'INSERT INTO ' . $this->table(ChangeLogValue::_table) . ' (created_at, change_id, old_value, new_value) VALUES (?, ?, ?, ?)',
                [$createdAt, Database::lastInsertId(), '9007199254740993', 'after'],
            );
        }
        return $id;
    }

    /** @param list<int> $openReceipts */
    private function batchState(string $month, ChangeLogBatchState $state, bool $protected = false, array $openReceipts = []): void
    {
        Database::sql(
            'INSERT INTO ' . $this->table(ChangeLogBatch::_table)
            . ' (month, state, protected_from_night, file_version, file_sha256, open_receipts) VALUES (?, ?, ?, 1, ?, ?)',
            [$month, $state->value, (int)$protected, str_repeat('0', 64), json_encode($openReceipts)],
        );
    }
}

/** Gives the real archiver an empty cluster directory owned by the case. */
final class NightlyArchiveFsContext extends FsContext
{
    public function __construct(private readonly string $path)
    {
    }

    public function configure(): void
    {
        $this->registerDirectory(self::CHANGE_LOG_ARCHIVE, $this->path, DirectoryScope::CLUSTER);
    }
}

/**
 * Takes the creation moment a fixture trigger stored back into the receipt it just opened.
 *
 * The insert builds its receipt from the moment it sent; a trigger that moves the row into the
 * archived month would leave that receipt keyed to a row that no longer exists.
 */
final class ArchiveReceiptStoredMoment extends ObjectChangeLogReceipts
{
    public function insertReceipt(JournalReceiptData $data, bool $retainLocal): ObjectChangeLogReceipt
    {
        $receipt = parent::insertReceipt($data, $retainLocal);
        $binding = $this->getDatabase() ?? throw new RuntimeException('The receipt collection lost its database binding');
        $entityClass = static::entityClass();
        $receipt->created_at = (int)Database::sql(
            'SELECT `' . $entityClass::created_at . '` FROM ' . $binding->getSqlTableName($entityClass::_table)
            . ' WHERE `' . $entityClass::id . '` = ?',
            [$receipt->id],
            index: $binding->connectionIndex,
        )->field($entityClass::created_at);
        return $receipt;
    }
}

/** Owes the test a barrier after the live count or header, while keeping the real SQL. */
final class ArchiveReceiptReadBarrier extends ObjectChangeLogReceipts
{
    /** @var ?Closure(): void */
    public ?Closure $afterCount = null;

    /** @var ?Closure(): void */
    public ?Closure $afterHeader = null;

    /** @param ?array<int, string> $openReceiptMonths Archive facts from the enclosing snapshot */
    public function feedCount(
        ChangeLogFeedFilter $filter,
        int $ceiling = TableConstants::COUNT_CEILING,
        ?array $openReceiptMonths = null,
    ): int {
        $count = parent::feedCount($filter, $ceiling, $openReceiptMonths);
        $this->afterCount?->__invoke();
        return $count;
    }

    public function sectionReceipt(int $id): ?SectionReceipt
    {
        $receipt = parent::sectionReceipt($id);
        $this->afterHeader?->__invoke();
        return $receipt;
    }
}

/** Owes the test a barrier after the live count, while keeping the real SQL. */
final class ArchiveHistoryReadBarrier extends ObjectChangeLogEntries
{
    /** @var Closure(): void */
    public Closure $afterCount;

    public function historyCount(string $table, ChangeLogHistoryFilter $filter, int $ceiling = TableConstants::COUNT_CEILING): int
    {
        $count = parent::historyCount($table, $filter, $ceiling);
        ($this->afterCount)();
        return $count;
    }
}
