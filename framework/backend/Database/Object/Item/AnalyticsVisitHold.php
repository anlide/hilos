<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Item;

use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\AnalyticsVisitHold as EntityAnalyticsVisitHold;
use Hilos\Database\Exception\PropertyNotAccessibleException;
use Hilos\Database\Object\Collection\AnalyticsVisitHolds as ObjectAnalyticsVisitHolds;

/**
 * @extends Object_<EntityAnalyticsVisitHold>
 * @property-read ?int $id
 * @property int $snapshotId
 * @property int $visitNo
 * @property string $participantKind
 * @property ?int $userId
 * @property ?int $subjectUserId
 * @property ?int $connectionId
 * @property ?int $startedTs
 * @property ?int $lastPresentTs
 * @property ?string $sourceKey
 */
class AnalyticsVisitHold extends Object_
{
    public const string ENTITY_CLASS = EntityAnalyticsVisitHold::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectAnalyticsVisitHolds::class;

    public const string id = 'id';
    public const string snapshotId = 'snapshotId';
    public const string visitNo = 'visitNo';
    public const string participantKind = 'participantKind';
    public const string userId = 'userId';
    public const string subjectUserId = 'subjectUserId';
    public const string connectionId = 'connectionId';
    public const string startedTs = 'startedTs';
    public const string lastPresentTs = 'lastPresentTs';
    public const string sourceKey = 'sourceKey';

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
            self::snapshotId => $this->entity->snapshot_id,
            self::visitNo => $this->entity->visit_no,
            self::participantKind => $this->entity->participant_kind,
            self::userId => $this->entity->user_id,
            self::subjectUserId => $this->entity->subject_user_id,
            self::connectionId => $this->entity->connection_id,
            self::startedTs => $this->entity->started_ts,
            self::lastPresentTs => $this->entity->last_present_ts,
            self::sourceKey => $this->entity->source_key,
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
            self::snapshotId => $this->entity->snapshot_id = $value,
            self::visitNo => $this->entity->visit_no = $value,
            self::participantKind => $this->entity->participant_kind = $value,
            self::userId => $this->entity->user_id = $value,
            self::subjectUserId => $this->entity->subject_user_id = $value,
            self::connectionId => $this->entity->connection_id = $value,
            self::startedTs => $this->entity->started_ts = $value,
            self::lastPresentTs => $this->entity->last_present_ts = $value,
            self::sourceKey => $this->entity->source_key = $value,
            default => parent::__set($property, $value),
        };
    }

    /** @return array<string, mixed> Scalar visit fields */
    public function toArray(): array
    {
        return [
            self::id => $this->entity->id,
            self::snapshotId => $this->entity->snapshot_id,
            self::visitNo => $this->entity->visit_no,
            self::participantKind => $this->entity->participant_kind,
            self::userId => $this->entity->user_id,
            self::subjectUserId => $this->entity->subject_user_id,
            self::connectionId => $this->entity->connection_id,
            self::startedTs => $this->entity->started_ts,
            self::lastPresentTs => $this->entity->last_present_ts,
            self::sourceKey => $this->entity->source_key,
        ];
    }
}
