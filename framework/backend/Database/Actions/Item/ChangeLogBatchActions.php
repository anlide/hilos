<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Item;

use Hilos\Core\Exception\ValidationException;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Actions\Exception\ObjectCollectionNullException;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturnRefusal;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\Object\Exception\ObjectGetIdStringNotImplementedException;
use Hilos\Database\Object\Item\ChangeLogBatch as ObjectChangeLogBatch;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\Environment\NonProductionGate;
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

    /**
     * @throws ValidationException When the batch is not archived
     * @throws HilosException When ownership or persistence refuses the write
     */
    public function requestReturn(): void
    {
        $this->ensureCanWrite();
        if ($this->object->state !== ChangeLogBatchState::Archived->value) {
            throw new ValidationException('Only an archived batch can start its return');
        }
        $this->object->setReturning();
        $this->object->sync();
    }

    /**
     * @param string $manifestSha256 Digest of the complete return manifest
     * @throws ValidationException When the batch is not awaiting manifest publication
     * @throws HilosException When ownership or persistence refuses the write
     */
    public function publishReturnManifest(string $manifestSha256): void
    {
        $this->ensureCanWrite();
        if ($this->object->state !== ChangeLogBatchState::Returning->value || $this->object->returnManifestSha256 !== null) {
            throw new ValidationException('Only a returning batch without a published manifest can publish it');
        }
        $this->object->setReturnManifest($manifestSha256);
        $this->object->sync();
    }

    /**
     * @throws ValidationException When the batch is not returning
     * @throws HilosException When ownership or persistence refuses the write
     */
    public function markReturned(): void
    {
        $this->ensureCanWrite();
        if ($this->object->state !== ChangeLogBatchState::Returning->value) {
            throw new ValidationException('Only a returning batch can be marked returned');
        }
        $this->object->setReturned();
        $this->object->sync();
    }

    /**
     * @param ChangeLogBatchReturnRefusal $refusal Failed verification or fully undone replay
     * @throws ValidationException When the batch is neither archived nor returning
     * @throws HilosException When ownership or persistence refuses the write
     */
    public function refuseReturn(ChangeLogBatchReturnRefusal $refusal): void
    {
        $this->ensureCanWrite();
        if (!in_array($this->object->state, [ChangeLogBatchState::Archived->value, ChangeLogBatchState::Returning->value], true)) {
            throw new ValidationException('Only an archived or returning batch can record a return refusal');
        }
        $this->object->setReturnRefusal($refusal);
        $this->object->sync();
    }

    /**
     * @throws ValidationException When the batch is not returned
     * @throws HilosException When ownership or persistence refuses the write
     */
    public function protectFromNight(): void
    {
        $this->ensureCanWrite();
        if ($this->object->state !== ChangeLogBatchState::Returned->value) {
            throw new ValidationException('Only a returned month can be protected from nightly transfer');
        }
        $this->object->setNightProtection(true);
        $this->object->sync();
    }

    /**
     * @throws ValidationException When the batch is not returned
     * @throws HilosException When ownership or persistence refuses the write
     */
    public function sendBack(): void
    {
        $this->ensureCanWrite();
        if ($this->object->state !== ChangeLogBatchState::Returned->value) {
            throw new ValidationException('Only a returned month can be sent back');
        }
        $this->object->setNightProtection(false);
        $this->object->sync();
    }

    /**
     * Removes the batch after its journal rows and archive files have been removed.
     *
     * @throws ValidationException On a production-like installation
     * @throws ObjectCollectionNullException When the action is detached from its object collection
     * @throws ObjectGetIdStringNotImplementedException When the batch has no month key
     * @throws HilosException On database, ownership or collection failure
     */
    public function forgetForTest(): void
    {
        if (!NonProductionGate::admitted()) {
            throw new ValidationException('Change log forgetting is test-only');
        }
        $this->ensureCanWrite(TruthSourceOperation::Remove);

        $objectCollection = $this->getObjectCollection()
            ?? throw new ObjectCollectionNullException('Object collection is null');
        $month = $this->object->getIdString();
        $this->object->delete();
        unset($objectCollection[$month]);
    }
}
