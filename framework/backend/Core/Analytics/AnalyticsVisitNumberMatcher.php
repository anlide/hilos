<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Generator;
use Hilos\Core\Exception\InvalidArgumentException;

/**
 * Index the published side of one connected group before comparing any new visit.
 * A component is a pair exactly when both ends of its edge have degree one.
 */
final class AnalyticsVisitNumberMatcher
{
    /** @var array<int, array<int, array{int, int}>> Positive intervals by connection and visit number */
    private array $connections = [];

    /** @var array<int, array<int, array<int, AnalyticsVisitParticipant>>> Participants by connection, instant and visit number */
    private array $points = [];

    /** @var array<string, array<int, true>> Published visit numbers by source occurrence */
    private array $events = [];

    /** @var array<int, array<int|string, AnalyticsPresenceSegment|string>> Old witnesses by number and connection id or full event key */
    private array $evidence = [];

    /** @var array<int, ?AnalyticsVisitParticipant> Participant of the issued number */
    private array $participants = [];

    /** @var array<int, array<int, list<AnalyticsPresenceSegment|string>>> Old evidence by affected part and number in the last comparison */
    private array $held = [];

    /** @var array<int, array<int, true>> Links before retiring numbers for splits, merges and disputes */
    private array $previous = [];

    /**
     * @param int $visitNo Published number
     * @param AnalyticsPresenceSegment $segment Published contribution of this connection
     * @param ?AnalyticsVisitParticipant $participant Proven participant of the numbered visit, null if unknown
     */
    public function rememberConnection(int $visitNo, AnalyticsPresenceSegment $segment, ?AnalyticsVisitParticipant $participant): void
    {
        if ($segment->startedTs !== $segment->lastPresentTs) {
            $this->connections[$segment->connectionId][$visitNo] = [$segment->startedTs, $segment->lastPresentTs];
        } elseif ($participant !== null) {
            $this->points[$segment->connectionId][$segment->startedTs][$visitNo] = $participant;
        } else {
            return;
        }
        $this->participants[$visitNo] = $participant;
        $this->evidence[$visitNo][$segment->connectionId] = $segment;
    }

    /**
     * @param int $visitNo Published number
     * @param AnalyticsVisitEventKind $kind Stored event kind
     * @param string $sourceKey Attempt key, subscription and view number, or identity boundary tuple
     * @param int $occurrence Zero-based copy of the boundary, zero for keyed activity
     * @param ?AnalyticsVisitParticipant $participant Participant of the numbered record
     */
    public function rememberEvent(
        int $visitNo,
        AnalyticsVisitEventKind $kind,
        string $sourceKey,
        int $occurrence,
        ?AnalyticsVisitParticipant $participant = null,
    ): void {
        $this->rememberSource($visitNo, self::key($kind, $sourceKey, $occurrence), $participant);
    }

    /** @param AnalyticsVisitHoldPlan $hold Original witness, including the occurrence in a complete boundary key */
    public function rememberHold(AnalyticsVisitHoldPlan $hold): void
    {
        if ($hold->evidence instanceof AnalyticsPresenceSegment) {
            $this->rememberConnection($hold->visitNo, $hold->evidence, $hold->participant);
        } else {
            $this->rememberSource($hold->visitNo, $hold->evidence, $hold->participant);
        }
    }

    /**
     * Disputed parts can prevent a false one-to-one match, but cannot take a number.
     *
     * @param AnalyticsVisit ...$visits Whole new group, in timeline order within each session
     * @return array<int, ?int> Number by new index, null to reserve a fresh number, disputed indices omitted
     */
    public function match(AnalyticsVisit ...$visits): array
    {
        $previous = [];
        $degrees = [];
        $cursors = [];
        $pending = [];
        $definite = [];
        $retired = [];
        $disputed = [];
        foreach ($visits as $index => $visit) {
            $matches = $this->matches($visit, $cursors);
            $previous[$index] = $matches;
            if ($visit->viewCount === null || $visit->actionCount === null) {
                $disputed[$index] = $visit;
            }
            foreach ($matches as $number => $_) {
                $degrees[$number] = ($degrees[$number] ?? 0) + 1;
                if (isset($disputed[$index])) {
                    $pending[$number] = $index;
                } elseif (isset($definite[$number]) || count($matches) > 1) {
                    // A split between definite visits or a definite merge already rules out reuse.
                    $retired[$number] = true;
                } else {
                    $definite[$number] = true;
                }
            }
        }

        // A live tab can shrink to its opening while another tab still matches the old number.
        // An old positive interval at that opening delays reuse without adding a match.
        foreach (self::openings($disputed) as $connection => $instants) {
            foreach ($this->connections[$connection] ?? [] as $number => [$start]) {
                if (isset($instants[$start])) {
                    $pending[$number] ??= $instants[$start];
                }
            }
        }
        $pending = array_diff_key($pending, $retired);
        $numbers = [];
        foreach ($previous as $index => $matches) {
            if (isset($disputed[$index])) {
                continue;
            }
            $number = array_key_first($matches);
            if ($number !== null && isset($pending[$number])) {
                // A sole match on this side still depends on the other side of a move.
                $disputed[$index] = $visits[$index];
                continue;
            }
            $numbers[$index] = count($matches) === 1 && $degrees[$number] === 1 ? $number : null;
        }
        $this->held = [];
        if ($disputed !== []) {
            $this->retain($pending, $degrees, $disputed);
        }
        $this->previous = $previous;
        return $numbers;
    }

    /**
     * @param int $index Position of the calculated part in the connected group
     * @return list<int> Numbers with a shared witness, irrespective of the reuse decision
     */
    public function predecessors(int $index): array
    {
        return array_keys($this->previous[$index]);
    }

