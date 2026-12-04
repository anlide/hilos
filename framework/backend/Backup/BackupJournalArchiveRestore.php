<?php

declare(strict_types=1);

namespace Hilos\Backup;

use Closure;
use Hilos\Backup\Exception\BackupMetadataIncompleteException;
use Hilos\Backup\Exception\RestoreFailedException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\ChangeLog\Archive\ChangeLogArchiveBoundary;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchFile;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchRows;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\ChangeLogBatch as EntityChangeLogBatch;
use Hilos\Database\Entity\Item\ChangeLogEntry;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\Fs\Exception\DirectoryCreateException;
use Hilos\Fs\Exception\DirectoryNotFoundException;
use Hilos\Fs\Exception\FileDeleteException;
use Hilos\Fs\Exception\FileMoveException;
use Hilos\Fs\Exception\FileNotFoundException;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Fs\FsDirectory;
use Hilos\Fs\FsException;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Utils\Logger;
use Throwable;

/**
 * Reconciles the journal archive directory with a restored copy.
 *
 * The restore engine holds the archive boundary from preparation through application. The copy
 * vouches for each file before SQL import; the imported journal vouches for the batch list before
 * any active file is moved. Rewritten files are checked against the restored schema before publication,
 * then their digests and sizes replace the imported file metadata. On retry, the current directory
 * is planned again under the same boundary.
 *
 * @phpstan-import-type RewrittenBatch from BackupJournalArchiveRestorePlan
 */
final class BackupJournalArchiveRestore
{
    private const string PART_SUFFIX = '.part';
    private const string REWRITTEN_DIRECTORY = 'rewritten-journal-archive';
    private const string SUPERSEDED_DIRECTORY = 'superseded';
    private const string SUPERSEDED_UTC_FORMAT = 'Ymd\THis\Z';
    private const string SUPERSEDED_STAGING_DIRECTORY = '.hilos-restore-superseded';

    /**
     * @param string $workDir Unpacked copy
     * @param ?BackupJournalArchiveMeta $sidecarList List from the verified copy's sidecar
     * @throws RestoreFailedException When the lists differ or the copy needs the unregistered directory
     * @throws BackupMetadataIncompleteException When the unpacked metadata is incomplete
     * @throws FileNotFoundException When unpacked metadata is missing despite a sidecar list
     * @throws FileReadException When unpacked metadata cannot be read
     */
    public static function checkWithoutDirectory(string $workDir, ?BackupJournalArchiveMeta $sidecarList): void
    {
        foreach (self::readCopyList($workDir, $sidecarList, allowMissingMetadata: true) as $batch) {
            if ($batch->fileStatus === BackupJournalArchiveFileStatus::Included) {
                throw new RestoreFailedException(
                    "the target registers no change_log_archive directory for the copy's journal archive",
                );
            }
        }
    }

