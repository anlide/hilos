<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Item;

use Hilos\Core\Exception\ValidationException;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\Object\Item\ChangeLogBatch as ObjectChangeLogBatch;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\HilosException;

/**
 * @extends DbActions<ChangeLogBatch, ObjectChangeLogBatch>
 * @property-read ObjectChangeLogBatch $object
 */
class ChangeLogBatchActions extends DbActions
{
    /**
     * @param int $fileVersion Newly published file version
     * @param string $fileSha256 Digest of the compressed file
     * @param int $fileBytes Compressed bytes
     * @param int $entries Journal entries in the file
     * @param int $databaseBytes Estimated database weight before deletion
     * @param list<int> $openReceipts Receipt numbers held at the snapshot
     * @throws ValidationException When the batch is not eligible for a new transfer
     * @throws HilosException When ownership or persistence refuses the write
     */
    public function restartTransfer(
        int $fileVersion,
        string $fileSha256,
        int $fileBytes,
        int $entries,
        int $databaseBytes,
        array $openReceipts,
    ): void {
        $this->ensureCanWrite();
        if ($this->object->state !== ChangeLogBatchState::Returned->value || $this->object->protected_from_night
            || $fileVersion !== $this->object->fileVersion + 1) {
            throw new ValidationException('Only an unprotected returned batch can start its next file version');
        }
        $this->object->stageTransfer($fileVersion, $fileSha256, $fileBytes, $entries, $databaseBytes, $openReceipts);
        $this->object->sync();
    }

    /**
     * @throws ValidationException When the batch is not transferring
     * @throws HilosException When ownership or persistence refuses the write
     */
    public function markArchived(): void
    {
        $this->ensureCanWrite();
        if ($this->object->state !== ChangeLogBatchState::Transferring->value) {
            throw new ValidationException('Only a transferring batch can be marked archived');
        }
        $this->object->setArchived();
        $this->object->sync();
    }
}
