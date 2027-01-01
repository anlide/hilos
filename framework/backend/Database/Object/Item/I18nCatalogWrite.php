<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Item;

use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\I18nCatalogWrite as EntityI18nCatalogWrite;
use Hilos\Database\Exception\PropertyNotAccessibleException;
use Hilos\Database\Object\Collection\I18nCatalogWrites as ObjectI18nCatalogWrites;

/**
 * @extends Object_<EntityI18nCatalogWrite>
 * @property-read int $id
 * @property-read string $operationId
 * @property-read string $kind
 * @property-read ?int $historyId
 * @property-read ?string $holderId
 */
class I18nCatalogWrite extends Object_
{
    public const string ENTITY_CLASS = EntityI18nCatalogWrite::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectI18nCatalogWrites::class;

    public const string id = 'id';
    public const string operationId = 'operationId';
    public const string kind = 'kind';
    public const string historyId = 'historyId';
    public const string holderId = 'holderId';

    /**
     * @param string $property Scalar property name
     * @return mixed Stored value
     * @throws DatabaseException When the Entity is accessed directly
     * @throws PropertyNotAccessibleException When the property is unknown
     */
    public function __get(string $property): mixed
    {
        return match ($property) {
            self::id => $this->entity->id,
            self::operationId => $this->entity->operation_id,
            self::kind => $this->entity->kind,
            self::historyId => $this->entity->history_id,
            self::holderId => $this->entity->holder_id,
            default => parent::__get($property),
        };
    }

    /** @return array<string, mixed> Stored fields with Object keys */
    public function toArray(): array
    {
        return [
            self::id => $this->entity->id,
            self::operationId => $this->entity->operation_id,
            self::kind => $this->entity->kind,
            self::historyId => $this->entity->history_id,
            self::holderId => $this->entity->holder_id,
        ];
    }
}
