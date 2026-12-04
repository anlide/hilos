<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Closure;
use Demo\Chat\Agents\Hilos\DemoHilosChangeLogArchiverAgent;
use Demo\Chat\Database\Database;
use Demo\Chat\Tests\Fixtures\ChatDatabasePair;
use Demo\Chat\Tests\Fixtures\TriggerFixtureState;
use Hilos\Backup\BackupConstants;
use Hilos\Backup\BackupCreator;
use Hilos\Backup\BackupJournalArchiveFileStatus;
use Hilos\Backup\BackupJournalArchiveMeta;
use Hilos\Backup\BackupJournalArchiveMetaBatch;
use Hilos\Backup\BackupJournalArchiveOmission;
use Hilos\Backup\BackupJournalArchivePlacer;
use Hilos\Backup\BackupMetadata;
use Hilos\Backup\BackupRestorer;
use Hilos\Backup\BackupScope;
use Hilos\Backup\BackupVerifier;
use Hilos\Backup\Exception\RestoreFailedException;
use Hilos\Backup\RestoreEnvDecision;
use Hilos\Backup\RestorePhase;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\Archive\ChangeLogArchiveBoundary;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchFile;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturn;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchRows;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchTransfer;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\Archive\ChangeLogNightlyTransfer;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database as FrameworkDatabase;
use Hilos\Database\Entity\Item\ChangeLogChange;
use Hilos\Database\Entity\Item\ChangeLogEntry;
use Hilos\Database\Entity\Item\ChangeLogField;
use Hilos\Database\Entity\Item\ChangeLogReceipt;
use Hilos\Database\Entity\Item\ChangeLogTable;
use Hilos\Database\Entity\Item\ChangeLogValue;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\Fs\Exception\FileAlreadyExistsException;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\Log\LogLineReader;
use Hilos\Tests\Fixtures\FixtureCleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;

/** Exercises cold restore with real journal dumps and archive files on a disposable database pair. */
final class ChangeLogArchiveRestoreIntegrationTest extends IntegrationTestCase
{
    private const string OWNER = 'archive-restore-test';
    private const string ARCHIVED_MONTH = '2005-03';
    private const string RETURNED_MONTH = '2005-04';
    private const string LATER_MONTH = '2005-05';
    private const string BACKUP_ID = '2026-10-12_00-00-00';
    private const string SUPERSEDED = 'superseded';
    private const string STALE_PART = 'unfinished.part';
    private const string OPERATION_LOG = 'daemon.log';
    private const int PORTION_ROWS = 4;

    private string $root = '';
    private ?FsContext $previousFs = null;
    private string|false $previousBackupDir = false;
    private string|false $previousLogFile = false;
    private ?ChatDatabasePair $pair = null;
    private ?TriggerFixtureState $triggerFixture = null;
    private int $journalTableId;

    /** @return iterable<string, array{bool}> Normal restore and retry of the same copy after failed publication */
    public static function restoreAttempts(): iterable
    {
        yield 'normal restore' => [false];
        yield 'retry after a blocked destination' => [true];
    }

    /** @return iterable<string, array{bool, RestoreEnvDecision, string}> File problem, restore mode, and expected refusal */
    public static function includedFileProblems(): iterable
    {
        $missing = 'journal archive month ' . self::RETURNED_MONTH . ' is missing from the copy';
        yield 'missing second file' => [true, RestoreEnvDecision::ALLOW, $missing];
        yield 'damaged second file' => [
            false,
            RestoreEnvDecision::ALLOW,
            'journal archive month ' . self::RETURNED_MONTH . ' does not match the digest the copy names for it',
        ];
        yield 'missing second file with anonymization' => [true, RestoreEnvDecision::REQUIRE_ANONYMIZATION, $missing];
        yield 'damaged second file with anonymization' => [
            false,
            RestoreEnvDecision::REQUIRE_ANONYMIZATION,
            'Journal archive month ' . self::RETURNED_MONTH . ': cannot verify the archive batch',
        ];
    }

    /** @return iterable<string, array{BackupScope}> Schema copies and a full copy with an explicitly empty list */
    public static function emptyArchiveCopies(): iterable
    {
        yield 'schema only' => [BackupScope::SCHEMA_ONLY];
        yield 'schema and seed' => [BackupScope::SCHEMA_SEED];
        yield 'full with an empty list' => [BackupScope::FULL];
    }

