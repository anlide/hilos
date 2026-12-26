<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** Source evidence retained with the reason it has no visit event. */
final readonly class AnalyticsVisitUnassignedFact
{
    public string $sourceKey;

    public function __construct(
        public AnalyticsVisitFact $fact,
        public AnalyticsVisitUnassignedReason $reason,
        public int $occurrence = 0,
    ) {
        $this->sourceKey = AnalyticsVisitEventOrder::sourceKey($fact);
    }
}
