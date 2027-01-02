<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** @internal One materialized portion. Only a ready page can establish an empty selection. */
final readonly class AnalyticsVisitSlicePage
{
    /** @var list<AnalyticsVisitSliceRow> States ordered by validity start and stored interval id */
    public array $rows;

    /**
     * @param string $state Availability for this selection
     * @param ?int $attempt Verified calculation attempt
     * @param ?int $publishedGeneration Verified publication
     * @param ?int $throughInputId Accepted input mark, including zero
     * @param ?int $coveredThroughTs Inclusive time coverage when independently proven
     * @param ?int $throughLossId Last registered loss the publication accounts for, including zero, null if it was published without one
     * @param ?AnalyticsVisitSlicePosition $next Resume after the last row when another state exists
     * @param AnalyticsVisitSliceRow ...$rows Ordered states from the same snapshot
     */
    public function __construct(
        public string $state,
        public ?int $attempt = null,
        public ?int $publishedGeneration = null,
        public ?int $throughInputId = null,
        public ?int $coveredThroughTs = null,
        public ?int $throughLossId = null,
        public ?AnalyticsVisitSlicePosition $next = null,
        AnalyticsVisitSliceRow ...$rows,
    ) {
        $this->rows = $rows;
    }
}
