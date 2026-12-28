<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Generator;

/**
 * Derives the presence of one browser session from the evidence about its connections.
 *
 * The answer depends on the arguments alone: no clock, database or runtime state is read, and
 * nothing is kept between calls. A fact loaded later is a reason to calculate again.
 *
 * See docs/agents/architecture/analytics.md, Presence in one browser session.
 */
final class AnalyticsPresenceCalculator
{
    /** Longest gap after the last disconnect that a return still continues, inclusive. */
    public const int RECONNECT_WINDOW_MS = 60_000;

    /**
     * Combines overlapping connections, then joins the returns within the reconnect window.
     *
     * The evidence is the whole session as one consistent reading, one entry per connection in any
     * order: {@see AnalyticsWsConnectionReader::forSession()} pages by connection id, not by time, so
     * a page alone can give a wrong answer. It carries no session id: the caller answers for whose it is.
     *
     * @param int $browserSessionId Row number of the resolved browser session
     * @param ?int $coveredThroughTs Inclusive moment through which every event is settled, or null when unknown
     * @param AnalyticsWsConnectionEvidence ...$connections Evidence about every connection of the session
     * @return AnalyticsPresenceTimeline Presence spans by ascending start
     */
    public function calculate(
        int $browserSessionId,
        ?int $coveredThroughTs,
        AnalyticsWsConnectionEvidence ...$connections,
    ): AnalyticsPresenceTimeline {
        $incomplete = false;
        $tabs = [];
        foreach ($connections as $connection) {
            if ($connection->openedTs === null) {
                $incomplete = true;
                continue;
            }
            $incomplete = $incomplete || $connection->incomplete;
            $tabs[] = $connection;
        }
        usort($tabs, static fn (AnalyticsWsConnectionEvidence $a, AnalyticsWsConnectionEvidence $b): int =>
            ($a->openedTs <=> $b->openedTs) ?: ($a->connectionId <=> $b->connectionId));

        $spans = [];
        $boundary = AnalyticsPresenceBoundary::FIRST;
        $preceding = null;
        $whole = null;
        $spanParts = [];
        foreach ($this->parts($tabs) as $part) {
            // Moments are compared by their difference: a sum loses precision at the edge of the integer range.
            if ($whole !== null && $part->startedTs - $whole->lastPresentTs > self::RECONNECT_WINDOW_MS) {
                $spans[] = $this->span($whole, $boundary, self::classifyEnd($whole, true, $coveredThroughTs), ...$spanParts);
                // An end left open earlier can outlast the closed span. After a proven separation it no longer
                // matters: every later end lies past it.
                $preceding = $preceding === null ? $whole : $this->combine($preceding, $whole);
                $boundary = self::boundaryAfter($preceding->endedByTs, $part->startedTs);
                $whole = null;
                $spanParts = [];
            }
            $whole = $whole === null ? $part : $this->combine($whole, $part);
            $spanParts[] = $part;
        }
        if ($whole !== null) {
            $spans[] = $this->span($whole, $boundary, self::classifyEnd($whole, false, $coveredThroughTs), ...$spanParts);
        }

        return new AnalyticsPresenceTimeline($browserSessionId, $coveredThroughTs, $incomplete, ...$spans);
    }

    /**
     * @param ?int $endedByTs Upper bound before a gap already longer than the window from the last proven moment
     * @param int $openedTs Opening after that gap
     * @return AnalyticsPresenceBoundary SEPARATE when even its latest possible end leaves such a gap
     */
    public static function boundaryAfter(?int $endedByTs, int $openedTs): AnalyticsPresenceBoundary
    {
        return $endedByTs !== null && $openedTs - $endedByTs > self::RECONNECT_WINDOW_MS
            ? AnalyticsPresenceBoundary::SEPARATE
            : AnalyticsPresenceBoundary::UNDECIDED;
    }

    /**
     * @param AnalyticsPresencePart $whole Bounds of the span
     * @param bool $isFollowed Whether another span follows it, so that no return continued it
     * @param ?int $coveredThroughTs Inclusive moment through which every event is settled, or null when unknown
     * @return AnalyticsPresenceEnd What is known about the end of the span
     */
    public static function classifyEnd(AnalyticsPresencePart $whole, bool $isFollowed, ?int $coveredThroughTs): AnalyticsPresenceEnd
    {
        return match (true) {
            $whole->live => AnalyticsPresenceEnd::LIVE,
            $whole->closedTs === null => AnalyticsPresenceEnd::UNCERTAIN,
            $isFollowed,
            $coveredThroughTs !== null && $coveredThroughTs - $whole->closedTs >= self::RECONNECT_WINDOW_MS
                => AnalyticsPresenceEnd::CLOSED,
            default => AnalyticsPresenceEnd::PROVISIONAL,
        };
    }

