<?php

declare(strict_types=1);

namespace Hilos\Backup;

use Closure;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Exception\BackupDumpFailedException;
use Hilos\Backup\Exception\BackupMetadataIncompleteException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchFile;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Fs\Exception\FileNotFoundException;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Fs\FsException;
use Hilos\Fs\FsPath;

/**
 * Places the files of a full copy's archived journal batches into the copy's work directory (HIL-2393).
 *
 * One batch at a time, so the backup agent can place one per tick under a declaration and a run by
 * hand can place them all in a loop; both go through this class. The source is the exact file the
 * SQL names - {@see ChangeLogBatchFile::fileName()} of the batch's month and version in the archive
 * directory - and nothing else: the directory is never walked, so older versions, `.part` files and
 * the working data of a return stay out of the copy. A returned batch is never placed; its rows and
 * their protection are in the SQL.
 *
 * What decides is the bytes the copy carries: the file is copied first and the copy's digest is
 * compared with the one the SQL names. Before that, a source whose size is not the one the SQL names
 * is damaged and never copied. Whatever goes wrong is then judged by the source and never by
 * the destination. A source that is gone is missing, one that cannot be read or does not match the
 * SQL is damaged, and either way the copy is published without it. A source that is whole and
 * matches means the copy itself failed to write it - a failure of the attempt, which may not be
 * passed off as a broken batch. A copy that is not taken never stays in the work directory.
 */
final class BackupJournalArchivePlacer
{
    /** Subdirectory of the work directory - and so of the archive - the placed files go into. */
    public const string DIRECTORY = 'journal-archive';

    /** Mode the placed files' directory is created with, the same as the work directory's. */
    private const int DIRECTORY_MODE = 0755;

    /** Lower-bound speed of reading or writing an archive file, which may live on a network volume. */
    private const int PLACE_FLOOR_BYTES_PER_SECOND = 1_048_576;

    /** Passes over a file's bytes placing it may take: the copy, the digest of the copy, the digest of the source. */
    private const int PLACE_PASSES = 3;

    /** @var list<BackupJournalArchiveBatch> Archived batches still to place, in month order */
    private array $pending;

    /** @var array<string, ?BackupJournalArchiveOmission> Outcome of each placed batch, keyed by month */
    private array $outcomes = [];

    /** @var Closure(string, string): void Copies a source file over a target path */
    private readonly Closure $copy;

    /**
     * @param BackupJournalArchive $window Batch list fixed with the journal's SQL
     * @param string $archiveDir Absolute path of the journal's archive directory
     * @param string $workDir Absolute path of the copy's work directory
     * @param ?Closure(string, string): void $copy Copies a source file over a target path, {@see FsPath::copy()}
     *     when null; the seam a test names a failing destination through
     */
    public function __construct(
        private readonly BackupJournalArchive $window,
        private readonly string $archiveDir,
        private readonly string $workDir,
        ?Closure $copy = null,
    ) {
        $this->pending = $window->archivedBatches();
        $this->copy = $copy ?? FsPath::copy(...);
    }

    /**
     * @return ?BackupJournalArchiveBatch The batch {@see placeNext()} places next, or null once every one is placed
     */
    public function pendingBatch(): ?BackupJournalArchiveBatch
    {
        return $this->pending[0] ?? null;
    }

    /**
     * How long placing one batch may take, for the declaration of the step that places it.
     *
     * Public because the backup agent declares each step with it ({@see BackupAgent}), the way the
     * log carrier declares a carried file by its size.
     *
     * @param BackupJournalArchiveBatch $batch Batch about to be placed
     * @return float Seconds, at least one
     */
    public static function placementSeconds(BackupJournalArchiveBatch $batch): float
    {
        return max(1.0, ceil(self::PLACE_PASSES * ($batch->fileBytes ?? 0) / self::PLACE_FLOOR_BYTES_PER_SECOND));
    }

    /**
     * Places the next archived batch's file into the work directory, or records why the copy does not take it.
     *
     * @throws BackupDumpFailedException When the source is whole and matches the SQL but the copy could not
     *     write it, or could not remove a copy it does not take: a failure of the copy itself
     * @throws InvalidFormatException When the batch names no YYYY-MM month
     * @throws LogicException When every batch is already placed
     */
    public function placeNext(): void
    {
        $batch = array_shift($this->pending) ?? throw new LogicException('Every archived journal batch is already placed');
        $this->outcomes[$batch->month] = $this->place($batch);
    }

