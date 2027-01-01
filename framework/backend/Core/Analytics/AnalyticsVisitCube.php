<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * The hourly visit cube: visits of one project hour by participant group, and how that hour changes
 * the visits of its day.
 *
 * One instance calculates one hour from the visit states of one publication. An interrupted hour starts
 * over with a new instance: parts of an hour counted apart do not add up.
 *
 * SCAFFOLD: no production caller yet; the builder of hourly cells calculates with it first (HIL-2847).
 *
 * @internal
 */
final class AnalyticsVisitCube
{
    /** Version of the rule that fills a cell. Raise it when the same states would fill it differently. */
    public const int RULE_VERSION = 1;

    private const array NO_VISITS = [
        AnalyticsVisitSlice::GUEST => 0,
        AnalyticsVisitSlice::SIGNED_IN => 0,
        AnalyticsVisitSlice::UNKNOWN => 0,
    ];

    private readonly int $startTs;

    /** Where the day goes on from: the last moment of the previous hour, or the start of the day itself. */
    private readonly int $dayEdgeTs;

    /** @var array<string, int> Visits of the hour by group */
    private array $visits = self::NO_VISITS;

    /** @var array<string, int> Contributions without an exact answer for the hour by group */
    private array $undecided = self::NO_VISITS;

    /** @var array<string, int> Contributions of the hour with incomplete evidence by group */
    private array $incomplete = self::NO_VISITS;

    /** @var array<string, int> Change of the day's visits by group */
    private array $dayVisits = self::NO_VISITS;

    /** @var array<string, int> Change of the day's contributions without an exact answer by group */
    private array $dayUndecided = self::NO_VISITS;

    /** @var array<int, array<int, array<int, true>>> Contributions whose replaced state applied at an edge, by moment, snapshot and sequence */
    private array $replaced = [];

    /** @var list<array{int, AnalyticsVisitSlice}> Snapshot and last state of earlier visits that state alone does not prove at an edge */
    private array $unproven = [];

    /**
     * @param AnalyticsCubeWindow $window Hour to calculate and the last moment to answer for
     */
    public function __construct(private readonly AnalyticsCubeWindow $window)
    {
        $this->startTs = $window->period->startMs;
        $this->dayEdgeTs = $this->startTs === $window->dayStartTs ? $this->startTs : $this->startTs - 1;
    }

    /**
     * Take one state in any order. The hour needs every state of one publication that applies at some moment
     * from the millisecond before the hour, or from its start in the first hour of a day, through the window's
     * last moment. Other states change nothing. A state applying throughout whose visit certainly ended before
     * the hour may be left out.
     *
     * @param int $snapshotId Session version the contribution belongs to
     * @param AnalyticsVisitSlice $slice One state of the contribution
     */
    public function add(int $snapshotId, AnalyticsVisitSlice $slice): void
    {
        $isLast = self::appliesAt($slice, $this->window->throughTs);
        // The state already counted in the day by the previous hour: unchanged, it cancels itself out.
        $wasCounted = $this->dayEdgeTs < $this->startTs && self::appliesAt($slice, $this->dayEdgeTs);
        if ($isLast !== $wasCounted) {
            $this->countInDay($slice, $isLast ? 1 : -1);
        }

        if (!$isLast) {
            foreach ([$this->startTs, $this->dayEdgeTs] as $edgeTs) {
                if (self::appliesAt($slice, $edgeTs)) {
                    $this->replaced[$edgeTs][$snapshotId][$slice->visitSeq] = true;
                }
            }
            return;
        }

        if ($slice->startedTs >= $this->startTs || $slice->validFromTs <= $this->startTs) {
            $this->countInHour($slice);
        }
        if ($slice->startedTs < $this->startTs && $slice->validFromTs > $this->dayEdgeTs) {
            $this->unproven[] = [$snapshotId, $slice];
        }
    }

