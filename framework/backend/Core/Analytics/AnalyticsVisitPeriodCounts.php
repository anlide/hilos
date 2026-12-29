<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** @internal */
final readonly class AnalyticsVisitPeriodCounts
{
    /**
     * @param ?AnalyticsVisitCount $thisHour Hour total, null when undecidable
     * @param ?AnalyticsVisitCount $today Day total, null when undecidable
     * @param ?AnalyticsVisitCount $thisWeek Week total, null when undecidable
     * @param ?AnalyticsVisitCount $anyTime All-time total, null when undecidable
     */
    public function __construct(
        public ?AnalyticsVisitCount $thisHour,
        public ?AnalyticsVisitCount $today,
        public ?AnalyticsVisitCount $thisWeek,
        public ?AnalyticsVisitCount $anyTime,
    ) {
    }
}
