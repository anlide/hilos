<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Generator;
use Hilos\Database\Actions\Collection\AnalyticsVisitRecordsActions;
use Hilos\Database\Object\Collection\AnalyticsVisitRecords as ObjectAnalyticsVisitRecords;
use Hilos\Database\View\Item\AnalyticsVisitRecord;
use Hilos\HilosException;

/**
 * Array access uses the persisted primary id.
 *
 * @extends DbCollection<AnalyticsVisitRecord, ObjectAnalyticsVisitRecords>
 * @method ObjectAnalyticsVisitRecords|null getObjectCollection()
 * @method AnalyticsVisitRecord|null first()
 * @method AnalyticsVisitRecord|null last()
 * @method AnalyticsVisitRecord offsetGet(mixed $offset)
 * @property-read AnalyticsVisitRecordsActions $actions Storage writes
 */
class AnalyticsVisitRecords extends DbCollection
{
    public const string DB_ITEM_CLASS = AnalyticsVisitRecord::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectAnalyticsVisitRecords::class;

    /**
     * @param int $snapshotId Persisted snapshot row
     * @return Generator<int, AnalyticsVisitRecord> Rows in visit no order, read in bounded pages
     * @throws HilosException When the selection or binding fails
     */
    public function forSnapshot(int $snapshotId): Generator
    {
        foreach ($this->objectCollection->forSnapshot($snapshotId) as $object) {
            yield $this->createDbItem($object);
        }
    }
}
