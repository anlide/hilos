<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

use Closure;
use Hilos\Core\Exception\ValidationException;
use Hilos\Database\ChangeLog\ChangeLogPartitions;
use Hilos\Database\DatabaseException;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\Exception\DirectoryNotFoundException;
use Hilos\Fs\Exception\FilePermissionException;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Utils\Logger;
use InvalidArgumentException;
use Throwable;

/**
 * Returns an archive file under the batch owner's claim, with a durable key list before the first insert.
 *
 * @phpstan-import-type FileRow from ChangeLogBatchReturnChunk
 */
final class ChangeLogBatchReturn
{
    /**
     * @param ?Closure(string, int, Closure): mixed $longOperation Synchronous watchdog executor, or null for direct calls
     * @param int $portionRows Maximum rows per new candidate portion
     * @throws InvalidArgumentException When the portion size is outside the supported bound
     */
    public function __construct(
        private readonly ?Closure $longOperation = null,
        private readonly int $portionRows = ChangeLogBatchTransfer::PORTION_ROWS,
    ) {
        if ($portionRows < 1 || $portionRows > ChangeLogBatchTransfer::PORTION_ROWS) {
            throw new InvalidArgumentException('Invalid change log return portion size');
        }
    }

    /**
     * @param string $key Requested UTC archive month
     * @param ?ChangeLogBatch $batch Current batch for the requested month
     * @param list<string> $transferring Months moving to the archive
     * @param list<string> $returning Months moving back to the database
     * @return ?string Public refusal, or null when the request can be accepted
     */
    public static function requestRefusal(string $key, ?ChangeLogBatch $batch, array $transferring, array $returning): ?string
    {
        $refusal = match ($batch?->state) {
            null => "Month {$key} is not in the archive",
            ChangeLogBatchState::Transferring->value => "Month {$key} is moving to the archive",
            ChangeLogBatchState::Returning->value => "Month {$key} is already returning to the database",
            ChangeLogBatchState::Returned->value => "Month {$key} is already in the database",
            default => null,
        };
        if ($refusal !== null) {
            return $refusal;
        }

        $other = $transferring[0] ?? $returning[0] ?? null;
        return $other === null ? null : "Month {$other} is still on its way: return another month when it is done";
    }

    /**
     * @param string $key Requested UTC archive month
     * @param ?ChangeLogBatch $batch Current batch for the requested month
     * @return ?string Public refusal, or null when the request can be accepted
     */
    public static function sendBackRefusal(string $key, ?ChangeLogBatch $batch): ?string
    {
        return match ($batch?->state) {
            null => "Month {$key} is not in the archive",
            ChangeLogBatchState::Transferring->value => "Month {$key} is moving to the archive",
            ChangeLogBatchState::Archived->value => "Month {$key} is already in the archive",
            ChangeLogBatchState::Returning->value => "Month {$key} is returning to the database: send it back when it is returned",
            ChangeLogBatchState::Returned->value => $batch->protected_from_night ? null : "Month {$key} has already been sent back",
        };
    }

    /**
     * Record the request inside the archive boundary before any file verification.
     *
     * @param ChangeLogMonth $month Archive month to return to the database
     * @return ChangeLogBatch|ChangeLogArchiveBusy Accepted batch awaiting verification, or the held boundary
     * @throws ValidationException When the batch or another moving month prevents acceptance
     * @throws HilosException When authorization, persistence or the archive boundary fails
     * @throws Throwable Any other executor failure
     */
    public function request(ChangeLogMonth $month): ChangeLogBatch|ChangeLogArchiveBusy
    {
        $key = $month->toString();
        $verify = $this->executor("return change log {$key}: verify");
        return ChangeLogArchiveBoundary::tryHold(static fn (): ChangeLogBatch => $verify(static function () use ($key): ChangeLogBatch {
            return self::acceptRequest(
                $key,
                Hilos::$db->changeLogBatches->readForTransfer($key),
                Hilos::$db->changeLogBatches->interruptedMonths(),
                Hilos::$db->changeLogBatches->interruptedReturnMonths(),
            );
        }));
    }