    /**
     * The batch list the copy carries, once every archived batch is placed.
     *
     * @return BackupJournalArchiveMeta The window's batches in month order, each with what the copy did with it
     * @throws LogicException When a batch is still to place
     * @throws BackupMetadataIncompleteException When the window lists a month that is not a YYYY-MM month, or the
     *     months repeat or do not ascend
     */
    public function meta(): BackupJournalArchiveMeta
    {
        if ($this->pending !== []) {
            throw new LogicException('Archived journal batches are still to place');
        }

        return BackupJournalArchiveMeta::fromWindow($this->window, $this->outcomes);
    }

    /**
     * Places one archived batch's file, or answers why the copy does not take it.
     *
     * @param BackupJournalArchiveBatch $batch Archived batch
     * @return ?BackupJournalArchiveOmission Null when the copy took the file, the reason when it did not
     * @throws BackupDumpFailedException When the copy itself failed to write or discard the file
     * @throws InvalidFormatException When the batch names no YYYY-MM month
     */
    private function place(BackupJournalArchiveBatch $batch): ?BackupJournalArchiveOmission
    {
        // An archived month whose SQL names no file or no digest has nothing to vouch for its bytes.
        $sha256 = $batch->fileSha256;
        if ($sha256 === null || $batch->fileVersion < 1) {
            return BackupJournalArchiveOmission::Damaged;
        }

        $name = ChangeLogBatchFile::fileName(ChangeLogMonth::fromString($batch->month), $batch->fileVersion);
        $source = $this->archiveDir . '/' . $name;
        // Told apart before the copy: once it fails, a source that was never there and a destination
        // that refused the bytes would read the same.
        if (!is_file($source)) {
            return BackupJournalArchiveOmission::Missing;
        }
        // Sized before the copy, which is declared by the size the SQL names: a file that grew past it
        // would outlast the declaration and lose the attempt, and a file of another size is not the one
        // the SQL vouches for in any case.
        try {
            if ($batch->fileBytes === null || FsPath::size($source) !== $batch->fileBytes) {
                return BackupJournalArchiveOmission::Damaged;
            }
        } catch (FileNotFoundException) {
            return BackupJournalArchiveOmission::Missing;
        } catch (FileReadException) {
            return BackupJournalArchiveOmission::Damaged;
        }

        $directory = $this->workDir . '/' . self::DIRECTORY;
        $target = $directory . '/' . $name;
        try {
            FsPath::ensureDirectory($directory, self::DIRECTORY_MODE);
            ($this->copy)($source, $target);
            ChangeLogBatchFile::verifyDigest($target, $sha256);

            return null;
        } catch (FsException $failure) {
            $this->discard($target);

            return $this->omissionBySource($batch->month, $source, $sha256, $failure);
        }
    }

    /**
     * Judges a placement that failed by its source, which is the one thing a copy may be refused for.
     *
     * @param string $month Month of the archived batch
     * @param string $source Absolute path of the batch's file in the archive
     * @param string $sha256 Digest the SQL names for that file
     * @param FsException $failure Why the copy or its digest failed
     * @return BackupJournalArchiveOmission Missing for a source that is gone, damaged for one that cannot be read
     *     or does not match the SQL
     * @throws BackupDumpFailedException When the source is whole and matches: the copy failed to write it
     */
    private function omissionBySource(string $month, string $source, string $sha256, FsException $failure): BackupJournalArchiveOmission
    {
        clearstatcache(true, $source);
        if (!is_file($source)) {
            return BackupJournalArchiveOmission::Missing;
        }

        try {
            ChangeLogBatchFile::verifyDigest($source, $sha256);
        } catch (FsException) {
            return BackupJournalArchiveOmission::Damaged;
        }

        throw new BackupDumpFailedException(
            "change log archive month {$month} could not be written into the copy: {$failure->getMessage()}",
            0,
            $failure,
        );
    }

    /**
     * Removes a file the copy does not take, so the archive never carries part of one.
     *
     * @param string $target Absolute path of the file in the work directory
     * @throws BackupDumpFailedException When the file stays
     */
    private function discard(string $target): void
    {
        try {
            FsPath::delete($target);
        } catch (FsException $failure) {
            throw new BackupDumpFailedException("Cannot remove a change log archive file the copy does not take: {$target}", 0, $failure);
        }
    }
}
