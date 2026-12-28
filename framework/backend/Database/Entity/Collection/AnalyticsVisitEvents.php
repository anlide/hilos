<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Collection;

use ArrayAccess;
use Hilos\Database\Entity\Item\AnalyticsVisitEvent as EntityAnalyticsVisitEvent;
use IteratorAggregate;

/**
 * @extends EntityCollection<EntityAnalyticsVisitEvent>
 * @implements IteratorAggregate<int|string, EntityAnalyticsVisitEvent>
 * @implements ArrayAccess<int|string, EntityAnalyticsVisitEvent>
 */
class AnalyticsVisitEvents extends EntityCollection
{
    public const string ENTITY_CLASS = EntityAnalyticsVisitEvent::class;
}
