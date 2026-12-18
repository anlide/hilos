<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

use Closure;
use Generator;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\TruthSource\DbWriteGuard;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\ChangeLog\ChangeLogForgetCommandData;
use Hilos\Database\ChangeLog\ChangeLogPartitions;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\ChangeLogEntry;
use Hilos\Environment\NonProductionGate;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\Exception\DirectoryNotFoundException;
use Hilos\Fs\Exception\FileDeleteException;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Utils\Helpers\TimeHelper;
use Throwable;

/**
 * Removes one test month from the journal, archive directory and batch collection.
 * Unpublished return chunks are cleaned up when returning the same month and on archive owner startup.
 *
 * @phpstan-import-type FileRow from ChangeLogBatchRows
 * @phpstan-type DeleteKey array{string, int|string, int|string}
 */
final class ChangeLogBatchForget
{
    /** Refusal of a forget that did not start because another process holds the archive boundary. */
    public const string BOUNDARY_HELD_REFUSAL = 'Change log archive boundary is held; try again';

    /** @param ?Closure(string, int, Closure): mixed $longOperation Synchronous watchdog executor, or null for direct calls */
    public function __construct(private readonly ?Closure $longOperation = null)
    {
    }

    /**
     * Keeps the batch until the journal rows and files are gone, so a retry still has the open receipt ids.
     *
     * The rows, files and batch go inside the archive boundary, from the first batch read to the
     * last removal, like every other change of a batch's state. A boundary held by another process
     * - a full backup taking the journal's SQL - refuses the call before anything is read or
     * removed, and the caller asks again.
     *
     * @param ChangeLogMonth $month UTC month to forget
     * @return array{entries: int, files: int, batch: bool} Rows and files removed by this call, and whether a batch was removed
     * @throws ValidationException When forgetting is disabled, the month is not in the past, or another process holds the archive boundary
     * @throws InvalidFormatException When the current month cannot be represented
     * @throws HilosException When authorization, persistence, file handling or the archive boundary fails
     * @throws Throwable Any other failure while executing a portion
     */
    public function forget(ChangeLogMonth $month): array
    {
        if (!NonProductionGate::admitted()) {
            throw new ValidationException('Change log forgetting is test-only');
        }

        if (!$month->isBefore(ChangeLogMonth::current(TimeHelper::nowMs()))) {
            throw new ValidationException("Only a past month can be forgotten: {$month->toString()}");
        }

        DbWriteGuard::guardCollectionWrite(HilosDbContext::changeLogBatches, TruthSourceOperation::Remove);

        $forgotten = ChangeLogArchiveBoundary::tryHold(fn (): array => $this->forgetHeld($month));
        if ($forgotten === ChangeLogArchiveBusy::BoundaryHeld) {
            throw new ValidationException(self::BOUNDARY_HELD_REFUSAL);
        }

        return $forgotten;
    }

    /**
     * @param ChangeLogMonth $month Past UTC month to forget, inside the archive boundary
     * @return array{entries: int, files: int, batch: bool} Rows and files removed by this call, and whether a batch was removed
     * @throws HilosException When persistence or file handling fails
     * @throws Throwable Any other failure while executing a portion
     */
    private function forgetHeld(ChangeLogMonth $month): array
    {
        $key = $month->toString();
        $within = $this->executor("forget change log {$key}: read batch");
        [$batch, $archivedOpenReceipts] = $within(static fn (): array => [
            Hilos::$db->changeLogBatches->readForTransfer($key),
            array_keys(Hilos::$db->changeLogBatches->openReceiptMonths()),
        ]);
        $entries = $this->forgetRows($month, $archivedOpenReceipts);
        $within = $this->executor("forget change log {$key}: remove files");
        $files = $within(fn (): int => $this->forgetFiles($month));
        if ($batch !== null) {
            $within = $this->executor("forget change log {$key}: remove batch");
            $within(static fn () => $batch->actions->forgetForTest());
        }

        return [
            ChangeLogForgetCommandData::entries => $entries,
            ChangeLogForgetCommandData::files => $files,
            ChangeLogForgetCommandData::batch => $batch !== null,
        ];
    }

