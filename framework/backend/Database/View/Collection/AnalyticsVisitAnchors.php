<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Generator;
use Hilos\Database\Actions\Collection\AnalyticsVisitAnchorsActions;
use Hilos\Database\Object\Collection\AnalyticsVisitAnchors as ObjectAnalyticsVisitAnchors;
use Hilos\Database\View\Item\AnalyticsVisitAnchor;
use Hilos\HilosException;

/**
 * Array access uses the persisted primary id.
 *
 * @extends DbCollection<AnalyticsVisitAnchor, ObjectAnalyticsVisitAnchors>
 * @method ObjectAnalyticsVisitAnchors|null getObjectCollection()
 * @method AnalyticsVisitAnchor|null first()
 * @method AnalyticsVisitAnchor|null last()
 * @method AnalyticsVisitAnchor offsetGet(mixed $offset)
 * @property-read AnalyticsVisitAnchorsActions $actions Storage writes
 */
class AnalyticsVisitAnchors extends DbCollection
{
    public const string DB_ITEM_CLASS = AnalyticsVisitAnchor::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectAnalyticsVisitAnchors::class;

    /**
     * @param int $recordId Persisted record row
     * @return Generator<int, AnalyticsVisitAnchor> Rows in connection id order, read in bounded pages
     * @throws HilosException When the selection or binding fails
     */
    public function forRecord(int $recordId): Generator
    {
        foreach ($this->objectCollection->forRecord($recordId) as $object) {
            yield $this->createDbItem($object);
        }
    }
}
