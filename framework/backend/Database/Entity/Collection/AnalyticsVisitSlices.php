<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Collection;

use ArrayAccess;
use Hilos\Database\Entity\Item\AnalyticsVisitSlice as EntityAnalyticsVisitSlice;
use IteratorAggregate;

/**
 * @extends EntityCollection<EntityAnalyticsVisitSlice>
 * @implements IteratorAggregate<int|string, EntityAnalyticsVisitSlice>
 * @implements ArrayAccess<int|string, EntityAnalyticsVisitSlice>
 */
class AnalyticsVisitSlices extends EntityCollection
{
    public const string ENTITY_CLASS = EntityAnalyticsVisitSlice::class;
}
