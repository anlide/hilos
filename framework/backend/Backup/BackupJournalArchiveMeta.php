<?php

declare(strict_types=1);

namespace Hilos\Backup;

use Hilos\Backup\Exception\BackupMetadataIncompleteException;
use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;

/**
 * The journal archive batch list a full copy carries in its metadata (HIL-2393).
 *
 * One entry per batch the copy fixed beside the journal's SQL, ordered by month, each saying
 * where the copy keeps that batch's data. The same list goes into the metadata inside the
 * archive and into the sidecar, and every rewrite of the sidecar carries it on. A copy without
 * the list is an older copy or one without the archive; a full copy with the journal and no
 * batches carries the list empty.
 *
 * Built from the batch list the run fixed in memory ({@see BackupJournalArchive}) once the
 * archived batches' files are placed, by {@see self::fromWindow()}.
 */
final class BackupJournalArchiveMeta extends BaseDTO
{
    public const string version = 'version';
    public const string batches = 'batches';

    /** The one version of the list this code writes and reads. */
    public const int FORMAT_VERSION = 1;

    /** Recorded for each archived batch the copy did not take: its month, then the reason. */
    private const string WARNING_NOT_TAKEN = 'journal archive month %s not taken into the copy: %s';

    /** Reason a {@see BackupJournalArchiveOmission::Missing} batch names in its warning. */
    private const string WARNING_REASON_MISSING = 'its archive file is missing';

    /** Reason a {@see BackupJournalArchiveOmission::Damaged} batch names in its warning. */
    private const string WARNING_REASON_DAMAGED = 'its archive file does not match the digest the journal names for it';

    /**
     * @param list<BackupJournalArchiveMetaBatch> $batches Listed batches, one per month, months ascending
     * @throws BackupMetadataIncompleteException When a month repeats or the months do not ascend
     */
    public function __construct(public readonly array $batches)
    {
        $previousMonth = null;
        foreach ($this->batches as $batch) {
            // Every month is a valid YYYY-MM key by now, and those order as strings the way they
            // order in time.
            if ($previousMonth !== null && strcmp($previousMonth, $batch->month) >= 0) {
                throw new BackupMetadataIncompleteException(
                    "Journal archive list names month {$batch->month} after {$previousMonth}",
                );
            }
            $previousMonth = $batch->month;
        }
    }

    /**
     * Builds the list from the batch list the run fixed and the outcome of placing the archived files.
     *
     * The window decides the months, their order, their state, the file version and the digest,
     * which is taken as the SQL named it. A returned batch is kept in the SQL and has no
     * placement; an archived one is taken or not taken by its placement ({@see BackupJournalArchivePlacer}).
     *
     * @param BackupJournalArchive $window Batch list fixed with the journal's SQL
     * @param array<string, ?BackupJournalArchiveOmission> $placements Outcome of placing each archived batch's
     *     file, keyed by month: null when the copy took the file, the reason when it did not
     * @return static List of the window's batches in its order
     * @throws LogicException When an archived month has no placement, or a placement names a month that is
     *     not an archived batch of the window
     * @throws BackupMetadataIncompleteException When the window lists a moving batch, or a month that is not
     *     a YYYY-MM month or does not ascend
     */
    public static function fromWindow(BackupJournalArchive $window, array $placements): static
    {
        $batches = [];
        foreach ($window->batches as $batch) {
            $omission = null;
            if ($batch->state === ChangeLogBatchState::Archived) {
                if (!array_key_exists($batch->month, $placements)) {
                    throw new LogicException("Archived journal month {$batch->month} has no placement outcome");
                }
                $omission = $placements[$batch->month];
                unset($placements[$batch->month]);
            }

            $batches[] = new BackupJournalArchiveMetaBatch(
                $batch->month,
                $batch->state,
                $batch->fileVersion,
                $batch->fileSha256,
                self::fileStatus($batch->state, $omission),
                $omission,
            );
        }

        if ($placements !== []) {
            $strayMonths = implode(', ', array_keys($placements));
            throw new LogicException("Placement outcomes name months that are no archived batch of the copy: {$strayMonths}");
        }

        return new static($batches);
    }

    /**
     * @param array<string, mixed> $data Sidecar list payload
     * @return static Restored list
     * @throws InvalidFormatException When the version is not one this code reads, or a field is absent, of the
     *     wrong type, or names an unknown value
     * @throws BackupMetadataIncompleteException When the fields of a batch disagree, or the months repeat or do
     *     not ascend
     */
    public static function fromArray(array $data): static
    {
        if (self::requireInt($data, self::version) !== self::FORMAT_VERSION) {
            throw new InvalidFormatException('Unknown journal archive list version');
        }

        $rows = self::requireArray($data, self::batches);
        if (!array_is_list($rows)) {
            throw new InvalidFormatException('Journal archive list carries its batches as a map');
        }

        $batches = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidFormatException('Journal archive list carries a batch that is not an object');
            }
            $batches[] = BackupJournalArchiveMetaBatch::fromArray($row);
        }

        return new static($batches);
    }

    /**
     * @return array<string, mixed> Sidecar list payload
     */
    public function toArray(): array
    {
        return [
            self::version => self::FORMAT_VERSION,
            self::batches => array_map(
                static fn(BackupJournalArchiveMetaBatch $batch): array => $batch->toArray(),
                $this->batches,
            ),
        ];
    }

    /**
     * The copy's warnings about the batches it did not take.
     *
     * They join the copy's own warnings, so the metadata inside the archive, the sidecar and the
     * output of a cold backup run name the same months for the same reasons.
     *
     * @return list<string> One warning per not taken batch, in month order, naming the month and the reason
     */
    public function warnings(): array
    {
        $warnings = [];
        foreach ($this->batches as $batch) {
            if ($batch->omissionReason === null) {
                continue;
            }
            $warnings[] = sprintf(self::WARNING_NOT_TAKEN, $batch->month, match ($batch->omissionReason) {
                BackupJournalArchiveOmission::Missing => self::WARNING_REASON_MISSING,
                BackupJournalArchiveOmission::Damaged => self::WARNING_REASON_DAMAGED,
            });
        }

        return $warnings;
    }

    /**
     * Where the copy keeps a batch's data, by its settled state and the placement of its file.
     *
     * @param ChangeLogBatchState $state Settled state of the batch
     * @param ?BackupJournalArchiveOmission $omission Why its file was not taken, or null
     * @return BackupJournalArchiveFileStatus In the SQL for a returned batch; included or not taken for an
     *     archived one
     */
    private static function fileStatus(ChangeLogBatchState $state, ?BackupJournalArchiveOmission $omission): BackupJournalArchiveFileStatus
    {
        if ($state !== ChangeLogBatchState::Archived) {
            return BackupJournalArchiveFileStatus::InSql;
        }

        return $omission === null ? BackupJournalArchiveFileStatus::Included : BackupJournalArchiveFileStatus::NotTaken;
    }
}
