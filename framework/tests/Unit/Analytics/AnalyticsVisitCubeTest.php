<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Core\Analytics\AnalyticsCubeWindow;
use Hilos\Core\Analytics\AnalyticsVisitCube;
use Hilos\Core\Analytics\AnalyticsVisitCubeCell;
use Hilos\Core\Analytics\AnalyticsVisitCubeHour;
use Hilos\Core\Analytics\AnalyticsVisitSlice;
use Hilos\Core\Calendar\CalendarPeriod;
use PHPUnit\Framework\TestCase;

/**
 * One hour calculated from visit states on given milliseconds.
 *
 * Every case compares all three cells and is calculated with its states in both orders. An expected cell is
 * [visits, undecided, incomplete, dayVisits, dayUndecided]; a group left out has only zeros.
 */
final class AnalyticsVisitCubeTest extends TestCase
{
    private const string GUEST = AnalyticsVisitSlice::GUEST;
    private const string SIGNED_IN = AnalyticsVisitSlice::SIGNED_IN;
    private const string UNKNOWN = AnalyticsVisitSlice::UNKNOWN;

    private const int SNAPSHOT_ID = 7;

    /** 2026-12-24 00:00 UTC, the start of the day unless a case names another. */
    private const int MIDNIGHT = 1_798_070_400_000;

    private const int MINUTE = 60_000;

    public function testAVisitCountsOnceInEveryHourItTouches(): void
    {
        $first = [
            self::open(1, self::at(10, 50), self::at(10, 50), self::at(11, 10), self::GUEST),
            self::closed(1, self::at(10, 50), self::at(11, 10), self::GUEST),
        ];
        self::assertHour([self::GUEST => [1, 0, 0, 1, 0]], 10, ...$first);
        self::assertHour([self::GUEST => [1, 0, 0, 0, 0]], 11, ...$first);
        self::assertHour([], 12, ...$first);

        $second = self::open(2, self::at(11, 15), self::at(11, 15), null, self::GUEST);
        self::assertHour([self::GUEST => [1, 0, 0, 1, 0]], 10, $second, ...$first);
        self::assertHour([self::GUEST => [2, 0, 0, 1, 0]], 11, $second, ...$first);
        self::assertHour([self::GUEST => [1, 0, 0, 0, 0]], 12, $second, ...$first);

        // The last confirmed moment is the start of the visit, or the millisecond before it.
        self::assertCells([self::GUEST => [1, 0, 0, 1, 0]], self::clockHour(10, self::at(10, 50)), ...$first);
        self::assertCells([], self::clockHour(10, self::at(10, 50) - 1), ...$first);

        // Started yesterday: the day counts it in its first hour.
        $carried = [
            self::open(1, self::at(-1, 50), self::at(-1, 50), self::at(0, 10), self::GUEST),
            self::closed(1, self::at(-1, 50), self::at(0, 10), self::GUEST),
        ];
        self::assertHour([self::GUEST => [1, 0, 0, 1, 0]], 0, ...$carried);
        self::assertHour([], 1, ...$carried);

        // A close at 11:00 is still presence there, a start at 11:00 is not yet the hour before.
        $edges = [
            self::open(1, self::at(10, 30), self::at(10, 30), self::at(11, 0), self::GUEST),
            self::closed(1, self::at(10, 30), self::at(11, 0), self::GUEST),
            self::open(2, self::at(11, 0), self::at(11, 0), null, self::GUEST),
        ];
        self::assertHour([self::GUEST => [1, 0, 0, 1, 0]], 10, ...$edges);
        self::assertHour([self::GUEST => [2, 0, 0, 1, 0]], 11, ...$edges);
        self::assertHour(
            [],
            11,
            self::open(1, self::at(10, 30), self::at(10, 30), self::at(11, 0) - 1, self::GUEST),
            self::closed(1, self::at(10, 30), self::at(11, 0) - 1, self::GUEST),
        );

        // Opened and closed in the same millisecond, inside an hour and on its first moment.
        $instant = [
            self::closed(1, self::at(10, 30), self::at(10, 30), self::GUEST),
            self::closed(2, self::at(11, 0), self::at(11, 0), self::GUEST),
        ];
        self::assertHour([self::GUEST => [1, 0, 0, 1, 0]], 10, ...$instant);
        self::assertHour([self::GUEST => [1, 0, 0, 1, 0]], 11, ...$instant);
        self::assertHour([], 12, ...$instant);

        // An open connection without events stays a visit, and a new one for every day.
        $idle = self::open(1, self::at(8, 0), self::at(8, 0), null, self::GUEST);
        self::assertHour([self::GUEST => [1, 0, 0, 1, 0]], 8, $idle);
        self::assertHour([self::GUEST => [1, 0, 0, 0, 0]], 20, $idle);
        self::assertHour([self::GUEST => [1, 0, 0, 1, 0]], 24, $idle);
    }

