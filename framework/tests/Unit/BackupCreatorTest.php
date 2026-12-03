<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use DateTimeImmutable;
use Hilos\Backup\BackupConnectionMeta;
use Hilos\Backup\BackupCreator;
use Hilos\Backup\BackupDump;
use Hilos\Backup\BackupJournalArchive;
use Hilos\Backup\BackupJournalArchiveBatch;
use Hilos\Backup\BackupJournalArchiveFileStatus;
use Hilos\Backup\BackupJournalArchiveMeta;
use Hilos\Backup\BackupJournalArchiveMetaBatch;
use Hilos\Backup\BackupJournalArchiveOmission;
use Hilos\Backup\BackupJournalArchivePlacer;
use Hilos\Backup\BackupMetadata;
use Hilos\Backup\BackupScope;
use Hilos\Backup\BackupShipOutcome;
use Hilos\Backup\BackupStatus;
use Hilos\Backup\BackupVerifyOutcome;
use Hilos\Backup\Exception\BackupDumpFailedException;
use Hilos\Backup\Exception\BackupException;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchFile;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\DatabaseConnectionConfig;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Hilos;
use Hilos\Runtime\State\Item\BackupHistory as StateBackupHistory;
use Hilos\Runtime\View\Item\BackupHistory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the pure, DB-free logic of the backup create engine.
 *
 * The mysqldump/archive path needs a live database and is exercised at e2e; here we
 * pin the scope-to-passes mapping, the archive naming, the defaults-file rendering,
 * and the up-front id validation.
 */
final class BackupCreatorTest extends TestCase
{
    /** Id the journal cases stage their copy under. */
    private const string JOURNAL_ID = '2026-07-19_10-30-00';

    /** What the journal cases put in the work directory in place of a dump. */
    private const string DUMP_SQL = "CREATE TABLE `migration` (`index` int NOT NULL);\n";

    private ?EnvAccessor $previousEnv = null;

    /** Archive directory a journal case mounted, or null when the case mounted none. */
    private ?string $archive = null;

    /** File-system context a journal case replaced; only read when {@see self::$archive} is set. */
    private ?FsContext $previousFs = null;

    /** @var string|false APP_ENV the suite runs under, put back so this file does not decide what the next one reads */
    private string|false $previousAppEnv = false;

    protected function setUp(): void
    {
        $this->previousAppEnv = getenv('APP_ENV');
        parent::setUp();
        // recordFailure reads BACKUP_DIR (storage root) and APP_ENV (sidecar base name) off the
        // env facade; a stub-backed accessor lets the failure-record tests run without a live env.
        $this->previousEnv = Hilos::$env;
        Hilos::$env = new EnvAccessor(EnvCatalogStub::class);
        putenv('APP_ENV=test');
    }

