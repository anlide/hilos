<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsPageViewKind;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\AnalyticsVisitBuild;
use Hilos\Core\Analytics\AnalyticsVisitEnd;
use Hilos\Core\Analytics\AnalyticsVisitEventKind;
use Hilos\Core\Analytics\AnalyticsVisitGroup;
use Hilos\Core\Analytics\AnalyticsVisitInput;
use Hilos\Core\Analytics\AnalyticsVisitInputBatch;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseNames;
use Hilos\Database\View\Collection\DbCollection;
use Hilos\Hilos;

/** Exercises the raw input and the mounted visit collections against the shipped schema. */
final class AnalyticsVisitBuildIntegrationTest extends AnalyticsSchemaIntegrationTestCase
{
    private const int PEER = 2;

    private ?HilosDbContext $previousDb;
    private ?BrowserContext $previousBrowser;

    /** @var class-string<Hilos> Facade active before the test */
    private string $previousApp;

    /** Mount the analytics collections without changing project registration. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        $this->previousBrowser = Hilos::$browser;
        $this->previousApp = Hilos::appClass();
        AnalyticsVisitBuildHilos::initBrowser();
        Hilos::$db = new class extends HilosDbContext {};
        Hilos::$db->configure();
    }

    /** Restore the original database and facade. */
    protected function tearDown(): void
    {
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Hilos::$db = $this->previousDb;
        $this->previousApp::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }
        parent::tearDown();
    }

    /** Initial sessions have no input marks. Both high water marks must stay fixed during their walks. */
    public function testFullAndIncrementalWalksUseRealIdsAcrossGapsAndExcludeGuard(): void
    {
        self::assertSame(0, AnalyticsVisitInput::latestId());
        Database::sql("INSERT INTO hilos_analytics_visit_input (id, kind) VALUES (1, 'guard')");
        $this->sessions(501);
        $full = AnalyticsVisitInput::capture(null);
        self::assertSame(0, $full->cutoffId);
        self::assertSame(501, $full->throughSessionId);
        self::assertSame([], iterator_to_array(AnalyticsVisitInput::capture(0)->candidates(0)));

        Database::sql('INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id)
            SELECT 3 * id, ?, id FROM hilos_analytics_browser_session', [AnalyticsVisitInputBatch::SESSION]);
        $incremental = AnalyticsVisitInput::capture(0);
        Database::sql("INSERT INTO hilos_analytics_browser_session VALUES (700, 'later', NULL, NULL, NULL, NULL, 0, 0)");
        Database::sql('INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id) VALUES (2000, ?, 700)',
            [AnalyticsVisitInputBatch::SESSION]);
        self::assertSame([range(1, 500), [501]], iterator_to_array($full->candidates(0)));
        self::assertSame(1503, $incremental->cutoffId);
        self::assertNull($incremental->throughSessionId);
        self::assertSame([range(1, 500), [501]], iterator_to_array($incremental->candidates(0)));
        self::assertSame([[501, 700]], iterator_to_array(AnalyticsVisitInput::capture(1500)->candidates(0)));
        self::assertFalse($incremental->hasLaterTransfer());
        self::assertSame(2000, (new AnalyticsVisitBuild())->calculate($incremental, 1, 0)->observedInputId);
    }

    /** An unattached first page and a repeated session cannot consume the next connection's work. */
    public function testRunExpansionPagesByConnectionOnTheRightNodeAndLaunch(): void
    {
        $this->sessions(501);
        Database::sql("INSERT INTO hilos_analytics_ws_run_end (id, node_id, run_key, ended_by_ts) VALUES (4, 'west', REPEAT('a',16), 100)");
        Database::sql('INSERT INTO hilos_analytics_visit_input (id, kind, run_end_id) VALUES (13, ?, 4)', [AnalyticsVisitInputBatch::RUN]);
        Database::sql("INSERT INTO hilos_analytics_ws_connection (accept_key, node_id, run_key, opened_ts)
            SELECT session_token, 'west', REPEAT('a',16), 0 FROM hilos_analytics_browser_session ORDER BY id");
        Database::sql("UPDATE hilos_analytics_ws_connection SET browser_session_id = 20 WHERE id = 501");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, run_key, opened_ts)
            VALUES (20, 'again', 'west', REPEAT('a',16), 1), (21, 'next', 'west', REPEAT('a',16), 2),
                   (22, 'other', 'east', REPEAT('a',16), 2), (23, 'new', 'west', REPEAT('b',16), 2)");
        $input = AnalyticsVisitInput::capture(0);
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, run_key, opened_ts)
            VALUES (24, 'late', 'west', REPEAT('a',16), 5)");
        self::assertSame([[], [20, 21]], iterator_to_array($input->candidates(0)));
        $history = (new AnalyticsVisitBuild())->calculate($input, 20, 0)->histories[20];
        self::assertTrue($history->incomplete);
        self::assertFalse($history->needsLiveness);
        self::assertSame(100, $history->visits[0]->visit->endedByTs);
        self::assertNull($history->visits[0]->visit->endedTs);
        self::assertSame(AnalyticsVisitEnd::UNCERTAIN, $history->visits[0]->visit->end);
    }

    /** Two token histories now overlap. A third visit moved intact to another surviving session. */
    public function testBothDirectionsOfMoveAndMergeUseOnePublishedGroup(): void
    {
        $this->sessions(8);
        Database::sql('DELETE FROM hilos_analytics_browser_session WHERE id IN (1, 2, 4)');
        Database::sql("INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id, target_session_id)
            VALUES (2, 'move', 7, 6), (7, 'merge', 1, 2), (8, 'merge', 4, 3), (12, 'merge', 2, 3),
                   (18, 'move', 3, 5), (21, 'move', 6, 5)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (id, browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (11, 3, 'one', 'west', 0, 15), (12, 3, 'two', 'west', 10, 25), (13, 5, 'three', 'west', 30, 40)");
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (id, browser_session_id, from_generation, until_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional)
            VALUES
            (31, 1, 2, NULL, 2, 0, 0, 0, 0), (32, 4, 2, NULL, 2, 0, 0, 0, 0), (33, 3, 2, 7, 2, 0, 0, 0, 0),
            (34, 3, 1, 2, 2, 0, 0, 0, 0), (35, 3, 7, NULL, 2, 0, 0, 0, 0)');
        Database::sql("INSERT INTO hilos_analytics_visit_record
            (id, snapshot_id, visit_no, participant_kind, started_ts, last_present_ts, end_kind, incomplete, view_count, action_count)
            VALUES (51, 31, 41, 'unknown', 0, 15, 'closed', 0, 0, 0), (52, 32, 42, 'unknown', 10, 25, 'closed', 0, 0, 0),
                   (53, 33, 43, 'unknown', 30, 40, 'closed', 0, 0, 0), (54, 34, 44, 'unknown', 30, 40, 'closed', 0, 0, 0),
                   (55, 35, 45, 'unknown', 30, 40, 'closed', 0, 0, 0)");
        Database::sql('INSERT INTO hilos_analytics_visit_anchor (record_id, connection_id, started_ts, last_present_ts)
            VALUES (51, 11, 0, 15), (52, 12, 10, 25), (53, 13, 30, 40), (54, 13, 30, 40), (55, 13, 30, 40)');

        $input = AnalyticsVisitInput::capture(2);
        self::assertFalse($input->hasLaterTransfer());
        Database::sql("INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id, target_session_id) VALUES (28, 'move', 5, 8)");
        self::assertTrue($input->hasLaterTransfer());
        $group = new AnalyticsVisitGroup([3, 5, 6], [1 => 3, 2 => 3, 4 => 3]);
        foreach (range(1, 6) as $seed) {
            self::assertEquals($group, $input->group($seed));
        }
        self::assertSame([3, 5, 6, 8], AnalyticsVisitInput::capture(2)->group(8)->sessions);
        $result = (new AnalyticsVisitBuild())->calculate($input, 5, 2);
        self::assertSame(21, $input->cutoffId);
        self::assertSame(28, $result->observedInputId);
        self::assertSame([3 => 33, 1 => 31, 4 => 32], $result->previousSnapshotIds);
        self::assertSame([3, 5, 6], array_keys($result->histories));
        self::assertSame(1, $result->freshCount);
        self::assertNull($result->histories[3]->visits[0]->visitNo);
        self::assertSame([11, 12], array_keys($result->histories[3]->visits[0]->anchors));
        self::assertSame(43, $result->histories[5]->visits[0]->visitNo);
        self::assertSame([], $result->histories[6]->visits);
        self::assertSame(5, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_snapshot')->field('n'));
    }

    /** The only connection still present comes after the first page of published anchors. */
    public function testOnlyTheLastOfFiveHundredAndOneAnchorsPreservesTheNumber(): void
    {
        $this->sessions(1);
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (id, browser_session_id, from_generation, until_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional)
            VALUES (1, 1, 3, NULL, 0, 0, 0, 0, 0)');
        Database::sql("INSERT INTO hilos_analytics_visit_record
            (id, snapshot_id, visit_no, participant_kind, started_ts, last_present_ts, end_kind, incomplete, view_count, action_count)
            VALUES (1, 1, 41, 'unknown', -10, 100, 'closed', 0, 0, 0)");
        Database::sql('INSERT INTO hilos_analytics_visit_anchor (record_id, connection_id, started_ts, last_present_ts)
            SELECT 1, seq, -10, IF(seq = 501, 0, 100) FROM seq_1_to_501 ORDER BY seq DESC');
        Database::sql("INSERT INTO hilos_analytics_ws_connection (id, browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (501, 1, 'last', 'west', -10, 10)");

        $result = (new AnalyticsVisitBuild())->calculate(AnalyticsVisitInput::capture(null), 1, 3);
        self::assertSame([41], array_column($result->histories[1]->visits, 'visitNo'));
        self::assertSame(0, $result->freshCount);
    }

    /** Old connection ids alone prove nothing. A matching boundary occurrence still counts. */
    public function testAnchorsWithoutBoundsNeedSeparateEventEvidence(): void
    {
        $this->sessions(1);
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (id, browser_session_id, from_generation, until_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional)
            VALUES (1, 1, 3, NULL, 0, 0, 0, 0, 0)');
        Database::sql("INSERT INTO hilos_analytics_visit_record
            (id, snapshot_id, visit_no, participant_kind, user_id, started_ts, last_present_ts, end_kind, incomplete, view_count, action_count)
            VALUES (1, 1, 41, ?, 9, 0, 10, 'closed', 0, 0, 0), (2, 1, 42, ?, 9, 80000, 80010, 'closed', 0, 0, 0)",
            [AnalyticsActionActorKind::Account->value, AnalyticsActionActorKind::Account->value]);
        Database::sql('INSERT INTO hilos_analytics_visit_anchor (record_id, connection_id) VALUES (1, 1), (2, 2)');
        Database::sql('INSERT INTO hilos_analytics_visit_event (record_id, position, created_ts, kind, session_id, user_id, occurrence)
            VALUES (1, 1, 0, ?, 7, 9, 0)', [AnalyticsVisitEventKind::SignIn->value]);
        Database::sql("INSERT INTO hilos_analytics_ws_connection (id, browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (1, 1, 'first', 'west', 0, 10), (2, 1, 'second', 'west', 80000, 80010)");
        Database::sql('INSERT INTO hilos_analytics_person_event (browser_session_id, session_id, user_id, event_kind, created_ts)
            VALUES (1, 7, 9, ?, 0)', [AnalyticsPersonEvent::SIGN_IN]);

        $result = (new AnalyticsVisitBuild())->calculate(AnalyticsVisitInput::capture(null), 1, 3);
        self::assertSame([41, null], array_column($result->histories[1]->visits, 'visitNo'));
        self::assertSame(1, $result->freshCount);
    }

    /** A merge on the second link page also reaches its own predecessor and a later move. */
    public function testMergeFanInCrossesAPageInBothDirections(): void
    {
        $this->sessions(501);
        Database::sql("INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id, target_session_id)
            SELECT id + 2, 'merge', id, 800 FROM hilos_analytics_browser_session");
        Database::sql("INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id, target_session_id)
            VALUES (2, 'merge', 700, 501), (506, 'move', 800, 900)");
        $input = AnalyticsVisitInput::capture(503);
        self::assertSame([[800]], iterator_to_array($input->candidates(0)));
        $expected = new AnalyticsVisitGroup([800, 900], array_fill_keys([...range(1, 501), 700], 800));
        self::assertEquals($expected, $input->group(900));
        self::assertEquals($expected, $input->group(700));
    }

    /** A hold can lead to a transfer and then a different hold. Neither end can use a closed or future version. */
    public function testPublishedHoldClosureCrossesPagesAndAlternatesWithTransfers(): void
    {
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (id, browser_session_id, from_generation, until_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional)
            SELECT seq, seq, 2, NULL, 0, 0, 1, 0, 0 FROM seq_1_to_505');
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (id, browser_session_id, from_generation, until_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional)
            VALUES
            (510, NULL, 3, NULL, 0, 0, 0, 0, 0), (511, 506, 1, 3, 0, 0, 1, 0, 0), (512, 507, 4, NULL, 0, 0, 1, 0, 0),
            (513, 1, 1, 2, 0, 0, 1, 0, 0), (514, 1, 4, NULL, 0, 0, 1, 0, 0), (515, 508, 3, NULL, 0, 0, 1, 0, 0)');
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET until_generation = 4 WHERE id = 1');
        Database::sql("INSERT INTO hilos_analytics_visit_hold
            (snapshot_id, visit_no, participant_kind, connection_id, started_ts, last_present_ts)
            SELECT seq, 41, 'unknown', seq, 0, 10 FROM seq_1_to_501");
        Database::sql("INSERT INTO hilos_analytics_visit_hold
            (snapshot_id, visit_no, participant_kind, connection_id, started_ts, last_present_ts) VALUES
            (502, 42, 'unknown', 502, 0, 10), (503, 42, 'unknown', 503, 0, 10),
            (504, 43, 'unknown', 504, 0, 10), (505, 43, 'unknown', 505, 0, 10),
            (510, 41, 'unknown', 510, 0, 10), (511, 41, 'unknown', 511, 0, 10), (512, 41, 'unknown', 512, 0, 10),
            (513, 44, 'unknown', 513, 0, 10), (514, 44, 'unknown', 514, 0, 10), (515, 44, 'unknown', 515, 0, 10)");
        Database::sql('INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id, target_session_id)
            VALUES (2, ?, 1, 508), (3, ?, 501, 502), (4, ?, 504, 503)',
            [AnalyticsVisitInputBatch::MOVE, AnalyticsVisitInputBatch::MERGE, AnalyticsVisitInputBatch::MOVE]);
        $input = AnalyticsVisitInput::capture(2);
        $expected = new AnalyticsVisitGroup([...range(1, 500), 502, 503, 504, 505], [501 => 502]);
        self::assertEquals($expected, $input->group(1, 3));
        self::assertEquals($expected, $input->group(505, 3));
        self::assertSame([508], $input->group(508, 3)->sessions);
        self::assertSame([1], $input->group(1, 0)->sessions);
    }

    /** The last page in each stream supplies evidence for the same earlier visit. */
    public function testAllFourStreamsCrossFiveHundredOnPrimaryAndRetainTheCommonOrder(): void
    {
        $this->sessions(501);
        Database::sql("INSERT INTO hilos_analytics_ws_connection (id, browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            SELECT id, 1, session_token, 'west', IF(id = 501, -10, 0), 100 FROM hilos_analytics_browser_session");
        Database::sql('INSERT INTO hilos_analytics_person_event (browser_session_id, session_id, user_id, event_kind, created_ts)
            SELECT 1, 8, 9, ?, -10 FROM hilos_analytics_browser_session', [AnalyticsPersonEvent::SIGN_IN]);
        Database::sql("INSERT INTO hilos_analytics_page (page_name, created_ts) VALUES ('home', 0)");
        Database::sql("INSERT INTO hilos_analytics_page_session (session_key, ws_connection_id, page_id, opened_ts)
            VALUES (REPEAT('p',16), 1, 1, 0)");
        Database::sql("INSERT INTO hilos_analytics_page_view (page_key, view_no, page_opening_key, page_view_kind, created_ts)
            SELECT REPEAT('p',16), id - 1, REPEAT('q',16), IF(id = 1, ?, ?), 10 FROM hilos_analytics_browser_session ORDER BY id DESC",
            [AnalyticsPageViewKind::Open->value, AnalyticsPageViewKind::Change->value]);
        Database::sql("INSERT INTO hilos_analytics_action_name (name, created_ts) VALUES ('save', 0)");
        Database::sql("INSERT INTO hilos_analytics_user_action (action_key, ws_connection_id, action_name_id, created_ts, page_key)
            SELECT UNHEX(LPAD(HEX(id), 32, '0')), 1, 1, 10, REPEAT('p',16) FROM hilos_analytics_browser_session ORDER BY id DESC");
        Database::sql('INSERT INTO hilos_analytics_user_action_actor (action_key, actor_kind, user_id, created_ts)
            SELECT action_key, ?, 9, 20 FROM hilos_analytics_user_action', [AnalyticsActionActorKind::Account->value]);
        Database::sql("INSERT INTO hilos_analytics_user_action (action_key, ws_connection_id, action_name_id, created_ts)
            VALUES (REPEAT('z',16), 1, 1, 50)");
        Database::sql("INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id) VALUES (21, 'session', 1)");

        $this->connectPeer();
        Database::useConnection(self::PEER);
        Database::transactionStart(self::PEER);
        try {
            Database::sql('DELETE FROM hilos_analytics_visit_input');
            Database::sql('DELETE FROM hilos_analytics_person_event');
            Database::sql('DELETE FROM hilos_analytics_ws_connection');
            $input = AnalyticsVisitInput::capture(0);
            $result = (new AnalyticsVisitBuild())->calculate($input, 1, 0);
            self::assertSame(self::PEER, Database::getCurrentIndex());
        } finally {
            Database::transactionRollback(self::PEER);
            Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        }

        self::assertSame(21, $input->cutoffId);
        self::assertSame(21, $result->observedInputId);
        self::assertSame(1, $result->freshCount);
        $history = $result->histories[1];
        self::assertFalse($history->incomplete);
        self::assertFalse($history->undecided);
        self::assertSame([], $history->userIds);
        self::assertTrue($history->hasProvisional);
        self::assertFalse($history->needsLiveness);
        self::assertCount(1, $history->visits);
        $plan = $history->visits[0];
        self::assertSame([501, ...range(1, 500)], array_keys($plan->anchors));
        self::assertSame(-10, $plan->visit->startedTs);
        self::assertSame(100, $plan->visit->endedTs);
        self::assertSame(9, $plan->visit->participant->userId);
        self::assertSame(501, $plan->actionCount);
        self::assertSame(501, $plan->viewCount);
        $events = iterator_to_array($plan->events());
        self::assertSame(range(1, 1503), array_keys($events));
        self::assertSame(500, $events[501]->occurrence);
        self::assertSame(AnalyticsVisitEventKind::PageOpen, $events[502]->fact->kind);
        self::assertSame(0, $events[502]->positionInMillisecond);
        self::assertSame(AnalyticsVisitEventKind::Action, $events[503]->fact->kind);
        self::assertSame(str_pad('1', 32, '0', STR_PAD_LEFT), $events[503]->sourceKey);
        self::assertSame(500, $events[1503]->fact->viewNo);
        self::assertFalse((new AnalyticsVisitBuild())->calculate($input, 1, 0, 60_100)->histories[1]->hasProvisional);
    }

    /** A run end bounds the missing close. One independent visit remains definite on either reading. */
    public function testDisputedAlternativesStayOutOfNumberingUntilTheGapIsProven(): void
    {
        $this->sessions(2);
        Database::sql("INSERT INTO hilos_analytics_ws_run_end (node_id, run_key, ended_by_ts) VALUES ('west', REPEAT('a',16), 60000)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection
            (browser_session_id, accept_key, node_id, run_key, opened_ts, last_present_ts, closed_ts) VALUES
            (1, 'first', 'west', REPEAT('a',16), -1000, 0, NULL), (1, 'return', 'east', NULL, 90000, 91000, 91000),
            (1, 'later', 'east', NULL, 200000, 200100, 200100), (2, 'unknown', 'west', NULL, 10, 15, NULL)");
        $input = AnalyticsVisitInput::capture(null);
        $build = new AnalyticsVisitBuild();
        $result = $build->calculate($input, 1, 0);
        $history = $result->histories[1];
        self::assertSame(0, $result->observedInputId);
        self::assertSame(1, $result->freshCount);
        self::assertTrue($history->undecided);
        self::assertTrue($history->incomplete);
        self::assertSame(200000, $history->visits[0]->visit->startedTs);
        self::assertNull($history->visits[0]->visit->participant);
        self::assertSame(0, $history->visits[0]->actionCount);
        self::assertSame(0, $history->visits[0]->viewCount);
        Database::sql('UPDATE hilos_analytics_ws_connection SET last_present_ts = 40000 WHERE id = 1');
        $settled = $build->calculate($input, 1, 0);
        self::assertSame(2, $settled->freshCount);
        self::assertFalse($settled->histories[1]->undecided);
        self::assertTrue($settled->histories[1]->visits[0]->visit->incomplete);
        self::assertSame([1, 2], array_keys($settled->histories[1]->visits[0]->anchors));
        $unknown = $build->calculate($input, 2, 0)->histories[2];
        self::assertTrue($unknown->needsLiveness);
        self::assertNull($unknown->visits[0]->visit->endedByTs);
    }

    /** A move connects two disputed histories. The first page ends inside one session, on an actor present in both sources. */
    public function testDisputedHistoriesKeepDistinctActorsAcrossPagesAndSessionsWithoutDefiniteVisits(): void
    {
        $this->sessions(3);
        Database::sql('INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id, target_session_id)
            VALUES (2, ?, 4, 1), (3, ?, 1, 2)', [AnalyticsVisitInputBatch::MERGE, AnalyticsVisitInputBatch::MOVE]);
        Database::sql("INSERT INTO hilos_analytics_ws_run_end (node_id, run_key, ended_by_ts) VALUES ('west', REPEAT('a',16), 60000)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection
            (id, browser_session_id, accept_key, node_id, run_key, opened_ts, last_present_ts, closed_ts) VALUES
            (11, 1, 'lost-one', 'west', REPEAT('a',16), -1000, 0, NULL), (12, 1, 'back-one', 'east', NULL, 90000, 91000, 91000),
            (21, 2, 'lost-two', 'west', REPEAT('a',16), -1000, 0, NULL), (22, 2, 'back-two', 'east', NULL, 90000, 91000, 91000),
            (23, 2, 'pending', NULL, NULL, 0, NULL, NULL)");
        Database::sql('INSERT INTO hilos_analytics_person_event (browser_session_id, user_id, event_kind, created_ts)
            SELECT 1, seq, ?, -500 FROM seq_1_to_501 ORDER BY seq DESC', [AnalyticsPersonEvent::PAGE_OPEN]);
        Database::sql('INSERT INTO hilos_analytics_person_event (browser_session_id, user_id, subject_user_id, event_kind, created_ts)
            VALUES (1, 1, NULL, ?, -400), (1, 0, NULL, ?, -400), (1, 9007199254740992, NULL, ?, -400),
                   (2, 1, 81, ?, -400), (2, 9007199254740991, NULL, ?, -400), (3, 73, NULL, ?, -400)',
            array_fill(0, 6, AnalyticsPersonEvent::PAGE_OPEN));
        Database::sql("INSERT INTO hilos_analytics_action_name (name, created_ts) VALUES ('save', 0)");
        Database::sql("INSERT INTO hilos_analytics_user_action (action_key, ws_connection_id, action_name_id, created_ts)
            VALUES (REPEAT('a',16), 11, 1, -100), (REPEAT('b',16), 21, 1, -100), (REPEAT('c',16), 23, 1, 10),
                   (REPEAT('d',16), 23, 1, 20), (REPEAT('e',16), 23, 1, 30), (REPEAT('f',16), 23, 1, 40), (REPEAT('g',16), 23, 1, 50)");
        Database::sql("INSERT INTO hilos_analytics_user_action_actor (action_key, actor_kind, user_id, subject_user_id, created_ts)
            VALUES (REPEAT('a',16), ?, 500, NULL, -100), (REPEAT('b',16), ?, 9, 82, -100), (REPEAT('c',16), ?, 7, NULL, 10),
                   (REPEAT('d',16), ?, 83, NULL, 20), (REPEAT('e',16), 'conflict', 84, NULL, 30),
                   (REPEAT('f',16), ?, 0, NULL, 40), (REPEAT('g',16), ?, 9007199254740992, NULL, 50)", [
                AnalyticsActionActorKind::Account->value, AnalyticsActionActorKind::Takeover->value, AnalyticsActionActorKind::Account->value,
                AnalyticsActionActorKind::Guest->value, AnalyticsActionActorKind::Account->value, AnalyticsActionActorKind::Account->value,
            ]);

        $histories = (new AnalyticsVisitBuild())->calculate(AnalyticsVisitInput::capture(0), 4, 0)->histories;
        self::assertSame([1, 2], array_keys($histories));
        self::assertTrue($histories[1]->undecided);
        self::assertSame([], $histories[1]->visits);
        self::assertSame(range(1, 501), $histories[1]->userIds);
        self::assertTrue($histories[2]->undecided);
        self::assertSame([], $histories[2]->visits);
        self::assertSame([1, 7, 9, 9007199254740991], $histories[2]->userIds);
    }

    /** Page visible versions by session and each child stream by its own ordered key. */
    public function testPublishedCursorsIncludeRechecksButExcludeTheMarkerAndOtherGenerations(): void
    {
        $this->sessions(501);
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (id, browser_session_id, from_generation, until_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional)
            SELECT id, id, 3, NULL, 0, 0, 0, id IN (1, 501), id = 2 FROM hilos_analytics_browser_session');
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (id, browser_session_id, from_generation, until_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional)
            VALUES
            (510, NULL, 3, NULL, 0, 0, 0, 0, 0), (511, 502, 1, 3, 0, 0, 0, 1, 0), (512, 503, 4, NULL, 0, 0, 0, 1, 0)');
        $incremental = AnalyticsVisitInput::capture(0);
        self::assertSame([[1, 501]], iterator_to_array($incremental->candidates(3)));
        self::assertSame([[1, 2, 501]], iterator_to_array($incremental->candidates(3, true)));
        self::assertSame([range(1, 500), [501], range(1, 500), [501]], iterator_to_array(AnalyticsVisitInput::capture(null)->candidates(3)));

        Database::sql("INSERT INTO hilos_analytics_visit_record
            (id, snapshot_id, visit_no, participant_kind, started_ts, last_present_ts, end_kind, incomplete, view_count, action_count)
            SELECT id, 1, 502 - id, 'unknown', 0, 10, 'closed', 0, 0, 0 FROM hilos_analytics_browser_session");
        Database::sql('INSERT INTO hilos_analytics_visit_anchor (record_id, connection_id)
            SELECT 1, 502 - id FROM hilos_analytics_browser_session');
        Database::sql("INSERT INTO hilos_analytics_visit_event (record_id, position, created_ts, kind, page_key, view_no)
            SELECT 1, 502 - id, 5, ?, REPEAT('a',32), 501 - id FROM hilos_analytics_browser_session",
            [AnalyticsVisitEventKind::PageUpdate->value]);
        $numbers = $connections = $positions = [];
        foreach (Hilos::$db->analyticsVisitRecords->forSnapshot(1) as $record) {
            $numbers[] = $record->visitNo;
        }
        foreach (Hilos::$db->analyticsVisitAnchors->forRecord(1) as $anchor) {
            $connections[] = $anchor->connectionId;
        }
        foreach (Hilos::$db->analyticsVisitEvents->forRecord(1) as $event) {
            $positions[] = $event->position;
        }
        self::assertSame(range(1, 501), $numbers);
        self::assertSame(range(1, 501), $connections);
        self::assertSame(range(1, 501), $positions);

        // An undecided version stored before its people were collected differs from one proven to have none.
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET undecided = 1, user_trace_count = IF(id = 4, 0, NULL) WHERE id IN (3, 4)');
        $versions = Hilos::$db->analyticsVisitSnapshots;
        self::assertSame([true, null], [$versions->forSession(3, 3)->undecided, $versions->forSession(3, 3)->userTraceCount]);
        self::assertSame([true, 0], [$versions->forSession(4, 3)->undecided, $versions->forSession(4, 3)->userTraceCount]);

        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (id, browser_session_id, from_generation, until_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional)
            VALUES (513, 1, 2, NULL, 0, 0, 0, 0, 0)');
        $this->expectException(ValidationException::class);
        Hilos::$db->analyticsVisitSnapshots->forSession(1, 3);
    }

    /** Source coordinates on former sessions survive a merge, even with no shared connection interval. */
    public function testOldEventsIdentifyVisitsByBoundaryOccurrenceViewAndAttempt(): void
    {
        $this->sessions(1);
        Database::sql("INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id, target_session_id) VALUES (9, 'merge', 2, 1)");
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (id, browser_session_id, from_generation, until_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional)
            VALUES (1, 2, 3, NULL, 0, 0, 0, 0, 0)');
        Database::sql("INSERT INTO hilos_analytics_visit_record
            (id, snapshot_id, visit_no, participant_kind, started_ts, last_present_ts, end_kind, incomplete, view_count, action_count)
            VALUES (1, 1, 14, 'account', 0, 10, 'closed', 0, 0, 0), (2, 1, 13, 'account', 80000, 80010, 'closed', 0, 1, 0),
                   (3, 1, 12, 'account', 160000, 160010, 'closed', 0, 0, 1)");
        Database::sql("INSERT INTO hilos_analytics_visit_event
            (record_id, position, created_ts, kind, session_id, user_id, occurrence, page_key, view_no, action_key) VALUES
            (1, 1, 0, ?, 7, 9, 0, NULL, NULL, NULL), (2, 1, 80005, ?, NULL, NULL, NULL, LOWER(HEX(REPEAT('p',16))), 0, NULL),
            (3, 1, 160005, ?, NULL, NULL, NULL, NULL, NULL, LOWER(HEX(REPEAT('a',16))))",
            [AnalyticsVisitEventKind::SignIn->value, AnalyticsVisitEventKind::PageOpen->value, AnalyticsVisitEventKind::Action->value]);
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (1, 'first', 'west', 0, 10), (1, 'second', 'west', 80000, 80010), (1, 'third', 'west', 160000, 160010)");
        Database::sql('INSERT INTO hilos_analytics_person_event (browser_session_id, session_id, user_id, event_kind, created_ts)
            VALUES (1, 7, 9, ?, 0)', [AnalyticsPersonEvent::SIGN_IN]);
        Database::sql("INSERT INTO hilos_analytics_page (page_name, created_ts) VALUES ('home', 80000)");
        Database::sql("INSERT INTO hilos_analytics_page_session (session_key, ws_connection_id, page_id, opened_ts)
            VALUES (REPEAT('p',16), 2, 1, 80005)");
        Database::sql("INSERT INTO hilos_analytics_page_view (page_key, view_no, page_opening_key, page_view_kind, created_ts)
            VALUES (REPEAT('p',16), 0, REPEAT('q',16), ?, 80005)", [AnalyticsPageViewKind::Open->value]);
        Database::sql("INSERT INTO hilos_analytics_action_name (name, created_ts) VALUES ('save', 0)");
        Database::sql("INSERT INTO hilos_analytics_user_action (action_key, ws_connection_id, action_name_id, created_ts)
            VALUES (REPEAT('a',16), 3, 1, 160005)");
        Database::sql("INSERT INTO hilos_analytics_user_action_actor (action_key, actor_kind, user_id, created_ts)
            VALUES (REPEAT('a',16), ?, 9, 160005)", [AnalyticsActionActorKind::Account->value]);

        $input = AnalyticsVisitInput::capture(0);
        $build = new AnalyticsVisitBuild();
        $result = $build->calculate($input, 1, 3);
        self::assertSame([14, 13, 12], array_column($result->histories[1]->visits, 'visitNo'));
        self::assertSame(0, $result->freshCount);
        Database::sql('UPDATE hilos_analytics_visit_event SET occurrence = 1 WHERE record_id = 1');
        self::assertSame([null, 13, 12], array_column($build->calculate($input, 1, 3)->histories[1]->visits, 'visitNo'));

        Database::sql('DELETE FROM hilos_analytics_visit_record');
        Database::sql("INSERT INTO hilos_analytics_visit_hold (snapshot_id, visit_no, participant_kind, user_id, source_key)
            VALUES (1, 14, 'account', 9, ?), (1, 13, 'account', 9, ?), (1, 12, 'account', 9, ?)", [
                'boundary:0:sign_in:7:9::1', 'view:' . bin2hex(str_repeat('p', 16)) . ':0', 'action:' . bin2hex(str_repeat('a', 16)),
            ]);
        self::assertSame([null, 13, 12], array_column($build->calculate($input, 1, 3)->histories[1]->visits, 'visitNo'));
        Database::sql("UPDATE hilos_analytics_visit_hold SET source_key = 'boundary:0:sign_in:7:9::0' WHERE visit_no = 14");
        $restored = $build->calculate($input, 1, 3);
        self::assertSame([14, 13, 12], array_column($restored->histories[1]->visits, 'visitNo'));
        self::assertSame(0, $restored->freshCount);
        self::assertSame([], $restored->histories[1]->holds);
    }

    /** A missing takeover target or an unfinished interval cannot be silently reinterpreted during a restart. */
    public function testHeldRowsRequireTheOriginalParticipantAndOneCompleteWitness(): void
    {
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (id, browser_session_id, from_generation, until_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional)
            VALUES (1, 1, 3, NULL, 0, 0, 1, 0, 0)');
        Database::sql('INSERT INTO hilos_analytics_visit_hold
            (snapshot_id, visit_no, participant_kind, user_id, connection_id, started_ts, last_present_ts)
            VALUES (1, 41, ?, 9, 1, 0, 10)', [AnalyticsActionActorKind::Takeover->value]);
        $input = AnalyticsVisitInput::capture(0);
        $build = new AnalyticsVisitBuild();
        try {
            $build->calculate($input, 1, 3);
            self::fail('An incomplete takeover became an unknown participant.');
        } catch (ValidationException $failure) {
            self::assertStringContainsString('participant', $failure->getMessage());
        }
        Database::sql('UPDATE hilos_analytics_visit_hold SET subject_user_id = 11, last_present_ts = NULL');
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('exactly one connection interval or event key');
        $build->calculate($input, 1, 3);
    }

    /** A second connection commits after the mark read and before the fact pages, within one synchronous step. */
    public function testConcurrentCommitCannotSplitTheReadingAndTheGuardCheckSeesALateMerge(): void
    {
        $this->sessions(2);
        $this->connectPeer();
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (1, 'tab', 'west', 0, 10)");
        Database::sql("INSERT INTO hilos_analytics_ws_run_end (node_id, run_key, ended_by_ts) VALUES ('west', REPEAT('a',16), 60000)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection
            (browser_session_id, accept_key, node_id, run_key, opened_ts, last_present_ts, closed_ts) VALUES
            (2, 'lost', 'west', REPEAT('a',16), -1000, 0, NULL), (2, 'back', 'east', NULL, 90000, 91000, 91000)");
        Database::sql('INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id, target_session_id)
            VALUES (2, ?, 1, 2)', [AnalyticsVisitInputBatch::MOVE]);
        Database::sql("INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id) VALUES (3, 'session', 1)");
        $db = new class extends HilosDbContext {
            public ?Closure $beforeVersion = null;

            /**
             * @param string $name Mounted collection
             * @return DbCollection Original collection after the peer's interleaved commit
             */
            public function __get(string $name): DbCollection
            {
                if ($name === self::analyticsVisitSnapshots && $this->beforeVersion !== null) {
                    ($this->beforeVersion)();
                    $this->beforeVersion = null;
                }
                return parent::__get($name);
            }
        };
        Hilos::$db = $db;
        $db->configure();
        $db->beforeVersion = static function (): void {
            self::assertTrue(Database::canReadInApplicationTransaction(DatabaseNames::PRIMARY));
            Database::transactionStart(self::PEER);
            try {
                Database::sql('UPDATE hilos_analytics_ws_connection SET closed_ts = 20 WHERE browser_session_id = 1', index: self::PEER);
                Database::sql('INSERT INTO hilos_analytics_person_event (browser_session_id, user_id, event_kind, created_ts)
                    VALUES (2, 17, ?, -100)', [AnalyticsPersonEvent::PAGE_OPEN], index: self::PEER);
                Database::sql("INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id) VALUES (7, 'session', 1)", index: self::PEER);
                Database::transactionCommit(self::PEER);
            } finally {
                Database::transactionRollback(self::PEER);
            }
        };
        $input = AnalyticsVisitInput::capture(0);
        $build = new AnalyticsVisitBuild();
        Database::useConnection(self::PEER);
        $first = $build->calculate($input, 1, 1);
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        self::assertNull($db->beforeVersion);
        self::assertSame(3, $first->observedInputId);
        self::assertSame(10, $first->histories[1]->visits[0]->visit->endedTs);
        self::assertTrue($first->histories[2]->undecided);
        self::assertSame([], $first->histories[2]->userIds);
        $next = $build->calculate($input, 1, 1);
        self::assertSame(7, $next->observedInputId);
        self::assertSame(20, $next->histories[1]->visits[0]->visit->endedTs);
        self::assertTrue($next->histories[2]->undecided);
        self::assertSame([17], $next->histories[2]->userIds);
        self::assertFalse($input->hasLaterTransfer());
        Database::readSnapshot(DatabaseNames::PRIMARY, static function () use ($input): void {
            self::assertSame(7, AnalyticsVisitInput::latestId());
            Database::sql("INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id, target_session_id)
                VALUES (8, 'merge', 1, 2)", index: self::PEER);
            AnalyticsVisitInputBatch::lockGuard();
            self::assertSame(7, AnalyticsVisitInput::latestId());
            self::assertTrue($input->hasLaterTransfer());
        });
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** Configure another physical connection to the same primary test schema. */
    private function connectPeer(): void
    {
        $primary = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Database::configure(self::PEER, $primary->host, $primary->user, $primary->password,
            $primary->database, $primary->port, $primary->charset, $primary->socket);
        Database::connect(self::PEER);
    }

    /** @param int $count Browser sessions numbered from one */
    private function sessions(int $count): void
    {
        $params = [];
        for ($id = 1; $id <= $count; ++$id) {
            array_push($params, $id, "session-$id");
        }
        Database::sql('INSERT INTO hilos_analytics_browser_session (id, session_token, first_seen_ts, last_seen_ts) VALUES '
            . implode(',', array_fill(0, $count, '(?, ?, 0, 0)')), $params);
    }
}

abstract class AnalyticsVisitBuildHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::ANALYTICS];
}
