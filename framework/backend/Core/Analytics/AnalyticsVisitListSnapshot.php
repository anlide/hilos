<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** @internal */
final readonly class AnalyticsVisitListSnapshot
{
    /**
     * @param AnalyticsPeriodFilter $filter Reader's calendar context
     * @param int $asOfTs Inclusive request cutoff in epoch milliseconds
     * @param ?AnalyticsVisitPublication $publication Publication state, absent for a cold request
     * @param list<AnalyticsSectionVisit> $visits Proven visits in canonical order
     * @param ?AnalyticsVisitPeriodCounts $counts Period totals when a publication can be read
     * @param ?AnalyticsVisitCount $total Selected period total, absent when unknown or withheld
     * @param ?int $rowsBefore Window position, available only with an exact selected total
     */
    public function __construct(
        public AnalyticsPeriodFilter $filter,
        public int $asOfTs,
        public ?AnalyticsVisitPublication $publication = null,
        public array $visits = [],
        public ?AnalyticsVisitPeriodCounts $counts = null,
        public ?AnalyticsVisitCount $total = null,
        public ?int $rowsBefore = null,
    ) {
    }
}
