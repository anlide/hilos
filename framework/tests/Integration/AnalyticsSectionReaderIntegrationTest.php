<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use DateTimeImmutable;
use Hilos\Cluster\NodeRole;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Analytics\AnalyticsActionActor;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsPageView;
use Hilos\Core\Analytics\AnalyticsPageViewKind;
use Hilos\Core\Analytics\AnalyticsPeriodFilter;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\AnalyticsPresenceCalculator;
use Hilos\Core\Analytics\AnalyticsSectionAction;
use Hilos\Core\Analytics\AnalyticsSectionBrowserSession;
use Hilos\Core\Analytics\AnalyticsSectionPerson;
use Hilos\Core\Analytics\AnalyticsSectionReader;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Analytics\AnalyticsVisitAuthority;
use Hilos\Core\Analytics\AnalyticsVisitCount;
use Hilos\Core\Analytics\AnalyticsVisitDetail;
use Hilos\Core\Analytics\AnalyticsVisitEventSnapshot;
use Hilos\Core\Analytics\AnalyticsVisitListSnapshot;
use Hilos\Core\Analytics\AnalyticsVisitPeriodCounts;
use Hilos\Core\Analytics\AnalyticsVisitPublication;
use Hilos\Core\Analytics\AnalyticsVisitPublicationReader;
use Hilos\Core\Analytics\AnalyticsVisitPublisher;
use Hilos\Core\Analytics\AnalyticsVisitStep;
use Hilos\Core\Analytics\AnalyticsWindowAnchor;
use Hilos\Core\Analytics\AnalyticsWindowOrder;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Schema\Schema;
use Hilos\Database\View\Collection\DbCollection;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Pages\AbstractHilosAnalyticsPage;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Helpers\TimeHelper;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/AnalyticsWsConnectionReaderIntegrationTest.php';

/** Integration coverage for bounded, private section reads over the shipped analytics schema. */
final class AnalyticsSectionReaderIntegrationTest extends AnalyticsVisitWriterIntegrationTestCase
{
    private const string FIRST_ATTEMPT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string SECOND_ATTEMPT = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string PAGE = 'cccccccccccccccccccccccccccccccc';
    private const string PAGE_OPENING = 'dddddddddddddddddddddddddddddddd';
    private const int ACTOR = 9;
    private const int TARGET = 11;

    /** @throws HilosException When the user stub or context cannot be prepared */
    protected function setUp(): void
    {
        $previousAgent = ExecutionContext::currentAgentId();
        parent::setUp();
        ExecutionContext::setCurrentAgentId($previousAgent);
        Database::sqlRun('DROP TABLE IF EXISTS `hilos_user`');
        Database::sqlRun((string)file_get_contents(
            dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/create_hilos_user.sql',
        ));
        Schema::reset();
        Schema::initialize();
    }

    /** @throws HilosException When the user or analytics stub cannot be dropped */
    protected function tearDown(): void
    {
        Database::sqlRun('DROP TABLE IF EXISTS `hilos_user`');
        Schema::reset();
        parent::tearDown();
    }

    public function testVisitCardDistinguishesReadinessAndKeepsAUsablePublication(): void
    {
        $reader = new AnalyticsSectionReader();
        self::assertVisitWithheld($reader->visit(1), AnalyticsVisitPublication::WAITING, null);
        $writer = self::visitWriter();
        $this->session('empty', null, 0, 0);
        $first = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $first->step());
        self::assertVisitWithheld($reader->visit(1), AnalyticsVisitPublication::WAITING, AnalyticsVisitPublisher::BUILDING);
        self::failStagedVisitPass($first);
        self::assertVisitWithheld($reader->visit(1), AnalyticsVisitPublication::FAILED, AnalyticsVisitPublisher::FAILED);

        self::complete(AnalyticsVisitPublisher::start($writer, 0));
        $zero = $reader->visit(1);
        $publication = $zero->publication;
        self::assertNull($zero->visit);
        self::assertSame([AnalyticsVisitPublication::READY, 1, 2, 1, 60_000, 0, 0, false, false, 0], [
            $publication->state, $publication->attempt, $publication->publishedGeneration, $publication->ruleVersion, $publication->gapMs,
            $publication->throughInputId, $publication->coveredThroughTs, $publication->incomplete, $publication->undecided,
            $publication->visitCount,
        ]);

        self::loadVisitFacts('visit', self::visitTab('tab', 'empty', 0, 100));
        self::complete(AnalyticsVisitPublisher::start($writer, 0));
        $published = $reader->visit(1);
        self::assertNotNull($published->visit);
        $replacement = AnalyticsVisitPublisher::start($writer, 60_100);
        self::assertSame(AnalyticsVisitStep::More, $replacement->step());
        $during = $reader->visit(1);
        self::assertSame([AnalyticsVisitPublication::READY, AnalyticsVisitPublisher::BUILDING, 3], [
            $during->publication->state, $during->publication->phase, $during->publication->publishedGeneration,
        ]);
        self::assertEquals($published->visit, $during->visit);
        self::failStagedVisitPass($replacement);
        $afterFailure = $reader->visit(1);
        self::assertSame([AnalyticsVisitPublication::READY, AnalyticsVisitPublisher::FAILED, 3], [
            $afterFailure->publication->state, $afterFailure->publication->phase, $afterFailure->publication->publishedGeneration,
        ]);
        self::assertEquals($published->visit, $afterFailure->visit);

