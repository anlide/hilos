<?php

declare(strict_types=1);

namespace Hilos\Backup\Agent\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/**
 * BackupAgent → archive owner: bring the archive to a whole state before this attempt takes the journal's SQL.
 *
 * The request names one attempt of one copy. The sender draws the attempt id; the owner only
 * carries both ids back in its answer, {@see BackupJournalSnapshotPreparedSignalData}.
 */
final class ChangeLogArchiverPrepareBackupSignalData extends BaseDTO implements SignalDataInterface
{
    /** Payload key: the attempt the answer must name. */
    public const string requestId = 'requestId';

    /** Payload key: the copy the attempt is taking. */
    public const string backupId = 'backupId';

    /**
     * @param string $requestId Attempt the answer must name
     * @param string $backupId Copy the attempt is taking
     */
    public function __construct(
        public readonly string $requestId,
        public readonly string $backupId,
    ) {
    }

    /**
     * @return array<string, mixed> DTO data as array
     */
    public function toArray(): array
    {
        return [
            self::requestId => $this->requestId,
            self::backupId => $this->backupId,
        ];
    }

    /**
     * @param array<string, mixed> $data Source data
     * @return static DTO instance
     * @throws InvalidFormatException When the payload names no attempt or no copy
     */
    public static function fromArray(array $data): static
    {
        return new static(
            requestId: self::requireString($data, self::requestId),
            backupId: self::requireString($data, self::backupId),
        );
    }
}
