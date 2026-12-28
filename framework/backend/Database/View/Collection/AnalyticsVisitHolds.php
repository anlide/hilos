<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Generator;
use Hilos\Database\Actions\Collection\AnalyticsVisitHoldsActions;
use Hilos\Database\Object\Collection\AnalyticsVisitHolds as ObjectAnalyticsVisitHolds;
use Hilos\Database\View\Item\AnalyticsVisitHold;
use Hilos\HilosException;

/**
 * Array access uses the persisted primary id.
 *
 * @extends DbCollection<AnalyticsVisitHold, ObjectAnalyticsVisitHolds>
 * @method ObjectAnalyticsVisitHolds|null getObjectCollection()
 * @method AnalyticsVisitHold|null first()
 * @method AnalyticsVisitHold|null last()
 * @method AnalyticsVisitHold offsetGet(mixed $offset)
 * @property-read AnalyticsVisitHoldsActions $actions Storage writes
 */
class AnalyticsVisitHolds extends DbCollection
{
    public const string DB_ITEM_CLASS = AnalyticsVisitHold::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectAnalyticsVisitHolds::class;

    /**
     * @param int $snapshotId Session version
     * @return Generator<int, AnalyticsVisitHold> Rows in hold id order, read in bounded pages
     * @throws HilosException When the selection or binding fails
     */
    public function forSnapshot(int $snapshotId): Generator
    {
        foreach ($this->objectCollection->forSnapshot($snapshotId) as $object) {
            yield $this->createDbItem($object);
        }
    }
}
