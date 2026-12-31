<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Generator;
use Hilos\Core\Analytics\AnalyticsSectionVisitEvent;
use Hilos\Core\Analytics\AnalyticsVisitCount;
use Hilos\Core\Analytics\AnalyticsWindowAnchor;
use Hilos\Core\Analytics\AnalyticsWindowOrder;
use Hilos\Core\Table\TableAnchorDirection;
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
     * @param int $recordId Persisted row of the readable visit version
     * @param AnalyticsWindowOrder $order Canonical order within the visit
     * @param ?AnalyticsWindowAnchor $anchor Strict boundary, or null for an edge
     * @param TableAnchorDirection $direction Side of the boundary to read
     * @param int $take Validated maximum number of rows
     * @param int $skip Bounded offset from the requested edge for an exact page
     * @return Generator<int, AnalyticsSectionVisitEvent> Scalar event projections in canonical order
     * @throws HilosException When the selection, binding or anchor is invalid or the read fails
     */
    public function eventWindow(
        int $recordId,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $take,
        int $skip,
    ): Generator {
        return $this->objectCollection->eventWindow($recordId, $order, $anchor, $direction, $take, $skip);
    }

    /**
     * @param int $recordId Persisted row of the readable visit version
     * @return AnalyticsVisitCount Bounded count of events for that record
     * @throws HilosException When the binding or count cannot be read
     */
    public function eventCount(int $recordId): AnalyticsVisitCount
    {
        return $this->objectCollection->eventCount($recordId);
    }

    /**
     * @param int $recordId Persisted row of the readable visit version
     * @param AnalyticsWindowOrder $order Canonical order within the visit
     * @param AnalyticsWindowAnchor $first Key of the first event in the window
     * @return int Events before the first row, probed through the ceiling plus one
     * @throws HilosException When the binding or anchor is invalid or the count cannot be read
     */
    public function eventRowsBefore(int $recordId, AnalyticsWindowOrder $order, AnalyticsWindowAnchor $first): int
    {
        return $this->objectCollection->eventRowsBefore($recordId, $order, $first);
    }

    /**
     * @param int $snapshotId Persisted session version visible in the caller's publication
     * @param string ...$actionKeys Source attempt keys in lowercase hex from one action window
     * @return array<string, int> Proven visit number by source attempt key
     * @throws HilosException When an attempt belongs to multiple visits or the read fails
     */
    public function visitNumbers(int $snapshotId, string ...$actionKeys): array
    {
        return $this->objectCollection->visitNumbers($snapshotId, ...$actionKeys);
    }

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
