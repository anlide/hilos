<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Generator;
use Hilos\Database\Actions\Collection\AnalyticsVisitEventsActions;
use Hilos\Database\Object\Collection\AnalyticsVisitEvents as ObjectAnalyticsVisitEvents;
use Hilos\Database\View\Item\AnalyticsVisitEvent;
use Hilos\HilosException;

/**
 * Array access uses the persisted primary id.
 *
 * @extends DbCollection<AnalyticsVisitEvent, ObjectAnalyticsVisitEvents>
 * @method ObjectAnalyticsVisitEvents|null getObjectCollection()
 * @method AnalyticsVisitEvent|null first()
 * @method AnalyticsVisitEvent|null last()
 * @method AnalyticsVisitEvent offsetGet(mixed $offset)
 * @property-read AnalyticsVisitEventsActions $actions Storage writes
 */
class AnalyticsVisitEvents extends DbCollection
{
    public const string DB_ITEM_CLASS = AnalyticsVisitEvent::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectAnalyticsVisitEvents::class;

    /**
     * @param int $recordId Persisted record row
     * @return Generator<int, AnalyticsVisitEvent> Rows in position order, read in bounded pages
     * @throws HilosException When the selection or binding fails
     */
    public function forRecord(int $recordId): Generator
    {
        foreach ($this->objectCollection->forRecord($recordId) as $object) {
            yield $this->createDbItem($object);
        }
    }
}
