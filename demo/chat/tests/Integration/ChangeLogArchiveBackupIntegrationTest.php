<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Closure;
use Demo\Chat\Agents\Hilos\DemoHilosChangeLogArchiverAgent;
use Demo\Chat\Database\Database;
use Demo\Chat\Tests\Fixtures\ChatDatabasePair;
use Demo\Chat\Tests\Fixtures\TriggerFixtureState;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Agent\BackupJournalSnapshotOutcome;
use Hilos\Backup\Agent\DTO\BackupJournalSnapshotPreparedSignalData;
use Hilos\Backup\Agent\DTO\ChangeLogArchiverPrepareBackupSignalData;
use Hilos\Backup\BackupCreator;
use Hilos\Backup\BackupRestorer;
use Hilos\Backup\BackupScope;
use Hilos\Backup\Exception\BackupException;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\Hilos\AbstractHilosChangeLogArchiverAgent;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchFile;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturn;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchTransfer;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Entity\Item\ChangeLogBatch;
use Hilos\Database\Entity\Item\ChangeLogEntry;
use Hilos\Database\Entity\Item\ChangeLogReceipt;
use Hilos\Database\Entity\Item\ChangeLogTable;
use Hilos\Database\ResultSet\ResultSetCollection;
use Hilos\Database\View\Item\ChangeLogBatch as BatchView;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\Tests\Fixtures\FixtureCleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * A cold full copy of the journal beside its archive, on a disposable pair and archive directory (HIL-2393).
 *
 * Each case stops a month's move at a real portion boundary, lets the archive owner's own prepare
 * handler answer on the real database, and reads what the published copy carries: the journal's SQL,
 * the batch list in both metadata copies, and the archive's members.
 */
final class ChangeLogArchiveBackupIntegrationTest extends IntegrationTestCase
{
    private const string OWNER = 'archive-backup-test';
    private const string MONTH = '2005-03';
    private const string BACKUP_ID = '2026-10-12_00-00-00';
    private const string REQUEST = 'archive-backup-request';
    private const string RECORD = 'archive backup record';
    private const string TRANSFER_DELETE = 'archive change log ' . self::MONTH . ': delete';
    private const string RETURN_INSERT = 'return change log ' . self::MONTH . ': insert';
    private const int PORTION_ROWS = 2;

    private string $root = '';
    private string|false $previousBackupDir = false;
    private ?int $tableId = null;

    protected function setUp(): void
    {
        parent::setUp();
        OwnershipDeclaration::claimDb(DemoHilosChangeLogArchiverAgent::class, self::OWNER);
        $this->previousBackupDir = getenv(EnvConstants::BACKUP_DIR->name);
        $this->root = sys_get_temp_dir() . '/hilos-chat-archive-backup-' . bin2hex(random_bytes(6));
        FsPath::ensureDirectory($this->archive(), 0700);
        FsPath::ensureDirectory($this->store(), 0700);
        putenv(EnvConstants::BACKUP_DIR->name . '=' . $this->store());
    }

    protected function tearDown(): void
    {
        FixtureCleanup::run(
            function (): void {
                $name = EnvConstants::BACKUP_DIR->name;
                $this->previousBackupDir === false ? putenv($name) : putenv($name . '=' . $this->previousBackupDir);
            },
            fn () => FixtureCleanup::removeTree($this->root),
            static fn () => TruthSourceRegistry::unregisterAgent(self::OWNER),
            fn () => parent::tearDown(),
        );
    }

