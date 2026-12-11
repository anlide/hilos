<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Collection;

use Hilos\Database\Entity\Item\Contact as EntityContact;

/** @extends EntityCollection<EntityContact> */
class Contacts extends EntityCollection
{
    public const string ENTITY_CLASS = EntityContact::class;
}