    /**
     * @param FsDirectory $archive Target archive directory under the held boundary
     * @param string $workDir Unpacked copy
     * @param ?BackupJournalArchiveMeta $sidecarList List from the verified copy's sidecar
     * @param ?Closure(ChangeLogMonth, string, array<string, int|string|null>): array<string, int|string|null> $transform Archive row rewrite
     * @return BackupJournalArchiveRestorePlan Verified list and planned directory changes
     * @throws RestoreFailedException When copy verification, creation of the rewrite directory or the free-space check fails
     * @throws BackupMetadataIncompleteException When the unpacked metadata is incomplete
     * @throws InvalidFormatException When a listed file has no valid month or version
     * @throws LogicException When an included file has no digest
     * @throws DirectoryNotFoundException When the target archive directory is absent
     * @throws FileNotFoundException When required metadata or a verified file disappears
     * @throws FileReadException When metadata, the target directory or a verified file size cannot be read
     * @throws Throwable When the archive file rewrite fails
     */
    public static function prepare(
        FsDirectory $archive,
        string $workDir,
        ?BackupJournalArchiveMeta $sidecarList,
        ?Closure $transform,
    ): BackupJournalArchiveRestorePlan {
        $batches = self::readCopyList($workDir, $sidecarList, allowMissingMetadata: false);
        $sourceDirectory = $workDir . '/' . BackupJournalArchivePlacer::DIRECTORY;
        $rewrittenDirectory = $workDir . '/' . self::REWRITTEN_DIRECTORY;
        $place = [];
        $rewritten = [];
        foreach ($batches as $batch) {
            if ($batch->fileStatus !== BackupJournalArchiveFileStatus::Included) {
                continue;
            }
            $month = ChangeLogMonth::fromString($batch->month);
            $name = ChangeLogBatchFile::fileName($month, $batch->fileVersion);
            $source = $sourceDirectory . '/' . $name;
            if (!self::isRegularFile($source)) {
                throw new RestoreFailedException("journal archive month {$batch->month} is missing from the copy");
            }
            $digest = self::includedDigest($batch);
            if ($transform !== null) {
                try {
                    FsPath::ensureDirectory($rewrittenDirectory);
                } catch (DirectoryCreateException $failure) {
                    throw new RestoreFailedException(
                        "Journal archive month {$batch->month}: cannot create the working directory for prepared batches",
                        previous: $failure,
                    );
                }
                $preparedPath = $rewrittenDirectory . '/' . $name;
                $rewritten[$name] = [
                    BackupJournalArchiveRestorePlan::BATCH_KEY => $batch,
                    BackupJournalArchiveRestorePlan::PATH_KEY => $preparedPath,
                    ...ChangeLogBatchFile::rewrite($source, $preparedPath, $month, $batch->fileVersion, $digest, $transform),
                ];
            } elseif (!self::matchesFile($source, $digest)) {
                throw new RestoreFailedException(
                    "journal archive month {$batch->month} does not match the digest the copy names for it",
                );
            }
            $place[$name] = $batch;
        }

        $root = $archive->getPath();
        $setAside = [];
        $parts = [];
        $kept = 0;
        foreach ($archive->entries() as $name) {
            $path = $root . '/' . $name;
            if (ChangeLogArchiveBoundary::isServiceFile($name)
                || ($name === self::SUPERSEDED_DIRECTORY && !is_link($path) && is_dir($path))
            ) {
                continue;
            }
            if (self::isRegularFile($path)) {
                if (str_ends_with($name, self::PART_SUFFIX)) {
                    $parts[] = $name;
                    continue;
                }
                if (isset($place[$name]) && self::matchesFile($path, $rewritten[$name][ChangeLogBatchFile::SHA256_KEY]
                    ?? self::includedDigest($place[$name]))) {
                    unset($place[$name]);
                    ++$kept;
                    continue;
                }
            }
            $setAside[] = $name;
        }

        $needed = 0;
        foreach (array_keys($place) as $name) {
            $needed += $rewritten[$name][ChangeLogBatchFile::BYTES_KEY] ?? FsPath::size($sourceDirectory . '/' . $name);
        }
        $free = FsPath::freeSpace($root);
        if ($free < $needed) {
            throw new RestoreFailedException(
                "the change log archive has {$free} bytes free, {$needed} needed to place the copy's journal archive",
            );
        }

        return new BackupJournalArchiveRestorePlan($archive, $sourceDirectory, $batches, $place, $rewritten, $setAside, $parts, $kept);
    }

