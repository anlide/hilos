<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use DateTimeZone;
use Hilos\Core\Analytics\AnalyticsCubeWindow;
use Hilos\Core\Analytics\AnalyticsVisitCube;
use Hilos\Core\Analytics\AnalyticsVisitCubeCell;
use Hilos\Core\Analytics\AnalyticsVisitCubeCount;
use Hilos\Core\Analytics\AnalyticsVisitCubeHour;
use Hilos\Core\Analytics\AnalyticsVisitCubeTotal;
use Hilos\Core\Analytics\AnalyticsVisitSlice;
use Hilos\Core\Calendar\CalendarPeriod;
use Hilos\Core\Calendar\ProjectCalendar;
use Hilos\Core\Exception\InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Answers for hours and for days made of them, on given milliseconds.
 *
 * An expected total lists guests, signed in, unknown and all, each as [visits, incomplete]. A state is a row
 * [visitSeq, startedTs, validFromTs, validUntilTs, group, endKind, endedTs, lastPresentTs, endedByTs, incomplete].
 */
final class AnalyticsVisitCubeTotalTest extends TestCase
{
    private const string GUEST = AnalyticsVisitSlice::GUEST;
    private const string SIGNED_IN = AnalyticsVisitSlice::SIGNED_IN;
    private const string UNKNOWN = AnalyticsVisitSlice::UNKNOWN;

    private const string OPEN = AnalyticsVisitSlice::OPEN;
    private const string CLOSED = AnalyticsVisitSlice::CLOSED;
    private const string UNCERTAIN = AnalyticsVisitSlice::UNCERTAIN;
    private const string UNDECIDED = AnalyticsVisitSlice::UNDECIDED;

    /** 2026-12-24 00:00 UTC. */
    private const int MIDNIGHT = 1_798_070_400_000;

    private const int MINUTE = 60_000;
    private const int HOUR = 3_600_000;

    private const array NONE = [0, false];
    private const array NO_NUMBER = [null, true];

    public function testADayCountsAVisitOnceHoweverManyHoursItTouches(): void
    {
        $visit = [
            [1, self::at(10, 50), self::at(10, 50), self::at(11, 10), self::GUEST, self::OPEN, null, null, null, false],
            [1, self::at(10, 50), self::at(11, 10), null, self::GUEST, self::CLOSED, self::at(11, 10), null, null, false],
        ];
        $hours = self::clockHours(0, 12, $visit);
        $one = [[1, false], self::NONE, self::NONE, [1, false]];
        self::assertTotal($one, AnalyticsVisitCubeTotal::hour($hours[10]), self::at(10, 0), self::at(11, 0) - 1);
        self::assertTotal($one, AnalyticsVisitCubeTotal::hour($hours[11]), self::at(11, 0), self::at(12, 0) - 1);
        self::assertTotal($one, AnalyticsVisitCubeTotal::day(...$hours), self::at(0, 0), self::at(12, 0) - 1);

        $hours = self::clockHours(0, 12, [
            ...$visit, [2, self::at(11, 15), self::at(11, 15), null, self::GUEST, self::OPEN, null, null, null, false],
        ]);
        $two = [[2, false], self::NONE, self::NONE, [2, false]];
        self::assertTotal($one, AnalyticsVisitCubeTotal::hour($hours[10]));
        self::assertTotal($two, AnalyticsVisitCubeTotal::hour($hours[11]));
        self::assertTotal($two, AnalyticsVisitCubeTotal::day(...$hours));

        $overMidnight = [
            [1, self::at(23, 50), self::at(23, 50), self::at(24, 10), self::GUEST, self::OPEN, null, null, null, false],
            [1, self::at(23, 50), self::at(24, 10), null, self::GUEST, self::CLOSED, self::at(24, 10), null, null, false],
        ];
        self::assertTotal($one, AnalyticsVisitCubeTotal::day(...self::clockHours(0, 24, $overMidnight)));
        self::assertTotal($one, AnalyticsVisitCubeTotal::day(...self::clockHours(24, 27, $overMidnight)));
    }

