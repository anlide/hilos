<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Collection\ChangeLogBatches as EntityChangeLogBatches;
use Hilos\Database\Object\Item\ChangeLogBatch as ObjectChangeLogBatch;
use Hilos\Database\Object\Objects;

/**
 * @extends Objects<ObjectChangeLogBatch>
 * @method ObjectChangeLogBatch|null first()
 * @method ObjectChangeLogBatch|null last()
 * @method ObjectChangeLogBatch|null get(int|string $key)
 * @method ObjectChangeLogBatch|null offsetGet(mixed $offset)
 */
class ChangeLogBatches extends Objects
{
    public const string OBJECT_CLASS = ObjectChangeLogBatch::class;
    public const string ENTITY_COLLECTION_CLASS = EntityChangeLogBatches::class;
    public const string COLLECTION_KEY = HilosDbContext::changeLogBatches;

    /**
     * A receipt month is text. The shared loader casts its key to int, and 2025-08 then reads as 2025.
     *
     * @param int|string|null $key UTC receipt month, or null when the caller has no key
     * @return ?ObjectChangeLogBatch Batch stored under that month, or null when the key is not a month
     * @throws DatabaseException When the batch cannot be read
     */
    protected function lazyLoadObject(int|string|null $key): ?ObjectChangeLogBatch
    {
        if (!is_string($key)) {
            return null;
        }
        $entity = static::entityClass()::getById($key);

        return $entity === null ? null : static::OBJECT_CLASS::fromEntity($entity);
    }
}