    /**
     * @param bool $retry Whether publication should fail once before restoring the same copy again
     */
    #[DataProvider('restoreAttempts')]
    public function testRestoresOnlyTheSavedBatchesAndFiles(bool $retry): void
    {
        $archived = ChangeLogMonth::fromString(self::ARCHIVED_MONTH);
        $returned = ChangeLogMonth::fromString(self::RETURNED_MONTH);
        $later = ChangeLogMonth::fromString(self::LATER_MONTH);
        $this->recordOperation($archived);
        $this->recordOperation($returned);
        $this->recordOperation($later);
        $archivedOperation = self::journalOperation($archived);
        $returnedOperation = self::journalOperation($returned);
        $laterOperation = self::journalOperation($later);
        self::transfer($archived, 1);
        self::transfer($returned, 1);
        self::returnMonth($returned);
        self::assertTrue(Hilos::$db->changeLogBatches[self::RETURNED_MONTH]->protected_from_night);

        $list = $this->takeCopy()->journalArchive;
        self::assertNotNull($list);
        self::assertSame([self::ARCHIVED_MONTH, self::RETURNED_MONTH], array_column($list->batches, BackupJournalArchiveMetaBatch::month));
        self::assertSame(
            [BackupJournalArchiveFileStatus::Included, BackupJournalArchiveFileStatus::InSql],
            array_column($list->batches, BackupJournalArchiveMetaBatch::fileStatus),
        );

        $return = new ChangeLogBatchReturn(portionRows: self::PORTION_ROWS);
        self::underOwner(static fn () => $return->sendBack($returned));
        self::transfer($returned, 2);
        self::transfer($later, 1);
        self::assertSame([], self::journalOperation($returned));
        self::assertSame([], self::journalOperation($later));

        $includedFile = ChangeLogBatchFile::fileName($archived, 1);
        $before = self::fileContents($this->archive());
        self::assertArrayHasKey(ChangeLogBatchFile::fileName($returned, 2), $before);
        self::assertArrayHasKey(ChangeLogBatchFile::fileName($later, 1), $before);
        $setAside = $before;
        unset($setAside[$includedFile]);
        FsPath::write($this->archive() . '/' . self::STALE_PART, 'unfinished copy');

        if ($retry) {
            self::failArchivePublication($this->archive() . '/' . $includedFile, $archived);
            self::assertBatchesMatch($list);
            self::assertSame($returnedOperation, self::journalOperation($returned));
            self::assertSame([self::SUPERSEDED], self::archiveEntries($this->archive()));
            self::assertSame($setAside, $this->supersededFiles());
        }

        self::restore();

        self::assertBatchesMatch($list);
        self::assertSame([$includedFile, self::SUPERSEDED], self::archiveEntries($this->archive()));
        $restoredBytes = FsPath::read($this->archive() . '/' . $includedFile);
        self::assertSame($before[$includedFile], $restoredBytes);
        self::assertSame($list->batches[0]->sha256, hash(BackupVerifier::DIGEST_ALGO, $restoredBytes));
        $superseded = $this->supersededFiles();
        self::assertSame($setAside, $superseded);
        self::assertCount(count($before), [$includedFile => $restoredBytes] + $superseded);

        self::assertSame([], self::journalOperation($archived));
        self::assertSame($returnedOperation, self::journalOperation($returned));
        self::assertSame($laterOperation, self::journalOperation($later));
        self::assertSame(2, count(Hilos::$db->changeLogEntries));
        self::assertSame(2, count(Hilos::$db->changeLogReceipts));
        self::assertTrue(Hilos::$db->changeLogBatches[self::RETURNED_MONTH]->protected_from_night);
        self::assertSame([self::LATER_MONTH], array_map(
            static fn (ChangeLogMonth $month): string => $month->toString(),
            ChangeLogNightlyTransfer::dueMonths(3, ChangeLogMonth::fromString('2006-01')->startMs()),
        ));

        self::returnMonth($archived);
        self::assertSame($archivedOperation, self::journalOperation($archived));
        self::assertSame($returnedOperation, self::journalOperation($returned));
        self::assertSame(3, count(Hilos::$db->changeLogEntries));
        self::assertSame(3, count(Hilos::$db->changeLogReceipts));
    }

    /** Omitted months keep their SQL rows, lose their active files, and appear in the restore record. */
    public function testRestoresAnOmittedBatchAndNamesItsMonth(): void
    {
        $archived = ChangeLogMonth::fromString(self::ARCHIVED_MONTH);
        $second = ChangeLogMonth::fromString(self::RETURNED_MONTH);
        $this->recordOperation($archived);
        self::transfer($archived, 1);
        $this->recordOperation($second);
        self::transfer($second, 1);

        $name = ChangeLogBatchFile::fileName($archived, 1);
        $savedFile = $this->root . '/' . $name;
        FsPath::move($this->archive() . '/' . $name, $savedFile);
        $secondFile = $this->archive() . '/' . ChangeLogBatchFile::fileName($second, 1);
        $secondBytes = FsPath::read($secondFile);
        FsPath::write($secondFile, 'damaged batch file');

        $list = $this->takeCopy()->journalArchive;
        self::assertNotNull($list);
        self::assertSame(
            [BackupJournalArchiveFileStatus::NotTaken, BackupJournalArchiveFileStatus::NotTaken],
            array_column($list->batches, BackupJournalArchiveMetaBatch::fileStatus),
        );
        self::assertSame(
            [BackupJournalArchiveOmission::Missing, BackupJournalArchiveOmission::Damaged],
            array_column($list->batches, BackupJournalArchiveMetaBatch::omissionReason),
        );
        FsPath::move($savedFile, $this->archive() . '/' . $name);
        FsPath::write($secondFile, $secondBytes);
        $before = self::fileContents($this->archive());

        $this->recordOperation(ChangeLogMonth::fromString(self::LATER_MONTH));
        $restored = self::restore();

        self::assertEquals($list, $restored->journalArchive);
        self::assertBatchesMatch($list);
        self::assertSame(ChangeLogBatchState::Archived->value, Hilos::$db->changeLogBatches[self::ARCHIVED_MONTH]->state);
        self::assertSame(0, count(Hilos::$db->changeLogEntries));
        self::assertSame([self::SUPERSEDED], self::archiveEntries($this->archive()));
        self::assertSame($before, $this->supersededFiles());
        $warnings = $list->warnings();
        self::assertSame([
            'journal archive month ' . self::ARCHIVED_MONTH . ' not taken into the copy: its archive file is missing',
            'journal archive month ' . self::RETURNED_MONTH . ' not taken into the copy: '
                . 'its archive file does not match the digest the journal names for it',
        ], $warnings);
        $preparation = $this->readRestorePreparation();
        self::assertSame($this->copyPath(), $preparation['archive']);
        self::assertSame('prepared; no database write started', $preparation['step']);
        self::assertArrayHasKey('journalArchiveWarnings', $preparation);
        self::assertSame($warnings, $preparation['journalArchiveWarnings']);
    }

