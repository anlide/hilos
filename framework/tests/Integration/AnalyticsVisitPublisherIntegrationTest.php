<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Core\Analytics\AnalyticsActionActor;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsPageView;
use Hilos\Core\Analytics\AnalyticsPageViewKind;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Analytics\AnalyticsVisitBuild;
use Hilos\Core\Analytics\AnalyticsVisitInput;
use Hilos\Core\Analytics\AnalyticsVisitInputBatch;
use Hilos\Core\Analytics\AnalyticsVisitPublicationReader;
use Hilos\Core\Analytics\AnalyticsVisitPublisher;
use Hilos\Core\Analytics\AnalyticsVisitStep;
use Hilos\Core\Exception\ValidationException;
use Hilos\Database\Actions\Collection\AnalyticsVisitUserTracesActions;
use Hilos\Database\Actions\Item\AnalyticsVisitSnapshotActions;
use Hilos\Database\Database;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\View\Item\AnalyticsVisitSnapshot;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\TestWith;

final class AnalyticsVisitPublisherIntegrationTest extends AnalyticsVisitWriterIntegrationTestCase
{
    private const string FIRST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string SECOND = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string PAGE = 'cccccccccccccccccccccccccccccccc';
    private const string OPENING = 'dddddddddddddddddddddddddddddddd';

