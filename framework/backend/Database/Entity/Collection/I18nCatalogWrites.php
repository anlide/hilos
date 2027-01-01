<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Collection;

use Hilos\Database\Entity\Item\I18nCatalogWrite as EntityI18nCatalogWrite;

/** @extends EntityCollection<EntityI18nCatalogWrite> */
class I18nCatalogWrites extends EntityCollection
{
    public const string ENTITY_CLASS = EntityI18nCatalogWrite::class;
}