    public function testAProvenGroupMovesTheVisitOfTheDayAndLeavesTheEarlierHour(): void
    {
        $hours = self::clockHours(0, 12, [
            [1, self::at(10, 59), self::at(10, 59), self::at(11, 1), self::UNKNOWN, self::OPEN, null, null, null, false],
            [1, self::at(10, 59), self::at(11, 1), null, self::GUEST, self::OPEN, null, null, null, false],
        ]);
        $unknown = [self::NONE, self::NONE, [1, false], [1, false]];
        $guest = [[1, false], self::NONE, self::NONE, [1, false]];
        self::assertTotal($unknown, AnalyticsVisitCubeTotal::hour($hours[10]));
        self::assertTotal($unknown, AnalyticsVisitCubeTotal::day(...array_slice($hours, 0, 11)));
        self::assertTotal($guest, AnalyticsVisitCubeTotal::hour($hours[11]));
        self::assertTotal($guest, AnalyticsVisitCubeTotal::day(...$hours));
    }

    public function testAnHourWithoutANumberCanBelongToADayWithOne(): void
    {
        // The close was lost between 09:59 and 10:00, the return came over a minute after that.
        $returnTs = self::at(10, 1) + 1;
        $hours = self::clockHours(0, 11, [
            [1, self::at(9, 30), self::at(9, 30), self::at(9, 59), self::GUEST, self::OPEN, null, null, null, false],
            [1, self::at(9, 30), self::at(9, 59), self::at(10, 0), self::GUEST, self::UNCERTAIN, null, self::at(9, 59), null, true],
            [1, self::at(9, 30), self::at(10, 0), null, self::GUEST, self::UNCERTAIN, null, self::at(9, 59), self::at(10, 0), true],
            [2, $returnTs, $returnTs, null, self::GUEST, self::OPEN, null, null, null, false],
        ]);
        self::assertTotal([[1, true], self::NONE, self::NONE, [1, true]], AnalyticsVisitCubeTotal::hour($hours[9]));
        self::assertTotal([self::NO_NUMBER, self::NONE, self::NONE, self::NO_NUMBER], AnalyticsVisitCubeTotal::hour($hours[10]));
        self::assertTotal([[2, true], self::NONE, self::NONE, [2, true]], AnalyticsVisitCubeTotal::day(...$hours));

        // A dispute over the second opening, settled at 92 000 by another participant.
        $hours = self::hours([-1000, 91_000, 200_000], [
            [1, -100, -100, 0, self::SIGNED_IN, self::OPEN, null, null, null, false],
            [1, -100, 0, 60_000, self::SIGNED_IN, self::UNCERTAIN, null, 0, null, true],
            [1, -100, 60_000, null, self::SIGNED_IN, self::UNCERTAIN, null, 0, 60_000, true],
            [2, 90_000, 90_000, 92_000, self::SIGNED_IN, self::UNDECIDED, null, null, null, true],
            [2, 90_000, 92_000, null, self::SIGNED_IN, self::OPEN, null, null, null, false],
        ]);
        self::assertTotal([self::NONE, self::NO_NUMBER, self::NONE, self::NO_NUMBER], AnalyticsVisitCubeTotal::hour($hours[0]));
        self::assertTotal([self::NONE, self::NO_NUMBER, self::NONE, self::NO_NUMBER], AnalyticsVisitCubeTotal::day($hours[0]));
        self::assertTotal([self::NONE, [1, false], self::NONE, [1, false]], AnalyticsVisitCubeTotal::hour($hours[1]));
        self::assertTotal([self::NONE, [2, true], self::NONE, [2, true]], AnalyticsVisitCubeTotal::day(...$hours));

        // An hour put together from kept cells: a number missing in the hour marks the day on its own.
        $empty = new AnalyticsVisitCubeCell(0, 0, 0, 0, 0);
        $kept = new AnalyticsVisitCubeHour(
            new AnalyticsCubeWindow(new CalendarPeriod(0, 100, 0), 0, 99), new AnalyticsVisitCubeCell(1, 1, 0, 2, 0), $empty, $empty,
        );
        self::assertTotal([[2, true], self::NONE, self::NONE, [2, true]], AnalyticsVisitCubeTotal::day($kept));
    }

