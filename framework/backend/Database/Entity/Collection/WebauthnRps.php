<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Collection;

use Hilos\Database\Entity\Item\WebauthnRp as EntityWebauthnRp;

/** @extends EntityCollection<EntityWebauthnRp> */
class WebauthnRps extends EntityCollection
{
    public const string ENTITY_CLASS = EntityWebauthnRp::class;
}
