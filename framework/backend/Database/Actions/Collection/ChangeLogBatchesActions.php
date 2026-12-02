<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Collection;

use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\Object\Collection\ChangeLogBatches as ObjectChangeLogBatches;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\HilosException;

/**
 * @extends DbActions<ChangeLogBatch, ObjectChangeLogBatches>
 * @property-read ObjectChangeLogBatches $objectCollection
 */
class ChangeLogBatchesActions extends DbActions
{
    /**
     * @param ChangeLogMonth $month Month whose verified file has been published
     * @param int $fileVersion Published file version
     * @param string $fileSha256 Digest of the compressed file
     * @param int $fileBytes Compressed bytes
     * @param int $entries Journal entries in the file
     * @param int $databaseBytes Estimated database weight before deletion
     * @param list<int> $openReceipts Receipt numbers held at the snapshot
     * @return ChangeLogBatch Persisted transferring batch
     * @throws HilosException When ownership or persistence refuses the write
     */
    public function startTransfer(
        ChangeLogMonth $month,
        int $fileVersion,
        string $fileSha256,
        int $fileBytes,
        int $entries,
        int $databaseBytes,
        array $openReceipts,
    ): ChangeLogBatch {
        $this->ensureCanCreate();
        $objectClass = $this->objectCollection::OBJECT_CLASS;
        $batch = $objectClass::create();
        $batch->assignMonth($month);
        $batch->stageTransfer($fileVersion, $fileSha256, $fileBytes, $entries, $databaseBytes, $openReceipts);
        $batch->sync();
        $this->addObjectToCollection($batch);

        return $this->createDbItemFromObject($batch);
    }
}
