<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

use Closure;
use Generator;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\TruthSource\DbWriteGuard;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseNames;
use Hilos\Database\ChangeLog\ChangeLogPartitions;
use Hilos\Database\Entity\Item\ChangeLogChange;
use Hilos\Database\Entity\Item\ChangeLogEntry;
use Hilos\Database\Entity\Item\ChangeLogReceipt;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\Exception\DirectoryNotFoundException;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Fs\FsDirectory;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use Hilos\WiringRefusal;
use Throwable;

/**
 * Publishes one checked journal archive before removing any of its rows.
 *
 * @phpstan-import-type FileRow from ChangeLogBatchRows
 * @phpstan-type DeleteKey array{string, int|string, int|string}
 */
final class ChangeLogBatchTransfer
{
    /** Bounds buffered SQL rows and keys sent in one deletion transaction. */
    public const int PORTION_ROWS = 5000;

    /** Watchdog budget for one archive or return portion. */
    public const int PORTION_SECONDS = 120;

    /**
     * @param ?Closure(string, int, Closure): mixed $longOperation Synchronous watchdog executor, or null for direct calls
     * @param int $portionRows Maximum rows per portion
     * @throws InvalidArgumentException When the portion size is outside the supported bound
     */
    public function __construct(private readonly ?Closure $longOperation = null, private readonly int $portionRows = self::PORTION_ROWS)
    {
        if ($portionRows < 1 || $portionRows > self::PORTION_ROWS) {
            throw new InvalidArgumentException('Invalid change log archive portion size');
        }
    }

    /**
     * Move the month inside the archive boundary, from its first state read to its last state write.
     *
     * A boundary held by another process - a full backup taking the journal's SQL - is answered with
     * {@see ChangeLogArchiveBusy::BoundaryHeld}: the transfer did not start, the month keeps its state,
     * and the caller tries again later instead of counting the month as failed.
     *
     * @param ChangeLogMonth $month Named UTC month to move
     * @return ChangeLogBatch|ChangeLogArchiveBusy|null Archived batch, the held boundary, or null for an empty month
     * @throws ValidationException When the month cannot be transferred in its current state
     * @throws HilosException When authorization, persistence, file handling or the archive boundary fails
     * @throws Throwable Whatever the portion executor raises
     */
    public function transfer(ChangeLogMonth $month): ChangeLogBatch|ChangeLogArchiveBusy|null
    {
        $now = TimeHelper::nowMs();
        if (!$month->isBefore(ChangeLogMonth::current($now))) {
            throw new ValidationException('Only a past month can move to the archive');
        }

        return ChangeLogArchiveBoundary::tryHold(fn (): ?ChangeLogBatch => $this->transferHeld($month, $now));
    }

    /**
     * @param ?Closure(FileReadException, string): void $onFileFailure Observer for a batch whose file could not be read, and its month
     * @param ?Closure(string, Throwable): void $onBatchFailure Nightly observer that lets recovery continue after a batch fails
     * @return list<string> Interrupted months completed during this call; a month behind a held boundary is not one
     * @throws HilosException When the list cannot be read or a batch fails without an observer
     * @throws Throwable When wiring is refused or an executor or observer failure propagates
     */
    public function resumeInterrupted(?Closure $onFileFailure = null, ?Closure $onBatchFailure = null): array
    {
        $read = $this->executor('archive change log: list interrupted months');
        $months = $read(static fn (): array => Hilos::$db->changeLogBatches->interruptedMonths());
        $completed = [];
        foreach ($months as $key) {
            try {
                if ($this->transfer(ChangeLogMonth::fromString($key)) instanceof ChangeLogBatch) {
                    $completed[] = $key;
                }
            } catch (WiringRefusal $refusal) {
                throw $refusal;
            } catch (Throwable $failure) {
                if ($onBatchFailure !== null) {
                    $onBatchFailure($key, $failure);
                    continue;
                }
                if ($failure instanceof FileReadException) {
                    if ($onFileFailure === null) {
                        Logger::error($failure->getMessage());
                    } else {
                        $onFileFailure($failure, $key);
                    }
                    continue;
                }
                if ($failure instanceof HilosException) {
                    throw new HilosException("Month {$key}: {$failure->getMessage()}", previous: $failure);
                }
                throw $failure;
            }
        }
        return $completed;
    }

