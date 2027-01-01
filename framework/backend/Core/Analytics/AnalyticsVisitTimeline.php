<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use IteratorAggregate;
use Traversable;

/**
 * In-memory visit calculation for one resolved browser session.
 *
 * An undecided boundary leaves the number of visits unknown, even though its parts can be walked.
 *
 * @implements IteratorAggregate<int, AnalyticsVisit>
 */
final readonly class AnalyticsVisitTimeline implements IteratorAggregate
{
    /** @var list<AnalyticsVisit> Proven parts by ascending start */
    private array $visits;

    /**
     * @param int $browserSessionId Resolved browser session
     * @param ?int $coveredThroughTs Inclusive settled moment
     * @param bool $incomplete Whether the connection history is incomplete
     * @param list<AnalyticsVisitUnassignedFact> $unassigned Source facts kept outside visit events
     * @param list<AnalyticsVisitSlice> $slices Cutoff states in visit order followed by returns visible separately before a join
     * @param array<int, int> $disputePrefixes Proven prefix by disputed suffix, both indexed by visit position
     * @param AnalyticsVisit ...$visits Proven parts by ascending start
     */
    public function __construct(
        public int $browserSessionId,
        public ?int $coveredThroughTs,
        public bool $incomplete,
        private array $unassigned,
        public array $slices,
        public array $disputePrefixes,
        AnalyticsVisit ...$visits,
    ) {
        $this->visits = $visits;
    }

    /**
     * @return Traversable<int, AnalyticsVisit> Proven parts by ascending start
     */
    public function getIterator(): Traversable
    {
        yield from $this->visits;
    }

    /**
     * @return Traversable<int, AnalyticsVisitUnassignedFact> Source facts without visit events
     */
    public function unassignedFacts(): Traversable
    {
        yield from $this->unassigned;
    }
}