    /**
     * @return AnalyticsVisitCubeHour Cells for the states taken so far
     */
    public function hour(): AnalyticsVisitCubeHour
    {
        // A state still to come may prove an edge, so the gaps are counted on a copy.
        $settled = clone $this;
        foreach ($this->unproven as [$snapshotId, $slice]) {
            if ($slice->validFromTs > $this->startTs) {
                $settled->countInHour($slice, gap: !isset($this->replaced[$this->startTs][$snapshotId][$slice->visitSeq]));
            }
            if ($slice->startedTs < $this->window->dayStartTs
                && !isset($this->replaced[$this->dayEdgeTs][$snapshotId][$slice->visitSeq])) {
                $settled->markDayGap();
            }
        }

        return new AnalyticsVisitCubeHour(
            $this->window,
            $settled->cell(AnalyticsVisitSlice::GUEST),
            $settled->cell(AnalyticsVisitSlice::SIGNED_IN),
            $settled->cell(AnalyticsVisitSlice::UNKNOWN),
        );
    }

    /**
     * @param AnalyticsVisitSlice $slice State with an inclusive start and an exclusive end
     * @param int $momentTs Moment in Unix milliseconds
     * @return bool Whether the state applies at that moment
     */
    private static function appliesAt(AnalyticsVisitSlice $slice, int $momentTs): bool
    {
        return $slice->validFromTs <= $momentTs && ($slice->validUntilTs === null || $momentTs < $slice->validUntilTs);
    }

    /**
     * A disputed opening leaves only its own period undecided. Later presence is one visit however the
     * dispute ends, so afterwards it is read from the bounds like any other.
     *
     * @param AnalyticsVisitSlice $slice State applying at the end of a period
     * @param int $fromTs First moment of that period
     * @return ?bool Whether the visit belongs to the period, null when the evidence allows both
     */
    private static function isVisitFrom(AnalyticsVisitSlice $slice, int $fromTs): ?bool
    {
        if ($slice->startedTs >= $fromTs) {
            return $slice->endKind === AnalyticsVisitSlice::UNDECIDED ? null : true;
        }

        return match (true) {
            $slice->endKind === AnalyticsVisitSlice::OPEN => true,
            $slice->endKind === AnalyticsVisitSlice::CLOSED => $slice->endedTs >= $fromTs,
            $slice->lastPresentTs !== null && $slice->lastPresentTs >= $fromTs => true,
            $slice->endedByTs !== null && $slice->endedByTs < $fromTs => false,
            // Nothing has ended a disputed visit without bounds: its connection is open.
            $slice->endKind === AnalyticsVisitSlice::UNDECIDED && $slice->endedTs === null
                && $slice->lastPresentTs === null && $slice->endedByTs === null => true,
            default => null,
        };
    }

    /**
     * @param AnalyticsVisitSlice $slice State applying at the window's last moment
     * @param bool $gap Whether an earlier visit has no state at the start of the hour
     */
    private function countInHour(AnalyticsVisitSlice $slice, bool $gap = false): void
    {
        $counted = $gap ? null : self::isVisitFrom($slice, $this->startTs);
        if ($counted === false) {
            return;
        }
        if ($counted === null) {
            ++$this->undecided[$slice->participantGroup];
        } else {
            ++$this->visits[$slice->participantGroup];
        }
        if ($gap || $slice->incomplete) {
            ++$this->incomplete[$slice->participantGroup];
        }
    }

    /**
     * @param AnalyticsVisitSlice $slice State at one of the two edges of the day's change
     * @param int $sign Plus one at the window's last moment, minus one at the end of the previous hour
     */
    private function countInDay(AnalyticsVisitSlice $slice, int $sign): void
    {
        $counted = self::isVisitFrom($slice, $this->window->dayStartTs);
        if ($counted === null) {
            $this->dayUndecided[$slice->participantGroup] += $sign;
        } elseif ($counted) {
            $this->dayVisits[$slice->participantGroup] += $sign;
        }
    }

    /**
     * A visit older than the day came back after a gap. Whether it was there when the day began is not handed
     * from hour to hour, and its group may still change, so no group keeps an exact number until the day ends.
     * The mark is added to the state's own count: the next hour takes that count back, the mark stays.
     */
    private function markDayGap(): void
    {
        foreach (array_keys(self::NO_VISITS) as $group) {
            ++$this->dayUndecided[$group];
        }
    }

    /**
     * @param string $group Participant group
     * @return AnalyticsVisitCubeCell Everything counted for the group
     */
    private function cell(string $group): AnalyticsVisitCubeCell
    {
        return new AnalyticsVisitCubeCell(
            $this->visits[$group],
            $this->undecided[$group],
            $this->incomplete[$group],
            $this->dayVisits[$group],
            $this->dayUndecided[$group],
        );
    }
}
