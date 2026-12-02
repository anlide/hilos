<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

use DateTimeImmutable;
use DateTimeZone;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;

/**
 * Calendar key for an archive month in UTC.
 */
final readonly class ChangeLogMonth
{
    private const string FORMAT = 'Y-m';
    private const int MONTHS_PER_YEAR = 12;

    private function __construct(private DateTimeImmutable $start)
    {
    }

    /**
     * @param string $month Calendar key in YYYY-MM form
     * @return self UTC calendar month
     *
     * @throws InvalidFormatException When the key is not a valid YYYY-MM month
     */
    public static function fromString(string $month): self
    {
        if (preg_match('/\A[0-9]{4}-(0[1-9]|1[0-2])\z/', $month) !== 1) {
            throw new InvalidFormatException('Expected a change log month in YYYY-MM form');
        }

        $start = DateTimeImmutable::createFromFormat('!' . self::FORMAT, $month, new DateTimeZone(TimeConstants::UTC_TIME_ZONE));
        if ($start === false) {
            throw new InvalidFormatException('Cannot parse the change log month');
        }

        return new self($start);
    }

    /**
     * @param int $nowMs Unix epoch milliseconds
     * @return self UTC month containing that moment
     *
     * @throws InvalidFormatException When the year cannot be represented in YYYY-MM form
     */
    public static function current(int $nowMs): self
    {
        $seconds = intdiv($nowMs, TimeConstants::MS_PER_SECOND);
        if ($nowMs < 0 && $nowMs % TimeConstants::MS_PER_SECOND !== 0) {
            --$seconds;
        }

        return self::fromString(gmdate(self::FORMAT, $seconds));
    }

    /**
     * @return int Inclusive month start in Unix epoch milliseconds
     */
    public function startMs(): int
    {
        return $this->start->getTimestamp() * TimeConstants::MS_PER_SECOND;
    }

    /**
     * @return int Exclusive month end in Unix epoch milliseconds
     */
    public function endMs(): int
    {
        return $this->start->modify('+1 month')->getTimestamp() * TimeConstants::MS_PER_SECOND;
    }

    /**
     * @param int $months Nonnegative number of UTC calendar months to go back
     * @return self UTC month at the shifted boundary
     * @throws InvalidArgumentException When the offset is negative
     * @throws InvalidFormatException When the shifted year cannot be represented in YYYY-MM form
     */
    public function monthsEarlier(int $months): self
    {
        if ($months < 0) {
            throw new InvalidArgumentException('A change log month offset must be nonnegative');
        }
        $year = (int)$this->start->format('Y');
        $month = (int)$this->start->format('n');
        if ($months >= $year * self::MONTHS_PER_YEAR + $month) {
            throw new InvalidFormatException('The earlier change log month is before year 0000');
        }

        return new self($this->start->modify("-{$months} months"));
    }

    /**
     * @param self $other Month to compare
     * @return bool Whether this month precedes the other
     */
    public function isBefore(self $other): bool
    {
        return $this->start < $other->start;
    }

    /**
     * @return string Calendar key in YYYY-MM form
     */
    public function toString(): string
    {
        return $this->start->format(self::FORMAT);
    }
}
