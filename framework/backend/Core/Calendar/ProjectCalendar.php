<?php

declare(strict_types=1);

namespace Hilos\Core\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;

/**
 * Which real hour and which day of one time zone a moment belongs to.
 *
 * The answer depends on the moment and the zone alone: no clock, process zone, database or
 * runtime state is read, and nothing is kept between calls. Neighboring periods meet without
 * gaps or overlaps, and every day is made of whole hours.
 *
 * SCAFFOLD: no production caller yet; the builder of the hourly visit cube reads it first (HIL-2847).
 */
final class ProjectCalendar
{
    /**
     * How far around a moment the zone's offset changes are read. Wider than any calendar day:
     * the longest is a date the clocks repeat almost whole, about two days.
     */
    private const int LOOKAROUND_SECONDS = 3 * TimeConstants::SECONDS_PER_DAY;

    /**
     * @param DateTimeZone $zone Zone whose hours and days are resolved
     */
    public function __construct(private readonly DateTimeZone $zone)
    {
    }

    /**
     * @return self Calendar of the project time zone
     * @throws EnvException When the project time zone cannot be read
     */
    public static function fromEnv(): self
    {
        return new self(new DateTimeZone(Hilos::$env[EnvConstants::HILOS_PROJECT_TIME_ZONE]->string()));
    }

    /**
     * An offset change ends the hour it falls into, so a repeated local hour is two periods, a
     * skipped one is none, and a half-hour change leaves a shorter one.
     *
     * @param int $momentMs Moment in UTC epoch milliseconds
     * @return CalendarPeriod Hour containing the moment
     */
    public function hourAt(int $momentMs): CalendarPeriod
    {
        $second = self::floorDivide($momentMs, TimeConstants::MS_PER_SECOND);
        $spans = $this->offsetSpansAround($second);
        $index = 0;
        while ($spans[$index][1] <= $second) {
            $index++;
        }

        [$spanStart, $spanEnd, $offset] = $spans[$index];
        $hour = self::floorDivide($second + $offset, TimeConstants::SECONDS_PER_HOUR) * TimeConstants::SECONDS_PER_HOUR - $offset;

        return new CalendarPeriod(
            max($hour, $spanStart) * TimeConstants::MS_PER_SECOND,
            min($hour + TimeConstants::SECONDS_PER_HOUR, $spanEnd) * TimeConstants::MS_PER_SECOND,
            $offset,
        );
    }

    /**
     * A day runs from the first moment its local date is reached to the first moment a later date
     * is. Clocks set back across midnight do not return to the previous day.
     *
     * @param int $momentMs Moment in UTC epoch milliseconds
     * @return CalendarPeriod Day containing the moment
     */
    public function dayAt(int $momentMs): CalendarPeriod
    {
        $second = self::floorDivide($momentMs, TimeConstants::MS_PER_SECOND);
        $spans = $this->offsetSpansAround($second);
        $date = self::floorDivide($second + $this->offsetAt($second), TimeConstants::SECONDS_PER_DAY);
        $end = self::firstSecondOfDate($spans, $date + 1);
        // The clocks were set back across midnight: a later date has been reached already.
        while ($end <= $second) {
            $date++;
            $end = self::firstSecondOfDate($spans, $date + 1);
        }
        $start = self::firstSecondOfDate($spans, $date);

        return new CalendarPeriod(
            $start * TimeConstants::MS_PER_SECOND,
            $end * TimeConstants::MS_PER_SECOND,
            $this->offsetAt($start),
        );
    }

    /**
     * First second whose local date is not earlier than the given one. The last span has no end,
     * so the search always finds it.
     *
     * @param non-empty-list<array{int, int, int}> $spans Offset spans in time order
     * @param int $date Local date as the number of days since 1970-01-01
     * @return int UTC epoch second
     */
    private static function firstSecondOfDate(array $spans, int $date): int
    {
        for ($index = 0; ; $index++) {
            [$spanStart, $spanEnd, $offset] = $spans[$index];
            $candidate = max($spanStart, $date * TimeConstants::SECONDS_PER_DAY - $offset);
            if ($candidate < $spanEnd) {
                return $candidate;
            }
        }
    }

    /**
     * Integer division rounded down, which intdiv() does not do below zero.
     *
     * @param int $value Dividend of either sign
     * @param int $unit Positive divisor
     * @return int Quotient rounded towards negative infinity
     */
    private static function floorDivide(int $value, int $unit): int
    {
        return intdiv($value, $unit) - ($value % $unit < 0 ? 1 : 0);
    }

    /**
     * Stretches of constant offset around a second, as start, end and offset in seconds. The outer
     * two are open: PHP_INT_MIN starts the first and PHP_INT_MAX ends the last. A transition that
     * keeps the offset, changing only the name or the daylight flag, separates nothing.
     *
     * @param int $second UTC epoch second to look around
     * @return non-empty-list<array{int, int, int}> Spans in time order
     */
    private function offsetSpansAround(int $second): array
    {
        $transitions = $this->zone->getTransitions($second - self::LOOKAROUND_SECONDS, $second + self::LOOKAROUND_SECONDS);
        if ($transitions === false) {
            // PHP opens names such as EST and CET as abbreviations: one offset, no transitions.
            return [[PHP_INT_MIN, PHP_INT_MAX, $this->offsetAt($second)]];
        }

        $spans = [];
        $start = PHP_INT_MIN;
        $offset = $transitions[0]['offset'];
        foreach ($transitions as $transition) {
            if ($transition['offset'] !== $offset) {
                $spans[] = [$start, $transition['ts'], $offset];
                $start = $transition['ts'];
                $offset = $transition['offset'];
            }
        }
        $spans[] = [$start, PHP_INT_MAX, $offset];

        return $spans;
    }

    /**
     * @param int $second UTC epoch second
     * @return int Zone offset from UTC in seconds at that second
     */
    private function offsetAt(int $second): int
    {
        return $this->zone->getOffset(DateTimeImmutable::createFromTimestamp($second));
    }
}
