<?php

declare(strict_types=1);

namespace Hilos\Database\View\Item;

use Hilos\Database\Actions\Item\AnalyticsVisitUserTraceActions;
use Hilos\Database\Object\Item\AnalyticsVisitUserTrace as ObjectAnalyticsVisitUserTrace;
use Hilos\HilosException;

/**
 * @extends DbItem<ObjectAnalyticsVisitUserTrace>
 * @method __construct(ObjectAnalyticsVisitUserTrace $object)
 * @property-read AnalyticsVisitUserTraceActions $actions
 * @property-read ?int $id
 * @property-read int $snapshotId
 * @property-read int $userId
 */
class AnalyticsVisitUserTrace extends DbItem
{
    /**
     * @param string $name Scalar field or inherited item property
     * @return mixed Stored value or inherited property
     * @throws HilosException When the property cannot be read
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            ObjectAnalyticsVisitUserTrace::id => $this->_object->id,
            ObjectAnalyticsVisitUserTrace::snapshotId => $this->_object->snapshotId,
            ObjectAnalyticsVisitUserTrace::userId => $this->_object->userId,
            default => parent::__get($name),
        };
    }
}
