<?php

declare(strict_types=1);

namespace Hilos\Backup\Agent\DTO;

use Hilos\Backup\Agent\BackupJournalSnapshotOutcome;
use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;

/**
 * Archive owner → BackupAgent: the answer to {@see ChangeLogArchiverPrepareBackupSignalData} for one attempt.
 *
 * Carries back both ids of the request it answers. A ready answer names no month; a stuck answer
 * names the first UTC month left moving to the archive or back, in YYYY-MM form.
 */
final class BackupJournalSnapshotPreparedSignalData extends BaseDTO implements SignalDataInterface
{
    /** Payload key: the attempt this answers. */
    public const string requestId = 'requestId';

    /** Payload key: the copy the attempt is taking. */
    public const string backupId = 'backupId';

    /** Payload key: ready or stuck. */
    public const string outcome = 'outcome';

    /** Payload key: the stuck UTC month, or null when ready. */
    public const string month = 'month';

    /**
     * @param string $requestId Attempt this answers
     * @param string $backupId Copy the attempt is taking
     * @param BackupJournalSnapshotOutcome $outcome Ready or stuck
     * @param ?string $month Stuck UTC month in YYYY-MM form, or null when ready
     * @throws InvalidFormatException When a stuck answer names no valid month, or a ready one names a month
     */
    public function __construct(
        public readonly string $requestId,
        public readonly string $backupId,
        public readonly BackupJournalSnapshotOutcome $outcome,
        public readonly ?string $month,
    ) {
        if ($this->outcome === BackupJournalSnapshotOutcome::Ready) {
            if ($this->month !== null) {
                throw new InvalidFormatException('A ready journal snapshot answer names no month');
            }
        } elseif ($this->month === null) {
            throw new InvalidFormatException('A stuck journal snapshot answer must name its month');
        } else {
            ChangeLogMonth::fromString($this->month);
        }
    }

    /**
     * @return array<string, mixed> DTO data as array
     */
    public function toArray(): array
    {
        return [
            self::requestId => $this->requestId,
            self::backupId => $this->backupId,
            self::outcome => $this->outcome->value,
            self::month => $this->month,
        ];
    }

    /**
     * @param array<string, mixed> $data Source data
     * @return static DTO instance
     * @throws InvalidFormatException When an id is missing, the outcome is unknown, or the month does not fit the outcome
     */
    public static function fromArray(array $data): static
    {
        $outcome = BackupJournalSnapshotOutcome::tryFrom(self::requireString($data, self::outcome))
            ?? throw new InvalidFormatException('Unknown journal snapshot outcome');

        return new static(
            requestId: self::requireString($data, self::requestId),
            backupId: self::requireString($data, self::backupId),
            outcome: $outcome,
            month: self::optionalString($data, self::month),
        );
    }
}