    /** A zero mark is an accepted lower bound. After purge the same head requires a full walk. */
    public function testFirstEmptyPublicationAndRecoveryWithoutAMarker(): void
    {
        $writer = self::writer();
        $pass = AnalyticsVisitPublisher::start($writer);
        $versions = Hilos::$db->analyticsVisitSnapshots;
        self::assertNull($versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1]));
        self::assertNull(Hilos::$db->analyticsVisitHeads[1]->throughInputId);
        self::complete($pass);
        $marker = $versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1]);
        self::assertSame([null, 1, null, 0, false, false, false, false], [
            $marker->browserSessionId, $marker->fromGeneration, $marker->untilGeneration, $marker->observedInputId,
            $marker->incomplete, $marker->undecided, $marker->needsLiveness, $marker->hasProvisional,
        ]);
        self::assertSame(0, Hilos::$db->analyticsVisitHeads[1]->throughInputId);
        self::assertSame('guard', Database::sql('SELECT kind FROM hilos_analytics_visit_input WHERE id = 1')->field('kind'));
        Database::sql("INSERT INTO hilos_analytics_browser_session (session_token, first_seen_ts, last_seen_ts) VALUES ('old', 0, 0)");
        self::complete(AnalyticsVisitPublisher::start($writer), false);
        self::assertSame(1, Hilos::$db->analyticsVisitHeads[1]->publishedGeneration);
        self::assertNull($versions->forSession(1, 2));
        Database::sql('DELETE FROM hilos_analytics_visit_snapshot');
        Database::sql('DELETE FROM hilos_analytics_visit_input');
        self::assertNull($versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1]));
        self::complete(AnalyticsVisitPublisher::start(self::writer(2)));
        self::assertSame(3, $versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1])->fromGeneration);
        $empty = $versions->forSession(1, 3);
        self::assertSame(3, $empty->fromGeneration);
        self::assertSame([], iterator_to_array(Hilos::$db->analyticsVisitRecords->forSnapshot($empty->id)));
        self::assertSame(1, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (browser_session_id, from_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional)
            VALUES (NULL, 3, 0, 0, 0, 0, 0)');
        $this->expectException(ValidationException::class);
        $versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1]);
    }

    /** Corrections repartition two actions. The untouched session keeps its row and number. */
    public function testSplitThenMergeRetiresAllPredecessorsWithoutRenumberingTheNeighbor(): void
    {
        $writer = self::writer();
        Database::sql('UPDATE hilos_analytics_visit_head SET next_visit_no = 40');
        $this->load('neighbor', [
            AnalyticsJournalRecord::wsConnectionOpen('neighbor', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('neighbor', 'other', null, null, 0),
            AnalyticsJournalRecord::wsConnectionClose('neighbor', 50),
        ]);
        $this->load('both', [
            AnalyticsJournalRecord::wsConnectionOpen('before', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('before', 'main', null, null, 0),
            AnalyticsJournalRecord::wsConnectionClose('before', 200),
            AnalyticsJournalRecord::wsConnectionOpen('after', null, 60101),
            AnalyticsJournalRecord::wsConnectionAttach('after', 'main', null, null, 60101),
            AnalyticsJournalRecord::wsConnectionClose('after', 70000),
            AnalyticsJournalRecord::userAction(self::FIRST, 'before', null, 'edit', null, 50),
            AnalyticsJournalRecord::userAction(self::SECOND, 'after', null, 'save', null, 61000),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(self::FIRST, AnalyticsActionActorKind::Account, 9, null, 50)),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(self::SECOND, AnalyticsActionActorKind::Account, 9, null, 61000)),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $neighbor = $versions->forSession(1, 1)->id;
        self::assertSame([[40, 0, 0, 50, 'provisional', []]], $this->visits(1));
        self::assertSame([[41, 2, 0, 70000, 'provisional', [self::FIRST, self::SECOND]]], $this->visits(2));
        self::assertSame(42, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);

        $this->load('late-close', [AnalyticsJournalRecord::wsConnectionClose('before', 100)]);
        $split = AnalyticsVisitPublisher::start($writer);
        $versions->setItemActionsClass(VisitObservedClosureActions::class);
        $observed = false;
        VisitObservedClosureActions::$onClose = static function () use (&$observed): void {
            $observed = true;
            self::assertSame(44, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
            self::assertSame(2, Hilos::$db->analyticsVisitSnapshots->forSession(2, 1)->untilGeneration);
            $rows = 'SELECT r.visit_no, e.position, a.connection_id
                FROM hilos_analytics_visit_snapshot s JOIN hilos_analytics_visit_record r ON r.snapshot_id = s.id
                JOIN hilos_analytics_visit_event e ON e.record_id = r.id JOIN hilos_analytics_visit_anchor a ON a.record_id = r.id
                WHERE s.from_generation = 2 ORDER BY r.visit_no';
            self::assertSame([42, 43], array_map(intval(...), array_column(Database::sql($rows)->rows(), 'visit_no')));
            self::assertSame([], Database::sql($rows, index: self::PEER)->rows());
            self::assertNull(Database::sql('SELECT until_generation FROM hilos_analytics_visit_snapshot WHERE browser_session_id = 2',
                index: self::PEER)->field('until_generation'));
            self::assertSame(42, (int)Database::sql('SELECT next_visit_no FROM hilos_analytics_visit_head', index: self::PEER)
                ->field('next_visit_no'));
            self::assertSame(1, (int)Database::sql('SELECT id FROM hilos_analytics_visit_input WHERE id = 1 FOR UPDATE NOWAIT',
                index: self::PEER)->field('id'));
        };
        try {
            self::assertSame(AnalyticsVisitStep::More, $split->step());
            self::assertTrue($observed);
        } finally {
            $versions->setItemActionsClass(AnalyticsVisitSnapshotActions::class);
            VisitObservedClosureActions::$onClose = null;
        }
        self::assertSame(44, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        self::assertSame(2, $versions->forSession(2, 1)->untilGeneration);
        self::assertSame([[41, 2, 0, 70000, 'provisional', [self::FIRST, self::SECOND]]], $this->visits(2));
        self::assertNull($versions->marker(2));
        self::assertSame(AnalyticsVisitStep::Published, $split->step());
        self::assertSame(2, $versions->marker(1)->untilGeneration);
        self::assertSame([[42, 1, 0, 100, 'closed', [self::FIRST]], [43, 1, 60101, 70000, 'provisional', [self::SECOND]]], $this->visits(2));
        self::complete($split, false);
        self::assertNull($versions->marker(1));

        $this->load('bridge', [
            AnalyticsJournalRecord::wsConnectionOpen('bridge', null, 90),
            AnalyticsJournalRecord::wsConnectionAttach('bridge', 'main', null, null, 90),
            AnalyticsJournalRecord::wsConnectionClose('bridge', 60100),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        self::assertSame([[44, 2, 0, 70000, 'provisional', [self::FIRST, self::SECOND]]], $this->visits(2));
        self::assertSame(45, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        self::assertSame($neighbor, $versions->forSession(1, 3)->id);
        self::assertSame([[40, 0, 0, 50, 'provisional', []]], $this->visits(1));
        self::assertSame([40, 44], array_map(intval(...), array_column(Database::sql(
            'SELECT visit_no FROM hilos_analytics_visit_record ORDER BY visit_no', index: self::PEER,
        )->rows(), 'visit_no')));
        self::assertSame(4, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_anchor')->field('n'));
    }

    /**
     * @param bool $merge Whether the old session disappears on token rotation
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLaterTransferRestartsBothSidesButAnOrdinaryArrivalOnlyAdvancesObservation(bool $merge): void
    {
        $writer = self::writer();
        $cutoff = $this->load('opening', [
            AnalyticsJournalRecord::wsConnectionOpen('one', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('one', 'first', null, null, 0),
            AnalyticsJournalRecord::wsConnectionClose('one', 50),
        ]);
        $first = AnalyticsVisitPublisher::start($writer);
        $later = $this->load('other', [AnalyticsJournalRecord::browserSessionIdentity('second', 'account', '8', 1)]);
        self::assertGreaterThan($cutoff, $later);
        self::complete($first);
        $versions = Hilos::$db->analyticsVisitSnapshots;
        self::assertSame($cutoff, Hilos::$db->analyticsVisitHeads[1]->throughInputId);
        self::assertSame($cutoff, $versions->marker(1)->observedInputId);
        self::assertSame($later, $versions->forSession(1, 1)->observedInputId);
        self::assertNull($versions->forSession(2, 1));

        $update = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $update->step());
        $move = $this->load('transfer', [$merge
            ? AnalyticsJournalRecord::browserSessionRename('first', 'second', 60)
            : AnalyticsJournalRecord::wsConnectionAttach('one', 'second', null, null, 60)]);
        self::assertSame(AnalyticsVisitStep::Restart, $update->step());
        self::assertSame(1, Hilos::$db->analyticsVisitHeads[1]->publishedGeneration);
        self::assertNull($versions->marker(2));
        self::assertSame([[1, 0, 0, 50, 'provisional', []]], $this->visits(1));
        $retry = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $retry->step());
        self::assertCount(0, $versions->stagedSessions(2, 0));
        self::assertSame(AnalyticsVisitStep::More, $retry->step());
        self::assertCount($merge ? 1 : 2, $versions->stagedSessions(3, 0));
        self::assertSame(3, $versions->forSession(1, 1)->untilGeneration);
        self::assertSame(1, Hilos::$db->analyticsVisitHeads[1]->publishedGeneration);
        self::complete($retry);
        self::assertSame($move, Hilos::$db->analyticsVisitHeads[1]->throughInputId);
        self::assertSame([[1, 0, 0, 50, 'provisional', []]], $this->visits(2));
        self::assertSame($merge ? null : 3, $versions->forSession(1, 3)?->fromGeneration);
        self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
    }

    /** A run can start with an empty page. The same group can follow on a run and a session mark. */
    public function testAnEmptyLaunchPageAndRepeatsDoNotLoseOrDuplicateTheSession(): void
    {
        $writer = self::writer();
        self::complete(AnalyticsVisitPublisher::start($writer));
        Database::sql("INSERT INTO hilos_analytics_browser_session (session_token, first_seen_ts, last_seen_ts) VALUES ('old', 0, 0)");
        Database::sql("INSERT INTO hilos_analytics_ws_run_end (id, node_id, run_key, ended_by_ts) VALUES (4, 'west', REPEAT('a',16), 100)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (accept_key, node_id, run_key, opened_ts)
            SELECT CONCAT('tab-', seq), 'west', REPEAT('a',16), 0 FROM seq_1_to_501");
        Database::sql('UPDATE hilos_analytics_ws_connection SET browser_session_id = 1, last_present_ts = 10 WHERE id = 501');
        Database::sql("INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id, run_end_id)
            VALUES (5, 'run', NULL, 4), (7, 'session', 1, NULL)");
        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertCount(0, Hilos::$db->analyticsVisitSnapshots->stagedSessions(2, 0));
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertCount(1, Hilos::$db->analyticsVisitSnapshots->stagedSessions(2, 0));
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertCount(1, Hilos::$db->analyticsVisitSnapshots->stagedSessions(2, 0));
        self::complete($pass);
        self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        self::assertSame(7, Hilos::$db->analyticsVisitHeads[1]->throughInputId);
        self::assertSame([[1, 0, 0, null, 'uncertain', []]], $this->visits(1));
    }

    /** A chain of moves needs two insert batches, one transaction and two verification pages. */
    public function testOneMoveGroupCrossesTheSessionPageBoundary(): void
    {
        $writer = self::writer();
        self::complete(AnalyticsVisitPublisher::start($writer));
        Database::sql("INSERT INTO hilos_analytics_browser_session (id, session_token, first_seen_ts, last_seen_ts)
            SELECT seq, CONCAT('token-', seq), 0, 0 FROM seq_1_to_501");
        Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id, target_session_id)
            SELECT 'move', seq, seq + 1 FROM seq_1_to_500");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (501, 'tab', 'west', 0, 100)");
        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        $versions = Hilos::$db->analyticsVisitSnapshots;
        self::assertSame(range(1, 500), $versions->stagedSessions(2, 0));
        self::assertSame([501], $versions->stagedSessions(2, 500));
        self::assertSame(501, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_snapshot WHERE from_generation = 2',
            index: self::PEER)->field('n'));
        self::assertNull($versions->marker(2));
        self::complete($pass);
        self::assertSame([[1, 0, 0, 100, 'provisional', []]], $this->visits(501));
        self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
    }

    /** A move stages both versions at once. Only the last actor on the second page changes on the next liveness check. */
    public function testSessionTraceSetsCrossThePageBoundaryAndCompareEveryActor(): void
    {
        $writer = self::writer();
        $this->loadDisputedPair();
        $pass = AnalyticsVisitPublisher::start($writer);
        $versions = Hilos::$db->analyticsVisitSnapshots;
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertSame([1, 2], $versions->stagedSessions(1, 0));
        self::assertNull($versions->marker(1));
        self::assertTraceSet($versions->forSession(1, 1), range(1, 500));
        self::assertTraceSet($versions->forSession(2, 1), range(501, 1001));
        self::complete($pass);
        self::assertTraceSet($versions->marker(1), null);
        $reader = new AnalyticsVisitPublicationReader();
        $first = $reader->read();
        self::assertTrue($first->snapshots[1]->needsLiveness);
        self::assertTrue($first->snapshots[2]->needsLiveness);
        self::complete(AnalyticsVisitPublisher::start($writer), false);

        Database::sql('UPDATE hilos_analytics_person_event SET user_id = 1002 WHERE user_id = 1001', index: self::PEER);
        $change = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $change->step());
        self::assertSame(AnalyticsVisitStep::More, $change->step());
        self::assertSame([2], $versions->stagedSessions(3, 0));
        self::assertSame($first->snapshots[2]->id, $reader->read()->snapshots[2]->id);
        self::assertTraceSet($reader->read()->snapshots[2], range(501, 1001));
        self::assertSame(AnalyticsVisitStep::Published, $change->step());
        $next = $reader->read();
        self::assertSame($first->throughInputId, $next->throughInputId);
        self::assertSame($first->snapshots[1]->id, $next->snapshots[1]->id);
        self::assertNotSame($first->snapshots[2]->id, $next->snapshots[2]->id);
        self::assertTraceSet($next->snapshots[2], [...range(501, 1000), 1002]);
        self::complete($change, false);

        // The declared count and all remaining actors still match after the last row is lost.
        Database::sql('DELETE FROM hilos_analytics_visit_user_trace WHERE user_id = 1002', index: self::PEER);
        self::assertSame(range(501, 1000), self::storedActors($next->snapshots[2]->id));
        self::complete(AnalyticsVisitPublisher::start($writer));
        self::assertTraceSet($reader->read()->snapshots[2], [...range(501, 1000), 1002]);
    }

    /** A short second batch leaves neither session staged and the previous marker stays current. */
    public function testMissingTraceRollsBackTheWholeGroup(): void
    {
        $writer = self::writer();
        self::complete(AnalyticsVisitPublisher::start($writer));
        $this->loadDisputedPair();
        Hilos::$db->analyticsVisitUserTraces->setActionsClass(VisitShortTraceActions::class);
        $pass = AnalyticsVisitPublisher::start($writer);
        try {
            $pass->step();
            self::fail('An incomplete set of participants committed.');
        } catch (ValidationException $failure) {
            self::assertSame('The staged visit participants do not match the expected count.', $failure->getMessage());
        }
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame(AnalyticsVisitPublisher::FAILED, Hilos::$db->analyticsVisitHeads[1]->phase);
        $versions = Hilos::$db->analyticsVisitSnapshots;
        self::assertSame(1, $versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1])->fromGeneration);
        self::assertNull($versions->marker(2));
        self::assertSame([], $versions->stagedSessions(2, 0));
        self::assertSame([], Database::sql('SELECT id FROM hilos_analytics_visit_user_trace', index: self::PEER)->rows());
    }

    /** An older disputed version without a count needs replacement even when no actor has a trace. */
    public function testUncollectedActorsDifferFromAnEmptySet(): void
    {
        $writer = self::writer();
        $this->load('dispute', self::disputedTabs('one'));
        self::complete(AnalyticsVisitPublisher::start($writer));
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $empty = $versions->forSession(1, 1);
        self::assertTraceSet($empty, []);
        self::complete(AnalyticsVisitPublisher::start($writer), false);
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET user_trace_count = NULL WHERE id = ?', [$empty->id], index: self::PEER);
        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertNull($versions->forSession(1, 1)->userTraceCount);
        self::assertTraceSet($versions->forSession(1, 3), []);
        self::complete($pass);
        self::assertNotSame($empty->id, $versions->forSession(1, 3)->id);
        self::complete(AnalyticsVisitPublisher::start($writer), false);
    }

    /** Two holds and 498 actors fill one step, both before and after the switch. Each cleanup loses its cursor. */
    public function testTraceCleanupResumesWithoutTouchingThePublishedSet(): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $this->load('tab', [
            AnalyticsJournalRecord::wsConnectionOpen('tab', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('tab', 'first', null, null, 0),
            AnalyticsJournalRecord::pageSessionOpen(self::PAGE, 'tab', 'home', null, 10,
                new AnalyticsPageView(self::OPENING, AnalyticsPageViewKind::Open, 0)),
        ]);
        Database::sql('INSERT INTO hilos_analytics_person_event (browser_session_id, user_id, event_kind, created_ts)
            SELECT 1, seq, ?, 0 FROM seq_1_to_501', [AnalyticsPersonEvent::PAGE_OPEN]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        self::assertTraceSet($reader->read()->snapshots[1], null);
        $this->load('return', [
            AnalyticsJournalRecord::wsConnectionOpen('later', null, 90_000),
            AnalyticsJournalRecord::wsConnectionAttach('later', 'first', null, null, 90_000),
            AnalyticsJournalRecord::wsConnectionClose('later', 91_000),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $old = $reader->read()->snapshots[1];
        self::assertTraceSet($old, range(1, 501));
        self::assertSame(2, iterator_count(Hilos::$db->analyticsVisitHolds->forSnapshot($old->id)));

        $this->load('late', [AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
            'first', 502, null, null, AnalyticsPersonEvent::PAGE_OPEN, null, 'home', null, null, 5,
        ))]);
        $interrupted = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $interrupted->step());
        $future = $versions->forSession(1, 3);
        self::assertTraceSet($future, range(1, 502));
        self::assertSame(2, iterator_count(Hilos::$db->analyticsVisitHolds->forSnapshot($future->id)));
        self::assertNull($versions->marker(3));
        self::assertSame($old->id, $reader->read()->snapshots[1]->id);
        self::assertTraceSet($reader->read()->snapshots[1], range(1, 501));

        $recover = AnalyticsVisitPublisher::start(self::writer(2));
        self::assertSame(AnalyticsVisitStep::More, $recover->step());
        self::assertSame(0, iterator_count(Hilos::$db->analyticsVisitHolds->forSnapshot($future->id)));
        self::assertSame(range(499, 502), self::storedActors($future->id));
        self::assertSame(3, $reader->read()->snapshots[1]->untilGeneration);
        self::assertTraceSet($reader->read()->snapshots[1], range(1, 501));
        $resume = AnalyticsVisitPublisher::start(self::writer(3));
        self::assertSame(AnalyticsVisitStep::More, $resume->step());
        self::assertSame([], self::storedActors($future->id));
        self::assertArrayNotHasKey($future->id, $versions);
        self::assertSame(AnalyticsVisitStep::More, $resume->step());
        self::assertNull($reader->read()->snapshots[1]->untilGeneration);
        do {
            $step = $resume->step();
        } while ($step === AnalyticsVisitStep::More);
        self::assertSame(AnalyticsVisitStep::Published, $step);
        $current = $reader->read()->snapshots[1];
        self::assertNotSame($old->id, $current->id);
        self::assertTraceSet($current, range(1, 502));
        self::assertSame(range(1, 501), self::storedActors($old->id));
        self::assertSame(AnalyticsVisitStep::More, $resume->step());
        self::assertSame([499, 500, 501], self::storedActors($old->id));
        self::assertArrayHasKey($old->id, $versions);
        self::assertTraceSet($reader->read()->snapshots[1], range(1, 502));
        self::complete(AnalyticsVisitPublisher::start(self::writer(4)), false);
        self::assertArrayNotHasKey($old->id, $versions);
        self::assertSame([], self::storedActors($old->id));
        self::assertSame($current->id, $reader->read()->snapshots[1]->id);
        self::assertTraceSet($reader->read()->snapshots[1], range(1, 502));
    }

    /** Fail first on the second anchor insert and then after the holds and the previous version's end have been written. */
    public function testBatchRollbackThenRestartRestoresTheUpperBoundInPortions(): void
    {
        $writer = self::writer();
        Database::sql("INSERT INTO hilos_analytics_browser_session (session_token, first_seen_ts, last_seen_ts) VALUES ('first', 0, 0)");
        self::complete(AnalyticsVisitPublisher::start($writer));
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            SELECT 1, CONCAT('tab-', seq), 'west', 0, 100 FROM seq_1_to_501");
        Database::sql('INSERT INTO hilos_analytics_person_event (browser_session_id, session_id, user_id, event_kind, created_ts)
            SELECT 1, 8, 9, ?, 0 FROM seq_1_to_501', [AnalyticsPersonEvent::SIGN_IN]);
        Database::sql("INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id) VALUES (7, 'session', 1)");
        Database::sql('ALTER TABLE hilos_analytics_visit_anchor ADD CONSTRAINT hold_last CHECK (connection_id < 501)');
        $pass = AnalyticsVisitPublisher::start($writer);
        try {
            $pass->step();
            self::fail('The last anchor was accepted');
        } catch (DatabaseRuntimeException $failure) {
            self::assertStringContainsString('hold_last', $failure->getMessage());
        }
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $head = Hilos::$db->analyticsVisitHeads[1];
        self::assertSame(['failed', 1, 1, 0], [$head->phase, $head->nextVisitNo, $head->publishedGeneration, $head->throughInputId]);
        self::assertSame(1, $versions->publishedMarker($head)->fromGeneration);
        self::assertCount(0, $versions->stagedSessions(2, 0));
        self::assertNull($versions->forSession(1, 1)->untilGeneration);
        foreach (['record', 'event', 'anchor'] as $table) {
            self::assertSame(0, (int)Database::sql("SELECT COUNT(*) AS n FROM hilos_analytics_visit_$table", index: self::PEER)->field('n'));
        }
        Database::sql('ALTER TABLE hilos_analytics_visit_anchor DROP CONSTRAINT hold_last');
        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertSame(3, $versions->forSession(1, 1)->untilGeneration);
        self::assertCount(1, $versions->stagedSessions(3, 0));
        self::assertSame(501, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_anchor', index: self::PEER)->field('n'));
        self::assertSame(501, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_event', index: self::PEER)->field('n'));
        self::assertSame(1, Hilos::$db->analyticsVisitHeads[1]->publishedGeneration);
        $restart = AnalyticsVisitPublisher::start(self::writer(2));
        self::assertSame(AnalyticsVisitStep::More, $restart->step());
        self::assertSame(1, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_event', index: self::PEER)->field('n'));
        self::assertSame(AnalyticsVisitStep::More, $restart->step());
        self::assertSame(AnalyticsVisitStep::More, $restart->step());
        self::assertCount(0, $versions->stagedSessions(3, 0));
        self::assertSame(AnalyticsVisitStep::More, $restart->step());
        self::assertNull($versions->forSession(1, 1)->untilGeneration);
        self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        self::complete($restart);
        self::assertSame(4, Hilos::$db->analyticsVisitHeads[1]->publishedGeneration);
        self::assertSame(3, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        $rows = Database::sql('SELECT position, occurrence FROM hilos_analytics_visit_event ORDER BY position', index: self::PEER)->rows();
        self::assertSame(range(1, 501), array_map(intval(...), array_column($rows, 'position')));
        self::assertSame(range(0, 500), array_map(intval(...), array_column($rows, 'occurrence')));
        self::assertSame(501, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_anchor', index: self::PEER)->field('n'));

        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (1, 'earlier', 'west', -80000, -70000), (1, 'uncertain', 'west', 10, NULL), (1, 'later', 'west', 70000, 70010)");
        Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES (?, 1)', [AnalyticsVisitInputBatch::SESSION]);
        $replacement = self::writer(3);
        $dispute = AnalyticsVisitPublisher::start($replacement);
        $versions->setItemActionsClass(VisitObservedClosureActions::class);
        VisitObservedClosureActions::$onClose = static function (): void {
            self::assertSame(1002, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_hold WHERE visit_no = 2')->field('n'));
            self::assertSame([], Database::sql('SELECT id FROM hilos_analytics_visit_hold', index: self::PEER)->rows());
            self::assertSame(4, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
            self::assertSame(5, Hilos::$db->analyticsVisitSnapshots->forSession(1, 4)->untilGeneration);
            throw new ValidationException('Stop after writing the holds.');
        };
        try {
            $dispute->step();
            self::fail('The failed group committed.');
        } catch (ValidationException $failure) {
            self::assertSame('Stop after writing the holds.', $failure->getMessage());
        } finally {
            $versions->setItemActionsClass(AnalyticsVisitSnapshotActions::class);
            VisitObservedClosureActions::$onClose = null;
        }
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame([], $versions->stagedSessions(5, 0));
        self::assertSame([], Database::sql('SELECT id FROM hilos_analytics_visit_hold', index: self::PEER)->rows());
        self::assertNull($versions->forSession(1, 4)->untilGeneration);
        self::assertSame(3, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        self::assertSame(2, $this->visits(1)[0][0]);

        $interrupted = AnalyticsVisitPublisher::start($replacement);
        self::assertSame(AnalyticsVisitStep::More, $interrupted->step());
        self::assertSame(1002, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_hold', index: self::PEER)->field('n'));
        $recover = AnalyticsVisitPublisher::start(self::writer(4));
        // The new record and its anchor use two places in the first cleanup transaction.
        foreach ([504, 4, 0] as $remaining) {
            self::assertSame(AnalyticsVisitStep::More, $recover->step());
            self::assertSame($remaining, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_hold', index: self::PEER)->field('n'));
            self::assertSame(6, $versions->forSession(1, 4)->untilGeneration);
        }
        self::assertSame([], $versions->stagedSessions(6, 0));
        self::assertSame(AnalyticsVisitStep::More, $recover->step());
        self::assertNull($versions->forSession(1, 4)->untilGeneration);
        self::assertSame(4, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        self::complete($recover);
        self::assertSame([[4, 0, -80000, -70000, 'closed', []]], $this->visits(1));
        self::assertSame(1002, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_hold WHERE visit_no = 2')->field('n'));
    }

    /** Boundary occurrences straddle a page. An identical observation keeps P, a duplicate witness requires replacement. */
    public function testRepeatedDisputePublishesAndRetiresHoldsInBoundedPages(): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        $this->load('tab', [
            AnalyticsJournalRecord::wsConnectionOpen('tab', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('tab', 'first', null, null, 0),
            AnalyticsJournalRecord::pageSessionOpen(self::PAGE, 'tab', 'home', null, 10,
                new AnalyticsPageView(self::OPENING, AnalyticsPageViewKind::Open, 0)),
        ]);
        Database::sql('INSERT INTO hilos_analytics_person_event (browser_session_id, session_id, user_id, event_kind, created_ts)
            SELECT 1, 8, 9, ?, 0 FROM seq_1_to_501', [AnalyticsPersonEvent::SIGN_IN]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $first = $reader->read();
        self::assertSame([1, 1, 502], [$first->visitCount, $first->records[1][0]->visitNo, count($first->events[$first->records[1][0]->id])]);
        $cutoff = $this->load('return', [
            AnalyticsJournalRecord::wsConnectionOpen('return', null, 70_000),
            AnalyticsJournalRecord::wsConnectionAttach('return', 'first', null, null, 70_000),
            AnalyticsJournalRecord::wsConnectionClose('return', 71_000),
        ]);
        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertSame(1, $reader->read()->visitCount);
        self::assertSame(503, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_hold', index: self::PEER)->field('n'));
        self::complete($pass);
        $hidden = $reader->read();
        self::assertSame([2, $cutoff, null, [1 => []], [], []], [
            $hidden->publishedGeneration, $hidden->throughInputId, $hidden->visitCount, $hidden->records, $hidden->events, $hidden->anchors,
        ]);
        $oldId = $hidden->snapshots[1]->id;
        self::complete(AnalyticsVisitPublisher::start($writer), false);
        self::assertSame(2, $reader->read()->publishedGeneration);
        Database::sql('INSERT INTO hilos_analytics_visit_hold (snapshot_id, visit_no, participant_kind, user_id, source_key)
            SELECT snapshot_id, visit_no, participant_kind, user_id, source_key FROM hilos_analytics_visit_hold WHERE source_key = ?',
            ['boundary:0:sign_in:8:9::500'], index: self::PEER);
        $repeat = AnalyticsVisitPublisher::start(self::writer(2));
        self::assertSame(AnalyticsVisitStep::More, $repeat->step());
        self::assertSame($oldId, $reader->read()->snapshots[1]->id);
        self::assertSame(AnalyticsVisitStep::Published, $repeat->step());
        $again = $reader->read();
        self::assertSame([4, $cutoff, null, true], [$again->publishedGeneration, $again->throughInputId, $again->visitCount, $again->undecided]);
        $newId = $again->snapshots[1]->id;
        self::assertNotSame($oldId, $newId);
        $holds = iterator_to_array(Hilos::$db->analyticsVisitHolds->forSnapshot($newId), false);
        self::assertCount(503, $holds);
        self::assertSame([1, 0, 10, null], [$holds[0]->connectionId, $holds[0]->startedTs, $holds[0]->lastPresentTs, $holds[0]->sourceKey]);
        foreach (range(0, 500) as $copy) {
            $row = $holds[$copy + 1];
            self::assertSame([1, 'account', 9, null, null, null, null, 'boundary:0:sign_in:8:9::' . $copy], [
                $row->visitNo, $row->participantKind, $row->userId, $row->subjectUserId,
                $row->connectionId, $row->startedTs, $row->lastPresentTs, $row->sourceKey,
            ]);
        }
        self::assertSame('view:' . self::PAGE . ':0', $holds[502]->sourceKey);
        self::assertSame(AnalyticsVisitStep::More, $repeat->step());
        self::assertCount(4, iterator_to_array(Hilos::$db->analyticsVisitHolds->forSnapshot($oldId)));
        self::assertSame($oldId, Hilos::$db->analyticsVisitSnapshots->forSession(1, 2)->id);
        self::complete($repeat, false);
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 2));
        self::assertSame(503, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_hold', index: self::PEER)->field('n'));
        $this->load('proof', [AnalyticsJournalRecord::wsConnectionClose('tab', 10_000)]);
        self::complete(AnalyticsVisitPublisher::start(self::writer(3)));
        $settled = $reader->read();
        self::assertSame([1, 1, 1, 2], [
            $settled->visitCount, $settled->records[1][0]->visitNo, $settled->records[1][0]->viewCount,
            Hilos::$db->analyticsVisitHeads[1]->nextVisitNo,
        ]);
        self::assertSame([], Database::sql('SELECT id FROM hilos_analytics_visit_hold', index: self::PEER)->rows());
    }

    /** Each kind stores its own fields. An identical liveness observation leaves the whole result intact. */
    public function testEventShapesAndUnchangedUnknownConnection(): void
    {
        $writer = self::writer();
        $this->load('tab', [
            AnalyticsJournalRecord::wsConnectionOpen('tab', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('tab', 'first', null, null, 1),
            AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                'first', 9, null, 8, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, 0,
            )),
            AnalyticsJournalRecord::pageSessionOpen(self::PAGE, 'tab', 'home', null, 10,
                new AnalyticsPageView(self::OPENING, AnalyticsPageViewKind::Open, 0)),
            AnalyticsJournalRecord::userAction(self::FIRST, 'tab', self::PAGE, 'edit', null, 10),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(self::FIRST, AnalyticsActionActorKind::Account, 9, null, 10)),
            AnalyticsJournalRecord::pageSessionUpdate(self::PAGE, ['p' => 1], 20,
                new AnalyticsPageView(self::OPENING, AnalyticsPageViewKind::Change, 1)),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $version = Hilos::$db->analyticsVisitSnapshots->forSession(1, 1);
        self::assertTrue($version->needsLiveness);
        self::assertTrue($version->incomplete);
        $record = iterator_to_array(Hilos::$db->analyticsVisitRecords->forSnapshot($version->id))[0];
        self::assertSame(['account', 9, null, 1, 2, 'uncertain'], [
            $record->participantKind, $record->userId, $record->subjectUserId, $record->actionCount, $record->viewCount, $record->endKind,
        ]);
        $events = [];
        foreach (Hilos::$db->analyticsVisitEvents->forRecord($record->id) as $event) {
            $events[] = array_values($event->toArray(withId: false));
        }
        self::assertSame([
            [$record->id, 1, 0, 'sign_in', null, null, null, null, null, null, 8, 9, null, 0],
            [$record->id, 2, 10, 'page_open', null, null, self::PAGE, 0, self::OPENING, 'home', null, null, null, null],
            [$record->id, 3, 10, 'action', self::FIRST, 'edit', self::PAGE, null, null, 'home', null, null, null, null],
            [$record->id, 4, 20, 'page_update', null, null, self::PAGE, 1, self::OPENING, 'home', null, null, null, null],
        ], $events);
        self::complete(AnalyticsVisitPublisher::start($writer), false);
        self::assertSame(1, Hilos::$db->analyticsVisitHeads[1]->publishedGeneration);
        self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        self::assertCount(0, Hilos::$db->analyticsVisitSnapshots->stagedSessions(2, 0));
    }

    /** One changed tab bound requires a new version even when the record and cutoff agree. */
    public function testLivenessComparisonIncludesBothAnchorBoundsAndTheNumber(): void
    {
        $writer = self::writer();
        Database::sql("INSERT INTO hilos_analytics_browser_session (session_token, first_seen_ts, last_seen_ts) VALUES ('first', -20, 100)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection
            (id, browser_session_id, accept_key, node_id, opened_ts, last_present_ts, closed_ts)
            VALUES (1, 1, 'outer', 'west', -20, 100, NULL), (2, 1, 'inner', 'west', -10, 0, 0)");
        self::complete(AnalyticsVisitPublisher::start($writer));
        $version = Hilos::$db->analyticsVisitSnapshots->forSession(1, 1);
        self::assertTrue($version->needsLiveness);
        $record = iterator_to_array(Hilos::$db->analyticsVisitRecords->forSnapshot($version->id))[0];
        $fresh = (new AnalyticsVisitBuild())->calculate(AnalyticsVisitInput::capture(null), 1, 0);
        self::assertNull($fresh->histories[1]->visits[0]->visitNo);
        self::assertFalse($record->matchesPlan($fresh->histories[1]->visits[0]));

        foreach ([[-9, 0], [-10, -1]] as [$start, $end]) {
            Database::sql('UPDATE hilos_analytics_visit_anchor SET started_ts = ?, last_present_ts = ? WHERE connection_id = 2',
                [$start, $end], index: self::PEER);
            self::complete(AnalyticsVisitPublisher::start($writer));
            self::assertSame(0, Hilos::$db->analyticsVisitHeads[1]->throughInputId);
            self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
            $bounds = Database::sql('SELECT started_ts, last_present_ts FROM hilos_analytics_visit_anchor WHERE connection_id = 2',
                index: self::PEER)->rows();
            self::assertCount(1, $bounds);
            self::assertSame([-10, 0], array_map(intval(...), array_values($bounds[0])));
        }
        self::complete(AnalyticsVisitPublisher::start($writer), false);
        self::assertSame(3, Hilos::$db->analyticsVisitHeads[1]->publishedGeneration);
    }

    /** Only explicit time coverage changes the end, including when a replacement has lost that proof. */
    public function testCoverageChangesWithoutANewInputId(): void
    {
        $writer = self::writer();
        $cutoff = $this->load('short', [
            AnalyticsJournalRecord::wsConnectionOpen('tab', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('tab', 'first', null, null, 1),
            AnalyticsJournalRecord::wsConnectionClose('tab', 10),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        self::assertNull(Hilos::$db->analyticsVisitHeads[1]->coveredThroughTs);
        self::assertSame([[1, 0, 0, 10, 'provisional', []]], $this->visits(1));
        self::complete(AnalyticsVisitPublisher::start($writer, 60100));
        self::assertSame(60100, Hilos::$db->analyticsVisitHeads[1]->coveredThroughTs);
        self::assertSame([[1, 0, 0, 10, 'closed', []]], $this->visits(1));
        self::assertFalse(Hilos::$db->analyticsVisitSnapshots->forSession(1, 2)->hasProvisional);
        self::complete(AnalyticsVisitPublisher::start(self::writer(2)));
        self::assertNull(Hilos::$db->analyticsVisitHeads[1]->coveredThroughTs);
        self::assertSame($cutoff, Hilos::$db->analyticsVisitHeads[1]->throughInputId);
        self::assertSame([[1, 0, 0, 10, 'provisional', []]], $this->visits(1));
    }

    /** Losing a staged session before the switch cannot manufacture an empty result. */
    public function testMissingPartPreventsSwitch(): void
    {
        $writer = self::writer();
        Database::sql("INSERT INTO hilos_analytics_browser_session (session_token, first_seen_ts, last_seen_ts) VALUES ('one', 0, 0)");
        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertCount(1, Hilos::$db->analyticsVisitSnapshots->stagedSessions(1, 0));
        Database::sql('DELETE FROM hilos_analytics_visit_snapshot', index: self::PEER);
        try {
            $pass->step();
            self::fail('An incomplete generation became ready');
        } catch (ValidationException $failure) {
            self::assertStringContainsString('incomplete', $failure->getMessage());
        }
        self::assertSame('failed', Hilos::$db->analyticsVisitHeads[1]->phase);
        self::assertNull(Hilos::$db->analyticsVisitHeads[1]->publishedGeneration);
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->marker(1));
        self::complete(AnalyticsVisitPublisher::start($writer));
    }

    /** One actor occurs in both sources, another only in attempts. A move joins the sessions for the first pass. */
    private function loadDisputedPair(): void
    {
        $this->load('pair', [
            ...self::disputedTabs('one'),
            ...self::disputedTabs('two'),
            AnalyticsJournalRecord::userAction(self::FIRST, 'lost-one', null, 'edit', null, 10),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(self::FIRST, AnalyticsActionActorKind::Account, 500, null, 10)),
            AnalyticsJournalRecord::userAction(self::SECOND, 'lost-two', null, 'save', null, 10),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(self::SECOND, AnalyticsActionActorKind::Account, 501, null, 10)),
        ]);
        Database::sql('INSERT INTO hilos_analytics_person_event (browser_session_id, user_id, event_kind, created_ts)
            SELECT 1, seq, ?, 0 FROM seq_1_to_500 UNION ALL SELECT 2, 501 + seq, ?, 0 FROM seq_1_to_500',
            [AnalyticsPersonEvent::PAGE_OPEN, AnalyticsPersonEvent::PAGE_OPEN]);
        Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id, target_session_id)
            VALUES (?, 1, 2)', [AnalyticsVisitInputBatch::MOVE]);
    }

    /**
     * @param string $session Browser token
     * @return list<array<string, mixed>> Two openings with an unknown gap
     */
    private static function disputedTabs(string $session): array
    {
        return [
            AnalyticsJournalRecord::wsConnectionOpen('lost-' . $session, null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('lost-' . $session, $session, null, null, 0),
            AnalyticsJournalRecord::wsConnectionOpen('back-' . $session, null, 90_000),
            AnalyticsJournalRecord::wsConnectionAttach('back-' . $session, $session, null, null, 90_000),
            AnalyticsJournalRecord::wsConnectionClose('back-' . $session, 91_000),
        ];
    }

    /**
     * @param AnalyticsVisitSnapshot $version Staged or published version
     * @param ?list<int> $expected Distinct actors, null for a marker or a decided history
     */
    private static function assertTraceSet(AnalyticsVisitSnapshot $version, ?array $expected): void
    {
        self::assertSame($expected !== null, $version->undecided);
        self::assertSame($expected === null ? null : count($expected), $version->userTraceCount);
        self::assertSame($expected ?? [], self::storedActors($version->id));
    }

    /**
     * @param int $snapshotId Session version
     * @return list<int> Committed actor ids as seen by a second connection
     */
    private static function storedActors(int $snapshotId): array
    {
        return array_map(intval(...), array_column(Database::sql(
            'SELECT user_id FROM hilos_analytics_visit_user_trace WHERE snapshot_id = ? ORDER BY user_id',
            [$snapshotId], index: self::PEER,
        )->rows(), 'user_id'));
    }

    /**
     * @param string $file Receipt name
     * @param list<array<string, mixed>> $records Journal file contents
     * @return int Last accepted mark of this file
     */
    private function load(string $file, array $records): int
    {
        $outcome = new AnalyticsJournalLoader(new AnalyticsStore())->load('west', $file, array_map(AnalyticsJournalRecord::encode(...), $records));
        self::assertSame([], $outcome->skipped);
        self::assertNotNull($outcome->visitInputId);
        return $outcome->visitInputId;
    }

    /**
     * @param int $sessionId Surviving session
     * @return list<array> Visible visit numbers, counts, bounds, ends and action keys
     */
    private function visits(int $sessionId): array
    {
        $head = Hilos::$db->analyticsVisitHeads[1];
        $marker = Hilos::$db->analyticsVisitSnapshots->publishedMarker($head);
        self::assertNotNull($marker);
        $version = Hilos::$db->analyticsVisitSnapshots->forSession($sessionId, $marker->fromGeneration);
        self::assertNotNull($version);
        $visits = [];
        foreach (Hilos::$db->analyticsVisitRecords->forSnapshot($version->id) as $record) {
            $keys = [];
            foreach (Hilos::$db->analyticsVisitEvents->forRecord($record->id) as $event) {
                $keys[] = $event->actionKey;
            }
            $visits[] = [$record->visitNo, $record->actionCount, $record->startedTs, $record->endedTs, $record->endKind, $keys];
        }
        return $visits;
    }
}

/** Inspect both connections when the last write of the group has reached PRIMARY. */
final class VisitObservedClosureActions extends AnalyticsVisitSnapshotActions
{
    public static ?Closure $onClose = null;

    /** @param ?int $generation Exclusive upper bound */
    public function setUntil(?int $generation): void
    {
        parent::setUntil($generation);
        (self::$onClose)();
    }
}

/** Simulate a writer that omitted the second page of one history. */
final class VisitShortTraceActions extends AnalyticsVisitUserTracesActions
{
    /**
     * @param int $snapshotId Undecided session version
     * @param int ...$userIds Actors calculated for this version
     */
    public function stage(int $snapshotId, int ...$userIds): void
    {
        parent::stage($snapshotId, ...array_slice($userIds, 0, 500));
    }
}
