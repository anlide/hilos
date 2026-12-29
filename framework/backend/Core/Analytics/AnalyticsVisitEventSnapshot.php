<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** @internal */
final readonly class AnalyticsVisitEventSnapshot
{
    /**
     * @param AnalyticsVisitPublication $publication Availability and basis of this lookup
     * @param ?AnalyticsSectionVisit $visit Current readable visit
     * @param list<AnalyticsSectionVisitEvent> $events Events in canonical order
     * @param ?AnalyticsVisitCount $total Bounded event total, absent when there is no readable visit
     * @param ?int $rowsBefore Window position, available only with an exact event total
     */
    public function __construct(
        public AnalyticsVisitPublication $publication,
        public ?AnalyticsSectionVisit $visit = null,
        public array $events = [],
        public ?AnalyticsVisitCount $total = null,
        public ?int $rowsBefore = null,
    ) {
    }
}