    public function testAVisitBelongsToItsGroupAtTheEndOfTheHour(): void
    {
        // The guest signs in, then an administrator takes the session over: three visits.
        $people = [
            self::open(1, self::at(10, 5), self::at(10, 5), self::at(10, 40), self::GUEST),
            self::closed(1, self::at(10, 5), self::at(10, 40), self::GUEST),
            self::open(2, self::at(10, 40), self::at(10, 40), self::at(10, 50), self::SIGNED_IN),
            self::closed(2, self::at(10, 40), self::at(10, 50), self::SIGNED_IN),
            self::open(3, self::at(10, 50), self::at(10, 50), null, self::SIGNED_IN),
            self::open(4, self::at(10, 20), self::at(10, 20), null, self::UNKNOWN),
        ];
        self::assertHour([
            self::GUEST => [1, 0, 0, 1, 0], self::SIGNED_IN => [2, 0, 0, 2, 0], self::UNKNOWN => [1, 0, 0, 1, 0],
        ], 10, ...$people);
        self::assertHour([self::SIGNED_IN => [1, 0, 0, 0, 0], self::UNKNOWN => [1, 0, 0, 0, 0]], 11, ...$people);

        // Proof after the hour leaves that hour alone and moves the day's visit in its own hour.
        foreach ([self::at(11, 1), self::at(11, 0)] as $provenTs) {
            $proven = [
                self::open(1, self::at(10, 59), self::at(10, 59), $provenTs, self::UNKNOWN),
                self::open(1, self::at(10, 59), $provenTs, null, self::GUEST),
            ];
            self::assertHour([self::UNKNOWN => [1, 0, 0, 1, 0]], 10, ...$proven);
            self::assertHour([self::GUEST => [1, 0, 0, 1, 0], self::UNKNOWN => [0, 0, 0, -1, 0]], 11, ...$proven);
            self::assertHour([self::GUEST => [1, 0, 0, 0, 0]], 12, ...$proven);
        }
        $early = [
            self::open(1, self::at(10, 59), self::at(10, 59), self::at(11, 0) - 1, self::UNKNOWN),
            self::open(1, self::at(10, 59), self::at(11, 0) - 1, null, self::GUEST),
        ];
        self::assertHour([self::GUEST => [1, 0, 0, 1, 0]], 10, ...$early);
        self::assertHour([self::GUEST => [1, 0, 0, 0, 0]], 11, ...$early);

        // Contradicting proof takes the group back.
        $contradicted = [
            self::open(1, self::at(10, 10), self::at(10, 10), self::at(11, 30), self::GUEST),
            self::open(1, self::at(10, 10), self::at(11, 30), null, self::UNKNOWN, incomplete: true),
        ];
        self::assertHour([self::GUEST => [1, 0, 0, 1, 0]], 10, ...$contradicted);
        self::assertHour([self::GUEST => [0, 0, 0, -1, 0], self::UNKNOWN => [1, 0, 1, 1, 0]], 11, ...$contradicted);
        self::assertHour([self::UNKNOWN => [1, 0, 1, 0, 0]], 12, ...$contradicted);
    }