        AnalyticsVisitPublisher::start($writer, ruleVersion: 2);
        self::assertVisitWithheld($reader->visit(1), AnalyticsVisitPublication::UNAVAILABLE, AnalyticsVisitPublisher::BUILDING);
    }

    public function testVisitNumberFollowsCorrectionsAndTransfersAndRetiresAfterASplit(): void
    {
        $reader = new AnalyticsSectionReader();
        $writer = self::visitWriter();
        Database::sql('UPDATE hilos_analytics_visit_head SET next_visit_no = 41');
        self::loadVisitFacts('initial', [
            ...self::visitTab('early', 'first', 0, 100_001),
            ...self::visitTab('late', 'first', 160_001, 220_000),
            ...self::visitTab('neighbor', 'independent', 0, 50),
            AnalyticsJournalRecord::userAction(self::FIRST_ATTEMPT, 'early', null, 'edit', null, 10),
            self::visitActor(self::FIRST_ATTEMPT, 10),
            AnalyticsJournalRecord::userAction(self::SECOND_ATTEMPT, 'late', null, 'save', null, 170_000),
            self::visitActor(self::SECOND_ATTEMPT, 170_000),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $first = $reader->visit(41)->visit;
        self::assertNotNull($first);
        self::assertSame([41, 1, 220_000], [$first->visitNo, $first->browserSessionId, $first->lastPresentTs]);

        self::loadVisitFacts('corrected', [AnalyticsJournalRecord::wsConnectionClose('late', 210_000)]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $corrected = $reader->visit(41)->visit;
        self::assertNotNull($corrected);
        self::assertSame([41, 1, 210_000], [$corrected->visitNo, $corrected->browserSessionId, $corrected->lastPresentTs]);

        $target = $this->session('target', self::ACTOR, 0, 0);
        self::loadVisitFacts('transfer', [AnalyticsJournalRecord::browserSessionRename('first', 'target', 230_000)]);
        self::assertVisitWithheld($reader->visit(41), AnalyticsVisitPublication::UNAVAILABLE, AnalyticsVisitPublisher::READY);
        self::assertSame(42, $reader->visit(42)->visit?->visitNo);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $moved = $reader->visit(41)->visit;
        self::assertNotNull($moved);
        self::assertSame([41, $target, 210_000], [$moved->visitNo, $moved->browserSessionId, $moved->lastPresentTs]);

        self::loadVisitFacts('split', [AnalyticsJournalRecord::wsConnectionClose('early', 100_000)]);
        $split = AnalyticsVisitPublisher::start($writer);
        do {
            $step = $split->step();
        } while ($step === AnalyticsVisitStep::More);
        self::assertSame(AnalyticsVisitStep::Published, $step);
        // The old record still exists until cleanup finishes.
        self::assertNotNull(Database::sql('SELECT id FROM hilos_analytics_visit_record WHERE visit_no = 41')->row());
        foreach ([41, 999] as $number) {
            $absent = $reader->visit($number);
            self::assertSame(AnalyticsVisitPublication::READY, $absent->publication->state);
            self::assertNull($absent->visit);
        }
        self::assertSame(100_000, $reader->visit(43)->visit?->lastPresentTs);
        self::assertSame(160_001, $reader->visit(44)->visit?->startedTs);
        self::complete($split, false);
    }

    public function testVisitCardProjectsStoredParticipantsBoundsCountsAndRecognizedBrowser(): void
    {
        $reader = new AnalyticsSectionReader();
        $writer = self::visitWriter();
        self::loadVisitFacts('participants', [
            ...self::visitTab('tab', 'shared', 0, 70, 'Linux x86_64 Firefox/130.2 Extra product'),
            AnalyticsJournalRecord::pageSessionOpen(
                self::PAGE, 'tab', 'home', null, 10, new AnalyticsPageView(self::PAGE_OPENING, AnalyticsPageViewKind::Open, 0),
            ),
            AnalyticsJournalRecord::pageSessionUpdate(
                self::PAGE, ['p' => 1], 15, new AnalyticsPageView(self::PAGE_OPENING, AnalyticsPageViewKind::Change, 1),
            ),
            AnalyticsJournalRecord::userAction(self::FIRST_ATTEMPT, 'tab', self::PAGE, 'open', null, 17),
            self::visitActor(self::FIRST_ATTEMPT, 17, AnalyticsActionActorKind::Guest),
            self::visitBoundary(AnalyticsPersonEvent::SIGN_IN, 20),
            self::visitBoundary(AnalyticsPersonEvent::TAKEOVER_START, 40, self::TARGET),
            self::visitBoundary(AnalyticsPersonEvent::TAKEOVER_STOP, 70, self::TARGET),
            self::visitBoundary(AnalyticsPersonEvent::SIGN_OUT, 71, self::TARGET),
            ...self::visitTab('other', 'unknown', 0, 70, 'Windows NT 10.0'),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $guest = $reader->visit(1)->visit;
        self::assertNotNull($guest);
        self::assertSame([1, 1, 'guest', null, null, 0, 20, 20, 20, 'identity', false, 2, 1, 'Firefox 130 · Linux'], [
            $guest->visitNo, $guest->browserSessionId, $guest->participantKind, $guest->userId, $guest->subjectUserId, $guest->startedTs,
            $guest->lastPresentTs, $guest->endedByTs, $guest->endedTs, $guest->endKind, $guest->incomplete, $guest->viewCount,
            $guest->actionCount, $guest->browser,
        ]);
        $account = $reader->visit(2)->visit;
        self::assertNotNull($account);
        self::assertNull(Hilos::$db->users[self::ACTOR] ?? null);
        self::assertSame(['account', self::ACTOR, null, 0, 0], [
            $account->participantKind, $account->userId, $account->subjectUserId, $account->viewCount, $account->actionCount,
        ]);
        $takeover = $reader->visit(3)->visit;
        self::assertNotNull($takeover);
        self::assertSame(['takeover', self::ACTOR, self::TARGET], [$takeover->participantKind, $takeover->userId, $takeover->subjectUserId]);
        $unknown = $reader->visit(4)->visit;
        self::assertNotNull($unknown);
        self::assertSame(['unknown', null, null, null], [$unknown->participantKind, $unknown->userId, $unknown->subjectUserId, $unknown->browser]);
        Database::sql('UPDATE hilos_analytics_browser_session SET current_user_agent_id = NULL WHERE id = ?', [$guest->browserSessionId]);
        self::assertSame(1, $reader->visit(1)->visit?->visitNo);
        self::assertNull($reader->visit(1)->visit?->browser);
        Database::sql('DELETE FROM hilos_analytics_browser_session WHERE id = ?', [$guest->browserSessionId]);
        self::assertVisitWithheld($reader->visit(1), AnalyticsVisitPublication::UNAVAILABLE, AnalyticsVisitPublisher::READY);
    }

    public function testVisitCardReadsOneSnapshotAcrossAPeerPublicationSwitch(): void
    {
        $reader = new AnalyticsSectionReader();
        $writer = self::visitWriter();
        $cutoff = self::loadVisitFacts('original', [
            ...self::visitTab('tab', 'browser', 0, 100, 'Linux Firefox/130.0'),
            AnalyticsJournalRecord::userAction(self::FIRST_ATTEMPT, 'tab', null, 'edit', null, 10),
            self::visitActor(self::FIRST_ATTEMPT, 10),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $nextCutoff = self::loadVisitFacts('next', [
            AnalyticsJournalRecord::userAction(self::SECOND_ATTEMPT, 'tab', null, 'save', null, 20),
            self::visitActor(self::SECOND_ATTEMPT, 20),
        ]);
        $coverage = 60_100;
        $pass = AnalyticsVisitPublisher::start($writer, $coverage);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        $stagedGeneration = $pass->buildGeneration;
        $newBrowser = $this->session('other-browser', null, 0, 0, 'Windows NT 10.0 Edg/131.0');

        $db = new class extends HilosDbContext {
            public ?Closure $beforeRecords = null;

            /**
             * @param string $name Mounted collection
             * @return DbCollection Original collection after the peer commits
             */
            public function __get(string $name): DbCollection
            {
                if ($name === self::analyticsVisitRecords && $this->beforeRecords !== null) {
                    ($this->beforeRecords)();
                    $this->beforeRecords = null;
                }
                return parent::__get($name);
            }
        };
        $db->configure();
        Hilos::$db = $db;
        $db->beforeRecords = static function () use ($stagedGeneration, $nextCutoff, $coverage, $newBrowser): void {
            self::assertTrue(Database::canReadInApplicationTransaction(DatabaseNames::PRIMARY));
            Database::transactionStart(self::PEER);
            try {
                // Install the staged group, retire the first generation, and change the session's current browser in one peer commit.
                Database::sql(
                    'INSERT INTO hilos_analytics_visit_snapshot
                     (from_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional)
                     VALUES (?, ?, 0, 0, 0, 0)',
                    [$stagedGeneration, $nextCutoff],
                    index: self::PEER,
                );
                Database::sql(
                    'UPDATE hilos_analytics_visit_head
                     SET published_generation = ?, through_input_id = ?, covered_through_ts = ?, phase = ?',
                    [$stagedGeneration, $nextCutoff, $coverage, AnalyticsVisitPublisher::READY],
                    index: self::PEER,
                );
                Database::sql('DELETE FROM hilos_analytics_visit_snapshot WHERE from_generation < ?', [$stagedGeneration], index: self::PEER);
                Database::sql(
                    'UPDATE hilos_analytics_browser_session b JOIN hilos_analytics_browser_session source ON source.id = ?
                     SET b.current_user_agent_id = source.current_user_agent_id WHERE b.id = 1',
                    [$newBrowser],
                    index: self::PEER,
                );
                Database::transactionCommit(self::PEER);
            } finally {
                Database::transactionRollback(self::PEER);
            }
        };

        // A plain transaction at this isolation can lose the retired version between reads.
        Database::sql('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED', index: DatabaseConnectionDefaults::PRIMARY_INDEX);
        try {
            $before = $reader->visit(1);
            self::assertNull($db->beforeRecords);
            self::assertNotNull($before->visit);
            self::assertSame([AnalyticsVisitPublication::READY, AnalyticsVisitPublisher::BUILDING, 1, $cutoff, null], [
                $before->publication->state, $before->publication->phase, $before->publication->publishedGeneration,
                $before->publication->throughInputId, $before->publication->coveredThroughTs,
            ]);
            self::assertSame(
                [1, 'provisional', 'Firefox 130 · Linux'],
                [$before->visit->actionCount, $before->visit->endKind, $before->visit->browser],
            );
            $after = $reader->visit(1);
            self::assertNotNull($after->visit);
            self::assertSame([AnalyticsVisitPublication::READY, AnalyticsVisitPublisher::READY, 2, $nextCutoff, $coverage], [
                $after->publication->state, $after->publication->phase, $after->publication->publishedGeneration,
                $after->publication->throughInputId, $after->publication->coveredThroughTs,
            ]);
            self::assertSame([2, 'closed', 'Edge 131 · Windows'], [$after->visit->actionCount, $after->visit->endKind, $after->visit->browser]);
            self::assertFalse(Database::hasOpenTransactions());
        } finally {
            Database::close(DatabaseConnectionDefaults::PRIMARY_INDEX);
            Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
        }

        Database::sql('RENAME TABLE hilos_analytics_user_agent TO test_hidden_analytics_user_agent');
        try {
            $this->expectException(DatabaseRuntimeException::class);
            $reader->visit(1);
        } finally {
            Database::sql('RENAME TABLE test_hidden_analytics_user_agent TO hilos_analytics_user_agent');
        }
    }

    public function testVisitPeriodDistinguishesColdWaitingAndExactZero(): void
    {
        $reader = new AnalyticsSectionReader();
        $filter = self::visitCalendar(0, 0, 10, 20);
        Database::sql('RENAME TABLE hilos_analytics_visit_head TO test_hidden_analytics_visit_head');
        try {
            $cold = self::visitWindow($reader, AnalyticsPeriodFilter::fromArray([], 20), 20);
            self::assertFalse($cold->filter->hasContext());
            self::assertSame(20, $cold->asOfTs);
            self::assertNull($cold->publication);
            self::assertNull($cold->counts);
            self::assertSame([[], null, null], [$cold->visits, $cold->total, $cold->rowsBefore]);

            foreach ([
                [AnalyticsPeriodFilter::timeZone => 'UTC'],
                [AnalyticsPeriodFilter::timeZone => 'Not/AZone', ...self::visitCalendarStarts(0, 0, 10)],
                [AnalyticsPeriodFilter::timeZone => 'UTC', ...self::visitCalendarStarts(0, 0, 21)],
                [AnalyticsPeriodFilter::timeZone => 'UTC', ...self::visitCalendarStarts(0, 11, 10)],
            ] as $invalid) {
                try {
                    self::visitWindow($reader, AnalyticsPeriodFilter::fromArray($invalid, 20), 20);
                    self::fail('An invalid calendar context must be refused.');
                } catch (ValidationException $failure) {
                    self::assertNotEmpty($failure->getMessage());
                }
            }
            try {
                self::visitWindow($reader, $filter, 9);
                self::fail('A new cutoff before the captured hour must be refused.');
            } catch (ValidationException $failure) {
                self::assertStringContainsString('server time', $failure->getMessage());
            }
            try {
                self::visitWindow($reader, $filter, 20, anchor: new AnalyticsWindowAnchor(0, 1), pageIndex: 0);
                self::fail('A numbered page and an anchor are separate window addresses.');
            } catch (InvalidArgumentException $failure) {
                self::assertStringContainsString('requires an edge', $failure->getMessage());
            }
            try {
                self::visitWindow($reader, $filter, 20, anchor: new AnalyticsWindowAnchor(null, 1));
                self::fail('A time-ordered anchor needs its moment.');
            } catch (InvalidArgumentException $failure) {
                self::assertStringContainsString('requires a source moment', $failure->getMessage());
            }
        } finally {
            Database::sql('RENAME TABLE test_hidden_analytics_visit_head TO hilos_analytics_visit_head');
        }

        $waiting = self::visitWindow($reader, $filter, 20);
        self::assertSame($filter, $waiting->filter);
        self::assertTrue($waiting->filter->hasContext());
        self::assertNull($waiting->filter->startTs());
        self::assertSame(AnalyticsVisitPublication::WAITING, $waiting->publication?->state);
        self::assertNull($waiting->counts);
        self::assertSame([[], null, null], [$waiting->visits, $waiting->total, $waiting->rowsBefore]);

        self::complete(AnalyticsVisitPublisher::start(self::visitWriter(), 0));
        $ready = self::visitWindow($reader, $filter, 20);
        self::assertSame([AnalyticsVisitPublication::READY, 0, 0, false, false], [
            $ready->publication?->state, $ready->publication?->throughInputId, $ready->publication?->coveredThroughTs,
            $ready->publication?->incomplete, $ready->publication?->undecided,
        ]);
        self::assertVisitPeriodTotals($ready->counts, [[0, true], [0, true], [0, true], [0, true]]);
        self::assertEquals(new AnalyticsVisitCount(0, true), $ready->total);
        self::assertSame([[], 0], [$ready->visits, $ready->rowsBefore]);
    }

    public function testVisitPeriodsUseTheReadersRepeatedHourMidnightAndMonday(): void
    {
        $zone = 'Europe/Warsaw';
        $weekStart = self::visitMoment('2026-10-19T00:00:00+02:00');
        $sunday = self::visitMoment('2026-10-25T00:00:00+02:00');
        $secondTwo = self::visitMoment('2026-10-25T02:00:00+01:00');
        $monday = self::visitMoment('2026-10-26T00:00:00+01:00');
        $asOf = self::visitMoment('2026-10-25T02:10:00+01:00');
        $cutoff = self::loadVisitFacts('calendar', [
            ...self::visitTab('before-week', 'before-week', $weekStart - 2, $weekStart - 1),
            ...self::visitTab('before-day', 'before-day', $sunday - 2, $sunday - 1),
            ...self::visitTab('touch-day', 'touch-day', $sunday - 2, $sunday),
            ...self::visitTab('before-hour', 'before-hour', $secondTwo - 2, $secondTwo - 1),
            ...self::visitTab('touch-hour', 'touch-hour', $secondTwo - 2, $secondTwo),
            ...self::visitTab('touch-cutoff', 'touch-cutoff', $asOf, $asOf),
            ...self::visitTab('after-cutoff', 'after-cutoff', $asOf + 1, $asOf + 1),
            ...self::visitTab('across-midnight', 'across-midnight', $monday - 10, $monday + 10),
            AnalyticsJournalRecord::userAction(self::FIRST_ATTEMPT, 'touch-cutoff', null, 'read', null, $asOf),
            self::visitActor(self::FIRST_ATTEMPT, $asOf, AnalyticsActionActorKind::Guest),
        ]);
        self::complete(AnalyticsVisitPublisher::start(self::visitWriter(), $monday + AnalyticsPresenceCalculator::RECONNECT_WINDOW_MS + 10));

        $reader = new AnalyticsSectionReader();
        $hour = self::visitCalendar($weekStart, $sunday, $secondTwo, $asOf, AnalyticsPeriodFilter::THIS_HOUR, $zone);
        $answer = self::visitWindow($reader, $hour, $asOf);
        self::assertSame([$zone, $secondTwo, $asOf, $cutoff], [
            $answer->filter->timeZone, $answer->filter->startTs(), $answer->asOfTs, $answer->publication?->throughInputId,
        ]);
        self::assertVisitPeriodTotals($answer->counts, [[2, true], [4, true], [5, true], [6, true]]);
        self::assertSame($answer->counts->thisHour, $answer->total);
        self::assertSame([$asOf, $secondTwo - 2], array_column($answer->visits, 'startedTs'));
        $unbounded = self::visitCalendar($weekStart, $sunday, $secondTwo, $asOf, zone: $zone);
        $all = self::visitWindow($reader, $unbounded, $asOf);
        self::assertEquals($answer->counts, $all->counts);
        self::assertSame($all->counts->anyTime, $all->total);
        self::assertCount(6, $all->visits);

        $lastHour = self::visitMoment('2026-10-25T23:00:00+01:00');
        $sundayEnd = self::visitCalendar($weekStart, $sunday, $lastHour, $monday - 1, AnalyticsPeriodFilter::TODAY, $zone);
        $mondayStart = self::visitCalendar($monday, $monday, $monday, $monday, AnalyticsPeriodFilter::TODAY, $zone);
        $sundayWindow = self::visitWindow($reader, $sundayEnd, $monday - 1);
        $mondayWindow = self::visitWindow($reader, $mondayStart, $monday);
        self::assertVisitPeriodTotals($sundayWindow->counts, [[1, true], [6, true], [7, true], [8, true]]);
        self::assertVisitPeriodTotals($mondayWindow->counts, [[1, true], [1, true], [1, true], [8, true]]);
        self::assertSame($sundayWindow->visits[0]->visitNo, $mondayWindow->visits[0]->visitNo);
    }

    public function testVisitPeriodUsesLiveCoverageAndTheExactProvisionalEnd(): void
    {
        $previousRt = Hilos::$rt;
        RtTruthSourceRegistry::register(WsConnectionReaderTestRtContext::connections, TruthSourceKeys::all(), self::WRITER);
        RtTruthSourceRegistry::registerDaemon(HilosClusterNode::RT_COLLECTION);
        try {
            Hilos::$rt = new WsConnectionReaderTestRtContext();
            Hilos::$rt->configure();
            Hilos::$rt->mountFeatureRuntime([]);
            ExecutionContext::run(new ExecutionFrame(), static fn () => Hilos::$rt->hilosClusterNodes->actions->publish(
                'west', 'West', NodeRole::Master->value, [], null, true, 1.0,
            ));
            Hilos::$rt->connectionsRegistry()->actions->register('open', null);

            $cutoff = self::loadVisitFacts('coverage', [
                AnalyticsJournalRecord::wsConnectionOpen('open', null, 100),
                AnalyticsJournalRecord::wsConnectionAttach('open', 'live', null, null, 100),
                ...self::visitTab('provisional', 'provisional', 0, 99),
            ]);
            $writer = self::visitWriter();
            self::complete(AnalyticsVisitPublisher::start($writer));
            $reader = new AnalyticsSectionReader();
            $filter = self::visitCalendar(0, 100, 200, 300, AnalyticsPeriodFilter::THIS_HOUR);
            $without = self::visitWindow($reader, $filter, 300);
            self::assertSame([$cutoff, null, true, false], [
                $without->publication?->throughInputId, $without->publication?->coveredThroughTs,
                $without->publication?->incomplete, $without->publication?->undecided,
            ]);
            self::assertVisitPeriodTotals($without->counts, [null, [1, true], [2, true], [2, true]]);
            self::assertSame([[], null, null], [$without->visits, $without->total, $without->rowsBefore]);

            self::complete(AnalyticsVisitPublisher::start($writer, 199));
            $belowHour = self::visitWindow($reader, $filter, 300);
            self::assertSame([$cutoff, 199], [$belowHour->publication?->throughInputId, $belowHour->publication?->coveredThroughTs]);
            self::assertVisitPeriodTotals($belowHour->counts, [null, [1, true], [2, true], [2, true]]);
            self::assertSame([[], null, null], [$belowHour->visits, $belowHour->total, $belowHour->rowsBefore]);

            self::complete(AnalyticsVisitPublisher::start($writer, 200));
            $with = self::visitWindow($reader, $filter, 300);
            self::assertSame([$cutoff, 200, false], [
                $with->publication?->throughInputId, $with->publication?->coveredThroughTs, $with->publication?->incomplete,
            ]);
            self::assertVisitPeriodTotals($with->counts, [[1, true], [1, true], [2, true], [2, true]]);
            self::assertSame($with->counts->thisHour, $with->total);
            self::assertSame([['live', 100, null]], array_map(
                static fn ($visit): array => [$visit->endKind, $visit->lastPresentTs, $visit->endedTs],
                $with->visits,
            ));
            $published = new AnalyticsVisitPublicationReader()->read();
            $ends = [];
            foreach ($published->records as $records) {
                foreach ($records as $record) {
                    $ends[$record->endKind] = [$record->lastPresentTs, $record->endedTs];
                }
            }
            self::assertSame([100, null], $ends['live']);
            self::assertSame([99, 99], $ends['provisional']);
        } finally {
            Hilos::$rt = $previousRt;
            RtTruthSourceRegistry::unregisterDaemon(HilosClusterNode::RT_COLLECTION);
            RtTruthSourceRegistry::unregisterAgent(self::WRITER);
        }
    }

    public function testVisitPeriodChecksPossibleEndsAndVersionsWithoutRecords(): void
    {
        self::loadVisitFacts('uncertain', [
            AnalyticsJournalRecord::wsConnectionOpen('lost', null, -1_000, self::PAGE_OPENING),
            AnalyticsJournalRecord::wsConnectionAttach('lost', 'first', null, null, -1_000),
            AnalyticsJournalRecord::userAction(self::FIRST_ATTEMPT, 'lost', null, 'edit', null, 0),
            self::visitActor(self::FIRST_ATTEMPT, 0),
            AnalyticsJournalRecord::wsRunEnd(self::PAGE_OPENING, 60_000),
            ...self::visitTab('proven', 'other', 60_001, 70_000),
        ]);
        $writer = self::visitWriter();
        self::complete(AnalyticsVisitPublisher::start($writer));
        $reader = new AnalyticsSectionReader();
        $filter = self::visitCalendar(0, 60_000, 60_001, 100_000, AnalyticsPeriodFilter::TODAY);
        $uncertain = self::visitWindow($reader, $filter, 100_000);
        self::assertTrue($uncertain->publication?->incomplete);
        self::assertFalse($uncertain->publication?->undecided);
        self::assertVisitPeriodTotals($uncertain->counts, [[1, true], null, [2, true], [2, true]]);
        self::assertSame([60_001], array_column($uncertain->visits, 'startedTs'));
        self::assertNull($uncertain->total);
        self::assertNull($uncertain->rowsBefore);
        $noPage = self::visitWindow($reader, $filter, 100_000, pageIndex: 0);
        self::assertSame([[], null, null], [$noPage->visits, $noPage->total, $noPage->rowsBefore]);

        $weekFilter = self::visitCalendar(0, 60_000, 60_001, 100_000, AnalyticsPeriodFilter::THIS_WEEK);
        $week = self::visitWindow($reader, $weekFilter, 100_000);
        self::assertSame([60_001, -1_000], array_column($week->visits, 'startedTs'));
        self::assertSame([2, 1], array_column($week->visits, 'visitNo'));
        self::assertEquals(new AnalyticsVisitCount(2, true), $week->total);
        $lost = $week->visits[1];
        self::assertSame(['uncertain', 0, 60_000, null, true], [
            $lost->endKind, $lost->lastPresentTs, $lost->endedByTs, $lost->endedTs, $lost->incomplete,
        ]);

        self::loadVisitFacts('unplaced-return', [
            ...self::visitTab('return', 'first', 90_000, 91_000),
            AnalyticsJournalRecord::userAction(self::SECOND_ATTEMPT, 'return', null, 'save', null, 90_010),
            self::visitActor(self::SECOND_ATTEMPT, 90_010),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $version = new AnalyticsVisitPublicationReader()->read(1);
        self::assertTrue($version->snapshots[1]->undecided);
        self::assertSame([], $version->records[1]);
        $undecided = self::visitWindow(
            $reader, $filter, 100_000, AnalyticsWindowOrder::NUMBER, new AnalyticsWindowAnchor(null, 0),
        );
        self::assertSame(AnalyticsVisitPublication::READY, $undecided->publication?->state);
        self::assertTrue($undecided->publication?->incomplete);
        self::assertTrue($undecided->publication?->undecided);
        self::assertVisitPeriodTotals($undecided->counts, [null, null, null, null]);
        self::assertEquals($uncertain->visits, $undecided->visits);
        self::assertNull($undecided->total);
        self::assertNull($undecided->rowsBefore);
    }

    public function testVisitPeriodWindowsReverseBothKeysAndReadFromEitherEdge(): void
    {
        $windowSize = TableConstants::DEFAULT_WINDOW_SIZE;
        $tiedAt = 100_000;
        $latest = 200_000;
        $facts = [
            ...self::visitTab('epoch', 'epoch', 0, 0, 'Unknown browser'),
            ...self::visitTab('latest', 'latest', 0, $latest, 'Mozilla/5.0 (X11; Linux x86_64) Firefox/130.0'),
        ];
        for ($i = 0; $i < 2 * $windowSize + 1; ++$i) {
            array_push($facts, ...self::visitTab("tie-{$i}", "tie-{$i}", $tiedAt, $tiedAt));
        }
        self::loadVisitFacts('window-order', $facts);
        self::complete(AnalyticsVisitPublisher::start(self::visitWriter()));

        $reader = new AnalyticsSectionReader();
        $filter = self::visitCalendar(0, 0, $tiedAt + 1, $latest);
        $published = new AnalyticsVisitPublicationReader()->read();
        $numbersByMoment = [];
        foreach ($published->records as $records) {
            foreach ($records as $record) {
                $numbersByMoment[$record->lastPresentTs][] = $record->visitNo;
            }
        }
        $ties = $numbersByMoment[$tiedAt];
        rsort($ties, SORT_NUMERIC);
        $descending = [...$numbersByMoment[$latest], ...$ties, ...$numbersByMoment[0]];
        $size = count($descending);
        foreach ([AnalyticsWindowOrder::TIME_DESC, AnalyticsWindowOrder::TIME_ASC] as $order) {
            $expected = $order === AnalyticsWindowOrder::TIME_DESC ? $descending : array_reverse($descending);
            $anchor = null;
            for ($offset = 0; $offset < $size; $offset += $windowSize) {
                $window = self::visitWindow($reader, $filter, $latest, $order, $anchor, limit: 0);
                self::assertSame($offset, $window->rowsBefore);
                self::assertEquals(new AnalyticsVisitCount($size, true), $window->total);
                self::assertSame(array_slice($expected, $offset, $windowSize), array_column($window->visits, 'visitNo'));
                $last = $window->visits[array_key_last($window->visits)];
                $anchor = new AnalyticsWindowAnchor($last->lastPresentTs, $last->visitNo);
            }
            $after = self::visitWindow($reader, $filter, $latest, $order, $anchor);
            self::assertSame([[], $size], [$after->visits, $after->rowsBefore]);

            $anchor = null;
            for ($end = $size; $end > 0; $end -= $windowSize) {
                $offset = max(0, $end - $windowSize);
                $window = self::visitWindow($reader, $filter, $latest, $order, $anchor, TableAnchorDirection::Before);
                self::assertSame($offset, $window->rowsBefore);
                self::assertSame(array_slice($expected, $offset, $end - $offset), array_column($window->visits, 'visitNo'));
                $first = $window->visits[0];
                $anchor = new AnalyticsWindowAnchor($first->lastPresentTs, $first->visitNo);
            }
            $before = self::visitWindow($reader, $filter, $latest, $order, $anchor, TableAnchorDirection::Before);
            self::assertSame([[], 0], [$before->visits, $before->rowsBefore]);
        }

        $numbers = $descending;
        sort($numbers, SORT_NUMERIC);
        $numberAnchor = new AnalyticsWindowAnchor(null, $numbers[$windowSize]);
        $beforeNumber = self::visitWindow($reader, $filter, $latest, AnalyticsWindowOrder::NUMBER, $numberAnchor, TableAnchorDirection::Before);
        $afterNumber = self::visitWindow($reader, $filter, $latest, AnalyticsWindowOrder::NUMBER, $numberAnchor);
        self::assertSame(array_slice($numbers, 0, $windowSize), array_column($beforeNumber->visits, 'visitNo'));
        self::assertSame(array_slice($numbers, $windowSize + 1, $windowSize), array_column($afterNumber->visits, 'visitNo'));
        self::assertSame([0, $windowSize + 1], [$beforeNumber->rowsBefore, $afterNumber->rowsBefore]);

        $hour = self::visitCalendar(0, 0, $tiedAt + 1, $latest, AnalyticsPeriodFilter::THIS_HOUR);
        $fresh = self::visitWindow($reader, $hour, $latest);
        self::assertSame($numbersByMoment[$latest], array_column($fresh->visits, 'visitNo'));
        self::assertSame($fresh->counts->thisHour, $fresh->total);
        self::assertSame(0, $fresh->rowsBefore);
        $visit = $fresh->visits[0];
        self::assertSame('Firefox 130 · Linux', $visit->browser);
        self::assertEquals($reader->visit($visit->visitNo)->visit, $visit);
        $epoch = self::visitWindow($reader, $filter, $latest, direction: TableAnchorDirection::Before, limit: 1)->visits[0];
        self::assertSame([0, null], [$epoch->lastPresentTs, $epoch->browser]);

        Database::sql('DELETE FROM hilos_analytics_browser_session WHERE id = ?', [$visit->browserSessionId]);
        $withheld = self::visitWindow($reader, $hour, $latest);
        self::assertSame(AnalyticsVisitPublication::UNAVAILABLE, $withheld->publication?->state);
        self::assertSame([[], null, null, null], [$withheld->visits, $withheld->counts, $withheld->total, $withheld->rowsBefore]);
    }

    public function testVisitPeriodCountsAtTheCeilingAndChecksUncertaintyBeyondIt(): void
    {
        $hour = self::visitMoment('2026-10-26T05:00:00+00:00');
        $day = self::visitMoment('2026-10-26T00:00:00+00:00');
        $asOf = self::visitMoment('2026-10-26T05:59:59+00:00');
        $facts = [];
        for ($i = 0; $i < 500; ++$i) {
            $start = $hour + ($i % 50) * (AnalyticsPresenceCalculator::RECONNECT_WINDOW_MS + 1);
            array_push($facts, ...self::visitTab("count-{$i}", 'count-browser-' . intdiv($i, 50), $start, $start));
        }
        self::loadVisitFacts('exact-cap', $facts);
        $writer = self::visitWriter();
        self::complete(AnalyticsVisitPublisher::start($writer));
        $reader = new AnalyticsSectionReader();
        $filter = self::visitCalendar($day, $day, $hour, $asOf, AnalyticsPeriodFilter::THIS_WEEK);
        $pageSize = TableConstants::DEFAULT_WINDOW_SIZE;
        $lastPageIndex = intdiv(500, $pageSize) - 1;
        $lastPage = self::visitWindow($reader, $filter, $asOf, AnalyticsWindowOrder::NUMBER, pageIndex: $lastPageIndex);
        self::assertVisitPeriodTotals($lastPage->counts, array_fill(0, 4, [500, true]));
        self::assertSame($lastPage->counts->thisWeek, $lastPage->total);
        self::assertSame(500 - $pageSize, $lastPage->rowsBefore);
        self::assertSame(range(500 - $pageSize + 1, 500), array_column($lastPage->visits, 'visitNo'));
        $farPage = self::visitWindow($reader, $filter, $asOf, pageIndex: PHP_INT_MAX);
        self::assertSame([[], 500], [$farPage->visits, $farPage->rowsBefore]);
        $bounded = self::visitWindow($reader, $filter, $asOf, limit: PHP_INT_MAX);
        self::assertCount(AnalyticsSectionReader::MAX_PAGE_ROWS, $bounded->visits);

        self::loadVisitFacts('over-cap', self::visitTab('extra', 'extra', $hour, $hour));
        $overflow = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $overflow->step());
        $duringBuild = self::visitWindow($reader, $filter, $asOf);
        self::assertSame(AnalyticsVisitPublisher::BUILDING, $duringBuild->publication?->phase);
        self::assertVisitPeriodTotals($duringBuild->counts, array_fill(0, 4, [500, true]));
        self::complete($overflow);
        $overCap = self::visitWindow($reader, $filter, $asOf);
        self::assertVisitPeriodTotals($overCap->counts, array_fill(0, 4, [500, false]));
        self::assertSame($overCap->counts->thisWeek, $overCap->total);
        self::assertNull($overCap->rowsBefore);
        $noPage = self::visitWindow($reader, $filter, $asOf, pageIndex: 0);
        self::assertSame([[], null], [$noPage->visits, $noPage->rowsBefore]);
        $pastCap = self::visitWindow($reader, $filter, $asOf, AnalyticsWindowOrder::NUMBER, new AnalyticsWindowAnchor(null, 500));
        self::assertSame([501], array_column($pastCap->visits, 'visitNo'));
        self::assertNull($pastCap->rowsBefore);

        self::loadVisitFacts('uncertain-after-cap', [
            AnalyticsJournalRecord::wsConnectionOpen('lost', null, $hour - 1, self::PAGE_OPENING),
            AnalyticsJournalRecord::wsConnectionAttach('lost', 'uncertain', null, null, $hour - 1),
            AnalyticsJournalRecord::wsRunEnd(self::PAGE_OPENING, $hour),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $uncertain = self::visitWindow($reader, $filter, $asOf);
        self::assertTrue($uncertain->publication?->incomplete);
        self::assertVisitPeriodTotals($uncertain->counts, [null, [500, false], [500, false], [500, false]]);
    }

    public function testVisitPeriodWithholdsPendingTransfersAndPropagatesReadFailures(): void
    {
        self::loadVisitFacts('first', self::visitTab('tab', 'first', 0, 100));
        $writer = self::visitWriter();
        self::complete(AnalyticsVisitPublisher::start($writer));
        $reader = new AnalyticsSectionReader();
        $filter = self::visitCalendar(0, 0, 0, 300);

        $this->session('target', null, 0, 0);
        self::loadVisitFacts('transfer', [AnalyticsJournalRecord::browserSessionRename('first', 'target', 200)]);
        $blocked = self::visitWindow($reader, $filter, 300);
        self::assertSame(AnalyticsVisitPublication::UNAVAILABLE, $blocked->publication?->state);
        self::assertNull($blocked->counts);
        self::assertSame([[], null, null], [$blocked->visits, $blocked->total, $blocked->rowsBefore]);
        $transfer = AnalyticsVisitPublisher::start($writer);
        do {
            $step = $transfer->step();
        } while ($step === AnalyticsVisitStep::More);
        self::assertSame(AnalyticsVisitStep::Published, $step);
        $accepted = self::visitWindow($reader, $filter, 300);
        self::assertVisitPeriodTotals($accepted->counts, array_fill(0, 4, [1, true]));
        self::complete($transfer, false);

        Database::sql('RENAME TABLE hilos_analytics_visit_record TO test_hidden_analytics_visit_record');
        try {
            $this->expectException(DatabaseRuntimeException::class);
            self::visitWindow($reader, $filter, 300);
        } finally {
            Database::sql('RENAME TABLE test_hidden_analytics_visit_record TO hilos_analytics_visit_record');
        }
    }

    public function testVisitEventsProjectPublishedKindsAndDistinguishEmptyAbsentAndWithheld(): void
    {
        $reader = new AnalyticsSectionReader();
        $waiting = self::visitEvents($reader, 1);
        self::assertSame(AnalyticsVisitPublication::WAITING, $waiting->publication->state);
        self::assertSame([null, [], null, null], [$waiting->visit, $waiting->events, $waiting->total, $waiting->rowsBefore]);

        self::loadVisitFacts('event-kinds', [
            ...self::visitTab('tab', 'shared', 0, 70, 'Linux Firefox/130.0'),
            AnalyticsJournalRecord::pageSessionOpen(
                self::PAGE, 'tab', 'home', null, 10, new AnalyticsPageView(self::PAGE_OPENING, AnalyticsPageViewKind::Open, 0),
            ),
            AnalyticsJournalRecord::userAction(self::FIRST_ATTEMPT, 'tab', self::PAGE, 'refused', ['value' => 'example'], 10),
            self::visitActor(self::FIRST_ATTEMPT, 10, AnalyticsActionActorKind::Guest),
            AnalyticsJournalRecord::pageSessionUpdate(
                self::PAGE, ['p' => 1], 15, new AnalyticsPageView(self::PAGE_OPENING, AnalyticsPageViewKind::Change, 1),
            ),
            AnalyticsJournalRecord::userAction(self::SECOND_ATTEMPT, 'tab', null, 'edit', null, 17),
            self::visitActor(self::SECOND_ATTEMPT, 17, AnalyticsActionActorKind::Guest),
            self::visitBoundary(AnalyticsPersonEvent::SIGN_IN, 20),
            self::visitBoundary(AnalyticsPersonEvent::TAKEOVER_START, 40, self::TARGET),
            self::visitBoundary(AnalyticsPersonEvent::TAKEOVER_STOP, 70, self::TARGET),
            self::visitBoundary(AnalyticsPersonEvent::SIGN_OUT, 71, self::TARGET),
            ...self::visitTab('quiet', 'shared', 180_000, 180_000),
        ]);
        self::complete(AnalyticsVisitPublisher::start(self::visitWriter()));

        $guest = self::visitEvents($reader, 1);
        self::assertEquals($reader->visit(1)->visit, $guest->visit);
        self::assertSame([2, 2, 'Firefox 130 · Linux'], [$guest->visit?->viewCount, $guest->visit?->actionCount, $guest->visit?->browser]);
        self::assertEquals(new AnalyticsVisitCount(4, true), $guest->total);
        self::assertSame(0, $guest->rowsBefore);
        self::assertSame([
            ['position' => 1, 'createdTs' => 10, 'kind' => 'page_open', 'pageName' => 'home', 'actionName' => null],
            ['position' => 2, 'createdTs' => 10, 'kind' => 'action', 'pageName' => 'home', 'actionName' => 'refused'],
            ['position' => 3, 'createdTs' => 15, 'kind' => 'page_update', 'pageName' => 'home', 'actionName' => null],
            ['position' => 4, 'createdTs' => 17, 'kind' => 'action', 'pageName' => null, 'actionName' => 'edit'],
        ], array_map(get_object_vars(...), $guest->events));
        $account = self::visitEvents($reader, 2);
        self::assertSame(['sign_in'], array_column($account->events, 'kind'));
        $takeover = self::visitEvents($reader, 3);
        self::assertSame(['takeover_start', 'takeover_stop', 'sign_out'], array_column($takeover->events, 'kind'));
        self::assertSame([1, 2, 3], array_column($takeover->events, 'position'));
        $quiet = self::visitEvents($reader, 4, pageIndex: 0);
        self::assertNotNull($quiet->visit);
        self::assertSame($guest->visit->browserSessionId, $quiet->visit->browserSessionId);
        self::assertEquals(new AnalyticsVisitCount(0, true), $quiet->total);
        self::assertSame([[], 0], [$quiet->events, $quiet->rowsBefore]);

        $absent = self::visitEvents($reader, 999);
        self::assertSame(AnalyticsVisitPublication::READY, $absent->publication->state);
        self::assertSame([null, [], null, null], [$absent->visit, $absent->events, $absent->total, $absent->rowsBefore]);

        $this->session('target', null, 0, 0);
        self::loadVisitFacts('event-transfer', [AnalyticsJournalRecord::browserSessionRename('shared', 'target', 190_000)]);
        foreach ([1, 999] as $number) {
            $withheld = self::visitEvents($reader, $number);
            self::assertSame(AnalyticsVisitPublication::UNAVAILABLE, $withheld->publication->state);
            self::assertSame([null, [], null, null], [$withheld->visit, $withheld->events, $withheld->total, $withheld->rowsBefore]);
        }
    }

    public function testVisitEventWindowsReverseSourceTiesAcrossEdgesAndPageBoundaries(): void
    {
        $windowSize = TableConstants::DEFAULT_WINDOW_SIZE;
        $size = 2 * $windowSize + 2;
        $tiedAt = 10;
        $facts = [
            ...self::visitTab('tab', 'browser', 0, 100),
            AnalyticsJournalRecord::pageSessionOpen(
                self::PAGE, 'tab', 'home', null, 0, new AnalyticsPageView(self::PAGE_OPENING, AnalyticsPageViewKind::Open, 0),
            ),
        ];
        for ($view = 1; $view < $size; ++$view) {
            $facts[] = AnalyticsJournalRecord::pageSessionUpdate(
                self::PAGE, ['p' => $view], $view === $size - 1 ? 20 : $tiedAt,
                new AnalyticsPageView(self::PAGE_OPENING, AnalyticsPageViewKind::Change, $view),
            );
        }
        self::loadVisitFacts('event-windows', $facts);
        self::complete(AnalyticsVisitPublisher::start(self::visitWriter()));

        $reader = new AnalyticsSectionReader();
        $first = self::visitEvents($reader, 1, limit: 0);
        self::assertSame([0, ...array_fill(0, $windowSize - 1, $tiedAt)], array_column($first->events, 'createdTs'));
        $ascending = range(1, $size);
        foreach ([AnalyticsWindowOrder::TIME_ASC, AnalyticsWindowOrder::TIME_DESC, AnalyticsWindowOrder::NUMBER] as $order) {
            $expected = $order === AnalyticsWindowOrder::TIME_DESC ? array_reverse($ascending) : $ascending;
            foreach ([TableAnchorDirection::After, TableAnchorDirection::Before] as $direction) {
                $anchor = null;
                for ($done = 0; $done < $size; $done += $windowSize) {
                    $take = min($windowSize, $size - $done);
                    $offset = $direction === TableAnchorDirection::After ? $done : $size - $done - $take;
                    $window = self::visitEvents($reader, 1, $order, $anchor, $direction);
                    self::assertEquals(new AnalyticsVisitCount($size, true), $window->total);
                    self::assertSame($offset, $window->rowsBefore);
                    self::assertSame(array_slice($expected, $offset, $take), array_column($window->events, 'position'));
                    $edge = $direction === TableAnchorDirection::After ? $window->events[$take - 1] : $window->events[0];
                    $anchor = new AnalyticsWindowAnchor($order === AnalyticsWindowOrder::NUMBER ? null : $edge->createdTs, $edge->position);
                }
                $end = self::visitEvents($reader, 1, $order, $anchor, $direction);
                self::assertSame([[], $direction === TableAnchorDirection::After ? $size : 0], [$end->events, $end->rowsBefore]);
            }
        }

        $second = self::visitEvents($reader, 1, anchor: new AnalyticsWindowAnchor($tiedAt, $windowSize));
        self::assertSame($tiedAt, $second->events[0]->createdTs);
        self::assertSame($windowSize + 1, $second->events[0]->position);
        $back = self::visitEvents($reader, 1, anchor: new AnalyticsWindowAnchor($tiedAt, $windowSize + 1), direction: TableAnchorDirection::Before);
        self::assertEquals($first, $back);

        $tailPage = self::visitEvents($reader, 1, AnalyticsWindowOrder::TIME_DESC, pageIndex: 2);
        self::assertSame([[2, 1], 2 * $windowSize], [array_column($tailPage->events, 'position'), $tailPage->rowsBefore]);
        $firstPage = self::visitEvents($reader, 1, pageIndex: -1);
        self::assertEquals($first, $firstPage);

        foreach ([[new AnalyticsWindowAnchor(null, 1), null], [new AnalyticsWindowAnchor(0, 1), 0]] as [$anchor, $pageIndex]) {
            try {
                self::visitEvents($reader, 1, anchor: $anchor, pageIndex: $pageIndex);
                self::fail('Time windows require a complete anchor and numbered pages require an edge.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame(
                    $pageIndex === null ? 'Analytics time anchor requires a source moment' : 'Analytics numbered page requires an edge',
                    $exception->getMessage(),
                );
            }
        }
    }

    public function testVisitEventCountCapsAndTheNextRequestReadsTheCurrentVersion(): void
    {
        $facts = [
            ...self::visitTab('early', 'first', 0, 100_001),
            ...self::visitTab('late', 'first', 160_001, 220_000),
            ...self::visitTab('neighbor', 'independent', 0, 50),
        ];
        for ($i = 1; $i <= 500; ++$i) {
            $key = sprintf('%032x', $i);
            array_push(
                $facts,
                AnalyticsJournalRecord::userAction($key, 'early', null, "action-{$i}", null, $i),
                self::visitActor($key, $i),
            );
        }
        self::loadVisitFacts('five-hundred-events', $facts);
        $writer = self::visitWriter();
        self::complete(AnalyticsVisitPublisher::start($writer));
        $reader = new AnalyticsSectionReader();
        $windowSize = TableConstants::DEFAULT_WINDOW_SIZE;
        $page = self::visitEvents($reader, 1, AnalyticsWindowOrder::NUMBER, pageIndex: intdiv(500, $windowSize) - 1);
        self::assertEquals(new AnalyticsVisitCount(500, true), $page->total);
        self::assertSame(500 - $windowSize, $page->rowsBefore);
        self::assertSame(range(500 - $windowSize + 1, 500), array_column($page->events, 'position'));
        $farPage = self::visitEvents($reader, 1, pageIndex: PHP_INT_MAX);
        self::assertSame([[], 500], [$farPage->events, $farPage->rowsBefore]);
        self::assertCount(AnalyticsSectionReader::MAX_PAGE_ROWS, self::visitEvents($reader, 1, limit: PHP_INT_MAX)->events);

        self::loadVisitFacts('later-event', [
            AnalyticsJournalRecord::userAction(self::FIRST_ATTEMPT, 'late', null, 'save', null, 170_000),
            self::visitActor(self::FIRST_ATTEMPT, 170_000),
        ]);
        $next = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $next->step());
        $during = self::visitEvents($reader, 1, direction: TableAnchorDirection::Before, limit: 1);
        self::assertEquals(new AnalyticsVisitCount(500, true), $during->total);
        self::assertSame(['action-500'], array_column($during->events, 'actionName'));
        self::complete($next);
        $pastCap = self::visitEvents($reader, 1, AnalyticsWindowOrder::NUMBER, new AnalyticsWindowAnchor(null, 500));
        self::assertEquals(new AnalyticsVisitCount(500, false), $pastCap->total);
        self::assertSame(501, $pastCap->visit?->actionCount);
        self::assertSame([501], array_column($pastCap->events, 'position'));
        self::assertSame(['save'], array_column($pastCap->events, 'actionName'));
        self::assertNull($pastCap->rowsBefore);
        $noPage = self::visitEvents($reader, 1, pageIndex: 0);
        self::assertEquals($pastCap->total, $noPage->total);
        self::assertSame([[], null], [$noPage->events, $noPage->rowsBefore]);

        self::loadVisitFacts('event-history-split', [AnalyticsJournalRecord::wsConnectionClose('early', 100_000)]);
        $split = AnalyticsVisitPublisher::start($writer);
        do {
            $step = $split->step();
        } while ($step === AnalyticsVisitStep::More);
        self::assertSame(AnalyticsVisitStep::Published, $step);
        self::assertNotNull(Database::sql('SELECT id FROM hilos_analytics_visit_record WHERE visit_no = 1')->row());
        $retired = self::visitEvents($reader, 1);
        self::assertSame(AnalyticsVisitPublication::READY, $retired->publication->state);
        self::assertSame([null, [], null, null], [$retired->visit, $retired->events, $retired->total, $retired->rowsBefore]);
        $neighbor = self::visitEvents($reader, 2);
        self::assertEquals(new AnalyticsVisitCount(0, true), $neighbor->total);
        $early = self::visitEvents($reader, 3, direction: TableAnchorDirection::Before, limit: 1);
        self::assertEquals(new AnalyticsVisitCount(500, true), $early->total);
        self::assertSame(['action-500'], array_column($early->events, 'actionName'));
        $late = self::visitEvents($reader, 4);
        self::assertEquals(new AnalyticsVisitCount(1, true), $late->total);
        self::assertSame([1], array_column($late->events, 'position'));
        self::assertSame(['save'], array_column($late->events, 'actionName'));
        self::complete($split, false);

        Database::sql('RENAME TABLE hilos_analytics_visit_event TO test_hidden_analytics_visit_event');
        try {
            $this->expectException(DatabaseRuntimeException::class);
            self::visitEvents($reader, 4);
        } finally {
            Database::sql('RENAME TABLE test_hidden_analytics_visit_event TO hilos_analytics_visit_event');
        }
    }

    public function testOverviewCountsClosedIntervalIntersectionsIncludingGuestsExactlyOnce(): void
    {
        $shared = $this->session('all-periods', null, 50, 450);
        $first = $this->connection('one', $shared);
        $second = $this->connection('two', $shared);
        $this->action($first, 350, 'first-action', null);
        $this->action($second, 350, 'second-action', null);
        $this->session('ends-at-week', 7, 50, 100);
        $this->session('ends-at-day', null, 150, 200);
        $this->session('ends-at-hour', 8, 250, 300);
        $this->session('starts-at-asof', null, 400, 500);
        $this->session('ends-at-asof', null, 350, 400);
        $this->session('before-week', 7, 50, 99);
        $this->session('after-asof', null, 401, 500);
        $this->session('starts-at-week', null, 100, 199);
        $this->session('starts-at-day', 8, 200, 299);
        $this->session('starts-at-hour', null, 300, 399);

        $snapshot = new AnalyticsSectionReader()->overviewSnapshot('US/Eastern', 100, 200, 300, 400);
        self::assertSame('US/Eastern', $snapshot->timeZone);
        self::assertSame(100, $snapshot->weekStartTs);
        self::assertSame(200, $snapshot->dayStartTs);
        self::assertSame(300, $snapshot->hourStartTs);
        self::assertSame(400, $snapshot->asOfTs);
        self::assertSame(9, $snapshot->visitorsThisWeek);
        self::assertSame(7, $snapshot->visitorsToday);
        self::assertSame(5, $snapshot->visitorsThisHour);
        self::assertSame([
            'timeZone' => 'US/Eastern', 'weekStartTs' => 100, 'dayStartTs' => 200, 'hourStartTs' => 300, 'asOfTs' => 400,
            'visitorsThisWeek' => 9, 'visitorsToday' => 7, 'visitorsThisHour' => 5,
        ], $snapshot->toArray());
    }

    public function testOverviewPageBuildsTheCompleteSnapshotWithTheServerUpperBound(): void
    {
        $this->session('page-session', null, 100, 300);
        $page = new class ($this->createStub(PageAgentInterface::class)) extends AbstractHilosAnalyticsPage {
            /**
             * @param PageRouteParams $params Captured reader context
             * @return PagePayload Actual production payload built against the integration database
             */
            public function payload(PageRouteParams $params): PagePayload
            {
                return parent::buildPagePayload('test', $params);
            }
        };
        $before = TimeHelper::nowMs();
        $snapshot = $page->payload(new PageRouteParams([
            'timeZone' => 'UTC', 'weekStartTs' => '100', 'dayStartTs' => '200', 'hourStartTs' => '300',
        ]))->data['analyticsOverview'];
        $after = TimeHelper::nowMs();
        self::assertGreaterThanOrEqual($before, $snapshot['asOfTs']);
        self::assertLessThanOrEqual($after, $snapshot['asOfTs']);
        self::assertSame([
            'timeZone' => 'UTC', 'weekStartTs' => 100, 'dayStartTs' => 200, 'hourStartTs' => 300,
            'asOfTs' => $snapshot['asOfTs'], 'visitorsThisWeek' => 1, 'visitorsToday' => 1, 'visitorsThisHour' => 1,
        ], $snapshot);
    }

    public function testOverviewReturnsZeroForEmptyAndIndividuallyEmptyPeriods(): void
    {
        $reader = new AnalyticsSectionReader();
        self::assertSame([
            'timeZone' => 'UTC', 'weekStartTs' => 100, 'dayStartTs' => 200, 'hourStartTs' => 300, 'asOfTs' => 400,
            'visitorsThisWeek' => 0, 'visitorsToday' => 0, 'visitorsThisHour' => 0,
        ], $reader->overviewSnapshot('UTC', 100, 200, 300, 400)->toArray());
        $this->session('week-only', null, 100, 199);
        self::assertSame(1, $reader->overviewSnapshot('UTC', 100, 200, 300, 400)->visitorsThisWeek);
        self::assertSame(0, $reader->overviewSnapshot('UTC', 100, 200, 300, 400)->visitorsToday);
        $this->session('day-only', null, 200, 299);
        $snapshot = $reader->overviewSnapshot('UTC', 100, 200, 300, 400);
        self::assertSame(2, $snapshot->visitorsThisWeek);
        self::assertSame(1, $snapshot->visitorsToday);
        self::assertSame(0, $snapshot->visitorsThisHour);
    }

    public function testOverviewSqlFailureDoesNotBecomeZeroAttendance(): void
    {
        Database::sql('SET FOREIGN_KEY_CHECKS = 0');
        Database::sql('DROP TABLE `hilos_analytics_browser_session`');
        Database::sql('SET FOREIGN_KEY_CHECKS = 1');
        $this->expectException(DatabaseException::class);
        new AnalyticsSectionReader()->overviewSnapshot('UTC', 100, 200, 300, 400);
    }

    /** @throws HilosException When a fixture or section query fails */
    public function testActionsAreBoundedOrderedAndContainOnlyPublicFields(): void
    {
        $firstSession = $this->session('first', 7, 100, 200);
        $secondSession = $this->session('second', 8, 100, 200);
        $firstConnection = $this->connection('first', $firstSession);
        $secondConnection = $this->connection('second', $secondSession);
        $unattachedConnection = $this->connection('unattached', null);
        $pageSession = $this->pageSession($firstConnection, 'settings');
        $later = $this->action($firstConnection, 210, 'later', null);
        $earlier = $this->action($firstConnection, 190, 'earlier', $pageSession, true);
        $tied = $this->action($firstConnection, 190, 'tied', null);
        $this->action($secondConnection, 180, 'other_session', null);
        $this->action($unattachedConnection, 170, 'unattached', null);

        $reader = new AnalyticsSectionReader();
        $first = $reader->actionWindow($firstSession, AnalyticsWindowOrder::TIME_ASC, null, TableAnchorDirection::After, 1);
        self::assertSame([$earlier], array_map(static fn(AnalyticsSectionAction $action): int => $action->id, $first));
        self::assertSame('settings', $first[0]->pageName);
        self::assertSame('earlier', $first[0]->actionName);
        self::assertSame(['id', 'createdTs', 'pageName', 'actionName'], array_keys(get_object_vars($first[0])));
        self::assertStringNotContainsString('private payload', json_encode($first[0], JSON_THROW_ON_ERROR));

        foreach ([
            [AnalyticsWindowOrder::TIME_ASC, [$earlier, $tied, $later]],
            [AnalyticsWindowOrder::TIME_DESC, [$later, $tied, $earlier]],
            [AnalyticsWindowOrder::NUMBER, [$later, $earlier, $tied]],
        ] as [$order, $ids]) {
            $this->assertWindows(
                fn(?AnalyticsWindowAnchor $anchor, TableAnchorDirection $direction, int $limit, int $skip): array =>
                    $reader->actionWindow($firstSession, $order, $anchor, $direction, $limit, $skip),
                fn(AnalyticsWindowAnchor $anchor, int $ceiling): int =>
                    $reader->actionCountBefore($firstSession, $order, $anchor, $ceiling),
                $order,
                $ids,
                'createdTs',
            );
        }
        self::assertSame(3, $reader->actionCount($firstSession));
        self::assertSame(2, $reader->actionCount($firstSession, 1));
        self::assertSame(1, $reader->actionCount($firstSession, 0));
        self::assertSame(0, $reader->actionCount(999999));
    }

    /** @throws HilosException When a fixture or section query fails */
    public function testActionWindowPreservesNegativeZeroAndPost2038MomentsInOrderWithAnchor(): void
    {
        $sessionId = $this->session('wide_moments', 7, -2000, 4102444800123);
        $conn = $this->connection('wide_conn', $sessionId);
        $actNeg = $this->action($conn, -1500, 'action_neg', null);
        $actZero = $this->action($conn, 0, 'action_zero', null);
        $actPost = $this->action($conn, 4102444800123, 'action_post', null);

        $reader = new AnalyticsSectionReader();

        // TIME_ASC: -1500, 0, 4102444800123
        $asc1 = $reader->actionWindow($sessionId, AnalyticsWindowOrder::TIME_ASC, null, TableAnchorDirection::After, 1);
        self::assertCount(1, $asc1);
        self::assertSame($actNeg, $asc1[0]->id);
        self::assertSame(-1500, $asc1[0]->createdTs);

        $anchor1 = new AnalyticsWindowAnchor($asc1[0]->createdTs, $asc1[0]->id);
        $asc2 = $reader->actionWindow($sessionId, AnalyticsWindowOrder::TIME_ASC, $anchor1, TableAnchorDirection::After, 1);
        self::assertCount(1, $asc2);
        self::assertSame($actZero, $asc2[0]->id);
        self::assertSame(0, $asc2[0]->createdTs);

        $anchor2 = new AnalyticsWindowAnchor($asc2[0]->createdTs, $asc2[0]->id);
        $asc3 = $reader->actionWindow($sessionId, AnalyticsWindowOrder::TIME_ASC, $anchor2, TableAnchorDirection::After, 1);
        self::assertCount(1, $asc3);
        self::assertSame($actPost, $asc3[0]->id);
        self::assertSame(4102444800123, $asc3[0]->createdTs);

        // TIME_DESC: 4102444800123, 0, -1500
        $desc1 = $reader->actionWindow($sessionId, AnalyticsWindowOrder::TIME_DESC, null, TableAnchorDirection::After, 1);
        self::assertCount(1, $desc1);
        self::assertSame($actPost, $desc1[0]->id);
        self::assertSame(4102444800123, $desc1[0]->createdTs);

        $anchorDesc = new AnalyticsWindowAnchor($desc1[0]->createdTs, $desc1[0]->id);
        $desc2 = $reader->actionWindow($sessionId, AnalyticsWindowOrder::TIME_DESC, $anchorDesc, TableAnchorDirection::After, 1);
        self::assertCount(1, $desc2);
        self::assertSame($actZero, $desc2[0]->id);
        self::assertSame(0, $desc2[0]->createdTs);

        $anchorDesc2 = new AnalyticsWindowAnchor($desc2[0]->createdTs, $desc2[0]->id);
        $desc3 = $reader->actionWindow($sessionId, AnalyticsWindowOrder::TIME_DESC, $anchorDesc2, TableAnchorDirection::After, 1);
        self::assertCount(1, $desc3);
        self::assertSame($actNeg, $desc3[0]->id);
        self::assertSame(-1500, $desc3[0]->createdTs);
    }

    /** @throws HilosException When a fixture or section query fails */
    public function testSessionSummariesUseLastIdentityAndOnlyAttachedActionCounts(): void
    {
        Database::sql('INSERT INTO `hilos_user` (`id`, `name`) VALUES (7, ?)', ['Current name']);
        $new = $this->session('new', 7, 120, 400);
        $old = $this->session('old', 7, 100, 300, 'Windows NT 10.0 Chrome/128.0 Safari/537.36 Edg/129.0');
        $tied = $this->session('tied', 7, 110, 300);
        $other = $this->session('other', 8, 130, 500);
        $guest = $this->session('guest', null, 140, 600);
        $masked = $this->session('masked', null, 150, 700);
        Database::sql(
            'UPDATE `hilos_analytics_browser_session` SET `user_identity_type` = ?, `user_identity_value` = ? WHERE `id` = ?',
            ['email', 'private@example.test', $guest],
        );
        Database::sql(
            'UPDATE `hilos_analytics_browser_session` SET `user_identity_type` = ?, `user_identity_value` = ? WHERE `id` = ?',
            ['user_id', 'hashed-identity-value', $masked],
        );
        $this->action($this->connection('old', $old), 101, 'old_action', null);
        $this->action($this->connection('old2', $old), 102, 'old_action2', null);
        $this->action($this->connection('other', $other), 103, 'other_action', null);
        $this->action($this->connection('unattached', null), 104, 'not_attached', null);

        $reader = new AnalyticsSectionReader();
        $summary = $reader->browserSession($old);
        self::assertNotNull($summary);
        self::assertSame(7, $summary->lastSignedInUserId);
        self::assertSame('Current name', $summary->lastSignedInUserLabel);
        self::assertSame('Edge 129 · Windows', $summary->browser);
        self::assertSame(2, $summary->actionCount);
        self::assertSame(['id', 'firstSeenTs', 'lastSeenTs', 'browser',
            'lastSignedInUserId', 'lastSignedInUserLabel', 'actionCount'], array_keys(get_object_vars($summary)));
        self::assertNull($reader->browserSession(999999));
        self::assertNull($reader->browserSession($guest)?->lastSignedInUserLabel);
        self::assertNull($reader->browserSession($guest)?->lastSignedInUserId);
        self::assertNull($reader->browserSession($masked)?->lastSignedInUserId);
        self::assertNull($reader->browserSession($masked)?->lastSignedInUserLabel);

        self::assertNull($reader->browserSession($tied)?->browser);
        foreach ([
            [AnalyticsWindowOrder::TIME_ASC, [$old, $tied, $new]],
            [AnalyticsWindowOrder::TIME_DESC, [$new, $tied, $old]],
            [AnalyticsWindowOrder::NUMBER, [$new, $old, $tied]],
        ] as [$order, $ids]) {
            $this->assertWindows(
                fn(?AnalyticsWindowAnchor $anchor, TableAnchorDirection $direction, int $limit, int $skip): array =>
                    $reader->browserSessionWindow(7, $order, $anchor, $direction, $limit, $skip),
                fn(AnalyticsWindowAnchor $anchor, int $ceiling): int =>
                    $reader->browserSessionCountBefore(7, $order, $anchor, $ceiling),
                $order,
                $ids,
                'lastSeenTs',
            );
        }
        $window = $reader->browserSessionWindow(7, AnalyticsWindowOrder::TIME_DESC, null, TableAnchorDirection::After, 50);
        self::assertSame([0, 0, 2], array_map(static fn($session): int => $session->actionCount, $window));
        self::assertSame(['Current name', 'Current name', 'Current name'],
            array_map(static fn($session): ?string => $session->lastSignedInUserLabel, $window));
        self::assertSame([], $reader->browserSessionWindow(999, AnalyticsWindowOrder::TIME_DESC, null, TableAnchorDirection::After, 50));
        self::assertSame(3, $reader->browserSessionCount(7));
        self::assertSame(2, $reader->browserSessionCount(7, 1));
        self::assertSame(1, $reader->browserSessionCount(7, 0));
        self::assertSame(0, $reader->browserSessionCount(999));
    }

    /** @throws HilosException When a fixture or section query fails */
    public function testRequestedWindowsCannotExceedTheServerCap(): void
    {
        $sessionId = $this->session('capped', 7, 100, 200);
        $connectionId = $this->connection('capped', $sessionId);
        for ($index = 0; $index <= AnalyticsSectionReader::MAX_PAGE_ROWS; $index++) {
            $this->action($connectionId, 100 + $index, 'action_' . $index, null);
            $this->session('session_' . $index, 8, 100, 100 + $index);
        }

        $reader = new AnalyticsSectionReader();
        $first = $reader->actionWindow($sessionId, AnalyticsWindowOrder::TIME_ASC, null, TableAnchorDirection::After, 500);
        self::assertCount(AnalyticsSectionReader::MAX_PAGE_ROWS, $first);
        self::assertCount(1, $reader->actionWindow($sessionId, AnalyticsWindowOrder::TIME_ASC,
            new AnalyticsWindowAnchor($first[49]->createdTs, $first[49]->id), TableAnchorDirection::After, 500));
        $sessions = $reader->browserSessionWindow(8, AnalyticsWindowOrder::TIME_DESC, null, TableAnchorDirection::After, 500);
        self::assertCount(AnalyticsSectionReader::MAX_PAGE_ROWS, $sessions);
        self::assertCount(1, $reader->browserSessionWindow(8, AnalyticsWindowOrder::TIME_DESC,
            new AnalyticsWindowAnchor($sessions[49]->lastSeenTs, $sessions[49]->id), TableAnchorDirection::After, 500));
    }

    /** @throws HilosException When a fixture or section query fails */
    public function testDeletedAndMergedSessionsNeverRecoverAnOldNameOrRow(): void
    {
        Database::sql('INSERT INTO `hilos_user` (`id`, `name`) VALUES (7, ?)', ['Name before erasure']);
        $vanished = $this->session('vanished', 7, 100, 200);
        $survivor = $this->session('survivor', 7, 150, 250);
        $reader = new AnalyticsSectionReader();
        self::assertSame('Name before erasure', $reader->browserSession($survivor)?->lastSignedInUserLabel);

        Database::sql('UPDATE `hilos_user` SET `name` = ? WHERE `id` = 7', ['Renamed user']);
        self::assertSame('Renamed user', $reader->browserSession($survivor)?->lastSignedInUserLabel);

        Database::sql('DELETE FROM `hilos_user` WHERE `id` = 7');
        self::assertSame('Deleted user #7', $reader->browserSession($survivor)?->lastSignedInUserLabel);
        self::assertSame('Deleted user #7',
            $reader->browserSessionWindow(7, AnalyticsWindowOrder::TIME_DESC, null, TableAnchorDirection::After, 50)[0]->lastSignedInUserLabel);

        (new AnalyticsStore())->renameBrowserSession('vanished', 'survivor', 260);
        self::assertNull($reader->browserSession($vanished));
        self::assertSame([], $reader->actionWindow($survivor, AnalyticsWindowOrder::TIME_ASC, null, TableAnchorDirection::After, 50));
        self::assertSame(0, $reader->browserSession($survivor)?->actionCount);
    }

    /** @throws HilosException When a fixture or query fails */
    public function testSqlFailureIsNotAnEmptyWindow(): void
    {
        Database::sql('SET FOREIGN_KEY_CHECKS = 0');
        Database::sql('DROP TABLE `hilos_analytics_user_action`');
        Database::sql('SET FOREIGN_KEY_CHECKS = 1');

        $this->expectException(DatabaseException::class);
        (new AnalyticsSectionReader())->actionWindow(1, AnalyticsWindowOrder::TIME_ASC, null, TableAnchorDirection::After, 50);
    }

    /** @throws HilosException When a fixture or bounded count query fails */
    public function testCountsStopAtTheGlobalCeilingEvenWhenALargerOneIsRequested(): void
    {
        $session = $this->session('counted', 7, 100, 200);
        $connection = $this->connection('counted', $session);
        for ($index = 0; $index < TableConstants::COUNT_CEILING + 2; $index++) {
            $this->action($connection, 100, 'count_' . $index, null);
            $this->session('count_' . $index, 8, 100, 100);
        }
        $reader = new AnalyticsSectionReader();
        self::assertSame(TableConstants::COUNT_CEILING + 1, $reader->actionCount($session));
        self::assertSame(TableConstants::COUNT_CEILING + 1, $reader->actionCount($session, TableConstants::COUNT_CEILING + 100));
        self::assertSame(TableConstants::COUNT_CEILING + 1, $reader->browserSessionCount(8));
        self::assertSame(TableConstants::COUNT_CEILING + 1, $reader->browserSessionCount(8, TableConstants::COUNT_CEILING + 100));
        $pastEnd = new AnalyticsWindowAnchor(1000, PHP_INT_MAX);
        self::assertSame(TableConstants::COUNT_CEILING + 1,
            $reader->actionCountBefore($session, AnalyticsWindowOrder::TIME_ASC, $pastEnd));
        self::assertSame(TableConstants::COUNT_CEILING + 1,
            $reader->browserSessionCountBefore(8, AnalyticsWindowOrder::NUMBER, $pastEnd));
        $overview = $reader->overviewSnapshot('UTC', 0, 0, 0, 1000);
        self::assertSame(TableConstants::COUNT_CEILING + 3, $overview->visitorsThisWeek);
        self::assertSame(TableConstants::COUNT_CEILING + 3, $overview->visitorsToday);
        self::assertSame(TableConstants::COUNT_CEILING + 3, $overview->visitorsThisHour);
    }

    /** @throws HilosException When a valid empty window query fails */
    public function testInvalidAnchorsAndSkipsAreRefused(): void
    {
        $reader = new AnalyticsSectionReader();
        foreach (['actionWindow', 'browserSessionWindow'] as $method) {
            foreach (AnalyticsWindowOrder::cases() as $order) {
                foreach ([-1, 1] as $skip) {
                    try {
                        $reader->$method(1, $order, new AnalyticsWindowAnchor(100, 1), TableAnchorDirection::After, 50, $skip);
                        self::fail('An anchor cannot accompany a skip');
                    } catch (InvalidArgumentException $exception) {
                        self::assertStringContainsString('skip', $exception->getMessage());
                    }
                }
            }
            foreach ([AnalyticsWindowOrder::TIME_ASC, AnalyticsWindowOrder::TIME_DESC] as $order) {
                try {
                    $reader->$method(1, $order, new AnalyticsWindowAnchor(null, 1), TableAnchorDirection::After, 50);
                    self::fail('A time anchor requires its moment');
                } catch (InvalidArgumentException $exception) {
                    self::assertStringContainsString('moment', $exception->getMessage());
                }
            }
        }
        foreach (['actionCountBefore', 'browserSessionCountBefore'] as $method) {
            foreach ([AnalyticsWindowOrder::TIME_ASC, AnalyticsWindowOrder::TIME_DESC] as $order) {
                try {
                    $reader->$method(1, $order, new AnalyticsWindowAnchor(null, 1));
                    self::fail('A time count anchor requires its moment');
                } catch (InvalidArgumentException $exception) {
                    self::assertStringContainsString('moment', $exception->getMessage());
                }
            }
        }
    }

    /** @throws HilosException When the fixture schema cannot be removed */
    public function testZeroLimitsAndSkipsPastTheCeilingNeedNoSql(): void
    {
        Database::sql('SET FOREIGN_KEY_CHECKS = 0');
        Database::sql('DROP TABLE `hilos_analytics_user_action`');
        Database::sql('DROP TABLE `hilos_analytics_browser_session`');
        Database::sql('SET FOREIGN_KEY_CHECKS = 1');
        $reader = new AnalyticsSectionReader();
        foreach (['actionWindow', 'browserSessionWindow'] as $method) {
            self::assertSame([], $reader->$method(1, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 0));
            self::assertSame([], $reader->$method(1, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::Before, -1));
            self::assertSame([], $reader->$method(1, AnalyticsWindowOrder::NUMBER, null,
                TableAnchorDirection::After, 50, TableConstants::COUNT_CEILING + 1));
        }
    }

    public function testPeopleGroupOnlySessionsOfTheClosedPeriodWithoutClampingLastSeen(): void
    {
        $this->session('before-week', 2, 50, 99);
        $this->session('ends-at-week', 2, 50, 100);
        $this->session('ends-at-day', 2, 150, 200);
        $this->session('ends-at-hour', 2, 250, 300);
        $this->session('starts-at-asof', 2, 400, 700);
        $this->session('starts-after-asof', 2, 401, 800);
        $this->session('any-only', 3, 50, 99);
        $this->session('week-only', 4, 100, 199);
        $this->session('day-only', 5, 200, 299);
        $this->session('hour-only', 6, 300, 399);
        $shared = $this->session('all-periods', 10, 50, 450);
        $this->session('hour-also', 10, 350, 380);
        $this->session('guest', null, 50, 450);
        $this->action($this->connection('shared-one', $shared), 350, 'one', null);
        $this->action($this->connection('shared-two', $shared), 350, 'two', null);

        $reader = new AnalyticsSectionReader();
        foreach ([
            [null, [[2, 5, 700], [3, 1, 99], [4, 1, 199], [5, 1, 299], [6, 1, 399], [10, 2, 450]]],
            ['this-week', [[2, 4, 700], [4, 1, 199], [5, 1, 299], [6, 1, 399], [10, 2, 450]]],
            ['today', [[2, 3, 700], [5, 1, 299], [6, 1, 399], [10, 2, 450]]],
            ['this-hour', [[2, 2, 700], [6, 1, 399], [10, 2, 450]]],
        ] as [$period, $expected]) {
            $filter = $this->personFilter($period);
            $people = $reader->personWindow($filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 50, 0, 400);
            self::assertSame($expected, array_map(
                static fn(AnalyticsSectionPerson $person): array => [$person->userId, $person->sessionCount, $person->lastSeenTs], $people,
            ));
            self::assertSame(count($expected), $reader->personCount($filter, 400));
            self::assertSame(['userId', 'sessionCount', 'lastSeenTs'], array_keys(get_object_vars($people[0])));
        }
    }

    public function testPeopleAcceptOnlySafePositiveNumericUserIdentitiesAndGroupNumerically(): void
    {
        foreach ([
            ['user_id', '2'], ['user_id', '0002'], ['user_id', '10'], ['user_id', '010'],
            ['user_id', '9007199254740991'],
            [null, null], ['email', '7'], ['user_id', null], ['user_id', ''], ['user_id', '0'], ['user_id', '000'],
            ['user_id', '-7'], ['user_id', '+7'], ['user_id', '7.0'], ['user_id', '7e0'], ['user_id', ' 7'], ['user_id', '7 '],
            ['user_id', "7\n"], ['user_id', '7x'], ['user_id', 'hashed-identity'], ['user_id', '٧'],
            ['user_id', '9007199254740992'], ['user_id', '9223372036854775807'],
            ['user_id', '18446744073709551616'], ['user_id', str_repeat('9', 255)],
        ] as $index => [$type, $value]) {
            $id = $this->session('identity-' . $index, null, 100, 350);
            Database::sql(
                'UPDATE `hilos_analytics_browser_session` SET `user_identity_type` = ?, `user_identity_value` = ? WHERE `id` = ?',
                [$type, $value, $id],
            );
        }
        $reader = new AnalyticsSectionReader();
        $filter = $this->personFilter('today');
        $people = $reader->personWindow($filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 50, 0, 400);
        self::assertSame([2, 10, 9007199254740991], array_column($people, 'userId'));
        self::assertSame([2, 2, 1], array_column($people, 'sessionCount'));
        self::assertSame(3, $reader->personCount($filter, 400));
        self::assertSame(2, $reader->personCountBefore($filter, AnalyticsWindowOrder::NUMBER,
            new AnalyticsWindowAnchor(null, 9007199254740991), 400));
    }

    public function testPeopleReadTheCurrentLastIdentityAndSourceMomentWithoutHistoricalEvents(): void
    {
        $session = $this->session('reassigned', 7, 100, 300);
        Database::sql(
            'INSERT INTO `hilos_analytics_person_event` (`user_id`, `browser_session_id`, `event_kind`, `created_ts`)
             VALUES (7, ?, ?, 200), (99, NULL, ?, 300)',
            [$session, 'sign_in', 'sign_in'],
        );
        $reader = new AnalyticsSectionReader();
        $filter = $this->personFilter('today');
        $first = $reader->personWindow($filter, AnalyticsWindowOrder::TIME_DESC, null, TableAnchorDirection::After, 50, 0, 400);
        self::assertSame([7], array_column($first, 'userId'));
        self::assertSame([300], array_column($first, 'lastSeenTs'));
        Database::sql('UPDATE `hilos_analytics_browser_session` SET `user_identity_value` = ?, `last_seen_ts` = 500 WHERE `id` = ?',
            ['10', $session]);
        $next = $reader->personWindow($filter, AnalyticsWindowOrder::TIME_DESC, null, TableAnchorDirection::After, 50, 0, 400);
        self::assertSame([10], array_column($next, 'userId'));
        self::assertSame([500], array_column($next, 'lastSeenTs'));
        self::assertSame(1, $reader->personCount($filter, 400));
        Database::sql('UPDATE `hilos_analytics_browser_session` SET `user_identity_type` = NULL WHERE `id` = ?', [$session]);
        self::assertSame(0, $reader->personCount($filter, 400));
    }

    public function testPeopleAnchorsAndSkipsApplyAfterGroupingInEveryOrderAndDirection(): void
    {
        $this->session('two-early', 2, 100, 200);
        $this->session('two-late', 2, 100, 360);
        $this->session('ten-early', 10, 100, 100);
        $this->session('ten-late', 10, 100, 360);
        $this->session('hundred', 100, 100, 350);
        $reader = new AnalyticsSectionReader();
        $filter = $this->personFilter();
        foreach ([
            [AnalyticsWindowOrder::TIME_ASC, [100, 2, 10]],
            [AnalyticsWindowOrder::TIME_DESC, [10, 2, 100]],
            [AnalyticsWindowOrder::NUMBER, [2, 10, 100]],
        ] as [$order, $expectedIds]) {
            $all = $reader->personWindow($filter, $order, null, TableAnchorDirection::After, 50, 0, 400);
            self::assertSame($expectedIds, array_column($all, 'userId'));
            self::assertSame($order === AnalyticsWindowOrder::TIME_ASC ? [1, 2, 2] : [2, 2, 1], array_column($all, 'sessionCount'));
            $facts = array_map(get_object_vars(...), $all);
            foreach ([0, 1, 2, 3, -1] as $skip) {
                foreach (TableAnchorDirection::cases() as $direction) {
                    $offset = $direction === TableAnchorDirection::After ? max(0, $skip) : max(0, count($all) - max(0, $skip) - 2);
                    $take = $direction === TableAnchorDirection::After ? 2 : min(2, count($all) - max(0, $skip));
                    self::assertSame(array_slice($facts, $offset, $take), array_map(get_object_vars(...),
                        $reader->personWindow($filter, $order, null, $direction, 2, $skip, 400)));
                }
            }
            foreach ($all as $index => $person) {
                $anchor = new AnalyticsWindowAnchor($order === AnalyticsWindowOrder::NUMBER ? null : $person->lastSeenTs, $person->userId);
                self::assertSame(array_slice($facts, $index + 1, 2), array_map(get_object_vars(...),
                    $reader->personWindow($filter, $order, $anchor, TableAnchorDirection::After, 2, 0, 400)));
                self::assertSame(array_slice($facts, max(0, $index - 2), min(2, $index)), array_map(get_object_vars(...),
                    $reader->personWindow($filter, $order, $anchor, TableAnchorDirection::Before, 2, 0, 400)));
                self::assertSame($index, $reader->personCountBefore($filter, $order, $anchor, 400));
                self::assertSame(min($index, 1), $reader->personCountBefore($filter, $order, $anchor, 400, 0));
            }
        }
    }

    public function testPersonCountsProbeGroupsWhileSessionCountsRemainExactAboveTheCeiling(): void
    {
        $reader = new AnalyticsSectionReader();
        $filter = $this->personFilter('today');
        self::assertSame(0, $reader->personCount($filter, 400));
        self::assertSame([], $reader->personWindow($filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 50, 0, 400));
        for ($userId = 1; $userId <= TableConstants::COUNT_CEILING; $userId++) {
            $this->session('person-' . $userId, $userId, 100, 350);
        }
        for ($index = 0; $index <= TableConstants::COUNT_CEILING; $index++) {
            $this->session('extra-' . $index, 1, 100, 600);
        }
        self::assertSame(500, $reader->personCount($filter, 400));
        self::assertSame(500, $reader->personCount($filter, 400, 1000));
        self::assertSame(500, $reader->personCountBefore($filter, AnalyticsWindowOrder::NUMBER, new AnalyticsWindowAnchor(null, 501), 400));
        $people = $reader->personWindow($filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 1000, 0, 400);
        self::assertCount(50, $people);
        self::assertSame(502, $people[0]->sessionCount);
        self::assertSame(600, $people[0]->lastSeenTs);
        self::assertSame([500], array_column(
            $reader->personWindow($filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 50, 499, 400), 'userId',
        ));
        $this->session('probe-person', 501, 100, 350);
        self::assertSame(501, $reader->personCount($filter, 400));
        $this->session('past-probe-person', 502, 100, 350);
        self::assertSame(501, $reader->personCount($filter, 400, 1000));
        self::assertSame(1, $reader->personCount($filter, 400, 0));
        self::assertSame(2, $reader->personCount($filter, 400, 1));
        self::assertSame(1, $reader->personCount($filter, 400, -1));
        self::assertSame([501, 502], array_column(
            $reader->personWindow($filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 50, 500, 400), 'userId',
        ));
        self::assertSame([1, 2], array_column(
            $reader->personWindow($filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::Before, 50, 500, 400), 'userId',
        ));
        foreach ([
            [AnalyticsWindowOrder::NUMBER, new AnalyticsWindowAnchor(null, 1000)],
            [AnalyticsWindowOrder::TIME_ASC, new AnalyticsWindowAnchor(700, 1000)],
            [AnalyticsWindowOrder::TIME_DESC, new AnalyticsWindowAnchor(0, 1)],
        ] as [$order, $anchor]) {
            self::assertSame(501, $reader->personCountBefore($filter, $order, $anchor, 400));
            self::assertSame(501, $reader->personCountBefore($filter, $order, $anchor, 400, 1000));
        }
    }

    public function testColdPersonContextAndOutOfBoundsWindowsDoNotReadSql(): void
    {
        Database::sql('SET FOREIGN_KEY_CHECKS = 0');
        Database::sql('DROP TABLE `hilos_analytics_browser_session`');
        Database::sql('SET FOREIGN_KEY_CHECKS = 1');
        $reader = new AnalyticsSectionReader();
        $cold = AnalyticsPeriodFilter::fromArray([], 400);
        self::assertSame(0, $reader->personCount($cold, 400));
        self::assertSame(0, $reader->personCountBefore($cold, AnalyticsWindowOrder::NUMBER, new AnalyticsWindowAnchor(null, 1), 400));
        self::assertSame([], $reader->personWindow($cold, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 50, 0, 400));
        $filter = $this->personFilter();
        foreach ([
            [0, 0, TableAnchorDirection::After], [-1, 0, TableAnchorDirection::Before],
            [50, 501, TableAnchorDirection::After], [50, 501, TableAnchorDirection::Before],
        ] as [$limit, $skip, $direction]) {
            self::assertSame([], $reader->personWindow($filter, AnalyticsWindowOrder::NUMBER, null, $direction, $limit, $skip, 400));
        }
    }

    public function testPersonSqlFailuresAreNotEmptyWindowsOrCounts(): void
    {
        Database::sql('SET FOREIGN_KEY_CHECKS = 0');
        Database::sql('DROP TABLE `hilos_analytics_browser_session`');
        Database::sql('SET FOREIGN_KEY_CHECKS = 1');
        $reader = new AnalyticsSectionReader();
        $filter = $this->personFilter();
        $failures = [];
        foreach (['window', 'count', 'countBefore'] as $read) {
            try {
                match ($read) {
                    'window' => $reader->personWindow($filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 50, 0, 400),
                    'count' => $reader->personCount($filter, 400),
                    'countBefore' => $reader->personCountBefore($filter, AnalyticsWindowOrder::NUMBER, new AnalyticsWindowAnchor(null, 1), 400),
                };
                self::fail('A failed person read must throw');
            } catch (DatabaseException) {
                $failures[] = $read;
            }
        }
        self::assertSame(['window', 'count', 'countBefore'], $failures);
    }

    public function testInvalidPersonAnchorsSkipsAndChangedServerBoundsAreRefusedBeforeSql(): void
    {
        Database::sql('SET FOREIGN_KEY_CHECKS = 0');
        Database::sql('DROP TABLE `hilos_analytics_browser_session`');
        Database::sql('SET FOREIGN_KEY_CHECKS = 1');
        $reader = new AnalyticsSectionReader();
        $filter = $this->personFilter();
        foreach (AnalyticsWindowOrder::cases() as $order) {
            foreach ([-1, 1] as $skip) {
                try {
                    $reader->personWindow($filter, $order, new AnalyticsWindowAnchor(350, 2), TableAnchorDirection::After, 50, $skip, 400);
                    self::fail('An anchor cannot accompany a skip');
                } catch (InvalidArgumentException $exception) {
                    self::assertStringContainsString('skip', $exception->getMessage());
                }
            }
        }
        foreach ([AnalyticsWindowOrder::TIME_ASC, AnalyticsWindowOrder::TIME_DESC] as $order) {
            foreach (['window', 'countBefore'] as $read) {
                try {
                    match ($read) {
                        'window' => $reader->personWindow(
                            $filter, $order, new AnalyticsWindowAnchor(null, 2), TableAnchorDirection::After, 50, 0, 400,
                        ),
                        'countBefore' => $reader->personCountBefore($filter, $order, new AnalyticsWindowAnchor(null, 2), 400),
                    };
                    self::fail('A time anchor requires its moment');
                } catch (InvalidArgumentException $exception) {
                    self::assertStringContainsString('moment', $exception->getMessage());
                }
            }
        }
        foreach (['window', 'count', 'countBefore'] as $read) {
            try {
                match ($read) {
                    'window' => $reader->personWindow($filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 50, 0, 299),
                    'count' => $reader->personCount($filter, 299),
                    'countBefore' => $reader->personCountBefore($filter, AnalyticsWindowOrder::NUMBER, new AnalyticsWindowAnchor(null, 2), 299),
                };
                self::fail('Every read must recheck the server upper bound');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('server time', $exception->getMessage());
            }
        }
    }

    public function testSessionPeriodSetIncludesGuestsAndBothClosedBoundariesWithoutMultiplyingActions(): void
    {
        $spanning = $this->session('spanning', 7, 50, 450, 'Windows NT 10.0 Chrome/128.0 Safari/537.36 Edg/129.0');
        $this->action($this->connection('one', $spanning), 350, 'one', null);
        $this->action($this->connection('two', $spanning), 350, 'two', null);
        $week = $this->session('week-touch', null, 50, 100);
        $day = $this->session('day-touch', 8, 150, 200);
        $hour = $this->session('hour-touch', null, 250, 300);
        $upper = $this->session('upper-touch', null, 400, 500);
        $old = $this->session('before-week', 7, 50, 99);
        $this->session('future', 7, 401, 500);
        $reader = new AnalyticsSectionReader();
        foreach ([[null, [$spanning, $week, $day, $hour, $upper, $old]], ['this-week', [$spanning, $week, $day, $hour, $upper]],
            ['today', [$spanning, $day, $hour, $upper]], ['this-hour', [$spanning, $hour, $upper]]] as [$period, $ids]) {
            $filter = $this->personFilter($period);
            $rows = $reader->browserSessionPeriodWindow($filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 50, 0, 400);
            self::assertSame($ids, $this->rowIds($rows));
            self::assertSame(count($ids), $reader->browserSessionPeriodCount($filter, 400));
            self::assertSame(2, $rows[0]->actionCount);
            self::assertSame('Edge 129 · Windows', $rows[0]->browser);
            self::assertSame(array_fill(0, count($ids) - 1, 0), array_column(array_slice($rows, 1), 'actionCount'));
            $snapshot = $reader->browserSessionPeriodSnapshot(
                $filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 50, null, 400,
            );
            self::assertEquals($rows, $snapshot->sessions);
            self::assertSame([count($ids), true, 0], [$snapshot->totalCount, $snapshot->totalExact, $snapshot->rowsBefore]);
        }
    }

    public function testSessionPeriodReadsSafeLastIdentityAndMountedRawNames(): void
    {
        Database::sql('INSERT INTO `hilos_user` (`id`, `name`) VALUES (7, ?), (8, ?)', ['Current name', 'Deleted private name']);
        $live = $this->session('live', 7, 100, 350);
        $deleted = $this->session('deleted', 8, 100, 350);
        $guest = $this->session('guest', null, 100, 350);
        Database::sql('DELETE FROM `hilos_user` WHERE `id` = 8');
        $invalidIds = [];
        foreach ([['email', '7'], ['user_id', '0'], ['user_id', '-1'], ['user_id', '1.0'], ['user_id', ' 7'],
            ['user_id', '9007199254740992'], ['user_id', '18446744073709551616'], ['user_id', 'hash'], ['user_id', '']]
            as $index => [$type, $value]) {
            $id = $this->session('identity-' . $index, null, 100, 350);
            Database::sql('UPDATE `hilos_analytics_browser_session` SET `user_identity_type` = ?, `user_identity_value` = ? WHERE `id` = ?',
                [$type, $value, $id]);
            $invalidIds[] = $id;
        }
        $safe = $this->session('safe', 9007199254740991, 100, 350);
        $padded = $this->session('padded', null, 100, 350);
        Database::sql('UPDATE `hilos_analytics_browser_session` SET `user_identity_type` = ?, `user_identity_value` = ? WHERE `id` = ?',
            ['user_id', '0007', $padded]);
        $reader = new AnalyticsSectionReader();
        $filter = $this->personFilter('today');
        $rows = $reader->browserSessionPeriodWindow($filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 50, 0, 400);
        self::assertSame([$live, $deleted, $guest, ...$invalidIds, $safe, $padded], $this->rowIds($rows));
        self::assertSame([7, 8, null, ...array_fill(0, count($invalidIds), null), 9007199254740991, 7], array_column($rows, 'lastSignedInUserId'));
        self::assertSame(['Current name', 'Deleted user #8', null, ...array_fill(0, count($invalidIds), null),
            'Deleted user #9007199254740991', 'Current name'], array_column($rows, 'lastSignedInUserLabel'));
        Hilos::$db->users[7]->actions->rename('Renamed account');
        self::assertSame('Renamed account', $reader->browserSessionPeriodWindow(
            $filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 1, 0, 400,
        )[0]->lastSignedInUserLabel);
        Database::sql('UPDATE `hilos_analytics_browser_session` SET `user_identity_value` = ? WHERE `id` = ?', ['8', $live]);
        self::assertSame(8, $reader->browserSessionPeriodWindow(
            $filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 1, 0, 400,
        )[0]->lastSignedInUserId);
        self::assertSame('Current name', $rows[0]->lastSignedInUserLabel);
    }

    public function testSessionPeriodAnchorsSkipsAndReverseOrdersStayInsideTheSelectedSet(): void
    {
        $later = $this->session('later', null, 100, 350);
        $firstTie = $this->session('first-tie', 7, 100, 300);
        $lastTie = $this->session('last-tie', 8, 300, 300);
        $this->session('outside', null, 100, 199);
        $this->session('future', null, 401, 500);
        $reader = new AnalyticsSectionReader();
        $filter = $this->personFilter('today');
        foreach ([[AnalyticsWindowOrder::TIME_ASC, [$firstTie, $lastTie, $later]],
            [AnalyticsWindowOrder::TIME_DESC, [$later, $lastTie, $firstTie]],
            [AnalyticsWindowOrder::NUMBER, [$later, $firstTie, $lastTie]]] as [$order, $ids]) {
            $this->assertWindows(
                fn(?AnalyticsWindowAnchor $anchor, TableAnchorDirection $direction, int $limit, int $skip): array =>
                    $reader->browserSessionPeriodWindow($filter, $order, $anchor, $direction, $limit, $skip, 400),
                fn(AnalyticsWindowAnchor $anchor, int $ceiling): int =>
                    $reader->browserSessionPeriodCountBefore($filter, $order, $anchor, 400, $ceiling),
                $order, $ids, 'lastSeenTs',
            );
        }
    }

    public function testSessionPeriodRefusesAStoredSessionNumberOutsideTheWireRange(): void
    {
        Database::sql(
            'INSERT INTO `hilos_analytics_browser_session` (`id`, `session_token`, `first_seen_ts`, `last_seen_ts`)
             VALUES (9007199254740992, ?, 100, 300)',
            ['unsafe-session-number'],
        );
        $this->expectException(DatabaseRuntimeException::class);
        new AnalyticsSectionReader()->browserSessionPeriodWindow(
            $this->personFilter(), AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 1, 0, 400,
        );
    }

    public function testSessionPeriodCountsProbeOneExtraRowAndWindowsRemainBounded(): void
    {
        $reader = new AnalyticsSectionReader();
        $filter = $this->personFilter('this-hour');
        self::assertSame(0, $reader->browserSessionPeriodCount($filter, 400));
        $ids = [];
        for ($index = 0; $index < 500; $index++) {
            $ids[] = $this->session('count-' . $index, null, 100, 300);
        }
        self::assertSame(500, $reader->browserSessionPeriodCount($filter, 400));
        self::assertSame(500, $reader->browserSessionPeriodCount($filter, 400, 1000));
        self::assertCount(50, $reader->browserSessionPeriodWindow(
            $filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 1000, 0, 400,
        ));
        $ids[] = $this->session('probe', null, 100, 300);
        $ids[] = $this->session('past-probe', null, 100, 300);
        self::assertSame(501, $reader->browserSessionPeriodCount($filter, 400));
        foreach ([0, 1, -1, 1000] as $ceiling) {
            self::assertSame(max(0, min($ceiling, 500)) + 1, $reader->browserSessionPeriodCount($filter, 400, $ceiling));
        }
        self::assertSame(array_slice($ids, 500), $this->rowIds($reader->browserSessionPeriodWindow(
            $filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 50, 500, 400,
        )));
        foreach ([[AnalyticsWindowOrder::NUMBER, new AnalyticsWindowAnchor(null, end($ids) + 1)],
            [AnalyticsWindowOrder::TIME_ASC, new AnalyticsWindowAnchor(301, 1)],
            [AnalyticsWindowOrder::TIME_DESC, new AnalyticsWindowAnchor(299, 1)]] as [$order, $anchor]) {
            self::assertSame(501, $reader->browserSessionPeriodCountBefore($filter, $order, $anchor, 400));
        }
    }

    /**
     * @param int $sessionCount Fixture size before the read
     * @param AnalyticsWindowOrder $order Served order
     * @param ?AnalyticsWindowAnchor $anchor Existing or stale keyset boundary
     * @param TableAnchorDirection $direction Side of the boundary
     * @param int $limit Requested window size
     * @param ?int $pageIndex Numbered page, when present
     * @param list<int> $expectedIds Exact ordered session keys
     * @param array{int, bool, ?int} $expectedMetadata Total, exactness and window position
     */
    #[DataProvider('sessionPeriodSnapshots')]
    public function testSessionPeriodSnapshotMetadataAndWindows(
        int $sessionCount,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        ?int $pageIndex,
        array $expectedIds,
        array $expectedMetadata,
    ): void {
        $moments = [400, 100, 100, 300, 200, 500, 600];
        for ($index = 0; $index < $sessionCount; $index++) {
            $this->session('snapshot-' . $index, $index % 2 === 0 ? 7 : null, 100, $moments[$index] ?? 300);
        }
        $snapshot = new AnalyticsSectionReader()->browserSessionPeriodSnapshot(
            $this->personFilter(), $order, $anchor, $direction, $limit, $pageIndex, 400,
        );
        self::assertSame($expectedIds, $this->rowIds($snapshot->sessions));
        self::assertSame($expectedMetadata, [$snapshot->totalCount, $snapshot->totalExact, $snapshot->rowsBefore]);
    }

    /** @return iterable<string, array> Empty, exact, overflow, keyset and numbered snapshots */
    public static function sessionPeriodSnapshots(): iterable
    {
        $number = AnalyticsWindowOrder::NUMBER;
        $ascending = AnalyticsWindowOrder::TIME_ASC;
        $descending = AnalyticsWindowOrder::TIME_DESC;
        $after = TableAnchorDirection::After;
        $before = TableAnchorDirection::Before;
        yield 'empty set' => [0, $number, null, $after, 25, null, [], [0, true, 0]];
        yield 'empty numbered page' => [0, $number, null, $after, 2, 3, [], [0, true, 6]];
        yield 'number first' => [7, $number, null, $after, 2, null, [1, 2], [7, true, 0]];
        yield 'number tail' => [7, $number, null, $before, 2, null, [6, 7], [7, true, 5]];
        yield 'number after' => [7, $number, new AnalyticsWindowAnchor(null, 2), $after, 2, null, [3, 4], [7, true, 2]];
        yield 'number before' => [7, $number, new AnalyticsWindowAnchor(null, 6), $before, 2, null, [4, 5], [7, true, 3]];
        yield 'stale number after' => [7, $number, new AnalyticsWindowAnchor(null, 100), $after, 2, null, [], [7, true, 7]];
        yield 'stale number before' => [7, $number, new AnalyticsWindowAnchor(null, 100), $before, 2, null, [6, 7], [7, true, 5]];
        yield 'ascending first' => [7, $ascending, null, $after, 2, null, [2, 3], [7, true, 0]];
        yield 'ascending tie after' => [7, $ascending, new AnalyticsWindowAnchor(100, 2), $after, 2, null, [3, 5], [7, true, 1]];
        yield 'ascending before' => [7, $ascending, new AnalyticsWindowAnchor(300, 4), $before, 2, null, [3, 5], [7, true, 1]];
        yield 'descending first' => [7, $descending, null, $after, 2, null, [7, 6], [7, true, 0]];
        yield 'descending after' => [7, $descending, new AnalyticsWindowAnchor(300, 4), $after, 2, null, [5, 3], [7, true, 4]];
        yield 'descending before' => [7, $descending, new AnalyticsWindowAnchor(300, 4), $before, 2, null, [6, 1], [7, true, 1]];
        yield 'stale ascending after' => [7, $ascending, new AnalyticsWindowAnchor(150, 1), $after, 2, null, [5, 4], [7, true, 2]];
        yield 'stale ascending before' => [7, $ascending, new AnalyticsWindowAnchor(150, 1), $before, 2, null, [2, 3], [7, true, 0]];
        yield 'stale descending after' => [7, $descending, new AnalyticsWindowAnchor(350, 1), $after, 2, null, [4, 5], [7, true, 3]];
        yield 'stale descending before' => [7, $descending, new AnalyticsWindowAnchor(350, 1), $before, 2, null, [6, 1], [7, true, 1]];
        yield 'before start' => [7, $ascending, new AnalyticsWindowAnchor(100, 2), $before, 2, null, [], [7, true, 0]];
        yield 'after end' => [7, $ascending, new AnalyticsWindowAnchor(600, 7), $after, 2, null, [], [7, true, 7]];
        yield 'numbered front' => [7, $number, null, $before, 2, 0, [1, 2], [7, true, 0]];
        yield 'numbered far half' => [7, $number, null, $after, 2, 2, [5, 6], [7, true, 4]];
        yield 'numbered partial tail' => [7, $number, null, $after, 2, 3, [7], [7, true, 6]];
        yield 'numbered past end' => [7, $number, null, $after, 2, 4, [], [7, true, 8]];
        yield 'numbered ascending' => [7, $ascending, null, $after, 2, 2, [1, 6], [7, true, 4]];
        yield 'numbered descending' => [7, $descending, null, $after, 2, 2, [5, 3], [7, true, 4]];
        yield 'exact ceiling and maximum window' => [500, $number, null, $after, 1000, null, range(1, 50), [500, true, 0]];
        yield 'overflow first' => [501, $number, null, $after, 25, null, range(1, 25), [500, false, null]];
        yield 'overflow numbered tail' => [502, $number, null, $after, 25, 20, [501, 502], [500, false, null]];
        yield 'overflow past allowed offset' => [502, $number, null, $after, 25, 21, [], [500, false, null]];
    }

    public function testColdSessionPeriodContextAndOutOfBoundsWindowsDoNotReadSql(): void
    {
        Database::sql('SET FOREIGN_KEY_CHECKS = 0');
        Database::sql('DROP TABLE `hilos_analytics_browser_session`');
        Database::sql('SET FOREIGN_KEY_CHECKS = 1');
        $reader = new AnalyticsSectionReader();
        $cold = AnalyticsPeriodFilter::fromArray([], 400);
        self::assertSame(0, $reader->browserSessionPeriodCount($cold, 400));
        self::assertSame(0, $reader->browserSessionPeriodCountBefore($cold, AnalyticsWindowOrder::NUMBER, new AnalyticsWindowAnchor(null, 1), 400));
        self::assertSame([], $reader->browserSessionPeriodWindow($cold, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 50, 0, 400));
        $snapshot = $reader->browserSessionPeriodSnapshot($cold, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 50, null, 400);
        self::assertSame([], $snapshot->sessions);
        self::assertSame([0, true, 0], [$snapshot->totalCount, $snapshot->totalExact, $snapshot->rowsBefore]);
        $filter = $this->personFilter();
        foreach ([
            [0, 0, TableAnchorDirection::After], [-1, 0, TableAnchorDirection::Before],
            [50, 501, TableAnchorDirection::After], [50, 501, TableAnchorDirection::Before],
        ] as [$limit, $skip, $direction]) {
            self::assertSame([], $reader->browserSessionPeriodWindow($filter, AnalyticsWindowOrder::NUMBER, null, $direction, $limit, $skip, 400));
        }
    }

    public function testSessionPeriodSqlFailuresAreNotEmptyWindowsOrCounts(): void
    {
        Database::sql('SET FOREIGN_KEY_CHECKS = 0');
        Database::sql('DROP TABLE `hilos_analytics_browser_session`');
        Database::sql('SET FOREIGN_KEY_CHECKS = 1');
        $reader = new AnalyticsSectionReader();
        $filter = $this->personFilter();
        $failures = [];
        foreach (['window', 'count', 'countBefore', 'snapshot'] as $read) {
            try {
                match ($read) {
                    'window' => $reader->browserSessionPeriodWindow(
                        $filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 50, 0, 400,
                    ),
                    'count' => $reader->browserSessionPeriodCount($filter, 400),
                    'countBefore' => $reader->browserSessionPeriodCountBefore(
                        $filter, AnalyticsWindowOrder::NUMBER, new AnalyticsWindowAnchor(null, 1), 400,
                    ),
                    'snapshot' => $reader->browserSessionPeriodSnapshot(
                        $filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 50, null, 400,
                    ),
                };
                self::fail('A failed session period read must throw');
            } catch (DatabaseException) {
                $failures[] = $read;
            }
        }
        self::assertSame(['window', 'count', 'countBefore', 'snapshot'], $failures);
    }

    public function testInvalidSessionPeriodAnchorsSkipsAndChangedServerBoundsAreRefusedBeforeSql(): void
    {
        Database::sql('SET FOREIGN_KEY_CHECKS = 0');
        Database::sql('DROP TABLE `hilos_analytics_browser_session`');
        Database::sql('SET FOREIGN_KEY_CHECKS = 1');
        $reader = new AnalyticsSectionReader();
        $filter = $this->personFilter();
        foreach (AnalyticsWindowOrder::cases() as $order) {
            foreach ([-1, 1] as $skip) {
                try {
                    $reader->browserSessionPeriodWindow(
                        $filter, $order, new AnalyticsWindowAnchor(350, 2), TableAnchorDirection::After, 50, $skip, 400,
                    );
                    self::fail('An anchor cannot accompany a skip');
                } catch (InvalidArgumentException $exception) {
                    self::assertStringContainsString('skip', $exception->getMessage());
                }
            }
            try {
                $reader->browserSessionPeriodSnapshot(
                    $filter, $order, new AnalyticsWindowAnchor(350, 2), TableAnchorDirection::After, 50, 1, 400,
                );
                self::fail('A numbered snapshot cannot accompany an anchor');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('edge', $exception->getMessage());
            }
        }
        foreach ([AnalyticsWindowOrder::TIME_ASC, AnalyticsWindowOrder::TIME_DESC] as $order) {
            foreach (['window', 'countBefore', 'snapshot'] as $read) {
                try {
                    match ($read) {
                        'window' => $reader->browserSessionPeriodWindow(
                            $filter, $order, new AnalyticsWindowAnchor(null, 2), TableAnchorDirection::After, 50, 0, 400,
                        ),
                        'countBefore' => $reader->browserSessionPeriodCountBefore($filter, $order, new AnalyticsWindowAnchor(null, 2), 400),
                        'snapshot' => $reader->browserSessionPeriodSnapshot(
                            $filter, $order, new AnalyticsWindowAnchor(null, 2), TableAnchorDirection::After, 50, null, 400,
                        ),
                    };
                    self::fail('A time anchor requires its moment');
                } catch (InvalidArgumentException $exception) {
                    self::assertStringContainsString('moment', $exception->getMessage());
                }
            }
        }
        foreach (['window', 'count', 'countBefore', 'snapshot'] as $read) {
            try {
                match ($read) {
                    'window' => $reader->browserSessionPeriodWindow(
                        $filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 50, 0, 299,
                    ),
                    'count' => $reader->browserSessionPeriodCount($filter, 299),
                    'countBefore' => $reader->browserSessionPeriodCountBefore(
                        $filter, AnalyticsWindowOrder::NUMBER, new AnalyticsWindowAnchor(null, 2), 299,
                    ),
                    'snapshot' => $reader->browserSessionPeriodSnapshot(
                        $filter, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 50, null, 299,
                    ),
                };
                self::fail('Every read must recheck the server upper bound');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('server time', $exception->getMessage());
            }
        }
    }

    /**
     * @param int $weekStart Reader's week start in epoch milliseconds
     * @param int $dayStart Reader's day start in epoch milliseconds
     * @param int $hourStart Reader's hour start in epoch milliseconds
     * @return array<string, int> Captured starts
     */
    private static function visitCalendarStarts(int $weekStart, int $dayStart, int $hourStart): array
    {
        return [
            AnalyticsPeriodFilter::weekStartTs => $weekStart,
            AnalyticsPeriodFilter::dayStartTs => $dayStart,
            AnalyticsPeriodFilter::hourStartTs => $hourStart,
        ];
    }

    /**
     * @param int $weekStart Reader's week start in epoch milliseconds
     * @param int $dayStart Reader's day start in epoch milliseconds
     * @param int $hourStart Reader's hour start in epoch milliseconds
     * @param int $asOfTs Request cutoff
     * @param ?string $period Selected period, absent for all time
     * @param string $zone Reader's calendar zone
     * @return AnalyticsPeriodFilter Captured context
     */
    private static function visitCalendar(
        int $weekStart,
        int $dayStart,
        int $hourStart,
        int $asOfTs,
        ?string $period = null,
        string $zone = TimeConstants::UTC_TIME_ZONE,
    ): AnalyticsPeriodFilter {
        $filter = [AnalyticsPeriodFilter::timeZone => $zone, ...self::visitCalendarStarts($weekStart, $dayStart, $hourStart)];
        if ($period !== null) {
            $filter[AnalyticsPeriodFilter::period] = $period;
        }
        return AnalyticsPeriodFilter::fromArray($filter, $asOfTs);
    }

    /**
     * @param string $localTime Local fixture time with its UTC offset
     * @return int Epoch milliseconds
     */
    private static function visitMoment(string $localTime): int
    {
        return new DateTimeImmutable($localTime)->getTimestamp() * TimeConstants::MS_PER_SECOND;
    }

    /**
     * @param ?AnalyticsVisitPeriodCounts $counts Four published period totals
     * @param list<array{int, bool}|null> $expected Hour, day, week and all-time counts and exactness
     */
    private static function assertVisitPeriodTotals(?AnalyticsVisitPeriodCounts $counts, array $expected): void
    {
        self::assertNotNull($counts);
        self::assertSame($expected, array_map(
            static fn (?AnalyticsVisitCount $count): ?array => $count === null ? null : [$count->totalCount, $count->totalExact],
            [$counts->thisHour, $counts->today, $counts->thisWeek, $counts->anyTime],
        ));
    }

    /**
     * @param AnalyticsSectionReader $reader Section read entry point
     * @param AnalyticsPeriodFilter $filter Calendar context and selected period
     * @param int $asOfTs Request cutoff
     * @param AnalyticsWindowOrder $order Canonical order
     * @param ?AnalyticsWindowAnchor $anchor Requested boundary
     * @param TableAnchorDirection $direction Side of the boundary to read
     * @param int $limit Requested rows
     * @param ?int $pageIndex Requested exact page
     * @return AnalyticsVisitListSnapshot Published visit window
     */
    private static function visitWindow(
        AnalyticsSectionReader $reader,
        AnalyticsPeriodFilter $filter,
        int $asOfTs,
        AnalyticsWindowOrder $order = AnalyticsWindowOrder::TIME_DESC,
        ?AnalyticsWindowAnchor $anchor = null,
        TableAnchorDirection $direction = TableAnchorDirection::After,
        int $limit = TableConstants::DEFAULT_WINDOW_SIZE,
        ?int $pageIndex = null,
    ): AnalyticsVisitListSnapshot {
        return $reader->visitPeriodSnapshot($filter, $order, $anchor, $direction, $limit, $pageIndex, $asOfTs);
    }

    /**
     * @param AnalyticsSectionReader $reader Section read entry point
     * @param int $visitNo Current visit number
     * @param AnalyticsWindowOrder $order Canonical order
     * @param ?AnalyticsWindowAnchor $anchor Requested boundary
     * @param TableAnchorDirection $direction Side of the boundary to read
     * @param int $limit Requested rows
     * @param ?int $pageIndex Requested exact page
     * @return AnalyticsVisitEventSnapshot Published event window
     */
    private static function visitEvents(
        AnalyticsSectionReader $reader,
        int $visitNo,
        AnalyticsWindowOrder $order = AnalyticsWindowOrder::TIME_ASC,
        ?AnalyticsWindowAnchor $anchor = null,
        TableAnchorDirection $direction = TableAnchorDirection::After,
        int $limit = TableConstants::DEFAULT_WINDOW_SIZE,
        ?int $pageIndex = null,
    ): AnalyticsVisitEventSnapshot {
        return $reader->visitEventSnapshot($visitNo, $order, $anchor, $direction, $limit, $pageIndex);
    }

    /** @return AnalyticsVisitAuthority Writer scope used by the visit scenarios */
    private static function visitWriter(): AnalyticsVisitAuthority
    {
        ExecutionContext::setCurrentAgentId(self::WRITER);
        return self::writer();
    }

    /**
     * @param AnalyticsVisitDetail $detail Answer without an available publication
     * @param string $state Expected availability
     * @param ?string $phase Expected writer phase
     */
    private static function assertVisitWithheld(AnalyticsVisitDetail $detail, string $state, ?string $phase): void
    {
        self::assertSame([$state, $phase, null, null, null, null], [
            $detail->publication->state, $detail->publication->phase, $detail->publication->publishedGeneration,
            $detail->publication->throughInputId, $detail->publication->visitCount, $detail->visit,
        ]);
    }

    /** @param AnalyticsVisitPublisher $pass Pass with a committed staged version */
    private static function failStagedVisitPass(AnalyticsVisitPublisher $pass): void
    {
        Database::sql(
            'DELETE FROM hilos_analytics_visit_snapshot WHERE from_generation = ?',
            [$pass->buildGeneration],
            index: self::PEER,
        );
        try {
            $pass->step();
            self::fail('Losing a staged version must fail the pass.');
        } catch (ValidationException $failure) {
            self::assertStringContainsString('incomplete', $failure->getMessage());
        }
    }

    /**
     * @param string $file Journal receipt name
     * @param list<array<string, mixed>> $records Source facts
     * @return int Accepted input cutoff
     */
    private static function loadVisitFacts(string $file, array $records): int
    {
        $outcome = new AnalyticsJournalLoader(new AnalyticsStore())->load('west', $file, array_map(AnalyticsJournalRecord::encode(...), $records));
        self::assertSame([count($records), []], [$outcome->recordCount, $outcome->skipped]);
        self::assertNotNull($outcome->visitInputId);
        return $outcome->visitInputId;
    }

    /**
     * @param string $key Connection key
     * @param string $token Browser session token
     * @param int $start Opening moment
     * @param int $end Exact disconnect
     * @param ?string $agent Browser user-agent when recorded
     * @return list<array<string, mixed>> Closed connection in the journal
     */
    private static function visitTab(string $key, string $token, int $start, int $end, ?string $agent = null): array
    {
        return [
            AnalyticsJournalRecord::wsConnectionOpen($key, null, $start),
            AnalyticsJournalRecord::wsConnectionAttach($key, $token, $agent, null, $start),
            AnalyticsJournalRecord::wsConnectionClose($key, $end),
        ];
    }

    /**
     * @param string $key Attempt key
     * @param int $ts Source time
     * @param AnalyticsActionActorKind $kind Confirmed kind of participant
     * @return array<string, mixed> Actor evidence in the journal
     */
    private static function visitActor(string $key, int $ts, AnalyticsActionActorKind $kind = AnalyticsActionActorKind::Account): array
    {
        return AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(
            $key, $kind, $kind === AnalyticsActionActorKind::Guest ? null : self::ACTOR, null, $ts,
        ));
    }

    /**
     * @param string $kind Confirmed transition
     * @param int $ts Source time
     * @param ?int $target Takeover target when known
     * @return array<string, mixed> Transition in the shared browser's journal
     */
    private static function visitBoundary(string $kind, int $ts, ?int $target = null): array
    {
        return AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent('shared', self::ACTOR, $target, 8, $kind, null, null, null, null, $ts));
    }

    /**
     * @param ?string $period Selected period, or any time
     * @return AnalyticsPeriodFilter Captured calendar starts shared by the person fixtures
     */
    private function personFilter(?string $period = null): AnalyticsPeriodFilter
    {
        $filter = ['timeZone' => 'US/Eastern', 'weekStartTs' => 100, 'dayStartTs' => 200, 'hourStartTs' => 300];
        if ($period !== null) {
            $filter['period'] = $period;
        }
        return AnalyticsPeriodFilter::fromArray($filter, 400);
    }

    /**
     * @param Closure(?AnalyticsWindowAnchor, TableAnchorDirection, int, int): array $window SQL window for a fixed subject and order
     * @param Closure(AnalyticsWindowAnchor, int): int $countBefore Bounded count before a key in that same set
     * @param AnalyticsWindowOrder $order Canonical window order
     * @param list<int> $expectedIds Fixture row numbers in the expected canonical order
     * @param string $momentField Source-moment property of the summary rows
     * @throws HilosException When a window or count query fails
     */
    private function assertWindows(
        Closure $window,
        Closure $countBefore,
        AnalyticsWindowOrder $order,
        array $expectedIds,
        string $momentField,
    ): void {
        $rows = $window(null, TableAnchorDirection::After, 50, 0);
        self::assertSame($expectedIds, $this->rowIds($rows));
        self::assertSame($expectedIds, $this->rowIds($window(null, TableAnchorDirection::Before, 50, 0)));
        self::assertSame(array_slice($expectedIds, 0, 2), $this->rowIds($window(null, TableAnchorDirection::After, 2, 0)));
        self::assertSame(array_slice($expectedIds, -2), $this->rowIds($window(null, TableAnchorDirection::Before, 2, 0)));
        self::assertSame(array_slice($expectedIds, 1, 2), $this->rowIds($window(null, TableAnchorDirection::After, 2, 1)));
        self::assertSame(array_slice($expectedIds, 0, 2), $this->rowIds($window(null, TableAnchorDirection::Before, 2, 1)));
        self::assertSame($expectedIds, $this->rowIds($window(null, TableAnchorDirection::After, 50, -1)));
        self::assertSame([], $window(null, TableAnchorDirection::After, 50, count($expectedIds)));
        self::assertSame([], $window(null, TableAnchorDirection::Before, 50, count($expectedIds)));
        foreach ($rows as $index => $row) {
            $anchor = new AnalyticsWindowAnchor($order === AnalyticsWindowOrder::NUMBER ? null : $row->$momentField, $row->id);
            self::assertSame(array_slice($expectedIds, $index + 1, 2),
                $this->rowIds($window($anchor, TableAnchorDirection::After, 2, 0)));
            self::assertSame(array_slice($expectedIds, max(0, $index - 2), min(2, $index)),
                $this->rowIds($window($anchor, TableAnchorDirection::Before, 2, 0)));
            self::assertSame($index, $countBefore($anchor, TableConstants::COUNT_CEILING));
            self::assertSame(min($index, 1), $countBefore($anchor, 0));
        }
    }

    /**
     * @param list<AnalyticsSectionAction|AnalyticsSectionBrowserSession> $rows Typed analytics summary rows
     * @return list<int> Row numbers in the order returned
     */
    private function rowIds(array $rows): array
    {
        return array_map(static fn(AnalyticsSectionAction|AnalyticsSectionBrowserSession $row): int => $row->id, $rows);
    }

    /**
     * @param string $token Unique browser-session token in the fixture
     * @param ?int $userId Last signed-in user, or null
     * @param int $firstSeenTs First source moment
     * @param int $lastSeenTs Last source moment
     * @param ?string $userAgent Current browser description
     * @return int Inserted session number
     * @throws HilosException When a fixture insert fails
     */
    private function session(string $token, ?int $userId, int $firstSeenTs, int $lastSeenTs, ?string $userAgent = null): int
    {
        $userAgentId = null;
        if ($userAgent !== null) {
            Database::sql(
                'INSERT INTO `hilos_analytics_user_agent` (`sha1_hash`, `value`, `created_ts`)
                 VALUES (UNHEX(SHA1(?)), ?, ?)',
                [$userAgent, $userAgent, $firstSeenTs],
            );
            $userAgentId = Database::lastInsertId();
        }
        Database::sql(
            'INSERT INTO `hilos_analytics_browser_session`
                (`session_token`, `user_identity_type`, `user_identity_value`, `current_user_agent_id`,
                 `first_seen_ts`, `last_seen_ts`) VALUES (?, ?, ?, ?, ?, ?)',
            [$token, $userId === null ? null : 'user_id', $userId === null ? null : (string)$userId,
                $userAgentId, $firstSeenTs, $lastSeenTs],
        );

        return Database::lastInsertId();
    }

    /**
     * @param string $key Unique internal connection key
     * @param ?int $sessionId Attached browser session, or null when not yet attached
     * @return int Inserted connection number
     * @throws HilosException When a fixture insert fails
     */
    private function connection(string $key, ?int $sessionId): int
    {
        Database::sql(
            'INSERT INTO `hilos_analytics_ws_connection` (`browser_session_id`, `accept_key`, `opened_ts`)
             VALUES (?, ?, ?)',
            [$sessionId, $key, 100],
        );

        return Database::lastInsertId();
    }

    /**
     * @param int $connectionId Parent connection
     * @param string $pageName Recorded page name
     * @return int Inserted page-session number
     * @throws HilosException When a fixture insert fails
     */
    private function pageSession(int $connectionId, string $pageName): int
    {
        Database::sql(
            'INSERT INTO `hilos_analytics_page` (`page_name`, `created_ts`) VALUES (?, ?)',
            [$pageName, 100],
        );
        $pageId = Database::lastInsertId();
        Database::sql(
            'INSERT INTO `hilos_analytics_page_session` (`ws_connection_id`, `page_id`, `opened_ts`)
             VALUES (?, ?, ?)',
            [$connectionId, $pageId, 100],
        );

        return Database::lastInsertId();
    }

    /**
     * @param int $connectionId Parent connection
     * @param int $createdTs Source moment
     * @param string $name Recorded action name
     * @param ?int $pageSessionId Recorded page session, or null
     * @param bool $withPayload Whether to attach an old private payload
     * @return int Inserted action number
     * @throws HilosException When a fixture insert fails
     */
    private function action(int $connectionId, int $createdTs, string $name, ?int $pageSessionId, bool $withPayload = false): int
    {
        Database::sql(
            'INSERT INTO `hilos_analytics_action_name` (`name`, `created_ts`) VALUES (?, ?)',
            [$name, $createdTs],
        );
        $nameId = Database::lastInsertId();
        $payloadId = null;
        if ($withPayload) {
            $payload = '{"private":"private payload"}';
            Database::sql(
                'INSERT INTO `hilos_analytics_payload_json` (`sha1_hash`, `payload_json`, `created_ts`)
                 VALUES (UNHEX(SHA1(?)), ?, ?)',
                [$payload, $payload, $createdTs],
            );
            $payloadId = Database::lastInsertId();
        }
        Database::sql(
            'INSERT INTO `hilos_analytics_user_action`
                (`ws_connection_id`, `page_session_id`, `action_name_id`, `payload_json_id`, `created_ts`)
             VALUES (?, ?, ?, ?, ?)',
            [$connectionId, $pageSessionId, $nameId, $payloadId, $createdTs],
        );

        return Database::lastInsertId();
    }
}
