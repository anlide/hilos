<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * Result of one internal visit-number lookup.
 *
 * @internal
 */
final readonly class AnalyticsVisitDetail
{
    /**
     * @param AnalyticsVisitPublication $publication Availability and basis of this lookup
     * @param ?AnalyticsSectionVisit $visit A readable visit matching the requested number
     */
    public function __construct(
        public AnalyticsVisitPublication $publication,
        public ?AnalyticsSectionVisit $visit = null,
    ) {
    }
}
