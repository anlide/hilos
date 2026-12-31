<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** @internal */
final readonly class AnalyticsPersonVisitHistory
{
    /**
     * @param AnalyticsVisitPublication $publication Availability and accepted generation
     * @param ?bool $hasVisits True with a proven visit, false with a proven absence, null while unknown
     */
    public function __construct(
        public AnalyticsVisitPublication $publication,
        public ?bool $hasVisits = null,
    ) {
    }
}
