<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Item;

use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\AnalyticsVisitSnapshot as EntityAnalyticsVisitSnapshot;
use Hilos\Database\Exception\PropertyNotAccessibleException;
use Hilos\Database\Object\Collection\AnalyticsVisitSnapshots as ObjectAnalyticsVisitSnapshots;

/**
 * @extends Object_<EntityAnalyticsVisitSnapshot>
 * @property-read ?int $id
 * @property ?int $browserSessionId
 * @property int $fromGeneration
 * @property ?int $untilGeneration
 * @property int $observedInputId
 * @property bool $incomplete
 * @property bool $undecided
 * @property bool $needsLiveness
 * @property bool $hasProvisional
 * @property ?int $userTraceCount
 * @property ?int $cubeSliceCount
 */
class AnalyticsVisitSnapshot extends Object_
{
    public const string ENTITY_CLASS = EntityAnalyticsVisitSnapshot::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectAnalyticsVisitSnapshots::class;

    public const string id = 'id';
    public const string browserSessionId = 'browserSessionId';
    public const string fromGeneration = 'fromGeneration';
    public const string untilGeneration = 'untilGeneration';
    public const string observedInputId = 'observedInputId';
    public const string incomplete = 'incomplete';
    public const string undecided = 'undecided';
    public const string needsLiveness = 'needsLiveness';
    public const string hasProvisional = 'hasProvisional';
    public const string userTraceCount = 'userTraceCount';
    public const string cubeSliceCount = 'cubeSliceCount';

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
            self::browserSessionId => $this->entity->browser_session_id,
            self::fromGeneration => $this->entity->from_generation,
            self::untilGeneration => $this->entity->until_generation,
            self::observedInputId => $this->entity->observed_input_id,
            self::incomplete => $this->entity->incomplete,
            self::undecided => $this->entity->undecided,
            self::needsLiveness => $this->entity->needs_liveness,
            self::hasProvisional => $this->entity->has_provisional,
            self::userTraceCount => $this->entity->user_trace_count,
            self::cubeSliceCount => $this->entity->cube_slice_count,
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
            self::browserSessionId => $this->entity->browser_session_id = $value,
            self::fromGeneration => $this->entity->from_generation = $value,
            self::untilGeneration => $this->entity->until_generation = $value,
            self::observedInputId => $this->entity->observed_input_id = $value,
            self::incomplete => $this->entity->incomplete = $value,
            self::undecided => $this->entity->undecided = $value,
            self::needsLiveness => $this->entity->needs_liveness = $value,
            self::hasProvisional => $this->entity->has_provisional = $value,
            self::userTraceCount => $this->entity->user_trace_count = $value,
            self::cubeSliceCount => $this->entity->cube_slice_count = $value,
            default => parent::__set($property, $value),
        };
    }

    /** @return array<string, mixed> Scalar visit fields */
    public function toArray(): array
    {
        return [
            self::id => $this->entity->id,
            self::browserSessionId => $this->entity->browser_session_id,
            self::fromGeneration => $this->entity->from_generation,
            self::untilGeneration => $this->entity->until_generation,
            self::observedInputId => $this->entity->observed_input_id,
            self::incomplete => $this->entity->incomplete,
            self::undecided => $this->entity->undecided,
            self::needsLiveness => $this->entity->needs_liveness,
            self::hasProvisional => $this->entity->has_provisional,
            self::userTraceCount => $this->entity->user_trace_count,
            self::cubeSliceCount => $this->entity->cube_slice_count,
        ];
    }
}
