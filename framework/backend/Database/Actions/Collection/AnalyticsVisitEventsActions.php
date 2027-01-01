<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Collection;

use Generator;
use Hilos\Core\Analytics\AnalyticsVisitPlan;
use Hilos\Core\Analytics\AnalyticsVisitStoredPlan;
use Hilos\Database\Object\Collection\AnalyticsVisitEvents as ObjectAnalyticsVisitEvents;
use Hilos\Database\Object\Item\AnalyticsVisitEvent as ObjectAnalyticsVisitEvent;
use Hilos\Database\View\Collection\AnalyticsVisitEvents as DbCollectionAnalyticsVisitEvents;
use Hilos\Database\View\Item\AnalyticsVisitEvent;
use Hilos\HilosException;

/**
 * @extends DbActions<AnalyticsVisitEvent, ObjectAnalyticsVisitEvents>
 * @property-read DbCollectionAnalyticsVisitEvents $collection
 * @property-read ObjectAnalyticsVisitEvents $objectCollection
 */
class AnalyticsVisitEventsActions extends DbActions
{
    use InsertsVisitRows;

    /**
     * @param int $recordId Visit in the new version
     * @param AnalyticsVisitPlan|AnalyticsVisitStoredPlan $plan Definite visit with ordered facts
     * @throws HilosException When the grant, insert or announcement fails
     */
    public function stage(int $recordId, AnalyticsVisitPlan|AnalyticsVisitStoredPlan $plan): void
    {
        $this->insertVisitRows($this->events($recordId, $plan));
    }

    /**
     * @param int $recordId Visit in the new version
     * @param AnalyticsVisitPlan|AnalyticsVisitStoredPlan $plan Definite visit with ordered facts
     * @return Generator<int, ObjectAnalyticsVisitEvent> Event drafts in visit order
     * @throws HilosException When the collection or draft cannot be bound
     */
    private function events(int $recordId, AnalyticsVisitPlan|AnalyticsVisitStoredPlan $plan): Generator
    {
        if ($plan instanceof AnalyticsVisitStoredPlan) {
            foreach ($plan->events as $source) {
                $row = $this->copyVisitRow($source);
                $row->recordId = $recordId;
                yield $row;
            }
            return;
        }
        $class = $this->objectCollection::OBJECT_CLASS;
        foreach ($plan->events() as $position => $event) {
            yield $class::fromEvent($recordId, $position, $event);
        }
    }
}