    /**
     * @param ChangeLogMonth $month Named past UTC month to move
     * @param int $now Write moment in epoch milliseconds
     * @return ?ChangeLogBatch Archived batch, or null for an empty month
     * @throws ValidationException When the month cannot be transferred in its current state
     * @throws HilosException When authorization, persistence or file handling fails
     * @throws Throwable Whatever the portion executor raises
     */
    private function transferHeld(ChangeLogMonth $month, int $now): ?ChangeLogBatch
    {
        $key = $month->toString();
        $write = $this->executor("archive change log {$key}: write");
        $batch = $write(static fn (): ?ChangeLogBatch => Hilos::$db->changeLogBatches->readForTransfer($key));
        if ($batch?->state === ChangeLogBatchState::Archived->value) {
            return $batch;
        }
        if ($batch?->state === ChangeLogBatchState::Transferring->value) {
            return $this->finishTransfer($month, $batch, ChangeLogBatchRows::forJournal(), verifyColumns: true);
        }
        if ($batch?->state === ChangeLogBatchState::Returning->value) {
            throw new ValidationException("Month {$key} is being returned");
        }
        if ($batch?->protected_from_night) {
            throw new ValidationException("Month {$key} was returned and stays in the database until it is sent back");
        }

        return $this->publishAndTransfer($month, $batch, $now, $write);
    }

    /**
     * @param ChangeLogMonth $month Month being moved
     * @param ?ChangeLogBatch $previous Returned batch, or null for a first transfer
     * @param int $now Write moment in epoch milliseconds
     * @param Closure(Closure): mixed $write Executor for write phases
     * @return ?ChangeLogBatch Archived batch, or null when the snapshot selected no rows
     * @throws HilosException When authorization, file handling or persistence fails
     * @throws Throwable Whatever the portion executor raises
     */
    private function publishAndTransfer(ChangeLogMonth $month, ?ChangeLogBatch $previous, int $now, Closure $write): ?ChangeLogBatch
    {
        $version = ($previous?->fileVersion ?? 0) + 1;
        $archive = $this->directory();
        $filename = ChangeLogBatchFile::fileName($month, $version);
        $path = $archive[$filename]->getPath();
        $part = $archive[$filename . '.part'];
        $partPath = $part->getPath();
        $rows = ChangeLogBatchRows::forJournal();

        // The owner has no batch metadata for this exact version. Either name can be left by an interrupted write.
        $write(static function () use ($previous, $archive, $part, $path): void {
            DbWriteGuard::guardCollectionWrite(
                HilosDbContext::changeLogBatches,
                $previous === null ? TruthSourceOperation::Add : TruthSourceOperation::Update,
            );
            $archive->ensureDirectory();
            $part->unlink();
            FsPath::delete($path);
        });

        $openReceipts = [];
        $payloadBytes = array_fill_keys(ChangeLogPartitions::TABLES, 0);
        try {
            $counts = Database::readSnapshot(
                DatabaseNames::CHANGE_LOG,
                function () use ($partPath, $month, $version, $now, $rows, &$openReceipts, &$payloadBytes, $write): ?array {
                    $selected = $this->snapshotRows($rows, $month, $openReceipts, $payloadBytes);
                    if (!$write($selected->valid(...))) {
                        return null;
                    }

                    return ChangeLogBatchFile::write(
                        $partPath,
                        ['month' => $month->toString(), 'fileVersion' => $version, 'writtenAt' => $now],
                        $selected,
                        $write,
                        $this->portionRows,
                    );
                },
                $write,
            );
            if ($counts === null) {
                return null;
            }

            $columns = $write($rows->liveColumns(...));
            $sha256 = ChangeLogBatchFile::verifyAndDigest($partPath, $counts, $columns, $write, $this->portionRows);
            $weight = $write(static fn (): int => $rows->measure($counts, $payloadBytes));
            $fileBytes = $write(static function () use ($partPath, $path): int {
                FsPath::publishExclusive($partPath, $path);
                return FsPath::size($path);
            });
        } catch (Throwable $failure) {
            try {
                $write(static fn () => $part->unlink());
            } catch (Throwable $cleanupFailure) {
                Logger::error("Cannot clean up archive part for {$month->toString()}: {$cleanupFailure->getMessage()}");
            }
            throw $failure;
        }

        $entries = $counts[ChangeLogEntry::_table];
        $batch = $write(static function () use ($previous, $month, $version, $sha256, $fileBytes, $entries, $weight, $openReceipts): ChangeLogBatch {
            sort($openReceipts);
            if ($previous === null) {
                return Hilos::$db->changeLogBatches->actions->startTransfer(
                    $month, $version, $sha256, $fileBytes, $entries, $weight, $openReceipts,
                );
            }
            $previous->actions->restartTransfer($version, $sha256, $fileBytes, $entries, $weight, $openReceipts);
            return $previous;
        });

        return $this->finishTransfer($month, $batch, $rows, verifyColumns: false);
    }

