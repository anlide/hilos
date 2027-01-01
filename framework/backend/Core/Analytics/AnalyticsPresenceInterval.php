<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** @internal Physical bounds before a later proof connects or extends the part. */
final readonly class AnalyticsPresenceInterval
{
    /**
     * @param int $fromTs First source moment with these bounds
     * @param int $untilTs Exclusive change of evidence
     * @param ?int $lastPresentTs Last established point, null during continuous presence
     * @param ?int $endedByTs Applicable upper bound
     * @param ?int $closedTs Exact disconnect
     * @param ?int $returnTs Opening of a distinct return until the connection is proven
     * @param bool $undecided Whether that return has an unresolved count
     */
    public function __construct(
        public int $fromTs,
        public int $untilTs,
        public ?int $lastPresentTs,
        public ?int $endedByTs,
        public ?int $closedTs,
        public ?int $returnTs = null,
        public bool $undecided = false,
    ) {
    }
}
