<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Core\Analytics\AnalyticsActionActor;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsActionVisitSnapshot;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsPeriodFilter;
use Hilos\Core\Analytics\AnalyticsPersonVisitSnapshot;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\AnalyticsSectionReader;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Analytics\AnalyticsVisitCount;
use Hilos\Core\Analytics\AnalyticsVisitInput;
use Hilos\Core\Analytics\AnalyticsVisitPeopleSnapshot;
use Hilos\Core\Analytics\AnalyticsVisitPeriodCounts;
use Hilos\Core\Analytics\AnalyticsVisitPerson;
use Hilos\Core\Analytics\AnalyticsVisitPublication;
use Hilos\Core\Analytics\AnalyticsVisitPublicationReader;
use Hilos\Core\Analytics\AnalyticsVisitPublisher;
use Hilos\Core\Analytics\AnalyticsVisitSlice;
use Hilos\Core\Analytics\AnalyticsVisitStep;
use Hilos\Core\Analytics\AnalyticsWindowAnchor;
use Hilos\Core\Analytics\AnalyticsWindowOrder;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseNames;
use Hilos\Database\View\Collection\DbCollection;
use Hilos\Database\View\Item\AnalyticsVisitSnapshot;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/AnalyticsVisitWriterIntegrationTestCase.php';

/** Account ownership of visits as published from journal facts. */
final class AnalyticsVisitOwnershipIntegrationTest extends AnalyticsVisitWriterIntegrationTestCase
{
    private const int WEEK = 1_704_067_200_000;
    private const int DAY = 1_704_153_600_000;
    private const int HOUR = 1_704_157_200_000;
    private const int AS_OF = self::HOUR + 120_000;
    private const string RUN = 'dddddddddddddddddddddddddddddddd';