    /** A copy asked for while a month moves to the archive waits for the whole month and carries its exact file alone. */
    public function testCopyDuringTransferCarriesTheExactFileOfTheMonth(): void
    {
        $this->isolated(function (): void {
            $month = ChangeLogMonth::fromString(self::MONTH);
            $first = $this->operation($month->startMs());
            $second = $this->operation($month->startMs() + 1);
            self::transfer($month);
            self::underOwner(static fn () => (new ChangeLogBatchReturn(portionRows: self::PORTION_ROWS))->returnMonth($month));
            self::underOwner(static fn () => (new ChangeLogBatchReturn())->sendBack($month));
            self::interruptTransfer($month, $second);
            self::assertSame(ChangeLogBatchState::Transferring->value, self::storedBatch()[ChangeLogBatch::state]);
            self::assertSame(2, (int)self::storedBatch()[ChangeLogBatch::file_version]);
            FsPath::write($this->archivePath(2) . '.part', 'an interrupted write of the same version');

            self::assertSame([], self::prepareBackup(BackupJournalSnapshotOutcome::Ready, null));
            $stored = self::storedBatch();
            self::assertSame(ChangeLogBatchState::Archived->value, $stored[ChangeLogBatch::state]);
            self::assertSame([], self::entryIds());
            self::assertFileExists($this->archivePath(1));
            self::assertFileExists($this->archivePath(2) . '.part');

            self::assertSame(['db-0.sql', 'db-1.sql', 'journal-archive/2005-03.v2.jsonl.gz', 'metadata.json'], $this->takeCopy());
            self::assertSame(0, substr_count($this->journalSql(), self::RECORD));
            $placed = $this->unpacked('journal-archive/2005-03.v2.jsonl.gz');
            self::assertSame($stored[ChangeLogBatch::file_sha256], FsPath::hash('sha256', $placed));
            self::assertSame([$first, $second], self::fileEntryIds($placed));
            $this->assertCopyCarries([
                'month' => self::MONTH,
                'state' => 'archived',
                'fileVersion' => 2,
                'sha256' => $stored[ChangeLogBatch::file_sha256],
                'fileStatus' => 'included',
                'omissionReason' => null,
            ], []);
        });
    }

    /** A copy asked for while a month comes back from the archive waits for the whole month and keeps it in the SQL only. */
    public function testCopyDuringReturnKeepsTheMonthInTheSql(): void
    {
        $this->isolated(function (): void {
            $month = ChangeLogMonth::fromString(self::MONTH);
            $first = $this->operation($month->startMs());
            $second = $this->operation($month->startMs() + 1);
            self::transfer($month);
            self::interruptReturn($month);
            self::assertSame(ChangeLogBatchState::Returning->value, self::storedBatch()[ChangeLogBatch::state]);
            self::assertCount(1, self::entryIds());

            self::assertSame([], self::prepareBackup(BackupJournalSnapshotOutcome::Ready, null));
            $stored = self::storedBatch();
            self::assertSame(ChangeLogBatchState::Returned->value, $stored[ChangeLogBatch::state]);
            self::assertSame([$first, $second], self::entryIds());
            self::assertFileExists($this->archivePath(1));

            self::assertSame(['db-0.sql', 'db-1.sql', 'metadata.json'], $this->takeCopy());
            self::assertSame(2, substr_count($this->journalSql(), self::RECORD));
            $this->assertCopyCarries([
                'month' => self::MONTH,
                'state' => 'returned',
                'fileVersion' => 1,
                'sha256' => $stored[ChangeLogBatch::file_sha256],
                'fileStatus' => 'in_sql',
                'omissionReason' => null,
            ], []);
        });
    }

    /** @return array<string, array{bool, string, string}> A file that is gone and one whose bytes no longer match the SQL */
    public static function unavailableArchivedFiles(): array
    {
        return [
            'missing' => [
                true,
                'missing',
                'journal archive month 2005-03 not taken into the copy: its archive file is missing',
            ],
            'damaged' => [
                false,
                'damaged',
                'journal archive month 2005-03 not taken into the copy: its archive file does not match the digest the journal names for it',
            ],
        ];
    }

    /**
     * An archived month whose file the copy cannot vouch for is published without it, with a warning that names it.
     *
     * @param bool $missing Whether the file is deleted rather than cut short by its last byte
     * @param string $reason Omission reason the batch list must give
     * @param string $warning Warning both metadata copies must carry
     */
    #[DataProvider('unavailableArchivedFiles')]
    public function testCopyPublishesWithoutAnArchivedFileItCannotVouchFor(bool $missing, string $reason, string $warning): void
    {
        $this->isolated(function () use ($missing, $reason, $warning): void {
            $month = ChangeLogMonth::fromString(self::MONTH);
            $this->operation($month->startMs());
            self::transfer($month);
            $stored = self::storedBatch();
            $path = $this->archivePath(1);
            if ($missing) {
                FsPath::delete($path);
            } else {
                FsPath::write($path, substr(FsPath::read($path), 0, -1));
            }

            self::assertSame(['db-0.sql', 'db-1.sql', 'metadata.json'], $this->takeCopy());
            self::assertSame(0, substr_count($this->journalSql(), self::RECORD));
            $this->assertCopyCarries([
                'month' => self::MONTH,
                'state' => 'archived',
                'fileVersion' => 1,
                'sha256' => $stored[ChangeLogBatch::file_sha256],
                'fileStatus' => 'not_taken',
                'omissionReason' => $reason,
            ], [$warning]);
        });
    }

