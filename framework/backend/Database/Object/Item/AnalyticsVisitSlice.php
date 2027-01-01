<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Item;

use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\AnalyticsVisitSlice as EntityAnalyticsVisitSlice;
use Hilos\Database\Exception\PropertyNotAccessibleException;
use Hilos\Database\Object\Collection\AnalyticsVisitSlices as ObjectAnalyticsVisitSlices;

/**
 * @extends Object_<EntityAnalyticsVisitSlice>
 * @property-read ?int $id
 * @property int $snapshotId
 * @property int $visitSeq
 * @property int $startedTs
 * @property int $validFromTs
 * @property ?int $validUntilTs
 * @property string $participantGroup
 * @property string $endKind
 * @property ?int $endedTs
 * @property ?int $lastPresentTs
 * @property ?int $endedByTs
 * @property bool $incomplete
 */
class AnalyticsVisitSlice extends Object_
{
    public const string ENTITY_CLASS = EntityAnalyticsVisitSlice::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectAnalyticsVisitSlices::class;

    public const string id = 'id';
    public const string snapshotId = 'snapshotId';
    public const string visitSeq = 'visitSeq';
    public const string startedTs = 'startedTs';
    public const string validFromTs = 'validFromTs';
    public const string validUntilTs = 'validUntilTs';
    public const string participantGroup = 'participantGroup';
    public const string endKind = 'endKind';
    public const string endedTs = 'endedTs';
    public const string lastPresentTs = 'lastPresentTs';
    public const string endedByTs = 'endedByTs';
    public const string incomplete = 'incomplete';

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
            self::visitSeq => $this->entity->visit_seq,
            self::startedTs => $this->entity->started_ts,
            self::validFromTs => $this->entity->valid_from_ts,
            self::validUntilTs => $this->entity->valid_until_ts,
            self::participantGroup => $this->entity->participant_group,
            self::endKind => $this->entity->end_kind,
            self::endedTs => $this->entity->ended_ts,
            self::lastPresentTs => $this->entity->last_present_ts,
            self::endedByTs => $this->entity->ended_by_ts,
            self::incomplete => $this->entity->incomplete,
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
            self::visitSeq => $this->entity->visit_seq = $value,
            self::startedTs => $this->entity->started_ts = $value,
            self::validFromTs => $this->entity->valid_from_ts = $value,
            self::validUntilTs => $this->entity->valid_until_ts = $value,
            self::participantGroup => $this->entity->participant_group = $value,
            self::endKind => $this->entity->end_kind = $value,
            self::endedTs => $this->entity->ended_ts = $value,
            self::lastPresentTs => $this->entity->last_present_ts = $value,
            self::endedByTs => $this->entity->ended_by_ts = $value,
            self::incomplete => $this->entity->incomplete = $value,
            default => parent::__set($property, $value),
        };
    }

    /** @return array<string, mixed> Scalar visit fields */
    public function toArray(): array
    {
        return [
            self::id => $this->entity->id,
            self::snapshotId => $this->entity->snapshot_id,
            self::visitSeq => $this->entity->visit_seq,
            self::startedTs => $this->entity->started_ts,
            self::validFromTs => $this->entity->valid_from_ts,
            self::validUntilTs => $this->entity->valid_until_ts,
            self::participantGroup => $this->entity->participant_group,
            self::endKind => $this->entity->end_kind,
            self::endedTs => $this->entity->ended_ts,
            self::lastPresentTs => $this->entity->last_present_ts,
            self::endedByTs => $this->entity->ended_by_ts,
            self::incomplete => $this->entity->incomplete,
        ];
    }
}