    protected function tearDown(): void
    {
        if ($this->archive !== null) {
            Hilos::$fs = $this->previousFs;
        }
        Hilos::$env = $this->previousEnv;
        $this->previousAppEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $this->previousAppEnv);
        putenv('BACKUP_DIR');
        parent::tearDown();
    }

    public function testABackupIsDatedByItsStartNotItsFinish(): void
    {
        // The id is minted when the run starts, so the record must read the same instant back:
        // dating by "now" would put a long dump's finish time on a row whose id says otherwise.
        $previousZone = date_default_timezone_get();
        try {
            date_default_timezone_set('Pacific/Honolulu');
            $this->assertSame('2026-07-19T10:30:00.000000Z', BackupCreator::startedAtFromId('2026-07-19_10-30-00'));
        } finally {
            date_default_timezone_set($previousZone);
        }
    }

    public function testAMalformedIdStillYieldsADate(): void
    {
        $previousZone = date_default_timezone_get();
        try {
            date_default_timezone_set('Pacific/Honolulu');
            $before = time();
            foreach (['not-a-timestamp', '2026-02-30_10-30-00'] as $id) {
                $stamp = BackupCreator::startedAtFromId($id);
                $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/', $stamp);
                $this->assertGreaterThanOrEqual($before, new DateTimeImmutable($stamp)->getTimestamp());
                $this->assertLessThanOrEqual(time(), new DateTimeImmutable($stamp)->getTimestamp());
            }
        } finally {
            date_default_timezone_set($previousZone);
        }
    }

    public function testFullScopeIsOneUnrestrictedPass(): void
    {
        $passes = BackupCreator::scopeDumpPasses(BackupScope::FULL, []);

        $this->assertCount(1, $passes);
        $this->assertSame([], $passes[0]['flags']);
        $this->assertSame([], $passes[0]['tables']);
        $this->assertFalse($passes[0]['append']);
    }

    public function testSchemaOnlyScopeIsOneNoDataPass(): void
    {
        $passes = BackupCreator::scopeDumpPasses(BackupScope::SCHEMA_ONLY, ['users']);

        $this->assertCount(1, $passes);
        $this->assertSame(['--no-data'], $passes[0]['flags']);
        $this->assertSame([], $passes[0]['tables']);
    }

    public function testSchemaSeedWithoutReferenceTablesCollapsesToSchemaOnly(): void
    {
        $passes = BackupCreator::scopeDumpPasses(BackupScope::SCHEMA_SEED, []);

        $this->assertCount(1, $passes);
        $this->assertSame(['--no-data'], $passes[0]['flags']);
        $this->assertFalse($passes[0]['append']);
    }

    public function testSchemaSeedWithReferenceTablesAppendsDataPass(): void
    {
        $passes = BackupCreator::scopeDumpPasses(BackupScope::SCHEMA_SEED, ['roles', 'settings']);

        $this->assertCount(2, $passes);
        $this->assertSame(['--no-data'], $passes[0]['flags']);
        $this->assertFalse($passes[0]['append']);
        $this->assertSame(['--no-create-info'], $passes[1]['flags']);
        $this->assertSame(['roles', 'settings'], $passes[1]['tables']);
        $this->assertTrue($passes[1]['append']);
    }

    public function testBothSchemaScopesStampTheMigrationLevelIntoTheDump(): void
    {
        // Both are broken the same way - the `migration` table is dumped without its rows - so
        // both need the level to travel in the text instead.
        $this->assertSame(7, BackupCreator::scopeMarkerIndex(BackupScope::SCHEMA_ONLY, 7));
        $this->assertSame(7, BackupCreator::scopeMarkerIndex(BackupScope::SCHEMA_SEED, 7));
    }

    public function testAFullScopeDumpIsNotStamped(): void
    {
        // FULL dumps the rows of `migration` itself; a stamp there would be a second copy of the
        // same number in the same file, free to disagree with the rows next to it.
        $this->assertNull(BackupCreator::scopeMarkerIndex(BackupScope::FULL, 7));
    }

    public function testALevelZeroSchemaDumpIsStillStamped(): void
    {
        // "Never migrated" is a level, and the restore refusal stands on telling it from
        // "this archive says nothing".
        $this->assertSame(0, BackupCreator::scopeMarkerIndex(BackupScope::SCHEMA_ONLY, 0));
    }

    public function testOnlyAFullCopyOfAnInstallationWithTheJournalTakesItInsideTheArchiveWindow(): void
    {
        $installation = BackupJournalInstallation::mount();
        try {
            // A schema copy carries no row of the journal, so there is nothing for the archive to
            // disagree with, and it keeps the path it had.
            $this->assertTrue(BackupCreator::takesJournalWindow(BackupScope::FULL));
            $this->assertFalse(BackupCreator::takesJournalWindow(BackupScope::SCHEMA_ONLY));
            $this->assertFalse(BackupCreator::takesJournalWindow(BackupScope::SCHEMA_SEED));
        } finally {
            $installation->unmount();
        }
    }

    public function testAFullCopyWithoutTheJournalsConnectionKeepsItsPath(): void
    {
        $installation = BackupJournalInstallation::mount(journalConnection: false);
        try {
            $this->assertFalse(BackupCreator::takesJournalWindow(BackupScope::FULL));
        } finally {
            $installation->unmount();
        }
    }

    public function testMeasureWorkDirSumsTheDumpAndArchiveFilesAndIgnoresOtherSubdirectories(): void
    {
        // A successful run records a non-zero dumpBytes: the sum of the dump files in the work dir
        // (db-*.sql, the journal archive files a full copy placed, and the in-archive metadata copy),
        // the uncompressed peak the space guard sizes runs from. The full create path needs a live
        // database and is exercised at e2e; here the measurement itself is pinned over a hand-built
        // work dir.
        $workDir = sys_get_temp_dir() . '/hilos-measure-' . uniqid('', true);
        $archiveDir = $workDir . '/' . BackupJournalArchivePlacer::DIRECTORY;
        mkdir($workDir . '/nested', 0700, true);
        mkdir($archiveDir, 0700, true);
        file_put_contents($workDir . '/db-0.sql', str_repeat('a', 1000));
        file_put_contents($workDir . '/metadata.json', str_repeat('b', 24));
        file_put_contents($workDir . '/nested/ignored.sql', str_repeat('c', 5000));
        file_put_contents($archiveDir . '/2026-01.v1.jsonl.gz', str_repeat('d', 300));

        try {
            // 1000 + 24 + 300; any other subdirectory and its contents are not counted.
            $this->assertSame(1324, BackupCreator::measureWorkDir($workDir));
            $this->assertSame(0, BackupCreator::measureWorkDir($workDir . '/does-not-exist'));
        } finally {
            @unlink($workDir . '/db-0.sql');
            @unlink($workDir . '/metadata.json');
            @unlink($workDir . '/nested/ignored.sql');
            @unlink($archiveDir . '/2026-01.v1.jsonl.gz');
            @rmdir($workDir . '/nested');
            @rmdir($archiveDir);
            @rmdir($workDir);
        }
    }

    public function testAFullCopyCarriesTheExactFilesItTookAndListsEveryBatchTheSameInTheArchiveAndTheSidecar(): void
    {
        $root = $this->journalRoot();
        $taken = $this->archiveFile('2026-01', 2, 'january, as the journal sealed it');
        $this->writeArchiveFile('2026-01', 1, 'january, an older version');
        file_put_contents($this->archive . '/2026-01.v3.jsonl.gz.part', 'january, half a new version');
        $missing = $this->archivedBatch('2026-02', 1, 'february, never written');
        $damaged = $this->archivedBatch('2026-03', 1, 'march, as the journal sealed it');
        $this->writeArchiveFile('2026-03', 1, 'march, changed since');
        $returned = new BackupJournalArchiveBatch('2026-04', ChangeLogBatchState::Returned, 1, hash('sha256', 'april'), 5);
        $this->writeArchiveFile('2026-04', 1, 'april');
        $creator = new BackupCreator();
        $window = new BackupJournalArchive([$taken, $missing, $damaged, $returned]);
        $this->stageDump($root, $creator, $window);

        $this->placeAll($creator, $window);
        $metadata = $creator->packStage(self::JOURNAL_ID, BackupScope::FULL);

        $archivePath = $root . '/full/' . BackupCreator::archiveBaseName(self::JOURNAL_ID, 'test', BackupScope::FULL) . '.tar.gz';
        $this->assertSame(
            ['./' . BackupJournalArchivePlacer::DIRECTORY . '/2026-01.v2.jsonl.gz'],
            $this->tarEntriesUnder($archivePath, './' . BackupJournalArchivePlacer::DIRECTORY),
        );
        $this->assertSame(
            [
                ['2026-01', BackupJournalArchiveFileStatus::Included, null, $taken->fileSha256],
                ['2026-02', BackupJournalArchiveFileStatus::NotTaken, BackupJournalArchiveOmission::Missing, $missing->fileSha256],
                ['2026-03', BackupJournalArchiveFileStatus::NotTaken, BackupJournalArchiveOmission::Damaged, $damaged->fileSha256],
                ['2026-04', BackupJournalArchiveFileStatus::InSql, null, $returned->fileSha256],
            ],
            array_map(
                static fn(BackupJournalArchiveMetaBatch $batch): array => [
                    $batch->month,
                    $batch->fileStatus,
                    $batch->omissionReason,
                    $batch->sha256,
                ],
                $metadata->journalArchive?->batches ?? [],
            ),
        );
        $this->assertCount(2, $metadata->warnings);
        $this->assertStringContainsString('2026-02', $metadata->warnings[0]);
        $this->assertStringContainsString('missing', $metadata->warnings[0]);
        $this->assertStringContainsString('2026-03', $metadata->warnings[1]);
        $this->assertStringContainsString('does not match', $metadata->warnings[1]);

        $inArchive = BackupMetadata::fromArray(json_decode($this->tarFile($archivePath, './metadata.json'), true));
        $sidecar = $this->readSidecar($root, $metadata);
        $this->assertSame($metadata->journalArchive?->toArray(), $inArchive->journalArchive?->toArray());
        $this->assertSame($metadata->journalArchive?->toArray(), $sidecar->journalArchive?->toArray());
        $this->assertSame($metadata->warnings, $inArchive->warnings);
        $this->assertSame($metadata->warnings, $sidecar->warnings);
        $this->assertSame('january, as the journal sealed it', $this->tarFile($archivePath, './journal-archive/2026-01.v2.jsonl.gz'));
        $this->assertGreaterThanOrEqual(strlen(self::DUMP_SQL) + (int)$taken->fileBytes, $sidecar->dumpBytes);
        $this->assertSame([], glob($root . '/full/' . BackupCreator::TEMP_PREFIX . '*') ?: []);
    }

    /**
     * @return iterable<string, array{Closure(string, string): void}> Destinations that fail the bytes of a whole source
     */
    public static function failingDestinations(): iterable
    {
        yield 'the write is refused' => [static function (string $source, string $target): void {
            throw new FileWriteException("Cannot copy {$source} to {$target}");
        }];
        yield 'the written bytes differ' => [static function (string $source, string $target): void {
            file_put_contents($target, 'lost on the way');
        }];
    }

    /**
     * @param Closure(string, string): void $copy Destination that fails the bytes of a whole source
     */
    #[DataProvider('failingDestinations')]
    public function testAWholeSourceTheCopyCouldNotWriteFailsTheCopyRatherThanCountingAsDamaged(Closure $copy): void
    {
        $root = $this->journalRoot();
        $batch = $this->archiveFile('2026-01', 1, 'january, as the journal sealed it');
        $creator = new BackupCreator($copy);
        $window = new BackupJournalArchive([$batch]);
        $workDir = $this->stageDump($root, $creator, $window);
        $placer = $creator->journalArchivePlacer(self::JOURNAL_ID, BackupScope::FULL, $window);

        $failure = null;
        try {
            $placer->placeNext();
        } catch (BackupDumpFailedException $failure) {
        }

        $this->assertNotNull($failure, 'A copy that could not write a whole source counted it as a broken batch');
        $this->assertStringContainsString('2026-01', $failure->getMessage());

        $this->assertFileDoesNotExist($workDir . '/' . BackupJournalArchivePlacer::DIRECTORY . '/2026-01.v1.jsonl.gz');
        // The agent records the failed attempt: the attempt is swept and only the error record is published.
        $creator->recordFailure(self::JOURNAL_ID, BackupScope::FULL, 1, $failure->getMessage());
        $this->assertSame([], glob($root . '/full/' . BackupCreator::TEMP_PREFIX . '*') ?: []);
        $this->assertSame([], glob($root . '/full/*' . BackupCreator::ARCHIVE_EXTENSION) ?: []);
        $this->assertSame(BackupStatus::ERROR, $this->readErrorSidecar($root, self::JOURNAL_ID, BackupScope::FULL)->status);
    }

    public function testASourceOfAnotherSizeThanTheSqlNamesIsDamagedAndNeverCopied(): void
    {
        $root = $this->journalRoot();
        $grown = $this->archivedBatch('2026-01', 1, 'january, as the journal sealed it');
        $this->writeArchiveFile('2026-01', 1, 'january, as the journal sealed it, and much more written after');
        $unsized = new BackupJournalArchiveBatch('2026-02', ChangeLogBatchState::Archived, 1, hash('sha256', 'february'), null);
        $this->writeArchiveFile('2026-02', 1, 'february');
        $copied = [];
        $creator = new BackupCreator(static function (string $source) use (&$copied): void {
            $copied[] = $source;
        });
        $window = new BackupJournalArchive([$grown, $unsized]);
        $this->stageDump($root, $creator, $window);

        $this->placeAll($creator, $window);
        $metadata = $creator->packStage(self::JOURNAL_ID, BackupScope::FULL);

        $this->assertSame([], $copied, 'A source of another size than the SQL names was copied');
        $this->assertSame(
            [BackupJournalArchiveOmission::Damaged, BackupJournalArchiveOmission::Damaged],
            array_map(
                static fn(BackupJournalArchiveMetaBatch $batch): ?BackupJournalArchiveOmission => $batch->omissionReason,
                $metadata->journalArchive?->batches ?? [],
            ),
        );
        $archivePath = $root . '/full/' . BackupCreator::archiveBaseName(self::JOURNAL_ID, 'test', BackupScope::FULL) . '.tar.gz';
        $this->assertSame([], $this->tarEntriesUnder($archivePath, './' . BackupJournalArchivePlacer::DIRECTORY));
    }

    public function testAFullCopyOfAnEmptyArchiveCarriesAnEmptyListInTheArchiveAndTheSidecar(): void
    {
        $root = $this->journalRoot();
        $creator = new BackupCreator();
        $window = new BackupJournalArchive([]);
        $this->stageDump($root, $creator, $window);

        $this->placeAll($creator, $window);
        $metadata = $creator->packStage(self::JOURNAL_ID, BackupScope::FULL);

        $archivePath = $root . '/full/' . BackupCreator::archiveBaseName(self::JOURNAL_ID, 'test', BackupScope::FULL) . '.tar.gz';
        $empty = [BackupJournalArchiveMeta::version => 1, BackupJournalArchiveMeta::batches => []];
        $inArchive = json_decode($this->tarFile($archivePath, './metadata.json'), true);
        $this->assertSame($empty, $inArchive[BackupMetadata::journalArchive]);
        $this->assertSame($empty, $this->readSidecar($root, $metadata)->journalArchive?->toArray());
        $this->assertSame([], $metadata->warnings);
    }

    public function testACopyWithoutTheArchiveWindowCarriesNoJournalArchiveKey(): void
    {
        $root = $this->journalRoot();
        $creator = new BackupCreator();
        $this->stageDump($root, $creator, null);

        $metadata = $creator->packStage(self::JOURNAL_ID, BackupScope::FULL);

        $archivePath = $root . '/full/' . BackupCreator::archiveBaseName(self::JOURNAL_ID, 'test', BackupScope::FULL) . '.tar.gz';
        $inArchive = json_decode($this->tarFile($archivePath, './metadata.json'), true);
        $sidecarPath = $root . '/full/' . BackupCreator::archiveBaseName(self::JOURNAL_ID, 'test', BackupScope::FULL) . '.json';
        $this->assertArrayNotHasKey(BackupMetadata::journalArchive, $inArchive);
        $this->assertArrayNotHasKey(BackupMetadata::journalArchive, json_decode((string)file_get_contents($sidecarPath), true));
        $this->assertNull($metadata->journalArchive);
        $this->assertSame([], $this->tarEntriesUnder($archivePath, './' . BackupJournalArchivePlacer::DIRECTORY));
    }

    public function testAPackOfAWindowWhoseFilesWereNeverPlacedPublishesNothing(): void
    {
        $root = $this->journalRoot();
        $creator = new BackupCreator();
        $this->stageDump($root, $creator, new BackupJournalArchive([$this->archiveFile('2026-01', 1, 'january')]));

        try {
            $creator->packStage(self::JOURNAL_ID, BackupScope::FULL);
            $this->fail('A copy whose archive files were never placed was packed');
        } catch (BackupDumpFailedException $failure) {
            $this->assertStringContainsString('not placed', $failure->getMessage());
        }

        $this->assertSame([], glob($root . '/full/*') ?: []);
        $this->assertSame([], glob($root . '/full/' . BackupCreator::TEMP_PREFIX . '*') ?: []);
    }

    public function testArchiveBaseNameJoinsIdEnvScope(): void
    {
        $this->assertSame(
            '2026-07-19_10-30-00-prod-full',
            BackupCreator::archiveBaseName('2026-07-19_10-30-00', 'prod', BackupScope::FULL),
        );
    }

    public function testDefaultsIniCarriesCredentialsAndOmitsAbsentSocket(): void
    {
        $ini = BackupCreator::renderDefaultsIni($this->config(socket: null));

        $this->assertStringContainsString('[mysqldump]', $ini);
        $this->assertStringContainsString('host = "db-host"', $ini);
        $this->assertStringContainsString('port = 3307', $ini);
        $this->assertStringContainsString('user = "dumper"', $ini);
        $this->assertStringContainsString('password = "secret"', $ini);
        $this->assertStringNotContainsString('socket', $ini);
    }

    public function testDefaultsIniIncludesSocketWhenSet(): void
    {
        $ini = BackupCreator::renderDefaultsIni($this->config(socket: '/tmp/mysql.sock'));

        $this->assertStringContainsString('socket = "/tmp/mysql.sock"', $ini);
    }

    public function testDefaultsIniEscapesQuotesAndBackslashes(): void
    {
        $ini = BackupCreator::renderDefaultsIni($this->config(password: 'a"b\\c'));

        $this->assertStringContainsString('password = "a\\"b\\\\c"', $ini);
    }

    public function testCreateRejectsAnIdWithPathSeparators(): void
    {
        $this->expectException(BackupException::class);

        new BackupCreator()->create('../escape', BackupScope::FULL);
    }

    public function testRecordFailurePublishesAnErrorSidecarCarryingTheReason(): void
    {
        $root = $this->makeRoot();
        putenv('BACKUP_DIR=' . $root);

        new BackupCreator()->recordFailure(
            '2026-07-19_10-30-00',
            BackupScope::FULL,
            5,
            'child exited with code 2: mysqldump: connection refused',
        );

        $sidecar = $this->readErrorSidecar($root, '2026-07-19_10-30-00', BackupScope::FULL);
        $this->assertSame(BackupStatus::ERROR, $sidecar->status);
        $this->assertSame(5, $sidecar->durationSeconds);
        $this->assertSame(
            'child exited with code 2: mysqldump: connection refused',
            $sidecar->failureReason,
        );
    }

    public function testRecordFailureCapsALongReasonToTheLimitWithAnEllipsis(): void
    {
        $root = $this->makeRoot();
        putenv('BACKUP_DIR=' . $root);

        // A killed dump's stderr can be a wall of text; the tail is cut past the 2000-char cap.
        new BackupCreator()->recordFailure('2026-07-19_10-30-01', BackupScope::FULL, 1, str_repeat('x', 2500));

        $reason = $this->readErrorSidecar($root, '2026-07-19_10-30-01', BackupScope::FULL)->failureReason;
        $this->assertNotNull($reason);
        $this->assertSame(2000, mb_strlen($reason));
        $this->assertStringEndsWith('…', $reason);
    }

    public function testRecordFailureStoresNullWhenThereIsNoReason(): void
    {
        $root = $this->makeRoot();
        putenv('BACKUP_DIR=' . $root);

        new BackupCreator()->recordFailure('2026-07-19_10-30-02', BackupScope::FULL, 0, null);
        new BackupCreator()->recordFailure('2026-07-19_10-30-03', BackupScope::SCHEMA_ONLY, 0, '   ');

        // A blank reason is null, not an empty string, so a reader tells "no detail" apart.
        $this->assertNull($this->readErrorSidecar($root, '2026-07-19_10-30-02', BackupScope::FULL)->failureReason);
        $this->assertNull(
            $this->readErrorSidecar($root, '2026-07-19_10-30-03', BackupScope::SCHEMA_ONLY)->failureReason,
        );
    }

    public function testSetStoredKeepPinsTheSidecarAndPreservesEveryOtherField(): void
    {
        $root = $this->makeRoot();
        $original = new BackupMetadata(
            id: 'bk1',
            createdAt: '2026-07-20T03:00:00.000000Z',
            env: 'prod',
            scope: BackupScope::FULL,
            connections: [],
            sizeBytes: 4096,
            durationSeconds: 12,
            keep: false,
            status: BackupStatus::SUCCESS,
            warnings: ['note'],
        );
        $this->writeSidecar($root, $original);

        new BackupCreator()->setStoredKeep($this->rowFor($original), $root, true);

        $reloaded = $this->readSidecar($root, $original);
        $this->assertTrue($reloaded->keep);
        $this->assertSame($original->id, $reloaded->id);
        $this->assertSame($original->createdAt, $reloaded->createdAt);
        $this->assertSame($original->sizeBytes, $reloaded->sizeBytes);
        $this->assertSame($original->durationSeconds, $reloaded->durationSeconds);
        $this->assertSame(BackupStatus::SUCCESS, $reloaded->status);
        $this->assertSame(['note'], $reloaded->warnings);
    }

    public function testSetStoredKeepClearsThePin(): void
    {
        $root = $this->makeRoot();
        $original = $this->metadata(keep: true);
        $this->writeSidecar($root, $original);

        new BackupCreator()->setStoredKeep($this->rowFor($original), $root, false);

        $this->assertFalse($this->readSidecar($root, $original)->keep);
    }

    public function testSetStoredKeepIsANoOpWhenAlreadyAtTarget(): void
    {
        $root = $this->makeRoot();
        $original = $this->metadata(keep: true);
        $path = $this->writeSidecar($root, $original);
        $mtimeBefore = filemtime($path);

        // A no-change target must not rewrite the sidecar at all.
        clearstatcache();
        new BackupCreator()->setStoredKeep($this->rowFor($original), $root, true);

        clearstatcache();
        $this->assertSame($mtimeBefore, filemtime($path));
        $this->assertTrue($this->readSidecar($root, $original)->keep);
    }

    public function testSetStoredKeepThrowsWhenTheSidecarIsMissing(): void
    {
        $this->expectException(BackupException::class);

        new BackupCreator()->setStoredKeep($this->rowFor($this->metadata()), $this->makeRoot(), true);
    }

    public function testRecordVerificationStampsTheSidecarAndKeepsTheDigest(): void
    {
        $root = $this->makeRoot();
        $original = new BackupMetadata(
            id: 'bk1',
            createdAt: '2026-08-02T03:00:00.000000Z',
            env: 'prod',
            scope: BackupScope::FULL,
            connections: [],
            sizeBytes: 4096,
            durationSeconds: 12,
            keep: true,
            status: BackupStatus::SUCCESS,
            sha256: str_repeat('ab', 32),
        );
        $this->writeSidecar($root, $original);

        new BackupCreator()->recordVerification(
            $original,
            $root,
            BackupVerifyOutcome::MISMATCH,
            '2026-08-02T06:00:00.000000Z',
        );

        $reloaded = $this->readSidecar($root, $original);
        $this->assertSame('2026-08-02T06:00:00.000000Z', $reloaded->verifiedAt);
        $this->assertSame(BackupVerifyOutcome::MISMATCH, $reloaded->verifyOutcome);
        // The verification stamp is the only change: the digest it judged and the keep pin stay put.
        $this->assertSame($original->sha256, $reloaded->sha256);
        $this->assertTrue($reloaded->keep);
        $this->assertSame(4096, $reloaded->sizeBytes);
    }

    public function testRecordVerificationThrowsWhenTheSidecarIsMissing(): void
    {
        $this->expectException(BackupException::class);

        new BackupCreator()->recordVerification(
            $this->metadata(),
            $this->makeRoot(),
            BackupVerifyOutcome::OK,
            '2026-08-02T06:00:00.000000Z',
        );
    }

    public function testRecordShippingStampsTheSidecarAndLeavesEverythingElseAlone(): void
    {
        $root = $this->makeRoot();
        $original = new BackupMetadata(
            id: 'bk-ship',
            createdAt: '2026-08-16T03:00:00.000000Z',
            env: 'prod',
            scope: BackupScope::FULL,
            connections: [],
            sizeBytes: 4096,
            durationSeconds: 12,
            keep: true,
            status: BackupStatus::SUCCESS,
            sha256: str_repeat('ab', 32),
        );
        $this->writeSidecar($root, $original);

        $stored = new BackupCreator()->recordShipping(
            $this->rowFor($original),
            $root,
            '2026-08-16T06:00:00.000000Z',
            BackupShipOutcome::OK,
            null,
            'f0e1d2c3b4a5',
        );

        $this->assertNull($stored);
        $reloaded = $this->readSidecar($root, $original);
        $this->assertSame('2026-08-16T06:00:00.000000Z', $reloaded->shippedAt);
        $this->assertSame(BackupShipOutcome::OK, $reloaded->shipOutcome);
        $this->assertNull($reloaded->shipError);
        // The shape the copy left in is stamped beside the outcome: it is what tells a later pass
        // that the recipients have not changed since.
        $this->assertSame('f0e1d2c3b4a5', $reloaded->shipEncryption);
        // The shipping stamp is the only change: the digest, the pin, and the size stay put.
        $this->assertSame($original->sha256, $reloaded->sha256);
        $this->assertTrue($reloaded->keep);
        $this->assertSame(4096, $reloaded->sizeBytes);
    }

    public function testEverySidecarRewriteCarriesTheJournalArchiveList(): void
    {
        $root = $this->makeRoot();
        $original = new BackupMetadata(
            id: 'bk-journal',
            createdAt: '2026-08-16T03:00:00.000000Z',
            env: 'prod',
            scope: BackupScope::FULL,
            connections: [],
            sizeBytes: 4096,
            durationSeconds: 12,
            keep: false,
            status: BackupStatus::SUCCESS,
            sha256: str_repeat('ab', 32),
            journalArchive: new BackupJournalArchiveMeta([
                new BackupJournalArchiveMetaBatch(
                    '2026-05',
                    ChangeLogBatchState::Archived,
                    2,
                    null,
                    BackupJournalArchiveFileStatus::NotTaken,
                    BackupJournalArchiveOmission::Damaged,
                ),
                new BackupJournalArchiveMetaBatch(
                    '2026-06',
                    ChangeLogBatchState::Returned,
                    1,
                    str_repeat('cd', 32),
                    BackupJournalArchiveFileStatus::InSql,
                    null,
                ),
            ]),
        );
        $this->writeSidecar($root, $original);
        $creator = new BackupCreator();
        $expected = $original->toArray()[BackupMetadata::journalArchive];

        $creator->setStoredKeep($this->rowFor($original), $root, true);
        $this->assertSame($expected, $this->readSidecar($root, $original)->toArray()[BackupMetadata::journalArchive]);

        $creator->recordVerification($original, $root, BackupVerifyOutcome::OK, '2026-08-16T04:00:00.000000Z');
        $this->assertSame($expected, $this->readSidecar($root, $original)->toArray()[BackupMetadata::journalArchive]);

        $creator->recordShipping($this->rowFor($original), $root, '2026-08-16T05:00:00.000000Z', BackupShipOutcome::OK, null, null);
        $this->assertSame($expected, $this->readSidecar($root, $original)->toArray()[BackupMetadata::journalArchive]);

        $creator->recordRestore($original->id, $original->env, $original->scope->value, $root, '2026-08-16T06:00:00.000000Z', 30);
        $reloaded = $this->readSidecar($root, $original);
        $this->assertSame($expected, $reloaded->toArray()[BackupMetadata::journalArchive]);
        // Each rewrite stacked on the one before it, so the list is not merely the original's.
        $this->assertTrue($reloaded->keep);
        $this->assertSame('2026-08-16T06:00:00.000000Z', $reloaded->restoredAt);
    }

    public function testASidecarRewriteOfAnOlderCopyAddsNoJournalArchiveKey(): void
    {
        $root = $this->makeRoot();
        $original = $this->metadata();
        $path = $this->writeSidecar($root, $original);

        new BackupCreator()->setStoredKeep($this->rowFor($original), $root, true);

        $stored = json_decode((string)file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey(BackupMetadata::journalArchive, $stored);
    }

    public function testRecordShippingCapsTheErrorAndHandsBackWhatItStored(): void
    {
        // The error carries a killed transfer's stderr, which can be a wall of text. The caller
        // records the returned value on the index row, so both halves say the same thing.
        $root = $this->makeRoot();
        $original = $this->metadata();
        $this->writeSidecar($root, $original);

        $stored = new BackupCreator()->recordShipping(
            $this->rowFor($original),
            $root,
            null,
            BackupShipOutcome::FAILED,
            str_repeat('x', 5000),
            null,
        );

        $reloaded = $this->readSidecar($root, $original);
        $this->assertNotNull($stored);
        $this->assertSame($stored, $reloaded->shipError);
        $this->assertLessThan(5000, mb_strlen($stored));
        $this->assertStringEndsWith('…', $stored);
        $this->assertNull($reloaded->shippedAt);
        $this->assertSame(BackupShipOutcome::FAILED, $reloaded->shipOutcome);
    }

    public function testRecordShippingThrowsWhenTheSidecarIsMissing(): void
    {
        $this->expectException(BackupException::class);

        new BackupCreator()->recordShipping(
            $this->rowFor($this->metadata()),
            $this->makeRoot(),
            null,
            BackupShipOutcome::FAILED,
            'unreachable',
            null,
        );
    }

    /**
     * @param bool $keep Initial keep pin
     * @return BackupMetadata A minimal success metadata for keep tests
     */
    private function metadata(bool $keep = false): BackupMetadata
    {
        return new BackupMetadata(
            id: 'bk1',
            createdAt: '2026-07-20T03:00:00.000000Z',
            env: 'prod',
            scope: BackupScope::FULL,
            connections: [],
            sizeBytes: 1024,
            durationSeconds: 5,
            keep: $keep,
            status: BackupStatus::SUCCESS,
        );
    }

    /**
     * @param BackupMetadata $metadata Sidecar to mirror as an index row
     * @return BackupHistory Index row identifying the backup
     */
    private function rowFor(BackupMetadata $metadata): BackupHistory
    {
        $state = StateBackupHistory::fromMetadata($metadata, null);

        return new BackupHistory($state);
    }

    /**
     * Creates a fresh temp backup root, cleaned up when the process ends.
     *
     * @return string Absolute backup storage root
     */
    private function makeRoot(): string
    {
        $root = sys_get_temp_dir() . '/hilos-backup-test-' . uniqid('', true);
        mkdir($root, 0700, true);
        register_shutdown_function(static function () use ($root): void {
            array_map('unlink', glob($root . '/*/*') ?: []);
            array_map('rmdir', glob($root . '/*') ?: []);
            @rmdir($root);
        });

        return $root;
    }

    /**
     * Makes a storage root with a journal archive beside it, and mounts both for the case.
     *
     * @return string Absolute backup storage root
     */
    private function journalRoot(): string
    {
        $root = $this->makeRoot();
        putenv('BACKUP_DIR=' . $root);
        $this->archive = $root . '/change-log-archive';
        mkdir($this->archive);
        $this->previousFs = Hilos::$fs;
        Hilos::$fs = new BackupJournalArchiveFsContext($this->archive);
        Hilos::$fs->configure();

        return $root;
    }

    /**
     * @param string $month Month of the batch
     * @param int $version Version of its file the SQL names
     * @param string $sealedBytes Bytes the SQL's digest and size were taken over
     * @return BackupJournalArchiveBatch Archived batch as the window fixes it
     */
    private function archivedBatch(string $month, int $version, string $sealedBytes): BackupJournalArchiveBatch
    {
        return new BackupJournalArchiveBatch(
            $month,
            ChangeLogBatchState::Archived,
            $version,
            hash('sha256', $sealedBytes),
            strlen($sealedBytes),
        );
    }

    /**
     * @param string $month Month of the file
     * @param int $version Version of the file
     * @param string $bytes Bytes the archive holds under that name
     */
    private function writeArchiveFile(string $month, int $version, string $bytes): void
    {
        file_put_contents(
            $this->archive . '/' . ChangeLogBatchFile::fileName(ChangeLogMonth::fromString($month), $version),
            $bytes,
        );
    }

    /**
     * @param string $month Month of the batch
     * @param int $version Version of its file
     * @param string $bytes Bytes the archive holds, the same the SQL names
     * @return BackupJournalArchiveBatch Archived batch whose file is whole
     */
    private function archiveFile(string $month, int $version, string $bytes): BackupJournalArchiveBatch
    {
        $this->writeArchiveFile($month, $version, $bytes);

        return $this->archivedBatch($month, $version, $bytes);
    }

    /**
     * Stands in for the dump child: a work directory with one dump in it, and the dump file beside it.
     *
     * @param string $root Backup storage root
     * @param BackupCreator $creator Engine writing the dump file
     * @param ?BackupJournalArchive $window Batch list the dump fixed, or null for a dump without the window
     * @return string Absolute path of the work directory
     */
    private function stageDump(string $root, BackupCreator $creator, ?BackupJournalArchive $window): string
    {
        $workDir = BackupCreator::attemptWorkDir(
            $root . '/' . BackupScope::FULL->value,
            BackupCreator::archiveBaseName(self::JOURNAL_ID, 'test', BackupScope::FULL),
        );
        mkdir($workDir, 0700, true);
        file_put_contents($workDir . '/db-0.sql', self::DUMP_SQL);
        $creator->writeStagedDump(
            self::JOURNAL_ID,
            BackupScope::FULL,
            new BackupDump([new BackupConnectionMeta(0, 'app', 5)], $window),
        );

        return $workDir;
    }

    /**
     * Stands in for the agent between the children: places every archived batch and writes the list back.
     *
     * @param BackupCreator $creator Engine of the attempt
     * @param BackupJournalArchive $window Batch list the dump fixed
     */
    private function placeAll(BackupCreator $creator, BackupJournalArchive $window): void
    {
        $placer = $creator->journalArchivePlacer(self::JOURNAL_ID, BackupScope::FULL, $window);
        while ($placer->pendingBatch() !== null) {
            $placer->placeNext();
        }
        $dump = $creator->readStagedDump(self::JOURNAL_ID, BackupScope::FULL);
        $creator->writeStagedDump(self::JOURNAL_ID, BackupScope::FULL, $dump->withJournalArchiveMeta($placer->meta()));
    }

    /**
     * @param string $archivePath Published archive
     * @param string $directory Directory inside the archive, as tar lists it
     * @return list<string> Files the archive carries under that directory, as tar lists them
     */
    private function tarEntriesUnder(string $archivePath, string $directory): array
    {
        exec('tar -tzf ' . escapeshellarg($archivePath), $entries, $exitCode);
        $this->assertSame(0, $exitCode, 'The published archive must list');

        return array_values(array_filter(
            $entries,
            static fn(string $entry): bool => str_starts_with($entry, $directory . '/') && !str_ends_with($entry, '/'),
        ));
    }

    /**
     * @param string $archivePath Published archive
     * @param string $entry File inside the archive, as tar lists it
     * @return string Bytes of that file
     */
    private function tarFile(string $archivePath, string $entry): string
    {
        return (string)shell_exec('tar -xzOf ' . escapeshellarg($archivePath) . ' ' . escapeshellarg($entry));
    }

    /**
     * @param string $root Backup storage root
     * @param BackupMetadata $metadata Sidecar payload to write
     * @return string Sidecar path
     */
    private function writeSidecar(string $root, BackupMetadata $metadata): string
    {
        $scopeDir = $root . '/' . $metadata->scope->value;
        if (!is_dir($scopeDir)) {
            mkdir($scopeDir, 0700, true);
        }
        $path = $scopeDir . '/' . BackupCreator::archiveBaseName($metadata->id, $metadata->env, $metadata->scope) . '.json';
        file_put_contents($path, json_encode($metadata->toArray()));

        return $path;
    }

    /**
     * @param string $root Backup storage root
     * @param BackupMetadata $metadata Sidecar to locate and re-read
     * @return BackupMetadata Reloaded sidecar metadata
     */
    private function readSidecar(string $root, BackupMetadata $metadata): BackupMetadata
    {
        $path = $root . '/' . $metadata->scope->value . '/'
            . BackupCreator::archiveBaseName($metadata->id, $metadata->env, $metadata->scope) . '.json';

        return BackupMetadata::fromArray(json_decode((string)file_get_contents($path), true));
    }

    /**
     * Reads back the error sidecar recordFailure published under the test env.
     *
     * @param string $root Backup storage root
     * @param string $id Backup id the failure was recorded under
     * @param BackupScope $scope Scope of the failed run
     * @return BackupMetadata Reloaded error sidecar metadata
     */
    private function readErrorSidecar(string $root, string $id, BackupScope $scope): BackupMetadata
    {
        $path = $root . '/' . $scope->value . '/' . BackupCreator::archiveBaseName($id, 'test', $scope) . '.json';

        return BackupMetadata::fromArray(json_decode((string)file_get_contents($path), true));
    }

    /**
     * @param ?string $socket Unix socket path
     * @param string $password Database password
     * @return DatabaseConnectionConfig Connection settings for rendering tests
     */
    private function config(?string $socket = null, string $password = 'secret'): DatabaseConnectionConfig
    {
        return new DatabaseConnectionConfig(
            host: 'db-host',
            user: 'dumper',
            password: $password,
            database: 'hilos_demo',
            port: 3307,
            charset: 'utf8mb4',
            socket: $socket,
            reconnectAttempts: 1,
            reconnectDelay: 0,
        );
    }
}