    /** A move the owner cannot finish is answered stuck, and the copy fails with its month and publishes nothing. */
    public function testCopyFailsWithTheMonthOfATransferNobodyCanFinish(): void
    {
        $this->isolated(function (): void {
            $month = ChangeLogMonth::fromString(self::MONTH);
            $this->operation($month->startMs());
            $second = $this->operation($month->startMs() + 1);
            self::interruptTransfer($month, $second);
            FsPath::delete($this->archivePath(1));

            $errors = self::prepareBackup(BackupJournalSnapshotOutcome::Stuck, self::MONTH);
            self::assertCount(1, $errors);
            self::assertStringContainsString(self::MONTH, $errors[0]);
            self::assertSame(ChangeLogBatchState::Transferring->value, self::storedBatch()[ChangeLogBatch::state]);
            self::assertSame([$second], self::entryIds());

            try {
                new BackupCreator()->create(self::BACKUP_ID, BackupScope::FULL);
                self::fail('A copy must not be published over a month that is stuck moving');
            } catch (BackupException $failure) {
                self::assertSame('change log month 2005-03 is stuck moving to or from the archive', $failure->getMessage());
            }
            self::assertSame([], FsPath::entries($this->store() . '/' . BackupScope::FULL->value));
            self::assertSame([$second], self::entryIds());
        });
    }

    /** Runs a case on a disposable primary and journal pair, with the journal's archive in this case's own directory. */
    private function isolated(Closure $work): void
    {
        $previousFs = Hilos::$fs;
        $pair = new ChatDatabasePair();
        $sources = new TriggerFixtureState();
        FixtureCleanup::run(
            function () use ($pair, $work): void {
                Hilos::$fs = new ChangeLogBackupArchiveFsContext($this->archive());
                Hilos::$fs->configure();
                $pair->open();
                $pair->migrateProject();
                $this->tableId = self::insert(ChangeLogTable::_table, [ChangeLogTable::name => self::OWNER]);
                $work();
            },
            static function () use ($previousFs): void {
                Hilos::$fs = $previousFs;
            },
            $pair->close(...),
            $pair->close(...),
            $sources->restore(...),
        );
    }

    /**
     * Writes one operation of the month: a receipt and the one entry it carries.
     *
     * @param int $when Moment of both rows, epoch milliseconds
     * @return int Id of the entry
     */
    private function operation(int $when): int
    {
        $receipt = self::insert(ChangeLogReceipt::_table, [
            ChangeLogReceipt::created_at => $when,
            ChangeLogReceipt::channel => 'agent',
            ChangeLogReceipt::action => self::OWNER,
        ]);

        return self::insert(ChangeLogEntry::_table, [
            ChangeLogEntry::created_at => $when,
            ChangeLogEntry::receipt_id => $receipt,
            ChangeLogEntry::table_id => $this->tableId,
            ChangeLogEntry::record_key => self::RECORD,
            ChangeLogEntry::mutation_type => 'update',
        ]);
    }

    /**
     * @param string $table Journal table
     * @param array<string, mixed> $row Values by column
     * @return int Id of the new row
     */
    private static function insert(string $table, array $row): int
    {
        self::sql(
            'INSERT INTO ' . self::table($table) . ' (' . implode(', ', array_keys($row)) . ')'
            . ' VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')',
            array_values($row),
        );

