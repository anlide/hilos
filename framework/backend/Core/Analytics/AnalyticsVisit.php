<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use IteratorAggregate;
use Traversable;

/**
 * A proven part of presence under one participant context. A null participant leaves it unknown.
 *
 * The neighboring boundary flags concern the number of visits. Participant uncertainty and
 * the incomplete history of a connection are separate. Moments are signed Unix milliseconds.
 *
 * @implements IteratorAggregate<int, AnalyticsVisitEvent>
 */
final readonly class AnalyticsVisit implements IteratorAggregate
{
    /** @var list<AnalyticsVisitEvent> Events attributed to this part */
    private array $events;

    /**
     * @param ?AnalyticsVisitParticipant $participant Guest, account or takeover when proven
     * @param int $startedTs First moment in the part
     * @param int $lastPresentTs Last proven moment in the part
     * @param ?int $endedByTs Upper bound on the end
     * @param ?int $endedTs Exact end when proven
     * @param AnalyticsVisitEnd $end End status
     * @param AnalyticsVisitBoundary $boundary Relation to the preceding part
     * @param bool $hasUndecidedSuccessor Whether the following part might continue this one
     * @param bool $incomplete Whether any contributing connection evidence is incomplete
     * @param bool $participantUndecided Whether the participant evidence is inconsistent
     * @param ?int $viewCount Attributed opens and changes, or null when the participant or visit boundary is disputed
     * @param ?int $actionCount Attributed attempts, or null when the participant or visit boundary is disputed
     * @param list<AnalyticsPresenceSegment> $segments Contributing intervals clipped at identity changes
     * @param AnalyticsVisitEvent ...$events Attributed events in source time order
     */
    public function __construct(
        public ?AnalyticsVisitParticipant $participant,
        public int $startedTs,
        public int $lastPresentTs,
        public ?int $endedByTs,
        public ?int $endedTs,
        public AnalyticsVisitEnd $end,
        public AnalyticsVisitBoundary $boundary,
        public bool $hasUndecidedSuccessor,
        public bool $incomplete,
        public bool $participantUndecided,
        public ?int $viewCount,
        public ?int $actionCount,
        public array $segments,
        AnalyticsVisitEvent ...$events,
    ) {
        $this->events = $events;
    }

    /**
     * @return Traversable<int, AnalyticsVisitEvent> Attributed events
     */
    public function getIterator(): Traversable
    {
        yield from $this->events;
    }
}
