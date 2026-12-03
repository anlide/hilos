<?php

declare(strict_types=1);

namespace Hilos\Backup;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;

/**
 * One archive batch of the journal as a full copy fixed it beside the journal's SQL (HIL-2393).
 *
 * The facts the copy keeps of the batch, read under the archive boundary: its month, its settled
 * state, and the archive file that state points at. Never a batch moving to the archive or back -
 * {@see BackupJournalWindow} refuses the copy instead.
 */
final class BackupJournalArchiveBatch extends BaseDTO
{
    public const string month = 'month';
    public const string state = 'state';
    public const string fileVersion = 'fileVersion';
    public const string fileSha256 = 'fileSha256';
    public const string fileBytes = 'fileBytes';

    /**
     * @param string $month UTC month of the batch in YYYY-MM form
     * @param ChangeLogBatchState $state Archived or returned
     * @param int $fileVersion Version of the batch's archive file, 0 before its first file
     * @param ?string $fileSha256 Digest of that file, or null when the batch has none
     * @param ?int $fileBytes Size of that file in bytes, or null when the batch has none
     */
    public function __construct(
        public readonly string $month,
        public readonly ChangeLogBatchState $state,
        public readonly int $fileVersion,
        public readonly ?string $fileSha256,
        public readonly ?int $fileBytes,
    ) {
    }

    /**
     * Reads the batch back from the dump file the stages of one attempt hand it over in.
     *
     * @param array<string, mixed> $data Batch payload
     * @return static Restored batch
     * @throws InvalidFormatException When a field is absent or of the wrong type, or the state is not a settled one
     */
    public static function fromArray(array $data): static
    {
        $state = ChangeLogBatchState::tryFrom(self::requireString($data, self::state));
        if ($state !== ChangeLogBatchState::Archived && $state !== ChangeLogBatchState::Returned) {
            throw new InvalidFormatException('Journal archive batch carries no settled state');
        }

        return new static(
            self::requireString($data, self::month),
            $state,
            self::requireInt($data, self::fileVersion),
            self::requireNullableString($data, self::fileSha256),
            self::requireNullableInt($data, self::fileBytes),
        );
    }

    /**
     * @return array<string, mixed> Batch payload
     */
    public function toArray(): array
    {
        return [
            self::month => $this->month,
            self::state => $this->state->value,
            self::fileVersion => $this->fileVersion,
            self::fileSha256 => $this->fileSha256,
            self::fileBytes => $this->fileBytes,
        ];
    }
}
