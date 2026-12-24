<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Item;

use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\WebauthnRp as EntityWebauthnRp;
use Hilos\Database\Object\Collection\WebauthnRps as ObjectWebauthnRps;

/**
 * Scalar record of the domain the installation registers passkeys under.
 *
 * The primary key is not generated: the one row is written with its id set.
 *
 * @extends Object_<EntityWebauthnRp>
 * @property int $id
 * @property string $rpId
 * @property string $environment
 */
class WebauthnRp extends Object_
{
    public const string ENTITY_CLASS = EntityWebauthnRp::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectWebauthnRps::class;
    public const string id = 'id';
    public const string rpId = 'rpId';
    public const string environment = 'environment';

    /**
     * @param string $property Scalar property name
     * @return mixed Stored field value
     * @throws DatabaseException When the property is unknown
     */
    public function __get(string $property): mixed
    {
        return match ($property) {
            self::id => $this->entity->id,
            self::rpId => $this->entity->rp_id,
            self::environment => $this->entity->environment,
            default => parent::__get($property),
        };
    }

    /**
     * @param string $property Writable scalar property name
     * @param mixed $value Value to persist
     * @throws DatabaseException When the property cannot be written
     */
    public function __set(string $property, mixed $value): void
    {
        match ($property) {
            self::id => $this->entity->id = (int)$value,
            self::rpId => $this->entity->rp_id = (string)$value,
            self::environment => $this->entity->environment = (string)$value,
            default => parent::__set($property, $value),
        };
    }

    /** @return array<string, mixed> Scalar record fields */
    public function toArray(): array
    {
        return [
            self::id => $this->entity->id,
            self::rpId => $this->entity->rp_id,
            self::environment => $this->entity->environment,
        ];
    }
}
