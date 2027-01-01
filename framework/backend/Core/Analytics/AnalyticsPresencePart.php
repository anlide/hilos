<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * One piece of presence inside a span: connections proven to overlap or touch.
 *
 * Moments are UTC epoch milliseconds of the source node. Once the end is exact, `lastPresentTs`,
 * `endedByTs` and `closedTs` are the same moment.
 */
final readonly class AnalyticsPresencePart
{
    /**
     * @param int $startedTs Earliest proven opening
     * @param int $lastPresentTs Last moment presence is proven
     * @param ?int $endedByTs Latest moment presence can have ended, or null when unknown or while a tab is live
     * @param ?int $closedTs Exact last disconnect, or null when it is not known
     * @param bool $live Whether a tab is still connected
     * @param bool $incomplete Whether a source has missing or contradictory history
     * @param list<AnalyticsPresenceSegment> $segments Proven source intervals by opening
     * @param list<array{source: AnalyticsPresenceSegment, opened: int, from: int, through: ?int}> $losses Loss dates, causal openings and reach
     * @param list<AnalyticsPresenceInterval> $earlierBounds Applicable ends and returns before a later proof
     */
    public function __construct(
        public int $startedTs,
        public int $lastPresentTs,
        public ?int $endedByTs,
        public ?int $closedTs,
        public bool $live,
        public bool $incomplete,
        public array $segments = [],
        public array $losses = [],
        public array $earlierBounds = [],
    ) {
    }
}
