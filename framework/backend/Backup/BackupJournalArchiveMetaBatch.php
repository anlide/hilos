<?php

declare(strict_types=1);

namespace Hilos\Backup;

use Hilos\Backup\Exception\BackupMetadataIncompleteException;
use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchFile;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;

/**
 * One journal archive batch as a copy's metadata lists it (HIL-2393).
 *
 * The settled state the copy fixed the batch in beside the journal's SQL, the version of its
 * archive file that state points at, and what the copy did with that file. The state decides
 * which outcomes are possible: an archived batch is either taken or not taken for a named
 * reason; a returned one has its rows in the SQL and no file to take.
 */
final class BackupJournalArchiveMetaBatch extends BaseDTO
{
    public const string month = 'month';
    public const string state = 'state';
    public const string fileVersion = 'fileVersion';
    public const string sha256 = 'sha256';
    public const string fileStatus = 'fileStatus';
    public const string omissionReason = 'omissionReason';

    /**
     * @param string $month UTC month of the batch in YYYY-MM form
     * @param ChangeLogBatchState $state Archived or returned; a batch moving either way is never listed
     * @param int $fileVersion Version of the batch's archive file the SQL names
     *     ({@see ChangeLogBatchFile::fileName()}), 0 before its first file
     * @param ?string $sha256 Digest of the compressed bytes of that version as the SQL names it, or null
     *     when the SQL names none
     * @param BackupJournalArchiveFileStatus $fileStatus Where the copy keeps the batch's data
     * @param ?BackupJournalArchiveOmission $omissionReason Why the copy did not take the file; set exactly
     *     when the file status is not taken
     * @throws BackupMetadataIncompleteException When the month is not a YYYY-MM month, the file version is
     *     negative, the state is a moving one, the state, file status and omission reason disagree, or a
     *     batch whose file is included names no file version or no digest
     */
    public function __construct(
        public readonly string $month,
        public readonly ChangeLogBatchState $state,
        public readonly int $fileVersion,
        public readonly ?string $sha256,
        public readonly BackupJournalArchiveFileStatus $fileStatus,
        public readonly ?BackupJournalArchiveOmission $omissionReason,
    ) {
        try {
            ChangeLogMonth::fromString($this->month);
        } catch (InvalidFormatException $e) {
            throw new BackupMetadataIncompleteException('Journal archive batch names no YYYY-MM month', previous: $e);
        }
        if ($this->fileVersion < 0) {
            throw new BackupMetadataIncompleteException("Journal archive batch {$this->month} names a negative file version");
        }
        if ($this->state !== ChangeLogBatchState::Archived && $this->state !== ChangeLogBatchState::Returned) {
            throw new BackupMetadataIncompleteException("Journal archive batch {$this->month} is listed while moving");
        }
        if (!$this->outcomeFitsState()) {
            throw new BackupMetadataIncompleteException(
                "Journal archive batch {$this->month} names a file status, omission or file its state does not allow",
            );
        }
    }

    /**
     * @param array<string, mixed> $data Sidecar batch payload
     * @return static Restored batch
     * @throws InvalidFormatException When a field is absent, of the wrong type, or names an unknown value
     * @throws BackupMetadataIncompleteException When the fields disagree with each other
     */
    public static function fromArray(array $data): static
    {
        $omissionReason = self::requireNullableString($data, self::omissionReason);

        return new static(
            self::requireString($data, self::month),
            ChangeLogBatchState::tryFrom(self::requireString($data, self::state))
                ?? throw new InvalidFormatException('Unknown journal archive batch state'),
            self::requireInt($data, self::fileVersion),
            self::requireNullableString($data, self::sha256),
            BackupJournalArchiveFileStatus::tryFrom(self::requireString($data, self::fileStatus))
                ?? throw new InvalidFormatException('Unknown journal archive file status'),
            $omissionReason === null
                ? null
                : BackupJournalArchiveOmission::tryFrom($omissionReason)
                    ?? throw new InvalidFormatException('Unknown journal archive omission reason'),
        );
    }

    /**
     * @return array<string, mixed> Sidecar batch payload
     */
    public function toArray(): array
    {
        return [
            self::month => $this->month,
            self::state => $this->state->value,
            self::fileVersion => $this->fileVersion,
            // Written even when null, the way every field of the batch is: the list is new, and a
            // reader refuses a batch that leaves one out rather than guessing what it meant.
            self::sha256 => $this->sha256,
            self::fileStatus => $this->fileStatus->value,
            self::omissionReason => $this->omissionReason?->value,
        ];
    }

    /**
     * Whether the file status and the omission reason are the ones the settled state allows.
     *
     * An included file is one the copy carries under its versioned name, so it has a version and the
     * digest it was checked against; without either there is no such file to read back.
     *
     * @return bool True for an archived batch taken without a reason with a file version and a digest, or
     *     not taken with a reason, and for a returned batch kept in the SQL without a reason
     */
    private function outcomeFitsState(): bool
    {
        if ($this->state === ChangeLogBatchState::Returned) {
            return $this->fileStatus === BackupJournalArchiveFileStatus::InSql && $this->omissionReason === null;
        }

        return match ($this->fileStatus) {
            BackupJournalArchiveFileStatus::Included => $this->omissionReason === null && $this->fileVersion > 0 && $this->sha256 !== null,
            BackupJournalArchiveFileStatus::NotTaken => $this->omissionReason !== null,
            BackupJournalArchiveFileStatus::InSql => false,
        };
    }
}