    /** Last proven at $last, certainly over by $by: the hour counts the visit, leaves it undecided or omits it. */
    public function testAnUnknownEndCountsAsFarAsItsBoundsAgree(): void
    {
        foreach ([
            'present in the hour' => [self::at(11, 5), self::at(11, 6), [1, 0, 0, 1, 0], [1, 0, 1, 0, 0]],
            'present at its first moment' => [self::at(11, 0), self::at(11, 6), [1, 0, 0, 1, 0], [1, 0, 1, 0, 0]],
            'either side of its start' => [self::at(10, 40), self::at(11, 20), [1, 0, 1, 1, 0], [0, 1, 1, 0, 0]],
            'perhaps present at its first moment' => [self::at(10, 40), self::at(11, 0), [1, 0, 1, 1, 0], [0, 1, 1, 0, 0]],
            'over before the hour' => [self::at(10, 40), self::at(11, 0) - 1, [1, 0, 1, 1, 0], [0, 0, 0, 0, 0]],
        ] as [$last, $by, $ten, $eleven]) {
            $lost = [
                self::open(1, self::at(10, 10), self::at(10, 10), $last, self::GUEST),
                self::uncertain(1, self::at(10, 10), $last, $by, self::GUEST, $last, null),
                self::uncertain(1, self::at(10, 10), $by, null, self::GUEST, $last, $by),
            ];
            self::assertHour([self::GUEST => $ten], 10, ...$lost);
            self::assertHour([self::GUEST => $eleven], 11, ...$lost);
        }

        // Without an upper bound every later hour stays open, and so does the next day.
        $unbounded = [
            self::open(1, self::at(10, 10), self::at(10, 10), self::at(10, 40), self::GUEST),
            self::uncertain(1, self::at(10, 10), self::at(10, 40), null, self::GUEST, self::at(10, 40), null),
        ];
        self::assertHour([self::GUEST => [0, 1, 1, 0, 0]], 20, ...$unbounded);
        self::assertHour([self::GUEST => [0, 1, 1, 0, 1]], 24, ...$unbounded);
        self::assertHour([self::GUEST => [0, 1, 1, 0, 0]], 29, ...$unbounded);

        // A bound that arrives on the next day and lies before it settles that day.
        $settled = [
            self::uncertain(1, self::at(10, 10), self::at(10, 40), self::at(25, 30), self::GUEST, self::at(10, 40), null),
            self::uncertain(1, self::at(10, 10), self::at(25, 30), null, self::GUEST, self::at(10, 40), self::at(23, 50)),
        ];
        self::assertHour([self::GUEST => [0, 1, 1, 0, 1]], 24, ...$settled);
        self::assertHour([self::GUEST => [0, 0, 0, 0, -1]], 25, ...$settled);
    }

    public function testADisputedOpeningLeavesOnlyItsOwnPeriodUndecided(): void
    {
        $disputed = self::undecided(1, self::at(10, 30), self::at(10, 30), null, self::UNKNOWN);
        self::assertHour([self::UNKNOWN => [0, 1, 1, 0, 1]], 10, $disputed);
        self::assertHour([self::UNKNOWN => [1, 0, 1, 0, 0]], 11, $disputed);
        self::assertHour([self::UNKNOWN => [1, 0, 1, 1, 0]], 24, $disputed);
        self::assertHour([self::UNKNOWN => [1, 0, 1, 0, 0]], 25, $disputed);

        // Opened on the first moment of an hour, the dispute belongs to that hour.
        $onTheEdge = self::undecided(1, self::at(11, 0), self::at(11, 0), null, self::UNKNOWN);
        self::assertHour([], 10, $onTheEdge);
        self::assertHour([self::UNKNOWN => [0, 1, 1, 0, 1]], 11, $onTheEdge);

        $closedTs = self::at(11, 10);
        $closed = [
            self::undecided(1, self::at(10, 30), self::at(10, 30), $closedTs, self::UNKNOWN),
            self::undecided(1, self::at(10, 30), $closedTs, null, self::UNKNOWN, $closedTs, $closedTs, $closedTs),
        ];
        self::assertHour([self::UNKNOWN => [1, 0, 1, 0, 0]], 11, ...$closed);
        self::assertHour([], 12, ...$closed);

        // Its end is unknown as well: the bounds decide the later hours.
        $last = self::at(10, 40);
        $by = self::at(11, 20);
        $lost = [
            self::undecided(1, self::at(10, 30), self::at(10, 30), $last, self::UNKNOWN),
            self::undecided(1, self::at(10, 30), $last, $by, self::UNKNOWN, null, $last),
            self::undecided(1, self::at(10, 30), $by, null, self::UNKNOWN, null, $last, $by),
        ];
        self::assertHour([self::UNKNOWN => [0, 1, 1, 0, 1]], 10, ...$lost);
        self::assertHour([self::UNKNOWN => [0, 1, 1, 0, 0]], 11, ...$lost);
        self::assertHour([], 12, ...$lost);

        // Another participant proves the opening separate and gives the day its visit back.
        $settled = [
            self::undecided(1, self::at(10, 30), self::at(10, 30), self::at(11, 20), self::UNKNOWN),
            self::open(1, self::at(10, 30), self::at(11, 20), null, self::SIGNED_IN),
        ];
        self::assertHour([self::SIGNED_IN => [1, 0, 0, 1, 0], self::UNKNOWN => [0, 0, 0, 0, -1]], 11, ...$settled);
    }