    /**
     * @param ChangeLogBatchRows $rows Physical journal reader
     * @param ChangeLogMonth $month Selected month
     * @param list<int> $openReceipts Destination for receipt ids captured in this snapshot
     * @param array<string, int> $payloadBytes Destination for raw byte counts by table
     * @return Generator<int, FileRow> Ordered rows, counted at the point the writer consumes them
     * @throws HilosException When a journal table or the archive receipt map cannot be read
     * @throws FileWriteException When a held receipt number does not fit the batch metadata's integer contract
     */
    private function snapshotRows(ChangeLogBatchRows $rows, ChangeLogMonth $month, array &$openReceipts, array &$payloadBytes): Generator
    {
        $archived = array_keys(Hilos::$db->changeLogBatches->openReceiptMonths());
        foreach ($rows->operations($month, $archived, $this->portionRows) as $item) {
            $table = $item[ChangeLogBatchFile::TABLE_KEY];
            $row = $item[ChangeLogBatchFile::ROW_KEY];
            if ($table === ChangeLogReceipt::_table && $row[ChangeLogReceipt::open_handovers] > 0) {
                $id = (int)$row[ChangeLogReceipt::id];
                if ((string)$id !== (string)$row[ChangeLogReceipt::id]) {
                    throw new FileWriteException("Open change log receipt {$row[ChangeLogReceipt::id]} exceeds the batch metadata integer range");
                }
                $openReceipts[] = $id;
            }
            foreach ($row as $value) {
                $payloadBytes[$table] += strlen((string)$value);
            }
            yield $item;
        }
    }

    /**
     * @param ChangeLogMonth $month Batch month
     * @param ChangeLogBatch $batch Persisted transferring batch
     * @param ChangeLogBatchRows $rows Physical journal reader and writer
     * @param bool $verifyColumns Whether the file needs a full verification on this invocation
     * @return ChangeLogBatch Batch after the last deletion transaction commits
     * @throws FileReadException When the published file cannot be verified or read
     * @throws HilosException When persistence or authorization fails
     * @throws Throwable Whatever the portion executor raises
     */
    private function finishTransfer(ChangeLogMonth $month, ChangeLogBatch $batch, ChangeLogBatchRows $rows, bool $verifyColumns): ChangeLogBatch
    {
        $key = $month->toString();
        $delete = $this->executor("archive change log {$key}: delete");
        try {
            if ($batch->fileVersion < 1 || $batch->fileSha256 === null) {
                throw new FileReadException('Missing archive file metadata');
            }
            $path = $this->directory()[ChangeLogBatchFile::fileName($month, $batch->fileVersion)]->getPath();
            if ($verifyColumns) {
                ChangeLogBatchFile::verifyForDeletion(
                    $path, $batch->fileSha256, $batch->entries, $delete($rows->liveColumns(...)), $delete, $this->portionRows,
                );
            } else {
                ChangeLogBatchFile::verifyDigest($path, $batch->fileSha256, $delete);
            }

            $this->deleteRows($rows, $path, $delete);
        } catch (FileReadException $failure) {
            throw new FileReadException("Cannot finish change log archive for {$key}: {$failure->getMessage()}", previous: $failure);
        }

        $delete(static fn () => $batch->actions->markArchived());
        return $batch;
    }