    /** At 126 000 late proof joins three visits into the first of them. */
    public function testALateJoinTakesBackOnlyVisitsOfItsOwnDay(): void
    {
        $joined = [
            [1, 0, 0, 1000, self::UNKNOWN, self::OPEN, null, null, null, false],
            [1, 0, 1000, 126_000, self::UNKNOWN, self::CLOSED, 1000, null, null, false],
            [2, 61_001, 61_001, 65_000, self::UNKNOWN, self::OPEN, null, null, null, false],
            [2, 61_001, 65_000, 126_000, self::UNKNOWN, self::CLOSED, 65_000, null, null, false],
            [3, 125_001, 125_001, 126_000, self::UNKNOWN, self::OPEN, null, null, null, false],
            [1, 0, 126_000, 129_000, self::UNKNOWN, self::OPEN, null, null, null, true],
            [1, 0, 129_000, null, self::UNKNOWN, self::UNCERTAIN, null, 129_000, null, true],
        ];
        $hours = self::hours([-5000, 60_000, 120_000, 125_500, 140_000], $joined);
        foreach ([[1, false], [2, false], [3, false], [1, true]] as $index => $count) {
            self::assertTotal(
                [self::NONE, self::NONE, $count, $count],
                AnalyticsVisitCubeTotal::day(...array_slice($hours, 0, $index + 1)),
            );
        }
        // The first two closed before this day, so the join only replaces the third by the first.
        $hours = self::hours([120_000, 125_500, 140_000], $joined);
        self::assertTotal([self::NONE, self::NONE, [1, false], [1, false]], AnalyticsVisitCubeTotal::day($hours[0]));
        self::assertTotal([self::NONE, self::NONE, [1, true], [1, true]], AnalyticsVisitCubeTotal::day(...$hours));

        // Hours add up to one pass over the whole stretch, wherever it starts and ends.
        $edges = [
            -5000, 0, 1, 1000, 1001, 61_001, 61_002, 65_000, 65_001,
            125_001, 125_002, 126_000, 126_001, 129_000, 129_001, 140_000,
        ];
        foreach ($edges as $from => $dayStartTs) {
            for ($to = $from + 1; $to < count($edges); ++$to) {
                self::assertSame(
                    self::visits(AnalyticsVisitCubeTotal::hour(self::hours([$dayStartTs, $edges[$to]], $joined)[0])),
                    self::visits(AnalyticsVisitCubeTotal::day(...self::hours(array_slice($edges, $from, $to - $from + 1), $joined))),
                    "From $dayStartTs to $edges[$to]",
                );
            }
        }
    }