    /** A shared browser keeps its last sign-in while the visits keep their own participants. */
    public function testSharedBrowserGroupsByVisitActor(): void
    {
        $reader = new AnalyticsSectionReader();
        $cold = $reader->personVisitPeriodSnapshot(
            AnalyticsPeriodFilter::fromArray([], self::AS_OF), AnalyticsWindowOrder::TIME_DESC,
            null, TableAnchorDirection::After, TableConstants::DEFAULT_WINDOW_SIZE, null, self::AS_OF,
        );
        self::assertEquals(new AnalyticsVisitPeopleSnapshot(self::AS_OF), $cold);
        $waiting = self::people();
        self::assertSame(AnalyticsVisitPublication::WAITING, $waiting->publication?->state);
        self::assertSame([[], null, null, null], [$waiting->people, $waiting->counts, $waiting->total, $waiting->rowsBefore]);

        $writer = self::writer();
        self::load('sharing', [
            ...self::tab('shared', 'shared', self::HOUR, self::HOUR + 70),
            ...self::action('shared', 10, self::HOUR + 10, null),
            self::personEvent('shared', 9, AnalyticsPersonEvent::SIGN_IN, self::HOUR + 20),
            self::personEvent('shared', 9, AnalyticsPersonEvent::SIGN_OUT, self::HOUR + 40),
            ...self::action('shared', 11, self::HOUR + 45, null),
            self::personEvent('shared', 11, AnalyticsPersonEvent::SIGN_IN, self::HOUR + 50),
            AnalyticsJournalRecord::browserSessionIdentity('shared', 'user_id', '11', self::HOUR + 50),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $answer = self::people();
        self::assertSame(AnalyticsVisitPublication::READY, $answer->publication?->state);
        self::assertEquals([
            new AnalyticsVisitPerson(11, 1, self::HOUR + 70),
            new AnalyticsVisitPerson(9, 1, self::HOUR + 40),
        ], $answer->people);
        self::assertEquals(new AnalyticsVisitCount(2, true), $answer->total);

        Database::sqlRun((string)file_get_contents(
            dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/create_hilos_user.sql',
        ));
        try {
            Database::sql('INSERT INTO `hilos_user` (`id`, `name`) VALUES (9, ?), (11, ?)', ['Ivan', 'Maria']);
            $session = $reader->browserSession(1);
            self::assertSame([11, 'Maria'], [$session?->lastSignedInUserId, $session?->lastSignedInUserLabel]);
        } finally {
            Database::sqlRun('DROP TABLE `hilos_user`');
        }
    }

    /** The account spans before and after the takeover and the takeover itself all belong to the administrator. */
    public function testTakeoverCountsForAdministratorWithoutATargetRow(): void
    {
        $writer = self::writer();
        self::load('takeover', [
            ...self::tab('admin', 'admin', self::HOUR, self::HOUR + 90),
            self::personEvent('admin', 9, AnalyticsPersonEvent::SIGN_IN, self::HOUR + 10),
            self::personEvent('admin', 9, AnalyticsPersonEvent::TAKEOVER_START, self::HOUR + 30, 11),
            self::personEvent('admin', 9, AnalyticsPersonEvent::TAKEOVER_STOP, self::HOUR + 60, 11),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));

        $answer = self::people();
        self::assertEquals([new AnalyticsVisitPerson(9, 3, self::HOUR + 90)], $answer->people);
        self::assertEquals(new AnalyticsVisitCount(1, true), $answer->total);
    }

    /** Each period counts people once and includes visits touching either bound. */
    public function testPeopleAndActivityUseTheSharedInclusivePeriod(): void
    {
        $writer = self::writer();
        self::load('periods', [
            ...self::accountTab('previous-week', 5, self::WEEK - 200, self::WEEK - 100),
            ...self::accountTab('previous-day', 10, self::DAY - 300, self::DAY - 200),
            ...self::accountTab('midnight', 9, self::DAY - 100, self::DAY + 100),
            ...self::accountTab('touch-hour', 9, self::HOUR - 1_000, self::HOUR),
            ...self::accountTab('touch-cutoff', 11, self::AS_OF, self::AS_OF + 100),
            ...self::accountTab('future', 12, self::AS_OF + 1, self::AS_OF + 200),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));

        $answer = self::people(AnalyticsPeriodFilter::TODAY);
        self::assertSame(self::AS_OF, $answer->asOfTs);
        self::assertEquals([
            new AnalyticsVisitPerson(11, 1, self::AS_OF + 100),
            new AnalyticsVisitPerson(9, 2, self::HOUR),
        ], $answer->people);
        self::assertEquals(new AnalyticsVisitPeriodCounts(
            new AnalyticsVisitCount(2, true), new AnalyticsVisitCount(2, true),
            new AnalyticsVisitCount(3, true), new AnalyticsVisitCount(4, true),
        ), $answer->counts);
        self::assertEquals($answer->counts->today, $answer->total);

        $hour = self::people(AnalyticsPeriodFilter::THIS_HOUR);
        self::assertEquals([
            new AnalyticsVisitPerson(11, 1, self::AS_OF + 100),
            new AnalyticsVisitPerson(9, 1, self::HOUR),
        ], $hour->people);
        $hourTail = self::people(
            AnalyticsPeriodFilter::THIS_HOUR, AnalyticsWindowOrder::NUMBER, new AnalyticsWindowAnchor(null, 9),
        );
        self::assertSame([[11], 1], [array_column($hourTail->people, 'userId'), $hourTail->rowsBefore]);

        $previousDay = new AnalyticsSectionReader()->personVisitPeriodSnapshot(
            AnalyticsPeriodFilter::fromArray([
                AnalyticsPeriodFilter::timeZone => 'UTC',
                AnalyticsPeriodFilter::weekStartTs => self::WEEK,
                AnalyticsPeriodFilter::dayStartTs => self::WEEK,
                AnalyticsPeriodFilter::hourStartTs => self::DAY - 3_600_000,
                AnalyticsPeriodFilter::period => AnalyticsPeriodFilter::TODAY,
            ], self::DAY - 1),
            AnalyticsWindowOrder::TIME_DESC, null, TableAnchorDirection::After,
            TableConstants::DEFAULT_WINDOW_SIZE, null, self::DAY - 1,
        );
        self::assertEquals([
            new AnalyticsVisitPerson(9, 1, self::DAY + 100),
            new AnalyticsVisitPerson(10, 1, self::DAY - 200),
        ], $previousDay->people);
    }

    /** Equal presence moments keep their account tie-breaker at the page boundary in either direction. */
    public function testGroupedWindowsKeepBothAnchorKeysAndUseNumberedPages(): void
    {
        $writer = self::writer();
        $facts = [];
        foreach (range(1, 30) as $userId) {
            array_push($facts, ...self::accountTab("person-{$userId}", $userId, self::HOUR, self::HOUR + 100));
        }
        self::load('ties', $facts);
        self::complete(AnalyticsVisitPublisher::start($writer));

        $first = self::people();
        self::assertSame(range(30, 6), array_column($first->people, 'userId'));
        self::assertSame(0, $first->rowsBefore);
        $next = self::people(anchor: new AnalyticsWindowAnchor(self::HOUR + 100, 6));
        self::assertSame([5, 4, 3, 2, 1], array_column($next->people, 'userId'));
        self::assertSame(25, $next->rowsBefore);
        $back = self::people(anchor: new AnalyticsWindowAnchor(self::HOUR + 100, 5), direction: TableAnchorDirection::Before);
        self::assertEquals($first, $back);
        $page = self::people(pageIndex: 1);
        self::assertEquals($next, $page);
        $pastEnd = self::people(pageIndex: PHP_INT_MAX);
        self::assertSame([[], 30], [$pastEnd->people, $pastEnd->rowsBefore]);

        $reverse = self::people(order: AnalyticsWindowOrder::TIME_ASC, anchor: new AnalyticsWindowAnchor(self::HOUR + 100, 25));
        self::assertSame([26, 27, 28, 29, 30], array_column($reverse->people, 'userId'));
        self::assertSame(25, $reverse->rowsBefore);
        $numbers = self::people(order: AnalyticsWindowOrder::NUMBER, anchor: new AnalyticsWindowAnchor(null, 25));
        self::assertEquals($reverse, $numbers);
    }

    /** The shared table ceiling applies to groups only. */
    public function testPeopleCeilingLeavesAccountVisitCountUncapped(): void
    {
        $writer = self::writer();
        $facts = [];
        foreach (range(1, 500) as $userId) {
            $start = self::WEEK + $userId * 70_000;
            array_push($facts, ...self::accountTab("first-{$userId}", $userId, $start, $start + 100, 'first-series'));
        }
        self::load('first-series', $facts);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $exact = self::people(order: AnalyticsWindowOrder::NUMBER, pageIndex: 19);
        self::assertEquals(new AnalyticsVisitCount(500, true), $exact->total);
        self::assertSame(range(476, 500), array_column($exact->people, 'userId'));
        self::assertSame(475, $exact->rowsBefore);

        $facts = self::accountTab('last-person', 501, self::DAY, self::DAY + 100);
        foreach (range(1, 500) as $visit) {
            $start = self::DAY + $visit * 70_000;
            array_push($facts, ...self::accountTab("repeat-{$visit}", 1, $start, $start + 100, 'repeat-series'));
        }
        self::load('more-visits', $facts);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $overflow = self::people(order: AnalyticsWindowOrder::NUMBER, limit: 500, asOfTs: self::DAY + 36_000_000);
        self::assertEquals(new AnalyticsVisitCount(500, false), $overflow->total);
        self::assertCount(50, $overflow->people);
        self::assertSame(501, $overflow->people[0]->visitCount);
        self::assertNull($overflow->rowsBefore);
        $numbered = self::people(pageIndex: 1, asOfTs: self::DAY + 36_000_000);
        self::assertSame([[], null], [$numbered->people, $numbered->rowsBefore]);
        $last = self::people(
            order: AnalyticsWindowOrder::NUMBER, anchor: new AnalyticsWindowAnchor(null, 500),
            asOfTs: self::DAY + 36_000_000,
        );
        self::assertSame([501], array_column($last->people, 'userId'));
    }

    /** A lost close affects its participants and only changes a people total when it can add a row. */
    public function testDisputeChangesOnlyTheAffectedPeopleAndPeriods(): void
    {
        $writer = self::writer();
        self::load('lost-close', [
            AnalyticsJournalRecord::wsConnectionOpen('lost', null, self::HOUR - 61_000, self::RUN),
            AnalyticsJournalRecord::wsConnectionAttach('lost', 'disputed', null, null, self::HOUR - 61_000),
            ...self::action('lost', 90, self::HOUR - 60_000, 9),
            AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                'disputed', 12, null, 8, AnalyticsPersonEvent::PAGE_OPEN, null, 'home', null, null, self::HOUR - 60_000,
            )),
            AnalyticsJournalRecord::wsRunEnd(self::RUN, self::HOUR),
            ...self::accountTab('early', 9, self::DAY + 1_000, self::DAY + 1_100),
            ...self::accountTab('unrelated', 10, self::HOUR + 80_000, self::HOUR + 80_100),
            ...self::accountTab('other-trace', 12, self::HOUR + 100_000, self::HOUR + 100_100),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $uncertain = self::people(AnalyticsPeriodFilter::TODAY);
        self::assertFalse($uncertain->publication?->undecided);
        self::assertNull($uncertain->counts?->thisHour);
        self::assertEquals(new AnalyticsVisitPerson(9, 2, self::HOUR - 60_000), $uncertain->people[2]);
        self::assertEquals(new AnalyticsVisitCount(3, true), $uncertain->total);

        self::load('return', [
            ...self::tab('return', 'disputed', self::HOUR + 30_000, self::HOUR + 31_000),
            ...self::action('return', 91, self::HOUR + 30_010, 9),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $today = self::people(AnalyticsPeriodFilter::TODAY);
        self::assertTrue($today->publication?->undecided);
        self::assertEquals([
            new AnalyticsVisitPerson(12, null, self::HOUR + 100_100),
            new AnalyticsVisitPerson(10, 1, self::HOUR + 80_100),
            new AnalyticsVisitPerson(9, null, self::DAY + 1_100),
        ], $today->people);
        $three = new AnalyticsVisitCount(3, true);
        self::assertEquals(new AnalyticsVisitPeriodCounts(null, $three, $three, $three), $today->counts);
        self::assertEquals($three, $today->total);
        self::assertSame(0, $today->rowsBefore);

        $hour = self::people(AnalyticsPeriodFilter::THIS_HOUR);
        self::assertEquals(array_slice($today->people, 0, 2), $hour->people);
        self::assertSame([null, null], [$hour->total, $hour->rowsBefore]);
        $hourPage = self::people(AnalyticsPeriodFilter::THIS_HOUR, pageIndex: 0);
        self::assertSame([[], null, null], [$hourPage->people, $hourPage->total, $hourPage->rowsBefore]);

        self::load('proof', [AnalyticsJournalRecord::wsConnectionIpChange('lost', '192.0.2.1', self::HOUR - 20_000)]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $settled = self::people(AnalyticsPeriodFilter::TODAY);
        self::assertFalse($settled->publication?->undecided);
        self::assertEquals([
            new AnalyticsVisitPerson(12, 1, self::HOUR + 100_100),
            new AnalyticsVisitPerson(10, 1, self::HOUR + 80_100),
            new AnalyticsVisitPerson(9, 2, self::HOUR + 31_000),
        ], $settled->people);
        self::assertEquals(new AnalyticsVisitPeriodCounts($three, $three, $three, $three), $settled->counts);
    }

    /** Late evidence takes effect when the next publication is accepted. */
    public function testLateParticipantTraceWaitsForPublication(): void
    {
        $writer = self::writer();
        self::load('lost-close', [
            AnalyticsJournalRecord::wsConnectionOpen('lost', null, self::HOUR - 61_000, self::RUN),
            AnalyticsJournalRecord::wsConnectionAttach('lost', 'disputed', null, null, self::HOUR - 61_000),
            ...self::action('lost', 90, self::HOUR - 60_000, 9),
            AnalyticsJournalRecord::wsRunEnd(self::RUN, self::HOUR),
            ...self::accountTab('early', 9, self::DAY + 1_000, self::DAY + 1_100),
            ...self::accountTab('unrelated', 10, self::HOUR + 80_000, self::HOUR + 80_100),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        self::load('return', [
            ...self::tab('return', 'disputed', self::HOUR + 30_000, self::HOUR + 31_000),
            ...self::action('return', 91, self::HOUR + 30_010, 9),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));

        $reader = new AnalyticsSectionReader();
        $head = Hilos::$db->analyticsVisitHeads[1];
        $marker = Hilos::$db->analyticsVisitSnapshots->publishedMarker($head);
        self::assertNotNull($marker);
        $before = self::people(AnalyticsPeriodFilter::TODAY, pageIndex: 0);
        self::assertTrue($before->publication?->undecided);
        $two = new AnalyticsVisitCount(2, true);
        self::assertEquals(new AnalyticsVisitPeriodCounts(null, $two, $two, $two), $before->counts);
        self::assertEquals($two, $before->total);
        self::assertSame(0, $before->rowsBefore);
        self::assertEquals([
            new AnalyticsVisitPerson(10, 1, self::HOUR + 80_100),
            new AnalyticsVisitPerson(9, null, self::DAY + 1_100),
        ], $before->people);
        self::assertPersonHistory($reader, 11, AnalyticsVisitPublication::READY, false);
        $beforeWindow = self::personVisits(11, pageIndex: 0);
        self::assertEquals([[], new AnalyticsVisitCount(0, true), 0], [
            $beforeWindow->visits, $beforeWindow->total, $beforeWindow->rowsBefore,
        ]);

        self::load('late-person-event', [
            AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                'disputed', 11, null, 8, AnalyticsPersonEvent::PAGE_OPEN, null, 'home', null, null, self::HOUR - 60_000,
            )),
        ]);
        $loadedHead = Hilos::$db->analyticsVisitHeads[1];
        self::assertSame($marker->id, Hilos::$db->analyticsVisitSnapshots->publishedMarker($loadedHead)?->id);
        self::assertSame($head->throughInputId, $loadedHead->throughInputId);
        $pending = self::people(AnalyticsPeriodFilter::TODAY, pageIndex: 0);
        self::assertEquals($before, $pending);
        self::assertPersonHistory($reader, 11, AnalyticsVisitPublication::READY, false);
        self::assertEquals($beforeWindow, self::personVisits(11, pageIndex: 0));

        self::complete(AnalyticsVisitPublisher::start($writer));
        $accepted = self::people(AnalyticsPeriodFilter::TODAY);
        $acceptedPage = self::people(AnalyticsPeriodFilter::TODAY, pageIndex: 0);
        self::assertTrue($accepted->publication?->undecided);
        self::assertNotSame($marker->id, Hilos::$db->analyticsVisitSnapshots->publishedMarker(Hilos::$db->analyticsVisitHeads[1])?->id);
        self::assertEquals($before->people, $accepted->people);
        self::assertEquals(new AnalyticsVisitPeriodCounts(null, null, null, null), $accepted->counts);
        self::assertSame([null, null], [$accepted->total, $accepted->rowsBefore]);
        self::assertSame([[], null, null], [$acceptedPage->people, $acceptedPage->total, $acceptedPage->rowsBefore]);
        self::assertPersonHistory($reader, 11, AnalyticsVisitPublication::READY, null);
        $acceptedWindow = self::personVisits(11, pageIndex: 0);
        self::assertSame([[], null, null], [$acceptedWindow->visits, $acceptedWindow->total, $acceptedWindow->rowsBefore]);
        self::assertPersonHistory($reader, 10, AnalyticsVisitPublication::READY, true);
        $unrelatedWindow = self::personVisits(10, pageIndex: 0);
        self::assertEquals(new AnalyticsVisitCount(1, true), $unrelatedWindow->total);
        self::assertSame(0, $unrelatedWindow->rowsBefore);
    }

    /** A conflict removes the sole trace of an actor only when the replacement version becomes visible. */
    public function testConflictingActionActorWaitsForPublication(): void
    {
        $writer = self::writer();
        $reader = new AnalyticsSectionReader();
        self::load('attempt', [
            AnalyticsJournalRecord::wsConnectionOpen('lost', null, self::HOUR - 61_000, self::RUN),
            AnalyticsJournalRecord::wsConnectionAttach('lost', 'disputed', null, null, self::HOUR - 61_000),
            ...self::action('lost', 90, self::HOUR - 60_000, 11),
            AnalyticsJournalRecord::wsRunEnd(self::RUN, self::HOUR),
            ...self::tab('return', 'disputed', self::HOUR + 30_000, self::HOUR + 31_000),
            ...self::accountTab('unrelated', 10, self::HOUR + 80_000, self::HOUR + 80_100),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $before = self::people();
        self::assertTrue($before->publication?->undecided);
        self::assertEquals([new AnalyticsVisitPerson(10, 1, self::HOUR + 80_100)], $before->people);
        self::assertEquals(new AnalyticsVisitPeriodCounts(null, null, null, null), $before->counts);
        self::assertSame([null, null], [$before->total, $before->rowsBefore]);
        self::assertPersonHistory($reader, 11, AnalyticsVisitPublication::READY, null);
        $window = self::personVisits(11);
        self::assertSame([[], null, null], [$window->visits, $window->total, $window->rowsBefore]);

        $key = sprintf('%032x', 90);
        self::load('conflicting-actor', [
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor($key, AnalyticsActionActorKind::Account, 12, null, self::HOUR - 60_000)),
        ]);
        self::assertSame('conflict', Database::sql(
            'SELECT actor_kind FROM hilos_analytics_user_action_actor WHERE action_key = UNHEX(?)', [$key],
        )->field('actor_kind'));
        self::assertEquals($before, self::people());
        self::assertEquals($window, self::personVisits(11));
        self::assertPersonHistory($reader, 11, AnalyticsVisitPublication::READY, null);
        self::assertPersonHistory($reader, 12, AnalyticsVisitPublication::READY, false);

        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $original = $versions->forSession(1, $before->publication->publishedGeneration);
        self::assertSame(1, $original->userTraceCount);
        self::assertSame(0, $versions->forSession(1, $pass->buildGeneration)->userTraceCount);
        $building = self::people();
        self::assertSame($before->publication->publishedGeneration, $building->publication->publishedGeneration);
        self::assertEquals($before->counts, $building->counts);
        self::assertNull($building->total);
        self::assertPersonHistory($reader, 11, AnalyticsVisitPublication::READY, null);
        self::assertNull(self::personVisits(11)->total);

        // Read before cleanup so that the old trace is still present in storage.
        do {
            $step = $pass->step();
        } while ($step === AnalyticsVisitStep::More);
        self::assertSame(AnalyticsVisitStep::Published, $step);
        self::assertSame(1, Hilos::$db->analyticsVisitUserTraces->countForSnapshot($original->id));
        $after = self::people(pageIndex: 0);
        self::assertSame($pass->buildGeneration, $after->publication?->publishedGeneration);
        self::assertTrue($after->publication->undecided);
        self::assertEquals($before->people, $after->people);
        $one = new AnalyticsVisitCount(1, true);
        self::assertEquals(new AnalyticsVisitPeriodCounts($one, $one, $one, $one), $after->counts);
        self::assertEquals($one, $after->total);
        self::assertSame(0, $after->rowsBefore);
        self::assertPersonHistory($reader, 11, AnalyticsVisitPublication::READY, false);
        self::assertPersonHistory($reader, 12, AnalyticsVisitPublication::READY, false);
        $empty = self::personVisits(11);
        self::assertEquals([[], new AnalyticsVisitCount(0, true), 0], [$empty->visits, $empty->total, $empty->rowsBefore]);
        self::assertEquals($one, self::personVisits(10)->total);
        self::complete($pass, false);
    }

    /** All-time windows retain the administrator's takeover and exclude other actors and guests. */
    public function testPersonVisitWindowUsesTheActorAndAllTime(): void
    {
        $writer = self::writer();
        $facts = [
            ...self::accountTab('previous-week', 9, self::WEEK - 200, self::WEEK - 100),
            ...self::accountTab('other-person', 11, self::HOUR, self::HOUR + 100),
            ...self::tab('guest', 'guest', self::HOUR, self::HOUR + 100),
            ...self::action('guest', 90, self::HOUR + 10, null),
            ...self::tab('admin', 'admin', self::AS_OF + 10, self::AS_OF + 100),
            self::personEvent('admin', 9, AnalyticsPersonEvent::SIGN_IN, self::AS_OF + 20),
            self::personEvent('admin', 9, AnalyticsPersonEvent::TAKEOVER_START, self::AS_OF + 30, 11),
            self::personEvent('admin', 9, AnalyticsPersonEvent::TAKEOVER_STOP, self::AS_OF + 60, 11),
        ];
        foreach (range(1, 22) as $visit) {
            array_push($facts, ...self::accountTab("repeat-{$visit}", 9, self::HOUR, self::HOUR + 100));
        }
        self::load('whole-history', $facts);
        self::complete(AnalyticsVisitPublisher::start($writer));

        $first = self::personVisits(9);
        self::assertSame(AnalyticsVisitPublication::READY, $first->publication->state);
        self::assertEquals(new AnalyticsVisitCount(26, true), $first->total);
        self::assertSame(0, $first->rowsBefore);
        self::assertSame(array_fill(0, 25, 9), array_column($first->visits, 'userId'));
        self::assertSame(
            [AnalyticsActionActorKind::Takeover->value, 9, 11],
            [$first->visits[1]->participantKind, $first->visits[1]->userId, $first->visits[1]->subjectUserId],
        );

        $tied = array_column(array_slice($first->visits, 3), 'visitNo');
        $descending = $tied;
        rsort($descending, SORT_NUMERIC);
        self::assertSame($descending, $tied);
        $nextTie = self::personVisits(9, anchor: new AnalyticsWindowAnchor(self::HOUR + 100, $tied[0]), limit: 2);
        self::assertSame([array_slice($tied, 1, 2), 4], [array_column($nextTie->visits, 'visitNo'), $nextTie->rowsBefore]);
        $reverse = self::personVisits(9, AnalyticsWindowOrder::TIME_ASC, new AnalyticsWindowAnchor(self::HOUR + 100, $tied[1]), limit: 2);
        self::assertSame([$tied[0], $first->visits[2]->visitNo], array_column($reverse->visits, 'visitNo'));

        $last = $first->visits[24];
        $tail = self::personVisits(9, anchor: new AnalyticsWindowAnchor($last->lastPresentTs, $last->visitNo));
        self::assertSame([self::WEEK - 100], array_column($tail->visits, 'lastPresentTs'));
        self::assertSame(25, $tail->rowsBefore);
        self::assertEquals($tail, self::personVisits(9, pageIndex: 1));
        $back = self::personVisits(
            9, anchor: new AnalyticsWindowAnchor($tail->visits[0]->lastPresentTs, $tail->visits[0]->visitNo),
            direction: TableAnchorDirection::Before,
        );
        self::assertEquals($first, $back);

        $numbers = array_column([...$first->visits, ...$tail->visits], 'visitNo');
        sort($numbers, SORT_NUMERIC);
        $byNumber = self::personVisits(9, AnalyticsWindowOrder::NUMBER, new AnalyticsWindowAnchor(null, $numbers[0]));
        self::assertSame([array_slice($numbers, 1), 1], [array_column($byNumber->visits, 'visitNo'), $byNumber->rowsBefore]);
        $pastEnd = self::personVisits(9, pageIndex: PHP_INT_MAX);
        self::assertSame([[], 26], [$pastEnd->visits, $pastEnd->rowsBefore]);

        $target = self::personVisits(11);
        self::assertEquals(new AnalyticsVisitCount(1, true), $target->total);
        self::assertSame([null], array_column($target->visits, 'subjectUserId'));
        self::assertSame([11], array_column($target->visits, 'userId'));
    }

    /** Only an accepted publication can resolve absence, and only the actor's own dispute can hide it. */
    public function testPersonVisitHistoryDistinguishesAbsenceFromAnUnresolvedHistory(): void
    {
        $reader = new AnalyticsSectionReader();
        self::assertPersonHistory($reader, 9, AnalyticsVisitPublication::WAITING, null);
        $writer = self::writer();
        self::load('own-history', self::accountTab('early', 9, self::DAY + 1_000, self::DAY + 1_100));
        $failed = AnalyticsVisitPublisher::start($writer);
        do {
            self::assertSame(AnalyticsVisitStep::More, $failed->step());
        } while (Hilos::$db->analyticsVisitSnapshots->stagedSessions($failed->buildGeneration, 0) === []);
        self::assertPersonHistory($reader, 9, AnalyticsVisitPublication::WAITING, null);

        Database::sql('DELETE FROM hilos_analytics_visit_snapshot WHERE from_generation = ?', [$failed->buildGeneration], index: self::PEER);
        try {
            while ($failed->step() === AnalyticsVisitStep::More) {
                // Source pages can still be consumed before staged versions are verified.
            }
            self::fail('Losing a staged version must fail the pass.');
        } catch (ValidationException $failure) {
            self::assertStringContainsString('incomplete', $failure->getMessage());
        }
        self::assertPersonHistory($reader, 9, AnalyticsVisitPublication::FAILED, null);

        self::complete(AnalyticsVisitPublisher::start($writer));
        self::assertPersonHistory($reader, 9, AnalyticsVisitPublication::READY, true);
        self::assertPersonHistory($reader, 12, AnalyticsVisitPublication::READY, false);

        self::load('lost-close', [
            AnalyticsJournalRecord::wsConnectionOpen('lost', null, self::HOUR - 61_000, self::RUN),
            AnalyticsJournalRecord::wsConnectionAttach('lost', 'disputed', null, null, self::HOUR - 61_000),
            ...self::action('lost', 90, self::HOUR - 60_000, 9),
            AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                'disputed', 12, null, 8, AnalyticsPersonEvent::PAGE_OPEN, null, 'home', null, null, self::HOUR - 60_000,
            )),
            AnalyticsJournalRecord::wsRunEnd(self::RUN, self::HOUR),
            ...self::accountTab('unrelated', 10, self::HOUR + 80_000, self::HOUR + 80_100),
        ]);
        $building = AnalyticsVisitPublisher::start($writer);
        self::assertPersonHistory($reader, 12, AnalyticsVisitPublication::READY, false);
        self::complete($building);
        self::assertEquals(new AnalyticsVisitCount(2, true), self::personVisits(9)->total);
        self::load('return', [
            ...self::tab('return', 'disputed', self::HOUR + 30_000, self::HOUR + 31_000),
            ...self::action('return', 91, self::HOUR + 30_010, 9),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));

        self::assertPersonHistory($reader, 9, AnalyticsVisitPublication::READY, true);
        self::assertPersonHistory($reader, 10, AnalyticsVisitPublication::READY, true);
        self::assertPersonHistory($reader, 11, AnalyticsVisitPublication::READY, false);
        self::assertPersonHistory($reader, 12, AnalyticsVisitPublication::READY, null);
        $affected = self::personVisits(9);
        self::assertTrue($affected->publication->undecided);
        self::assertSame([self::DAY + 1_100], array_column($affected->visits, 'lastPresentTs'));
        self::assertSame([null, null], [$affected->total, $affected->rowsBefore]);
        $page = self::personVisits(9, pageIndex: 0);
        self::assertSame([[], null, null], [$page->visits, $page->total, $page->rowsBefore]);
        $unrelated = self::personVisits(10);
        self::assertEquals(new AnalyticsVisitCount(1, true), $unrelated->total);
        self::assertSame(0, $unrelated->rowsBefore);
        $missing = self::personVisits(11);
        self::assertEquals(new AnalyticsVisitCount(0, true), $missing->total);
        self::assertSame(0, $missing->rowsBefore);
        $traceOnly = self::personVisits(12);
        self::assertSame([[], null, null], [$traceOnly->visits, $traceOnly->total, $traceOnly->rowsBefore]);

        // The second dispute repeats actor 9 and crosses a trace page within one version.
        $publications = new AnalyticsVisitPublicationReader();
        $original = $publications->read()->snapshots[2];
        $facts = [
            AnalyticsJournalRecord::wsConnectionOpen('other-lost', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('other-lost', 'other', null, null, 0),
            ...self::tab('other-return', 'other', 90_000, 91_000),
            ...self::action('other-lost', 92, 10, 9),
        ];
        foreach (range(13, 512) as $userId) {
            $facts[] = AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                'other', $userId, null, 8, AnalyticsPersonEvent::PAGE_OPEN, null, 'home', null, null, 10,
            ));
        }
        self::load('other-dispute', $facts);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $accepted = $publications->read();
        self::assertSame($original->id, $accepted->snapshots[2]->id);
        self::assertSame(501, $accepted->snapshots[4]->userTraceCount);
        self::assertPersonHistory($reader, 12, AnalyticsVisitPublication::READY, null);
        self::assertPersonHistory($reader, 512, AnalyticsVisitPublication::READY, null);
        self::assertPersonHistory($reader, 9, AnalyticsVisitPublication::READY, true);
        $actions = self::actionVisits(1);
        self::assertSame([$affected->visits[0]->visitNo], array_column($actions->actions, 'visitNo'));

        foreach ([null, 502, 500] as $declared) {
            Database::sql('UPDATE hilos_analytics_visit_snapshot SET user_trace_count = ? WHERE id = ?',
                [$declared, $accepted->snapshots[4]->id], index: self::PEER);
            $blocked = self::people();
            self::assertSame(AnalyticsVisitPublication::UNAVAILABLE, $blocked->publication?->state);
            self::assertSame([[], null, null, null], [$blocked->people, $blocked->counts, $blocked->total, $blocked->rowsBefore]);
            self::assertPersonHistory($reader, 9, AnalyticsVisitPublication::UNAVAILABLE, null);
            self::assertSame($affected->visits[0]->visitNo, $publications->read()->records[1][0]->visitNo);
            self::assertEquals($actions, self::actionVisits(1));
        }
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET user_trace_count = 501 WHERE id = ?',
            [$accepted->snapshots[4]->id], index: self::PEER);
        self::assertPersonHistory($reader, 9, AnalyticsVisitPublication::READY, true);

        $changed = AnalyticsVisitPublisher::start($writer, ruleVersion: AnalyticsVisitPublisher::RULE_VERSION + 1);
        self::assertPersonHistory($reader, 9, AnalyticsVisitPublication::UNAVAILABLE, null);
        self::complete($changed);
    }

    /** Equal names on opposite sides of sign-in use their own proof, even for an ordinary refusal. */
    public function testSessionActionWindowUsesOnlyProvenAttemptKeys(): void
    {
        $writer = self::writer();
        $reader = new AnalyticsSectionReader();
        $pageKey = 'ffffffffffffffffffffffffffffffff';
        $refused = sprintf('%032x', 103);
        $conflict = sprintf('%032x', 106);
        self::load('attempts', [
            ...self::tab('shared', 'shared', 0, 100),
            AnalyticsJournalRecord::pageSessionOpen($pageKey, 'shared', 'home', null, 5),
            ...self::action('shared', 102, 30, 9),
            ...self::action('shared', 101, 10, null),
            self::personEvent('shared', 9, AnalyticsPersonEvent::SIGN_IN, 20),
            AnalyticsJournalRecord::browserSessionIdentity('shared', 'user_id', '9', 20),
            AnalyticsJournalRecord::userAction($refused, 'shared', $pageKey, 'refused', null, 30),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor($refused, AnalyticsActionActorKind::Account, 9, null, 30)),
            ...self::action('shared', 104, 35, 9),
            AnalyticsJournalRecord::userAction(sprintf('%032x', 105), 'shared', null, 'edit', null, 40),
            ...self::action('shared', 106, 45, 9),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor($conflict, AnalyticsActionActorKind::Account, 11, null, 45)),
        ]);
        Database::sql('UPDATE hilos_analytics_user_action SET action_key = NULL WHERE action_key = UNHEX(?)', [sprintf('%032x', 104)]);

        $waiting = self::actionVisits(1);
        self::assertSame(AnalyticsVisitPublication::WAITING, $waiting->publication->state);
        self::assertSame(array_fill(0, 6, null), array_column($waiting->actions, 'visitNo'));
        self::complete(AnalyticsVisitPublisher::start($writer));
        $window = self::actionVisits(1);
        $actions = array_column($window->actions, 'action');
        self::assertEquals($reader->actionWindow(1, AnalyticsWindowOrder::TIME_ASC, null, TableAnchorDirection::After, 25), $actions);
        self::assertEquals($actions, array_column($waiting->actions, 'action'));
        self::assertSame([10, 30, 30, 35, 40, 45], array_column($actions, 'createdTs'));
        self::assertSame(['edit', 'edit', 'refused', 'edit', 'edit', 'edit'], array_column($actions, 'actionName'));
        self::assertSame([null, null, 'home', null, null, null], array_column($actions, 'pageName'));
        self::assertSame([1, 2, 2, null, null, null], array_column($window->actions, 'visitNo'));
        self::assertEquals(new AnalyticsVisitCount($reader->actionCount(1), true), $window->total);
        self::assertEquals(new AnalyticsVisitCount(6, true), $waiting->total);
        self::assertSame(0, $window->rowsBefore);

        $back = self::actionVisits(1, anchor: new AnalyticsWindowAnchor(30, $actions[2]->id), direction: TableAnchorDirection::Before, limit: 1);
        self::assertEquals([$window->actions[1]], $back->actions);
        self::assertSame(1, $back->rowsBefore);
        $page = self::actionVisits(1, AnalyticsWindowOrder::NUMBER, limit: 2, pageIndex: 2);
        self::assertEquals(array_slice($reader->actionWindow(1, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 25), 4),
            array_column($page->actions, 'action'));
        self::assertSame(4, $page->rowsBefore);

        // A stored action key shared by two published visits is a data error.
        Database::sql('UPDATE hilos_analytics_visit_event SET action_key = ? WHERE action_key = ?', [sprintf('%032x', 101), $refused]);
        $this->expectException(ValidationException::class);
        self::actionVisits(1);
    }

