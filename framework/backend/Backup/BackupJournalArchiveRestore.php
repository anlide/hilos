<?php

declare(strict_types=1);

namespace Hilos\Backup;

use Hilos\Backup\Exception\BackupMetadataIncompleteException;
use Hilos\Backup\Exception\RestoreFailedException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\ChangeLog\Archive\ChangeLogArchiveBoundary;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchFile;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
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

/**
 * Reconciles the journal archive directory with a restored copy.
 *
 * The restore engine holds the archive boundary from preparation through application. The copy
 * vouches for each file before SQL import; the imported journal vouches for the batch list before
 * any active file is moved. On retry, the current directory is planned again under the same boundary.
 */
final class BackupJournalArchiveRestore
{
    private const string PART_SUFFIX = '.part';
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
     * @param bool $anonymizing Whether this restore will anonymize the imported data
     * @return BackupJournalArchiveRestorePlan Verified list and planned directory changes
     * @throws RestoreFailedException When the list, a required file or free space refuses the restore
     * @throws BackupMetadataIncompleteException When the unpacked metadata is incomplete
     * @throws InvalidFormatException When a listed file has no valid month or version
     * @throws LogicException When an included file has no digest
     * @throws DirectoryNotFoundException When the target archive directory is absent
     * @throws FileNotFoundException When required metadata or a verified file disappears
     * @throws FileReadException When metadata, the target directory or a verified file size cannot be read
     */
    public static function prepare(
        FsDirectory $archive,
        string $workDir,
        ?BackupJournalArchiveMeta $sidecarList,
        bool $anonymizing,
    ): BackupJournalArchiveRestorePlan {
        $batches = self::readCopyList($workDir, $sidecarList, allowMissingMetadata: false);
        $sourceDirectory = $workDir . '/' . BackupJournalArchivePlacer::DIRECTORY;
        $place = [];
        foreach ($batches as $batch) {
            if ($batch->fileStatus !== BackupJournalArchiveFileStatus::Included) {
                continue;
            }
            if ($anonymizing) {
                throw new RestoreFailedException(
                    "an anonymized restore cannot carry journal archive files yet: month {$batch->month} is in the copy",
                );
            }
            $name = ChangeLogBatchFile::fileName(ChangeLogMonth::fromString($batch->month), $batch->fileVersion);
            $source = $sourceDirectory . '/' . $name;
            if (!self::isRegularFile($source)) {
                throw new RestoreFailedException("journal archive month {$batch->month} is missing from the copy");
            }
            if (!self::matchesFile($source, $batch)) {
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
                if (isset($place[$name]) && self::matchesFile($path, $place[$name])) {
                    unset($place[$name]);
                    ++$kept;
                    continue;
                }
            }
            $setAside[] = $name;
        }

        $needed = 0;
        foreach (array_keys($place) as $name) {
            $needed += FsPath::size($sourceDirectory . '/' . $name);
        }
        $free = FsPath::freeSpace($root);
        if ($free < $needed) {
            throw new RestoreFailedException(
                "the change log archive has {$free} bytes free, {$needed} needed to place the copy's journal archive",
            );
        }

        return new BackupJournalArchiveRestorePlan($archive, $sourceDirectory, $batches, $place, $setAside, $parts, $kept);
    }

    /**
     * @param BackupJournalArchiveRestorePlan $plan Archive reconciliation prepared under the same boundary
     * @param string $id Restored backup id
     * @throws RestoreFailedException When the restored journal differs or a file cannot be moved or placed
     * @throws DirectoryCreateException When a superseded directory cannot be created
     * @throws FileDeleteException When a stale temporary file cannot be removed
     * @throws FileMoveException When an active entry cannot be moved to superseded
     * @throws LogicException When an included file has no digest or the rehydrated collection has no entity class
     * @throws DatabaseException When rehydrating the collection fails
     * @throws HilosException When the batch list cannot be read
     */
    public static function apply(BackupJournalArchiveRestorePlan $plan, string $id): void
    {
        $stamp = gmdate(self::SUPERSEDED_UTC_FORMAT);
        self::assertRestoredBatches($plan->batches);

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
            self::placeFile($plan->sourceDirectory . '/' . $name, $root . '/' . $name, $batch);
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
     * @throws RestoreFailedException When a month is missing, extra or differs from its listed state, version or digest
     * @throws LogicException When the rehydrated collection has no entity class
     * @throws DatabaseException When rehydrating the collection fails
     * @throws HilosException When the batch list cannot be read
     */
    private static function assertRestoredBatches(array $batches): void
    {
        $expected = array_column($batches, null, BackupJournalArchiveMetaBatch::month);
        Hilos::$db->reHydrateCollection(HilosDbContext::changeLogBatches);
        foreach (Hilos::$db->changeLogBatches->queryPageItems(new TableQueryDTO())[TableConstants::RESULT_KEY_ROWS] as $row) {
            $month = $row->month;
            $batch = $expected[$month] ?? null;
            if ($batch === null || $row->state !== $batch->state->value
                || $row->fileVersion !== $batch->fileVersion || $row->fileSha256 !== $batch->sha256
            ) {
                throw new RestoreFailedException("journal archive month {$month} differs between the restored journal and the copy's list");
            }
            unset($expected[$month]);
        }
        if ($expected !== []) {
            $month = array_key_first($expected);
            throw new RestoreFailedException("journal archive month {$month} differs between the restored journal and the copy's list");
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
     * @param BackupJournalArchiveMetaBatch $batch Included batch whose digest vouches for the file
     * @return bool Whether the file can be read and has the named digest
     * @throws LogicException When an included file has no digest
     */
    private static function matchesFile(string $path, BackupJournalArchiveMetaBatch $batch): bool
    {
        try {
            ChangeLogBatchFile::verifyDigest($path, self::includedDigest($batch));
        } catch (FileReadException) {
            return false;
        }

        return true;
    }

    /**
     * @param string $source Verified file in the unpacked copy
     * @param string $target Final path in the archive directory
     * @param BackupJournalArchiveMetaBatch $batch Included batch being placed
     * @throws RestoreFailedException When the file cannot be placed
     * @throws LogicException When an included file has no digest
     */
    private static function placeFile(string $source, string $target, BackupJournalArchiveMetaBatch $batch): void
    {
        $digest = self::includedDigest($batch);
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
            throw new RestoreFailedException("cannot place journal archive month {$batch->month}: {$reason}", 0, $failure);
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
