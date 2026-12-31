<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Item;

use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\AnalyticsVisitUserTrace as EntityAnalyticsVisitUserTrace;
use Hilos\Database\Exception\PropertyNotAccessibleException;
use Hilos\Database\Object\Collection\AnalyticsVisitUserTraces as ObjectAnalyticsVisitUserTraces;

/**
 * @extends Object_<EntityAnalyticsVisitUserTrace>
 * @property-read ?int $id
 * @property int $snapshotId
 * @property int $userId
 */
class AnalyticsVisitUserTrace extends Object_
{
    public const string ENTITY_CLASS = EntityAnalyticsVisitUserTrace::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectAnalyticsVisitUserTraces::class;

    public const string id = 'id';
    public const string snapshotId = 'snapshotId';
    public const string userId = 'userId';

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
            self::userId => $this->entity->user_id,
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
            self::userId => $this->entity->user_id = $value,
            default => parent::__set($property, $value),
        };
    }

    /** @return array<string, mixed> Scalar trace fields */
    public function toArray(): array
    {
        return [
            self::id => $this->entity->id,
            self::snapshotId => $this->entity->snapshot_id,
            self::userId => $this->entity->user_id,
        ];
    }
}