    /**
     * Return the month inside the archive boundary, from its first state read to its last state write.
     *
     * A boundary held by another process is answered with {@see ChangeLogArchiveBusy::BoundaryHeld}:
     * the return did not start, the month keeps its state, and the caller tries again later.
     *
     * @param ChangeLogMonth $month Archive month to return to the database
     * @param ?Closure(HilosException): void $onFailure Observer for internal diagnostics, or null to log them directly
     * @return ChangeLogBatch|ChangeLogArchiveBusy Returned batch with night protection, or the held boundary
     * @throws ValidationException When the month cannot be returned
     * @throws HilosException When authorization, persistence, archive configuration or the archive boundary fails
     * @throws Throwable Any other executor or observer failure
     */
    public function returnMonth(ChangeLogMonth $month, ?Closure $onFailure = null): ChangeLogBatch|ChangeLogArchiveBusy
    {
        return $this->returnWithReporter($month, $onFailure ?? self::logFailure(...));
    }

    /**
     * Continue a persisted request, checking its state inside the same archive boundary as the return.
     *
     * @param ChangeLogMonth $month Archive month scheduled for return
     * @param Closure(HilosException): void $report Destination for internal diagnostics
     * @return ChangeLogBatch|ChangeLogArchiveBusy|null Returned batch, held boundary, or null if the request has already settled
     * @throws HilosException When the batch cannot be read or returned, or the boundary fails
     * @throws Throwable Any other executor or observer failure
     */
    public function continueRequestedMonth(ChangeLogMonth $month, Closure $report): ChangeLogBatch|ChangeLogArchiveBusy|null
    {
        $key = $month->toString();
        $verify = $this->executor("return change log {$key}: verify");
        return ChangeLogArchiveBoundary::tryHold(function () use ($month, $key, $verify, $report): ?ChangeLogBatch {
            $batch = $verify(static fn (): ?ChangeLogBatch => Hilos::$db->changeLogBatches->readForTransfer($key));
            if ($batch?->state !== ChangeLogBatchState::Returning->value) {
                return null;
            }

            return $this->replayHeld($month, $batch, $verify, $report);
        });
    }

    /**
     * Lift the month's night protection inside the archive boundary.
     *
     * A boundary held by another process is answered with {@see ChangeLogArchiveBusy::BoundaryHeld}:
     * the protection stays, and the caller tries again later.
     *
     * @param ChangeLogMonth $month Returned month to make eligible for nightly transfer
     * @return ChangeLogBatch|ChangeLogArchiveBusy Returned batch with night protection lifted, or the held boundary
     * @throws ValidationException When the month is not returned
     * @throws HilosException When authorization, persistence or the archive boundary fails
     * @throws Throwable Any other executor failure
     */
    public function sendBack(ChangeLogMonth $month): ChangeLogBatch|ChangeLogArchiveBusy
    {
        $key = $month->toString();
        $verify = $this->executor("return change log {$key}: verify");
        return ChangeLogArchiveBoundary::tryHold(static fn (): ChangeLogBatch => $verify(static function () use ($key): ChangeLogBatch {
            $batch = Hilos::$db->changeLogBatches->readForTransfer($key);
            if ($batch === null) {
                throw new ValidationException('Only a returned month can be sent back');
            }
            $batch->actions->sendBack();
            return $batch;
        }));
    }

    /**
     * @param ?Closure(HilosException): void $onFailure Observer for cleanup and individual months that could not be completed
     * @return list<string> Interrupted months completed during this call; a month behind a held boundary is not one
     * @throws HilosException When the interrupted months cannot be listed
     * @throws Throwable Any other executor or observer failure
     */
    public function resumeInterrupted(?Closure $onFailure = null): array
    {
        $report = $onFailure ?? self::logFailure(...);
        $verify = $this->executor('return change log: verify');
        try {
            ChangeLogBatchReturnManifest::cleanupUnpublished(
                $verify,
                static fn (string $month, int $version, DatabaseException $failure) => $report(
                    self::diagnostic("Cannot clean up change log return portions for {$month} version {$version}", $failure),
                ),
            );
        } catch (HilosException $failure) {
            $report(self::diagnostic('Cannot clean up unpublished change log return portions', $failure));
        }

        $months = $verify(static fn (): array => Hilos::$db->changeLogBatches->interruptedReturnMonths());
        $completed = [];
        foreach ($months as $key) {
            try {
                $result = $this->returnWithReporter(ChangeLogMonth::fromString($key), $report);
                if ($result === ChangeLogArchiveBusy::BoundaryHeld) {
                    $report(new HilosException("Cannot resume change log return for {$key}: the archive boundary is held"));
                } else {
                    $completed[] = $key;
                }
            } catch (ValidationException $failure) {
                if ($failure->getPrevious() === null) {
                    $report(self::diagnostic("Cannot resume change log return for {$key}", $failure));
                }
            } catch (HilosException $failure) {
                $report(self::diagnostic("Cannot resume change log return for {$key}", $failure));
            }
        }
        return $completed;
    }

