<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use DateTimeZone;
use Hilos\Core\Analytics\AnalyticsActionActor;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsCubeWindow;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsPeriodFilter;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\AnalyticsSectionReader;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Analytics\AnalyticsVisitAuthority;
use Hilos\Core\Analytics\AnalyticsVisitCount;
use Hilos\Core\Analytics\AnalyticsVisitCube;
use Hilos\Core\Analytics\AnalyticsVisitCubeCount;
use Hilos\Core\Analytics\AnalyticsVisitCubeHour;
use Hilos\Core\Analytics\AnalyticsVisitCubeTotal;
use Hilos\Core\Analytics\AnalyticsVisitPublication;
use Hilos\Core\Analytics\AnalyticsVisitPublicationReader;
use Hilos\Core\Analytics\AnalyticsVisitPublisher;
use Hilos\Core\Analytics\AnalyticsWindowOrder;
use Hilos\Core\Calendar\CalendarPeriod;
use Hilos\Core\Calendar\ProjectCalendar;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Database\View\Collection\AnalyticsVisitSnapshots;

/**
 * The hourly visit cube over real publications: journaled facts are published, read back and counted.
 *
 * An expected answer lists guests, signed in, unknown and all. Moments are project time on 24 December 2026.
 */
final class AnalyticsVisitCubeIntegrationTest extends AnalyticsVisitWriterIntegrationTestCase
{
    private const string ZONE = 'Europe/Warsaw';

    /** 2026-12-24 00:00 in the project zone, an hour before midnight UTC. */
    private const int MIDNIGHT = 1_798_066_800_000;

    private const int MINUTE = 60_000;

    private const string GUEST_ACTION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string UNPROVEN_ACTION = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string LOST_RUN = 'cccccccccccccccccccccccccccccccc';

    /** One browser is a guest, an administrator, someone else's account, an administrator and a guest again. */
    public function testPublishedVisitsMakeTheHoursAndTheDayOfTheVisitList(): void
    {
        $writer = self::writer();
        self::load('exact ends', [
            ...self::tab('before', 'gone before midnight', self::at(-2), self::at(-1, 59)),
            ...self::tab('midnight', 'stays over midnight', self::at(-1, 40), self::at(0, 20)),
            ...self::tab('tab', 'shared', self::at(9, 50), self::at(11, 15)),
            ...self::guestAction(self::GUEST_ACTION, 'tab', self::at(9, 55)),
            self::boundary(AnalyticsPersonEvent::SIGN_IN, self::at(9, 58)),
            self::boundary(AnalyticsPersonEvent::TAKEOVER_START, self::at(10, 40), 11),
            self::boundary(AnalyticsPersonEvent::TAKEOVER_STOP, self::at(11, 5), 11),
            self::boundary(AnalyticsPersonEvent::SIGN_OUT, self::at(11, 10)),
            // Nobody is proven behind this attempt, and the tab goes on the first moment of the next hour.
            ...self::tab('other', 'nobody proven', self::at(10, 50), self::at(11)),
            AnalyticsJournalRecord::userAction(self::UNPROVEN_ACTION, 'other', null, 'edit', null, self::at(10, 55)),
        ]);
        $hours = self::hours(self::publish($writer, self::at(11, 20)), 0, 11);
        $exact = static fn (int $visits): array => [$visits, false];
        // The hour and the day through it, from midnight on.
        $expected = [
            [[0, 0, 1, 1], [0, 0, 1, 1]],
            ...array_fill(0, 8, [[0, 0, 0, 0], [0, 0, 1, 1]]),
            [[1, 1, 0, 2], [1, 1, 1, 3]],
            [[0, 2, 1, 3], [1, 2, 2, 5]],
            [[1, 2, 1, 4], [2, 3, 2, 7]],
        ];
        self::assertSame(array_keys($expected), array_keys($hours));
        foreach ($expected as $index => [$inHour, $inDay]) {
            $throughTs = $index === 11 ? self::at(11, 20) : self::at($index + 1) - 1;
            self::assertTotal(array_map($exact, $inHour), AnalyticsVisitCubeTotal::hour($hours[$index]), self::at($index), $throughTs);
            self::assertTotal(
                array_map($exact, $inDay), AnalyticsVisitCubeTotal::day(...array_slice($hours, 0, $index + 1)), self::MIDNIGHT, $throughTs,
            );
            self::assertSame([$inHour[3], $inDay[3]], self::listed($hours[$index]->window), "The list at hour $index");
        }

        // The close of this tab was never recorded: its server run had ended by 12:10.
        self::load('a lost close', [
            AnalyticsJournalRecord::wsConnectionOpen('lost', null, self::at(11, 40), self::LOST_RUN),
            AnalyticsJournalRecord::wsConnectionAttach('lost', 'lost', null, null, self::at(11, 40)),
            AnalyticsJournalRecord::wsRunEnd(self::LOST_RUN, self::at(12, 10)),
        ]);
        $hours = self::hours(self::publish($writer, self::at(12, 30)), 0, 12);
        self::assertTotal(
            [[1, false], [2, false], [2, true], [5, true]], AnalyticsVisitCubeTotal::hour($hours[11]), self::at(11), self::at(12) - 1,
        );
        self::assertTotal(
            [[0, false], [0, false], [null, true], [null, true]], AnalyticsVisitCubeTotal::hour($hours[12]), self::at(12), self::at(12, 30),
        );
        self::assertTotal(
            [[2, false], [3, false], [3, true], [8, true]], AnalyticsVisitCubeTotal::day(...$hours), self::MIDNIGHT, self::at(12, 30),
        );
    }

