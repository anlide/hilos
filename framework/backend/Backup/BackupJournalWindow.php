<?php

declare(strict_types=1);

namespace Hilos\Backup;

use Closure;
use Hilos\Backup\Exception\BackupDumpFailedException;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\ChangeLog\Archive\ChangeLogArchiveBoundary;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Hilos;
use Hilos\HilosException;

/**
 * The window a full copy takes the journal's SQL and the archive batch list in (HIL-2393).
 *
 * The journal's rows and its archive batch list must agree: each month is either in the SQL or
 * in an archive file. The archive owner moves months between the two only inside
 * {@see ChangeLogArchiveBoundary}, so this window holds the same boundary while it reads the batch
 * list and dumps the journal, and lets it go as soon as both are fixed - before the run packs
 * anything. A batch still `transferring` or `returning` under the boundary was left by a process
 * that died, and the copy is refused with its month rather than published with half a month.
 *
 * It runs in the `backup:run` process - the child the backup agent spawns, or a run by hand - and
 * nowhere else. That process may wait, which an agent may not, so a held boundary is tried again
 * until the attempt's deadline. It is also a fresh process: the batch list is the first read of
 * the collection it makes, so it comes from the database and not from a copy an earlier read
 * cached. The external dump connects with the same settings as that read, and both rely on the
 * read-after-write promise every read of the installation rests on to see what the owner
 * committed before it let the boundary go.
 */
final class BackupJournalWindow
{
    /** Pause before the next attempt at a boundary another process holds. */
    private const int RETRY_MICROSECONDS = 250_000;

    /**
     * @param float $deadline Unix time in seconds after which a held boundary is no longer waited for;
     *     one attempt is made even when it has already passed
     */
    public function __construct(private readonly float $deadline)
    {
    }

    /**
     * Takes the boundary, fixes the batch list, runs the journal's dump, and lets the boundary go.
     *
     * The boundary is let go on every outcome, the dump's failure included. Nothing is dumped when
     * the boundary cannot be taken or a batch is still moving.
     *
     * @param Closure(): void $dumpJournal Dump of the journal connection, run while the boundary is held
     * @return BackupJournalArchive Batch list the dump agrees with
     * @throws BackupDumpFailedException When the boundary stays held past the deadline, a batch is still moving
     *     to the archive or back (the message names its month), or the dump fails
     * @throws HilosException When the archive directory, its service file or the batch list cannot be read
     */
    public function take(Closure $dumpJournal): BackupJournalArchive
    {
        while (true) {
            $taken = ChangeLogArchiveBoundary::tryHold(static function () use ($dumpJournal): BackupJournalArchive {
                $archive = self::readSettledBatches();
                $dumpJournal();

                return $archive;
            });
            if ($taken instanceof BackupJournalArchive) {
                return $taken;
            }
            if (microtime(true) >= $this->deadline) {
                throw new BackupDumpFailedException('the change log archive boundary stayed held until the backup timeout');
            }

            usleep(self::RETRY_MICROSECONDS);
        }
    }

    /**
     * Reads every archive batch afresh and refuses the copy when one is still moving.
     *
     * @return BackupJournalArchive Settled batches, ordered by month
     * @throws BackupDumpFailedException When a batch is transferring or returning, naming the earliest such month,
     *     or carries a state this version does not know
     * @throws HilosException When the batch list cannot be read
     */
    private static function readSettledBatches(): BackupJournalArchive
    {
        $batches = [];
        $moving = [];
        foreach (Hilos::$db->changeLogBatches->queryPageItems(new TableQueryDTO())[TableConstants::RESULT_KEY_ROWS] as $batch) {
            $state = ChangeLogBatchState::tryFrom($batch->state)
                ?? throw new BackupDumpFailedException("change log month {$batch->month} has an unknown archive state");
            if ($state === ChangeLogBatchState::Transferring || $state === ChangeLogBatchState::Returning) {
                $moving[] = $batch->month;

                continue;
            }

            $batches[$batch->month] = new BackupJournalArchiveBatch(
                $batch->month,
                $state,
                $batch->fileVersion,
                $batch->fileSha256,
                $batch->file_bytes,
            );
        }

        if ($moving !== []) {
            sort($moving);

            throw new BackupDumpFailedException("change log month {$moving[0]} is stuck moving to or from the archive");
        }

        ksort($batches);

        return new BackupJournalArchive(array_values($batches));
    }
}