    public function testAnEarlierVisitWithoutAStateAtTheStartIsUndecided(): void
    {
        $dispute = [
            self::undecided(1, 80, 80, 90, self::UNKNOWN),
            self::undecided(1, 80, 100, 120, self::UNKNOWN),
        ];
        self::assertCells([self::UNKNOWN => [0, 0, 0, 0, -1]], self::window(85, 95, 0), ...$dispute);
        self::assertCells([self::UNKNOWN => [0, 1, 1, 0, 1]], self::window(95, 110, 0), ...$dispute);
        // The state replaced within the hour proves its start.
        self::assertCells([self::UNKNOWN => [1, 0, 1, 0, 0]], self::window(85, 110, 0), ...$dispute);
        // Back on the first moment of the hour.
        self::assertCells([self::UNKNOWN => [1, 0, 1, 0, 1]], self::window(100, 110, 0), ...$dispute);

        // The gap alone marks the hour incomplete.
        $visit = [self::open(1, 80, 80, 90, self::GUEST), self::open(1, 80, 100, null, self::GUEST)];
        self::assertCells([self::GUEST => [0, 1, 1, 1, 0]], self::window(95, 110, 0), ...$visit);

        // Older than the day and absent where the day goes on from: every group of the day is marked.
        $marked = [self::SIGNED_IN => [0, 0, 0, 0, 1], self::UNKNOWN => [0, 0, 0, 0, 1]];
        foreach ([95, 92] as $dayStartTs) {
            self::assertCells([self::GUEST => [0, 1, 1, 1, 1]] + $marked, self::window(95, 110, $dayStartTs), ...$visit);
        }

        // One millisecond apart. Gone exactly at the start: the hour has no number, the day is exact.
        self::assertCells([self::GUEST => [0, 1, 1, 0, 0]], self::window(90, 110, 85), ...$visit);
        // Back exactly at the start: the hour is exact, the day has no number. A day starting there is exact too.
        self::assertCells([self::GUEST => [1, 0, 0, 1, 1]] + $marked, self::window(100, 110, 85), ...$visit);
        self::assertCells([self::GUEST => [1, 0, 0, 1, 0]], self::window(100, 110, 100), ...$visit);

        // The first state can be later than the start of the visit.
        $late = self::uncertain(2, 1000, 1200, null, self::SIGNED_IN, 1200, null);
        self::assertCells([], self::window(1000, 1100, 0), $late);
        self::assertCells([self::SIGNED_IN => [1, 0, 1, 1, 0]], self::window(1000, 1300, 0), $late);
        self::assertCells([self::SIGNED_IN => [0, 1, 1, 1, 0]], self::window(1100, 1300, 0), $late);
        self::assertCells([self::SIGNED_IN => [1, 0, 1, 1, 0]], self::window(1200, 1300, 0), $late);

        // Neither another sequence of the session nor the same one of another session fills the gap.
        $cube = new AnalyticsVisitCube(self::window(95, 110, 92));
        $cube->add(self::SNAPSHOT_ID, self::open(1, 80, 100, null, self::GUEST));
        foreach ([[self::SNAPSHOT_ID, 2], [8, 1]] as [$snapshotId, $visitSeq]) {
            $cube->add($snapshotId, self::open($visitSeq, 80, 80, 105, self::GUEST));
            $cube->add($snapshotId, self::closed($visitSeq, 80, 105, self::GUEST));
        }
        self::assertSame(self::cells([self::GUEST => [2, 1, 1, 1, 1]] + $marked), self::calculated($cube->hour()));
    }