    /**
     * @param AnalyticsVisitEvent $event Attributed source occurrence
     * @return string Witness key shared by numbering and interval reconciliation
     */
    public static function eventKey(AnalyticsVisitEvent $event): string
    {
        return self::key($event->fact->kind, $event->sourceKey, $event->occurrence);
    }

    /**
     * @param int $index Position of an omitted part in the last comparison
     * @return Generator<int, AnalyticsVisitHoldPlan> Original witnesses to carry on its session
     * @throws InvalidArgumentException When a published witness lacks valid source coordinates
     */
    public function holds(int $index): Generator
    {
        foreach ($this->held[$index] ?? [] as $number => $witnesses) {
            foreach ($witnesses as $witness) {
                yield new AnalyticsVisitHoldPlan($number, $this->participants[$number], $witness);
            }
        }
    }

    private function rememberSource(int $visitNo, string $key, ?AnalyticsVisitParticipant $participant): void
    {
        $this->events[$key][$visitNo] = true;
        $this->participants[$visitNo] = $participant;
        $this->evidence[$visitNo][$key] = $key;
    }

    /**
     * @param AnalyticsVisit $visit One calculated part, including a disputed one
     * @param array<int, list<int>> $cursors Remaining intervals per connection in reverse time order
     * @return array<int, true> Numbers proven by at least one source
     */
    private function matches(AnalyticsVisit $visit, array &$cursors): array
    {
        $matches = [];
        foreach ($visit as $event) {
            $matches += $this->events[self::eventKey($event)] ?? [];
        }
        foreach ($visit->segments as $segment) {
            $id = $segment->connectionId;
            // A point at a cut must leave the interval cursor available to the next part.
            if ($segment->startedTs === $segment->lastPresentTs) {
                foreach ($this->points[$id][$segment->startedTs] ?? [] as $number => $participant) {
                    if ($participant == $visit->participant) {
                        $matches[$number] = true;
                    }
                }
                continue;
            }
            if (!isset($this->connections[$id])) {
                continue;
            }
            // A connection belongs to one session on either side. Its cuts are disjoint and
            // ordered by source time, even when the published numbers are out of order.
            if (!isset($cursors[$id])) {
                arsort($this->connections[$id]);
                $cursors[$id] = array_keys($this->connections[$id]);
            }
            while ($cursors[$id] !== []) {
                $number = $cursors[$id][array_key_last($cursors[$id])];
                [$start, $end] = $this->connections[$id][$number];
                if ($start >= $segment->lastPresentTs) {
                    break;
                }
                if ($end > max($start, $segment->startedTs)) {
                    $matches[$number] = true;
                }
                if ($end > $segment->lastPresentTs) {
                    break;
                }
                array_pop($cursors[$id]);
            }
        }
        return $matches;
    }

    /**
     * @param array<int, AnalyticsVisit> $parts Parts omitted at this stage of the comparison
     * @return array<int, array<int, int>> Part index by connection and point in time
     */
    private static function openings(array $parts): array
    {
        $instants = [];
        foreach ($parts as $index => $visit) {
            foreach ($visit->segments as $segment) {
                if ($segment->startedTs === $segment->lastPresentTs) {
                    $instants[$segment->connectionId][$segment->startedTs] = $index;
                }
            }
        }
        return $instants;
    }

    /**
     * Keep each witness with the session that now carries its source. Unassigned evidence
     * stays with a disputed part of the same number until the group can be compared again.
     *
     * @param array<int, int> $pending One affected part per held number
     * @param array<int, int> $degrees Number of parts matched by each old number
     * @param array<int, AnalyticsVisit> $disputed Omitted parts across all sessions
     */
    private function retain(array $pending, array $degrees, array $disputed): void
    {
        $connections = [];
        $instants = self::openings($disputed);
        $events = [];
        foreach ($disputed as $index => $visit) {
            foreach ($visit->segments as $segment) {
                $connections[$segment->connectionId] = $index;
            }
            foreach ($visit as $event) {
                $events[self::eventKey($event)][] = $index;
            }
        }

        foreach ($this->evidence as $number => $witnesses) {
            // Include parts withheld by the other side of a move. A point may preserve
            // otherwise unmatched evidence here, but cannot add a graph edge.
            if (!isset($degrees[$number])) {
                foreach ($witnesses as $witness) {
                    if ($witness instanceof AnalyticsPresenceSegment && isset($instants[$witness->connectionId][$witness->startedTs])) {
                        $pending[$number] = $instants[$witness->connectionId][$witness->startedTs];
                        break;
                    }
                }
            }
            if (!isset($pending[$number])) {
                continue;
            }
            foreach ($witnesses as $source => $witness) {
                if (isset($events[$source])) {
                    foreach ($events[$source] as $index) {
                        $this->held[$index][$number][] = $witness;
                    }
                } else {
                    $index = $connections[$source] ?? $pending[$number];
                    $this->held[$index][$number][] = $witness;
                }
            }
        }
    }

    /**
     * @param AnalyticsVisitEventKind $kind Source event kind
     * @param string $sourceKey Stable key from the calculator
     * @param int $occurrence Copy within a boundary tuple
     * @return string Event identity independent of its position in the visit
     */
    public static function key(AnalyticsVisitEventKind $kind, string $sourceKey, int $occurrence): string
    {
        return match ($kind) {
            AnalyticsVisitEventKind::Action => 'action:' . $sourceKey,
            AnalyticsVisitEventKind::PageOpen, AnalyticsVisitEventKind::PageUpdate => 'view:' . $sourceKey,
            default => 'boundary:' . $sourceKey . ':' . $occurrence,
        };
    }
}