    /**
     * @param bool $missing Whether the copied file was lost or damaged
     * @param RestoreEnvDecision $decision Restore environment verdict
     * @param string $reason Expected diagnostic about the second month's file
     */
    #[DataProvider('includedFileProblems')]
    public function testRefusesBeforeImportWhenAnIncludedFileCannotBeVerified(bool $missing, RestoreEnvDecision $decision, string $reason): void
    {
        $first = ChangeLogMonth::fromString(self::ARCHIVED_MONTH);
        $second = ChangeLogMonth::fromString(self::RETURNED_MONTH);
        $this->recordOperation($first);
        $this->recordOperation($second);
        self::transfer($first, 1);
        self::transfer($second, 1);
        $list = $this->takeCopy()->journalArchive;
        self::assertNotNull($list);
        $archive = $this->copyPath();
        $unpacked = $this->unpack($archive);
        $file = $unpacked . '/' . BackupJournalArchivePlacer::DIRECTORY . '/' . ChangeLogBatchFile::fileName($second, 1);
        if ($missing) {
            FsPath::delete($file);
        } else {
            $bytes = FsPath::read($file);
            $offset = intdiv(strlen($bytes), 2);
            FsPath::writeAt($file, $offset, chr(ord($bytes[$offset]) ^ 1));
        }
        self::repack($archive, $unpacked);

        $this->assertRefusedBeforeImport($reason, $decision);
        self::assertBatchesMatch($list);
    }

    /** A full restore applies the same verdict to SQL rows and archived rows that will be returned later. */
    public function testAnonymizesAnIncludedBatchAndReturnsItToTheJournal(): void
    {
        $archived = ChangeLogMonth::fromString(self::ARCHIVED_MONTH);
        $returned = ChangeLogMonth::fromString(self::RETURNED_MONTH);
        $fieldId = self::insertJournalRow(ChangeLogField::_table, [
            ChangeLogField::table_id => $this->journalTableId,
            ChangeLogField::name => 'body',
        ]);
        $this->recordPersonalOperation($archived, $fieldId);
        $this->recordPersonalOperation($returned, $fieldId);
        $archivedOperation = self::journalOperation($archived);
        $liveOperation = self::journalOperation($returned);
        self::transfer($archived, 1);
        self::transfer($returned, 1);
        self::returnMonth($returned);

        $savedBatch = Hilos::$db->changeLogBatches[self::ARCHIVED_MONTH];
        $savedReturned = Hilos::$db->changeLogBatches[self::RETURNED_MONTH];
        $copy = $this->takeCopy();
        self::assertNotNull($copy->journalArchive);
        self::assertSame(
            [BackupJournalArchiveFileStatus::Included, BackupJournalArchiveFileStatus::InSql],
            array_column($copy->journalArchive->batches, BackupJournalArchiveMetaBatch::fileStatus),
        );
        $archive = $this->copyPath();
        $sidecar = self::sidecarPath($archive);
        $copyDigest = FsPath::hash(BackupVerifier::DIGEST_ALGO, $archive);
        $savedSidecar = FsPath::read($sidecar);
        $name = ChangeLogBatchFile::fileName($archived, 1);
        $path = $this->archive() . '/' . $name;
        $savedFile = FsPath::read($path);
        $savedRows = iterator_to_array(ChangeLogBatchFile::read($path), false);

        self::restore(decision: RestoreEnvDecision::REQUIRE_ANONYMIZATION);

        $batch = Hilos::$db->changeLogBatches[self::ARCHIVED_MONTH];
        $restoredReturned = Hilos::$db->changeLogBatches[self::RETURNED_MONTH];
        self::assertSame(self::batchFacts($savedBatch), self::batchFacts($batch));
        self::assertSame(self::batchFacts($savedReturned), self::batchFacts($restoredReturned));
        self::assertSame($savedReturned->fileSha256, $restoredReturned->fileSha256);
        self::assertSame($savedReturned->file_bytes, $restoredReturned->file_bytes);
        self::assertTrue($restoredReturned->protected_from_night);
        self::assertSame([$name, self::SUPERSEDED], self::archiveEntries($this->archive()));
        self::assertSame($savedFile, $this->supersededFiles()[$name]);
        self::assertNotSame($savedBatch->fileSha256, $batch->fileSha256);
        self::assertSame(FsPath::hash(BackupVerifier::DIGEST_ALGO, $path), $batch->fileSha256);
        self::assertSame(FsPath::size($path), $batch->file_bytes);
        self::assertSame($copyDigest, FsPath::hash(BackupVerifier::DIGEST_ALGO, $archive));
        self::assertSame($savedSidecar, FsPath::read($sidecar));
        self::assertSame(self::anonymizedOperation($savedRows), iterator_to_array(ChangeLogBatchFile::read($path), false));
        self::assertSame([], self::journalOperation($archived));
        self::assertSame(self::anonymizedOperation($liveOperation), self::journalOperation($returned));

        self::returnMonth($archived);
        self::assertSame(self::anonymizedOperation($archivedOperation), self::journalOperation($archived));
        self::assertTrue(Hilos::$db->changeLogBatches[self::ARCHIVED_MONTH]->protected_from_night);
        self::returnMonth($archived);
        self::assertSame(self::anonymizedOperation($archivedOperation), self::journalOperation($archived));
        self::assertSame(self::anonymizedOperation($liveOperation), self::journalOperation($returned));
    }

