<?php

declare(strict_types=1);

namespace Hilos\Database\View\Item;

use Hilos\Database\Actions\Item\AnalyticsVisitSnapshotActions;
use Hilos\Database\Object\Item\AnalyticsVisitSnapshot as ObjectAnalyticsVisitSnapshot;
use Hilos\HilosException;

/**
 * @extends DbItem<ObjectAnalyticsVisitSnapshot>
 * @method __construct(ObjectAnalyticsVisitSnapshot $object)
 * @property-read AnalyticsVisitSnapshotActions $actions
 * @property-read ?int $id
 * @property-read ?int $browserSessionId
 * @property-read int $fromGeneration
 * @property-read ?int $untilGeneration
 * @property-read int $observedInputId
 * @property-read bool $incomplete
 * @property-read bool $undecided
 * @property-read bool $needsLiveness
 * @property-read bool $hasProvisional
 * @property-read ?int $userTraceCount
 * @property-read ?int $cubeSliceCount
 */
class AnalyticsVisitSnapshot extends DbItem
{
    /**
     * @param string $name Scalar field or inherited item property
     * @return mixed Stored value or inherited property
     * @throws HilosException When the property cannot be read
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            ObjectAnalyticsVisitSnapshot::id => $this->_object->id,
            ObjectAnalyticsVisitSnapshot::browserSessionId => $this->_object->browserSessionId,
            ObjectAnalyticsVisitSnapshot::fromGeneration => $this->_object->fromGeneration,
            ObjectAnalyticsVisitSnapshot::untilGeneration => $this->_object->untilGeneration,
            ObjectAnalyticsVisitSnapshot::observedInputId => $this->_object->observedInputId,
            ObjectAnalyticsVisitSnapshot::incomplete => $this->_object->incomplete,
            ObjectAnalyticsVisitSnapshot::undecided => $this->_object->undecided,
            ObjectAnalyticsVisitSnapshot::needsLiveness => $this->_object->needsLiveness,
            ObjectAnalyticsVisitSnapshot::hasProvisional => $this->_object->hasProvisional,
            ObjectAnalyticsVisitSnapshot::userTraceCount => $this->_object->userTraceCount,
            ObjectAnalyticsVisitSnapshot::cubeSliceCount => $this->_object->cubeSliceCount,
            default => parent::__get($name),
        };
    }
}
