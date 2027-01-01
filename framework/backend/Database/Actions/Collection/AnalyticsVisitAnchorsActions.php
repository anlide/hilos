<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Collection;

use Generator;
use Hilos\Core\Analytics\AnalyticsVisitPlan;
use Hilos\Core\Analytics\AnalyticsVisitStoredPlan;
use Hilos\Database\Object\Collection\AnalyticsVisitAnchors as ObjectAnalyticsVisitAnchors;
use Hilos\Database\Object\Item\AnalyticsVisitAnchor as ObjectAnalyticsVisitAnchor;
use Hilos\Database\View\Collection\AnalyticsVisitAnchors as DbCollectionAnalyticsVisitAnchors;
use Hilos\Database\View\Item\AnalyticsVisitAnchor;
use Hilos\HilosException;

/**
 * @extends DbActions<AnalyticsVisitAnchor, ObjectAnalyticsVisitAnchors>
 * @property-read DbCollectionAnalyticsVisitAnchors $collection
 * @property-read ObjectAnalyticsVisitAnchors $objectCollection
 */
class AnalyticsVisitAnchorsActions extends DbActions
{
    use InsertsVisitRows;

    /**
     * @param int $recordId Visit in the new version
     * @param AnalyticsVisitPlan|AnalyticsVisitStoredPlan $plan Definite visit including evidence without activity
     * @throws HilosException When the grant, insert or announcement fails
     */
    public function stage(int $recordId, AnalyticsVisitPlan|AnalyticsVisitStoredPlan $plan): void
    {
        $this->insertVisitRows($this->anchors($recordId, $plan));
    }

    /**
     * @param int $recordId Visit in the new version
     * @param AnalyticsVisitPlan|AnalyticsVisitStoredPlan $plan Definite visit including evidence without activity
     * @return Generator<int, ObjectAnalyticsVisitAnchor> Contributing connections
     * @throws HilosException When the collection or draft cannot be bound
     */
    private function anchors(int $recordId, AnalyticsVisitPlan|AnalyticsVisitStoredPlan $plan): Generator
    {
        if ($plan instanceof AnalyticsVisitStoredPlan) {
            foreach ($plan->anchors as $source) {
                $row = $this->copyVisitRow($source);
                $row->recordId = $recordId;
                yield $row;
            }
            return;
        }
        $class = $this->objectCollection::OBJECT_CLASS;
        foreach ($plan->anchors as $segment) {
            $anchor = $class::create();
            $anchor->recordId = $recordId;
            $anchor->connectionId = $segment->connectionId;
            $anchor->startedTs = $segment->startedTs;
            $anchor->lastPresentTs = $segment->lastPresentTs;
            yield $anchor;
        }
    }
}
