<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Countable;
use IteratorAggregate;
use Traversable;

/**
 * Presence of one browser session without a break longer than the reconnect window.
 *
 * It knows no participant, so a span is not a visit and the number of spans is not a number of visits.
 * Iterating it yields the parts between which no connection is proven. The moments are UTC epoch
 * milliseconds of the source node. They and the end describe the span's own connections alone: a
 * connection of an earlier span that may have outlasted them shows only in UNDECIDED boundaries.
 *
 * @implements IteratorAggregate<int, AnalyticsPresencePart>
 */
final readonly class AnalyticsPresenceSpan implements Countable, IteratorAggregate
{
    /** @var list<AnalyticsPresencePart> Parts by ascending start */
    private array $parts;

    /**
     * @param int $startedTs Earliest proven opening
     * @param int $lastPresentTs Last moment presence is proven
     * @param ?int $endedByTs Latest moment presence can have ended, or null when unknown or while a tab is live
     * @param ?int $closedTs Exact last disconnect, or null when it is not known
     * @param bool $incomplete Whether the history of any of its connections is incomplete
     * @param AnalyticsPresenceBoundary $boundary Relation to the preceding span
     * @param AnalyticsPresenceEnd $end What is known about its end
     * @param AnalyticsPresencePart ...$parts Parts by ascending start
     */
    public function __construct(
        public int $startedTs,
        public int $lastPresentTs,
        public ?int $endedByTs,
        public ?int $closedTs,
        public bool $incomplete,
        public AnalyticsPresenceBoundary $boundary,
        public AnalyticsPresenceEnd $end,
        AnalyticsPresencePart ...$parts,
    ) {
        $this->parts = $parts;
    }

    /**
     * @return int Number of parts
     */
    public function count(): int
    {
        return count($this->parts);
    }

    /**
     * @return Traversable<int, AnalyticsPresencePart> Parts by ascending start
     */
    public function getIterator(): Traversable
    {
        yield from $this->parts;
    }
}
