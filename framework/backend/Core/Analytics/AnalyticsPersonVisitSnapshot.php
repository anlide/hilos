<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** @internal */
final readonly class AnalyticsPersonVisitSnapshot
{
    /**
     * @param AnalyticsVisitPublication $publication Availability and accepted generation
     * @param list<AnalyticsSectionVisit> $visits Proven visits of the actor in canonical order
     * @param ?AnalyticsVisitCount $total Bounded total, absent when unknown or withheld
     * @param ?int $rowsBefore Window position, available only with an exact total
     */
    public function __construct(
        public AnalyticsVisitPublication $publication,
        public array $visits = [],
        public ?AnalyticsVisitCount $total = null,
        public ?int $rowsBefore = null,
    ) {
    }
}