    /**
     * @param BackupJournalArchiveRestorePlan $plan Archive reconciliation prepared under the same boundary
     * @param string $id Restored backup id
     * @throws RestoreFailedException When the restored journal differs or a file cannot be moved or placed
     * @throws DirectoryCreateException When a superseded directory cannot be created
     * @throws FileDeleteException When a stale temporary file cannot be removed
     * @throws FileMoveException When an active entry cannot be moved to superseded
     * @throws FileReadException When rewritten files do not match the restored schema, counts or digests
     * @throws LogicException When an included file has no digest or the rehydrated collection has no entity class
     * @throws DatabaseException When rehydrating the collection or reading the live columns fails
     * @throws HilosException When the batch list cannot be read or the transaction updating the digests and sizes fails
     */
    public static function apply(BackupJournalArchiveRestorePlan $plan, string $id): void
    {
        $stamp = gmdate(self::SUPERSEDED_UTC_FORMAT);
        $restored = self::assertRestoredBatches($plan->batches);
        if ($plan->rewritten !== []) {
            self::verifyRewrittenFiles($plan, $restored);
        }

        $root = $plan->archive->getPath();
        $supersededDirectory = null;
        if ($plan->setAside !== []) {
            $superseded = $root . '/' . self::SUPERSEDED_DIRECTORY;
            $supersededDirectory = $superseded . '/' . $stamp . '-' . $id;
            if (is_link($superseded) || is_link($supersededDirectory)) {
                throw new RestoreFailedException('the superseded journal archive directory is occupied by a link');
            }
            if (in_array(self::SUPERSEDED_DIRECTORY, $plan->setAside, true)) {
                self::makeRoomForSupersededDirectory($root, $superseded, $supersededDirectory);
            } else {
                FsPath::ensureDirectory($supersededDirectory);
            }
            foreach ($plan->setAside as $name) {
                if ($name === self::SUPERSEDED_DIRECTORY) {
                    continue;
                }
                $target = $supersededDirectory . '/' . $name;
                if (file_exists($target) || is_link($target)) {
                    throw new RestoreFailedException("cannot set aside journal archive entry {$name}: the destination already exists");
                }
                FsPath::move($root . '/' . $name, $target);
            }
        }
        foreach ($plan->parts as $name) {
            FsPath::delete($root . '/' . $name);
        }
        foreach ($plan->place as $name => $batch) {
            $file = $plan->rewritten[$name] ?? null;
            self::placeFile(
                $file[BackupJournalArchiveRestorePlan::PATH_KEY] ?? $plan->sourceDirectory . '/' . $name,
                $root . '/' . $name,
                $batch->month,
                $file[ChangeLogBatchFile::SHA256_KEY] ?? self::includedDigest($batch),
            );
        }
        if ($plan->rewritten !== []) {
            self::recordRewrittenFiles($plan->rewritten, $restored);
            Hilos::$db->reHydrateCollection(HilosDbContext::changeLogBatches);
        }

        Logger::info('Restore: journal archive restored', [
            'placed' => count($plan->place),
            'kept' => $plan->kept,
            'setAside' => count($plan->setAside),
            'removedParts' => count($plan->parts),
            'supersededDirectory' => $supersededDirectory,
        ]);
    }

    /**
     * Keeps the entry occupying the superseded root by publishing its staging directory as this restore's directory.
     *
     * The archive boundary holds both renames. If interrupted after the first rename, the original
     * entry is still under its own name inside the staging directory and can be recovered from there.
     *
     * @param string $root Active archive root
     * @param string $superseded Entry currently occupying the name reserved for the superseded directory
     * @param string $destination Final directory for this restore's set-aside entries
     * @throws DirectoryCreateException When the staging directory cannot be created
     * @throws FileMoveException When the original entry cannot be staged
     * @throws RestoreFailedException When publishing the staging directory fails
     */
    private static function makeRoomForSupersededDirectory(string $root, string $superseded, string $destination): void
    {
        $stagingBase = $root . '/' . self::SUPERSEDED_STAGING_DIRECTORY;
        $staging = $stagingBase;
        for ($suffix = 1; file_exists($staging) || is_link($staging); ++$suffix) {
            $staging = $stagingBase . '-' . $suffix;
        }
        FsPath::ensureDirectory($staging);
        $stagedEntry = $staging . '/' . self::SUPERSEDED_DIRECTORY;
        FsPath::move($superseded, $stagedEntry);
        try {
            if (is_link($superseded) || file_exists($destination) || is_link($destination)) {
                throw new RestoreFailedException('the superseded journal archive destination already exists');
            }
            FsPath::ensureDirectory($superseded);
            FsPath::move($staging, $destination);
        } catch (FsException | RestoreFailedException $failure) {
            throw new RestoreFailedException(
                "cannot set aside journal archive entry at {$stagedEntry}: {$failure->getMessage()}",
                0,
                $failure,
            );
        }
    }

