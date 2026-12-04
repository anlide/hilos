<?php

declare(strict_types=1);

namespace Hilos\Backup;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;

/**
 * One month of the journal archive a published full copy did not take, and why (HIL-2393).
 *
 * What the backup history index and the backup table row carry about a copy's journal archive: the
 * month and the closed reason, never the file, its version, its digest or the path it was looked for
 * at. The full batch list stays in the copy's metadata ({@see BackupJournalArchiveMeta}).
 */
final class BackupJournalArchiveMonthOmission extends BaseDTO
{
    public const string month = 'month';
    public const string reason = 'reason';

    /** Warning template shared by the copy and restore reports. */
    private const string WARNING_NOT_TAKEN = 'journal archive month %s not taken into the copy: %s';

    /** Reason a missing batch names in its warning. */
    private const string WARNING_REASON_MISSING = 'its archive file is missing';

    /** Reason a damaged batch names in its warning. */
    private const string WARNING_REASON_DAMAGED = 'its archive file does not match the digest the journal names for it';

    /**
     * @param string $month UTC month of the batch in YYYY-MM form
     * @param BackupJournalArchiveOmission $reason Why the copy did not take the batch's file
     * @throws InvalidFormatException When the month is not a YYYY-MM month
     */
    public function __construct(
        public readonly string $month,
        public readonly BackupJournalArchiveOmission $reason,
    ) {
        ChangeLogMonth::fromString($this->month);
    }

    /**
     * Lists the months a copy's journal archive did not take, in the list's month order.
     *
     * @param ?BackupJournalArchiveMeta $journalArchive Batch list of the copy; null for a copy without one
     * @return list<self> One entry per not taken batch; empty when the copy took every file or lists none
     * @throws InvalidFormatException When a listed month is not a YYYY-MM month
     */
    public static function listOf(?BackupJournalArchiveMeta $journalArchive): array
    {
        $omissions = [];
        foreach ($journalArchive?->batches ?? [] as $batch) {
            if ($batch->omissionReason !== null) {
                $omissions[] = new self($batch->month, $batch->omissionReason);
            }
        }

        return $omissions;
    }

    /**
     * @param array<string, mixed> $data Runtime row or table row entry
     * @return static Restored omission
     * @throws InvalidFormatException When a field is absent, of the wrong type, names an unknown reason, or the
     *     month is not a YYYY-MM month
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::requireString($data, self::month),
            BackupJournalArchiveOmission::tryFrom(self::requireString($data, self::reason))
                ?? throw new InvalidFormatException('Unknown journal archive omission reason'),
        );
    }

    /**
     * @return string Warning naming the month and why the copy did not take its file
     */
    public function describe(): string
    {
        return sprintf(self::WARNING_NOT_TAKEN, $this->month, match ($this->reason) {
            BackupJournalArchiveOmission::Missing => self::WARNING_REASON_MISSING,
            BackupJournalArchiveOmission::Damaged => self::WARNING_REASON_DAMAGED,
        });
    }

    /**
     * @return array{month: string, reason: string} Runtime row or table row entry
     */
    public function toArray(): array
    {
        return [
            self::month => $this->month,
            self::reason => $this->reason->value,
        ];
    }
}