    /** Hours through 10:59 come from the first publication. The second one learns of the action and of the join. */
    public function testALaterPublicationKeepsClosedHoursAndCompletesTheirDay(): void
    {
        self::withLiveTab(static function (): void {
            $writer = self::writer();
            self::load('morning', [
                ...self::tab('first', 'two tabs', self::at(10, 10), self::at(10, 11)),
                ...self::tab('second', 'two tabs', self::at(10, 20), self::at(10, 50)),
                AnalyticsJournalRecord::wsConnectionOpen('live', null, self::at(10, 40)),
                AnalyticsJournalRecord::wsConnectionAttach('live', 'reader', null, null, self::at(10, 40)),
            ]);
            $before = self::publish($writer, self::at(11, 5));
            $early = self::hours($before, 0, 10);
            // Two visits of the two tabs and the live one.
            $three = [[0, false], [0, false], [3, false], [3, false]];
            self::assertTotal($three, AnalyticsVisitCubeTotal::hour($early[10]), self::at(10), self::at(11) - 1);
            self::assertTotal($three, AnalyticsVisitCubeTotal::day(...$early), self::MIDNIGHT, self::at(11) - 1);
            self::assertEquals($early, self::hours($before, 0, 10, limit: 2));

            self::load('a guest and a join', [
                ...self::guestAction(self::GUEST_ACTION, 'live', self::at(11, 10)),
                // The first tab was still there, so the second never was a visit of its own.
                AnalyticsJournalRecord::wsConnectionIpChange('first', '192.0.2.1', self::at(11, 15)),
            ]);
            $after = self::publish($writer, self::at(12, 5));
            self::assertSame([1, 2], [$before->publishedGeneration, $after->publishedGeneration]);
            self::assertSame([1, 2], array_keys($after->snapshots));
            foreach ($after->snapshots as $session => $snapshot) {
                self::assertNotSame($before->snapshots[$session]->id, $snapshot->id);
            }
            self::assertEquals($early, self::hours($after, 0, 10));

            $late = self::hours($after, 11, 12);
            self::assertEquals($late, self::hours($after, 11, 12, limit: 2));
            self::assertTotal(
                [[1, false], [0, false], [1, true], [2, true]], AnalyticsVisitCubeTotal::hour($late[0]), self::at(11), self::at(12) - 1,
            );
            // Nothing tells when the joined visit ended after 11:15.
            self::assertTotal(
                [[1, false], [0, false], [null, true], [null, true]], AnalyticsVisitCubeTotal::hour($late[1]), self::at(12), self::at(12, 5),
            );
            $onePass = self::calculate($after, self::calendar()->dayAt(self::MIDNIGHT));
            foreach ([AnalyticsVisitCubeTotal::day(...$early, ...$late), AnalyticsVisitCubeTotal::hour($onePass)] as $day) {
                self::assertTotal([[1, false], [0, false], [1, true], [2, true]], $day, self::MIDNIGHT, self::at(12, 5));
            }
        }, 'live');
    }

