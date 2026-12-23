<?php

declare(strict_types=1);

namespace Hilos\Core\Calendar;

/**
 * One real calendar hour or day, the half-open interval `[startMs, endMs)`.
 *
 * The start identifies the period: a local label repeats when the clocks go back.
 */
final readonly class CalendarPeriod
{
    /**
     * @param int $startMs First moment of the period in UTC epoch milliseconds
     * @param int $endMs First moment of the next period in UTC epoch milliseconds, outside this one
     * @param int $offsetSeconds Zone offset from UTC in seconds at startMs
     */
    public function __construct(
        public int $startMs,
        public int $endMs,
        public int $offsetSeconds,
    ) {
    }
}