    /**
     * @param string $key Requested UTC archive month
     * @param ?ChangeLogBatch $batch Batch read inside the archive boundary
     * @param list<string> $transferring Months moving to the archive
     * @param list<string> $returning Months moving back to the database
     * @return ChangeLogBatch Accepted batch awaiting verification
     * @throws ValidationException When the request cannot be accepted
     * @throws HilosException When authorization or persistence refuses the write
     */
    private static function acceptRequest(string $key, ?ChangeLogBatch $batch, array $transferring, array $returning): ChangeLogBatch
    {
        $refusal = self::requestRefusal($key, $batch, $transferring, $returning);
        if ($refusal !== null) {
            throw new ValidationException($refusal);
        }

        assert($batch !== null);
        $batch->actions->requestReturn();
        return $batch;
    }

    /**
     * @param ChangeLogMonth $month Archive month to return
     * @param Closure(HilosException): void $report Destination for internal diagnostics
     * @return ChangeLogBatch|ChangeLogArchiveBusy Returned and protected batch, or the held boundary
     * @throws HilosException When the month cannot be returned or the archive boundary fails
     * @throws Throwable Any other executor or observer failure
     */
    private function returnWithReporter(ChangeLogMonth $month, Closure $report): ChangeLogBatch|ChangeLogArchiveBusy
    {
        return ChangeLogArchiveBoundary::tryHold(fn (): ChangeLogBatch => $this->returnHeld($month, $report));
    }

    /**
     * @param ChangeLogMonth $month Archive month to return
     * @param Closure(HilosException): void $report Destination for internal diagnostics
     * @return ChangeLogBatch Returned and protected batch
     * @throws HilosException When the month cannot be returned
     * @throws Throwable Any other executor or observer failure
     */
    private function returnHeld(ChangeLogMonth $month, Closure $report): ChangeLogBatch
    {
        $key = $month->toString();
        $verify = $this->executor("return change log {$key}: verify");
        $batch = $verify(static function () use ($key): ChangeLogBatch {
            $batch = Hilos::$db->changeLogBatches->readForTransfer($key);
            if ($batch?->state === ChangeLogBatchState::Returning->value || $batch?->state === ChangeLogBatchState::Returned->value) {
                return $batch;
            }
            return self::acceptRequest($key, $batch, [], []);
        });
        if ($batch->state === ChangeLogBatchState::Returned->value) {
            if (!$batch->protected_from_night) {
                $verify($batch->actions->protectFromNight(...));
            }
            return $batch;
        }

        return $this->replayHeld($month, $batch, $verify, $report);
    }

    /**
     * @param ChangeLogMonth $month Archive month to return
     * @param ChangeLogBatch $batch Returning batch read under the archive boundary
     * @param Closure(Closure): mixed $verify Watchdog executor for reading and verification
     * @param Closure(HilosException): void $report Destination for internal diagnostics
     * @return ChangeLogBatch Returned and protected batch
     * @throws HilosException When the month cannot be returned
     * @throws Throwable Any other executor or observer failure
     */
    private function replayHeld(ChangeLogMonth $month, ChangeLogBatch $batch, Closure $verify, Closure $report): ChangeLogBatch
    {
        $key = $month->toString();
        $fileName = ChangeLogBatchFile::fileName($month, $batch->fileVersion);
        $fileSha256 = $batch->fileSha256 ?? throw new DatabaseException("Change log batch {$key} has no file digest");
        $manifest = ChangeLogBatchReturnManifest::forJournal($month, $batch->fileVersion, $fileSha256);
        $rows = ChangeLogBatchRows::forJournal();

        try {
            if ($batch->returnManifestSha256 === null) {
                try {
                    $this->clearCandidate($manifest, $verify);
                    $number = 0;
                    $save = static function (array $portion) use ($manifest, $verify, &$number): void {
                        ++$number;
                        $verify(static fn () => $manifest->writeCandidate($number, $portion));
                    };
                    $this->readFile($month, $batch, $fileName, $fileSha256, $rows, $save, $verify);
                    $digest = $manifest->candidateDigest($number, $verify);
                } catch (ChangeLogBatchReturnFileException | DatabaseException $failure) {
                    $this->refuse($batch, $fileName, $manifest, $failure, $verify, $report);
                }
                $verify(static fn () => $batch->actions->publishReturnManifest($digest));
            }

            try {
                $digest = $batch->returnManifestSha256 ?? throw new DatabaseException("Change log batch {$key} has no published return manifest");
                $portions = $manifest->verifyPublished($digest, $verify);
            } catch (HilosException $failure) {
                $this->retryLater($key, "Cannot verify the published return manifest for {$key}", $failure, $report);
            }

            try {
                $this->replay($month, $batch, $fileName, $fileSha256, $manifest, $portions, $rows, $verify);
            } catch (ChangeLogBatchReturnFileException | DatabaseException $failure) {
                $this->refuse($batch, $fileName, $manifest, $failure, $verify, $report, $rows);
            }
        } catch (ChangeLogBatchReturnSnapshotException | FileWriteException | FilePermissionException $failure) {
            $this->retryLater($key, "Cannot use the private return snapshot for {$key}", $failure, $report);
        }

        $verify($batch->actions->markReturned(...));
        $this->cleanCompleted($batch->month, $manifest, $verify, $report);
        return $batch;
    }