    public function testOrderPortionsAndStatesOutsideTheWindowChangeNothing(): void
    {
        $last = self::at(10, 40);
        $by = self::at(11, 20);
        $needed = [
            [7, self::open(1, self::at(-1, 0), self::at(-1, 0), null, self::SIGNED_IN)],
            [7, self::open(2, self::at(10, 59), self::at(10, 59), self::at(11, 1), self::UNKNOWN)],
            [7, self::open(2, self::at(10, 59), self::at(11, 1), null, self::GUEST)],
            [8, self::uncertain(1, self::at(10, 10), $last, $by, self::GUEST, $last, null)],
            [8, self::uncertain(1, self::at(10, 10), $by, null, self::GUEST, $last, $by)],
            [8, self::open(2, self::at(-2, 0), self::at(11, 10), null, self::GUEST)],
            [9, self::open(1, self::at(10, 50), self::at(10, 50), self::at(11, 10), self::GUEST)],
            [9, self::closed(1, self::at(10, 50), self::at(11, 10), self::GUEST)],
        ];
        $expected = self::cells([
            self::GUEST => [2, 2, 2, 2, 1], self::SIGNED_IN => [1, 0, 0, 0, 1], self::UNKNOWN => [0, 0, 0, -1, 1],
        ]);
        $outside = [
            [8, self::open(1, self::at(10, 10), self::at(10, 10), $last, self::GUEST)],
            [8, self::open(2, self::at(-2, 0), self::at(-2, 0), self::at(10, 30), self::GUEST)],
            [9, self::open(2, self::at(10, 50), self::at(10, 50), self::at(11, 0) - 1, self::GUEST)],
            [9, self::open(3, self::at(12, 0), self::at(12, 0), null, self::GUEST)],
        ];
        $closedEarlier = [[9, self::closed(2, self::at(10, 50), self::at(11, 0) - 1, self::GUEST)]];
        foreach ([$needed, [...$needed, ...$outside], [...$outside, ...$closedEarlier, ...$needed]] as $states) {
            foreach (array_keys($states) as $shift) {
                $rotated = [...array_slice($states, $shift), ...array_slice($states, 0, $shift)];
                foreach ([$rotated, array_reverse($rotated)] as $ordered) {
                    $cube = new AnalyticsVisitCube(self::clockHour(11));
                    foreach ($ordered as [$snapshotId, $slice]) {
                        $cube->add($snapshotId, $slice);
                        $cube->hour();
                    }
                    self::assertSame($expected, self::calculated($cube->hour()));
                }
            }
        }

        // A bound after the last moment reads like one not known yet.
        foreach ([null, self::at(12, 0)] as $laterTs) {
            self::assertHour(
                [self::GUEST => [1, 1, 1, 0, 0]],
                11,
                self::open(1, self::at(10, 50), self::at(10, 50), $laterTs, self::GUEST),
                self::uncertain(2, self::at(10, 10), $last, $laterTs, self::GUEST, $last, $laterTs),
            );
        }

        // In the first hour of a day the moment before it belongs to the previous day.
        self::assertHour(
            [self::GUEST => [1, 0, 0, 1, 0]],
            0,
            self::open(1, self::at(-1, 0), self::at(-1, 0), self::at(0, 0), self::UNKNOWN),
            self::open(1, self::at(-1, 0), self::at(0, 0), null, self::GUEST),
        );
    }

    /**
     * @param array<string, array{int, int, int, int, int}> $expected Cells by group
     * @param int $hour Hour since midnight, from 24 on in the next day
     * @param AnalyticsVisitSlice ...$states States of one session
     */
    private static function assertHour(array $expected, int $hour, AnalyticsVisitSlice ...$states): void
    {
        self::assertCells($expected, self::clockHour($hour), ...$states);
    }

