<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Collection\ContactBlocks as EntityContactBlocks;
use Hilos\Database\Object\Item\ContactBlock as ObjectContactBlock;
use Hilos\Database\Object\Objects;

/**
 * Contact blocks for the public contacts page, loaded whole on first read.
 *
 * @extends Objects<ObjectContactBlock>
 * @method ObjectContactBlock|null first()
 * @method ObjectContactBlock|null last()
 * @method ObjectContactBlock|null get(int|string $key)
 * @method ObjectContactBlock|null offsetGet(mixed $offset)
 */
class ContactBlocks extends Objects
{
    public const string OBJECT_CLASS = ObjectContactBlock::class;
    public const string ENTITY_COLLECTION_CLASS = EntityContactBlocks::class;
    public const string COLLECTION_KEY = HilosDbContext::contactBlocks;
}