    public function testADayIsItsRealHoursFromTheFirstWithoutABreak(): void
    {
        $calendar = new ProjectCalendar(new DateTimeZone('Europe/Warsaw'));
        // 29 March and 25 October 2026: the clocks go forward, then back.
        foreach ([[1_774_738_800_000, 1_774_821_600_000, 23], [1_792_879_200_000, 1_792_969_200_000, 25]] as [$startTs, $endTs, $count]) {
            $day = $calendar->dayAt($startTs + 12 * self::HOUR);
            self::assertSame([$startTs, $endTs], [$day->startMs, $day->endMs]);
            // One person stays from the day before, a guest drops in at the half of every real hour.
            $states = [[1, $startTs - 1, $startTs - 1, null, self::SIGNED_IN, self::OPEN, null, null, null, false]];
            for ($ts = $startTs + 30 * self::MINUTE; $ts < $endTs; $ts += self::HOUR) {
                $states[] = [count($states) + 1, $ts, $ts, null, self::GUEST, self::CLOSED, $ts, null, null, false];
            }
            foreach ([[$endTs - 1, $count], [$endTs - 50 * self::MINUTE, $count - 1]] as [$throughTs, $guests]) {
                $hours = [];
                for ($ts = $startTs; $ts < $endTs; $ts = $period->endMs) {
                    $period = $calendar->hourAt($ts);
                    $window = AnalyticsCubeWindow::within($period, $day->startMs, $startTs, $throughTs);
                    self::assertNotNull($window);
                    $hours[] = self::calculate($window, $states);
                }
                self::assertCount($count, $hours);
                self::assertTotal(
                    [[$guests, false], [1, false], self::NONE, [$guests + 1, false]],
                    AnalyticsVisitCubeTotal::day(...$hours),
                    $startTs,
                    $throughTs,
                );
            }
        }

        [$first, $second, $third] = self::hours([0, 100, 200, 300], []);
        $partial = self::calculate(new AnalyticsCubeWindow(new CalendarPeriod(0, 100, 0), 0, 50), []);
        $nextDay = self::hours([100, 200], [])[0];
        self::assertTotal(
            [self::NONE, self::NONE, self::NONE, self::NONE],
            AnalyticsVisitCubeTotal::day($first, $second, $third),
            0,
            299,
        );
        self::assertTotal([self::NONE, self::NONE, self::NONE, self::NONE], AnalyticsVisitCubeTotal::day($partial), 0, 50);
        foreach ([
            'does not begin with its first hour' => [$second, $third],
            'has a hole' => [$first, $third],
            'has a partial hour before the last' => [$partial, $second],
            'goes on into another day' => [$first, $nextDay],
        ] as $case => $hours) {
            try {
                AnalyticsVisitCubeTotal::day(...$hours);
            } catch (InvalidArgumentException) {
                continue;
            }
            self::fail("A day was accepted that $case");
        }
    }

    public function testAGapOverTheStartOfTheDayLeavesItWithoutNumbers(): void
    {
        $returned = [
            [1, 80, 80, 90, self::GUEST, self::UNDECIDED, null, null, null, true],
            [1, 80, 150, 200, self::GUEST, self::UNCERTAIN, null, 140, null, true],
            [1, 80, 200, null, self::GUEST, self::OPEN, null, null, null, true],
        ];
        $nothing = [self::NO_NUMBER, self::NO_NUMBER, self::NO_NUMBER, self::NO_NUMBER];
        $hours = self::hours([145, 160, 210, 300], $returned);
        self::assertTotal([self::NO_NUMBER, self::NONE, self::NONE, self::NO_NUMBER], AnalyticsVisitCubeTotal::hour($hours[0]));
        self::assertTotal([[1, true], self::NONE, self::NONE, [1, true]], AnalyticsVisitCubeTotal::hour($hours[1]));
        foreach ([1, 2, 3] as $count) {
            self::assertTotal($nothing, AnalyticsVisitCubeTotal::day(...array_slice($hours, 0, $count)));
        }

        // Back on the first moment of the second hour: that hour is exact, the day still is not.
        $hours = self::hours([145, 150, 210], $returned);
        self::assertTotal([[1, true], self::NONE, self::NONE, [1, true]], AnalyticsVisitCubeTotal::hour($hours[1]));
        self::assertTotal($nothing, AnalyticsVisitCubeTotal::day(...$hours));

        // Gone on the first moment of the second hour: that hour has no number, the day keeps its own.
        $hours = self::hours([85, 90, 110], [
            [1, 80, 80, 90, self::GUEST, self::OPEN, null, null, null, false],
            [1, 80, 100, null, self::GUEST, self::OPEN, null, null, null, false],
        ]);
        self::assertTotal([self::NO_NUMBER, self::NONE, self::NONE, self::NO_NUMBER], AnalyticsVisitCubeTotal::hour($hours[1]));
        self::assertTotal([[1, true], self::NONE, self::NONE, [1, true]], AnalyticsVisitCubeTotal::day(...$hours));
    }