    /**
     * @param array<string, array{int, int, int, int, int}> $expected Cells by group
     * @param AnalyticsCubeWindow $window Hour to calculate
     * @param AnalyticsVisitSlice ...$states States of one session
     */
    private static function assertCells(array $expected, AnalyticsCubeWindow $window, AnalyticsVisitSlice ...$states): void
    {
        foreach ([$states, array_reverse($states)] as $ordered) {
            $cube = new AnalyticsVisitCube($window);
            foreach ($ordered as $slice) {
                $cube->add(self::SNAPSHOT_ID, $slice);
            }
            $hour = $cube->hour();
            self::assertSame($window, $hour->window);
            self::assertSame(self::cells($expected), self::calculated($hour));
        }
    }

    /**
     * @param array<string, array{int, int, int, int, int}> $cells Cells by group
     * @return array<string, array{int, int, int, int, int}> The same with zeros for a group left out
     */
    private static function cells(array $cells): array
    {
        $empty = [0, 0, 0, 0, 0];

        return array_replace([self::GUEST => $empty, self::SIGNED_IN => $empty, self::UNKNOWN => $empty], $cells);
    }

    /**
     * @param AnalyticsVisitCubeHour $hour Calculated hour
     * @return array<string, list<int>> Its cells by group
     */
    private static function calculated(AnalyticsVisitCubeHour $hour): array
    {
        return array_map(
            static fn (AnalyticsVisitCubeCell $cell): array => [
                $cell->visits, $cell->undecided, $cell->incomplete, $cell->dayVisits, $cell->dayUndecided,
            ],
            [self::GUEST => $hour->guest, self::SIGNED_IN => $hour->signedIn, self::UNKNOWN => $hour->unknown],
        );
    }

    /**
     * @param int $hour Hour since midnight, from 24 on in the next day
     * @param ?int $throughTs Last confirmed moment, null for the whole hour
     */
    private static function clockHour(int $hour, ?int $throughTs = null): AnalyticsCubeWindow
    {
        return new AnalyticsCubeWindow(
            new CalendarPeriod(self::at($hour, 0), self::at($hour + 1, 0), 0),
            self::at(intdiv($hour, 24) * 24, 0),
            $throughTs ?? self::at($hour + 1, 0) - 1,
        );
    }

    private static function window(int $startTs, int $endTs, int $dayStartTs): AnalyticsCubeWindow
    {
        return new AnalyticsCubeWindow(new CalendarPeriod($startTs, $endTs, 0), $dayStartTs, $endTs - 1);
    }

    /** @return int Moment that many hours and minutes after midnight, a negative hour being yesterday's */
    private static function at(int $hour, int $minute): int
    {
        return self::MIDNIGHT + ($hour * 60 + $minute) * self::MINUTE;
    }

    private static function open(
        int $visitSeq,
        int $startedTs,
        int $fromTs,
        ?int $untilTs,
        string $group,
        bool $incomplete = false,
    ): AnalyticsVisitSlice {
        return new AnalyticsVisitSlice(
            $visitSeq, $startedTs, $fromTs, $untilTs, $group, AnalyticsVisitSlice::OPEN, null, null, null, $incomplete,
        );
    }

    private static function closed(int $visitSeq, int $startedTs, int $endedTs, string $group): AnalyticsVisitSlice
    {
        return new AnalyticsVisitSlice(
            $visitSeq, $startedTs, $endedTs, null, $group, AnalyticsVisitSlice::CLOSED, $endedTs, null, null, false,
        );
    }

    private static function uncertain(
        int $visitSeq,
        int $startedTs,
        int $fromTs,
        ?int $untilTs,
        string $group,
        int $lastPresentTs,
        ?int $endedByTs,
    ): AnalyticsVisitSlice {
        return new AnalyticsVisitSlice(
            $visitSeq, $startedTs, $fromTs, $untilTs, $group, AnalyticsVisitSlice::UNCERTAIN, null, $lastPresentTs, $endedByTs, true,
        );
    }

    private static function undecided(
        int $visitSeq,
        int $startedTs,
        int $fromTs,
        ?int $untilTs,
        string $group,
        ?int $endedTs = null,
        ?int $lastPresentTs = null,
        ?int $endedByTs = null,
    ): AnalyticsVisitSlice {
        return new AnalyticsVisitSlice(
            $visitSeq, $startedTs, $fromTs, $untilTs, $group, AnalyticsVisitSlice::UNDECIDED, $endedTs, $lastPresentTs, $endedByTs, true,
        );
    }
}