    /** Retries the original copy after a publication failure left only the first anonymized file active. */
    public function testRetriesAnonymizedRestoreAfterPublishingTheFirstBatch(): void
    {
        $first = ChangeLogMonth::fromString(self::ARCHIVED_MONTH);
        $second = ChangeLogMonth::fromString(self::RETURNED_MONTH);
        $fieldId = self::insertJournalRow(ChangeLogField::_table, [
            ChangeLogField::table_id => $this->journalTableId,
            ChangeLogField::name => 'body',
        ]);
        $this->recordPersonalOperation($first, $fieldId);
        $this->recordPersonalOperation($second, $fieldId);
        self::transfer($first, 1);
        self::transfer($second, 1);
        $list = $this->takeCopy()->journalArchive;
        self::assertNotNull($list);
        self::assertSame(
            [BackupJournalArchiveFileStatus::Included, BackupJournalArchiveFileStatus::Included],
            array_column($list->batches, BackupJournalArchiveMetaBatch::fileStatus),
        );
        $copyDigest = FsPath::hash(BackupVerifier::DIGEST_ALGO, $this->copyPath());
        $firstName = ChangeLogBatchFile::fileName($first, 1);
        $secondName = ChangeLogBatchFile::fileName($second, 1);
        $firstPath = $this->archive() . '/' . $firstName;
        $secondPath = $this->archive() . '/' . $secondName;
        $before = self::fileContents($this->archive());
        $firstRows = iterator_to_array(ChangeLogBatchFile::read($firstPath), false);
        $secondRows = iterator_to_array(ChangeLogBatchFile::read($secondPath), false);

        self::failArchivePublication($secondPath, $second, RestoreEnvDecision::REQUIRE_ANONYMIZATION);

        self::assertBatchesMatch($list);
        self::assertSame(strlen($before[$firstName]), Hilos::$db->changeLogBatches[self::ARCHIVED_MONTH]->file_bytes);
        self::assertSame(strlen($before[$secondName]), Hilos::$db->changeLogBatches[self::RETURNED_MONTH]->file_bytes);
        self::assertSame([$firstName, self::SUPERSEDED], self::archiveEntries($this->archive()));
        self::assertSame([$firstName => $before[$firstName]], $this->supersededFiles());
        self::assertSame(self::anonymizedOperation($firstRows), iterator_to_array(ChangeLogBatchFile::read($firstPath), false));
        $firstLink = $this->root . '/published-first-batch';
        self::assertTrue(link($firstPath, $firstLink));
        $inode = fileinode($firstLink);
        self::assertIsInt($inode);

        self::restore(decision: RestoreEnvDecision::REQUIRE_ANONYMIZATION);

        clearstatcache(true, $firstPath);
        self::assertSame($inode, fileinode($firstPath), 'Retry keeps the first published file');
        self::assertSame($copyDigest, FsPath::hash(BackupVerifier::DIGEST_ALGO, $this->copyPath()));
        self::assertSame([$firstName, $secondName, self::SUPERSEDED], self::archiveEntries($this->archive()));
        foreach ([self::ARCHIVED_MONTH => $firstRows, self::RETURNED_MONTH => $secondRows] as $month => $rows) {
            $name = ChangeLogBatchFile::fileName(ChangeLogMonth::fromString($month), 1);
            $path = $this->archive() . '/' . $name;
            $batch = Hilos::$db->changeLogBatches[$month];
            self::assertNotSame(hash(BackupVerifier::DIGEST_ALGO, $before[$name]), $batch->fileSha256, $month);
            self::assertNotSame(strlen($before[$name]), $batch->file_bytes, $month);
            self::assertSame(FsPath::hash(BackupVerifier::DIGEST_ALGO, $path), $batch->fileSha256, $month);
            self::assertSame(FsPath::size($path), $batch->file_bytes, $month);
            self::assertSame(self::anonymizedOperation($rows), iterator_to_array(ChangeLogBatchFile::read($path), false), $month);
        }
    }

    /** A sidecar carrying the omission from a different version of the copy is refused before import. */
    public function testRefusesWhenTheSidecarAndPackedBatchListsDiffer(): void
    {
        $archived = ChangeLogMonth::fromString(self::ARCHIVED_MONTH);
        $this->recordOperation($archived);
        self::transfer($archived, 1);
        $list = $this->takeCopy()->journalArchive;
        self::assertNotNull($list);
        self::assertCount(1, $list->batches);
        $batch = $list->batches[0];
        $olderList = new BackupJournalArchiveMeta([new BackupJournalArchiveMetaBatch(
            $batch->month,
            $batch->state,
            $batch->fileVersion,
            $batch->sha256,
            BackupJournalArchiveFileStatus::NotTaken,
            BackupJournalArchiveOmission::Missing,
        )]);

        $sidecar = self::sidecarPath($this->copyPath());
        $metadata = self::readJson($sidecar);
        $metadata[BackupMetadata::journalArchive] = $olderList->toArray();
        FsPath::write($sidecar, json_encode($metadata, JSON_THROW_ON_ERROR));

        $this->assertRefusedBeforeImport("the copy's journal archive list differs between its sidecar and its archive");
    }

    /**
     * @param BackupScope $scope Copy scope that restores an empty batch table and active archive
     */
    #[DataProvider('emptyArchiveCopies')]
    public function testRestoresAnEmptyArchive(BackupScope $scope): void
    {
        $archived = ChangeLogMonth::fromString(self::ARCHIVED_MONTH);
        $this->recordOperation($archived);
        if ($scope === BackupScope::FULL) {
            $copy = $this->takeCopy($scope);
            self::assertNotNull($copy->journalArchive);
            self::assertSame([], $copy->journalArchive->batches);
            self::transfer($archived, 1);
        } else {
            self::transfer($archived, 1);
            self::assertNull($this->takeCopy($scope)->journalArchive);
        }

        FsPath::write($this->archive() . '/archive-note.txt', 'File kept beside the journal batches');
        $before = self::fileContents($this->archive());
        FsPath::write($this->archive() . '/' . self::STALE_PART, 'unfinished copy');

        self::restore($scope);

        if ($scope === BackupScope::FULL) {
            self::assertArrayNotHasKey('journalArchiveWarnings', $this->readRestorePreparation());
        }
        self::assertSame(0, count(Hilos::$db->changeLogBatches));
        self::assertSame([self::SUPERSEDED], self::archiveEntries($this->archive()));
        self::assertSame($before, $this->supersededFiles());
    }

