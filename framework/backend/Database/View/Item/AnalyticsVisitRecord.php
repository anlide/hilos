<?php

declare(strict_types=1);

namespace Hilos\Database\View\Item;

use Hilos\Core\Analytics\AnalyticsVisitPlan;
use Hilos\Database\Actions\Item\AnalyticsVisitRecordActions;
use Hilos\Database\Object\Item\AnalyticsVisitRecord as ObjectAnalyticsVisitRecord;
use Hilos\HilosException;

/**
 * @extends DbItem<ObjectAnalyticsVisitRecord>
 * @method __construct(ObjectAnalyticsVisitRecord $object)
 * @property-read AnalyticsVisitRecordActions $actions
 * @property-read ?int $id
 * @property-read int $snapshotId
 * @property-read int $visitNo
 * @property-read string $participantKind
 * @property-read ?int $userId
 * @property-read ?int $subjectUserId
 * @property-read int $startedTs
 * @property-read int $lastPresentTs
 * @property-read ?int $endedByTs
 * @property-read ?int $endedTs
 * @property-read string $endKind
 * @property-read bool $incomplete
 * @property-read int $viewCount
 * @property-read int $actionCount
 */
class AnalyticsVisitRecord extends DbItem
{
    /**
     * @param AnalyticsVisitPlan $plan Visit recalculated for liveness
     * @return bool Whether all record fields still agree before allocating any new number
     * @throws HilosException When the projection cannot be built
     */
    public function matchesPlan(AnalyticsVisitPlan $plan): bool
    {
        if ($plan->visitNo === null) {
            return false;
        }
        $draft = $this->_object::fromPlan($this->snapshotId, $plan->visitNo, $plan)->toArray();
        $draft[ObjectAnalyticsVisitRecord::id] = $this->id;
        return $this->toArray() === $draft;
    }

    /**
     * @param string $name Scalar field or inherited item property
     * @return mixed Stored value or inherited property
     * @throws HilosException When the property cannot be read
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            ObjectAnalyticsVisitRecord::id => $this->_object->id,
            ObjectAnalyticsVisitRecord::snapshotId => $this->_object->snapshotId,
            ObjectAnalyticsVisitRecord::visitNo => $this->_object->visitNo,
            ObjectAnalyticsVisitRecord::participantKind => $this->_object->participantKind,
            ObjectAnalyticsVisitRecord::userId => $this->_object->userId,
            ObjectAnalyticsVisitRecord::subjectUserId => $this->_object->subjectUserId,
            ObjectAnalyticsVisitRecord::startedTs => $this->_object->startedTs,
            ObjectAnalyticsVisitRecord::lastPresentTs => $this->_object->lastPresentTs,
            ObjectAnalyticsVisitRecord::endedByTs => $this->_object->endedByTs,
            ObjectAnalyticsVisitRecord::endedTs => $this->_object->endedTs,
            ObjectAnalyticsVisitRecord::endKind => $this->_object->endKind,
            ObjectAnalyticsVisitRecord::incomplete => $this->_object->incomplete,
            ObjectAnalyticsVisitRecord::viewCount => $this->_object->viewCount,
            ObjectAnalyticsVisitRecord::actionCount => $this->_object->actionCount,
            default => parent::__get($name),
        };
    }
}