    /**
     * @param string $workDir Unpacked copy
     * @param ?BackupJournalArchiveMeta $sidecarList List from the verified copy's sidecar
     * @param bool $allowMissingMetadata Whether a legacy copy without an internal metadata file may proceed
     * @return list<BackupJournalArchiveMetaBatch> Copy's batch list, empty for an absent list
     * @throws RestoreFailedException When the unpacked metadata is invalid JSON or the two lists differ
     * @throws BackupMetadataIncompleteException When the unpacked metadata is incomplete
     * @throws FileNotFoundException When the required unpacked metadata is missing
     * @throws FileReadException When the unpacked metadata cannot be read
     */
    private static function readCopyList(
        string $workDir,
        ?BackupJournalArchiveMeta $sidecarList,
        bool $allowMissingMetadata,
    ): array {
        $path = $workDir . '/' . BackupCreator::METADATA_FILENAME;
        if ($allowMissingMetadata && $sidecarList === null && !file_exists($path) && !is_link($path)) {
            return [];
        }

        $data = json_decode(FsPath::read($path), true);
        if (!is_array($data)) {
            throw new RestoreFailedException('the metadata inside the copy is not valid JSON');
        }
        $insideList = BackupMetadata::fromArray($data)->journalArchive;
        if ($insideList?->toArray() !== $sidecarList?->toArray()) {
            throw new RestoreFailedException("the copy's journal archive list differs between its sidecar and its archive");
        }

        return $insideList?->batches ?? [];
    }

    /**
     * @param list<BackupJournalArchiveMetaBatch> $batches Expected rows
     * @return array<string, ChangeLogBatch> Restored rows keyed by month
     * @throws RestoreFailedException When a month is missing, extra or differs from its listed state, version or digest
     * @throws LogicException When the rehydrated collection has no entity class
     * @throws DatabaseException When rehydrating the collection fails
     * @throws HilosException When the batch list cannot be read
     */
    private static function assertRestoredBatches(array $batches): array
    {
        $expected = array_column($batches, null, BackupJournalArchiveMetaBatch::month);
        $restored = [];
        Hilos::$db->reHydrateCollection(HilosDbContext::changeLogBatches);
        foreach (Hilos::$db->changeLogBatches->queryPageItems(new TableQueryDTO())[TableConstants::RESULT_KEY_ROWS] as $row) {
            $month = $row->month;
            $batch = $expected[$month] ?? null;
            if ($batch === null || $row->state !== $batch->state->value
                || $row->fileVersion !== $batch->fileVersion || $row->fileSha256 !== $batch->sha256
            ) {
                throw new RestoreFailedException("journal archive month {$month} differs between the restored journal and the copy's list");
            }
            $restored[$month] = $row;
            unset($expected[$month]);
        }
        if ($expected !== []) {
            $month = array_key_first($expected);
            throw new RestoreFailedException("journal archive month {$month} differs between the restored journal and the copy's list");
        }

        return $restored;
    }

    /**
     * @param BackupJournalArchiveRestorePlan $plan Verified source list and rewritten files
     * @param array<string, ChangeLogBatch> $restored Restored batches keyed by month
     * @throws RestoreFailedException When a rewritten batch has a different entry count than the restored journal
     * @throws DatabaseException When the journal schema or its physical columns cannot be read
     * @throws FileReadException When an output differs from the restored schema or an active file no longer matches
     */
    private static function verifyRewrittenFiles(BackupJournalArchiveRestorePlan $plan, array $restored): void
    {
        $liveColumns = ChangeLogBatchRows::forJournal()->liveColumns();
        foreach ($plan->rewritten as $name => $file) {
            $month = $file[BackupJournalArchiveRestorePlan::BATCH_KEY]->month;
            $entries = $restored[$month]->entries;
            if ($file[ChangeLogBatchFile::COUNTS_KEY][ChangeLogEntry::_table] !== $entries) {
                throw new RestoreFailedException("journal archive month {$month} has a different entry count than the restored journal");
            }
            $digest = $file[ChangeLogBatchFile::SHA256_KEY];
            ChangeLogBatchFile::verifyForDeletion($file[BackupJournalArchiveRestorePlan::PATH_KEY], $digest, $entries, $liveColumns);
            if (!isset($plan->place[$name])) {
                ChangeLogBatchFile::verifyDigest($plan->archive->getPath() . '/' . $name, $digest);
            }
        }
    }

