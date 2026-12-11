<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Collection;

use Hilos\Database\Entity\Item\ContactBlock as EntityContactBlock;

/** @extends EntityCollection<EntityContactBlock> */
class ContactBlocks extends EntityCollection
{
    public const string ENTITY_CLASS = EntityContactBlock::class;
}
