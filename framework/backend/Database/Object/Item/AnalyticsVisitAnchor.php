<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Item;

use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\AnalyticsVisitAnchor as EntityAnalyticsVisitAnchor;
use Hilos\Database\Exception\PropertyNotAccessibleException;
use Hilos\Database\Object\Collection\AnalyticsVisitAnchors as ObjectAnalyticsVisitAnchors;

/**
 * @extends Object_<EntityAnalyticsVisitAnchor>
 * @property-read ?int $id
 * @property int $recordId
 * @property int $connectionId
 * @property ?int $startedTs
 * @property ?int $lastPresentTs
 */
class AnalyticsVisitAnchor extends Object_
{
    public const string ENTITY_CLASS = EntityAnalyticsVisitAnchor::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectAnalyticsVisitAnchors::class;

    public const string id = 'id';
    public const string recordId = 'recordId';
    public const string connectionId = 'connectionId';
    public const string startedTs = 'startedTs';
    public const string lastPresentTs = 'lastPresentTs';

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
            self::connectionId => $this->entity->connection_id,
            self::startedTs => $this->entity->started_ts,
            self::lastPresentTs => $this->entity->last_present_ts,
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
            self::connectionId => $this->entity->connection_id = $value,
            self::startedTs => $this->entity->started_ts = $value,
            self::lastPresentTs => $this->entity->last_present_ts = $value,
            default => parent::__set($property, $value),
        };
    }

    /** @return array<string, mixed> Scalar visit fields */
    public function toArray(): array
    {
        return [
            self::id => $this->entity->id,
            self::recordId => $this->entity->record_id,
            self::connectionId => $this->entity->connection_id,
            self::startedTs => $this->entity->started_ts,
            self::lastPresentTs => $this->entity->last_present_ts,
        ];
    }
}
