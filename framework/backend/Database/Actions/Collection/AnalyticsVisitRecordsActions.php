<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Collection;

use Generator;
use Hilos\Core\Analytics\AnalyticsVisitPlan;
use Hilos\Core\Analytics\AnalyticsVisitStoredPlan;
use Hilos\Database\Entity\Item\AnalyticsVisitRecord as EntityAnalyticsVisitRecord;
use Hilos\Database\Object\Collection\AnalyticsVisitRecords as ObjectAnalyticsVisitRecords;
use Hilos\Database\Object\Item\AnalyticsVisitRecord as ObjectAnalyticsVisitRecord;
use Hilos\Database\View\Collection\AnalyticsVisitRecords as DbCollectionAnalyticsVisitRecords;
use Hilos\Database\View\Item\AnalyticsVisitRecord;
use Hilos\HilosException;

/**
 * @extends DbActions<AnalyticsVisitRecord, ObjectAnalyticsVisitRecords>
 * @property-read DbCollectionAnalyticsVisitRecords $collection
 * @property-read ObjectAnalyticsVisitRecords $objectCollection
 */
class AnalyticsVisitRecordsActions extends DbActions
{
    use InsertsVisitRows;

    /**
     * @param int $snapshotId Session version for this history
     * @param array<int, AnalyticsVisitPlan|AnalyticsVisitStoredPlan> $plans Timeline indexed by allocated visit number
     * @return array<int, int> Record ids by visit number
     * @throws HilosException When the grant, insert or announcement fails
     */
    public function stage(int $snapshotId, array $plans): array
    {
        return $this->insertVisitRows($this->records($snapshotId, $plans), EntityAnalyticsVisitRecord::visit_no);
    }

    /**
     * @param int $snapshotId Session version for this history
     * @param array<int, AnalyticsVisitPlan|AnalyticsVisitStoredPlan> $plans Timeline indexed by allocated visit number
     * @return Generator<int, ObjectAnalyticsVisitRecord> Definite visit drafts
     * @throws HilosException When the collection or draft cannot be bound
     */
    private function records(int $snapshotId, array $plans): Generator
    {
        $class = $this->objectCollection::OBJECT_CLASS;
        foreach ($plans as $number => $plan) {
            if ($plan instanceof AnalyticsVisitStoredPlan) {
                $row = $this->copyVisitRow($plan->record);
                $row->snapshotId = $snapshotId;
                yield $row;
                continue;
            }
            yield $class::fromPlan($snapshotId, $number, $plan);
        }
    }
}
