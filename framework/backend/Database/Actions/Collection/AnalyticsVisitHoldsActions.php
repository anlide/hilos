<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Collection;

use Generator;
use Hilos\Core\Analytics\AnalyticsPresenceSegment;
use Hilos\Core\Analytics\AnalyticsVisitHoldPlan;
use Hilos\Database\Object\Collection\AnalyticsVisitHolds as ObjectAnalyticsVisitHolds;
use Hilos\Database\Object\Item\AnalyticsVisitHold as ObjectAnalyticsVisitHold;
use Hilos\Database\Object\Item\AnalyticsVisitRecord as ObjectAnalyticsVisitRecord;
use Hilos\Database\View\Collection\AnalyticsVisitHolds as DbCollectionAnalyticsVisitHolds;
use Hilos\Database\View\Item\AnalyticsVisitHold;
use Hilos\HilosException;

/**
 * @extends DbActions<AnalyticsVisitHold, ObjectAnalyticsVisitHolds>
 * @property-read DbCollectionAnalyticsVisitHolds $collection
 * @property-read ObjectAnalyticsVisitHolds $objectCollection
 */
class AnalyticsVisitHoldsActions extends DbActions
{
    use InsertsVisitRows;

    /**
     * @param int $snapshotId Session version retaining the numbers
     * @param AnalyticsVisitHoldPlan ...$holds One witness per row
     * @throws HilosException When the grant, insert or announcement fails
     */
    public function stage(int $snapshotId, AnalyticsVisitHoldPlan ...$holds): void
    {
        $this->insertVisitRows($this->drafts($snapshotId, ...$holds));
    }

    /**
     * @param int $snapshotId Session version
     * @param AnalyticsVisitHoldPlan ...$holds Validated witnesses
     * @return Generator<int, ObjectAnalyticsVisitHold> Rows without event content
     * @throws HilosException When the collection or draft cannot be bound
     */
    private function drafts(int $snapshotId, AnalyticsVisitHoldPlan ...$holds): Generator
    {
        $class = $this->objectCollection::OBJECT_CLASS;
        foreach ($holds as $hold) {
            $row = $class::create();
            $row->snapshotId = $snapshotId;
            $row->visitNo = $hold->visitNo;
            $row->participantKind = $hold->participant?->kind->value ?? ObjectAnalyticsVisitRecord::UNKNOWN_PARTICIPANT;
            $row->userId = $hold->participant?->userId;
            $row->subjectUserId = $hold->participant?->subjectUserId;
            if ($hold->evidence instanceof AnalyticsPresenceSegment) {
                $row->connectionId = $hold->evidence->connectionId;
                $row->startedTs = $hold->evidence->startedTs;
                $row->lastPresentTs = $hold->evidence->lastPresentTs;
            } else {
                $row->sourceKey = $hold->evidence;
            }
            yield $row;
        }
    }
}
