<?php

declare(strict_types=1);

namespace Hilos\Tables\ChangeLog;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchFile;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturnRefusal;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\View\Item\ChangeLogBatch;

/** One archive batch, keyed by its UTC receipt month, with return availability and refusal words. */
final class HilosChangeLogBatchesTableRow extends AbstractTableRow
{
    public const string month = 'month';
    public const string state = 'state';
    public const string entries = 'entries';
    public const string databaseBytes = 'databaseBytes';
    public const string fileBytes = 'fileBytes';
    public const string protectedFromNight = 'protectedFromNight';
    public const string canReturn = 'canReturn';
    public const string canSendBack = 'canSendBack';
    public const string returnRefusal = 'returnRefusal';

    /**
     * @param string $month UTC receipt month, the row key
     * @param string $state Persisted batch state
     * @param int $entries Journal entries in the batch
     * @param int $databaseBytes Weight of the batch in the database
     * @param ?int $fileBytes Archive file size, or null while the file is absent
     * @param bool $protectedFromNight Whether the nightly transfer skips this batch
     * @param bool $canReturn Whether an archived batch may be returned
     * @param bool $canSendBack Whether a protected returned batch may be sent back
     * @param ?string $returnRefusal Refusal words from the last return attempt, when archived
     */
    public function __construct(
        public string $month,
        public string $state,
        public int $entries,
        public int $databaseBytes,
        public ?int $fileBytes,
        public bool $protectedFromNight,
        public bool $canReturn,
        public bool $canSendBack,
        public ?string $returnRefusal,
    ) {
    }

    /**
     * @return string UTC receipt month
     */
    public function getRowKey(): string
    {
        return $this->month;
    }

    /**
     * @return string Payload key the row key travels under
     */
    public static function keyField(): string
    {
        return self::month;
    }

    /**
     * @return array<string, mixed> Row payload
     */
    public function toArray(): array
    {
        return [
            self::month => $this->month,
            self::state => $this->state,
            self::entries => $this->entries,
            self::databaseBytes => $this->databaseBytes,
            self::fileBytes => $this->fileBytes,
            self::protectedFromNight => $this->protectedFromNight,
            self::canReturn => $this->canReturn,
            self::canSendBack => $this->canSendBack,
            self::returnRefusal => $this->returnRefusal,
        ];
    }

    /**
     * Archived batches may return. A returned batch may be sent back only while the night still skips it.
     *
     * @param ChangeLogBatch $batch View row of one receipt month
     * @return self Batch table row
     * @throws InvalidFormatException When a refused batch has an invalid month or file version
     */
    public static function fromBatch(ChangeLogBatch $batch): self
    {
        $archived = $batch->state === ChangeLogBatchState::Archived->value;
        $refusalCode = $archived ? $batch->returnRefusal : null;
        $refusal = $refusalCode === null ? null : ChangeLogBatchReturnRefusal::tryFrom($refusalCode);

        return new self(
            month: $batch->month,
            state: $batch->state,
            entries: $batch->entries,
            databaseBytes: $batch->database_bytes,
            fileBytes: $batch->file_bytes,
            protectedFromNight: $batch->protected_from_night,
            canReturn: $archived,
            canSendBack: $batch->state === ChangeLogBatchState::Returned->value && $batch->protected_from_night,
            returnRefusal: $refusal?->words(
                $batch->month,
                ChangeLogBatchFile::fileName(ChangeLogMonth::fromString($batch->month), $batch->fileVersion),
            ),
        );
    }

    /**
     * @param array<string, mixed> $data Raw row payload
     * @return static Reconstructed batches table row
     * @throws InvalidFormatException When the payload is missing a field the row is built from
     */
    public static function fromArray(array $data): static
    {
        return new static(
            month: self::requireString($data, self::month),
            state: self::requireString($data, self::state),
            entries: self::requireInt($data, self::entries),
            databaseBytes: self::requireInt($data, self::databaseBytes),
            fileBytes: self::requireNullableInt($data, self::fileBytes),
            protectedFromNight: self::requireBool($data, self::protectedFromNight),
            canReturn: self::requireBool($data, self::canReturn),
            canSendBack: self::requireBool($data, self::canSendBack),
            returnRefusal: self::requireNullableString($data, self::returnRefusal),
        );
    }
}