        return Database::lastInsertId(ChangeLogDatabase::CONNECTION_INDEX);
    }

    private static function transfer(ChangeLogMonth $month): void
    {
        $batch = self::underOwner(static fn () => (new ChangeLogBatchTransfer(portionRows: self::PORTION_ROWS))->transfer($month));
        self::assertInstanceOf(BatchView::class, $batch);
        self::assertSame(ChangeLogBatchState::Archived->value, $batch->state);
    }

    /**
     * Moves the month to the archive and stops at the boundary after which only the later operation is left in the database.
     *
     * @param ChangeLogMonth $month Month to move
     * @param int $remaining Entry of the operation the stop leaves behind
     */
    private static function interruptTransfer(ChangeLogMonth $month, int $remaining): void
    {
        $stop = new RuntimeException('Stopped after the first deleted operation');
        $interrupt = static function (string $label, int $seconds, Closure $work) use ($remaining, $stop): mixed {
            $result = $work();
            if ($label === self::TRANSFER_DELETE && self::entryIds() === [$remaining]) {
                self::assertSame(ChangeLogBatchTransfer::PORTION_SECONDS, $seconds);
                self::assertFalse(Database::hasOpenTransactions());
                throw $stop;
            }

            return $result;
        };
        try {
            self::underOwner(static fn () => (new ChangeLogBatchTransfer($interrupt, self::PORTION_ROWS))->transfer($month));
            self::fail('The transfer should stop after its first deleted operation');
        } catch (RuntimeException $failure) {
            self::assertSame($stop, $failure);
        }
    }

    /** Returns the month from the archive and stops at the boundary after its first inserted portion. */
    private static function interruptReturn(ChangeLogMonth $month): void
    {
        $stop = new RuntimeException('Stopped after the first inserted portion');
        $interrupt = static function (string $label, int $seconds, Closure $work) use ($stop): mixed {
            $result = $work();
            if ($label === self::RETURN_INSERT) {
                self::assertSame(ChangeLogBatchTransfer::PORTION_SECONDS, $seconds);
                self::assertFalse(Database::hasOpenTransactions());
                throw $stop;
            }

            return $result;
        };
        try {
            self::underOwner(static fn () => (new ChangeLogBatchReturn($interrupt, self::PORTION_ROWS))->returnMonth($month));
            self::fail('The return should stop after its first inserted portion');
        } catch (RuntimeException $failure) {
            self::assertSame($stop, $failure);
        }
    }

    /**
     * Asks the archive owner to bring the archive to a whole state, through its own handler, and checks its answer.
     *
     * @param BackupJournalSnapshotOutcome $outcome Answer the owner must give
     * @param ?string $month Month the answer must name
     * @return list<string> Diagnostics the owner logged on the way
     */
    private static function prepareBackup(BackupJournalSnapshotOutcome $outcome, ?string $month): array
    {
        $owner = new ChangeLogBackupTestOwner();
        $owner->bindLongOperation(static function (string $label, float $seconds): void {
            self::assertSame((float)ChangeLogBatchTransfer::PORTION_SECONDS, $seconds);
        });
        $previousRouter = Hilos::$sr;
        $router = new SignalRouter();
        Hilos::$sr = $router;
        try {
            self::underOwner(static fn () => $owner->onSignalAgent(
                new AgentSignalData(new ChangeLogArchiverPrepareBackupSignalData(self::REQUEST, self::BACKUP_ID)),
                BackupAgent::AGENT_TYPE,
                HilosSignalConstants::CHANGE_LOG_ARCHIVER_PREPARE_BACKUP,
            ));
        } finally {
            Hilos::$sr = $previousRouter;
        }

        $answers = [];
        while (($signal = $router->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() === HilosSignalConstants::BACKUP_AGENT_JOURNAL_SNAPSHOT_PREPARED) {
                self::assertInstanceOf(AgentSignalData::class, $signal->data);
                $answers[] = $signal->data->data;
            }
        }
        self::assertEquals(
            [new BackupJournalSnapshotPreparedSignalData(self::REQUEST, self::BACKUP_ID, $outcome, $month)],
            $answers,
        );

        return $owner->errors;
    }

    /**
     * Takes a cold full copy and unpacks it.
     *
     * @return list<string> Files the published archive carries, relative to its root, in name order
     */
    private function takeCopy(): array
    {
        new BackupCreator()->create(self::BACKUP_ID, BackupScope::FULL);
        $archive = BackupRestorer::locateArchive($this->store(), self::BACKUP_ID, BackupScope::FULL);
        FsPath::ensureDirectory($this->unpacked(''), 0700);
        exec('tar -xzf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($this->unpacked('')), $output, $exitCode);
        self::assertSame(0, $exitCode, 'The published copy must unpack');
        exec('tar -tzf ' . escapeshellarg($archive), $members, $exitCode);
        self::assertSame(0, $exitCode, 'The published copy must list its members');
        $files = array_values(array_filter(
            array_map(static fn (string $member): string => preg_replace('#^\./#', '', $member), $members),
            static fn (string $member): bool => $member !== '' && !str_ends_with($member, '/'),
        ));
        sort($files);

        return $files;
    }

    /**
     * Checks that both metadata copies carry the one batch the journal has, and the same warnings.
     *
     * @param array<string, mixed> $batch The month's entry of the batch list
     * @param list<string> $warnings Warnings both copies must carry
     */
    private function assertCopyCarries(array $batch, array $warnings): void
    {
        $base = BackupCreator::archiveBaseName(self::BACKUP_ID, Hilos::$env[EnvConstants::APP_ENV]->string(), BackupScope::FULL);
        $inArchive = self::json($this->unpacked('metadata.json'));
        $sidecar = self::json($this->store() . '/' . BackupScope::FULL->value . '/' . $base . BackupCreator::SIDECAR_EXTENSION);
        $list = ['version' => 1, 'batches' => [$batch]];
        self::assertSame($list, $inArchive['journalArchive']);
        self::assertSame($list, $sidecar['journalArchive']);
        self::assertSame($warnings, $inArchive['warnings']);
        self::assertSame($warnings, $sidecar['warnings']);
    }

    /** @return string The journal's SQL as the unpacked copy carries it */
    private function journalSql(): string
    {
        return FsPath::read($this->unpacked(BackupCreator::SQL_FILE_PREFIX . ChangeLogDatabase::CONNECTION_INDEX . BackupCreator::SQL_FILE_SUFFIX));
    }

    /** @return array<string, mixed> Decoded JSON object of a metadata file */
    private static function json(string $path): array
    {
        return json_decode(FsPath::read($path), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<int> Entries an archive file carries, in id order */
    private static function fileEntryIds(string $path): array
    {
        $ids = [];
        foreach (ChangeLogBatchFile::read($path) as $row) {
            if ($row[ChangeLogBatchFile::TABLE_KEY] === ChangeLogEntry::_table) {
                $ids[] = (int)$row[ChangeLogBatchFile::ROW_KEY][ChangeLogEntry::id];
            }
        }
        sort($ids);

        return $ids;
    }

    /** @return list<int> Entries the journal holds, in id order */
    private static function entryIds(): array
    {
        $rows = self::sql('SELECT id FROM ' . self::table(ChangeLogEntry::_table) . ' ORDER BY id')->rows();

        return array_map(intval(...), array_column($rows, ChangeLogEntry::id));
    }

    /** @return array<string, mixed> The month's batch as the journal stores it */
    private static function storedBatch(): array
    {
        return self::sql('SELECT * FROM ' . self::table(ChangeLogBatch::_table) . ' WHERE month = ?', [self::MONTH])->row();
    }

    private function archivePath(int $version): string
    {
        return $this->archive() . '/' . ChangeLogBatchFile::fileName(ChangeLogMonth::fromString(self::MONTH), $version);
    }

    private function archive(): string
    {
        return $this->root . '/archive';
    }

    private function store(): string
    {
        return $this->root . '/store';
    }

    private function unpacked(string $name): string
    {
        return $this->root . '/unpacked/' . $name;
    }

    private static function table(string $name): string
    {
        return ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName()) . '.' . ChangeLogDatabase::identifier($name);
    }

    private static function sql(string $sql, array $params = []): ResultSetCollection
    {
        return Database::sql($sql, $params, index: ChangeLogDatabase::CONNECTION_INDEX);
    }

    private static function underOwner(Closure $work): mixed
    {
        return ExecutionContext::run(new ExecutionFrame(self::OWNER), $work);
    }
}

/** The archive owner with its own handlers, keeping its diagnostics for the case. */
final class ChangeLogBackupTestOwner extends AbstractHilosChangeLogArchiverAgent
{
    /** @var list<string> */
    public array $errors = [];

    /** @param string $message Diagnostic emitted by the archive owner */
    protected function logAgentError(string $message): void
    {
        $this->errors[] = $message;
    }
}

/** File-system context registering only the journal's archive directory, in a directory of the case's own. */
final class ChangeLogBackupArchiveFsContext extends FsContext
{
    /** @param string $path Temporary archive directory */
    public function __construct(private readonly string $path)
    {
    }

    /** Registers the archive directory with its production cluster scope. */
    public function configure(): void
    {
        $this->registerDirectory(self::CHANGE_LOG_ARCHIVE, $this->path, DirectoryScope::CLUSTER);
    }
}