    /** @return iterable<string, array{string}> Backup ids that fit in the copy store and final set-aside directory */
    public static function supersededBackupIds(): iterable
    {
        yield 'usual id' => [self::BACKUP_ID];
        yield 'long id' => [self::BACKUP_ID . '-' . str_repeat('a', 194)];
    }

    /**
     * @param string $id Id of the ordinary schema-only copy
     */
    #[DataProvider('supersededBackupIds')]
    public function testSchemaRestoreSetsAsideAnOrdinaryFileNamedSuperseded(string $id): void
    {
        $archived = ChangeLogMonth::fromString(self::ARCHIVED_MONTH);
        $this->recordOperation($archived);
        self::transfer($archived, 1);
        $this->takeCopy(BackupScope::SCHEMA_ONLY, $id);
        FsPath::write($this->archive() . '/' . self::SUPERSEDED, "old archive note\nsecond line\n");
        $before = self::fileContents($this->archive());

        self::restore(BackupScope::SCHEMA_ONLY, id: $id);

        self::assertSame(0, count(Hilos::$db->changeLogBatches));
        self::assertSame([self::SUPERSEDED], self::archiveEntries($this->archive()));
        self::assertMatchesRegularExpression(
            '/\A[0-9]{8}T[0-9]{6}Z-' . preg_quote($id, '/') . '\z/',
            FsPath::entries($this->archive() . '/' . self::SUPERSEDED)[0],
        );
        self::assertSame($before, $this->supersededFiles());
    }

    /** @return iterable<string, array{RestoreEnvDecision}> Modes that accept a full copy for preflight */
    public static function admittedRestoreDecisions(): iterable
    {
        yield 'direct restore' => [RestoreEnvDecision::ALLOW];
        yield 'anonymizing restore' => [RestoreEnvDecision::REQUIRE_ANONYMIZATION];
    }

    /** @param RestoreEnvDecision $decision Restore environment verdict */
    #[DataProvider('admittedRestoreDecisions')]
    public function testIncludedArchiveNamesTheMissingDirectoryBeforePreparingFullRestoreTargets(RestoreEnvDecision $decision): void
    {
        $archived = ChangeLogMonth::fromString(self::ARCHIVED_MONTH);
        $this->recordOperation($archived);
        self::transfer($archived, 1);
        $copy = $this->takeCopy();
        self::assertSame(BackupJournalArchiveFileStatus::Included, $copy->journalArchive->batches[0]->fileStatus);
        $later = ChangeLogMonth::fromString(self::LATER_MONTH);
        $this->recordOperation($later);
        $before = self::journalOperation($later);

        $configurations = new ReflectionProperty(FrameworkDatabase::class, 'configurations');
        $original = $configurations->getValue();
        $fs = Hilos::$fs;
        $phases = [];
        try {
            $configurations->setValue(null, array_diff_key($original, [ChangeLogDatabase::CONNECTION_INDEX => true]));
            Hilos::$fs = null;
            self::restore(decision: $decision, onPhase: static function (RestorePhase $phase) use (&$phases): void {
                $phases[] = $phase;
            });
            self::fail('Restore should refuse the included archive before import');
        } catch (RestoreFailedException $failure) {
            self::assertFalse($failure->databaseTouched());
            self::assertSame(
                "the target registers no change_log_archive directory for the copy's journal archive",
                $failure->getMessage(),
            );
        } finally {
            Hilos::$fs = $fs;
            $configurations->setValue(null, $original);
        }

        self::assertNotContains(RestorePhase::IMPORTING, $phases);
        self::assertSame($before, self::journalOperation($later));
    }

    /** Mounts a fresh database pair and private file store before either writer runs. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousFs = Hilos::$fs;
        $this->previousBackupDir = getenv(EnvConstants::BACKUP_DIR->name);
        $this->previousLogFile = getenv(EnvConstants::DAEMON_LOG_FILE->name);
        $this->triggerFixture = new TriggerFixtureState();
        $this->root = sys_get_temp_dir() . '/hilos-chat-archive-restore-' . bin2hex(random_bytes(6));
        FsPath::ensureDirectory($this->archive(), 0700);
        FsPath::ensureDirectory($this->store(), 0700);
        putenv(EnvConstants::BACKUP_DIR->name . '=' . $this->store());
        putenv(EnvConstants::DAEMON_LOG_FILE->name . '=' . $this->root . '/' . self::OPERATION_LOG);

        Hilos::$fs = new ChangeLogArchiveRestoreFsContext($this->archive());
        Hilos::$fs->configure();
        $this->pair = new ChatDatabasePair();
        $this->pair->open();
        $this->pair->migrateProject();
        OwnershipDeclaration::claimDb(DemoHilosChangeLogArchiverAgent::class, self::OWNER);
        $this->journalTableId = self::insertJournalRow(ChangeLogTable::_table, [ChangeLogTable::name => self::OWNER]);
    }

    /** Releases the disposable schemas and restores the stand context even if a case fails. */
    protected function tearDown(): void
    {
        FixtureCleanup::run(
            function (): void {
                Hilos::$fs = $this->previousFs;
                $name = EnvConstants::BACKUP_DIR->name;
                $this->previousBackupDir === false ? putenv($name) : putenv($name . '=' . $this->previousBackupDir);
            },
            function (): void {
                $name = EnvConstants::DAEMON_LOG_FILE->name;
                $this->previousLogFile === false ? putenv($name) : putenv($name . '=' . $this->previousLogFile);
            },
            fn () => $this->pair?->close(),
            fn () => $this->pair?->close(),
            fn () => $this->triggerFixture?->restore(),
            fn () => FixtureCleanup::removeTree($this->root),
            static fn () => TruthSourceRegistry::unregisterAgent(self::OWNER),
            fn () => parent::tearDown(),
        );
    }