    /** The first hour comes from an earlier publication than the second. */
    public function testADayOfTwoPublicationsNeverTurnsAChangedPastIntoAnExactNumber(): void
    {
        $edges = [self::at(0, 0), self::at(1, 0), self::at(2, 0)];
        $startTs = self::at(-2, 0);
        $lastTs = self::at(-1, 0);
        $first = self::hours($edges, [[1, $startTs, $startTs, null, self::SIGNED_IN, self::OPEN, null, null, null, false]])[0];
        $second = self::hours($edges, [
            [1, $startTs, $startTs, $lastTs, self::SIGNED_IN, self::OPEN, null, null, null, false],
            [1, $startTs, $lastTs, null, self::SIGNED_IN, self::UNCERTAIN, null, $lastTs, null, true],
        ])[1];
        self::assertTotal([self::NONE, self::NO_NUMBER, self::NONE, self::NO_NUMBER], AnalyticsVisitCubeTotal::hour($second));
        self::assertTotal([self::NONE, [1, true], self::NONE, [1, true]], AnalyticsVisitCubeTotal::day($first, $second));

        // The earlier publication did not know a visit that the later one moves to another group.
        $first = self::hours($edges, [])[0];
        $second = self::hours($edges, [
            [1, self::at(0, 10), self::at(0, 10), self::at(1, 20), self::UNKNOWN, self::OPEN, null, null, null, false],
            [1, self::at(0, 10), self::at(1, 20), null, self::GUEST, self::OPEN, null, null, null, false],
        ])[1];
        self::assertSame(-1, $first->unknown->dayVisits + $second->unknown->dayVisits);
        self::assertTotal([[1, false], self::NONE, self::NO_NUMBER, self::NO_NUMBER], AnalyticsVisitCubeTotal::day($first, $second));
    }

    /**
     * @param list<array{?int, bool}> $expected Guests, signed in, unknown and all
     * @param AnalyticsVisitCubeTotal $total Calculated answer
     * @param ?int $startTs Its first moment, null to leave it out
     * @param ?int $throughTs Its last moment, null to leave it out
     */
    private static function assertTotal(array $expected, AnalyticsVisitCubeTotal $total, ?int $startTs = null, ?int $throughTs = null): void
    {
        self::assertSame($expected, array_map(
            static fn (AnalyticsVisitCubeCount $count): array => [$count->visits, $count->incomplete],
            [$total->guests, $total->signedIn, $total->unknown, $total->all],
        ));
        if ($startTs !== null) {
            self::assertSame([$startTs, $throughTs], [$total->startTs, $total->throughTs]);
        }
    }

    /** @return list<?int> Guests, signed in, unknown and all */
    private static function visits(AnalyticsVisitCubeTotal $total): array
    {
        return [$total->guests->visits, $total->signedIn->visits, $total->unknown->visits, $total->all->visits];
    }

    /**
     * @param int $from First hour since midnight, the start of its day
     * @param int $to Hour after the last one
     * @param list<array> $states Rows of one session
     * @return list<AnalyticsVisitCubeHour> Whole clock hours
     */
    private static function clockHours(int $from, int $to, array $states): array
    {
        return self::hours(range(self::at($from, 0), self::at($to, 0), self::HOUR), $states);
    }

    /**
     * @param non-empty-list<int> $edges Start of the day, then the end of every hour
     * @param list<array> $states Rows of one session
     * @return list<AnalyticsVisitCubeHour> Whole hours between the edges
     */
    private static function hours(array $edges, array $states): array
    {
        $hours = [];
        for ($index = 1; $index < count($edges); ++$index) {
            $period = new CalendarPeriod($edges[$index - 1], $edges[$index], 0);
            $hours[] = self::calculate(new AnalyticsCubeWindow($period, $edges[0], $edges[$index] - 1), $states);
        }

        return $hours;
    }

    /** @param list<array> $states Rows of one session */
    private static function calculate(AnalyticsCubeWindow $window, array $states): AnalyticsVisitCubeHour
    {
        $cube = new AnalyticsVisitCube($window);
        foreach ($states as $row) {
            $cube->add(7, new AnalyticsVisitSlice(...$row));
        }

        return $cube->hour();
    }

    /** @return int Moment that many hours and minutes after midnight, a negative hour being yesterday's */
    private static function at(int $hour, int $minute): int
    {
        return self::MIDNIGHT + ($hour * 60 + $minute) * self::MINUTE;
    }
}
