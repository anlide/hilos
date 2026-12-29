<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** @internal */
final readonly class AnalyticsVisitCount
{
    /**
     * @param int $totalCount Matching visits or events, capped at the table ceiling
     * @param bool $totalExact Whether the matching set fits under or at the ceiling
     */
    public function __construct(public int $totalCount, public bool $totalExact)
    {
    }
}
