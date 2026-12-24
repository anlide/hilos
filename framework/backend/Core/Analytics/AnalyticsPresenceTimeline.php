<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Countable;
use IteratorAggregate;
use Traversable;

/**
 * Presence of one browser session, as one calculation derived it from the facts it was given.
 *
 * The number of spans is not a number of visits: a span knows no participant, and an UNDECIDED
 * boundary leaves open whether the span after it begins a new visit.
 *
 * @implements IteratorAggregate<int, AnalyticsPresenceSpan>
 */
final readonly class AnalyticsPresenceTimeline implements Countable, IteratorAggregate
{
    /** @var list<AnalyticsPresenceSpan> Spans by ascending start */
    private array $spans;

    /**
     * @param int $browserSessionId Row number of the resolved browser session
     * @param ?int $coveredThroughTs Inclusive moment through which events were settled, or null when unknown
     * @param bool $incomplete Whether any connection has an incomplete history or no proven opening
     * @param AnalyticsPresenceSpan ...$spans Spans by ascending start
     */
    public function __construct(
        public int $browserSessionId,
        public ?int $coveredThroughTs,
        public bool $incomplete,
        AnalyticsPresenceSpan ...$spans,
    ) {
        $this->spans = $spans;
    }

    /**
     * @return int Number of spans, which is not a number of visits
     */
    public function count(): int
    {
        return count($this->spans);
    }

    /**
     * @return Traversable<int, AnalyticsPresenceSpan> Spans by ascending start
     */
    public function getIterator(): Traversable
    {
        yield from $this->spans;
    }
}
