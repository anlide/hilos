<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Collection;

use Hilos\Database\Entity\Item\LlmProviderKey as EntityLlmProviderKey;

/** @extends EntityCollection<EntityLlmProviderKey> */
class LlmProviderKeys extends EntityCollection
{
    public const string ENTITY_CLASS = EntityLlmProviderKey::class;
}
