<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Collection;

use ArrayAccess;
use Hilos\Database\Entity\Item\AnalyticsVisitHead as EntityAnalyticsVisitHead;
use IteratorAggregate;

/**
 * @extends EntityCollection<EntityAnalyticsVisitHead>
 * @implements IteratorAggregate<int|string, EntityAnalyticsVisitHead>
 * @implements ArrayAccess<int|string, EntityAnalyticsVisitHead>
 */
class AnalyticsVisitHeads extends EntityCollection
{
    public const string ENTITY_CLASS = EntityAnalyticsVisitHead::class;
}