    /** @param ChangeLogMonth $month UTC month of a closed receipt and its entry */
    private function recordOperation(ChangeLogMonth $month): void
    {
        $receiptId = self::insertJournalRow(ChangeLogReceipt::_table, [
            ChangeLogReceipt::created_at => $month->startMs(),
            ChangeLogReceipt::channel => 'agent',
            ChangeLogReceipt::action => self::OWNER,
        ]);
        self::insertJournalRow(ChangeLogEntry::_table, [
            ChangeLogEntry::created_at => $month->startMs(),
            ChangeLogEntry::receipt_id => $receiptId,
            ChangeLogEntry::table_id => $this->journalTableId,
            ChangeLogEntry::record_key => $month->toString(),
            ChangeLogEntry::mutation_type => TableMutationType::Update->value,
        ]);
    }

    /**
     * Supplies historical personal values that current journal triggers do not capture.
     *
     * @param ChangeLogMonth $month Receipt month shared by the entry and its changes
     * @param int $fieldId Journal field shared by the live and archived operations
     */
    private function recordPersonalOperation(ChangeLogMonth $month, int $fieldId): void
    {
        $at = $month->startMs();
        $receiptId = self::insertJournalRow(ChangeLogReceipt::_table, [
            ChangeLogReceipt::created_at => $at,
            ChangeLogReceipt::channel => 'web',
            ChangeLogReceipt::action => self::OWNER,
            ChangeLogReceipt::actor_user_id => 12,
            ChangeLogReceipt::subject_user_id => 13,
            ChangeLogReceipt::session_id => 14,
            ChangeLogReceipt::agent => 'fixture-agent',
            ChangeLogReceipt::source => 'fixture-source',
            ChangeLogReceipt::open_handovers => 2,
        ]);
        $entryId = self::insertJournalRow(ChangeLogEntry::_table, [
            ChangeLogEntry::created_at => $at,
            ChangeLogEntry::receipt_id => $receiptId,
            ChangeLogEntry::table_id => $this->journalTableId,
            ChangeLogEntry::record_key => 'fixture record',
            ChangeLogEntry::record_key_hash => hash(BackupVerifier::DIGEST_ALGO, 'fixture record', true),
            ChangeLogEntry::mutation_type => TableMutationType::Update->value,
        ]);
        self::insertJournalRow(ChangeLogChange::_table, [
            ChangeLogChange::created_at => $at,
            ChangeLogChange::log_id => $entryId,
            ChangeLogChange::field_id => $fieldId,
            ChangeLogChange::kind => 'inline',
            ChangeLogChange::old_present => 1,
            ChangeLogChange::new_present => 1,
            ChangeLogChange::old_value => 'fixture before',
            ChangeLogChange::new_value => 'fixture after',
            ChangeLogChange::custom_trigger_name => 'fixture_change',
        ]);
        $changeId = self::insertJournalRow(ChangeLogChange::_table, [
            ChangeLogChange::created_at => $at,
            ChangeLogChange::log_id => $entryId,
            ChangeLogChange::field_id => $fieldId,
            ChangeLogChange::kind => 'long',
            ChangeLogChange::old_present => 1,
            ChangeLogChange::new_present => 1,
        ]);
        self::insertJournalRow(ChangeLogValue::_table, [
            ChangeLogValue::created_at => $at,
            ChangeLogValue::change_id => $changeId,
            ChangeLogValue::old_value => str_repeat('fixture before ', 1000),
            ChangeLogValue::new_value => str_repeat('fixture after ', 1000),
        ]);
    }

    /**
     * @param string $table Journal table receiving a historical fixture row
     * @param array<string, int|string> $values Column values
     * @return int New row id
     */
    private static function insertJournalRow(string $table, array $values): int
    {
        Database::sql(
            'INSERT INTO ' . ChangeLogDatabase::identifier($table) . ' (' . implode(', ', array_keys($values)) . ')'
            . ' VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')',
            array_values($values),
            index: ChangeLogDatabase::CONNECTION_INDEX,
        );