    /**
     * @param ChangeLogMonth $month UTC month to forget
     * @param list<int> $archivedOpenReceipts Open receipt ids recorded across the archive
     * @return int Number of live journal entries removed
     * @throws HilosException When the journal cannot be read or changed
     * @throws Throwable Any other failure during a portion
     */
    private function forgetRows(ChangeLogMonth $month, array $archivedOpenReceipts): int
    {
        $rows = ChangeLogBatchRows::forJournal();
        // The journal connection commits each deletion while the primary connection advances the scan.
        $selected = $rows->operations($month, $archivedOpenReceipts, ChangeLogBatchTransfer::PORTION_ROWS);
        $read = $this->executor("forget change log {$month->toString()}: read rows");
        $delete = $this->executor("forget change log {$month->toString()}: delete rows");
        $entries = 0;
        foreach (ChangeLogBatchFile::streamPortions(self::deletionKeys($selected), ChangeLogBatchTransfer::PORTION_ROWS, $read) as $portion) {
            $keys = [];
            foreach ($portion as [$table, $id, $createdAt]) {
                $keys[$table][] = [$id, $createdAt];
            }
            $deleted = $delete(static fn (): array => $rows->delete($keys));
            $entries += $deleted[ChangeLogEntry::_table] ?? 0;
        }

        return $entries;
    }

    /**
     * Holds at most one ancestor per table so any committed portion leaves the remaining rows reachable.
     *
     * @param Generator<int, FileRow> $selected Rows in parent-first order
     * @return Generator<int, DeleteKey> Exact keys in child-first order
     * @throws DatabaseException When the input stream cannot read the journal
     */
    private static function deletionKeys(Generator $selected): Generator
    {
        $tableDepths = array_flip(ChangeLogPartitions::TABLES);
        $pending = [];
        foreach ($selected as $record) {
            $table = $record[ChangeLogBatchFile::TABLE_KEY];
            $depth = $tableDepths[$table];
            while ($pending !== [] && array_key_last($pending) >= $depth) {
                yield array_pop($pending);
            }
            $row = $record[ChangeLogBatchFile::ROW_KEY];
            $pending[$depth] = [$table, $row[ChangeLogEntry::id], $row[ChangeLogEntry::created_at]];
        }
        while ($pending !== []) {
            yield array_pop($pending);
        }
    }

    /**
     * @param ChangeLogMonth $month UTC month to forget
     * @return int Number of that month's published versions and temporary files removed
     * @throws DirectoryNotFoundException When the archive directory is absent
     * @throws FileReadException When its entries cannot be listed
     * @throws FileDeleteException When a selected file cannot be removed
     */
    private function forgetFiles(ChangeLogMonth $month): int
    {
        $archive = Hilos::$fs?->getDirectory(FsContext::CHANGE_LOG_ARCHIVE)
            ?? throw new DirectoryNotFoundException('Change log archive directory is not configured');
        $pattern = '/\A' . $month->toString() . '\.v[1-9][0-9]*\.jsonl\.gz(?:\.part)?\z/';
        $files = 0;
        foreach ($archive->entries() as $name) {
            if (preg_match($pattern, $name) !== 1) {
                continue;
            }
            $file = $archive[$name];
            if ($file->exists()) {
                $file->unlink();
                ++$files;
            }
        }

        return $files;
    }

    /**
     * @param string $label Watchdog description for the work
     * @return Closure(Closure): mixed Synchronous phase executor
     */
    private function executor(string $label): Closure
    {
        return $this->longOperation === null
            ? static fn (Closure $work): mixed => $work()
            : fn (Closure $work): mixed => ($this->longOperation)($label, ChangeLogBatchTransfer::PORTION_SECONDS, $work);
    }
}
