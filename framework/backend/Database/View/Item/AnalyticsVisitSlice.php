<?php

declare(strict_types=1);

namespace Hilos\Database\View\Item;

use Hilos\Database\Actions\Item\AnalyticsVisitSliceActions;
use Hilos\Database\Object\Item\AnalyticsVisitSlice as ObjectAnalyticsVisitSlice;
use Hilos\HilosException;

/**
 * @extends DbItem<ObjectAnalyticsVisitSlice>
 * @method __construct(ObjectAnalyticsVisitSlice $object)
 * @property-read AnalyticsVisitSliceActions $actions
 * @property-read ?int $id
 * @property-read int $snapshotId
 * @property-read int $visitSeq
 * @property-read int $startedTs
 * @property-read int $validFromTs
 * @property-read ?int $validUntilTs
 * @property-read string $participantGroup
 * @property-read string $endKind
 * @property-read ?int $endedTs
 * @property-read ?int $lastPresentTs
 * @property-read ?int $endedByTs
 * @property-read bool $incomplete
 */
class AnalyticsVisitSlice extends DbItem
{
    /**
     * @param string $name Scalar field or inherited item property
     * @return mixed Stored value or inherited property
     * @throws HilosException When the property cannot be read
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            ObjectAnalyticsVisitSlice::id => $this->_object->id,
            ObjectAnalyticsVisitSlice::snapshotId => $this->_object->snapshotId,
            ObjectAnalyticsVisitSlice::visitSeq => $this->_object->visitSeq,
            ObjectAnalyticsVisitSlice::startedTs => $this->_object->startedTs,
            ObjectAnalyticsVisitSlice::validFromTs => $this->_object->validFromTs,
            ObjectAnalyticsVisitSlice::validUntilTs => $this->_object->validUntilTs,
            ObjectAnalyticsVisitSlice::participantGroup => $this->_object->participantGroup,
            ObjectAnalyticsVisitSlice::endKind => $this->_object->endKind,
            ObjectAnalyticsVisitSlice::endedTs => $this->_object->endedTs,
            ObjectAnalyticsVisitSlice::lastPresentTs => $this->_object->lastPresentTs,
            ObjectAnalyticsVisitSlice::endedByTs => $this->_object->endedByTs,
            ObjectAnalyticsVisitSlice::incomplete => $this->_object->incomplete,
            default => parent::__get($name),
        };
    }
}
