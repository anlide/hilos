<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** @internal */
final readonly class AnalyticsVisitPeopleSnapshot
{
    /**
     * @param int $asOfTs Inclusive request cutoff in epoch milliseconds
     * @param ?AnalyticsVisitPublication $publication Publication state, absent for a cold request
     * @param list<AnalyticsVisitPerson> $people Proven people in canonical order
     * @param ?AnalyticsVisitPeriodCounts $counts People totals when a publication can be read
     * @param ?AnalyticsVisitCount $total Selected period total, absent when unknown or withheld
     * @param ?int $rowsBefore Window position, available only with an exact selected total
     */
    public function __construct(
        public int $asOfTs,
        public ?AnalyticsVisitPublication $publication = null,
        public array $people = [],
        public ?AnalyticsVisitPeriodCounts $counts = null,
        public ?AnalyticsVisitCount $total = null,
        public ?int $rowsBefore = null,
    ) {
    }
}
