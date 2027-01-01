<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Core\Calendar\CalendarPeriod;
use Hilos\Core\Exception\InvalidArgumentException;

/**
 * The part of one project hour a cube answers for: from its first moment through the last confirmed one.
 *
 * @internal
 */
final readonly class AnalyticsCubeWindow
{
    /**
     * @param CalendarPeriod $period Real hour the window belongs to
     * @param int $dayStartTs First moment of the project day containing the hour, in Unix milliseconds
     * @param int $throughTs Last moment answered for, inclusive, in Unix milliseconds
     * @throws InvalidArgumentException When the last moment is outside the hour or the day starts after it
     */
    public function __construct(
        public CalendarPeriod $period,
        public int $dayStartTs,
        public int $throughTs,
    ) {
        if ($throughTs < $period->startMs || $throughTs >= $period->endMs) {
            throw new InvalidArgumentException('A cube window must end inside its hour');
        }
        if ($dayStartTs > $period->startMs) {
            throw new InvalidArgumentException('A cube window cannot start before its day');
        }
    }

    /**
     * @param CalendarPeriod $period Real hour to answer for
     * @param int $dayStartTs First moment of the project day containing the hour
     * @param ?int $coveredFromTs Start of the continuous confirmation, null when unknown
     * @param ?int $coveredThroughTs Inclusive end of the continuous confirmation, null when unknown
     * @return ?self Window, or null when the confirmation does not reach the hour's first moment
     * @throws InvalidArgumentException When the day starts after the hour
     */
    public static function within(CalendarPeriod $period, int $dayStartTs, ?int $coveredFromTs, ?int $coveredThroughTs): ?self
    {
        if ($coveredFromTs === null || $coveredThroughTs === null
            || $coveredFromTs > $period->startMs || $coveredThroughTs < $period->startMs) {
            return null;
        }

        return new self($period, $dayStartTs, min($period->endMs - 1, $coveredThroughTs));
    }

    /**
     * @return bool Whether the window reaches the last millisecond of its hour
     */
    public function isWhole(): bool
    {
        return $this->throughTs === $this->period->endMs - 1;
    }
}