    /**
     * @param ChangeLogMonth $month Expected archive month
     * @param ChangeLogBatch $batch Persisted archive metadata
     * @param string $fileName Active archive file name
     * @param string $fileSha256 Published compressed file digest
     * @param ChangeLogBatchRows $rows Physical journal tables
     * @param Closure(list<FileRow>): void $accept Consumer of a complete portion
     * @param Closure(Closure): mixed $verify Watchdog executor for reading and verification
     * @param ?Closure(int): int $publishedPortionRows Published size of each one-based portion, or null for preparation
     * @return array<string, int> Verified counts from the end of the file
     * @throws HilosException When the file or journal metadata cannot be verified
     * @throws Throwable Any other executor or consumer failure
     */
    private function readFile(
        ChangeLogMonth $month,
        ChangeLogBatch $batch,
        string $fileName,
        string $fileSha256,
        ChangeLogBatchRows $rows,
        Closure $accept,
        Closure $verify,
        ?Closure $publishedPortionRows = null,
    ): array {
        $directory = Hilos::$fs?->getDirectory(FsContext::CHANGE_LOG_ARCHIVE)
            ?? throw new DirectoryNotFoundException('Change log archive directory is not configured');
        return ChangeLogBatchFile::returnPortions(
            $directory[$fileName]->getPath(),
            $month,
            $batch->fileVersion,
            $fileSha256,
            $batch->entries,
            $verify($rows->liveColumns(...)),
            $accept,
            $verify,
            $this->portionRows,
            $publishedPortionRows,
        );
    }

    /**
     * @param ChangeLogMonth $month Expected archive month
     * @param ChangeLogBatch $batch Returning batch with a verified publication
     * @param string $fileName Active archive file name
     * @param string $fileSha256 Published compressed file digest
     * @param ChangeLogBatchReturnManifest $manifest Verified and immutable list
     * @param int $portions Number of portions in that list
     * @param ChangeLogBatchRows $rows Physical journal tables
     * @param Closure(Closure): mixed $verify Watchdog executor for reading and verification
     * @throws HilosException When file verification, insertion or reconciliation fails
     * @throws Throwable Any other executor failure
     */
    private function replay(
        ChangeLogMonth $month,
        ChangeLogBatch $batch,
        string $fileName,
        string $fileSha256,
        ChangeLogBatchReturnManifest $manifest,
        int $portions,
        ChangeLogBatchRows $rows,
        Closure $verify,
    ): void {
        $insert = $this->executor("return change log {$batch->month}: insert");
        $number = 0;
        $present = array_fill_keys(ChangeLogPartitions::TABLES, 0);
        $accept = static function (array $portion) use ($manifest, $portions, $rows, $verify, $insert, &$present, &$number): void {
            ++$number;
            if ($number > $portions) {
                throw new ChangeLogBatchReturnFileException(ChangeLogBatchReturnRefusal::FileDamaged, 'Rows after the last published portion');
            }
            $grouped = $verify(static fn (): array => $manifest->verifyPortion($number, $portion));
            foreach ($insert(static fn (): array => $rows->insertMissing($grouped)) as $table => $count) {
                $present[$table] += $count;
            }
        };
        // One lookahead row after the list forces the reader to verify the trailer and EOF.
        $size = static fn (int $next): int => $next > $portions
            ? 1
            : $verify(static fn (): int => count($manifest->read($next)->keys));
        $counts = $this->readFile($month, $batch, $fileName, $fileSha256, $rows, $accept, $verify, $size);
        if ($number !== $portions || $present !== $counts) {
            throw new DatabaseException("Returned journal counts differ from the archive for {$batch->month}");
        }
    }