    /**
     * @param ChangeLogBatchRows $rows Physical journal writer
     * @param string $path Verified immutable file
     * @param Closure(Closure): mixed $delete Executor for file read and deletion portions
     * @throws HilosException When reading, authorization or deletion fails
     * @throws Throwable Whatever the portion executor raises
     */
    private function deleteRows(ChangeLogBatchRows $rows, string $path, Closure $delete): void
    {
        $remove = static function (array $portion) use ($rows, $delete): void {
            $keys = [];
            foreach ($portion as [$table, $id, $createdAt]) {
                $keys[$table][] = [$id, $createdAt];
            }
            $delete(static fn () => $rows->delete($keys));
        };

        $pending = [];
        $operation = [];
        $append = function (array $key) use (&$operation, &$pending, $remove): void {
            $operation[] = $key;
            if (count($operation) === $this->portionRows) {
                $this->queueDeletion($pending, $operation, $remove);
                $operation = [];
            }
        };

        // Hold ancestors until their children have been queued, including across large operations.
        $receipt = null;
        $entry = null;
        $change = null;
        foreach (ChangeLogBatchFile::streamPortions($this->fileKeys($path), $this->portionRows, $delete) as $portion) {
            foreach ($portion as [$table, $id, $createdAt, $receiptId]) {
                $key = [$table, $id, $createdAt];
                if ($table === ChangeLogReceipt::_table || $table === ChangeLogEntry::_table) {
                    if ($change !== null) {
                        $append($change);
                    }
                    if ($entry !== null) {
                        $append($entry);
                    }
                    $change = $entry = null;
                    if ($table === ChangeLogReceipt::_table || $receipt === null || (string)$receiptId !== (string)$receipt[1]) {
                        if ($receipt !== null) {
                            $append($receipt);
                        }
                        $this->queueDeletion($pending, $operation, $remove);
                        $operation = [];
                        $receipt = null;
                    }
                    if ($table === ChangeLogReceipt::_table) {
                        $receipt = $key;
                    } else {
                        $entry = $key;
                    }
                } elseif ($table === ChangeLogChange::_table) {
                    if ($change !== null) {
                        $append($change);
                    }
                    $change = $key;
                } else {
                    $append($key);
                }
            }
        }

        foreach ([$change, $entry, $receipt] as $key) {
            if ($key !== null) {
                $append($key);
            }
        }
        $this->queueDeletion($pending, $operation, $remove);
        if ($pending !== []) {
            $remove($pending);
        }
    }

    /**
     * @param string $path Tested immutable file in receipt and entry order
     * @return Generator<int, array{string, int|string, int|string, int|string|null}> Physical keys and the receipt number carried by an entry
     * @throws FileReadException When reading the published file fails
     */
    private function fileKeys(string $path): Generator
    {
        foreach (ChangeLogBatchFile::read($path) as $item) {
            $table = $item[ChangeLogBatchFile::TABLE_KEY];
            $row = $item[ChangeLogBatchFile::ROW_KEY];
            yield [
                $table,
                $row[ChangeLogEntry::id],
                $row[ChangeLogEntry::created_at],
                $row[ChangeLogEntry::receipt_id] ?? null,
            ];
        }
    }

    /**
     * @param list<DeleteKey> $pending Complete operations waiting to commit
     * @param list<DeleteKey> $operation Complete operation or one full portion of a larger operation
     * @param Closure(list<DeleteKey>): void $remove Commits a single deletion portion
     */
    private function queueDeletion(array &$pending, array $operation, Closure $remove): void
    {
        if (count($pending) + count($operation) > $this->portionRows) {
            $remove($pending);
            $pending = [];
        }
        array_push($pending, ...$operation);
        if (count($pending) === $this->portionRows) {
            $remove($pending);
            $pending = [];
        }
    }

    /**
     * @param string $label Watchdog description for the work
     * @return Closure(Closure): mixed Synchronous phase executor
     */
    private function executor(string $label): Closure
    {
        return $this->longOperation === null
            ? static fn (Closure $work): mixed => $work()
            : fn (Closure $work): mixed => ($this->longOperation)($label, self::PORTION_SECONDS, $work);
    }

    /**
     * @return FsDirectory Registered cluster archive directory
     * @throws DirectoryNotFoundException When the archive directory is not configured
     */
    private function directory(): FsDirectory
    {
        return Hilos::$fs?->getDirectory(FsContext::CHANGE_LOG_ARCHIVE)
            ?? throw new DirectoryNotFoundException('Change log archive directory is not configured');
    }
}
