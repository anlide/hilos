<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Generator;
use Hilos\Database\Actions\Collection\AnalyticsVisitUserTracesActions;
use Hilos\Database\Object\Collection\AnalyticsVisitUserTraces as ObjectAnalyticsVisitUserTraces;
use Hilos\Database\View\Item\AnalyticsVisitUserTrace;
use Hilos\HilosException;

/**
 * Array access uses the persisted primary id.
 *
 * @extends DbCollection<AnalyticsVisitUserTrace, ObjectAnalyticsVisitUserTraces>
 * @method ObjectAnalyticsVisitUserTraces|null getObjectCollection()
 * @method AnalyticsVisitUserTrace|null first()
 * @method AnalyticsVisitUserTrace|null last()
 * @method AnalyticsVisitUserTrace offsetGet(mixed $offset)
 * @property-read AnalyticsVisitUserTracesActions $actions Storage writes
 */
class AnalyticsVisitUserTraces extends DbCollection
{
    public const string DB_ITEM_CLASS = AnalyticsVisitUserTrace::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectAnalyticsVisitUserTraces::class;

    /**
     * @param int $snapshotId Session version
     * @return int Number of stored actors in this version
     * @throws HilosException When the collection or count query fails
     */
    public function countForSnapshot(int $snapshotId): int
    {
        return $this->objectCollection->countForSnapshot($snapshotId);
    }

    /**
     * @param int $snapshotId Session version
     * @return Generator<int, AnalyticsVisitUserTrace> Traces in ascending actor order, read in bounded pages
     * @throws HilosException When the selection or binding fails
     */
    public function forSnapshot(int $snapshotId): Generator
    {
        foreach ($this->objectCollection->forSnapshot($snapshotId) as $object) {
            yield $this->createDbItem($object);
        }
    }

    /**
     * @param non-empty-list<int> $snapshotIds One page of visible session version ids
     * @return Generator<int, int> Version id to actor id in ascending pair order, repeating the key for each actor
     * @throws HilosException When the selection or binding fails
     */
    public function actorPairs(array $snapshotIds): Generator
    {
        yield from $this->objectCollection->actorPairs($snapshotIds);
    }
}