    /**
     * @param list<array{?int, bool}> $expected Guests, signed in, unknown and all, each as visits and incompleteness
     * @param AnalyticsVisitCubeTotal $total Calculated answer
     * @param int $startTs First moment answered for
     * @param int $throughTs Last moment answered for
     */
    private static function assertTotal(array $expected, AnalyticsVisitCubeTotal $total, int $startTs, int $throughTs): void
    {
        self::assertSame([$startTs, $throughTs, $expected], [$total->startTs, $total->throughTs, array_map(
            static fn (AnalyticsVisitCubeCount $count): array => [$count->visits, $count->incomplete],
            [$total->guests, $total->signedIn, $total->unknown, $total->all],
        )]);
    }

    /**
     * @param AnalyticsCubeWindow $window Hour and last moment of the cube's answer
     * @return array{int, int} Exact totals of the visit list for this hour and today, read at the same moment
     */
    private static function listed(AnalyticsCubeWindow $window): array
    {
        $filter = AnalyticsPeriodFilter::fromArray([
            AnalyticsPeriodFilter::timeZone => self::ZONE,
            // Monday, 21 December.
            AnalyticsPeriodFilter::weekStartTs => self::at(-72),
            AnalyticsPeriodFilter::dayStartTs => $window->dayStartTs,
            AnalyticsPeriodFilter::hourStartTs => $window->period->startMs,
        ], $window->throughTs);
        $counts = new AnalyticsSectionReader()->visitPeriodSnapshot(
            $filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 1, null, $window->throughTs,
        )->counts;
        self::assertNotNull($counts);

        return array_map(static function (?AnalyticsVisitCount $count): int {
            self::assertTrue($count?->totalExact);
            return $count->totalCount;
        }, [$counts->thisHour, $counts->today]);
    }

    /**
     * @param AnalyticsVisitPublication $published Current publication
     * @param int $from First hour since midnight
     * @param int $to Last hour, partial when the confirmation ends inside it
     * @param int $limit States read at once
     * @return list<AnalyticsVisitCubeHour> Calculated hours in order
     */
    private static function hours(AnalyticsVisitPublication $published, int $from, int $to, int $limit = AnalyticsVisitSnapshots::PAGE_ROWS): array
    {
        return array_map(
            static fn (int $hour): AnalyticsVisitCubeHour => self::calculate($published, self::calendar()->hourAt(self::at($hour)), $limit),
            range($from, $to),
        );
    }

