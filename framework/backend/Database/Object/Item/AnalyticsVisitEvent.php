<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Item;

use Hilos\Core\Analytics\AnalyticsVisitEvent as CalculatedEvent;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\AnalyticsVisitEvent as EntityAnalyticsVisitEvent;
use Hilos\Database\Exception\PropertyNotAccessibleException;
use Hilos\Database\Object\Collection\AnalyticsVisitEvents as ObjectAnalyticsVisitEvents;

/**
 * @extends Object_<EntityAnalyticsVisitEvent>
 * @property-read ?int $id
 * @property int $recordId
 * @property int $position
 * @property int $createdTs
 * @property string $kind
 * @property ?string $actionKey
 * @property ?string $actionName
 * @property ?string $pageKey
 * @property ?int $viewNo
 * @property ?string $pageOpeningKey
 * @property ?string $pageName
 * @property ?int $sessionId
 * @property ?int $userId
 * @property ?int $subjectUserId
 * @property ?int $occurrence
 */
class AnalyticsVisitEvent extends Object_
{
    public const string ENTITY_CLASS = EntityAnalyticsVisitEvent::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectAnalyticsVisitEvents::class;

    public const string id = 'id';
    public const string recordId = 'recordId';
    public const string position = 'position';
    public const string createdTs = 'createdTs';
    public const string kind = 'kind';
    public const string actionKey = 'actionKey';
    public const string actionName = 'actionName';
    public const string pageKey = 'pageKey';
    public const string viewNo = 'viewNo';
    public const string pageOpeningKey = 'pageOpeningKey';
    public const string pageName = 'pageName';
    public const string sessionId = 'sessionId';
    public const string userId = 'userId';
    public const string subjectUserId = 'subjectUserId';
    public const string occurrence = 'occurrence';

    /**
     * The fact factories leave fields of other kinds null. Only boundaries carry an occurrence.
     *
     * @param int $recordId Stored visit
     * @param int $position One-based position in this visit
     * @param CalculatedEvent $event Attributed source event
     * @return static Event draft without the source payload
     * @throws DatabaseException When the draft cannot be bound
     */
    public static function fromEvent(int $recordId, int $position, CalculatedEvent $event): static
    {
        $fact = $event->fact;
        $row = static::create();
        $row->recordId = $recordId;
        $row->position = $position;
        $row->createdTs = $fact->ts;
        $row->kind = $fact->kind->value;
        $row->actionKey = $fact->actionKey;
        $row->actionName = $fact->actionName;
        $row->pageKey = $fact->pageKey;
        $row->viewNo = $fact->viewNo;
        $row->pageOpeningKey = $fact->pageOpeningKey;
        $row->pageName = $fact->pageName;
        $row->sessionId = $fact->sessionId;
        $row->userId = $fact->userId;
        $row->subjectUserId = $fact->subjectUserId;
        $row->occurrence = $fact->userId === null ? null : $event->occurrence;
        return $row;
    }

    /**
     * @param string $property Scalar property name
     * @return mixed Stored value
     * @throws DatabaseException When the entity is misconfigured
     * @throws PropertyNotAccessibleException When the property is unknown
     */
    public function __get(string $property): mixed
    {
        return match ($property) {
            self::id => $this->entity->id,
            self::recordId => $this->entity->record_id,
            self::position => $this->entity->position,
            self::createdTs => $this->entity->created_ts,
            self::kind => $this->entity->kind,
            self::actionKey => $this->entity->action_key,
            self::actionName => $this->entity->action_name,
            self::pageKey => $this->entity->page_key,
            self::viewNo => $this->entity->view_no,
            self::pageOpeningKey => $this->entity->page_opening_key,
            self::pageName => $this->entity->page_name,
            self::sessionId => $this->entity->session_id,
            self::userId => $this->entity->user_id,
            self::subjectUserId => $this->entity->subject_user_id,
            self::occurrence => $this->entity->occurrence,
            default => parent::__get($property),
        };
    }

    /**
     * @param string $property Writable scalar property name
     * @param mixed $value Value of the declared field type
     * @throws DatabaseException When the property cannot be written
     */
    public function __set(string $property, mixed $value): void
    {
        match ($property) {
            self::recordId => $this->entity->record_id = $value,
            self::position => $this->entity->position = $value,
            self::createdTs => $this->entity->created_ts = $value,
            self::kind => $this->entity->kind = $value,
            self::actionKey => $this->entity->action_key = $value,
            self::actionName => $this->entity->action_name = $value,
            self::pageKey => $this->entity->page_key = $value,
            self::viewNo => $this->entity->view_no = $value,
            self::pageOpeningKey => $this->entity->page_opening_key = $value,
            self::pageName => $this->entity->page_name = $value,
            self::sessionId => $this->entity->session_id = $value,
            self::userId => $this->entity->user_id = $value,
            self::subjectUserId => $this->entity->subject_user_id = $value,
            self::occurrence => $this->entity->occurrence = $value,
            default => parent::__set($property, $value),
        };
    }

    /** @return array<string, mixed> Scalar visit fields */
    public function toArray(): array
    {
        return [
            self::id => $this->entity->id,
            self::recordId => $this->entity->record_id,
            self::position => $this->entity->position,
            self::createdTs => $this->entity->created_ts,
            self::kind => $this->entity->kind,
            self::actionKey => $this->entity->action_key,
            self::actionName => $this->entity->action_name,
            self::pageKey => $this->entity->page_key,
            self::viewNo => $this->entity->view_no,
            self::pageOpeningKey => $this->entity->page_opening_key,
            self::pageName => $this->entity->page_name,
            self::sessionId => $this->entity->session_id,
            self::userId => $this->entity->user_id,
            self::subjectUserId => $this->entity->subject_user_id,
            self::occurrence => $this->entity->occurrence,
        ];
    }
}
