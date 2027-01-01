<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Collection;

use Hilos\Database\Entity\Item\I18nCatalogUpdate as EntityI18nCatalogUpdate;

/** @extends EntityCollection<EntityI18nCatalogUpdate> */
class I18nCatalogUpdates extends EntityCollection
{
    public const string ENTITY_CLASS = EntityI18nCatalogUpdate::class;
}
