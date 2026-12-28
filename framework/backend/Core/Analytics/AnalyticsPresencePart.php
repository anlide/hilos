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
     * @param bool $incomplete Whether the history of any of its connections is incomplete
     * @param list<AnalyticsPresenceSegment> $segments Source intervals by opening, empty for an aggregate used only for bounds
     */
    public function __construct(
        public int $startedTs,
        public int $lastPresentTs,
        public ?int $endedByTs,
        public ?int $closedTs,
        public bool $live,
        public bool $incomplete,
        public array $segments = [],
    ) {
    }
}