    /** Corrections replace visit numbers and a published dispute leaves the original actions readable. */
    public function testSessionActionNumbersFollowSplitMergeAndDispute(): void
    {
        $writer = self::writer();
        self::load('original', [
            ...self::tab('before', 'main', 0, 3_600_001),
            ...self::tab('after', 'main', 3_660_001, 4_200_000),
            ...self::action('before', 201, 1_800_000, 9),
            ...self::action('after', 202, 3_900_000, 9),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        self::assertSame([1, 1], array_column(self::actionVisits(1)->actions, 'visitNo'));

        self::load('late-close', [AnalyticsJournalRecord::wsConnectionClose('before', 3_600_000)]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        self::assertSame([2, 3], array_column(self::actionVisits(1)->actions, 'visitNo'));

        self::load('bridge', self::tab('bridge', 'main', 3_540_000, 3_660_000));
        self::complete(AnalyticsVisitPublisher::start($writer));
        self::assertSame([4, 4], array_column(self::actionVisits(1)->actions, 'visitNo'));

        self::load('lost', [
            AnalyticsJournalRecord::wsConnectionOpen('lost', null, 0, self::RUN),
            AnalyticsJournalRecord::wsConnectionAttach('lost', 'disputed', null, null, 0),
            ...self::action('lost', 203, 1_000, 9),
            AnalyticsJournalRecord::wsRunEnd(self::RUN, 60_000),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $old = self::actionVisits(2);
        self::assertSame([5], array_column($old->actions, 'visitNo'));

        self::load('return', [
            ...self::tab('return', 'disputed', 90_000, 91_000),
            ...self::action('return', 204, 90_010, 9),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $disputed = self::actionVisits(2);
        self::assertTrue($disputed->publication->undecided);
        self::assertSame([null, null], array_column($disputed->actions, 'visitNo'));
        self::assertEquals(new AnalyticsVisitCount(2, true), $disputed->total);
        self::assertEquals($old->actions[0]->action, $disputed->actions[0]->action);

        self::load('proof', [AnalyticsJournalRecord::wsConnectionIpChange('lost', '192.0.2.1', 40_000)]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        self::assertSame([5, 5], array_column(self::actionVisits(2)->actions, 'visitNo'));
    }

    /** Only connected transfers withhold numbers. A concurrent switch cannot change any part of the window. */
    public function testSessionActionNumbersAndRowsShareOneSnapshot(): void
    {
        $writer = self::writer();
        self::load('sessions', [
            ...self::tab('before', 'main', 0, 3_600_001),
            ...self::tab('after', 'main', 3_660_001, 4_200_000),
            ...self::tab('movable', 'main', 0, 10),
            ...self::accountTab('neighbor', 11, 0, 100),
            ...self::action('before', 301, 1_800_000, 9),
            ...self::action('after', 302, 3_900_000, 9),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $initial = self::actionVisits(1);
        self::assertSame([1, 1], array_column($initial->actions, 'visitNo'));

        self::load('neighbor-move', [AnalyticsJournalRecord::wsConnectionAttach('neighbor', 'destination', null, null, 0)]);
        self::assertEquals($initial, self::actionVisits(1));
        self::assertSame(AnalyticsVisitPublication::UNAVAILABLE, self::actionVisits(3)->publication->state);
        self::complete(AnalyticsVisitPublisher::start($writer));

        self::load('own-move', [AnalyticsJournalRecord::wsConnectionAttach('movable', 'destination', null, null, 0)]);
        $blocked = self::actionVisits(1);
        self::assertSame(AnalyticsVisitPublication::UNAVAILABLE, $blocked->publication->state);
        self::assertSame([null, null], array_column($blocked->actions, 'visitNo'));
        self::assertEquals(array_column($initial->actions, 'action'), array_column($blocked->actions, 'action'));
        self::assertEquals($initial->total, $blocked->total);
        self::assertSame($initial->rowsBefore, $blocked->rowsBefore);
        self::complete(AnalyticsVisitPublisher::start($writer));

        self::load('late-close', [AnalyticsJournalRecord::wsConnectionClose('before', 3_600_000)]);
        $pass = AnalyticsVisitPublisher::start($writer);
        $old = self::actionVisits(1);
        do {
            $step = $pass->step();
        } while ($step === AnalyticsVisitStep::More);
        self::assertSame(AnalyticsVisitStep::Published, $step);
        $new = self::actionVisits(1);
        $newGeneration = $new->publication->publishedGeneration;
        self::assertGreaterThan($old->publication->publishedGeneration, $newGeneration);
        self::assertCount(2, array_unique(array_column($new->actions, 'visitNo')));
        self::assertNotContains($old->actions[0]->visitNo, array_column($new->actions, 'visitNo'));

        self::assertReadDuringSwitch(
            $old->publication, $new->publication, HilosDbContext::analyticsVisitSnapshots,
            static fn () => self::assertEquals($old, self::actionVisits(1)),
            static function () use ($new): void {
                Database::sql('INSERT INTO hilos_analytics_user_action (ws_connection_id, action_name_id, created_ts)
                    SELECT ws_connection_id, action_name_id, ? FROM hilos_analytics_user_action WHERE id = ?',
                    [4_000_000, $new->actions[1]->action->id], index: self::PEER);
            },
        );
        $after = self::actionVisits(1);
        self::assertEquals($new->publication, $after->publication);
        self::assertEquals($new->actions, array_slice($after->actions, 0, 2));
        self::assertNull($after->actions[2]->visitNo);
        self::assertEquals(new AnalyticsVisitCount(3, true), $after->total);
        self::complete($pass, false);
    }

    /** A restart finishes the first complete actor sets even with no new facts, liveness or coverage. */
    public function testFirstCompletePublicationRebuildsUncollectedDisputesWithoutNewInput(): void
    {
        $writer = self::writer();
        self::loadLegacyDisputes();
        self::complete(AnalyticsVisitPublisher::start($writer, self::AS_OF));
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $head = Hilos::$db->analyticsVisitHeads[1];
        $marker = $versions->publishedMarker($head);
        self::assertNotNull($marker);
        self::assertNull($marker->userTraceCount);
        $generation = $head->publishedGeneration;
        $publications = new AnalyticsVisitPublicationReader();
        $initial = $publications->read();
        foreach ([1 => 1, 2 => 0, 3 => 1, 4 => null] as $id => $count) {
            self::assertSame($count, $initial->snapshots[$id]->userTraceCount);
        }
        self::assertFalse($initial->snapshots[4]->undecided);
        $visitNo = $initial->records[1][0]->visitNo;
        $neighbor = $initial->records[4][0]->visitNo;
        $actions = self::actionVisits(1);
        self::assertSame([$visitNo], array_column($actions->actions, 'visitNo'));

        $heldNo = $head->nextVisitNo;
        self::modelLegacyDisputes($initial, $marker->id, $heldNo);
        $old = $publications->read();
        self::assertSame(AnalyticsVisitPublication::READY, $old->state);
        foreach ([1, 2] as $id) {
            $version = $old->snapshots[$id];
            self::assertSame([true, null, null, false, false], [
                $version->undecided, $version->userTraceCount, $version->cubeSliceCount, $version->needsLiveness, $version->hasProvisional,
            ]);
        }
        $reader = new AnalyticsSectionReader();
        self::assertPeopleUnavailable($reader);
        self::assertEquals($actions, self::actionVisits(1));
        self::assertSame($visitNo, $reader->visit($visitNo)->visit?->visitNo);
        $events = $reader->visitEventSnapshot($visitNo, AnalyticsWindowOrder::TIME_ASC, null, TableAnchorDirection::After, 25, null);
        self::assertCount(1, $events->events);
        $list = $reader->visitPeriodSnapshot(
            self::periodFilter(), AnalyticsWindowOrder::TIME_DESC, null, TableAnchorDirection::After, 25, null, self::AS_OF,
        );
        self::assertSame([$neighbor, $visitNo], array_column($list->visits, 'visitNo'));

        $holds = Hilos::$db->analyticsVisitHolds;
        self::assertSame([$heldNo], array_map(
            static fn ($hold): int => $hold->visitNo, iterator_to_array($holds->forSnapshot($old->snapshots[1]->id)),
        ));
        self::assertSame(AnalyticsVisitPublication::UNAVAILABLE, $reader->visit($heldNo)->publication->state);
        $nextVisitNo = Hilos::$db->analyticsVisitHeads[1]->nextVisitNo;
        $input = AnalyticsVisitInput::capture($head->throughInputId);
        self::assertSame($head->throughInputId, $input->cutoffId);
        self::assertSame([], iterator_to_array($input->candidates($generation)));
        self::assertSame([], iterator_to_array($input->candidates($generation, true)));
        self::assertSame([[1, 2]], iterator_to_array($input->traceCandidates($generation)));
        $interrupted = AnalyticsVisitPublisher::start($writer, self::AS_OF);
        self::assertSame(AnalyticsVisitStep::More, $interrupted->step());
        $abandoned = $versions->forSession(1, $interrupted->buildGeneration);
        self::assertSame(1, $abandoned->userTraceCount);
        self::assertNull($versions->marker($interrupted->buildGeneration));
        self::assertSame($marker->id, $versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1])?->id);
        self::assertPeopleUnavailable($reader);

        $retry = AnalyticsVisitPublisher::start($writer, self::AS_OF);
        do {
            self::assertSame(AnalyticsVisitStep::More, $retry->step());
        } while ($versions->stagedSessions($retry->buildGeneration, 0) !== [1, 2]);
        self::assertArrayNotHasKey($abandoned->id, $versions);
        self::assertSame(0, $versions->forSession(2, $retry->buildGeneration)->userTraceCount);
        self::assertNull($versions->marker($retry->buildGeneration));
        $pending = $publications->read();
        self::assertSame($generation, $pending->publishedGeneration);
        self::assertSame($old->snapshots[1]->id, $pending->snapshots[1]->id);
        self::assertNull($pending->snapshots[1]->userTraceCount);
        $blocked = self::assertPeopleUnavailable($reader);
        self::assertSame([$visitNo], array_column(self::actionVisits(1)->actions, 'visitNo'));

        self::assertSame(AnalyticsVisitStep::Published, $retry->step());
        $accepted = $publications->read();
        self::assertSame($retry->buildGeneration, $accepted->publishedGeneration);
        self::assertSame([$head->throughInputId, self::AS_OF, $head->attempt, $head->ruleVersion], [
            $accepted->throughInputId, $accepted->coveredThroughTs, $accepted->attempt, $accepted->ruleVersion,
        ]);
        self::assertSame(0, $versions->marker($retry->buildGeneration)->cubeSliceCount);
        self::assertTracePairs($accepted->snapshots[1], [9]);
        self::assertTracePairs($accepted->snapshots[2], []);
        self::assertTracePairs($accepted->snapshots[3], [11]);
        self::assertPreparedLegacyIntervals($accepted);
        $eventsAfter = $reader->visitEventSnapshot($visitNo, AnalyticsWindowOrder::TIME_ASC, null, TableAnchorDirection::After, 25, null);
        self::assertEquals($events->events, $eventsAfter->events);
        self::assertEquals($events->total, $eventsAfter->total);
        self::assertSame([$heldNo], array_map(
            static fn ($hold): int => $hold->visitNo, iterator_to_array($holds->forSnapshot($accepted->snapshots[1]->id)),
        ));
        self::assertSame(AnalyticsVisitPublication::UNAVAILABLE, $reader->visit($heldNo)->publication->state);
        self::assertSame($old->snapshots[3]->id, $accepted->snapshots[3]->id);
        self::assertSame($old->snapshots[4]->id, $accepted->snapshots[4]->id);
        self::assertSame([$visitNo, $neighbor], [$accepted->records[1][0]->visitNo, $accepted->records[4][0]->visitNo]);
        self::assertSame($nextVisitNo, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        self::assertSame([], iterator_to_array($input->traceCandidates($retry->buildGeneration)));
        self::assertSame($retry->buildGeneration, self::people()->publication?->publishedGeneration);

        // Switch after the reader has its marker, before it checks the unavailable sets.
        self::assertReadDuringSwitch($pending, $accepted, HilosDbContext::analyticsVisitUserTraces,
            static fn () => self::assertEquals($blocked, self::people()));
        $ready = self::people(pageIndex: 0);
        self::assertSame($retry->buildGeneration, $ready->publication?->publishedGeneration);
        self::assertEquals([
            new AnalyticsVisitPerson(11, null, self::HOUR + 10_100),
            new AnalyticsVisitPerson(9, null, self::DAY + 1_100),
        ], $ready->people);
        $two = new AnalyticsVisitCount(2, true);
        self::assertEquals(new AnalyticsVisitPeriodCounts(null, $two, $two, $two), $ready->counts);
        self::assertEquals($two, $ready->total);
        self::assertSame(0, $ready->rowsBefore);
        self::assertPersonHistory($reader, 9, AnalyticsVisitPublication::READY, true);
        self::assertSame([$visitNo], array_column(self::personVisits(9)->visits, 'visitNo'));
        self::assertPersonHistory($reader, 12, AnalyticsVisitPublication::READY, false);
        self::assertEquals(new AnalyticsVisitCount(0, true), self::personVisits(12)->total);
        self::complete($retry, false);
        self::complete(AnalyticsVisitPublisher::start($writer, self::AS_OF), false);
        self::assertEquals($ready, self::people(pageIndex: 0));
    }

    /**
     * The old ordinary evidence is identical with or without the separate page opening.
     *
     * @param string $session Browser session considered for the opening by actor 12
     * @param bool $hasOpening Whether the loader receives the opening
     * @param list<int> $olderActors Expected trace ids for the session with a numbered visit
     * @param list<int> $emptyActors Expected trace ids for the session without a numbered visit
     * @param ?bool $hasVisits Expected verdict for actor 12
     */
    #[DataProvider('legacyParticipantSets')]
    public function testLegacyParticipantPreparationUsesStoredPageOpen(
        string $session,
        bool $hasOpening,
        array $olderActors,
        array $emptyActors,
        ?bool $hasVisits,
    ): void {
        $writer = self::writer();
        self::loadLegacyDisputes($hasOpening ? $session : null);
        self::complete(AnalyticsVisitPublisher::start($writer, self::AS_OF));
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $head = Hilos::$db->analyticsVisitHeads[1];
        $marker = $versions->publishedMarker($head);
        self::assertNotNull($marker);
        $publications = new AnalyticsVisitPublicationReader();
        $initial = $publications->read();
        self::assertCount(1, $initial->records[1]);
        self::assertSame(9, $initial->records[1][0]->userId);
        self::assertSame([], $initial->records[2]);
        self::assertTracePairs($initial->snapshots[3], [11]);

        $heldNo = $head->nextVisitNo;
        self::modelLegacyDisputes($initial, $marker->id, $heldNo);
        $old = $publications->read();
        $snapshotId = static fn (AnalyticsVisitSnapshot $version): int => $version->id;
        $oldIds = array_map($snapshotId, $old->snapshots);
        foreach ([1, 2] as $sessionId) {
            $version = $old->snapshots[$sessionId];
            self::assertSame([true, null, null], [$version->undecided, $version->userTraceCount, $version->cubeSliceCount]);
            self::assertSame(0, Hilos::$db->analyticsVisitUserTraces->countForSnapshot($version->id));
            self::assertSame(0, Hilos::$db->analyticsVisitSlices->countForSnapshot($version->id));
        }
        $reader = new AnalyticsSectionReader();
        $visitNo = $old->records[1][0]->visitNo;
        $ordinary = self::legacyOrdinaryEvidence($old, $reader);
        self::assertSame([$visitNo], array_column($ordinary['actions'], 'visitNo'));
        self::assertCount(1, $ordinary['events']);
        self::assertNotEmpty($ordinary['anchors']);
        self::assertSame([$heldNo], array_column($ordinary['holds'], 'visitNo'));
        self::assertSame(AnalyticsVisitPublication::UNAVAILABLE, $reader->visit($heldNo)->publication->state);
        self::assertPeopleUnavailable($reader);
        $input = AnalyticsVisitInput::capture($head->throughInputId);
        self::assertSame($head->throughInputId, $input->cutoffId);
        self::assertSame(self::AS_OF, $old->coveredThroughTs);
        self::assertSame([], iterator_to_array($input->candidates($old->publishedGeneration)));
        self::assertSame([[1, 2]], iterator_to_array($input->traceCandidates($old->publishedGeneration)));

        $pass = AnalyticsVisitPublisher::start($writer, self::AS_OF);
        do {
            self::assertSame(AnalyticsVisitStep::More, $pass->step());
        } while ($versions->stagedSessions($pass->buildGeneration, 0) !== [1, 2]);
        $pending = $publications->read();
        self::assertSame($old->publishedGeneration, $pending->publishedGeneration);
        self::assertSame($marker->id, $versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1])?->id);
        self::assertNull($versions->marker($pass->buildGeneration));
        self::assertSame($oldIds, array_map($snapshotId, $pending->snapshots));
        self::assertSame([null, null], [$pending->snapshots[1]->userTraceCount, $pending->snapshots[2]->userTraceCount]);
        self::assertEquals($ordinary, self::legacyOrdinaryEvidence($pending, $reader));
        self::assertSame(AnalyticsVisitPublication::UNAVAILABLE, $reader->visit($heldNo)->publication->state);
        self::assertPeopleUnavailable($reader);

        self::assertSame(AnalyticsVisitStep::Published, $pass->step());
        $accepted = $publications->read();
        $readyMarker = $versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1]);
        self::assertNotSame($marker->id, $readyMarker->id);
        self::assertSame(0, $readyMarker->cubeSliceCount);
        self::assertSame([$pass->buildGeneration, $head->throughInputId, self::AS_OF], [
            $accepted->publishedGeneration, $accepted->throughInputId, $accepted->coveredThroughTs,
        ]);
        foreach ([1 => $olderActors, 2 => $emptyActors] as $sessionId => $actors) {
            $version = $accepted->snapshots[$sessionId];
            self::assertSame($pass->buildGeneration, $version->fromGeneration);
            self::assertTracePairs($version, $actors);
        }
        self::assertSame($oldIds[3], $accepted->snapshots[3]->id);
        self::assertTracePairs($accepted->snapshots[3], [11]);
        self::assertPreparedLegacyIntervals($accepted);
        self::assertEquals($ordinary, self::legacyOrdinaryEvidence($accepted, $reader));
        self::assertSame(AnalyticsVisitPublication::UNAVAILABLE, $reader->visit($heldNo)->publication->state);
        self::assertSame($heldNo + 1, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        self::assertPersonHistory($reader, 9, AnalyticsVisitPublication::READY, true);
        self::assertSame([$visitNo], array_column(self::personVisits(9)->visits, 'visitNo'));
        self::assertPersonHistory($reader, 12, AnalyticsVisitPublication::READY, $hasVisits);
        $person = self::personVisits(12, pageIndex: 0);
        self::assertEquals($hasOpening ? [[], null, null] : [[], new AnalyticsVisitCount(0, true), 0], [
            $person->visits, $person->total, $person->rowsBefore,
        ]);
        $people = self::people(AnalyticsPeriodFilter::TODAY, pageIndex: 0);
        self::assertSame(AnalyticsVisitPublication::READY, $people->publication?->state);
        $two = $hasOpening ? null : new AnalyticsVisitCount(2, true);
        self::assertEquals(new AnalyticsVisitPeriodCounts(null, $two, $two, $two), $people->counts);
        $knownPeople = [
            new AnalyticsVisitPerson(11, null, self::HOUR + 10_100),
            new AnalyticsVisitPerson(9, null, self::DAY + 1_100),
        ];
        self::assertEquals($hasOpening ? [] : $knownPeople, $people->people);
        self::assertEquals($two, $people->total);
        self::assertSame($hasOpening ? null : 0, $people->rowsBefore);
        self::assertEquals($knownPeople, self::people(AnalyticsPeriodFilter::TODAY)->people);

        self::complete($pass, false);
        self::assertArrayNotHasKey($marker->id, $versions);
        self::assertArrayNotHasKey($oldIds[1], $versions);
        self::assertArrayNotHasKey($oldIds[2], $versions);
        self::complete(AnalyticsVisitPublisher::start($writer, self::AS_OF), false);
        self::assertSame($readyMarker->id, $versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1])?->id);
        self::assertTracePairs($accepted->snapshots[1], $olderActors);
        self::assertTracePairs($accepted->snapshots[2], $emptyActors);
        self::assertPreparedLegacyIntervals($accepted);
        self::assertEquals($ordinary, self::legacyOrdinaryEvidence($publications->read(), $reader));
        self::assertEquals($people, self::people(AnalyticsPeriodFilter::TODAY, pageIndex: 0));
        self::assertEquals($person, self::personVisits(12, pageIndex: 0));
    }

    /** @return array<string, array{string, bool, list<int>, list<int>, ?bool}> Opening and expected results for each case */
    public static function legacyParticipantSets(): array
    {
        return [
            'older with opening' => ['older', true, [9, 12], [], null],
            'empty with opening' => ['empty', true, [9], [12], null],
            'older without opening' => ['older', false, [9], [], false],
            'empty without opening' => ['empty', false, [9], [], false],
        ];
    }

    /** Preparing either count must preserve the published visit when its source facts are gone. */
    public function testUncollectedLegacyDisputeKeepsPublishedOrdinaryHistoryWithoutRawInput(): void
    {
        $writer = self::writer();
        self::loadLegacyDisputes();
        self::complete(AnalyticsVisitPublisher::start($writer, self::AS_OF));
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $publication = new AnalyticsVisitPublicationReader();
        $reader = new AnalyticsSectionReader();
        $head = Hilos::$db->analyticsVisitHeads[1];
        $marker = $versions->publishedMarker($head);
        $version = $versions->forSession(1, $head->publishedGeneration);
        Database::sql('DELETE FROM hilos_analytics_visit_user_trace WHERE snapshot_id = ?', [$version->id]);
        Database::sql('DELETE FROM hilos_analytics_visit_slice WHERE snapshot_id = ?', [$version->id]);
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL WHERE id IN (?, ?)', [$version->id, $marker->id]);
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET user_trace_count = NULL WHERE id = ?', [$version->id]);
        $heldNo = $head->nextVisitNo;
        Database::sql('UPDATE hilos_analytics_visit_head SET next_visit_no = ?', [$heldNo + 1]);
        Database::sql("INSERT INTO hilos_analytics_visit_hold (snapshot_id, visit_no, participant_kind, connection_id, started_ts, last_present_ts)
            SELECT ?, ?, 'unknown', id, opened_ts, opened_ts FROM hilos_analytics_ws_connection WHERE browser_session_id = 1 AND opened_ts = ?",
            [$version->id, $heldNo, self::HOUR - 61_000]);

        $before = $publication->read();
        $record = $before->records[1][0];
        $card = $reader->visit($record->visitNo);
        $events = $reader->visitEventSnapshot($record->visitNo, AnalyticsWindowOrder::TIME_ASC, null, TableAnchorDirection::After, 25, null);
        $holds = iterator_to_array(Hilos::$db->analyticsVisitHolds->forSnapshot($version->id), false);
        self::assertSame([true, null, null, false, false], [
            $before->snapshots[1]->undecided, $before->snapshots[1]->userTraceCount, $before->snapshots[1]->cubeSliceCount,
            $before->snapshots[1]->needsLiveness, $before->snapshots[1]->hasProvisional,
        ]);
        self::assertSame(self::AS_OF, $before->coveredThroughTs);
        self::assertSame(self::DAY + 1_100, $record->endedTs);
        self::assertSame($record->visitNo, $card->visit?->visitNo);
        self::assertCount(1, $events->events);
        self::assertNotEmpty($before->anchors[$record->id]);
        self::assertSame([$heldNo], array_map(static fn ($hold): int => $hold->visitNo, $holds));
        self::assertPeopleUnavailable($reader);

        Database::sql('DELETE FROM hilos_analytics_ws_connection WHERE browser_session_id = 1');
        Database::sql('DELETE FROM hilos_analytics_person_event WHERE browser_session_id = 1');
        self::assertSame($head->throughInputId, AnalyticsVisitInput::capture($head->throughInputId)->cutoffId);

        for ($retry = 0; $retry < 2; ++$retry) {
            $pass = AnalyticsVisitPublisher::start($writer, self::AS_OF);
            try {
                do {
                    $step = $pass->step();
                    self::assertFalse(Database::hasOpenTransactions());
                    $replacement = $versions->forSession(1, $pass->buildGeneration);
                    self::assertSame([$version->id, 1, count($holds)], [
                        $replacement->id,
                        iterator_count(Hilos::$db->analyticsVisitRecords->forSnapshot($replacement->id)),
                        iterator_count(Hilos::$db->analyticsVisitHolds->forSnapshot($replacement->id)),
                    ], 'Preparation changed the visible ordinary history in the proposed generation.');
                    self::assertNotSame(AnalyticsVisitStep::Published, $step);
                } while ($step === AnalyticsVisitStep::More);
                self::fail('Expected publication to refuse an uncollected trace set.');
            } catch (ValidationException $failure) {
                self::assertStringContainsString('published visit', $failure->getMessage());
            }
            self::assertNull($versions->marker($pass->buildGeneration));
            $after = $publication->read();
            self::assertSame(
                [$before->publishedGeneration, $before->throughInputId, self::AS_OF, $version->id, $marker->id, null, null],
                [$after->publishedGeneration, $after->throughInputId, $after->coveredThroughTs, $after->snapshots[1]->id,
                    $versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1])?->id, $after->snapshots[1]->untilGeneration,
                    $versions->marker($before->publishedGeneration)->cubeSliceCount],
            );
            self::assertSame([null, null], [$after->snapshots[1]->userTraceCount, $after->snapshots[1]->cubeSliceCount]);
            self::assertEquals($before->anchors[$record->id], $after->anchors[$record->id]);
            self::assertEquals($holds, iterator_to_array(Hilos::$db->analyticsVisitHolds->forSnapshot($version->id), false));
            $cardAfter = $reader->visit($record->visitNo);
            self::assertSame(AnalyticsVisitPublication::READY, $cardAfter->publication->state);
            self::assertEquals($card->visit, $cardAfter->visit);
            $eventsAfter = $reader->visitEventSnapshot(
                $record->visitNo, AnalyticsWindowOrder::TIME_ASC, null, TableAnchorDirection::After, 25, null,
            );
            self::assertSame(AnalyticsVisitPublication::READY, $eventsAfter->publication->state);
            self::assertEquals(
                [$events->visit, $events->events, $events->total, $events->rowsBefore],
                [$eventsAfter->visit, $eventsAfter->events, $eventsAfter->total, $eventsAfter->rowsBefore],
            );
            self::assertSame(AnalyticsVisitPublication::UNAVAILABLE, $reader->visit($heldNo)->publication->state);
            self::assertPeopleUnavailable($reader);
        }
    }

    /**
     * One closed account visit and three independent disputes at a stable coverage boundary.
     *
     * @param ?string $pageOpenSession Session with the separate participant evidence
     */
    private static function loadLegacyDisputes(?string $pageOpenSession = null): void
    {
        $facts = self::accountTab('early', 9, self::DAY + 1_000, self::DAY + 1_100, 'older');
        foreach (['older', 'empty', 'collected'] as $session) {
            $lost = $session . '-lost';
            $facts[] = AnalyticsJournalRecord::wsConnectionOpen($lost, null, self::HOUR - 61_000, self::RUN);
            $facts[] = AnalyticsJournalRecord::wsConnectionAttach($lost, $session, null, null, self::HOUR - 61_000);
            array_push($facts, ...self::tab($session . '-return', $session, self::HOUR + 30_000, self::HOUR + 31_000));
        }
        if ($pageOpenSession !== null) {
            $facts[] = AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                $pageOpenSession, 12, null, 8, AnalyticsPersonEvent::PAGE_OPEN, null, 'home', null, null, self::HOUR - 60_000,
            ));
        }
        self::load('mixed-histories', [
            ...$facts,
            ...self::action('collected-lost', 400, self::HOUR - 60_000, 11),
            AnalyticsJournalRecord::wsRunEnd(self::RUN, self::HOUR),
            ...self::accountTab('decided', 11, self::HOUR + 10_000, self::HOUR + 10_100),
        ]);
    }

