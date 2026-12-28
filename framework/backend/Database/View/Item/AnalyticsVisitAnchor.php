<?php

declare(strict_types=1);

namespace Hilos\Database\View\Item;

use Hilos\Database\Actions\Item\AnalyticsVisitAnchorActions;
use Hilos\Database\Object\Item\AnalyticsVisitAnchor as ObjectAnalyticsVisitAnchor;
use Hilos\HilosException;

/**
 * @extends DbItem<ObjectAnalyticsVisitAnchor>
 * @method __construct(ObjectAnalyticsVisitAnchor $object)
 * @property-read AnalyticsVisitAnchorActions $actions
 * @property-read ?int $id
 * @property-read int $recordId
 * @property-read int $connectionId
 * @property-read ?int $startedTs
 * @property-read ?int $lastPresentTs
 */
class AnalyticsVisitAnchor extends DbItem
{
    /**
     * @param string $name Scalar field or inherited item property
     * @return mixed Stored value or inherited property
     * @throws HilosException When the property cannot be read
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            ObjectAnalyticsVisitAnchor::id => $this->_object->id,
            ObjectAnalyticsVisitAnchor::recordId => $this->_object->recordId,
            ObjectAnalyticsVisitAnchor::connectionId => $this->_object->connectionId,
            ObjectAnalyticsVisitAnchor::startedTs => $this->_object->startedTs,
            ObjectAnalyticsVisitAnchor::lastPresentTs => $this->_object->lastPresentTs,
            default => parent::__get($name),
        };
    }
}
