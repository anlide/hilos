<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Collection;

use ArrayAccess;
use Hilos\Database\Entity\Item\AnalyticsVisitRecord as EntityAnalyticsVisitRecord;
use IteratorAggregate;

/**
 * @extends EntityCollection<EntityAnalyticsVisitRecord>
 * @implements IteratorAggregate<int|string, EntityAnalyticsVisitRecord>
 * @implements ArrayAccess<int|string, EntityAnalyticsVisitRecord>
 */
class AnalyticsVisitRecords extends EntityCollection
{
    public const string ENTITY_CLASS = EntityAnalyticsVisitRecord::class;
}