    /**
     * Model both missing counts for the first two disputes and retain a published hold in older.
     *
     * @param AnalyticsVisitPublication $initial Initially published version of the fixture
     * @param int $markerId Published generation marker
     * @param int $heldNo Number reserved for the held connection witness
     */
    private static function modelLegacyDisputes(AnalyticsVisitPublication $initial, int $markerId, int $heldNo): void
    {
        $ids = [$initial->snapshots[1]->id, $initial->snapshots[2]->id];
        Database::sql('DELETE FROM hilos_analytics_visit_slice WHERE snapshot_id IN (?, ?)', $ids, index: self::PEER);
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL WHERE id IN (?, ?, ?)',
            [$markerId, ...$ids], index: self::PEER);
        Database::sql('UPDATE hilos_analytics_visit_head SET next_visit_no = ?', [$heldNo + 1], index: self::PEER);
        Database::sql("INSERT INTO hilos_analytics_visit_hold (snapshot_id, visit_no, participant_kind, connection_id, started_ts, last_present_ts)
            SELECT ?, ?, 'unknown', id, opened_ts, opened_ts + 1 FROM hilos_analytics_ws_connection WHERE browser_session_id = 1 AND opened_ts = ?",
            [$ids[0], $heldNo, self::HOUR - 61_000], index: self::PEER);
        Database::sql('DELETE FROM hilos_analytics_visit_user_trace WHERE snapshot_id IN (?, ?)', $ids, index: self::PEER);
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET user_trace_count = NULL WHERE id IN (?, ?)', $ids, index: self::PEER);
    }

    /**
     * @param AnalyticsVisitSnapshot $version Selected session version
     * @param list<int> $actors Exact users in actor order
     */
    private static function assertTracePairs(AnalyticsVisitSnapshot $version, array $actors): void
    {
        $pairs = [];
        foreach (Hilos::$db->analyticsVisitUserTraces->forSnapshot($version->id) as $trace) {
            $pairs[] = [$trace->snapshotId, $trace->userId];
        }
        self::assertSame(array_map(static fn (int $id): array => [$version->id, $id], $actors), $pairs);
        self::assertSame(count($pairs), $version->userTraceCount);
    }

    /** @param AnalyticsVisitPublication $publication Selected result containing older and empty */
    private static function assertPreparedLegacyIntervals(AnalyticsVisitPublication $publication): void
    {
        $start = self::DAY + 1_000;
        $end = self::DAY + 1_100;
        $held = self::HOUR - 61_000;
        $expected = [
            new AnalyticsVisitSlice(1, $start, $start, $end, AnalyticsVisitSlice::SIGNED_IN, AnalyticsVisitSlice::OPEN, null, null, null, false),
            new AnalyticsVisitSlice(1, $start, $end, null, AnalyticsVisitSlice::SIGNED_IN, AnalyticsVisitSlice::CLOSED, $end, null, null, false),
            new AnalyticsVisitSlice(2, $held, $held, $held + 1, AnalyticsVisitSlice::UNKNOWN, AnalyticsVisitSlice::UNDECIDED, null, null, null, true),
            new AnalyticsVisitSlice(
                2, $held, $held + 1, null, AnalyticsVisitSlice::UNKNOWN, AnalyticsVisitSlice::UNDECIDED, null, $held + 1, null, true,
            ),
        ];
        foreach ([1 => $expected, 2 => []] as $sessionId => $intervals) {
            $version = $publication->snapshots[$sessionId];
            $stored = [];
            foreach (Hilos::$db->analyticsVisitSlices->forSnapshot($version->id) as $slice) {
                self::assertSame($version->id, $slice->snapshotId);
                $stored[] = new AnalyticsVisitSlice(
                    $slice->visitSeq, $slice->startedTs, $slice->validFromTs, $slice->validUntilTs, $slice->participantGroup,
                    $slice->endKind, $slice->endedTs, $slice->lastPresentTs, $slice->endedByTs, $slice->incomplete,
                );
            }
            self::assertEquals($intervals, $stored);
            self::assertSame(count($intervals), $version->cubeSliceCount);
        }
    }

    /**
     * @param AnalyticsVisitPublication $publication Selected result containing older and empty
     * @param AnalyticsSectionReader $reader Public visit reader
     * @return array<string, mixed> Ordinary history and witnesses independent of generated row ids
     */
    private static function legacyOrdinaryEvidence(AnalyticsVisitPublication $publication, AnalyticsSectionReader $reader): array
    {
        self::assertCount(1, $publication->records[1]);
        self::assertSame([], $publication->records[2]);
        $record = $publication->records[1][0];
        $fields = $record->toArray(withId: false);
        unset($fields['snapshotId']);
        $card = $reader->visit($record->visitNo);
        $events = $reader->visitEventSnapshot($record->visitNo, AnalyticsWindowOrder::TIME_ASC, null, TableAnchorDirection::After, 25, null);
        $actions = self::actionVisits(1);
        self::assertSame(AnalyticsVisitPublication::READY, $card->publication->state);
        self::assertSame(AnalyticsVisitPublication::READY, $events->publication->state);
        self::assertSame(AnalyticsVisitPublication::READY, $actions->publication->state);
        $holds = [];
        $flags = [];
        foreach ([1, 2] as $sessionId) {
            $version = $publication->snapshots[$sessionId];
            $flags[$sessionId] = [$version->incomplete, $version->undecided, $version->needsLiveness, $version->hasProvisional];
            foreach (Hilos::$db->analyticsVisitHolds->forSnapshot($version->id) as $hold) {
                $holds[] = $hold->plan();
            }
        }
        return [
            'flags' => $flags,
            'record' => $fields,
            'visit' => $card->visit,
            'events' => $events->events,
            'eventTotal' => $events->total,
            'anchors' => array_map(
                static fn ($anchor): array => [$anchor->connectionId, $anchor->startedTs, $anchor->lastPresentTs],
                $publication->anchors[$record->id],
            ),
            'actions' => $actions->actions,
            'holds' => $holds,
        ];
    }

    /**
     * @param AnalyticsSectionReader $reader Reader with a proven visit for account 9
     * @return AnalyticsVisitPeopleSnapshot Complete withheld response for comparison across a switch
     */
    private static function assertPeopleUnavailable(AnalyticsSectionReader $reader): AnalyticsVisitPeopleSnapshot
    {
        $blocked = self::people();
        self::assertSame(AnalyticsVisitPublication::UNAVAILABLE, $blocked->publication?->state);
        self::assertSame([[], null, null, null], [$blocked->people, $blocked->counts, $blocked->total, $blocked->rowsBefore]);
        self::assertPersonHistory($reader, 9, AnalyticsVisitPublication::UNAVAILABLE, null);
        self::assertPersonHistory($reader, 12, AnalyticsVisitPublication::UNAVAILABLE, null);
        return $blocked;
    }

    /**
     * @param AnalyticsVisitPublication $old Published coordinates while the replacement was building
     * @param AnalyticsVisitPublication $new Publication before cleanup
     * @param string $beforeCollection First access that triggers the switch
     * @param Closure(): void $check Read and check the old answer
     * @param ?Closure(): void $alsoWrite Additional peer write at the switch
     */
    private static function assertReadDuringSwitch(
        AnalyticsVisitPublication $old,
        AnalyticsVisitPublication $new,
        string $beforeCollection,
        Closure $check,
        ?Closure $alsoWrite = null,
    ): void {
        // Keep both real publications in storage and expose the old head until the peer switches it.
        Database::sql('UPDATE hilos_analytics_visit_head SET published_generation = ?, through_input_id = ?, phase = ?',
            [$old->publishedGeneration, $old->throughInputId, $old->phase]);
        $db = new class extends HilosDbContext {
            public string $beforeCollection;
            public ?Closure $switch = null;

            /**
             * @param string $name Mounted collection
             * @return DbCollection Original collection after the peer commits
             */
            public function __get(string $name): DbCollection
            {
                if ($this->switch !== null && $name === $this->beforeCollection) {
                    ($this->switch)();
                    $this->switch = null;
                }
                return parent::__get($name);
            }
        };
        $db->configure();
        Hilos::$db = $db;
        $db->beforeCollection = $beforeCollection;
        $db->switch = static function () use ($new, $alsoWrite): void {
            self::assertTrue(Database::canReadInApplicationTransaction(DatabaseNames::PRIMARY));
            Database::transactionStart(self::PEER);
            try {
                Database::sql('UPDATE hilos_analytics_visit_head SET published_generation = ?, through_input_id = ?, phase = ?',
                    [$new->publishedGeneration, $new->throughInputId, $new->phase], index: self::PEER);
                Database::sql(
                    'DELETE FROM hilos_analytics_visit_snapshot WHERE until_generation = ?',
                    [$new->publishedGeneration],
                    index: self::PEER,
                );
                if ($alsoWrite !== null) {
                    $alsoWrite();
                }
                Database::transactionCommit(self::PEER);
            } finally {
                Database::transactionRollback(self::PEER);
            }
        };

        $check();
        self::assertNull($db->switch);
    }

    /**
     * @param ?string $period Calendar period, null for all time
     * @param AnalyticsWindowOrder $order Canonical order of people
     * @param ?AnalyticsWindowAnchor $anchor Boundary in that order
     * @param TableAnchorDirection $direction Side of the boundary, or the chosen edge
     * @param int $limit Requested rows
     * @param ?int $pageIndex Numbered page
     * @param int $asOfTs Inclusive request cutoff
     * @return AnalyticsVisitPeopleSnapshot Snapshot through the public reader entry
     */
    private static function people(
        ?string $period = null,
        AnalyticsWindowOrder $order = AnalyticsWindowOrder::TIME_DESC,
        ?AnalyticsWindowAnchor $anchor = null,
        TableAnchorDirection $direction = TableAnchorDirection::After,
        int $limit = TableConstants::DEFAULT_WINDOW_SIZE,
        ?int $pageIndex = null,
        int $asOfTs = self::AS_OF,
    ): AnalyticsVisitPeopleSnapshot {
        return new AnalyticsSectionReader()->personVisitPeriodSnapshot(
            self::periodFilter($period, $asOfTs), $order, $anchor, $direction, $limit, $pageIndex, $asOfTs,
        );
    }

    /**
     * @param ?string $period Calendar period, null for all time
     * @param int $asOfTs Inclusive request cutoff
     * @return AnalyticsPeriodFilter Shared calendar for people and visits
     */
    private static function periodFilter(?string $period = null, int $asOfTs = self::AS_OF): AnalyticsPeriodFilter
    {
        $context = [
            AnalyticsPeriodFilter::timeZone => 'UTC',
            AnalyticsPeriodFilter::weekStartTs => self::WEEK,
            AnalyticsPeriodFilter::dayStartTs => self::DAY,
            AnalyticsPeriodFilter::hourStartTs => self::HOUR,
        ];
        if ($period !== null) {
            $context[AnalyticsPeriodFilter::period] = $period;
        }

        return AnalyticsPeriodFilter::fromArray($context, $asOfTs);
    }

    /**
     * @param int $userId Confirmed actor of the visits
     * @param AnalyticsWindowOrder $order Canonical order of visits
     * @param ?AnalyticsWindowAnchor $anchor Boundary in that order
     * @param TableAnchorDirection $direction Side of the boundary, or the chosen edge
     * @param int $limit Requested rows
     * @param ?int $pageIndex Numbered page
     * @return AnalyticsPersonVisitSnapshot Snapshot through the section reader
     */
    private static function personVisits(
        int $userId,
        AnalyticsWindowOrder $order = AnalyticsWindowOrder::TIME_DESC,
        ?AnalyticsWindowAnchor $anchor = null,
        TableAnchorDirection $direction = TableAnchorDirection::After,
        int $limit = TableConstants::DEFAULT_WINDOW_SIZE,
        ?int $pageIndex = null,
    ): AnalyticsPersonVisitSnapshot {
        return new AnalyticsSectionReader()->personVisitSnapshot($userId, $order, $anchor, $direction, $limit, $pageIndex);
    }

    /**
     * @param AnalyticsSectionReader $reader Section reader under test
     * @param int $userId Actor whose history is read
     * @param string $state Expected publication availability
     * @param ?bool $hasVisits Expected verdict on the evidence
     */
    private static function assertPersonHistory(AnalyticsSectionReader $reader, int $userId, string $state, ?bool $hasVisits): void
    {
        $history = $reader->personVisitHistory($userId);
        self::assertSame([$state, $hasVisits], [$history->publication->state, $history->hasVisits]);
        $window = self::personVisits($userId);
        self::assertEquals($history->publication, $window->publication);
        if ($state !== AnalyticsVisitPublication::READY) {
            self::assertSame([[], null, null], [$window->visits, $window->total, $window->rowsBefore]);
        }
    }

    /**
     * @param int $sessionId Browser session in the loaded journal
     * @param AnalyticsWindowOrder $order Action order
     * @param ?AnalyticsWindowAnchor $anchor Boundary in that order
     * @param TableAnchorDirection $direction Side of the boundary, or the chosen edge
     * @param int $limit Requested rows
     * @param ?int $pageIndex Numbered page
     * @return AnalyticsActionVisitSnapshot Snapshot through the public reader entry
     */
    private static function actionVisits(
        int $sessionId,
        AnalyticsWindowOrder $order = AnalyticsWindowOrder::TIME_ASC,
        ?AnalyticsWindowAnchor $anchor = null,
        TableAnchorDirection $direction = TableAnchorDirection::After,
        int $limit = TableConstants::DEFAULT_WINDOW_SIZE,
        ?int $pageIndex = null,
    ): AnalyticsActionVisitSnapshot {
        return new AnalyticsSectionReader()->actionVisitSnapshot($sessionId, $order, $anchor, $direction, $limit, $pageIndex);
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
     * @param string $browser Browser session token
     * @param int $start Proven opening
     * @param int $end Proven close
     * @return list<array<string, mixed>> Connection facts in the journal
     */
    private static function tab(string $key, string $browser, int $start, int $end): array
    {
        return [
            AnalyticsJournalRecord::wsConnectionOpen($key, null, $start),
            AnalyticsJournalRecord::wsConnectionAttach($key, $browser, null, null, $start),
            AnalyticsJournalRecord::wsConnectionClose($key, $end),
        ];
    }

    /**
     * @param string $key Connection key
     * @param int $userId Account acting in this connection
     * @param int $start Proven opening
     * @param int $end Proven close
     * @param ?string $browser Browser session token, defaults to a dedicated session
     * @return list<array<string, mixed>> Connection and actor facts
     */
    private static function accountTab(string $key, int $userId, int $start, int $end, ?string $browser = null): array
    {
        return [
            ...self::tab($key, $browser ?? $key, $start, $end),
            AnalyticsJournalRecord::userAction(md5($key), $key, null, 'edit', null, $start),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(
                md5($key), AnalyticsActionActorKind::Account, $userId, null, $start,
            )),
        ];
    }

    /**
     * @param string $connection Connection key
     * @param int $attempt Distinct attempt identity in the fixture
     * @param int $ts Source time
     * @param ?int $userId Account actor or null for a guest
     * @return list<array<string, mixed>> Attempt and actor facts
     */
    private static function action(string $connection, int $attempt, int $ts, ?int $userId): array
    {
        $key = sprintf('%032x', $attempt);
        return [
            AnalyticsJournalRecord::userAction($key, $connection, null, 'edit', null, $ts),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(
                $key, $userId === null ? AnalyticsActionActorKind::Guest : AnalyticsActionActorKind::Account, $userId, null, $ts,
            )),
        ];
    }

    /**
     * @param string $browser Browser session token
     * @param int $userId Proven actor
     * @param string $kind Person event kind
     * @param int $ts Source time
     * @param ?int $target Takeover target
     * @return array<string, mixed> Person event in the journal
     */
    private static function personEvent(string $browser, int $userId, string $kind, int $ts, ?int $target = null): array
    {
        return AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent($browser, $userId, $target, 8, $kind, null, null, null, null, $ts));
    }
}
