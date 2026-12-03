<?php

declare(strict_types=1);

namespace Hilos\Backup;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;

/**
 * The journal's archive batch list a full copy fixed together with the journal's SQL (HIL-2393).
 *
 * Read under the archive boundary in the same hold as the journal's dump, so every month is on
 * exactly one side of a move: its rows in the SQL, or its file in the archive. Ordered by month.
 *
 * A run by hand keeps it in its own memory. A run the backup agent drives in stages hands it from
 * the dump child to the agent, which places the archived files, and on to the pack child, in the
 * attempt's dump file ({@see BackupDump}). That file lies beside the run's work directory and never
 * in it: everything in the work directory goes into the archive as it stands. It is the source the
 * copy's `journalArchive` metadata is built from.
 */
final class BackupJournalArchive extends BaseDTO
{
    public const string batches = 'batches';

    /**
     * @param list<BackupJournalArchiveBatch> $batches Settled batches, ordered by month
     */
    public function __construct(public readonly array $batches)
    {
    }

    /**
     * Reads the list back from the dump file the stages of one attempt hand it over in.
     *
     * @param array<string, mixed> $data List payload
     * @return static Restored list
     * @throws InvalidFormatException When the batches are absent, not a list, or a batch is malformed
     */
    public static function fromArray(array $data): static
    {
        $rows = self::requireArray($data, self::batches);
        if (!array_is_list($rows)) {
            throw new InvalidFormatException('Journal archive batch list carries its batches as a map');
        }

        $batches = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidFormatException('Journal archive batch list carries a batch that is not an object');
            }
            $batches[] = BackupJournalArchiveBatch::fromArray($row);
        }

        return new static($batches);
    }

    /**
     * @return array<string, mixed> List payload
     */
    public function toArray(): array
    {
        return [
            self::batches => array_map(
                static fn(BackupJournalArchiveBatch $batch): array => $batch->toArray(),
                $this->batches,
            ),
        ];
    }

    /**
     * The batches whose file the copy places beside the SQL: every archived one, in month order.
     *
     * A returned batch has its rows and their protection in the SQL, and the old file of its month
     * is not part of the active archive, so it is not placed.
     *
     * @return list<BackupJournalArchiveBatch> Archived batches, ordered by month
     */
    public function archivedBatches(): array
    {
        return array_values(array_filter(
            $this->batches,
            static fn(BackupJournalArchiveBatch $batch): bool => $batch->state === ChangeLogBatchState::Archived,
        ));
    }

    /**
     * How many bytes the files of the archived batches weigh, as the SQL names them.
     *
     * @return int Sum of the archived batches' file sizes; a batch that names none weighs nothing
     */
    public function archivedBytes(): int
    {
        return array_sum(array_map(
            static fn(BackupJournalArchiveBatch $batch): int => $batch->fileBytes ?? 0,
            $this->archivedBatches(),
        ));
    }
}
