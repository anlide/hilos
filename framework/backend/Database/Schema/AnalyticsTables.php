<?php

declare(strict_types=1);

namespace Hilos\Database\Schema;

use Hilos\Database\Entity\Item\AnalyticsVisitAnchor;
use Hilos\Database\Entity\Item\AnalyticsVisitEvent;
use Hilos\Database\Entity\Item\AnalyticsVisitHead;
use Hilos\Database\Entity\Item\AnalyticsVisitHold;
use Hilos\Database\Entity\Item\AnalyticsVisitRecord;
use Hilos\Database\Entity\Item\AnalyticsVisitSlice;
use Hilos\Database\Entity\Item\AnalyticsVisitSnapshot;
use Hilos\Database\Entity\Item\AnalyticsVisitUserTrace;
use Hilos\Database\Entity\Item\Entity;

/** Source facts and calculated visits share one schema unit. */
final class AnalyticsTables
{
    /** @var array<string, class-string<Entity>> Primary visit tables in creation order, including when analytics is off */
    public const array VISIT_ENTITIES = [
        AnalyticsVisitHead::_table => AnalyticsVisitHead::class,
        AnalyticsVisitSnapshot::_table => AnalyticsVisitSnapshot::class,
        AnalyticsVisitRecord::_table => AnalyticsVisitRecord::class,
        AnalyticsVisitEvent::_table => AnalyticsVisitEvent::class,
        AnalyticsVisitAnchor::_table => AnalyticsVisitAnchor::class,
        AnalyticsVisitHold::_table => AnalyticsVisitHold::class,
        AnalyticsVisitUserTrace::_table => AnalyticsVisitUserTrace::class,
        AnalyticsVisitSlice::_table => AnalyticsVisitSlice::class,
    ];

    /** @return list<string> Tables in the aggregate stub's creation order */
    public static function tables(): array
    {
        return [...FrameworkTablesWithoutEntity::analyticsTables(), ...array_keys(self::VISIT_ENTITIES)];
    }
}
