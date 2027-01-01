<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Core\Exception\InvalidArgumentException;

/**
 * The visits of one hour, or of a day from its first hour: the only place where cells become an answer.
 *
 * SCAFFOLD: no production caller yet; the publication of daily totals reads it first (HIL-2850).
 *
 * @internal
 */
final readonly class AnalyticsVisitCubeTotal
{
    public AnalyticsVisitCubeCount $all;

    /**
     * @param int $startTs First moment answered for, in Unix milliseconds
     * @param int $throughTs Last moment answered for, inclusive, in Unix milliseconds
     * @param AnalyticsVisitCubeCount $guests Visits of guests at the last moment
     * @param AnalyticsVisitCubeCount $signedIn Visits of signed-in people at the last moment
     * @param AnalyticsVisitCubeCount $unknown Visits without a proven participant at the last moment
     */
    private function __construct(
        public int $startTs,
        public int $throughTs,
        public AnalyticsVisitCubeCount $guests,
        public AnalyticsVisitCubeCount $signedIn,
        public AnalyticsVisitCubeCount $unknown,
    ) {
        $exact = $guests->visits !== null && $signedIn->visits !== null && $unknown->visits !== null;
        $this->all = new AnalyticsVisitCubeCount(
            $exact ? $guests->visits + $signedIn->visits + $unknown->visits : null,
            $guests->incomplete || $signedIn->incomplete || $unknown->incomplete,
        );
    }

    /**
     * @param AnalyticsVisitCubeHour $hour Calculated hour
     * @return self Visits of that hour alone
     */
    public static function hour(AnalyticsVisitCubeHour $hour): self
    {
        return new self(
            $hour->window->period->startMs,
            $hour->window->throughTs,
            self::hourCount($hour->guest),
            self::hourCount($hour->signedIn),
            self::hourCount($hour->unknown),
        );
    }

    /**
     * The sum is exact when the states seen at the seam of two hours are the same in both calculations.
     *
     * @param AnalyticsVisitCubeHour $first First hour of a project day
     * @param AnalyticsVisitCubeHour ...$next Following hours of that day in order, only the last may be partial
     * @return self Visits from the start of the day through the last moment of the last hour
     * @throws InvalidArgumentException When the hours are not one day's hours from its start without a break
     */
    public static function day(AnalyticsVisitCubeHour $first, AnalyticsVisitCubeHour ...$next): self
    {
        $window = $first->window;
        if ($window->period->startMs !== $window->dayStartTs) {
            throw new InvalidArgumentException('A day of visits must begin with its first hour');
        }
        foreach ($next as $hour) {
            if ($hour->window->dayStartTs !== $window->dayStartTs) {
                throw new InvalidArgumentException('A day of visits cannot take an hour of another day');
            }
            if (!$window->isWhole()) {
                throw new InvalidArgumentException('Only the last hour of a day of visits may be partial');
            }
            if ($hour->window->period->startMs !== $window->period->endMs) {
                throw new InvalidArgumentException('The hours of a day of visits must follow each other');
            }
            $window = $hour->window;
        }
        $hours = [$first, ...$next];

        return new self(
            $first->window->dayStartTs,
            $window->throughTs,
            self::dayCount(array_column($hours, 'guest')),
            self::dayCount(array_column($hours, 'signedIn')),
            self::dayCount(array_column($hours, 'unknown')),
        );
    }

    /**
     * @param AnalyticsVisitCubeCell $cell Group within the hour
     * @return AnalyticsVisitCubeCount Visits of the group in that hour
     */
    private static function hourCount(AnalyticsVisitCubeCell $cell): AnalyticsVisitCubeCount
    {
        return self::count($cell->visits, $cell->undecided, $cell->incomplete > 0);
    }

    /**
     * @param list<AnalyticsVisitCubeCell> $cells One group in every hour of the day so far
     * @return AnalyticsVisitCubeCount Visits of the group in the day, flagged when any of its hours is
     */
    private static function dayCount(array $cells): AnalyticsVisitCubeCount
    {
        $visits = 0;
        $undecided = 0;
        $incomplete = false;
        foreach ($cells as $cell) {
            $visits += $cell->dayVisits;
            $undecided += $cell->dayUndecided;
            $incomplete = $incomplete || $cell->incomplete > 0 || $cell->undecided > 0;
        }

        return self::count($visits, $undecided, $incomplete);
    }

    /**
     * A sum goes below zero only when the source changed states of hours already counted.
     *
     * @param int $visits Proven visits
     * @param int $undecided Contributions without an exact answer
     * @param bool $incomplete Whether some evidence is incomplete
     * @return AnalyticsVisitCubeCount Exact number, or null when nothing proves one
     */
    private static function count(int $visits, int $undecided, bool $incomplete): AnalyticsVisitCubeCount
    {
        return new AnalyticsVisitCubeCount($undecided !== 0 || $visits < 0 ? null : $visits, $incomplete);
    }
}
