<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Collection;

use ArrayAccess;
use Hilos\Database\Entity\Item\AnalyticsVisitHold as EntityAnalyticsVisitHold;
use IteratorAggregate;

/**
 * @extends EntityCollection<EntityAnalyticsVisitHold>
 * @implements IteratorAggregate<int|string, EntityAnalyticsVisitHold>
 * @implements ArrayAccess<int|string, EntityAnalyticsVisitHold>
 */
class AnalyticsVisitHolds extends EntityCollection
{
    public const string ENTITY_CLASS = EntityAnalyticsVisitHold::class;
}
