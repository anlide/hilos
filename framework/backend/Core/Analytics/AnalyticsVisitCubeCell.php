<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * One participant group in one hour. Contributions without an exact answer are counted, never left out
 * as null: a sum that skips a null would pass for an exact one.
 *
 * Across the hours of a day only dayVisits and dayUndecided add up.
 *
 * @internal
 */
final readonly class AnalyticsVisitCubeCell
{
    /**
     * @param int $visits Visits proven in this hour. Only AnalyticsVisitCubeTotal makes an answer of them
     * @param int $undecided Contributions that leave this hour without an exact number
     * @param int $incomplete Counted or undecided contributions of this hour with incomplete evidence
     * @param int $dayVisits Signed change of the day's visits in this hour. Only AnalyticsVisitCubeTotal makes an answer of it
     * @param int $dayUndecided Signed change in this hour of what leaves the day without an exact number
     */
    public function __construct(
        public int $visits,
        public int $undecided,
        public int $incomplete,
        public int $dayVisits,
        public int $dayUndecided,
    ) {
    }
}