        return Database::lastInsertId(ChangeLogDatabase::CONNECTION_INDEX);
    }

    /**
     * @param ChangeLogMonth $month Month to transfer under the archive owner's claim
     * @param int $version Expected version of the published file
     */
    private static function transfer(ChangeLogMonth $month, int $version): void
    {
        $batch = self::underOwner(static fn () => new ChangeLogBatchTransfer(portionRows: self::PORTION_ROWS)->transfer($month));
        self::assertInstanceOf(ChangeLogBatch::class, $batch);
        self::assertSame(ChangeLogBatchState::Archived->value, $batch->state);
        self::assertSame($version, $batch->fileVersion);
    }

    /** @param ChangeLogMonth $month Month to return under the archive owner's claim */
    private static function returnMonth(ChangeLogMonth $month): void
    {
        $batch = self::underOwner(static fn () => new ChangeLogBatchReturn(portionRows: self::PORTION_ROWS)->returnMonth($month));
        self::assertInstanceOf(ChangeLogBatch::class, $batch);
        self::assertSame(ChangeLogBatchState::Returned->value, $batch->state);
    }

    /**
     * @template T
     * @param Closure(): T $work Archive owner operation
     * @return T Result of the operation
     */
    private static function underOwner(Closure $work): mixed
    {
        return ExecutionContext::run(new ExecutionFrame(self::OWNER), $work);
    }

    /**
     * @param ChangeLogMonth $month UTC month holding the receipt and entry
     * @return list<array<string, mixed>> Physical rows, including their original keys and data
     */
    private static function journalOperation(ChangeLogMonth $month): array
    {
        return iterator_to_array(ChangeLogBatchRows::forJournal()->operations($month, [], self::PORTION_ROWS), false);
    }

    /**
     * @param list<array{table: string, row: array<string, int|string|null>}> $operation Rows before restore
     * @return list<array{table: string, row: array<string, int|string|null>}> Expected rows after restore
     */
    private static function anonymizedOperation(array $operation): array
    {
        foreach ($operation as &$item) {
            $row = &$item[ChangeLogBatchFile::ROW_KEY];
            switch ($item[ChangeLogBatchFile::TABLE_KEY]) {
                case ChangeLogReceipt::_table:
                    $row[ChangeLogReceipt::actor_user_id] = null;
                    $row[ChangeLogReceipt::subject_user_id] = null;
                    $row[ChangeLogReceipt::session_id] = null;
                    $row[ChangeLogReceipt::agent] = BackupConstants::ANONYMIZATION_MASK;
                    $row[ChangeLogReceipt::source] = BackupConstants::ANONYMIZATION_MASK;
                    break;
                case ChangeLogEntry::_table:
                    $row[ChangeLogEntry::record_key] = BackupConstants::ANONYMIZATION_MASK;
                    $row[ChangeLogEntry::record_key_hash] = null;
                    break;
                case ChangeLogChange::_table:
                case ChangeLogValue::_table:
                    foreach ([ChangeLogChange::old_value, ChangeLogChange::new_value] as $column) {
                        if ($row[$column] !== null) {
                            $row[$column] = BackupConstants::ANONYMIZATION_MASK;
                        }
                    }
                    break;
            }
        }

        return $operation;
    }

    /**
     * @param ChangeLogBatch $batch Batch before or after restore
     * @return array{string, string, int, int, int, list<int>, bool} Batch fields retained during anonymization
     */
    private static function batchFacts(ChangeLogBatch $batch): array
    {
        return [$batch->month, $batch->state, $batch->entries, $batch->database_bytes, $batch->fileVersion,
            $batch->openReceipts, $batch->protected_from_night];
    }

    /** @param BackupJournalArchiveMeta $list Batch rows the copy names */
    private static function assertBatchesMatch(BackupJournalArchiveMeta $list): void
    {
        Hilos::$db->reHydrateCollection(HilosDbContext::changeLogBatches);
        $window = Hilos::$db->changeLogBatches->queryPageItems(new TableQueryDTO());
        self::assertSame(count($list->batches), $window[TableConstants::RESULT_KEY_TOTAL_COUNT]);
        $rows = [];
        foreach ($window[TableConstants::RESULT_KEY_ROWS] as $row) {
            $rows[$row->month] = [$row->state, $row->fileVersion, $row->fileSha256];
        }
        $expected = [];
        foreach ($list->batches as $batch) {
            $expected[$batch->month] = [$batch->state->value, $batch->fileVersion, $batch->sha256];
        }
        ksort($rows);
        self::assertSame($expected, $rows);
    }

    /**
     * @param BackupScope $scope Scope to capture
     * @param string $id Id to publish the copy under
     * @return BackupMetadata Published backup metadata
     */
    private function takeCopy(BackupScope $scope = BackupScope::FULL, string $id = self::BACKUP_ID): BackupMetadata
    {
        return new BackupCreator()->create($id, $scope);
    }

    /**
     * @param BackupScope $scope Scope to restore
     * @param RestoreEnvDecision $decision Restore environment verdict
     * @param ?Closure(RestorePhase): void $onPhase Observer of the actual restore phases
     * @param string $id Id of the copy to restore
     * @return BackupMetadata Metadata read by the restore engine for this copy
     */
    private static function restore(
        BackupScope $scope = BackupScope::FULL,
        RestoreEnvDecision $decision = RestoreEnvDecision::ALLOW,
        ?Closure $onPhase = null,
        string $id = self::BACKUP_ID,
    ): BackupMetadata {
        return new BackupRestorer()->restore($id, $scope, $decision, onPhase: $onPhase);
    }

    /** @return array<string, mixed> Preparation record at the start of the private restore operation log */
    private function readRestorePreparation(): array
    {
        [$firstLine] = explode("\n", FsPath::read($this->root . '/' . self::OPERATION_LOG), 2);
        $entry = LogLineReader::entryText($firstLine);
        $prefix = 'Restore: ';
        self::assertStringStartsWith($prefix, $entry);
        $record = json_decode(substr($entry, strlen($prefix)), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($record);

        return $record;
    }

    /**
     * @param string $target Final path of the included file in this case's private archive
     * @param ChangeLogMonth $month Month whose publication is blocked
     * @param RestoreEnvDecision $decision Restore environment verdict
     */
    private static function failArchivePublication(
        string $target,
        ChangeLogMonth $month,
        RestoreEnvDecision $decision = RestoreEnvDecision::ALLOW,
    ): void {
        FsPath::delete($target);
        try {
            self::restore(decision: $decision, onPhase: static function (RestorePhase $phase) use ($target): void {
                if ($phase === RestorePhase::RESTORING_JOURNAL_ARCHIVE) {
                    FsPath::ensureDirectory($target);
                }
            });
            self::fail('Restore should fail to publish over an occupied destination');
        } catch (RestoreFailedException $failure) {
            self::assertTrue($failure->databaseTouched());
            self::assertStringContainsString('phase=' . RestorePhase::RESTORING_JOURNAL_ARCHIVE->value, $failure->getMessage());
            self::assertStringContainsString('cannot place journal archive month ' . $month->toString(), $failure->getMessage());
            self::assertInstanceOf(FileAlreadyExistsException::class, $failure->getPrevious()?->getPrevious());
        }
        self::assertDirectoryExists($target);
        self::assertFileDoesNotExist($target . '.part');
        FsPath::removeDirectory($target);
    }

    /**
     * @param string $reason Journal archive diagnostic expected before import
     * @param RestoreEnvDecision $decision Restore environment verdict
     */
    private function assertRefusedBeforeImport(string $reason, RestoreEnvDecision $decision = RestoreEnvDecision::ALLOW): void
    {
        $later = ChangeLogMonth::fromString(self::LATER_MONTH);
        $this->recordOperation($later);
        $journalCount = count(Hilos::$db->changeLogEntries);
        $laterOperation = self::journalOperation($later);
        FsPath::write($this->archive() . '/' . self::STALE_PART, 'unfinished copy');
        $archiveBefore = self::fileContents($this->archive());
        $phases = [];
        try {
            self::restore(decision: $decision, onPhase: static function (RestorePhase $phase) use (&$phases): void {
                $phases[] = $phase;
            });
            self::fail('Restore should refuse the copy before import');
        } catch (RestoreFailedException $failure) {
            self::assertFalse($failure->databaseTouched());
            self::assertStringContainsString($reason, $failure->getMessage());
        }

        self::assertNotContains(RestorePhase::IMPORTING, $phases);
        self::assertSame($journalCount, count(Hilos::$db->changeLogEntries));
        self::assertSame($laterOperation, self::journalOperation($later));
        self::assertSame(array_keys($archiveBefore), self::archiveEntries($this->archive()));
        self::assertSame($archiveBefore, self::fileContents($this->archive()));
    }

    /** @return string Path to the published full copy */
    private function copyPath(): string
    {
        return BackupRestorer::locateArchive($this->store(), self::BACKUP_ID, BackupScope::FULL);
    }

    /**
     * @param string $archive Path to the published copy
     * @return string Directory containing its unpacked files
     */
    private function unpack(string $archive): string
    {
        $unpacked = $this->root . '/unpacked';
        FsPath::ensureDirectory($unpacked, 0700);
        exec('tar -xzf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($unpacked), $output, $exitCode);
        self::assertSame(0, $exitCode, 'The fixture copy must unpack');

        return $unpacked;
    }

    /**
     * @param string $archive Path to the fixture copy to replace
     * @param string $unpacked Directory containing the fixture files
     */
    private static function repack(string $archive, string $unpacked): void
    {
        exec('tar -czf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($unpacked) . ' .', $output, $exitCode);
        self::assertSame(0, $exitCode, 'The fixture copy must repack');
        clearstatcache(true, $archive);

        $sidecar = self::sidecarPath($archive);
        $metadata = self::readJson($sidecar);
        $metadata[BackupMetadata::sizeBytes] = FsPath::size($archive);
        $metadata[BackupMetadata::sha256] = FsPath::hash(BackupVerifier::DIGEST_ALGO, $archive);
        FsPath::write($sidecar, json_encode($metadata, JSON_THROW_ON_ERROR));
    }

    /**
     * @param string $archive Path to the published tarball
     * @return string Path to its sidecar
     */
    private static function sidecarPath(string $archive): string
    {
        return substr($archive, 0, -strlen(BackupCreator::ARCHIVE_EXTENSION)) . BackupCreator::SIDECAR_EXTENSION;
    }

    /**
     * @param string $path File containing the metadata
     * @return array<string, mixed> Decoded metadata object
     */
    private static function readJson(string $path): array
    {
        $metadata = json_decode(FsPath::read($path), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($metadata);

        return $metadata;
    }

    /**
     * @param string $directory Archive root or subdirectory
     * @return list<string> Entries except the archive boundary lock
     */
    private static function archiveEntries(string $directory): array
    {
        return array_values(array_filter(
            FsPath::entries($directory),
            static fn (string $name): bool => !ChangeLogArchiveBoundary::isServiceFile($name),
        ));
    }

    /**
     * @param string $directory Directory containing only files, plus the optional boundary lock
     * @return array<string, string> File contents keyed by name
     */
    private static function fileContents(string $directory): array
    {
        $files = [];
        foreach (self::archiveEntries($directory) as $name) {
            $files[$name] = FsPath::read($directory . '/' . $name);
        }

        return $files;
    }

    /** @return array<string, string> Exact files in the one superseded directory created by this restore */
    private function supersededFiles(): array
    {
        $directory = $this->archive() . '/' . self::SUPERSEDED;
        $restoreDirectories = FsPath::entries($directory);
        self::assertCount(1, $restoreDirectories);

        return self::fileContents($directory . '/' . $restoreDirectories[0]);
    }

    /** @return string Private active archive directory */
    private function archive(): string
    {
        return $this->root . '/archive';
    }

    /** @return string Private backup store */
    private function store(): string
    {
        return $this->root . '/store';
    }
}

/** Mounts only the archive directory needed by the test. */
final class ChangeLogArchiveRestoreFsContext extends FsContext
{
    /** @param string $path Private archive directory */
    public function __construct(private readonly string $path)
    {
    }

    /** Registers the case's directory with the production archive scope. */
    public function configure(): void
    {
        $this->registerDirectory(self::CHANGE_LOG_ARCHIVE, $this->path, DirectoryScope::CLUSTER);
    }
}
