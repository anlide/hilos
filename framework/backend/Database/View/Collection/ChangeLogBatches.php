<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Hilos\Database\Actions\Collection\ChangeLogBatchesActions;
use Hilos\Database\DatabaseException;
use Hilos\Database\Object\Collection\ChangeLogBatches as ObjectChangeLogBatches;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\HilosException;

/**
 * Addressed by the UTC receipt month in YYYY-MM form.
 *
 * @extends DbCollection<ChangeLogBatch, ObjectChangeLogBatches>
 * @method ObjectChangeLogBatches|null getObjectCollection()
 * @method ChangeLogBatch|null first()
 * @method ChangeLogBatch|null last()
 * @method ChangeLogBatch offsetGet(mixed $offset)
 * @property-read ChangeLogBatchesActions $actions Batch writes
 */
class ChangeLogBatches extends DbCollection
{
    public const string DB_ITEM_CLASS = ChangeLogBatch::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectChangeLogBatches::class;

    /**
     * @return array<int, string> Open receipt number to month of its current archive file
     * @throws DatabaseException When the archive map cannot be read from the database
     */
    public function openReceiptMonths(): array
    {
        return $this->getObjectCollection()?->openReceiptMonths() ?? [];
    }

    /**
     * @param string $month Batch key about to be acted on by the archive owner
     * @return ?ChangeLogBatch Fresh persisted batch, or null before its first transfer
     * @throws HilosException When the batch cannot be read or represented
     */
    public function readForTransfer(string $month): ?ChangeLogBatch
    {
        $object = $this->getObjectCollection()?->readForTransfer($month);
        return $object === null ? null : $this->getOrCreateItemForLoadedObject($month, $object);
    }

    /**
     * @return list<string> Months with an interrupted transfer
     * @throws DatabaseException When the archive states cannot be read from the database
     */
    public function interruptedMonths(): array
    {
        return $this->getObjectCollection()?->interruptedMonths() ?? [];
    }

    /**
     * @return list<string> Months with an interrupted return
     * @throws DatabaseException When the archive states cannot be read from the database
     */
    public function interruptedReturnMonths(): array
    {
        return $this->getObjectCollection()?->interruptedReturnMonths() ?? [];
    }

    /**
     * @return list<string> Months of batches unavailable for nightly transfer, including protected returns
     * @throws DatabaseException When the archive states cannot be read from the database
     */
    public function monthsKeptFromNight(): array
    {
        return $this->getObjectCollection()?->monthsKeptFromNight() ?? [];
    }
}