    /**
     * Restore owns the stopped target under the archive boundary. The owner's ordinary actions
     * transition a batch between states, so only restore can reconcile these two file fields in place.
     *
     * @param array<string, RewrittenBatch> $rewritten Prepared files, all published or verified in place
     * @param array<string, ChangeLogBatch> $restored Restored batches keyed by month
     * @throws RestoreFailedException When a batch no longer matches its restored metadata
     * @throws LogicException When an included file has no digest
     * @throws HilosException When the journal transaction fails
     */
    private static function recordRewrittenFiles(array $rewritten, array $restored): void
    {
        $index = ChangeLogDatabase::CONNECTION_INDEX;
        Database::transactionStart($index);
        try {
            foreach ($rewritten as $file) {
                $batch = $file[BackupJournalArchiveRestorePlan::BATCH_KEY];
                $digest = $file[ChangeLogBatchFile::SHA256_KEY];
                $bytes = $file[ChangeLogBatchFile::BYTES_KEY];
                $affected = Database::sql(
                    'UPDATE `' . EntityChangeLogBatch::_table . '` SET `' . EntityChangeLogBatch::file_sha256 . '` = ?, `'
                    . EntityChangeLogBatch::file_bytes . '` = ? WHERE `' . EntityChangeLogBatch::month . '` = ? AND `'
                    . EntityChangeLogBatch::state . '` = ? AND `' . EntityChangeLogBatch::file_version . '` = ? AND `'
                    . EntityChangeLogBatch::file_sha256 . '` = ?',
                    [$digest, $bytes, $batch->month, ChangeLogBatchState::Archived->value, $batch->fileVersion, self::includedDigest($batch)],
                    tryReconnect: false,
                    index: $index,
                )->affectedRows();
                $row = $restored[$batch->month];
                if ($affected !== 1 && !($affected === 0 && $row->fileSha256 === $digest && $row->file_bytes === $bytes)) {
                    throw new RestoreFailedException("cannot record rewritten journal archive month {$batch->month}");
                }
            }
            Database::transactionCommit($index);
        } catch (Throwable $failure) {
            Database::transactionRollbackSilent($index);
            throw $failure;
        }
    }

    /**
     * @param string $path Entry path
     * @return bool Whether the entry is a regular file
     */
    private static function isRegularFile(string $path): bool
    {
        return !is_link($path) && is_file($path);
    }

    /**
     * @param string $path Candidate file path
     * @param string $digest Expected digest
     * @return bool Whether the file can be read and has the named digest
     */
    private static function matchesFile(string $path, string $digest): bool
    {
        try {
            ChangeLogBatchFile::verifyDigest($path, $digest);
        } catch (FileReadException) {
            return false;
        }

        return true;
    }

    /**
     * @param string $source Verified file in the private work directory
     * @param string $target Final path in the archive directory
     * @param string $month Included batch's month
     * @param string $digest Digest the published file must match
     * @throws RestoreFailedException When the file cannot be placed
     */
    private static function placeFile(string $source, string $target, string $month, string $digest): void
    {
        $part = $target . self::PART_SUFFIX;
        try {
            FsPath::copy($source, $part);
            ChangeLogBatchFile::verifyDigest($part, $digest);
            FsPath::publishExclusive($part, $target);
        } catch (FsException $failure) {
            $reason = $failure->getMessage();
            try {
                FsPath::delete($part);
            } catch (FileDeleteException $cleanup) {
                $reason .= '. ' . $cleanup->getMessage();
            }
            throw new RestoreFailedException("cannot place journal archive month {$month}: {$reason}", 0, $failure);
        }
    }

    /**
     * @param BackupJournalArchiveMetaBatch $batch Included batch
     * @return string Digest of the copy's file
     * @throws LogicException When an included file has no digest
     */
    private static function includedDigest(BackupJournalArchiveMetaBatch $batch): string
    {
        return $batch->sha256 ?? throw new LogicException("Included journal archive month {$batch->month} has no digest");
    }
}