    /**
     * @param AnalyticsVisitPublication $published Current publication
     * @param CalendarPeriod $period Hour, or a whole day to count it in one pass
     * @param int $limit States read at once
     * @return AnalyticsVisitCubeHour Cells through the last confirmed moment
     */
    private static function calculate(
        AnalyticsVisitPublication $published, CalendarPeriod $period, int $limit = AnalyticsVisitSnapshots::PAGE_ROWS,
    ): AnalyticsVisitCubeHour {
        $dayStartTs = self::calendar()->dayAt($period->startMs)->startMs;
        $window = AnalyticsCubeWindow::within($period, $dayStartTs, $dayStartTs, $published->coveredThroughTs);
        self::assertNotNull($window);
        $cube = new AnalyticsVisitCube($window);
        $reader = new AnalyticsVisitPublicationReader();
        $next = null;
        do {
            $page = $reader->readSlices(
                $published->attempt, $published->publishedGeneration, $window->throughTs,
                fromTs: max($dayStartTs, $period->startMs - 1), limit: $limit, after: $next,
            );
            self::assertSame(
                [AnalyticsVisitPublication::READY, $published->publishedGeneration, $published->coveredThroughTs],
                [$page->state, $page->publishedGeneration, $page->coveredThroughTs],
            );
            self::assertLessThanOrEqual($limit, count($page->rows));
            foreach ($page->rows as $row) {
                $cube->add($row->snapshotId, $row->slice);
            }
            $next = $page->next;
        } while ($next !== null);

        return $cube->hour();
    }

    /**
     * @param AnalyticsVisitAuthority $writer Installed writer
     * @param int $coveredThroughTs Last confirmed moment
     * @return AnalyticsVisitPublication Publication of everything loaded so far
     */
    private static function publish(AnalyticsVisitAuthority $writer, int $coveredThroughTs): AnalyticsVisitPublication
    {
        self::complete(AnalyticsVisitPublisher::start($writer, $coveredThroughTs));
        $published = new AnalyticsVisitPublicationReader()->read();
        self::assertSame([AnalyticsVisitPublication::READY, $coveredThroughTs], [$published->state, $published->coveredThroughTs]);

        return $published;
    }

    /**
     * @param string $file Journal receipt name
     * @param list<array<string, mixed>> $records Source facts
     */
    private static function load(string $file, array $records): void
    {
        $outcome = new AnalyticsJournalLoader(new AnalyticsStore())->load('west', $file, array_map(AnalyticsJournalRecord::encode(...), $records));
        self::assertSame([count($records), []], [$outcome->recordCount, $outcome->skipped]);
        self::assertNotNull($outcome->visitInputId);
    }

    /**
     * @param string $key Connection key
     * @param string $token Browser session token
     * @param int $start Opening
     * @param int $end Exact disconnect
     * @return list<array<string, mixed>> Closed connection in the journal
     */
    private static function tab(string $key, string $token, int $start, int $end): array
    {
        return [
            AnalyticsJournalRecord::wsConnectionOpen($key, null, $start),
            AnalyticsJournalRecord::wsConnectionAttach($key, $token, null, null, $start),
            AnalyticsJournalRecord::wsConnectionClose($key, $end),
        ];
    }

    /**
     * @param string $key Attempt key
     * @param string $tab Connection key
     * @param int $ts Moment of the attempt
     * @return list<array<string, mixed>> Attempt and the proof that a guest made it
     */
    private static function guestAction(string $key, string $tab, int $ts): array
    {
        return [
            AnalyticsJournalRecord::userAction($key, $tab, null, 'open', null, $ts),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor($key, AnalyticsActionActorKind::Guest, null, null, $ts)),
        ];
    }

    /**
     * @param string $kind Transition
     * @param int $ts Source moment
     * @param ?int $target Account under takeover
     * @return array<string, mixed> Boundary made by the administrator in the shared browser
     */
    private static function boundary(string $kind, int $ts, ?int $target = null): array
    {
        return AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent('shared', 9, $target, 8, $kind, null, null, null, null, $ts));
    }

    /** @return ProjectCalendar Calendar of the project zone */
    private static function calendar(): ProjectCalendar
    {
        return new ProjectCalendar(new DateTimeZone(self::ZONE));
    }

    /** @return int Moment that many hours and minutes after midnight, a negative hour being the day before */
    private static function at(int $hour, int $minute = 0): int
    {
        return self::MIDNIGHT + ($hour * 60 + $minute) * self::MINUTE;
    }
}
