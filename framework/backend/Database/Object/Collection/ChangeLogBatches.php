<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Hilos\Database\Context\HilosDbContext;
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
}
