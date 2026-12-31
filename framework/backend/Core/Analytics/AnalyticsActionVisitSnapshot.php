<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** @internal */
final readonly class AnalyticsActionVisitSnapshot
{
    /**
     * @param AnalyticsVisitPublication $publication Availability of visit evidence for this session
     * @param list<AnalyticsActionVisit> $actions Session actions in the requested canonical order
     * @param AnalyticsVisitCount $total Bounded count of actions regardless of publication state
     * @param ?int $rowsBefore Window position, available only with an exact total
     */
    public function __construct(
        public AnalyticsVisitPublication $publication,
        public array $actions,
        public AnalyticsVisitCount $total,
        public ?int $rowsBefore = null,
    ) {
    }
}