    /**
     * @param ChangeLogBatch $batch Archived batch, or returning batch that must be undone
     * @param string $fileName Active archive file name for refusal words
     * @param ChangeLogBatchReturnManifest $manifest Candidate or published list for the active version
     * @param ChangeLogBatchReturnFileException|DatabaseException $failure The verification, insert or reconciliation failure
     * @param Closure(Closure): mixed $verify Watchdog executor for verification and metadata writes
     * @param Closure(HilosException): void $report Destination for internal diagnostics
     * @param ?ChangeLogBatchRows $rows Physical tables to undo, or null before publication
     * @throws ValidationException When the refusal is recorded or the operation must be retried
     * @throws Throwable Any other executor or observer failure
     */
    private function refuse(
        ChangeLogBatch $batch,
        string $fileName,
        ChangeLogBatchReturnManifest $manifest,
        ChangeLogBatchReturnFileException | DatabaseException $failure,
        Closure $verify,
        Closure $report,
        ?ChangeLogBatchRows $rows = null,
    ): never {
        $key = $batch->month;
        $refusal = $failure instanceof ChangeLogBatchReturnFileException ? $failure->refusal : ChangeLogBatchReturnRefusal::Database;
        $report(self::diagnostic("Change log return for {$key} refused ({$refusal->value})", $failure));

        try {
            if ($rows !== null) {
                $undo = $this->executor("return change log {$key}: undo");
                $digest = $batch->returnManifestSha256 ?? throw new DatabaseException("Change log batch {$key} has no published return manifest");
                for ($number = $manifest->verifyPublished($digest, $undo); $number > 0; --$number) {
                    $undo(static fn () => $rows->delete($manifest->read($number)->keysByTable()));
                }
            }
            $verify(static fn () => $batch->actions->refuseReturn($refusal));
        } catch (HilosException $undoFailure) {
            $this->retryLater($key, "Cannot finish change log return refusal for {$key}", $undoFailure, $report);
        }

        $this->cleanCompleted($key, $manifest, $verify, $report);
        throw new ValidationException($refusal->words($key, $fileName), previous: $failure);
    }

    /**
     * @param string $key UTC archive month
     * @param string $message Explanation for the node log
     * @param HilosException $failure Internal error to preserve
     * @param Closure(HilosException): void $report Destination for internal diagnostics
     * @throws ValidationException A retryable failure with safe server wording
     */
    private function retryLater(string $key, string $message, HilosException $failure, Closure $report): never
    {
        $report(self::diagnostic($message, $failure));
        throw new ValidationException("Month {$key} could not finish returning to the database", previous: $failure);
    }

    /**
     * @param ChangeLogBatchReturnManifest $manifest Manifest version to clean before candidate preparation
     * @param Closure(Closure): mixed $verify Watchdog executor for a bounded delete
     * @throws HilosException When authorization or deletion fails
     * @throws Throwable Any other executor failure
     */
    private function clearCandidate(ChangeLogBatchReturnManifest $manifest, Closure $verify): void
    {
        while ($verify($manifest->deleteUnpublished(...)) > 0) {
            // Drain one bounded group at a time.
        }
    }

    /**
     * @param string $key UTC archive month
     * @param ChangeLogBatchReturnManifest $manifest Manifest version whose publication was cleared
     * @param Closure(Closure): mixed $verify Watchdog executor for a bounded delete
     * @param Closure(HilosException): void $report Destination for internal diagnostics
     * @throws Throwable Any other executor or observer failure
     */
    private function cleanCompleted(string $key, ChangeLogBatchReturnManifest $manifest, Closure $verify, Closure $report): void
    {
        try {
            $this->clearCandidate($manifest, $verify);
        } catch (HilosException $failure) {
            $report(self::diagnostic("Cannot clean up change log return portions for {$key}", $failure));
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
            : fn (Closure $work): mixed => ($this->longOperation)($label, ChangeLogBatchTransfer::PORTION_SECONDS, $work);
    }

    /**
     * @param string $message Context for the node log
     * @param HilosException $failure Original exception with its underlying causes
     * @return HilosException Diagnostic reserved for logging
     */
    private static function diagnostic(string $message, HilosException $failure): HilosException
    {
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            $message .= ': ' . $cause->getMessage();
        }
        return new HilosException($message, previous: $failure);
    }

    /** @param HilosException $failure Internal diagnostic */
    private static function logFailure(HilosException $failure): void
    {
        Logger::error($failure->getMessage());
    }
}
