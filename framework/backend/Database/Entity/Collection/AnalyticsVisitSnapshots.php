<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Collection;

use ArrayAccess;
use Hilos\Database\Entity\Item\AnalyticsVisitSnapshot as EntityAnalyticsVisitSnapshot;
use IteratorAggregate;

/**
 * @extends EntityCollection<EntityAnalyticsVisitSnapshot>
 * @implements IteratorAggregate<int|string, EntityAnalyticsVisitSnapshot>
 * @implements ArrayAccess<int|string, EntityAnalyticsVisitSnapshot>
 */
class AnalyticsVisitSnapshots extends EntityCollection
{
    public const string ENTITY_CLASS = EntityAnalyticsVisitSnapshot::class;
}