    /**
     * Keep each tab's own bounds alongside the union. A live tab spans subsequent proven
     * moments in its part. An uncertain tail contributes only through its last proof.
     *
     * @param list<AnalyticsWsConnectionEvidence> $tabs Proven openings in time order
     * @return Generator<int, AnalyticsPresencePart> Continuous parts with their source intervals
     */
    private function parts(array $tabs): Generator
    {
        $next = 0;
        while (isset($tabs[$next])) {
            $first = $next;
            $bounds = $this->tab($tabs[$next], $tabs[$next]->openedTs);
            $ends = [$next => $bounds->lastPresentTs];
            ++$next;
            while (isset($tabs[$next]) && ($bounds->live || $tabs[$next]->openedTs <= $bounds->lastPresentTs)) {
                $tab = $this->tab($tabs[$next], $tabs[$next]->openedTs);
                $ends[$next++] = $tab->lastPresentTs;
                $bounds = $this->combine($bounds, $tab);
            }

            $segments = [];
            for ($i = $first; $i < $next; ++$i) {
                $segments[] = new AnalyticsPresenceSegment(
                    $tabs[$i]->connectionId,
                    $tabs[$i]->openedTs,
                    $tabs[$i]->state === AnalyticsWsConnectionState::Live ? $bounds->lastPresentTs : $ends[$i],
                );
            }
            yield new AnalyticsPresencePart(
                $bounds->startedTs, $bounds->lastPresentTs, $bounds->endedByTs, $bounds->closedTs,
                $bounds->live, $bounds->incomplete, $segments,
            );
        }
    }

    /**
     * Weighs one connection: its recorded close is exact unless presence is proven after it. Without an
     * exact close the end of its launch is the latest possible end, on the same condition.
     *
     * @param AnalyticsWsConnectionEvidence $connection Evidence about the connection
     * @param int $openedTs Its proven opening
     * @return AnalyticsPresencePart Presence of this connection alone
     */
    private function tab(AnalyticsWsConnectionEvidence $connection, int $openedTs): AnalyticsPresencePart
    {
        $lastPresentTs = max($openedTs, $connection->lastPresentTs ?? $openedTs);
        $closedTs = $connection->closedTs !== null && $connection->closedTs >= $lastPresentTs ? $connection->closedTs : null;
        $endedByTs = $connection->endedByTs !== null && $connection->endedByTs >= $lastPresentTs ? $connection->endedByTs : null;

        return new AnalyticsPresencePart(
            $openedTs,
            $closedTs ?? $lastPresentTs,
            $closedTs ?? $endedByTs,
            $closedTs,
            $connection->state === AnalyticsWsConnectionState::Live,
            $connection->incomplete,
        );
    }

    /**
     * Takes the later of both bounds. One unknown end leaves the common end unknown, and only a recorded
     * close that no other possible end outlasts makes it exact.
     *
     * @param AnalyticsPresencePart $earlier Presence that started first
     * @param AnalyticsPresencePart $later Presence that started with it or after it
     * @return AnalyticsPresencePart Bounds of both together
     */
    private function combine(AnalyticsPresencePart $earlier, AnalyticsPresencePart $later): AnalyticsPresencePart
    {
        $endedByTs = $earlier->endedByTs === null || $later->endedByTs === null
            ? null
            : max($earlier->endedByTs, $later->endedByTs);

        return new AnalyticsPresencePart(
            $earlier->startedTs,
            max($earlier->lastPresentTs, $later->lastPresentTs),
            $endedByTs,
            $earlier->closedTs === $endedByTs || $later->closedTs === $endedByTs ? $endedByTs : null,
            $earlier->live || $later->live,
            $earlier->incomplete || $later->incomplete,
        );
    }

    /**
     * @param AnalyticsPresencePart $whole Bounds of the span
     * @param AnalyticsPresenceBoundary $boundary Relation to the preceding span
     * @param AnalyticsPresenceEnd $end What is known about its end
     * @param AnalyticsPresencePart ...$parts Parts by ascending start
     * @return AnalyticsPresenceSpan Span over those parts
     */
    private function span(
        AnalyticsPresencePart $whole,
        AnalyticsPresenceBoundary $boundary,
        AnalyticsPresenceEnd $end,
        AnalyticsPresencePart ...$parts,
    ): AnalyticsPresenceSpan {
        return new AnalyticsPresenceSpan(
            $whole->startedTs,
            $whole->lastPresentTs,
            $whole->endedByTs,
            $whole->closedTs,
            $whole->incomplete,
            $boundary,
            $end,
            ...$parts,
        );
    }
}
