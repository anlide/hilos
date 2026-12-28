<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Collection;

use ArrayAccess;
use Hilos\Database\Entity\Item\AnalyticsVisitAnchor as EntityAnalyticsVisitAnchor;
use IteratorAggregate;

/**
 * @extends EntityCollection<EntityAnalyticsVisitAnchor>
 * @implements IteratorAggregate<int|string, EntityAnalyticsVisitAnchor>
 * @implements ArrayAccess<int|string, EntityAnalyticsVisitAnchor>
 */
class AnalyticsVisitAnchors extends EntityCollection
{
    public const string ENTITY_CLASS = EntityAnalyticsVisitAnchor::class;
}
