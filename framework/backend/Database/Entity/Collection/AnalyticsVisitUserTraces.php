<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Collection;

use ArrayAccess;
use Hilos\Database\Entity\Item\AnalyticsVisitUserTrace as EntityAnalyticsVisitUserTrace;
use IteratorAggregate;

/**
 * @extends EntityCollection<EntityAnalyticsVisitUserTrace>
 * @implements IteratorAggregate<int|string, EntityAnalyticsVisitUserTrace>
 * @implements ArrayAccess<int|string, EntityAnalyticsVisitUserTrace>
 */
class AnalyticsVisitUserTraces extends EntityCollection
{
    public const string ENTITY_CLASS = EntityAnalyticsVisitUserTrace::class;
}
