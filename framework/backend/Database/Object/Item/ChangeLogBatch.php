<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Item;

use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\ChangeLogBatch as EntityChangeLogBatch;
use Hilos\Database\Object\Collection\ChangeLogBatches as ObjectChangeLogBatches;

/**
 * @extends Object_<EntityChangeLogBatch>
 *
 * @property-read string $month
 * @property-read string $state
 * @property-read bool $protected_from_night
 * @property-read int $entries
 * @property-read int $database_bytes
 * @property-read ?int $file_bytes
 */
class ChangeLogBatch extends Object_
{
    public const string ENTITY_CLASS = EntityChangeLogBatch::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectChangeLogBatches::class;

    public const string month = EntityChangeLogBatch::month;
    public const string state = EntityChangeLogBatch::state;
    public const string protected_from_night = EntityChangeLogBatch::protected_from_night;
    public const string entries = EntityChangeLogBatch::entries;
    public const string database_bytes = EntityChangeLogBatch::database_bytes;
    public const string file_bytes = EntityChangeLogBatch::file_bytes;

    /**
     * @param string $property Column name
     * @return mixed Scalar column value
     * @throws DatabaseException When the property does not exist or cannot be accessed
     */
    public function __get(string $property): mixed
    {
        return match ($property) {
            self::month => $this->entity->month,
            self::state => $this->entity->state,
            self::protected_from_night => $this->entity->protected_from_night,
            self::entries => $this->entity->entries,
            self::database_bytes => $this->entity->database_bytes,
            self::file_bytes => $this->entity->file_bytes,
            default => parent::__get($property),
        };
    }
}
