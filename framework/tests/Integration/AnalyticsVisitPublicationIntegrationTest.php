<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Cluster\NodeRole;
use Hilos\Core\Analytics\AnalyticsActionActor;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsPageView;
use Hilos\Core\Analytics\AnalyticsPageViewKind;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\AnalyticsSectionReader;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Analytics\AnalyticsVisitCount;
use Hilos\Core\Analytics\AnalyticsVisitEventSnapshot;
use Hilos\Core\Analytics\AnalyticsVisitInput;
use Hilos\Core\Analytics\AnalyticsVisitInputBatch;
use Hilos\Core\Analytics\AnalyticsVisitPublication;
use Hilos\Core\Analytics\AnalyticsVisitPublicationReader;
use Hilos\Core\Analytics\AnalyticsVisitPublisher;
use Hilos\Core\Analytics\AnalyticsVisitStep;
use Hilos\Core\Analytics\AnalyticsWindowOrder;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseNames;
use Hilos\Database\View\Collection\DbCollection;
use Hilos\Database\View\Item\DbItem;
use Hilos\Hilos;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\TruthSource\RtTruthSourceRegistry;

require_once __DIR__ . '/AnalyticsWsConnectionReaderIntegrationTest.php';

/** The published answer after real group commits, switches and cleanup. */
final class AnalyticsVisitPublicationIntegrationTest extends AnalyticsVisitWriterIntegrationTestCase
{
    private const string FIRST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string SECOND = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string PAGE = 'cccccccccccccccccccccccccccccccc';
    private const string OPENING = 'dddddddddddddddddddddddddddddddd';
    private const string UNPROVEN = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';

