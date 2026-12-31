<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Collection;

use Generator;
use Hilos\Database\Object\Collection\AnalyticsVisitUserTraces as ObjectAnalyticsVisitUserTraces;
use Hilos\Database\Object\Item\AnalyticsVisitUserTrace as ObjectAnalyticsVisitUserTrace;
use Hilos\Database\View\Collection\AnalyticsVisitUserTraces as DbCollectionAnalyticsVisitUserTraces;
use Hilos\Database\View\Item\AnalyticsVisitUserTrace;
use Hilos\HilosException;

/**
 * @extends DbActions<AnalyticsVisitUserTrace, ObjectAnalyticsVisitUserTraces>
 * @property-read DbCollectionAnalyticsVisitUserTraces $collection
 * @property-read ObjectAnalyticsVisitUserTraces $objectCollection
 */
class AnalyticsVisitUserTracesActions extends DbActions
{
    use InsertsVisitRows;

    /**
     * Stage one session's actors in the publisher's group transaction.
     *
     * @param int $snapshotId Undecided session version
     * @param int ...$userIds Distinct people with a proven trace in it
     * @throws HilosException When the grant, insert or announcement fails
     */
    public function stage(int $snapshotId, int ...$userIds): void
    {
        $this->insertVisitRows($this->drafts($snapshotId, ...$userIds));
    }

    /**
     * @param int $snapshotId Undecided session version
     * @param int ...$userIds Distinct people with a proven trace in it
     * @return Generator<int, ObjectAnalyticsVisitUserTrace> One row per person
     * @throws HilosException When the collection or draft cannot be bound
     */
    private function drafts(int $snapshotId, int ...$userIds): Generator
    {
        $class = $this->objectCollection::OBJECT_CLASS;
        foreach ($userIds as $userId) {
            $row = $class::create();
            $row->snapshotId = $snapshotId;
            $row->userId = $userId;
            yield $row;
        }
    }
}
