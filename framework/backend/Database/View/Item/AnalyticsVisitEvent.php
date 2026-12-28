<?php

declare(strict_types=1);

namespace Hilos\Database\View\Item;

use Hilos\Core\Analytics\AnalyticsVisitEvent as CalculatedEvent;
use Hilos\Database\Actions\Item\AnalyticsVisitEventActions;
use Hilos\Database\Object\Item\AnalyticsVisitEvent as ObjectAnalyticsVisitEvent;
use Hilos\HilosException;

/**
 * @extends DbItem<ObjectAnalyticsVisitEvent>
 * @method __construct(ObjectAnalyticsVisitEvent $object)
 * @property-read AnalyticsVisitEventActions $actions
 * @property-read ?int $id
 * @property-read int $recordId
 * @property-read int $position
 * @property-read int $createdTs
 * @property-read string $kind
 * @property-read ?string $actionKey
 * @property-read ?string $actionName
 * @property-read ?string $pageKey
 * @property-read ?int $viewNo
 * @property-read ?string $pageOpeningKey
 * @property-read ?string $pageName
 * @property-read ?int $sessionId
 * @property-read ?int $userId
 * @property-read ?int $subjectUserId
 * @property-read ?int $occurrence
 */
class AnalyticsVisitEvent extends DbItem
{
    /**
     * @param int $position One-based position in the proposed visit
     * @param CalculatedEvent $event Event at that position
     * @return bool Whether the stored projection still agrees
     * @throws HilosException When the projection cannot be built
     */
    public function matchesEvent(int $position, CalculatedEvent $event): bool
    {
        $draft = $this->_object::fromEvent($this->recordId, $position, $event)->toArray();
        $draft[ObjectAnalyticsVisitEvent::id] = $this->id;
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
            ObjectAnalyticsVisitEvent::id => $this->_object->id,
            ObjectAnalyticsVisitEvent::recordId => $this->_object->recordId,
            ObjectAnalyticsVisitEvent::position => $this->_object->position,
            ObjectAnalyticsVisitEvent::createdTs => $this->_object->createdTs,
            ObjectAnalyticsVisitEvent::kind => $this->_object->kind,
            ObjectAnalyticsVisitEvent::actionKey => $this->_object->actionKey,
            ObjectAnalyticsVisitEvent::actionName => $this->_object->actionName,
            ObjectAnalyticsVisitEvent::pageKey => $this->_object->pageKey,
            ObjectAnalyticsVisitEvent::viewNo => $this->_object->viewNo,
            ObjectAnalyticsVisitEvent::pageOpeningKey => $this->_object->pageOpeningKey,
            ObjectAnalyticsVisitEvent::pageName => $this->_object->pageName,
            ObjectAnalyticsVisitEvent::sessionId => $this->_object->sessionId,
            ObjectAnalyticsVisitEvent::userId => $this->_object->userId,
            ObjectAnalyticsVisitEvent::subjectUserId => $this->_object->subjectUserId,
            ObjectAnalyticsVisitEvent::occurrence => $this->_object->occurrence,
            default => parent::__get($name),
        };
    }
}
