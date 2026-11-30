<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Collection;

use ArrayAccess;
use Hilos\Database\Entity\Item\ChangeLogBatch as EntityChangeLogBatch;
use IteratorAggregate;

/**
 * @extends EntityCollection<EntityChangeLogBatch>
 * @implements IteratorAggregate<int|string, EntityChangeLogBatch>
 * @implements ArrayAccess<int|string, EntityChangeLogBatch>
 */
class ChangeLogBatches extends EntityCollection
{
    public const string ENTITY_CLASS = EntityChangeLogBatch::class;
}
