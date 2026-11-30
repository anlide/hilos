<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Hilos\Database\Object\Collection\ChangeLogBatches as ObjectChangeLogBatches;
use Hilos\Database\View\Item\ChangeLogBatch;

/**
 * Addressed by the UTC receipt month in YYYY-MM form.
 *
 * @extends DbCollection<ChangeLogBatch, ObjectChangeLogBatches>
 * @method ObjectChangeLogBatches|null getObjectCollection()
 * @method ChangeLogBatch|null first()
 * @method ChangeLogBatch|null last()
 * @method ChangeLogBatch offsetGet(mixed $offset)
 */
class ChangeLogBatches extends DbCollection
{
    public const string DB_ITEM_CLASS = ChangeLogBatch::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectChangeLogBatches::class;
}