    /** A zero needs a marker on the current attempt, including after a return to the original rule. */
    public function testWaitingFailureReadyZeroAndInvalidation(): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        self::assertWithheld($reader->read(), 'waiting', null);
        $writer = self::writer();
        self::assertWithheld($reader->read(), 'waiting', 'waiting');
        Database::sql("INSERT INTO hilos_analytics_browser_session (session_token, first_seen_ts, last_seen_ts) VALUES ('empty', 0, 0)");
        $first = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $first->step());
        self::assertWithheld($reader->read(1), 'waiting', 'building');
        self::loseStagedVersion($first);
        self::assertWithheld($reader->read(), 'failed', 'failed');

        self::complete(AnalyticsVisitPublisher::start($writer, 0));
        $zero = $reader->read();
        self::assertSame(['ready', 'ready', 1, 2, 1, 60_000, 0, 0, false, false, 0], [
            $zero->state, $zero->phase, $zero->attempt, $zero->publishedGeneration, $zero->ruleVersion, $zero->gapMs,
            $zero->throughInputId, $zero->coveredThroughTs, $zero->incomplete, $zero->undecided, $zero->visitCount,
        ]);
        self::assertSame([1], array_keys($zero->snapshots));
        self::assertSame([1 => []], $reader->read(1)->records);
        $missing = $reader->read(2);
        self::assertSame(['ready', [], []], [$missing->state, $missing->snapshots, $missing->records]);

        $changed = AnalyticsVisitPublisher::start($writer, ruleVersion: 2);
        $reset = $reader->read();
        self::assertWithheld($reset, 'unavailable', 'building');
        self::assertSame([2, 2], [$reset->attempt, $reset->ruleVersion]);
        self::assertSame(AnalyticsVisitStep::More, $changed->step());
        self::assertSame(AnalyticsVisitStep::More, $changed->step());
        self::loseStagedVersion($changed);
        self::assertWithheld($reader->read(), 'failed', 'failed');
        $again = AnalyticsVisitPublisher::start($writer);
        self::assertWithheld($reader->read(), 'unavailable', 'building');
        self::complete($again);
        $restored = $reader->read();
        self::assertSame(['ready', 3, 4, 1, 0], [
            $restored->state, $restored->attempt, $restored->publishedGeneration, $restored->ruleVersion, $restored->visitCount,
        ]);

        Database::sql('DELETE FROM hilos_analytics_visit_snapshot WHERE browser_session_id IS NULL', index: self::PEER);
        self::assertWithheld($reader->read(1), 'unavailable', 'ready');
        $rebuild = AnalyticsVisitPublisher::start(self::writer(2));
        self::assertWithheld($reader->read(), 'unavailable', 'building');
        self::complete($rebuild);
        self::assertSame(5, $reader->read()->publishedGeneration);

        $this->rebuildAnalyticsSchema();
        self::complete(AnalyticsVisitPublisher::start(self::writer()));
        $empty = $reader->read();
        self::assertSame(['ready', 0, 0, [], [], [], []], [
            $empty->state, $empty->throughInputId, $empty->visitCount, $empty->snapshots, $empty->records, $empty->events, $empty->anchors,
        ]);
    }

    /** The last tab starts earliest. All four published row sets cross the page boundary. */
    public function testCompletePagesAndZeroBasedOccurrences(): void
    {
        $writer = self::writer();
        Database::sql("INSERT INTO hilos_analytics_browser_session (id, session_token, first_seen_ts, last_seen_ts)
            SELECT seq, CONCAT('token-', seq), 0, 0 FROM seq_1_to_501");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (id, browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            SELECT seq, 1, CONCAT('same-', seq), 'west', IF(seq = 501, -10, 0), 100 FROM seq_1_to_501");
        Database::sql('INSERT INTO hilos_analytics_person_event (browser_session_id, session_id, user_id, event_kind, created_ts)
            SELECT 1, 8, 9, ?, -10 FROM seq_1_to_501', [AnalyticsPersonEvent::SIGN_IN]);
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            SELECT 501, CONCAT('separate-', seq), 'west', seq * 70000, seq * 70000 + 10 FROM seq_1_to_501");
        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        $reader = new AnalyticsVisitPublicationReader();
        self::assertWithheld($reader->read(), 'waiting', 'building');
        self::complete($pass);
        $whole = $reader->read();
        self::assertSame(range(1, 501), array_keys($whole->snapshots));
        self::assertSame(range(1, 501), array_keys($whole->records));
        self::assertSame(502, $whole->visitCount);
        self::assertSame([], $whole->records[500]);
        self::assertSame(range(2, 502), self::column($whole->records[501], 'visitNo'));
        self::assertCount(1, $whole->records[1]);
        $record = $whole->records[1][0];
        self::assertSame([-10, 100, 9, 0, 0], [
            $record->startedTs, $record->endedTs, $record->userId, $record->actionCount, $record->viewCount,
        ]);
        self::assertSame(range(1, 501), self::column($whole->anchors[$record->id], 'connectionId'));
        self::assertSame(range(1, 501), self::column($whole->events[$record->id], 'position'));
        self::assertSame(range(0, 500), self::column($whole->events[$record->id], 'occurrence'));
        self::assertSame([], $whole->events[$whole->records[501][500]->id]);
        self::assertSame(501, $reader->read(501)->visitCount);

        // A lost upper bound can put two versions on the same page or on opposite sides of its cursor.
        Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES (?, 2), (?, 500)',
            [AnalyticsVisitInputBatch::SESSION, AnalyticsVisitInputBatch::SESSION]);
        $next = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $next->step());
        self::assertSame(AnalyticsVisitStep::More, $next->step());
        self::assertSame(AnalyticsVisitStep::Published, $next->step());
        foreach ([500, 2] as $sessionId) {
            Database::sql('UPDATE hilos_analytics_visit_snapshot SET until_generation = NULL WHERE browser_session_id = ? AND from_generation = 1',
                [$sessionId], index: self::PEER);
            foreach ([$sessionId, null] as $scope) {
                try {
                    $reader->read($scope);
                    self::fail('Overlapping session versions were served together.');
                } catch (ValidationException $failure) {
                    self::assertStringContainsString('Multiple', $failure->getMessage());
                    self::assertFalse(Database::hasOpenTransactions());
                }
            }
        }
    }

    /** A later ordinary mark advances observation alone. A later transfer must share the head's snapshot. */
    public function testWholeBeforeAndAfterSwitchAndConcurrentTransfer(): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        $cutoff = self::load('start', [
            ...self::tab('one', 'first', 0, 100),
            AnalyticsJournalRecord::userAction(self::FIRST, 'one', null, 'edit', null, 10),
            self::actor(self::FIRST, 10),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $next = self::load('more', [
            AnalyticsJournalRecord::userAction(self::SECOND, 'one', null, 'save', null, 20),
            self::actor(self::SECOND, 20),
        ]);
        $pass = AnalyticsVisitPublisher::start($writer, 60_100);
        $later = self::load('later', [AnalyticsJournalRecord::browserSessionIdentity('second', 'account', '8', 1)]);
        self::assertGreaterThan($next, $later);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        $old = $reader->read();
        self::assertSame(['ready', 'building', 1, $cutoff, null, 2], [
            $old->state, $old->phase, $old->publishedGeneration, $old->throughInputId, $old->coveredThroughTs, $old->snapshots[1]->untilGeneration,
        ]);
        self::assertSame([[1, 1, 0, 100, 'provisional', [self::FIRST]]], self::visits($old, 1));
        self::assertSame(1, (int)Database::sql('SELECT published_generation FROM hilos_analytics_visit_head', index: self::PEER)
            ->field('published_generation'));
        // Coverage also selects the provisional version already processed from the input mark.
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertSame(AnalyticsVisitStep::Published, $pass->step());
        $new = $reader->read();
        self::assertSame(['ready', 'ready', 2, $next, 60_100, $later, [1]], [
            $new->state, $new->phase, $new->publishedGeneration, $new->throughInputId, $new->coveredThroughTs,
            $new->snapshots[1]->observedInputId, array_keys($new->snapshots),
        ]);
        self::assertSame([[1, 2, 0, 100, 'closed', [self::FIRST, self::SECOND]]], self::visits($new, 1));
        self::complete($pass, false);
        self::assertSame([[1, 1, 0, 100, 'provisional', [self::FIRST]]], self::visits($old, 1));

        $failure = AnalyticsVisitPublisher::start($writer, 60_100);
        self::assertSame(AnalyticsVisitStep::More, $failure->step());
        self::loseStagedVersion($failure);
        $kept = $reader->read();
        self::assertSame(['ready', 'failed', 2, $next, 60_100], [
            $kept->state, $kept->phase, $kept->publishedGeneration, $kept->throughInputId, $kept->coveredThroughTs,
        ]);
        self::assertSame(self::visits($new, 1), self::visits($kept, 1));
        self::complete(AnalyticsVisitPublisher::start($writer, 60_100));
        self::assertSame([1, 2], array_keys($reader->read()->snapshots));

        $db = new class extends HilosDbContext {
            public ?Closure $afterHead = null;

            /**
             * @param string $name Mounted collection
             * @return DbCollection Original collection after the peer commits
             */
            public function __get(string $name): DbCollection
            {
                if ($name === self::analyticsVisitSnapshots && $this->afterHead !== null) {
                    ($this->afterHead)();
                    $this->afterHead = null;
                }
                return parent::__get($name);
            }
        };
        Hilos::$db = $db;
        $db->configure();
        $db->afterHead = static function (): void {
            self::assertTrue(Database::canReadInApplicationTransaction(DatabaseNames::PRIMARY));
            Database::transactionStart(self::PEER);
            try {
                Database::sql('UPDATE hilos_analytics_ws_connection SET browser_session_id = 2 WHERE browser_session_id = 1', index: self::PEER);
                Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id, target_session_id) VALUES (?, 1, 2)',
                    [AnalyticsVisitInputBatch::MOVE], index: self::PEER);
                Database::transactionCommit(self::PEER);
            } finally {
                Database::transactionRollback(self::PEER);
            }
        };
        $during = $reader->read();
        self::assertNull($db->afterHead);
        self::assertSame([4, $later, 2], [$during->publishedGeneration, $during->throughInputId, $during->snapshots[1]->fromGeneration]);
        self::assertSame(self::visits($new, 1), self::visits($during, 1));
        self::assertWithheld($reader->read(), 'unavailable', 'ready');
        self::assertWithheld($reader->read(1), 'unavailable', 'ready');
        self::assertWithheld($reader->read(2), 'unavailable', 'ready');
        self::complete(AnalyticsVisitPublisher::start($writer, 60_100));
        $afterMove = $reader->read();
        self::assertSame([], $afterMove->records[1]);
        self::assertSame(self::visits($new, 1), self::visits($afterMove, 2));
        $db->afterHead = static function (): void {
            Database::sql('DELETE FROM hilos_analytics_visit_snapshot', index: self::PEER);
        };
        self::assertSame(self::content($afterMove), self::content($reader->read()));
        self::assertNull($db->afterHead);
        self::assertWithheld($reader->read(), 'unavailable', 'ready');
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** Only explicit coverage settles the right edge, even with events much later in another session. */
    public function testInclusiveMinuteOneMillisecondOverAndCoverageWithoutInput(): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        $cutoff = self::load('returns', [
            ...self::tab('first', 'exact', 0, 100),
            ...self::tab('second', 'exact', 60_100, 70_000),
            ...self::tab('third', 'over', 0, 100),
            ...self::tab('fourth', 'over', 60_101, 70_000),
            ...self::tab('fifth', 'waiting', 0, 100),
            ...self::tab('sixth', 'later', 100_000, 110_000),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $whole = $reader->read();
        self::assertNull($whole->coveredThroughTs);
        self::assertSame([[1, 0, 0, 70_000, 'provisional', []]], self::visits($whole, 1));
        self::assertSame([[2, 0, 0, 100, 'closed', []], [3, 0, 60_101, 70_000, 'provisional', []]], self::visits($whole, 2));
        self::assertSame([[4, 0, 0, 100, 'provisional', []]], self::visits($whole, 3));
        self::complete(AnalyticsVisitPublisher::start($writer, 60_099));
        $short = $reader->read(3);
        self::assertSame([$cutoff, 60_099, true], [$short->throughInputId, $short->coveredThroughTs, $short->snapshots[3]->hasProvisional]);
        self::assertSame(self::visits($whole, 3), self::visits($short, 3));
        self::complete(AnalyticsVisitPublisher::start($writer, 60_100));
        $settled = $reader->read();
        self::assertSame([$cutoff, 60_100, false], [$settled->throughInputId, $settled->coveredThroughTs, $settled->snapshots[3]->hasProvisional]);
        self::assertSame([[4, 0, 0, 100, 'closed', []]], self::visits($settled, 3));
        self::assertSame(100, $settled->records[3][0]->lastPresentTs);
        self::assertSame(self::visits($whole, 1), self::visits($settled, 1));
    }

    /** Source time zero is 09:59. An uncertain departure has bounds and can leave a later visit undisputed. */
    public function testRunEndDisputeAndLateProofOfPresence(): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        self::load('lost', [
            AnalyticsJournalRecord::wsConnectionOpen('lost', null, -1_000, self::OPENING),
            AnalyticsJournalRecord::wsConnectionAttach('lost', 'first', null, null, -1_000),
            AnalyticsJournalRecord::userAction(self::FIRST, 'lost', null, 'edit', null, 0),
            self::actor(self::FIRST, 0),
            AnalyticsJournalRecord::wsRunEnd(self::OPENING, 60_000),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $lost = $reader->read();
        self::assertSame([true, false, 1, false], [$lost->incomplete, $lost->undecided, $lost->visitCount, $lost->snapshots[1]->needsLiveness]);
        $record = $lost->records[1][0];
        self::assertSame([0, 60_000, null, 'uncertain', true], [
            $record->lastPresentTs, $record->endedByTs, $record->endedTs, $record->endKind, $record->incomplete,
        ]);

        self::load('return', [
            ...self::tab('return', 'first', 90_000, 91_000),
            AnalyticsJournalRecord::userAction(self::SECOND, 'return', null, 'save', null, 90_010),
            self::actor(self::SECOND, 90_010),
            ...self::tab('separate', 'first', 200_000, 200_100),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $disputed = $reader->read();
        self::assertSame(['ready', true, true, null], [$disputed->state, $disputed->incomplete, $disputed->undecided, $disputed->visitCount]);
        self::assertSame([[2, 0, 200_000, 200_100, 'provisional', []]], self::visits($disputed, 1));
        self::assertSame([[]], array_values($disputed->events));
        self::assertSame(3, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);

        self::load('proof', [AnalyticsJournalRecord::wsConnectionIpChange('lost', '192.0.2.1', 40_000)]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $settled = $reader->read(1);
        self::assertSame([true, false, 2], [$settled->incomplete, $settled->undecided, $settled->visitCount]);
        self::assertSame([
            [1, 2, -1_000, 91_000, 'closed', [self::FIRST, self::SECOND]],
            [2, 0, 200_000, 200_100, 'provisional', []],
        ], self::visits($settled, 1));
        self::assertSame([true, false], self::column($settled->records[1], 'incomplete'));
        self::assertSame(9, $settled->records[1][0]->userId);
        self::assertSame(3, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
    }

    /** Explicit number checks precede comparison with a first publication from the same final facts. */
    public function testSplitAndMergeMatchCleanPublicationAndKeepTheNeighbor(): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        Database::sql('UPDATE hilos_analytics_visit_head SET next_visit_no = 40');
        $original = [
            ...self::tab('neighbor', 'other', 0, 50),
            ...self::tab('before', 'main', 0, 3_600_001),
            ...self::tab('after', 'main', 3_660_001, 4_200_000),
            AnalyticsJournalRecord::userAction(self::FIRST, 'before', null, 'edit', null, 1_800_000),
            self::actor(self::FIRST, 1_800_000),
            AnalyticsJournalRecord::userAction(self::SECOND, 'after', null, 'save', null, 3_900_000),
            self::actor(self::SECOND, 3_900_000),
        ];
        $late = [AnalyticsJournalRecord::wsConnectionClose('before', 3_600_000)];
        $bridge = self::tab('bridge', 'main', 3_540_000, 3_660_000);
        self::load('original', $original);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $first = $reader->read();
        self::assertSame([[40, 0, 0, 50, 'provisional', []]], self::visits($first, 1));
        self::assertSame([[41, 2, 0, 4_200_000, 'provisional', [self::FIRST, self::SECOND]]], self::visits($first, 2));
        self::assertSame(2, $first->visitCount);

        self::load('late', $late);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $split = $reader->read();
        self::assertSame(3, $split->visitCount);
        self::assertSame([
            [42, 1, 0, 3_600_000, 'closed', [self::FIRST]],
            [43, 1, 3_660_001, 4_200_000, 'provisional', [self::SECOND]],
        ], self::visits($split, 2));
        self::assertSame([9, 9], self::column($split->records[2], 'userId'));
        self::assertSame([0, 0], self::column($split->records[2], 'viewCount'));
        self::assertSame([false, false], self::column($split->records[2], 'incomplete'));
        self::assertSame($first->snapshots[1]->id, $split->snapshots[1]->id);
        self::assertSame(self::visits($first, 1), self::visits($split, 1));

        self::load('bridge', $bridge);
        self::complete(AnalyticsVisitPublisher::start(self::writer(2)));
        $merged = $reader->read();
        self::assertSame([2, false, false], [$merged->visitCount, $merged->incomplete, $merged->undecided]);
        self::assertSame([[44, 2, 0, 4_200_000, 'provisional', [self::FIRST, self::SECOND]]], self::visits($merged, 2));
        self::assertSame($first->snapshots[1]->id, $merged->snapshots[1]->id);
        self::assertSame(self::visits($first, 1), self::visits($merged, 1));
        $record = $merged->records[2][0];
        self::assertSame(['account', 9, null, 0, false], [
            $record->participantKind, $record->userId, $record->subjectUserId, $record->viewCount, $record->incomplete,
        ]);
        self::assertSame([1, 2], self::column($merged->events[$record->id], 'position'));
        self::assertSame([1_800_000, 3_900_000], self::column($merged->events[$record->id], 'createdTs'));
        self::assertCount(3, $merged->anchors[$record->id]);
        self::assertSame(45, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);

        $this->rebuildAnalyticsSchema();
        self::load('original', $original);
        self::load('late', $late);
        self::load('bridge', $bridge);
        self::complete(AnalyticsVisitPublisher::start(self::writer()));
        $clean = $reader->read();
        self::assertSame([2], self::column($clean->records[2], 'visitNo'));
        self::assertSame(self::content($clean), self::content($merged));

        // The replacement starts over after a crash with both histories staged and no switch.
        $this->rebuildAnalyticsSchema();
        self::load('original', $original);
        self::load('late', $late);
        self::load('bridge', $bridge);
        $interrupted = AnalyticsVisitPublisher::start(self::writer());
        self::assertSame(AnalyticsVisitStep::More, $interrupted->step());
        self::assertSame(AnalyticsVisitStep::More, $interrupted->step());
        self::assertSame([1, 2], Hilos::$db->analyticsVisitSnapshots->stagedSessions(1, 0));
        self::assertWithheld($reader->read(), 'waiting', 'building');
        self::complete(AnalyticsVisitPublisher::start(self::writer(2)));
        $recovered = $reader->read();
        self::assertSame([4], self::column($recovered->records[2], 'visitNo'));
        self::assertSame(self::content($clean), self::content($recovered));
    }

    /** A refused attempt still has actor evidence. An attempt without it remains in the raw session alone. */
    public function testEqualMomentsGuestRefusalSignInTakeoverExitAndUnassignedAttempt(): void
    {
        $writer = self::writer();
        self::load('actors', [
            ...self::tab('tab', 'shared', 0, 70),
            AnalyticsJournalRecord::pageSessionOpen(self::PAGE, 'tab', 'home', null, 10,
                new AnalyticsPageView(self::OPENING, AnalyticsPageViewKind::Open, 0)),
            AnalyticsJournalRecord::userAction(self::FIRST, 'tab', self::PAGE, 'refused', null, 10),
            self::actor(self::FIRST, 10, AnalyticsActionActorKind::Guest),
            AnalyticsJournalRecord::pageSessionUpdate(self::PAGE, ['p' => 1], 15,
                new AnalyticsPageView(self::OPENING, AnalyticsPageViewKind::Change, 1)),
            AnalyticsJournalRecord::userAction(self::SECOND, 'tab', self::PAGE, 'signIn', null, 20),
            self::actor(self::SECOND, 20, AnalyticsActionActorKind::Guest),
            self::boundary(AnalyticsPersonEvent::SIGN_IN, 20),
            AnalyticsJournalRecord::userAction(self::UNPROVEN, 'tab', null, 'edit', null, 30),
            self::boundary(AnalyticsPersonEvent::TAKEOVER_START, 40, 11),
            self::boundary(AnalyticsPersonEvent::TAKEOVER_STOP, 70, 11),
            self::boundary(AnalyticsPersonEvent::SIGN_OUT, 71, 11),
            ...self::tab('other', 'unknown', 0, 70),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $whole = new AnalyticsVisitPublicationReader()->read();
        self::assertSame(4, $whole->visitCount);
        self::assertSame([
            [1, 2, 0, 20, 'identity', [self::FIRST, self::SECOND]],
            [2, 0, 20, 40, 'identity', []],
            [3, 0, 40, 70, 'identity', []],
        ], self::visits($whole, 1));
        [$guest, $account, $takeover] = $whole->records[1];
        self::assertSame(['guest', 'account', 'takeover'], self::column($whole->records[1], 'participantKind'));
        self::assertSame([null, 9, 9], self::column($whole->records[1], 'userId'));
        self::assertSame([null, null, 11], self::column($whole->records[1], 'subjectUserId'));
        self::assertSame([2, 0, 0], self::column($whole->records[1], 'viewCount'));
        $pieces = [...$whole->anchors[$guest->id], ...$whole->anchors[$account->id], ...$whole->anchors[$takeover->id]];
        self::assertSame([1, 1, 1], self::column($pieces, 'connectionId'));
        self::assertSame([0, 20, 40], self::column($pieces, 'startedTs'));
        self::assertSame([20, 40, 70], self::column($pieces, 'lastPresentTs'));
        $events = $whole->events[$guest->id];
        self::assertSame(['page_open', 'action', 'page_update', 'action'], self::column($events, 'kind'));
        self::assertSame([1, 2, 3, 4], self::column($events, 'position'));
        self::assertSame([10, 10, 15, 20], self::column($events, 'createdTs'));
        self::assertSame([0, null, 1, null], self::column($events, 'viewNo'));
        self::assertSame([self::OPENING, null, self::OPENING, null], self::column($events, 'pageOpeningKey'));
        self::assertSame(['refused', self::PAGE, 'home'], [$events[1]->actionName, $events[1]->pageKey, $events[1]->pageName]);
        self::assertSame(['sign_in'], self::column($whole->events[$account->id], 'kind'));
        self::assertSame(20, $whole->events[$account->id][0]->createdTs);
        $exit = $whole->events[$takeover->id];
        self::assertSame(['takeover_start', 'takeover_stop', 'sign_out'], self::column($exit, 'kind'));
        self::assertSame([40, 70, 71], self::column($exit, 'createdTs'));
        self::assertSame([0, 0, 0], self::column($exit, 'occurrence'));
        self::assertSame([11, 11, 11], self::column($exit, 'subjectUserId'));
        self::assertSame('unknown', $whole->records[2][0]->participantKind);
        self::assertSame([], $whole->events[$whole->records[2][0]->id]);
        self::assertSame(1, (int)Database::sql('SELECT c.browser_session_id FROM hilos_analytics_user_action a
            JOIN hilos_analytics_ws_connection c ON c.id = a.ws_connection_id WHERE a.action_key = UNHEX(?)',
            [self::UNPROVEN], index: self::PEER)->field('browser_session_id'));
    }

    /** A guest proven before a zero-length connection keeps the number without a single visit event. */
    public function testRotationPreservesTheNumberOfAnInactivePoint(): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        self::load('point', [
            ...self::tab('instant', 'shared', 0, 0),
            self::boundary(AnalyticsPersonEvent::SIGN_OUT, -1),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $before = $reader->read();
        self::assertSame([[1, 0, 0, 0, 'provisional', []]], self::visits($before, 1));
        self::assertSame('guest', $before->records[1][0]->participantKind);
        self::assertSame([[]], array_values($before->events));

        $rotation = self::load('rotation', [AnalyticsJournalRecord::browserSessionRename('shared', 'rotated', 10)]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $after = $reader->read();
        self::assertSame([$rotation, 2, 1], [$after->throughInputId, $after->snapshots[1]->fromGeneration, $after->visitCount]);
        self::assertSame(self::visits($before, 1), self::visits($after, 1));
        self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        $point = $after->anchors[$after->records[1][0]->id][0];
        self::assertSame([0, 0], [$point->startedTs, $point->lastPresentTs]);
    }

    /** Only the tab that stayed shares positive time with its previous contribution. */
    public function testLateCloseAndMoveOfAPointKeepTheOtherTabsNumber(): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        Database::sql('UPDATE hilos_analytics_visit_head SET next_visit_no = 41');
        self::load('tabs', [
            AnalyticsJournalRecord::wsConnectionOpen('a', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('a', 'first', null, null, 0),
            ...self::tab('b', 'first', 0, 100),
            AnalyticsJournalRecord::browserSessionIdentity('second', 'account', '9', 0),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $before = $reader->read();
        self::assertSame([[41, 0, 0, null, 'uncertain', []]], self::visits($before, 1));
        self::assertSame([], $before->records[2]);
        self::assertSame([[]], array_values($before->events));
        $anchors = $before->anchors[$before->records[1][0]->id];
        self::assertCount(2, $anchors);

        $move = self::load('move', [
            AnalyticsJournalRecord::wsConnectionClose('a', 10),
            AnalyticsJournalRecord::wsConnectionAttach('a', 'second', null, null, 5),
        ]);
        self::assertWithheld($reader->read(), 'unavailable', 'ready');
        self::complete(AnalyticsVisitPublisher::start($writer));
        $after = $reader->read();
        self::assertSame([$move, 2], [$after->throughInputId, $after->visitCount]);
        self::assertSame([[41, 0, 0, 100, 'provisional', []]], self::visits($after, 1));
        self::assertSame([[42, 0, 0, 10, 'provisional', []]], self::visits($after, 2));
        self::assertSame(43, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        self::assertSame([0, 0], self::column($anchors, 'startedTs'));
        self::assertSame([0, 100], self::column($anchors, 'lastPresentTs'));
        self::assertSame([$anchors[1]->connectionId], self::column($after->anchors[$after->records[1][0]->id], 'connectionId'));
        $moved = $after->anchors[$after->records[2][0]->id];
        self::assertSame([$anchors[0]->connectionId], self::column($moved, 'connectionId'));
        self::assertSame([0, 10], [$moved[0]->startedTs, $moved[0]->lastPresentTs]);
    }

    /** Rotation in place preserves the number. Merges and moves withhold the entire dependent answer. */
    public function testRotationMergeChainAndMoveWithAnIndependentNeighbor(): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        self::load('sessions', [
            ...self::tab('tab', 'one', 0, 100),
            AnalyticsJournalRecord::userAction(self::FIRST, 'tab', null, 'edit', null, 10),
            self::actor(self::FIRST, 10),
            AnalyticsJournalRecord::browserSessionIdentity('two', 'account', '9', 10),
            AnalyticsJournalRecord::browserSessionIdentity('three', 'account', '9', 10),
            AnalyticsJournalRecord::browserSessionIdentity('four', 'account', '9', 10),
            ...self::tab('other', 'neighbor', 0, 100),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $initial = $reader->read();
        $original = [[1, 1, 0, 100, 'provisional', [self::FIRST]]];
        self::assertSame($original, self::visits($initial, 1));
        self::assertSame([[2, 0, 0, 100, 'provisional', []]], self::visits($initial, 5));
        self::load('rotation', [AnalyticsJournalRecord::browserSessionRename('one', 'rotated', 110)]);
        self::assertSame($original, self::visits($reader->read(1), 1));
        self::complete(AnalyticsVisitPublisher::start($writer));
        $rotated = $reader->read(1);
        self::assertSame($original, self::visits($rotated, 1));

        $merge = self::load('chain', [
            AnalyticsJournalRecord::browserSessionRename('rotated', 'two', 120),
            AnalyticsJournalRecord::browserSessionRename('two', 'three', 130),
        ]);
        self::assertSame($rotated->snapshots[1]->id, Hilos::$db->analyticsVisitSnapshots->forSession(1, 2)->id);
        self::assertNull(Database::sql('SELECT id FROM hilos_analytics_browser_session WHERE id = 1')->row());
        foreach ([null, 1, 2, 3] as $requested) {
            self::assertWithheld($reader->read($requested), 'unavailable', 'ready');
        }
        self::assertSame(self::visits($initial, 5), self::visits($reader->read(5), 5));
        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertWithheld($reader->read(3), 'unavailable', 'building');
        self::complete($pass);
        $joined = $reader->read();
        self::assertSame([$merge, [3, 4, 5], 2], [$joined->throughInputId, array_keys($joined->snapshots), $joined->visitCount]);
        self::assertSame([], $reader->read(1)->snapshots);
        self::assertSame($original, self::visits($joined, 3));

        $move = self::load('move', [AnalyticsJournalRecord::wsConnectionAttach('tab', 'four', null, null, 50)]);
        Database::useConnection(self::PEER);
        Database::transactionStart(self::PEER);
        try {
            Database::sql('DELETE FROM hilos_analytics_visit_input WHERE id = ?', [$move], index: self::PEER);
            foreach ([null, 1, 2, 3, 4] as $requested) {
                self::assertWithheld($reader->read($requested), 'unavailable', 'ready');
            }
            self::assertSame($initial->snapshots[5]->id, $reader->read(5)->snapshots[5]->id);
            self::assertSame(self::PEER, Database::getCurrentIndex());
        } finally {
            Database::transactionRollback(self::PEER);
            Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        }
        self::complete(AnalyticsVisitPublisher::start($writer));
        $moved = $reader->read();
        self::assertSame([$move, 2, []], [$moved->throughInputId, $moved->visitCount, $moved->records[3]]);
        self::assertSame($original, self::visits($moved, 4));
        self::assertSame(self::visits($initial, 5), self::visits($moved, 5));
    }

    /** The same input cutoff can have three different publications. Unchanged passes and file replay add none. */
    public function testLiveTabLosesAndRegainsProofWithoutAnotherFile(): void
    {
        self::withLiveTab(static function (): void {
            $writer = self::writer();
            $reader = new AnalyticsVisitPublicationReader();
            $file = [
                AnalyticsJournalRecord::wsConnectionOpen('tab', null, 0),
                AnalyticsJournalRecord::wsConnectionAttach('tab', 'first', null, null, 0),
                AnalyticsJournalRecord::userAction(self::FIRST, 'tab', null, 'read', null, 10),
                self::actor(self::FIRST, 10),
            ];
            $cutoff = self::load('live', $file);
            self::complete(AnalyticsVisitPublisher::start($writer));
            $live = $reader->read();
            self::assertSame([1, $cutoff, false, true], [
                $live->publishedGeneration, $live->throughInputId, $live->incomplete, $live->snapshots[1]->needsLiveness,
            ]);
            self::assertSame([[1, 1, 0, null, 'live', [self::FIRST]]], self::visits($live, 1));

            Hilos::$rt->connectionsRegistry()['tab']->actions->setProbablyOffline(true);
            self::complete(AnalyticsVisitPublisher::start($writer));
            $unknown = $reader->read();
            self::assertSame([2, $cutoff, true, true], [
                $unknown->publishedGeneration, $unknown->throughInputId, $unknown->incomplete, $unknown->snapshots[1]->needsLiveness,
            ]);
            self::assertSame([[1, 1, 0, null, 'uncertain', [self::FIRST]]], self::visits($unknown, 1));
            self::assertNull($unknown->records[1][0]->endedByTs);
            self::complete(AnalyticsVisitPublisher::start($writer), false);
            self::assertSame(2, $reader->read()->publishedGeneration);
            Hilos::$rt->connectionsRegistry()['tab']->actions->setProbablyOffline(false);
            self::complete(AnalyticsVisitPublisher::start($writer));
            $again = $reader->read();
            self::assertSame([4, $cutoff, 1, false], [$again->publishedGeneration, $again->throughInputId, $again->visitCount, $again->incomplete]);
            self::assertSame(self::content($live), self::content($again));
            $replay = new AnalyticsJournalLoader(new AnalyticsStore())->load('west', 'live', array_map(AnalyticsJournalRecord::encode(...), $file));
            self::assertTrue($replay->alreadyLoaded);
            self::assertSame($cutoff, AnalyticsVisitInput::latestId());
            self::complete(AnalyticsVisitPublisher::start(self::writer(2)), false);
            self::assertSame(4, $reader->read()->publishedGeneration);
            self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        });
    }

    /** The only usable interval collapses to a point until the runtime proves liveness again. */
    public function testDisputedLiveGapSurvivesCleanupAndRestartWithoutAnotherFile(): void
    {
        self::withLiveTab(static function (): void {
            $writer = self::writer();
            $reader = new AnalyticsVisitPublicationReader();
            $section = new AnalyticsSectionReader();
            $cutoff = self::load('two-tabs', [
                AnalyticsJournalRecord::wsConnectionOpen('tab', null, 0),
                AnalyticsJournalRecord::wsConnectionAttach('tab', 'first', null, null, 0),
                ...self::tab('later', 'first', 90_000, 90_000),
            ]);
            self::complete(AnalyticsVisitPublisher::start($writer));
            $live = $reader->read();
            self::assertSame([[1, 0, 0, null, 'live', []]], self::visits($live, 1));
            self::assertSame([90_000, 90_000], self::column($live->anchors[$live->records[1][0]->id], 'lastPresentTs'));
            self::assertSame(1, $section->visit(1)->visit?->visitNo);

            Hilos::$rt->connectionsRegistry()['tab']->actions->setProbablyOffline(true);
            $loss = AnalyticsVisitPublisher::start($writer);
            self::assertSame(AnalyticsVisitStep::More, $loss->step());
            self::assertSame(self::visits($live, 1), self::visits($reader->read(), 1));
            self::assertSame(AnalyticsVisitStep::Published, $loss->step());
            $hidden = $reader->read();
            self::assertSame([2, $cutoff, true, true, null, [1 => []], [], []], [
                $hidden->publishedGeneration, $hidden->throughInputId, $hidden->incomplete, $hidden->undecided,
                $hidden->visitCount, $hidden->records, $hidden->events, $hidden->anchors,
            ]);
            self::complete($loss, false);
            self::assertSame([], Database::sql('SELECT id FROM hilos_analytics_visit_record', index: self::PEER)->rows());
            $holds = iterator_to_array(Hilos::$db->analyticsVisitHolds->forSnapshot($hidden->snapshots[1]->id));
            self::assertCount(1, $holds);
            self::assertSame([1, 'unknown', null, null, 1, 0, 90_000, null], [
                $holds[0]->visitNo, $holds[0]->participantKind, $holds[0]->userId, $holds[0]->subjectUserId,
                $holds[0]->connectionId, $holds[0]->startedTs, $holds[0]->lastPresentTs, $holds[0]->sourceKey,
            ]);
            self::assertVisitNumberUnavailable($section, 1);

            Hilos::$db = new class extends HilosDbContext {};
            Hilos::$db->configure();
            $successor = self::writer(2);
            self::complete(AnalyticsVisitPublisher::start($successor), false);
            self::assertSame(2, $reader->read()->publishedGeneration);
            Hilos::$rt->connectionsRegistry()['tab']->actions->setProbablyOffline(false);
            self::complete(AnalyticsVisitPublisher::start($successor));
            $again = $reader->read();
            self::assertSame([4, $cutoff, $cutoff, 1, false], [
                $again->publishedGeneration, $again->throughInputId, AnalyticsVisitInput::latestId(), $again->visitCount, $again->undecided,
            ]);
            self::assertSame(self::visits($live, 1), self::visits($again, 1));
            self::assertSame(self::content($live), self::content($again));
            self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
            self::assertSame([], Database::sql('SELECT id FROM hilos_analytics_visit_hold', index: self::PEER)->rows());
            $restored = $section->visit(1);
            self::assertSame([AnalyticsVisitPublication::READY, 1, 1], [
                $restored->publication->state, $restored->publication->visitCount, $restored->visit?->visitNo,
            ]);
            $events = self::visitEventSnapshot($section, 1);
            self::assertSame(AnalyticsVisitPublication::READY, $events->publication->state);
            self::assertEquals($restored->visit, $events->visit);
            self::assertEquals(new AnalyticsVisitCount(0, true), $events->total);
            self::assertSame([[], 0], [$events->events, $events->rowsBefore]);
        });
    }

    /** After a move the only positive match still depends on the lost interval in the original history. */
    public function testMovedTabWaitsForTheDisputedOpeningAfterCleanup(): void
    {
        self::withLiveTab(static function (): void {
            $writer = self::writer();
            $reader = new AnalyticsVisitPublicationReader();
            Database::sql('UPDATE hilos_analytics_visit_head SET next_visit_no = 40');
            $cutoff = self::load('original', [
                ...self::tab('neighbor', 'other', 0, 50),
                AnalyticsJournalRecord::wsConnectionOpen('tab', null, 0),
                AnalyticsJournalRecord::wsConnectionAttach('tab', 'first', null, null, 0),
                ...self::tab('b', 'first', 5, 50),
                ...self::tab('later', 'first', 90_000, 90_000),
                AnalyticsJournalRecord::browserSessionIdentity('second', 'account', '9', 0),
            ]);
            self::complete(AnalyticsVisitPublisher::start($writer));
            $live = $reader->read();
            self::assertSame([[40, 0, 0, 50, 'provisional', []]], self::visits($live, 1));
            self::assertSame([[41, 0, 0, null, 'live', []]], self::visits($live, 2));
            self::assertSame([], $live->records[3]);
            $anchors = $live->anchors[$live->records[2][0]->id];
            self::assertSame([0, 5, 90_000], self::column($anchors, 'startedTs'));
            self::assertSame([90_000, 50, 90_000], self::column($anchors, 'lastPresentTs'));

            Hilos::$rt->connectionsRegistry()['tab']->actions->setProbablyOffline(true);
            self::complete(AnalyticsVisitPublisher::start($writer));
            $loss = $reader->read();
            self::assertSame($cutoff, $loss->throughInputId);
            self::assertDisputed($loss, $live, [41, 41], 42);
            self::assertSame(0, $reader->read(3)->visitCount);

            $move = self::load('move', [AnalyticsJournalRecord::wsConnectionAttach('b', 'second', null, null, 5)]);
            self::assertWithheld($reader->read(), 'unavailable', 'ready');
            self::complete(AnalyticsVisitPublisher::start($writer));
            $moved = $reader->read();
            self::assertSame([$move, 3, 3], [
                $moved->throughInputId, $moved->snapshots[2]->fromGeneration, $moved->snapshots[3]->fromGeneration,
            ]);
            self::assertNull($reader->read(3)->visitCount);
            self::assertDisputed($moved, $live, [41, 41], 42);
            self::assertSame([], $moved->records[3]);
            self::assertSame([], Database::sql('SELECT id FROM hilos_analytics_visit_snapshot WHERE until_generation IS NOT NULL',
                index: self::PEER)->rows());
            $accepted = AnalyticsVisitInput::capture($move);
            foreach ([2 => [0, 90_000], 3 => [5, 50]] as $session => [$start, $end]) {
                $side = $reader->read($session);
                self::assertSame([true, null, [$session => []], [], []], [
                    $side->undecided, $side->visitCount, $side->records, $side->events, $side->anchors,
                ]);
                $holds = iterator_to_array(Hilos::$db->analyticsVisitHolds->forSnapshot($side->snapshots[$session]->id));
                self::assertCount(1, $holds);
                self::assertSame([41, $anchors[$session - 2]->connectionId, $start, $end], [
                    $holds[0]->visitNo, $holds[0]->connectionId, $holds[0]->startedTs, $holds[0]->lastPresentTs,
                ]);
                self::assertSame([$session], $accepted->group($session)->sessions);
                self::assertSame([2, 3], $accepted->group($session, $moved->publishedGeneration)->sessions);
            }
            $section = new AnalyticsSectionReader();
            self::assertVisitNumberUnavailable($section, 41);
            self::assertVisitNumberAbsent($section, 999);

            $close = self::load('close', [AnalyticsJournalRecord::wsConnectionClose('tab', 40_000)]);
            $pass = AnalyticsVisitPublisher::start(self::writer(2));
            self::assertSame(AnalyticsVisitStep::More, $pass->step());
            self::assertSame([2, 3], Hilos::$db->analyticsVisitSnapshots->stagedSessions(4, 0));
            self::assertNull($reader->read(3)->visitCount);
            do {
                $step = $pass->step();
                self::assertFalse(Database::hasOpenTransactions());
            } while ($step === AnalyticsVisitStep::More);
            self::assertSame(AnalyticsVisitStep::Published, $step);
            // The closed versions still contain holds until cleanup.
            $closedHolds = iterator_to_array(Hilos::$db->analyticsVisitHolds->forSnapshot($moved->snapshots[2]->id));
            self::assertSame([41], self::column($closedHolds, 'visitNo'));
            self::assertVisitNumberAbsent($section, 41);
            self::complete($pass, false);
            $split = $reader->read();
            self::assertSame([$close, 4, 4, 3, false], [
                $split->throughInputId, $split->snapshots[2]->fromGeneration, $split->snapshots[3]->fromGeneration,
                $split->visitCount, $split->undecided,
            ]);
            self::assertSame($live->snapshots[1]->id, $split->snapshots[1]->id);
            self::assertSame(self::visits($live, 1), self::visits($split, 1));
            self::assertSame([[42, 0, 0, 90_000, 'provisional', []]], self::visits($split, 2));
            self::assertSame([[43, 0, 5, 50, 'provisional', []]], self::visits($split, 3));
            foreach ([2, 3] as $session) {
                $side = $reader->read($session);
                self::assertSame(1, $side->visitCount);
                self::assertSame(self::visits($split, $session), self::visits($side, $session));
            }
            self::assertSame(44, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
            self::assertSame([], Database::sql('SELECT id FROM hilos_analytics_visit_hold', index: self::PEER)->rows());
        });
    }

    /** The two attempts move together, apart and together again. Each correction first loses proof of the gap. */
    public function testSplitAndMergeAfterDisputesRetireAllReplacedNumbers(): void
    {
        self::withLiveTab(static function (): void {
            $writer = self::writer();
            $reader = new AnalyticsVisitPublicationReader();
            Database::sql('UPDATE hilos_analytics_visit_head SET next_visit_no = 40');
            self::load('original', [
                ...self::tab('neighbor', 'other', 0, 50),
                AnalyticsJournalRecord::wsConnectionOpen('tab', null, 0),
                AnalyticsJournalRecord::wsConnectionAttach('tab', 'main', null, null, 0),
                AnalyticsJournalRecord::userAction(self::FIRST, 'tab', null, 'edit', null, 100),
                self::actor(self::FIRST, 100),
                ...self::tab('after', 'main', 60_101, 70_000),
                AnalyticsJournalRecord::userAction(self::SECOND, 'after', null, 'save', null, 61_000),
                self::actor(self::SECOND, 61_000),
            ]);
            self::complete(AnalyticsVisitPublisher::start($writer));
            $first = $reader->read();
            self::assertSame([[41, 2, 0, null, 'live', [self::FIRST, self::SECOND]]], self::visits($first, 2));
            self::assertSame([[40, 0, 0, 50, 'provisional', []]], self::visits($first, 1));
            Hilos::$rt->connectionsRegistry()['tab']->actions->setProbablyOffline(true);
            self::complete(AnalyticsVisitPublisher::start($writer));
            self::assertDisputed($reader->read(), $first, [41, 41, 41, 41], 42);

            self::load('close', [AnalyticsJournalRecord::wsConnectionClose('tab', 100)]);
            self::complete(AnalyticsVisitPublisher::start($writer));
            $split = $reader->read();
            self::assertSame(3, $split->visitCount);
            self::assertSame([
                [42, 1, 0, 100, 'closed', [self::FIRST]],
                [43, 1, 60_101, 70_000, 'provisional', [self::SECOND]],
            ], self::visits($split, 2));
            self::assertSame($first->snapshots[1]->id, $split->snapshots[1]->id);
            self::load('uncertain', [
                AnalyticsJournalRecord::wsConnectionOpen('bridge', null, 50),
                AnalyticsJournalRecord::wsConnectionAttach('bridge', 'main', null, null, 50),
            ]);
            self::complete(AnalyticsVisitPublisher::start($writer));
            self::assertDisputed($reader->read(), $first, [42, 42, 43, 43], 44);

            self::load('join', [AnalyticsJournalRecord::wsConnectionClose('bridge', 60_101)]);
            self::complete(AnalyticsVisitPublisher::start(self::writer(2)));
            $merged = $reader->read();
            self::assertSame(2, $merged->visitCount);
            self::assertSame([[44, 2, 0, 70_000, 'provisional', [self::FIRST, self::SECOND]]], self::visits($merged, 2));
            self::assertSame($first->snapshots[1]->id, $merged->snapshots[1]->id);
            self::assertSame(self::visits($first, 1), self::visits($merged, 1));
            self::assertSame(45, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
            self::assertSame([], Database::sql('SELECT id FROM hilos_analytics_visit_hold', index: self::PEER)->rows());
        });
    }

    /** An accepted move no longer links the histories by input. Its held number still joins both sides on absorption. */
    public function testMoveAndAbsorptionWhileDisputedKeepOneGroupUntilProof(): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        self::load('start', [
            AnalyticsJournalRecord::wsConnectionOpen('a', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('a', 'one', null, null, 0),
            AnalyticsJournalRecord::userAction(self::FIRST, 'a', null, 'edit', null, 10),
            self::actor(self::FIRST, 10),
            ...self::tab('b', 'one', 5, 50),
            AnalyticsJournalRecord::userAction(self::SECOND, 'b', null, 'save', null, 20),
            self::actor(self::SECOND, 20),
            AnalyticsJournalRecord::browserSessionIdentity('two', 'account', '9', 10),
            AnalyticsJournalRecord::browserSessionIdentity('three', 'account', '9', 10),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $original = $reader->read();
        self::assertSame([[1, 2, 0, null, 'uncertain', [self::FIRST, self::SECOND]]], self::visits($original, 1));
        $anchors = $original->anchors[$original->records[1][0]->id];
        self::assertSame([0, 5], self::column($anchors, 'startedTs'));
        self::load('gap', self::tab('later', 'one', 70_000, 80_000));
        self::complete(AnalyticsVisitPublisher::start($writer));
        self::assertSame([], $reader->read()->records[1]);
        self::load('move', [AnalyticsJournalRecord::wsConnectionAttach('b', 'two', null, null, 5)]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $moved = $reader->read();
        self::assertSame([null, [], [], true, true], [
            $moved->visitCount, $moved->records[1], $moved->records[2], $moved->snapshots[1]->undecided, $moved->snapshots[2]->undecided,
        ]);
        self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        foreach ([1, 2] as $session) {
            $holds = iterator_to_array(Hilos::$db->analyticsVisitHolds->forSnapshot($moved->snapshots[$session]->id));
            self::assertSame([1, 1], self::column($holds, 'visitNo'));
            self::assertSame([9, 9], self::column($holds, 'userId'));
            self::assertSame([$anchors[$session - 1]->connectionId, null], self::column($holds, 'connectionId'));
            self::assertSame([null, 'action:' . ($session === 1 ? self::FIRST : self::SECOND)], self::column($holds, 'sourceKey'));
        }

        // Same rows per session, same counts and flags, but the two action witnesses are on the wrong sides.
        Database::sql('UPDATE hilos_analytics_visit_hold SET source_key = IF(source_key = ?, ?, ?) WHERE source_key IS NOT NULL',
            ['action:' . self::FIRST, 'action:' . self::SECOND, 'action:' . self::FIRST], index: self::PEER);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $corrected = $reader->read();
        self::assertSame([$moved->throughInputId, 4, 4], [
            $corrected->throughInputId, $corrected->snapshots[1]->fromGeneration, $corrected->snapshots[2]->fromGeneration,
        ]);
        foreach ([1 => self::FIRST, 2 => self::SECOND] as $session => $key) {
            $holds = iterator_to_array(Hilos::$db->analyticsVisitHolds->forSnapshot($corrected->snapshots[$session]->id));
            self::assertCount(2, $holds);
            self::assertSame(['action:' . $key], array_values(array_filter(self::column($holds, 'sourceKey'))));
            self::assertSame([$anchors[$session - 1]->connectionId], array_values(array_filter(self::column($holds, 'connectionId'))));
        }

        self::load('absorb', [AnalyticsJournalRecord::browserSessionRename('two', 'three', 90_000)]);
        $pass = AnalyticsVisitPublisher::start(self::writer(2));
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertSame([1, 3], Hilos::$db->analyticsVisitSnapshots->stagedSessions(5, 0));
        self::assertSame(4, Hilos::$db->analyticsVisitHeads[1]->publishedGeneration);
        self::complete($pass);
        $absorbed = $reader->read();
        self::assertSame([1, 3], array_keys($absorbed->snapshots));
        self::assertSame([1 => [], 3 => []], $absorbed->records);
        self::assertSame(4, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_hold', index: self::PEER)->field('n'));

        self::load('settle', [AnalyticsJournalRecord::wsConnectionClose('a', 10)]);
        self::complete(AnalyticsVisitPublisher::start(self::writer(3)));
        $split = $reader->read();
        self::assertSame([6, 6, 3], [$split->snapshots[1]->fromGeneration, $split->snapshots[3]->fromGeneration, $split->visitCount]);
        self::assertSame([[2, 1, 0, 10, 'closed', [self::FIRST]], [3, 0, 70_000, 80_000, 'provisional', []]], self::visits($split, 1));
        self::assertSame([[4, 1, 5, 50, 'provisional', [self::SECOND]]], self::visits($split, 3));
        self::assertSame(5, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        self::assertSame([], Database::sql('SELECT id FROM hilos_analytics_visit_hold', index: self::PEER)->rows());
    }

    /**
     * @param AnalyticsVisitPublication $answer Disputed publication
     * @param AnalyticsVisitPublication $first Reference for the independent history
     * @param list<int> $numbers One visit number per retained witness
     * @param int $next Next unallocated number
     */
    private static function assertDisputed(AnalyticsVisitPublication $answer, AnalyticsVisitPublication $first, array $numbers, int $next): void
    {
        self::assertSame([true, null, [], [[]]], [$answer->undecided, $answer->visitCount, $answer->records[2], array_values($answer->events)]);
        self::assertSame($first->snapshots[1]->id, $answer->snapshots[1]->id);
        self::assertSame(self::visits($first, 1), self::visits($answer, 1));
        self::assertSame($next, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        self::assertSame($numbers, array_map(intval(...), array_column(Database::sql(
            'SELECT visit_no FROM hilos_analytics_visit_hold ORDER BY visit_no', index: self::PEER,
        )->rows(), 'visit_no')));
    }

    /** @param Closure(): void $exercise Scenario starting with the registered tab on a reachable node */
    private static function withLiveTab(Closure $exercise): void
    {
        $previous = Hilos::$rt;
        RtTruthSourceRegistry::register(WsConnectionReaderTestRtContext::connections, TruthSourceKeys::all(), self::WRITER);
        RtTruthSourceRegistry::registerDaemon(HilosClusterNode::RT_COLLECTION);
        try {
            Hilos::$rt = new WsConnectionReaderTestRtContext();
            Hilos::$rt->configure();
            Hilos::$rt->mountFeatureRuntime([]);
            ExecutionContext::run(new ExecutionFrame(), static fn () => Hilos::$rt->hilosClusterNodes->actions->publish(
                'west', 'West', NodeRole::Master->value, [], null, true, 1.0,
            ));
            Hilos::$rt->connectionsRegistry()->actions->register('tab', null);
            $exercise();
        } finally {
            Hilos::$rt = $previous;
            RtTruthSourceRegistry::unregisterDaemon(HilosClusterNode::RT_COLLECTION);
            RtTruthSourceRegistry::unregisterAgent(self::WRITER);
        }
    }

    /**
     * @param string $file Journal receipt name
     * @param list<array<string, mixed>> $records Source facts
     * @return int Last input id of the file
     */
    private static function load(string $file, array $records): int
    {
        $outcome = new AnalyticsJournalLoader(new AnalyticsStore())->load('west', $file, array_map(AnalyticsJournalRecord::encode(...), $records));
        self::assertSame([count($records), []], [$outcome->recordCount, $outcome->skipped]);
        self::assertNotNull($outcome->visitInputId);
        return $outcome->visitInputId;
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
     * @param int $ts Source time
     * @param AnalyticsActionActorKind $kind Confirmed participant
     * @return array<string, mixed> Actor evidence in the journal
     */
    private static function actor(string $key, int $ts, AnalyticsActionActorKind $kind = AnalyticsActionActorKind::Account): array
    {
        return AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(
            $key, $kind, $kind === AnalyticsActionActorKind::Guest ? null : 9, null, $ts,
        ));
    }

    /**
     * @param string $kind Transition
     * @param int $ts Source time
     * @param ?int $target Optional takeover target
     * @return array<string, mixed> Boundary for the shared browser
     */
    private static function boundary(string $kind, int $ts, ?int $target = null): array
    {
        return AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent('shared', 9, $target, 8, $kind, null, null, null, null, $ts));
    }

    /** @param AnalyticsVisitPublisher $pass Pass that has staged its one version */
    private static function loseStagedVersion(AnalyticsVisitPublisher $pass): void
    {
        Database::sql('DELETE FROM hilos_analytics_visit_snapshot WHERE from_generation = ?', [$pass->buildGeneration], index: self::PEER);
        try {
            $pass->step();
            self::fail('Losing a staged version must fail the pass.');
        } catch (ValidationException $failure) {
            self::assertStringContainsString('incomplete', $failure->getMessage());
        }
    }

    /**
     * @param AnalyticsVisitPublication $answer Result of a single read
     * @param string $state Expected availability
     * @param ?string $phase Expected writer phase
     */
    private static function assertWithheld(AnalyticsVisitPublication $answer, string $state, ?string $phase): void
    {
        self::assertSame([$state, $phase], [$answer->state, $answer->phase]);
        self::assertSame(array_fill(0, 10, null), [
            $answer->publishedGeneration, $answer->throughInputId, $answer->coveredThroughTs,
            $answer->incomplete, $answer->undecided, $answer->visitCount,
            $answer->snapshots, $answer->records, $answer->events, $answer->anchors,
        ]);
    }

    /**
     * @param AnalyticsSectionReader $reader Section read entry point
     * @param int $visitNo Held visit number
     */
    private static function assertVisitNumberUnavailable(AnalyticsSectionReader $reader, int $visitNo): void
    {
        $detail = $reader->visit($visitNo);
        $events = self::visitEventSnapshot($reader, $visitNo);
        self::assertWithheld($detail->publication, AnalyticsVisitPublication::UNAVAILABLE, AnalyticsVisitPublisher::READY);
        self::assertWithheld($events->publication, AnalyticsVisitPublication::UNAVAILABLE, AnalyticsVisitPublisher::READY);
        self::assertNull($detail->visit);
        self::assertSame([null, [], null, null], [$events->visit, $events->events, $events->total, $events->rowsBefore]);
    }

    /**
     * @param AnalyticsSectionReader $reader Section read entry point
     * @param int $visitNo Unknown or retired number
     */
    private static function assertVisitNumberAbsent(AnalyticsSectionReader $reader, int $visitNo): void
    {
        $detail = $reader->visit($visitNo);
        $events = self::visitEventSnapshot($reader, $visitNo);
        foreach ([$detail->publication, $events->publication] as $answer) {
            self::assertSame([AnalyticsVisitPublication::READY, false, 0], [$answer->state, $answer->undecided, $answer->visitCount]);
        }
        self::assertNull($detail->visit);
        self::assertSame([null, [], null, null], [$events->visit, $events->events, $events->total, $events->rowsBefore]);
    }

    /**
     * @param AnalyticsSectionReader $reader Section read entry point
     * @param int $visitNo Number to resolve
     * @return AnalyticsVisitEventSnapshot First numbered event page and its card
     */
    private static function visitEventSnapshot(AnalyticsSectionReader $reader, int $visitNo): AnalyticsVisitEventSnapshot
    {
        return $reader->visitEventSnapshot(
            $visitNo, AnalyticsWindowOrder::TIME_ASC, null, TableAnchorDirection::After, TableConstants::DEFAULT_WINDOW_SIZE, 0,
        );
    }

    /**
     * @param list<DbItem> $rows Published View items with magic properties
     * @param string $field Scalar property to compare, including nulls
     * @return list<mixed> One value per row in the reader's order
     */
    private static function column(array $rows, string $field): array
    {
        return array_map(static fn (DbItem $row): mixed => $row->$field, $rows);
    }

    /**
     * @param AnalyticsVisitPublication $answer Result of a single read
     * @param int $sessionId Selected session
     * @return list<array> Number, action count, interval, end and action links
     */
    private static function visits(AnalyticsVisitPublication $answer, int $sessionId): array
    {
        $visits = [];
        foreach ($answer->records[$sessionId] as $record) {
            $visits[] = [
                $record->visitNo, $record->actionCount, $record->startedTs, $record->endedTs, $record->endKind,
                array_values(array_filter(self::column($answer->events[$record->id], 'actionKey'))),
            ];
        }
        return $visits;
    }

    /**
     * @param AnalyticsVisitPublication $answer Whole publication
     * @return array<int, array> Session flags and visits with source links, excluding allocated row and visit numbers
     */
    private static function content(AnalyticsVisitPublication $answer): array
    {
        $histories = [];
        foreach ($answer->snapshots as $sessionId => $snapshot) {
            $visits = [];
            foreach ($answer->records[$sessionId] as $record) {
                self::assertSame($snapshot->id, $record->snapshotId);
                $events = [];
                foreach ($answer->events[$record->id] as $event) {
                    self::assertSame($record->id, $event->recordId);
                    $fields = $event->toArray(withId: false);
                    unset($fields['recordId']);
                    $events[] = $fields;
                }
                $connections = [];
                foreach ($answer->anchors[$record->id] as $anchor) {
                    self::assertSame($record->id, $anchor->recordId);
                    $connections[] = [$anchor->connectionId, $anchor->startedTs, $anchor->lastPresentTs];
                }
                $fields = $record->toArray(withId: false);
                unset($fields['snapshotId'], $fields['visitNo']);
                $visits[] = [$fields, $events, $connections];
            }
            $histories[$sessionId] = [$snapshot->incomplete, $snapshot->undecided, $snapshot->needsLiveness, $snapshot->hasProvisional, $visits];
        }
        return $histories;
    }
}
