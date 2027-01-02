<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Core\Analytics\AnalyticsActionActor;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsJournalAgent;
use Hilos\Core\Analytics\AnalyticsJournalDirectory;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsLossReason;
use Hilos\Core\Analytics\AnalyticsPageView;
use Hilos\Core\Analytics\AnalyticsPageViewKind;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\AnalyticsSectionReader;
use Hilos\Core\Analytics\AnalyticsSettingsCatalog;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Analytics\AnalyticsVisitCount;
use Hilos\Core\Analytics\AnalyticsVisitEventSnapshot;
use Hilos\Core\Analytics\AnalyticsVisitFactReader;
use Hilos\Core\Analytics\AnalyticsVisitInput;
use Hilos\Core\Analytics\AnalyticsVisitInputBatch;
use Hilos\Core\Analytics\AnalyticsVisitLoss;
use Hilos\Core\Analytics\AnalyticsVisitLossPage;
use Hilos\Core\Analytics\AnalyticsVisitProgress;
use Hilos\Core\Analytics\AnalyticsVisitPublication;
use Hilos\Core\Analytics\AnalyticsVisitPublicationReader;
use Hilos\Core\Analytics\AnalyticsVisitPublisher;
use Hilos\Core\Analytics\AnalyticsVisitSlice;
use Hilos\Core\Analytics\AnalyticsVisitSliceRow;
use Hilos\Core\Analytics\AnalyticsVisitStep;
use Hilos\Core\Analytics\AnalyticsWindowOrder;
use Hilos\Core\Analytics\AnalyticsWriterAgent;
use Hilos\Core\Analytics\DTO\AnalyticsJournalLoadedSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalPortionSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalProgressSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadySignalData;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseNames;
use Hilos\Database\View\Collection\DbCollection;
use Hilos\Database\View\Item\DbItem;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\TestWith;
use WeakMap;

/** The published answer after real group commits, switches and cleanup. */
final class AnalyticsVisitPublicationIntegrationTest extends AnalyticsVisitWriterIntegrationTestCase
{
    private const string FIRST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string SECOND = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string PAGE = 'cccccccccccccccccccccccccccccccc';
    private const string OPENING = 'dddddddddddddddddddddddddddddddd';
    private const string UNPROVEN = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
    private const string RETURN_RUN = 'ffffffffffffffffffffffffffffffff';

    /** @var int 2026-01-15 10:00:00 UTC */
    private const int TEN = 1_768_471_200_000;
    private const int MINUTE_MS = 60_000;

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

        self::complete(self::startCovered($writer, 0));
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
        self::assertSame(AnalyticsVisitStep::More, $next->step());
        self::assertSame(1, $reader->read(501)->publishedGeneration);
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
        $pass = self::startCovered($writer, 60_100);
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

        $failure = self::startCovered($writer, 60_100);
        self::assertSame(AnalyticsVisitStep::More, $failure->step());
        self::loseStagedVersion($failure);
        $kept = $reader->read();
        self::assertSame(['ready', 'failed', 2, $next, 60_100], [
            $kept->state, $kept->phase, $kept->publishedGeneration, $kept->throughInputId, $kept->coveredThroughTs,
        ]);
        self::assertSame(self::visits($new, 1), self::visits($kept, 1));
        self::complete(self::startCovered($writer, 60_100));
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
        $progress = $reader->readProgress(60_100);
        self::assertSame(['unavailable', 60_100, true, null, null, null], [
            $progress->state, $progress->journals->coveredThroughTs, $progress->hasUnaccountedInput,
            $progress->throughInputId, $progress->coveredThroughTs, $progress->throughLossId,
        ]);
        self::assertLosses($reader->readLosses(1, 4, 0, 60_100), [4, $later, 60_100, 0, null], []);
        self::complete(self::startCovered($writer, 60_100));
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

    /**
     * The tab leaves at 10:00 and the minute ends at 10:01. Only the moment both journals are proven through settles the
     * end, even with later events in other sessions. A return exactly at the end of the minute continues the visit.
     */
    public function testInclusiveMinuteOneMillisecondOverAndCoverageWithoutInput(): void
    {
        $opened = self::TEN - 600_000;
        $returned = self::TEN + self::MINUTE_MS;
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        self::requireNode('east');
        self::requireNode('west');
        $journals = new AnalyticsNodeJournals('east', 'west');
        try {
            // The first batch is loaded with its file. The writer has met both nodes, and neither has proven anything.
            $journals->append('west', self::TEN, [
                ...self::tab('first', 'exact', $opened, self::TEN),
                AnalyticsJournalRecord::userAction(self::FIRST, 'first', null, 'edit', null, $opened),
                self::actor(self::FIRST, $opened),
                ...self::tab('third', 'over', $opened, self::TEN),
                ...self::tab('fifth', 'waiting', $opened, self::TEN),
            ]);
            $journals->step('west', self::TEN + 10_000);
            self::complete(AnalyticsVisitPublisher::start($writer));
            $unproven = $reader->read();
            self::assertNull($unproven->coveredThroughTs);
            self::assertSame([[1, 1, $opened, self::TEN, 'provisional', [self::FIRST]]], self::visits($unproven, 1));
            self::assertSame([[2, 0, $opened, self::TEN, 'provisional', []]], self::visits($unproven, 2));
            self::assertSame([[3, 0, $opened, self::TEN, 'provisional', []]], self::visits($unproven, 3));
            self::assertProgress($reader->readProgress(self::TEN + 10_000), [null, false], ['east' => null, 'west' => null], [
                $unproven->throughInputId, null, 0,
            ]);

            // East proves 10:00:59.999. West cuts its journal at 10:01:00.000, before the later events of the same file.
            $journals->step('east', $returned - 1);
            $journals->append('west', $returned, [
                AnalyticsJournalRecord::wsConnectionOpen('second', null, $returned),
                AnalyticsJournalRecord::wsConnectionAttach('second', 'exact', null, null, $returned),
                AnalyticsJournalRecord::userAction(self::SECOND, 'second', null, 'save', null, $returned),
                self::actor(self::SECOND, $returned),
            ]);
            $journals->step('west', $returned);
            $journals->append('west', $returned + 9_000, [
                AnalyticsJournalRecord::wsConnectionClose('second', $returned + 8_000),
                ...self::tab('fourth', 'over', $returned + 1, $returned + 8_000),
                ...self::tab('sixth', 'later', $returned + 7_000, $returned + 8_000),
            ]);
            self::assertNull($reader->readProgress($returned + 9_000)->journals->coveredThroughTs);
            $journals->step('west', $returned + 10_000);
            self::assertProgress(
                $reader->readProgress($returned + 10_000), [$returned - 1, true], ['east' => 10_001, 'west' => 10_000],
                [$unproven->throughInputId, null, 0],
            );
            self::complete(AnalyticsVisitPublisher::start($writer));
            $short = $reader->read();
            self::assertSame([$returned - 1, 0, true], [
                $short->coveredThroughTs, $short->throughLossId, $short->snapshots[3]->hasProvisional,
            ]);
            self::assertGreaterThan($unproven->throughInputId, $short->throughInputId);
            self::assertSame(
                [[1, 2, $opened, $returned + 8_000, 'provisional', [self::FIRST, self::SECOND]]], self::visits($short, 1),
            );
            self::assertSame([
                [2, 0, $opened, self::TEN, 'closed', []], [4, 0, $returned + 1, $returned + 8_000, 'provisional', []],
            ], self::visits($short, 2));
            self::assertSame(self::visits($unproven, 3), self::visits($short, 3));

            // One more millisecond of common proof, without any input.
            $journals->step('east', $returned + 9_999);
            self::assertProgress(
                $reader->readProgress($returned + 10_000), [$returned, false], ['east' => 1, 'west' => 10_000],
                [$short->throughInputId, $returned - 1, 0],
            );
            self::complete(AnalyticsVisitPublisher::start($writer));
            $settled = $reader->read();
            self::assertSame([$short->throughInputId, $returned, 0, false], [
                $settled->throughInputId, $settled->coveredThroughTs, $settled->throughLossId, $settled->snapshots[3]->hasProvisional,
            ]);
            self::assertSame([[3, 0, $opened, self::TEN, 'closed', []]], self::visits($settled, 3));
            self::assertSame(self::TEN, $settled->records[3][0]->lastPresentTs);
            self::assertSame(self::visits($short, 1), self::visits($settled, 1));
            self::assertSame(self::visits($short, 2), self::visits($settled, 2));
        } finally {
            $journals->remove();
        }
    }

    /** A later moment or a later loss needs a new marker alone. A node without a proof moves nothing back. */
    public function testCoverageAndLossesCatchUpWithoutChangingTheRows(): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        $cutoff = self::load('day', [
            ...self::tab('first', 'one', 0, 100),
            AnalyticsJournalRecord::userAction(self::FIRST, 'first', null, 'edit', null, 10),
            self::actor(self::FIRST, 10),
            ...self::tab('second', 'two', 0, 200),
        ]);
        self::complete(self::startCovered($writer, 60_200));
        $rows = self::storedHistories();
        $markers = [Hilos::$db->analyticsVisitSnapshots->marker(1)->id];
        self::assertSame([1, $cutoff, 60_200, 0], self::boundaries($reader->read()));
        self::assertSame([false, false], self::column(array_values($reader->read()->snapshots), 'hasProvisional'));

        self::proveJournal(120_000);
        self::assertProgress($reader->readProgress(120_000), [120_000, false], ['west' => 0], [$cutoff, 60_200, 0]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        self::assertSame([2, $cutoff, 120_000, 0], self::boundaries($reader->read()));
        self::assertSame($rows, self::storedHistories());
        $markers[] = Hilos::$db->analyticsVisitSnapshots->marker(2)->id;

        // The moments agree and no visit input is waiting. The loss alone puts the publication behind.
        self::loadLoss('lost', 3, 50, 60);
        self::assertProgress($reader->readProgress(120_000), [120_000, true], ['west' => 0], [$cutoff, 120_000, 0]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        self::assertSame([3, $cutoff, 120_000, 1], self::boundaries($reader->read()));
        self::assertSame($rows, self::storedHistories());
        $markers[] = Hilos::$db->analyticsVisitSnapshots->marker(3)->id;
        self::assertCount(3, array_unique($markers));

        self::requireNode('east');
        self::assertProgress($reader->readProgress(120_000), [null, false], ['east' => null, 'west' => 0], [$cutoff, 120_000, 1]);
        self::complete(AnalyticsVisitPublisher::start($writer), false);
        self::assertSame([3, $cutoff, 120_000, 1], self::boundaries($reader->read()));
        self::assertSame($rows, self::storedHistories());
    }

    /**
     * A guest acts at 23:59 and the fact arrives at 00:05, after 00:04 was proven. The moment covers what the journal
     * had accepted, so the fact and a loss of the same minute show as unaccounted input until the next switch.
     */
    public function testLateFactAndLossShowAroundTheSwitchAtTheSameMoment(): void
    {
        $midnight = 86_400_000;
        $proven = $midnight + 240_000;
        $reader = new AnalyticsVisitPublicationReader();
        $evening = self::load('evening', [
            ...self::tab('tab', 'night', $midnight - 120_000, $midnight + 120_000),
            AnalyticsJournalRecord::loss(AnalyticsLossReason::JOURNAL_FULL, 5, $midnight - 600_000, $midnight - 540_000),
            AnalyticsJournalRecord::loss(AnalyticsLossReason::RESTORE, 1, $midnight, $midnight + 10),
            AnalyticsJournalRecord::loss(AnalyticsLossReason::RECORD_DROPPED, 2, $midnight - 1, $midnight + 10),
        ]);
        self::proveJournal(null);
        self::assertSame('waiting', $reader->readLosses(1, 1, 0, $midnight - 1)->state);
        $waiting = $reader->readProgress($proven);
        self::assertSame(['waiting', $evening, 3, null, null, null], [
            $waiting->state, $waiting->latestInputId, $waiting->latestLossId, $waiting->hasUnaccountedInput,
            $waiting->throughInputId, $waiting->throughLossId,
        ]);
        $writer = self::writer();
        self::complete(AnalyticsVisitPublisher::start($writer));
        $known = [
            [1, 'west', 'journal_full', 5, $midnight - 600_000, $midnight - 540_000],
            [3, 'west', 'record_dropped', 2, $midnight - 1, $midnight + 10],
        ];
        self::assertLosses($reader->readLosses(1, 1, 0, $midnight - 1), [1, $evening, null, 3, null], $known);

        self::complete(self::startCovered($writer, $proven));
        $before = $reader->read();
        self::assertSame([2, $evening, $proven, 3], self::boundaries($before));
        self::assertSame([[1, 0, $midnight - 120_000, $midnight + 120_000, 'closed', []]], self::visits($before, 1));
        self::assertSame(['unknown'], self::groupsAt($reader, 2, $midnight - 1));

        $late = self::load('late', [
            AnalyticsJournalRecord::userAction(self::FIRST, 'tab', null, 'read', null, $midnight - self::MINUTE_MS),
            self::actor(self::FIRST, $midnight - self::MINUTE_MS, AnalyticsActionActorKind::Guest),
        ]);
        self::assertGreaterThan($evening, $late);
        self::assertProgress(
            $reader->readProgress($midnight + 300_000), [$proven, true], ['west' => self::MINUTE_MS], [$evening, $proven, 3],
        );
        self::loadLoss('late loss', 4, $midnight - 50_000, $midnight - 40_000);
        $pending = $reader->readProgress($midnight + 300_000);
        self::assertSame([$late, 4, 4, 12], [
            $pending->latestInputId, $pending->latestLossId, $pending->journals->nodes[0]->lossCount, $pending->journals->nodes[0]->lostEvents,
        ]);
        self::assertSame(self::content($before), self::content($reader->read()));
        self::assertSame(['unknown'], self::groupsAt($reader, 2, $midnight - 1));
        self::assertLosses($reader->readLosses(1, 2, 0, $midnight - 1), [2, $evening, $proven, 3, null], $known);

        self::complete(AnalyticsVisitPublisher::start($writer));
        $after = $reader->read();
        self::assertSame([3, $late, $proven, 4], self::boundaries($after));
        self::assertSame($late, Hilos::$db->analyticsVisitSnapshots->marker(3)->observedInputId);
        self::assertSame([[1, 1, $midnight - 120_000, $midnight + 120_000, 'closed', [self::FIRST]]], self::visits($after, 1));
        self::assertSame(['guest'], self::groupsAt($reader, 3, $midnight - 1));
        self::assertProgress(
            $reader->readProgress($midnight + 300_000), [$proven, false], ['west' => self::MINUTE_MS], [$late, $proven, 4],
        );
        $known[] = [4, 'west', 'journal_full', 4, $midnight - 50_000, $midnight - 40_000];
        self::assertLosses($reader->readLosses(1, 3, 0, $midnight - 1), [3, $late, $proven, 4, null], $known);
        self::assertLosses($reader->readLosses(1, 3, 0, $midnight - 1, limit: 2), [3, $late, $proven, 4, 3], array_slice($known, 0, 2));
        self::assertLosses($reader->readLosses(1, 3, 0, $midnight - 1, limit: 2, afterId: 3), [3, $late, $proven, 4, null], [$known[2]]);
        self::assertLosses($reader->readLosses(1, 3, $midnight + 11, $proven), [3, $late, $proven, 4, null], []);
        foreach ([
            $reader->readLosses(1, 2, 0, $midnight - 1), $reader->readLosses(2, 3, 0, $midnight - 1), $reader->readLosses(1, 3, 1, 0),
            $reader->readLosses(1, 3, 0, 1, limit: 0), $reader->readLosses(1, 3, 0, 1, limit: 501), $reader->readLosses(1, 3, 0, 1, afterId: -1),
        ] as $refused) {
            self::assertEquals(new AnalyticsVisitLossPage('unavailable'), $refused);
        }

        Database::sql('RENAME TABLE hilos_analytics_loss TO hilos_analytics_loss_away', index: self::PEER);
        try {
            self::assertEquals(new AnalyticsVisitProgress('failed'), $reader->readProgress($proven));
            self::assertEquals(new AnalyticsVisitLossPage('failed'), $reader->readLosses(1, 3, 0, $midnight - 1));
        } finally {
            Database::sql('RENAME TABLE hilos_analytics_loss_away TO hilos_analytics_loss', index: self::PEER);
        }

        // A head from before the field existed cannot say which losses its publication took in.
        Database::sql('UPDATE hilos_analytics_visit_head SET through_loss_id = NULL', index: self::PEER);
        self::assertEquals(new AnalyticsVisitLossPage('unavailable'), $reader->readLosses(1, 3, 0, $midnight - 1));
        $legacy = $reader->readProgress($proven);
        self::assertSame(['ready', null, null], [$legacy->state, $legacy->hasUnaccountedInput, $legacy->throughLossId]);
        self::assertFalse(Database::hasOpenTransactions());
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

    /** A lost close on a later node affects the overlap from that tab's opening. */
    public function testLaterIncompleteTabKeepsTheProvenPrefix(): void
    {
        self::withLiveTab(function (): void {
            $reader = new AnalyticsVisitPublicationReader();
            $writer = self::writer();
            $firstFile = [
                AnalyticsJournalRecord::wsConnectionOpen('tab', null, -60_000),
                AnalyticsJournalRecord::wsConnectionAttach('tab', 'first', null, null, -60_000),
                AnalyticsJournalRecord::userAction(self::FIRST, 'tab', null, 'read', null, -50_000),
                self::actor(self::FIRST, -50_000),
            ];
            $lateFile = [
                AnalyticsJournalRecord::wsConnectionOpen('late', null, 60_000, self::OPENING),
                AnalyticsJournalRecord::wsConnectionAttach('late', 'first', null, null, 60_000),
                AnalyticsJournalRecord::wsRunEnd(self::OPENING, 61_000),
            ];
            $read = static function (int $generation, int $at, ?int $from = null) use ($reader): array {
                $page = $reader->readSlices(1, $generation, $at, fromTs: $from);
                self::assertSame(['ready', 1, $generation, null], [$page->state, $page->attempt, $page->publishedGeneration, $page->next]);
                return array_map(static fn ($row): array => (array)$row->slice, $page->rows);
            };
            $prefix = new AnalyticsVisitSlice(1, -60_000, -50_000, null, 'signed_in', 'open', null, null, null, false);
            $opening = new AnalyticsVisitSlice(1, -60_000, -60_000, -50_000, 'unknown', 'open', null, null, null, false);
            self::load('evening', $firstFile);
            self::complete(AnalyticsVisitPublisher::start($writer));
            $evening = $reader->read();
            $point = $read(1, -1);
            $stream = $read(1, -1, -60_001);
            self::assertSame([(array)$prefix], $point);
            self::assertSame([(array)$opening, (array)$prefix], $stream);

            self::load('morning', $lateFile, 'east');
            self::complete(AnalyticsVisitPublisher::start(self::writer(2)));
            $morning = $reader->read();
            self::assertSame([true, false, 1, 2], [
                $morning->incomplete, $morning->undecided, $morning->visitCount, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo,
            ]);
            self::assertTrue($morning->records[1][0]->incomplete);
            self::assertSame(self::visits($evening, 1), self::visits($morning, 1));
            self::assertSame([[-60_000, 60_000], [60_000, 60_000]], array_map(
                static fn ($anchor): array => [$anchor->startedTs, $anchor->lastPresentTs],
                $morning->anchors[$morning->records[1][0]->id],
            ));
            self::assertSame([], iterator_to_array(Hilos::$db->analyticsVisitHolds->forSnapshot($morning->snapshots[1]->id), false));
            self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 1));
            $after = [$read(2, -1), $read(2, -1, -60_001), $read(2, 59_999), $read(2, 60_000), $read(2, 61_000)];

            $this->rebuildAnalyticsSchema();
            self::load('evening', $firstFile);
            self::load('morning', $lateFile, 'east');
            self::complete(AnalyticsVisitPublisher::start(self::writer()));
            self::assertSame(self::content($morning), self::content($reader->read()));
            $first = [$read(1, -1), $read(1, -1, -60_001), $read(1, 59_999), $read(1, 60_000), $read(1, 61_000)];
            self::assertSame($after, $first, 'Replacement and first morning publication see the same evidence');
            $late = new AnalyticsVisitSlice(1, -60_000, 60_000, null, 'signed_in', 'open', null, null, null, true);
            $expected = [$point, $stream, $point, [(array)$late], [(array)$late]];
            self::assertSame($expected, $after, 'Replacement after cleanup');
            self::assertSame($expected, $first, 'First morning publication');
        });
    }

    /**
     * @param bool $laterExact Whether a late exact tab resolves an uncertain end or the reverse happens
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLaterTabChangesTheEndWithoutChangingEarlierLoss(bool $laterExact): void
    {
        $base = $laterExact ? [
            ...self::lostTab('base', self::OPENING, 0, 2000),
            AnalyticsJournalRecord::wsConnectionIpChange('base', '192.0.2.1', 600),
        ] : [
            ...self::tab('base', 'first', 0, 1000),
            ...self::lostTab('overlap', self::OPENING, 100, 200),
        ];
        array_push($base,
            AnalyticsJournalRecord::userAction(self::FIRST, 'base', null, 'edit', null, 10),
            self::actor(self::FIRST, 10),
        );
        $later = $laterExact ? self::tab('later', 'first', 400, 2500) : self::lostTab('later', self::SECOND, 900, 1500);
        $at = $laterExact ? 100 : 500;
        $first = $laterExact ? 10 : 100;
        $reader = new AnalyticsVisitPublicationReader();
        self::load('initial', $base);
        self::complete(AnalyticsVisitPublisher::start(self::writer()));
        $before = $reader->read();
        $point = [(array)new AnalyticsVisitSlice(1, 0, $first, null, 'signed_in', 'open', null, null, null, !$laterExact)];
        $stream = [
            (array)new AnalyticsVisitSlice(1, 0, 0, 10, 'unknown', 'open', null, null, null, false),
        ];
        if (!$laterExact) {
            $stream[] = (array)new AnalyticsVisitSlice(1, 0, 10, 100, 'signed_in', 'open', null, null, null, false);
        }
        array_push($stream, ...$point);
        self::assertSame($point, self::datedRows($reader, 1, $at));
        self::assertSame($stream, self::datedRows($reader, 1, $at, -1));
        $end = $before->records[1][0];
        self::assertSame(
            $laterExact ? ['uncertain', null, 600, 2000] : ['provisional', 1000, 1000, 1000],
            [$end->endKind, $end->endedTs, $end->lastPresentTs, $end->endedByTs],
        );

        $input = self::load('later', $later, 'east');
        $pass = AnalyticsVisitPublisher::start(self::writer(2));
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        do {
            $step = $pass->step();
        } while ($step === AnalyticsVisitStep::More);
        self::assertSame(AnalyticsVisitStep::Published, $step);
        $after = $reader->read();
        self::assertSame([2, $input], [$after->publishedGeneration, $after->throughInputId]);
        $end = $after->records[1][0];
        self::assertSame(
            $laterExact ? [1, 'provisional', 2500, 2500, 2500] : [1, 'uncertain', null, 1000, 1500],
            [$end->visitNo, $end->endKind, $end->endedTs, $end->lastPresentTs, $end->endedByTs],
        );
        $expected = [$point, $stream];
        $replacement = [self::datedRows($reader, 2, $at), self::datedRows($reader, 2, $at, -1)];
        self::assertNotNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 1));
        self::complete($pass, false);
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 1));
        self::assertSame($replacement, [self::datedRows($reader, 2, $at), self::datedRows($reader, 2, $at, -1)]);
        $endAt = $laterExact ? 2500 : 1000;
        $upperAt = $laterExact ? 2500 : 1500;
        $terminal = [
            self::datedRows($reader, 2, $endAt - 1), self::datedRows($reader, 2, $endAt),
            self::datedRows($reader, 2, $upperAt),
        ];

        $this->rebuildAnalyticsSchema();
        self::load('later', $later, 'east');
        self::load('initial', $base);
        self::complete(AnalyticsVisitPublisher::start(self::writer()));
        $fresh = [self::datedRows($reader, 1, $at), self::datedRows($reader, 1, $at, -1)];
        self::assertSame($terminal, [
            self::datedRows($reader, 1, $endAt - 1), self::datedRows($reader, 1, $endAt), self::datedRows($reader, 1, $upperAt),
        ]);
        self::assertSame($expected, $replacement, 'Replacement at the earlier cutoff');
        self::assertSame($expected, $fresh, 'First calculation with both files');
        self::assertSame($laterExact ? [
            [(array)new AnalyticsVisitSlice(1, 0, 400, null, 'signed_in', 'open', null, null, null, true)],
            [(array)new AnalyticsVisitSlice(1, 0, 2500, null, 'signed_in', 'closed', 2500, null, null, true)],
            [(array)new AnalyticsVisitSlice(1, 0, 2500, null, 'signed_in', 'closed', 2500, null, null, true)],
        ] : [
            $point,
            [(array)new AnalyticsVisitSlice(1, 0, 1000, null, 'signed_in', 'uncertain', null, 1000, null, true)],
            [(array)new AnalyticsVisitSlice(1, 0, 1500, null, 'signed_in', 'uncertain', null, 1000, 1500, true)],
        ], $terminal);
    }

    /**
     * A later close or a proven return has its own effect after the earlier loss.
     *
     * @param bool $return Whether a returning tab follows the last proven presence
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLossBeforeALaterCloseOrReturn(bool $return): void
    {
        $initial = $return ? [
            ...self::lostTab('base', self::OPENING, 0, 2000),
            AnalyticsJournalRecord::wsConnectionIpChange('base', '192.0.2.1', 600),
        ] : [
            ...self::tab('base', 'first', 0, 1000),
            ...self::lostTab('overlap', self::OPENING, 100, 200),
        ];
        $later = $return ? self::tab('return', 'first', 700, 2500) : [AnalyticsJournalRecord::wsConnectionClose('overlap', 500)];
        $reader = new AnalyticsVisitPublicationReader();
        $cutoff = $return ? 650 : 250;
        $prefix = new AnalyticsVisitSlice(1, 0, 0, $return ? 600 : 100, 'unknown', 'open', null, null, null, false);
        $loss = new AnalyticsVisitSlice(
            1, 0, $return ? 600 : 100, null, 'unknown', $return ? 'uncertain' : 'open', null, $return ? 600 : null, null, true,
        );
        $read = static fn (int $p): array => [self::datedRows($reader, $p, $cutoff), self::datedRows($reader, $p, $cutoff, -1)];
        $expected = [[(array)$loss], [(array)$prefix, (array)$loss]];
        $input = self::load('initial', $initial);
        self::complete(AnalyticsVisitPublisher::start(self::writer()));
        self::assertSame([1, $input], [$reader->read()->publishedGeneration, $reader->read()->throughInputId]);
        self::assertSame($expected, $read(1));
        if ($return) {
            self::assertSame([(array)new AnalyticsVisitSlice(1, 0, 2000, null, 'unknown', 'uncertain', null, 600, 2000, true)],
                self::datedRows($reader, 1, 2000));
        }

        $assertLater = static function (int $p, int $input) use ($reader, $return): void {
            $publication = $reader->read();
            $end = $publication->records[1][0];
            $close = $return ? 2500 : 1000;
            self::assertSame([$p, $input, 1, 1, $close], [
                $publication->publishedGeneration, $publication->throughInputId, $publication->visitCount, $end->visitNo, $end->endedTs,
            ]);
            if ($return) {
                $open = new AnalyticsVisitSlice(1, 0, 700, null, 'unknown', 'open', null, null, null, false);
                self::assertSame([(array)$open], self::datedRows($reader, $p, 700));
                self::assertSame([(array)$open], self::datedRows($reader, $p, 800));
                self::assertSame([
                    (array)new AnalyticsVisitSlice(1, 0, 600, 700, 'unknown', 'uncertain', null, 600, null, true),
                    (array)$open,
                ], self::datedRows($reader, $p, 800, 600));
            } else {
                self::assertSame([(array)new AnalyticsVisitSlice(1, 0, 100, null, 'unknown', 'open', null, null, null, true)],
                    self::datedRows($reader, $p, 500));
            }
            self::assertSame([(array)new AnalyticsVisitSlice(1, 0, $close, null, 'unknown', 'closed', $close, null, null, !$return)],
                self::datedRows($reader, $p, $close));
        };
        $node = $return ? 'east' : 'west';
        $input = self::load('later', $later, $node);
        $writer = self::writer(2);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $replacement = $read(2);
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 1));
        self::complete(AnalyticsVisitPublisher::start($writer), false);
        self::assertSame($replacement, $read(2));
        $assertLater(2, $input);

        $this->rebuildAnalyticsSchema();
        self::load('initial', $initial);
        $freshInput = self::load('later', $later, $node);
        self::complete(AnalyticsVisitPublisher::start(self::writer()));
        self::assertSame($expected, $read(1), 'First calculation with both files');
        self::assertSame($expected, $replacement, 'Replacement after cleanup and repeat');
        $assertLater(1, $freshInput);
    }

    /** A new connection at the old lower bound cannot adopt an unlinked tail. */
    public function testAnUnlinkedTailSurvivesAConnectionAtItsLowerBound(): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        self::load('earlier source', [
            ...self::lostTab('old', self::OPENING, 0, 2000),
            AnalyticsJournalRecord::wsConnectionIpChange('old', '192.0.2.1', 600),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $tail = (array)new AnalyticsVisitSlice(1, 0, 600, null, 'unknown', 'uncertain', null, 600, null, true);
        self::assertSame([$tail], self::datedRows($reader, 1, 650));
        Database::sql('DELETE FROM hilos_analytics_ws_connection WHERE accept_key = ?', ['old']);
        self::assertSame(1, Database::affectedRows());
        $input = self::load('independent source', self::tab('new', 'first', 600, 2500));
        self::complete(AnalyticsVisitPublisher::start($writer));
        $replaced = $reader->read();
        self::assertSame([2, $input, 1, 2], [
            $replaced->publishedGeneration, $replaced->throughInputId, $replaced->visitCount, $replaced->records[1][0]->visitNo,
        ]);
        $new = (array)new AnalyticsVisitSlice(2, 600, 600, null, 'unknown', 'open', null, null, null, false);
        self::assertSame([$tail, $new], self::datedRows($reader, 2, 650));
        self::assertSame([
            (array)new AnalyticsVisitSlice(1, 0, 0, 600, 'unknown', 'open', null, null, null, false),
            $tail,
            $new,
        ], self::datedRows($reader, 2, 650, -1));
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 1));
    }

    /**
     * @param bool $laterPresence Whether presence invalidates the close or the close contradicts a run end
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testConflictingEndAffectsItsOwnSourceMoment(bool $laterPresence): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        $initial = [
            AnalyticsJournalRecord::wsConnectionOpen('tab', null, 0, self::OPENING),
            AnalyticsJournalRecord::wsConnectionAttach('tab', 'first', null, null, 0),
            AnalyticsJournalRecord::wsConnectionClose('tab', 1000),
        ];
        self::load('closed', $initial);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $prefix = self::datedRows($reader, 1, 500);
        self::assertSame([(array)new AnalyticsVisitSlice(1, 0, 0, null, 'unknown', 'open', null, null, null, false)], $prefix);
        $closed = [(array)new AnalyticsVisitSlice(1, 0, 1000, null, 'unknown', 'closed', 1000, null, null, false)];
        $closedStream = [
            (array)new AnalyticsVisitSlice(1, 0, 0, 1000, 'unknown', 'open', null, null, null, false),
            ...$closed,
        ];
        foreach ([1000, 1100, 1199] as $at) {
            self::assertSame($closed, self::datedRows($reader, 1, $at));
            self::assertSame($closedStream, self::datedRows($reader, 1, $at, -1));
        }
        $conflict = [$laterPresence
            ? AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.1', 1200)
            : AnalyticsJournalRecord::wsRunEnd(self::OPENING, 900)];
        $input = self::load('conflict', $conflict);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $publication = $reader->read();
        $record = $publication->records[1][0];
        self::assertSame([2, $input, true, $laterPresence ? null : 1000], [
            $publication->publishedGeneration, $publication->throughInputId, $record->incomplete, $record->endedTs,
        ]);
        $early = $laterPresence ? $prefix : [(array)new AnalyticsVisitSlice(1, 0, 0, null, 'unknown', 'uncertain', null, 0, null, true)];
        self::assertSame($early, self::datedRows($reader, 2, 500));
        self::assertSame($early, self::datedRows($reader, 2, 500, -1));
        $edge = $laterPresence ? 1200 : 1000;
        $changed = [(array)new AnalyticsVisitSlice(
            1, 0, $edge, null, 'unknown', $laterPresence ? 'uncertain' : 'closed',
            $laterPresence ? null : 1000, $laterPresence ? 1200 : null, null, true,
        )];
        $assertEnd = static function (int $p) use ($reader, $laterPresence, $closed, $closedStream, $changed, $edge): void {
            self::assertSame($changed, self::datedRows($reader, $p, $edge));
            if ($laterPresence) {
                foreach ([1000, 1100, 1199] as $at) {
                    self::assertSame($closed, self::datedRows($reader, $p, $at));
                    self::assertSame($closedStream, self::datedRows($reader, $p, $at, -1));
                }
                self::assertSame([
                    $closedStream[0],
                    (array)new AnalyticsVisitSlice(1, 0, 1000, 1200, 'unknown', 'closed', 1000, null, null, false),
                    ...$changed,
                ], self::datedRows($reader, $p, 1200, -1));
            } else {
                $bounded = (array)new AnalyticsVisitSlice(1, 0, 900, null, 'unknown', 'uncertain', null, 0, 900, true);
                self::assertSame([$bounded], self::datedRows($reader, $p, 999));
                self::assertSame([
                    (array)new AnalyticsVisitSlice(1, 0, 0, 900, 'unknown', 'uncertain', null, 0, null, true), $bounded,
                ], self::datedRows($reader, $p, 999, -1));
            }
        };
        $assertEnd(2);
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 1));
        $this->rebuildAnalyticsSchema();
        if ($laterPresence) {
            self::load('closed', $initial);
            $input = self::load('conflict', $conflict);
        } else {
            self::load('launch bound', $conflict);
            $input = self::load('closed', $initial);
        }
        self::complete(AnalyticsVisitPublisher::start(self::writer()));
        self::assertSame([1, $input], [$reader->read()->publishedGeneration, $reader->read()->throughInputId]);
        $assertEnd(1);
    }

    /**
     * @param int $runEnd Original upper bound on the second tab
     * @param ?int $firstPoint Later proof on the closing tab
     * @param int $secondPoint Proof on the second tab
     * @param bool $third Whether a third launch supplies an intermediate proof
     */
    #[TestWith([900, 1200, 1300, false])]
    #[TestWith([900, null, 1300, false])]
    #[TestWith([900, 1200, 950, false])]
    #[TestWith([1100, 1200, 1300, false])]
    #[TestWith([900, 1200, 1300, true])]
    #[TestWith([900, 1300, 1300, false])]
    public function testEarlierCloseUsesTheRunBoundAtItsOwnMoment(int $runEnd, ?int $firstPoint, int $secondPoint, bool $third): void
    {
        $initial = [
            ...self::tab('tab', 'first', 0, 1000),
            ...self::lostTab('lost', self::OPENING, 100, $runEnd),
        ];
        $later = [AnalyticsJournalRecord::wsConnectionIpChange('lost', '192.0.2.2', $secondPoint)];
        if ($firstPoint !== null) {
            $later[] = AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.1', $firstPoint);
        }
        if ($third) {
            array_push($initial, ...self::lostTab('third', self::SECOND, 200, 950));
            $later[] = AnalyticsJournalRecord::wsConnectionIpChange('third', '192.0.2.3', 1250);
        }

        $prefix = [
            [1, 0, 0, 100, 'unknown', 'open', null, null, null, false],
            [1, 0, 100, 1000, 'unknown', 'open', null, null, null, true],
        ];
        $prior = $runEnd === 900 ? [
            ...$prefix,
            [1, 0, 1000, null, 'unknown', 'closed', 1000, null, null, true],
        ] : [
            ...$prefix,
            [1, 0, 1000, 1100, 'unknown', 'uncertain', null, 1000, null, true],
            [1, 0, 1100, null, 'unknown', 'uncertain', null, 1000, 1100, true],
        ];
        $changed = $prior;
        $changed[array_key_last($changed)][3] = $firstPoint ?? 1300;
        if ($secondPoint === 950) {
            $changed = [...$prefix, [1, 0, 1000, 1200, 'unknown', 'uncertain', null, 1000, null, true]];
        }
        if ($firstPoint === 1200) {
            $changed[] = [1, 0, 1200, $third ? 1250 : ($secondPoint === 950 ? null : 1300), 'unknown', 'uncertain', null, 1200, null, true];
        }
        if ($third) {
            $changed[] = [1, 0, 1250, 1300, 'unknown', 'uncertain', null, 1250, null, true];
        }
        if ($secondPoint === 1300) {
            $changed[] = [1, 0, 1300, null, 'unknown', 'uncertain', null, 1300, null, true];
        }
        $this->checkEndRevision(
            $initial, $later, [99, 100, 949, 950, 999, 1000, 1099, 1100, 1199, 1200, 1249, 1250, 1299, 1300],
            $prior, $changed,
            [$runEnd === 900 ? [1, 0, 'closed', 1000, 1000, 1000, true, []] : [1, 0, 'uncertain', null, 1000, 1100, true, []]],
            [[1, 0, 'uncertain', null, $secondPoint === 950 ? 1200 : 1300, null, true, []]],
        );
    }

    /** @param bool $exact Whether the source contradicts the launch bound with an exact close */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testRunEndBeforeLaterProof(bool $exact): void
    {
        $prior = [
            [1, 0, 0, 900, 'unknown', 'uncertain', null, 0, null, true],
            [1, 0, 900, null, 'unknown', 'uncertain', null, 0, 900, true],
        ];
        $this->checkEndRevision(
            self::lostTab('tab', self::OPENING, 0, 900),
            [$exact ? AnalyticsJournalRecord::wsConnectionClose('tab', 1200)
                : AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.1', 1200)],
            [0, 899, 900, 1199, 1200], $prior, [
                $prior[0],
                [1, 0, 900, 1200, 'unknown', 'uncertain', null, 0, 900, true],
                $exact ? [1, 0, 1200, null, 'unknown', 'closed', 1200, null, null, true]
                    : [1, 0, 1200, null, 'unknown', 'uncertain', null, 1200, null, true],
            ],
            [[1, 0, 'uncertain', null, 0, 900, true, []]],
            [$exact ? [2, 0, 'closed', 1200, 1200, 1200, true, []] : [2, 0, 'uncertain', null, 1200, null, true, []]],
            1,
        );
    }

    /** @param bool $continuous Whether an independent connection covers the later proof */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testOpeningAfterAnEarlierClose(bool $continuous): void
    {
        $prefix = [
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, 1100, 'unknown', 'closed', 1000, null, null, false],
        ];
        $this->checkEndRevision(
            [...self::tab('tab', 'first', 0, 1000),
                ...($continuous ? self::tab('later', 'first', 1100, 1400) : self::lostTab('later', self::OPENING, 1100, 1150))],
            [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.1', 1300)],
            [999, 1000, 1099, 1100, 1149, 1150, 1299, 1300, 1400],
            $continuous ? [
                ...$prefix,
                [1, 0, 1100, 1400, 'unknown', 'open', null, null, null, false],
                [1, 0, 1400, null, 'unknown', 'closed', 1400, null, null, false],
            ] : [
                ...$prefix,
                [1, 0, 1100, 1150, 'unknown', 'uncertain', null, 1100, null, true],
                [1, 0, 1150, null, 'unknown', 'uncertain', null, 1100, 1150, true],
            ],
            $continuous ? [
                ...$prefix,
                [1, 0, 1100, 1300, 'unknown', 'open', null, null, null, false],
                [1, 0, 1300, 1400, 'unknown', 'open', null, null, null, true],
                [1, 0, 1400, null, 'unknown', 'uncertain', null, 1400, null, true],
            ] : [
                ...$prefix,
                [1, 0, 1100, 1150, 'unknown', 'uncertain', null, 1100, null, true],
                [1, 0, 1150, 1300, 'unknown', 'uncertain', null, 1100, 1150, true],
                [1, 0, 1300, null, 'unknown', 'uncertain', null, 1300, null, true],
            ],
            [$continuous ? [1, 0, 'closed', 1400, 1400, 1400, false, []] : [1, 0, 'uncertain', null, 1100, 1150, true, []]],
            [[1, 0, 'uncertain', null, $continuous ? 1400 : 1300, null, true, []]],
        );
    }

    /**
     * @param int $cut Sign-in before, at or after the exact close
     * @param bool $continuous Whether another connection spans the change
     */
    #[TestWith([900, false])]
    #[TestWith([1000, false])]
    #[TestWith([1100, false])]
    #[TestWith([1100, true])]
    public function testIdentityAtAnEarlierEnd(int $cut, bool $continuous): void
    {
        $gap = $cut > 1000 && !$continuous;
        $end = $continuous ? 1400 : 1000;
        $prefix = [
            [1, 0, 0, 10, 'unknown', 'open', null, null, null, false],
            [1, 0, 10, $gap ? 1000 : $cut, 'guest', 'open', null, null, null, false],
            [1, 0, $gap ? 1000 : $cut, null, 'guest', 'closed', $gap ? 1000 : $cut, null, null, false],
        ];
        $first = [1, 0, 'identity', $cut, $cut, $cut, false, [['action', 10]]];
        $records = $gap ? [[1, 0, 'closed', 1000, 1000, 1000, false, [['action', 10]]]] : [
            $first, [2, $cut, 'closed', $end, $end, $end, false, [['sign_in', $cut]]],
        ];
        $prior = $prefix;
        if (!$gap) {
            if ($cut < $end) {
                $prior[] = [2, $cut, $cut, $end, 'signed_in', 'open', null, null, null, false];
            }
            $prior[] = [2, $cut, $end, null, 'signed_in', 'closed', $end, null, null, false];
        }
        $changed = $prior;
        $changed[array_key_last($changed)][3] = 1200;
        if ($gap) {
            $changed[] = [1, 0, 1200, null, 'guest', 'closed', $cut, null, null, false];
        }
        if ($continuous) {
            $changed = [...$prefix, [2, $cut, $cut, 1200, 'signed_in', 'open', null, null, null, false],
                [2, $cut, 1200, 1400, 'signed_in', 'open', null, null, null, true]];
        }
        $last = $continuous ? 1400 : 1200;
        $changed[] = [2, $cut, $last, null, 'signed_in', 'uncertain', null, $last, null, true];
        $first[6] = true;
        $this->checkEndRevision(
            [
                ...self::tab('tab', 'first', 0, 1000),
                ...($continuous ? self::tab('support', 'first', 800, 1400) : []),
                AnalyticsJournalRecord::userAction(self::FIRST, 'tab', null, 'edit', null, 10),
                self::actor(self::FIRST, 10, AnalyticsActionActorKind::Guest),
                AnalyticsJournalRecord::personEvent(
                    new AnalyticsPersonEvent('first', 9, null, 8, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, $cut),
                ),
            ],
            [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.1', 1200)],
            [9, 10, 899, 900, 999, 1000, 1099, 1100, 1199, 1200, 1400], $prior, $changed,
            $records, [$first, [2, $cut, 'uncertain', null, $last, null, true, [['sign_in', $cut]]]],
        );
    }

    /**
     * @param bool $earlyLoss Whether the leading tab overlaps a missing close
     * @param bool $returnLoss Whether the return overlaps its own missing close
     * @param bool $earlierOpening Whether the replacement adds an earlier opening of the same return
     */
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    #[TestWith([false, true, true])]
    public function testIdentityCutOnASeparateReturn(bool $earlyLoss, bool $returnLoss, bool $earlierOpening = false): void
    {
        $opening = $earlierOpening ? 61_002 : 61_001;
        $initial = [
            ...self::tab('tab', 'first', 0, 1000),
            ...self::tab('later', 'first', $opening, 65_000),
            ...($earlyLoss ? self::lostTab('early-loss', self::OPENING, 500, 900) : []),
            ...($returnLoss ? self::lostTab('return-loss', self::UNPROVEN, 61_500, 64_000) : []),
            AnalyticsJournalRecord::userAction(self::FIRST, 'tab', null, 'edit', null, 10),
            self::actor(self::FIRST, 10, AnalyticsActionActorKind::Guest),
            AnalyticsJournalRecord::userAction(self::SECOND, 'later', null, 'edit', null, $opening),
            self::actor(self::SECOND, $opening, AnalyticsActionActorKind::Guest),
            AnalyticsJournalRecord::personEvent(
                new AnalyticsPersonEvent('first', 9, null, 8, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, 62_000),
            ),
        ];
        $prefix = [
            [1, 0, 0, 10, 'unknown', 'open', null, null, null, false],
            [1, 0, 10, $earlyLoss ? 500 : 1000, 'guest', 'open', null, null, null, false],
            ...($earlyLoss ? [[1, 0, 500, 1000, 'guest', 'open', null, null, null, true]] : []),
        ];
        $before = [
            ...$prefix,
            [1, 0, 1000, null, 'guest', 'closed', 1000, null, null, $earlyLoss],
            [2, $opening, $opening, $returnLoss ? 61_500 : 62_000, 'guest', 'open', null, null, null, false],
            ...($returnLoss ? [[2, $opening, 61_500, 62_000, 'guest', 'open', null, null, null, true]] : []),
            [2, $opening, 62_000, null, 'guest', 'closed', 62_000, null, null, $returnLoss],
            [3, 62_000, 62_000, 65_000, 'signed_in', 'open', null, null, null, $returnLoss],
            [3, 62_000, 65_000, null, 'signed_in', 'closed', 65_000, null, null, $returnLoss],
        ];
        $after = [
            ...$prefix,
            [1, 0, 1000, 63_000, 'guest', 'closed', 1000, null, null, $earlyLoss],
            [3, 61_001, 61_001, $returnLoss ? 61_500 : 62_000, 'guest', 'open', null, null, null, false],
            ...($returnLoss ? [[3, 61_001, 61_500, 62_000, 'guest', 'open', null, null, null, true]] : []),
            [2, 62_000, 62_000, $returnLoss ? 65_000 : 63_000, 'signed_in', 'open', null, null, null, $returnLoss],
            [3, 61_001, 62_000, 63_000, 'guest', 'closed', 62_000, null, null, $returnLoss],
            [1, 0, 63_000, null, 'guest', 'closed', 62_000, null, null, $earlyLoss || $returnLoss],
            ...($returnLoss ? [] : [[2, 62_000, 63_000, 65_000, 'signed_in', 'open', null, null, null, true]]),
            [2, 62_000, 65_000, null, 'signed_in', 'uncertain', null, 65_000, null, true],
        ];
        $this->checkEndRevision(
            $initial, [
                AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.1', 63_000),
                ...($earlierOpening ? self::tab('earlier', 'first', 61_001, 65_000) : []),
            ],
            [1000, 61_000, 61_001, $opening, 61_499, 61_500, 61_999, 62_000, 62_999, 63_000, 65_000], $before, $after,
            [
                [1, 0, 'closed', 1000, 1000, 1000, $earlyLoss, [['action', 10]]],
                [2, $opening, 'identity', 62_000, 62_000, 62_000, $returnLoss, [['action', $opening]]],
                [3, 62_000, 'closed', 65_000, 65_000, 65_000, $returnLoss, [['sign_in', 62_000]]],
            ],
            [
                [3, 62_000, 'uncertain', null, 65_000, null, true, [['sign_in', 62_000]]],
                [4, 0, 'identity', 62_000, 62_000, 62_000, true, [['action', 10], ['action', $opening]]],
            ], freshOrdinary: [
                [1, 0, 'identity', 62_000, 62_000, 62_000, true, [['action', 10], ['action', $opening]]],
                [2, 62_000, 'uncertain', null, 65_000, null, true, [['sign_in', 62_000]]],
            ],
        );
    }

    /** @param int $upper Possible end of the first tab before the proof that joins all three */
    #[TestWith([100_000])]
    #[TestWith([70_000])]
    #[TestWith([70_001])]
    public function testSecondGapUsesTheEarlierPossibleEnd(int $upper): void
    {
        $initial = [
            ...self::lostTab('tab', self::OPENING, 0, $upper),
            ...self::tab('later', 'first', 61_001, 65_000),
            ...self::tab('last', 'first', 130_001, 150_000),
        ];
        $disputed = $upper >= 70_001;
        $prefix = [
            [1, 0, 0, $upper, 'unknown', 'uncertain', null, 0, null, true],
            [2, 61_001, 61_001, 65_000, 'unknown', 'undecided', null, null, null, true],
            [2, 61_001, 65_000, null, 'unknown', 'undecided', 65_000, 65_000, 65_000, true],
            [1, 0, $upper, null, 'unknown', 'uncertain', null, 0, $upper, true],
            [3, 130_001, 130_001, 150_000, 'unknown', $disputed ? 'undecided' : 'open', null, null, null, $disputed],
            [3, 130_001, 150_000, null, 'unknown', $disputed ? 'undecided' : 'closed',
                150_000, $disputed ? 150_000 : null, $disputed ? 150_000 : null, $disputed],
        ];
        $after = $prefix;
        foreach ([2, 3, 5] as $index) {
            $after[$index][3] = 160_000;
        }
        $after[] = [1, 0, 160_000, null, 'unknown', 'uncertain', null, 160_000, null, true];
        $this->checkEndRevision(
            $initial, [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.1', 160_000)],
            [0, 61_001, 65_000, $upper, 130_000, 130_001, 150_000, 159_999, 160_000], $prefix, $after,
            $disputed ? [] : [[1, 130_001, 'provisional', 150_000, 150_000, 150_000, false, []]],
            [[1, 0, 'uncertain', null, 160_000, null, true, []]], priorUndecided: true,
        );
    }

    /** @param int $return Opening after an uncertain end, at one minute or one millisecond beyond */
    #[TestWith([60_500])]
    #[TestWith([61_000])]
    #[TestWith([61_001])]
    public function testReturnBeforeTheConnectingProof(int $return): void
    {
        $dispute = $return === 60_500;
        $separate = $return !== 61_000;
        $old = $dispute ? [
            [1, 0, 0, 1000, 'unknown', 'uncertain', null, 0, null, true],
            [1, 0, 1000, null, 'unknown', 'uncertain', null, 0, 1000, true],
        ] : [
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, $separate ? null : 61_000, 'unknown', 'closed', 1000, null, null, false],
        ];
        $opening = [$separate ? 2 : 1, $separate ? $return : 0, $return, 65_000,
            'unknown', $dispute ? 'undecided' : 'open', null, null, null, $dispute];
        $closing = $dispute ? [2, $return, 65_000, null, 'unknown', 'undecided', 65_000, 65_000, 65_000, true]
            : [$opening[0], $opening[1], 65_000, null, 'unknown', 'closed', 65_000, null, null, false];
        $prior = [...$old, $opening, $closing];
        if ($separate) {
            $old[1][3] = 63_000;
        }
        $opening[3] = 63_000;
        $this->checkEndRevision(
            [...($dispute ? self::lostTab('tab', self::OPENING, 0, 1000) : self::tab('tab', 'first', 0, 1000)),
                ...self::tab('later', 'first', $return, 65_000)],
            [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.1', 63_000)],
            [999, 1000, $return - 1, $return, 62_999, 63_000, 64_999, 65_000], $prior, [
                ...$old, $opening,
                [1, 0, 63_000, 65_000, 'unknown', 'open', null, null, null, true],
                [1, 0, 65_000, null, 'unknown', 'uncertain', null, 65_000, null, true],
            ],
            $dispute ? [] : ($separate ? [
                [1, 0, 'closed', 1000, 1000, 1000, false, []], [2, $return, 'closed', 65_000, 65_000, 65_000, false, []],
            ] : [[1, 0, 'closed', 65_000, 65_000, 65_000, false, []]]),
            [[$return === 61_001 ? 3 : 1, 0, 'uncertain', null, 65_000, null, true, []]], 1,
        );
    }

    /**
     * @param bool $shortAnchor Whether the predecessor's earlier clip falls short of its published join
     * @param ?string $control Optional change to the prior fields, the matching clips, or the new source facts
     */
    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([false, 'different close'])]
    #[TestWith([false, 'different flag'])]
    #[TestWith([false, 'competing anchors'])]
    #[TestWith([false, 'new participant proof'])]
    public function testPublishedJoinBetweenSuccessiveMaxima(bool $shortAnchor, ?string $control = null): void
    {
        $initial = [...self::tab('tab', 'first', 0, 1000), ...self::tab('later', 'first', 61_001, 65_000)];
        $second = [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.1', 63_000)];
        $third = [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.2', 64_000)];
        if ($control === 'competing anchors') {
            array_push($initial, ...self::tab('same-opening', 'first', 61_001, 65_000));
        }
        if ($control === 'new participant proof') {
            $third[] = AnalyticsJournalRecord::userAction(self::FIRST, 'tab', null, 'edit', null, 64_000);
            $third[] = self::actor(self::FIRST, 64_000, AnalyticsActionActorKind::Guest);
        }
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        $times = [1000, 61_001, 62_999, 63_000, 63_500, 64_000, 65_000];
        $states = [
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, 63_000, 'unknown', 'closed', 1000, null, null, false],
            [2, 61_001, 61_001, 63_000, 'unknown', 'open', null, null, null, false],
            [1, 0, 63_000, 65_000, 'unknown', 'open', null, null, null, true],
            [1, 0, 65_000, null, 'unknown', 'uncertain', null, 65_000, null, true],
        ];
        $input = self::load('closed tabs', $initial);
        self::complete(self::startCovered($writer, 130_000));
        $next = self::load('joining point', $second);
        self::assertGreaterThan($input, $next);
        self::complete(self::startCovered($writer, 130_000));
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 1));
        $records = [[3, 0, 'uncertain', null, 65_000, null, true, []]];
        self::assertSame([], self::endDifferences($reader, 2, $next, $times, $states, $records));
        $fresh = $states;
        $fresh[1][3] = $fresh[2][3] = $fresh[3][2] = 64_000;
        if ($shortAnchor) {
            $record = $reader->read()->records[1][0];
            Database::sql('UPDATE hilos_analytics_visit_anchor SET last_present_ts = ? WHERE record_id = ? AND started_ts = ?', [
                62_999, $record->id, 0,
            ]);
            self::assertSame(1, Database::affectedRows());
            $states = [
                $states[0], $states[1], $fresh[2],
                [1, 0, 63_000, 64_000, 'unknown', 'closed', 1000, null, null, true],
                $fresh[3], $states[4],
            ];
        }
        if ($control === 'different close' || $control === 'different flag') {
            $snapshot = $reader->read()->snapshots[1];
            if ($control === 'different close') {
                Database::sql('UPDATE hilos_analytics_visit_slice SET ended_ts = ? WHERE snapshot_id = ? AND visit_seq = ? AND valid_from_ts = ?', [
                    999, $snapshot->id, 1, 1000,
                ]);
                $states = [
                    $states[0], $states[1], $fresh[2],
                    [1, 0, 63_000, 64_000, 'unknown', 'closed', 1000, null, null, true],
                    $fresh[3], $states[4],
                ];
            } else {
                Database::sql('UPDATE hilos_analytics_visit_slice SET incomplete = ? WHERE snapshot_id = ? AND visit_seq = ? AND valid_from_ts = ?', [
                    0, $snapshot->id, 1, 63_000,
                ]);
                $states = $fresh;
            }
            self::assertSame(1, Database::affectedRows());
        }
        if ($control === 'competing anchors') {
            $states = [
                [2, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
                [2, 0, 1000, 63_000, 'unknown', 'closed', 1000, null, null, false],
                [1, 61_001, 61_001, 63_000, 'unknown', 'undecided', null, null, null, true],
                [3, 61_001, 61_001, 64_000, 'unknown', 'open', null, null, null, false],
                [2, 0, 63_000, 64_000, 'unknown', 'closed', 1000, null, null, true],
                [2, 0, 64_000, 65_000, 'unknown', 'open', null, null, null, true],
                [2, 0, 65_000, null, 'unknown', 'uncertain', null, 65_000, null, true],
            ];
        }
        if ($control === 'new participant proof') {
            $fresh[3][4] = $fresh[4][4] = $states[4][4] = 'guest';
            $states[3][3] = 64_000;
            array_splice($states, 4, 0, [$fresh[3]]);
            $records[0][7] = [['action', 64_000]];
        }
        $input = self::load('later maximum', $third);
        self::assertGreaterThan($next, $input);
        self::complete(self::startCovered($writer, 130_000));
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 2));
        $replacement = self::endDifferences($reader, 3, $input, $times, $states, $records);
        self::complete(self::startCovered($writer, 130_000), false);
        self::assertSame($replacement, self::endDifferences($reader, 3, $input, $times, $states, $records));
        if (!$shortAnchor && $control === null) {
            $next = self::load('another maximum', [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.3', 64_500)]);
            self::assertGreaterThan($input, $next);
            self::complete(self::startCovered($writer, 130_000));
            self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 3));
            self::assertSame($replacement, self::endDifferences($reader, 5, $next, $times, $states, $records));
        }

        $this->rebuildAnalyticsSchema();
        self::load('closed tabs', $initial);
        self::load('joining point', $second);
        $input = self::load('later maximum', $third);
        self::complete(self::startCovered(self::writer(), 130_000));
        $records[0][0] = 1;
        self::assertSame([], self::endDifferences($reader, 1, $input, $times, $fresh, $records), 'Independent first publication');
        self::assertSame([], $replacement, 'Replacement after a published join');
    }

    /**
     * @param int $maximum Later maximum at the closing edge or beyond it
     * @param bool $move Whether both anchors move to another session with the last point
     * @param int $join Source date of the first published join
     * @param bool $shortAnchor Whether the leading clip falls short of that first join
     */
    #[TestWith([65_000])]
    #[TestWith([66_000])]
    #[TestWith([66_000, true])]
    #[TestWith([66_000, false, 65_000])]
    #[TestWith([66_000, false, 65_000, true])]
    public function testPublishedJoinAtAndBeyondTheExactEnd(int $maximum, bool $move = false, int $join = 63_000, bool $shortAnchor = false): void
    {
        $initial = [...self::tab('tab', 'first', 0, 1000), ...self::tab('later', 'first', 61_001, 65_000)];
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        $times = [1000, 61_001, 62_999, 63_000, 63_500, 65_000, 65_999, 66_000];
        $states = [
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, $join, 'unknown', 'closed', 1000, null, null, false],
            [2, 61_001, 61_001, $join, 'unknown', 'open', null, null, null, false],
            ...($join < 65_000 ? [[1, 0, $join, 65_000, 'unknown', 'open', null, null, null, true]] : []),
            [1, 0, 65_000, null, 'unknown', 'uncertain', null, 65_000, null, true],
        ];
        self::load('closed tabs', $initial);
        self::complete(self::startCovered($writer, 130_000));
        $previous = self::load('joining point', [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.1', $join)]);
        self::complete(self::startCovered($writer, 130_000));
        self::assertSame([], self::endDifferences($reader, 2, $previous, $times, $states, [[3, 0, 'uncertain', null, 65_000, null, true, []]]));
        if ($shortAnchor) {
            $record = $reader->read()->records[1][0];
            Database::sql('UPDATE hilos_analytics_visit_anchor SET last_present_ts = ? WHERE record_id = ? AND started_ts = ?', [
                64_999, $record->id, 0,
            ]);
            self::assertSame(1, Database::affectedRows());
        }
        $later = [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.2', $maximum)];
        $session = $move ? 2 : 1;
        if ($move) {
            $later[] = AnalyticsJournalRecord::wsConnectionAttach('tab', 'second', null, null, $maximum);
            $later[] = AnalyticsJournalRecord::wsConnectionAttach('later', 'second', null, null, $maximum);
        }
        $input = self::load('later maximum', $later);
        self::assertGreaterThan($previous, $input);
        self::complete(self::startCovered($writer, 130_000));
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 2));
        if ($maximum > 65_000) {
            $states[array_key_last($states)][3] = $maximum;
            if ($shortAnchor) {
                $states[] = [2, 61_001, 65_000, $maximum, 'unknown', 'closed', 65_000, null, null, false];
            }
            $states[] = [1, 0, $maximum, null, 'unknown', 'uncertain', null, $maximum, null, true];
        }
        if ($move) {
            self::assertSame([[], 0], [$reader->read()->records[1], $reader->read()->snapshots[1]->cubeSliceCount]);
        }
        $records = [[3, 0, 'uncertain', null, $maximum, null, true, []]];
        $replacement = self::endDifferences($reader, 3, $input, $times, $states, $records, $session);
        self::complete(self::startCovered($writer, 130_000), false);
        self::assertSame($replacement, self::endDifferences($reader, 3, $input, $times, $states, $records, $session));

        $this->rebuildAnalyticsSchema();
        self::load('closed tabs', $initial);
        $input = self::load('last available point', $later);
        self::complete(self::startCovered(self::writer(), 130_000));
        $fresh = [
            $states[0],
            [1, 0, 1000, $maximum, 'unknown', 'closed', 1000, null, null, false],
            [2, 61_001, 61_001, 65_000, 'unknown', 'open', null, null, null, false],
        ];
        if ($maximum > 65_000) {
            $fresh[] = [2, 61_001, 65_000, $maximum, 'unknown', 'closed', 65_000, null, null, false];
        }
        $fresh[] = [1, 0, $maximum, null, 'unknown', 'uncertain', null, $maximum, null, true];
        $records[0][0] = 1;
        self::assertSame([[], []], [
            $replacement, self::endDifferences($reader, 1, $input, $times, $fresh, $records, $session),
        ], 'Replacement and independent publication use the evidence available to each');
    }

    /**
     * @param string $kind Kind of historical return before its published join
     * @param bool $shortClip Whether the stored clip ends before the return's recorded exact close
     * @param bool $gap Whether the published open interval stops before the new maximum
     */
    #[TestWith(['multiple'])]
    #[TestWith(['undecided'])]
    #[TestWith(['undecided', false, true])]
    #[TestWith(['incomplete'])]
    #[TestWith(['multiple', true])]
    public function testPublishedJoinRetainsEachHistoricalReturn(string $kind, bool $shortClip = false, bool $gap = false): void
    {
        $disputed = $kind === 'undecided';
        $multiple = $kind === 'multiple';
        $incomplete = $kind === 'incomplete';
        $return = $disputed ? 60_500 : 61_001;
        $join = $multiple ? 126_000 : 63_000;
        $later = $multiple ? 127_000 : 64_000;
        $end = $multiple ? 129_000 : 65_000;
        $initial = [
            ...($disputed ? self::lostTab('tab', self::OPENING, 0, 1000) : self::tab('tab', 'first', 0, 1000)),
            ...self::tab('later', 'first', $return, 65_000),
            ...($incomplete ? self::lostTab('overlap', self::OPENING, 61_001, 64_000) : []),
            ...($multiple ? self::tab('last', 'first', 125_001, 129_000) : []),
        ];
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        $generation = $incomplete ? 1 : 2;
        $number = $multiple ? 4 : 1;
        if (!$incomplete) {
            self::load('separate tabs', $initial);
            self::complete(self::startCovered($writer, 130_000));
            $initial = [];
        }
        $first = self::load('joining point', [...$initial, AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.1', $join)]);
        self::complete(self::startCovered($writer, 130_000));
        $times = [$return - 1, $return, 62_000, 65_000, 125_001, $join, $join + 500, $later, $end];
        $states = [
            [1, 0, 0, 1000, 'unknown', $disputed ? 'uncertain' : 'open', null, $disputed ? 0 : null, null, $disputed],
            [1, 0, 1000, $join, 'unknown', $disputed ? 'uncertain' : 'closed',
                $disputed ? null : 1000, $disputed ? 0 : null, $disputed ? 1000 : null, $disputed],
            [2, $return, $return, $multiple ? 65_000 : $join,
                'unknown', $disputed ? 'undecided' : 'open', null, null, null, $disputed || $incomplete],
        ];
        if ($multiple) {
            $states[] = [2, $return, 65_000, $join, 'unknown', 'closed', 65_000, null, null, false];
            $states[] = [3, 125_001, 125_001, $join, 'unknown', 'open', null, null, null, false];
        }
        $states[] = [1, 0, $join, $end, 'unknown', 'open', null, null, null, true];
        $states[] = [1, 0, $end, null, 'unknown', 'uncertain', null, $end, null, true];
        $records = [[$number, 0, 'uncertain', null, $end, null, true, []]];
        $snapshot = $reader->read()->snapshots[1]->id;
        if ($gap) {
            $times = [$return - 1, $return, 62_999, 63_000, 63_499, 63_500, 63_999, 64_000, 64_999, 65_000];
        }
        $original = self::endDifferences($reader, $generation, $first, $times, $states, $records);
        $published = $states;
        if ($gap) {
            Database::sql(
                'UPDATE hilos_analytics_visit_slice SET valid_until_ts = ? WHERE snapshot_id = ? AND valid_from_ts = ?',
                [63_500, $snapshot, $join],
            );
            self::assertSame(1, Database::affectedRows());
            $published[3][3] = 63_500;
        }
        if ($shortClip) {
            $record = $reader->read()->records[1][0];
            Database::sql('UPDATE hilos_analytics_visit_anchor SET last_present_ts = ? WHERE record_id = ? AND started_ts = ?', [
                64_999, $record->id, $return,
            ]);
            self::assertSame(1, Database::affectedRows());
            $states = [
                [2, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
                [2, 0, 1000, $join, 'unknown', 'closed', 1000, null, null, false],
                [1, $return, $return, 65_000, 'unknown', 'undecided', null, null, null, true],
                [3, $return, $return, 65_000, 'unknown', 'open', null, null, null, false],
                [1, $return, 65_000, $join, 'unknown', 'undecided', null, 65_000, 65_000, true],
                [3, $return, 65_000, 127_000, 'unknown', 'closed', 65_000, null, null, false],
                [4, 125_001, 125_001, 127_000, 'unknown', 'open', null, null, null, false],
                [2, 0, $join, 127_000, 'unknown', 'closed', 1000, null, null, true],
                [2, 0, 127_000, $end, 'unknown', 'open', null, null, null, true],
                [2, 0, $end, null, 'unknown', 'uncertain', null, $end, null, true],
            ];
        }
        $next = self::load('later maximum', [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.2', $later)]);
        self::assertGreaterThan($first, $next);
        $publisher = self::startCovered($writer, 130_000);
        if ($gap) {
            self::assertSame(AnalyticsVisitStep::More, $publisher->step());
            self::assertSame([1], Hilos::$db->analyticsVisitSnapshots->stagedSessions($generation + 1, 0));
            self::assertNull(Hilos::$db->analyticsVisitSnapshots->marker($generation + 1));
            self::assertSame($snapshot, $reader->read()->snapshots[1]->id);
            self::assertSame([], self::endDifferences($reader, $generation, $first, $times, $published, $records));
        }
        self::complete($publisher);
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, $generation));
        self::assertSame(0, Hilos::$db->analyticsVisitSlices->countForSnapshot($snapshot));
        self::assertSame(0, Hilos::$db->analyticsVisitSnapshots->marker($generation + 1)?->cubeSliceCount);
        $replacement = self::endDifferences($reader, $generation + 1, $next, $times, $states, $records);
        $replacementSnapshot = $reader->read()->snapshots[1]->id;
        self::complete(self::startCovered($writer, 130_000), false);
        self::assertSame($replacementSnapshot, $reader->read()->snapshots[1]->id);
        self::assertSame($replacement, self::endDifferences($reader, $generation + 1, $next, $times, $states, $records));
        self::assertSame([[], []], [$original, $replacement], 'Original and replacement around the published join');
    }

    /** @param bool $closed Whether the separate return has a recorded close or a run end above its last point */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testPublishedJoinFillsGapWithDisputedReturnEnd(bool $closed): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        $return = $closed ? self::tab('later', 'first', 60_500, 65_000) : [
            ...self::lostTab('later', self::RETURN_RUN, 60_500, 65_500),
            AnalyticsJournalRecord::wsConnectionIpChange('later', '192.0.2.2', 65_000),
        ];
        self::load('separate disputed return', [...self::lostTab('tab', self::OPENING, 0, 1000), ...$return]);
        self::complete(self::startCovered($writer, 130_000));
        $prior = self::load('joining point', [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.1', 63_000)]);
        self::complete(self::startCovered($writer, 130_000));
        $times = [62_999, 63_000, 64_999, 65_000, 65_499, 65_500, 65_999, 66_000];
        $states = [
            [1, 0, 0, 1000, 'unknown', 'uncertain', null, 0, null, true],
            [1, 0, 1000, 63_000, 'unknown', 'uncertain', null, 0, 1000, true],
            [2, 60_500, 60_500, 63_000, 'unknown', 'undecided', null, null, null, true],
            [1, 0, 63_000, 65_000, 'unknown', 'open', null, null, null, true],
            [1, 0, 65_000, null, 'unknown', 'uncertain', null, 65_000, null, true],
        ];
        $records = [[1, 0, 'uncertain', null, 65_000, null, true, []]];
        self::assertSame([], self::endDifferences($reader, 2, $prior, $times, $states, $records));
        $snapshot = $reader->read()->snapshots[1]->id;
        Database::sql(
            'UPDATE hilos_analytics_visit_slice SET valid_from_ts = ? WHERE snapshot_id = ? AND valid_from_ts = ?',
            [65_500, $snapshot, 65_000],
        );
        self::assertSame(1, Database::affectedRows());
        $next = self::load('later maximum', [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.3', 66_000)]);
        self::complete(self::startCovered($writer, 130_000));
        $states[4][3] = 66_000;
        $states[] = [1, 0, 66_000, null, 'unknown', 'uncertain', null, 66_000, null, true];
        $records[0][4] = 66_000;
        self::assertSame([], self::endDifferences($reader, 3, $next, $times, $states, $records, streamFrom: [65_000]));
    }

    /**
     * @param ?int $guestAt Original time of the first guest action on the earlier return
     * @param bool $laterReturn Whether the last journal introduces another return after the old join
     */
    #[TestWith([64_000, false])]
    #[TestWith([62_000, false])]
    #[TestWith([65_000, false])]
    #[TestWith([null, true])]
    public function testPublishedJoinUsesLaterFactsOnTheirOwnDates(?int $guestAt, bool $laterReturn): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        $times = [
            1000, 61_001, 61_999, 62_000, 62_999, 63_000, 63_500, 63_999, 64_000, 64_999, 65_000, 65_999, 66_000, 125_001, 126_000, 127_000, 129_000,
        ];
        $states = [
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, 63_000, 'unknown', 'closed', 1000, null, null, false],
            [2, 61_001, 61_001, 63_000, 'unknown', 'open', null, null, null, false],
            [1, 0, 63_000, 65_000, 'unknown', 'open', null, null, null, true],
            [1, 0, 65_000, null, 'unknown', 'uncertain', null, 65_000, null, true],
        ];
        $input = self::load('closed tabs', [...self::tab('tab', 'first', 0, 1000), ...self::tab('later', 'first', 61_001, 65_000)]);
        self::complete(self::startCovered($writer, 130_000));
        $previous = self::load('joining point', [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.1', 63_000)]);
        self::assertGreaterThan($input, $previous);
        self::complete(self::startCovered($writer, 130_000));
        self::assertSame([], self::endDifferences($reader, 2, $previous, $times, $states, [[3, 0, 'uncertain', null, 65_000, null, true, []]]));

        $maximum = $laterReturn ? 126_000 : 66_000;
        $records = [[3, 0, 'uncertain', null, $laterReturn ? 129_000 : $maximum, null, true, []]];
        $newFacts = [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.2', $maximum)];
        $states[4][3] = $maximum;
        if ($guestAt !== null) {
            $newFacts[] = AnalyticsJournalRecord::userAction(self::FIRST, 'later', null, 'edit', null, $guestAt);
            $proof = self::actor(self::FIRST, $guestAt, AnalyticsActionActorKind::Guest);
            $newFacts[] = $proof;
            $records[0][7] = [['action', $guestAt]];
            if ($guestAt === 64_000) {
                $newFacts[] = $proof;
                $newFacts[] = AnalyticsJournalRecord::userAction(self::SECOND, 'later', null, 'edit', null, 64_999);
                $newFacts[] = self::actor(self::SECOND, 64_999, AnalyticsActionActorKind::Guest);
                $records[0][7][] = ['action', 64_999];
            }
            $states[4][4] = 'guest';
            if ($guestAt < 63_000) {
                $states[2][3] = $guestAt;
                $states[3][4] = 'guest';
                array_splice($states, 3, 0, [[2, 61_001, $guestAt, 63_000, 'guest', 'open', null, null, null, false]]);
            } elseif ($guestAt < 65_000) {
                $states[3][3] = $guestAt;
                array_splice($states, 4, 0, [[1, 0, $guestAt, 65_000, 'guest', 'open', null, null, null, true]]);
            }
            $states[] = [1, 0, $maximum, null, 'guest', 'uncertain', null, $maximum, null, true];
        }
        if ($laterReturn) {
            array_push($newFacts, ...self::tab('last', 'first', 125_001, 129_000));
            $states[] = [3, 125_001, 125_001, $maximum, 'unknown', 'open', null, null, null, false];
            $states[] = [1, 0, $maximum, 129_000, 'unknown', 'open', null, null, null, true];
            $states[] = [1, 0, 129_000, null, 'unknown', 'uncertain', null, 129_000, null, true];
        }

        $input = self::load('later maximum', $newFacts);
        self::assertGreaterThan($previous, $input);
        self::complete(self::startCovered($writer, 130_000));
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 2));
        $replacement = self::endDifferences($reader, 3, $input, $times, $states, $records);
        self::complete(self::startCovered($writer, 130_000), false);
        self::assertSame($replacement, self::endDifferences($reader, 3, $input, $times, $states, $records));
        self::assertSame([], $replacement);
        if ($laterReturn) {
            $next = self::load('another maximum', [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.3', 127_000)]);
            self::assertGreaterThan($input, $next);
            self::complete(self::startCovered($writer, 130_000));
            self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 3));
            self::assertSame([], self::endDifferences($reader, 5, $next, $times, $states, $records));
        }
    }

    /**
     * @param int $anchorEnd Saved end of the leading clip
     * @param bool $returnProof Whether the last return has its own new participant proof
     * @param ?string $control Alternate source or publication evidence
     * @param ?int $signInAt Compatible sign-in between the attempts or with the return attempt
     */
    #[TestWith([125_999, false])]
    #[TestWith([126_000, false])]
    #[TestWith([126_000, true])]
    #[TestWith([125_999, true])]
    #[TestWith([126_000, false, 'gap'])]
    #[TestWith([126_000, false, 'open tail'])]
    #[TestWith([126_000, false, 'finite tail'])]
    #[TestWith([126_000, false, 'overlap'])]
    #[TestWith([126_000, false, 'missing edge'])]
    #[TestWith([126_000, false, 'competing clips'])]
    #[TestWith([125_999, true, 'published guest'])]
    #[TestWith([125_999, false, 'early guest'])]
    #[TestWith([125_999, true, 'early guest'])]
    #[TestWith([126_000, true, 'early guest'])]
    #[TestWith([125_999, true, 'early account', 64_500])]
    #[TestWith([125_999, true, 'early account', 125_500])]
    #[TestWith([125_999, true, 'early account'])]
    #[TestWith([125_999, false, 'early account', 64_500])]
    public function testPublishedJoinsKeepTheirOwnProof(
        int $anchorEnd, bool $returnProof, ?string $control = null, ?int $signInAt = null,
    ): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        $initial = [...self::tab('tab', 'first', 0, 1000), ...self::tab('later', 'first', 61_001, 65_000)];
        $second = [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.1', 63_000)];
        $third = [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.2', 126_000), ...self::tab('last', 'first', 125_001, 129_000)];
        $times = [
            62_999, 63_000, 63_500, 64_999, 65_000, 65_001, 125_499, 125_500, 125_999,
            126_000, 126_001, 126_499, 126_500, 126_999, 127_000, 129_000,
        ];
        $opening = [
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, 63_000, 'unknown', 'closed', 1000, null, null, false],
            [2, 61_001, 61_001, 63_000, 'unknown', 'open', null, null, null, false],
            [1, 0, 63_000, 65_000, 'unknown', 'open', null, null, null, true],
        ];
        $records = [[3, 0, 'uncertain', null, 129_000, null, true, []]];
        $published = [
            ...$opening,
            [1, 0, 65_000, 126_000, 'unknown', 'uncertain', null, 65_000, null, true],
            [3, 125_001, 125_001, 126_000, 'unknown', 'open', null, null, null, false],
            [1, 0, 126_000, 129_000, 'unknown', 'open', null, null, null, true],
            [1, 0, 129_000, null, 'unknown', 'uncertain', null, 129_000, null, true],
        ];
        $earlyProof = in_array($control, ['early guest', 'early account'], true);
        $actor = $control === 'early account' ? AnalyticsActionActorKind::Account : AnalyticsActionActorKind::Guest;
        $action = [
            AnalyticsJournalRecord::userAction(self::FIRST, 'last', null, 'edit', null, 125_500),
            self::actor(self::FIRST, 125_500, $actor),
        ];
        if ($control === 'competing clips') {
            array_push($third, ...self::tab('same-opening', 'first', 125_001, 129_000));
        }
        if ($control === 'published guest') {
            array_push($third, ...$action);
            $published[5][3] = 125_500;
            $published[6][4] = $published[7][4] = 'guest';
            array_splice($published, 6, 0, [[3, 125_001, 125_500, 126_000, 'guest', 'open', null, null, null, false]]);
            $records[0][7] = [['action', 125_500]];
        }
        self::load('closed tabs', $initial);
        self::complete(self::startCovered($writer, 130_000));
        self::load('first join', $second);
        self::complete(self::startCovered($writer, 130_000));
        $previous = self::load('second join', $third);
        self::complete(self::startCovered($writer, 130_000));
        self::assertSame([], self::endDifferences($reader, 3, $previous, $times, $published, $records));
        $before = $reader->read();
        $record = $before->records[1][0];
        $snapshot = $before->snapshots[1]->id;
        $previousRecords = $records;
        self::assertSame(126_000, $before->anchors[$record->id][0]->lastPresentTs);
        if ($anchorEnd < 126_000) {
            Database::sql('UPDATE hilos_analytics_visit_anchor SET last_present_ts = ? WHERE record_id = ? AND started_ts = ?', [
                $anchorEnd, $record->id, 0,
            ]);
            self::assertSame(1, Database::affectedRows());
        }
        if (in_array($control, ['gap', 'open tail', 'overlap'], true)) {
            $from = $control === 'overlap' ? 64_999 : 65_001;
            Database::sql('UPDATE hilos_analytics_visit_slice SET valid_from_ts = ? WHERE snapshot_id = ? AND valid_from_ts = ?', [
                $from, $snapshot, 65_000,
            ]);
            self::assertSame(1, Database::affectedRows());
            $published[4][2] = $from;
        }
        if ($control === 'open tail' || $control === 'finite tail' || $control === 'missing edge') {
            [$row, $until] = match ($control) {
                'open tail' => [3, 65_001],
                'finite tail' => [6, 126_500],
                'missing edge' => [5, 126_001],
            };
            Database::sql('UPDATE hilos_analytics_visit_slice SET valid_until_ts = ? WHERE snapshot_id = ? AND valid_from_ts = ?', [
                $until, $snapshot, $published[$row][2],
            ]);
            self::assertSame(1, Database::affectedRows());
            $published[$row][3] = $until;
        }
        if ($control === 'finite tail') {
            Database::sql('DELETE FROM hilos_analytics_visit_slice WHERE snapshot_id = ? AND valid_from_ts = ?', [$snapshot, 129_000]);
            self::assertSame(1, Database::affectedRows());
            array_pop($published);
            Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = ? WHERE id = ?', [count($published), $snapshot]);
            self::assertSame(1, Database::affectedRows());
        }

        if ($control === null || $control === 'published guest') {
            self::complete(self::startCovered($writer, 130_000), false);
        }
        $newFacts = [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.3', 127_000)];
        if ($returnProof && $control !== 'published guest') {
            array_push($newFacts, ...$action);
            $records[0][7] = [['action', 125_500]];
        }
        if ($signInAt !== null) {
            $newFacts[] = AnalyticsJournalRecord::personEvent(
                new AnalyticsPersonEvent('first', 9, null, 8, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, $signInAt),
            );
            array_splice($records[0][7], $signInAt === 125_500 && $returnProof ? 1 : 0, 0, [['sign_in', $signInAt]]);
        }
        if ($earlyProof) {
            $newFacts[] = AnalyticsJournalRecord::userAction(self::SECOND, 'later', null, 'edit', null, 64_000);
            $newFacts[] = self::actor(self::SECOND, 64_000, $actor);
            array_unshift($records[0][7], ['action', 64_000]);
        }
        $input = self::load('later maximum', $newFacts);
        $publisher = self::startCovered($writer, 130_000);
        $generation = $publisher->buildGeneration;
        self::assertSame([], self::endDifferences($reader, 3, $previous, $times, $published, $previousRecords));
        if ($control === 'overlap') {
            try {
                self::complete($publisher);
                self::fail('Overlapping prior intervals were accepted');
            } catch (ValidationException $failure) {
                self::assertStringContainsString('contradictory interval boundaries', $failure->getMessage());
            }
            self::assertSame($snapshot, $reader->read()->snapshots[1]->id);
            self::assertSame([], self::endDifferences($reader, 3, $previous, $times, $published, $previousRecords));
            self::assertNull(Hilos::$db->analyticsVisitSnapshots->marker($generation));
            self::assertSame([], Hilos::$db->analyticsVisitSnapshots->stagedSessions($generation, 0));
            return;
        }
        self::assertSame(AnalyticsVisitStep::More, $publisher->step());
        self::assertSame([1], Hilos::$db->analyticsVisitSnapshots->stagedSessions($generation, 0));
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->marker($generation));
        self::assertSame([], self::endDifferences($reader, 3, $previous, $times, $published, $previousRecords));
        self::complete($publisher);
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 3));
        self::assertSame(0, Hilos::$db->analyticsVisitSlices->countForSnapshot($snapshot));
        self::assertSame(0, Hilos::$db->analyticsVisitSnapshots->marker($generation)?->cubeSliceCount);
        $join = $anchorEnd === 125_999 || in_array($control, ['missing edge', 'competing clips'], true) ? 127_000 : 126_000;
        $provenGroup = $actor === AnalyticsActionActorKind::Account ? 'signed_in' : 'guest';
        $group = $returnProof || $earlyProof ? $provenGroup : 'unknown';
        $expected = [
            ...$opening,
            [1, 0, 65_000, $join, 'unknown', 'uncertain', null, 65_000, null, true],
            [3, 125_001, 125_001, $returnProof ? 125_500 : $join, 'unknown', 'open', null, null, null, false],
        ];
        if ($returnProof) {
            $expected[] = [3, 125_001, 125_500, $join, $provenGroup, 'open', null, null, null, false];
        }
        $expected[] = [1, 0, $join, 129_000, $group, 'open', null, null, null, true];
        $expected[] = [1, 0, 129_000, null, $group, 'uncertain', null, 129_000, null, true];
        if ($earlyProof) {
            $expected[3][3] = 64_000;
            $expected[4][4] = $provenGroup;
            array_splice($expected, 4, 0, [[1, 0, 64_000, 65_000, $provenGroup, 'open', null, null, null, true]]);
        }
        if ($control === 'competing clips') {
            foreach ($expected as &$state) {
                ++$state[0];
            }
            unset($state);
            array_splice($expected, 5, 0, [[1, 125_001, 125_001, 126_000, 'unknown', 'undecided', null, null, null, true]]);
        }
        $replacement = self::endDifferences($reader, $generation, $input, $times, $expected, $records, streamFrom: [65_000]);
        $snapshot = $reader->read()->snapshots[1]->id;
        self::complete(self::startCovered($writer, 130_000), false);
        self::assertSame($snapshot, $reader->read()->snapshots[1]->id);
        self::assertSame($replacement, self::endDifferences($reader, $generation, $input, $times, $expected, $records, streamFrom: [65_000]));
        self::assertSame([], $replacement);
        if ($anchorEnd === 125_999 && !$returnProof && $control === null) {
            $next = self::load('another maximum', [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.4', 128_000)]);
            self::complete(self::startCovered($writer, 130_000));
            self::assertSame([], self::endDifferences($reader, 7, $next, [...$times, 127_999, 128_000], $expected, $records));
            self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, $generation));
            self::assertSame(0, Hilos::$db->analyticsVisitSlices->countForSnapshot($snapshot));

            $this->rebuildAnalyticsSchema();
            $input = self::load('independent history', [...$initial, ...$second, ...$third, ...$newFacts]);
            self::complete(self::startCovered(self::writer(), 130_000));
            $records[0][0] = 1;
            self::assertSame([], self::endDifferences($reader, 1, $input, $times, [
                $opening[0],
                [1, 0, 1000, 127_000, 'unknown', 'closed', 1000, null, null, false],
                [2, 61_001, 61_001, 65_000, 'unknown', 'open', null, null, null, false],
                [2, 61_001, 65_000, 127_000, 'unknown', 'closed', 65_000, null, null, false],
                $expected[5], $expected[6], $expected[7],
            ], $records));
        }
    }

    /**
     * @param ?int $missing Start of the row lost from the intermediate publication
     * @param bool $move Whether the source changes sessions with its last proof
     * @param bool $loseOpening Whether the dated lower must survive the loss of the opening in P3
     */
    #[TestWith([null])]
    #[TestWith([0])]
    #[TestWith([1200])]
    #[TestWith([null, true])]
    #[TestWith([null, false, true])]
    public function testPublishedProofBetweenSuccessiveMaxima(?int $missing, bool $move = false, bool $loseOpening = false): void
    {
        $initial = self::tab('tab', 'first', 0, 1000);
        $second = [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.1', 1200)];
        $third = [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.2', 1300)];
        $session = $move ? 2 : 1;
        if ($move) {
            $third[] = AnalyticsJournalRecord::wsConnectionAttach('tab', 'second', null, null, 1300);
        }
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        $times = [999, 1000, 1199, 1200, 1250, 1299, 1300];
        $open = [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false];
        $closed = [1, 0, 1000, 1200, 'unknown', 'closed', 1000, null, null, false];
        $tail = [1, 0, 1300, null, 'unknown', 'uncertain', null, 1300, null, true];
        $input = self::load('closed', $initial);
        self::complete(self::startCovered($writer, 130_000));
        self::assertSame([], self::endDifferences($reader, 1, $input, $times, [
            $open, [1, 0, 1000, null, 'unknown', 'closed', 1000, null, null, false],
        ], [[1, 0, 'closed', 1000, 1000, 1000, false, []]]));
        $next = self::load('first point', $second);
        self::assertGreaterThan($input, $next);
        self::complete(self::startCovered($writer, 130_000));
        self::assertSame([], self::endDifferences($reader, 2, $next, $times, [
            $open, $closed, [1, 0, 1200, null, 'unknown', 'uncertain', null, 1200, null, true],
        ], [[1, 0, 'uncertain', null, 1200, null, true, []]]));
        if ($missing !== null) {
            self::loseInterval($reader, 2, $missing);
        }
        $input = self::load('last point', $third);
        self::assertGreaterThan($next, $input);
        self::complete(self::startCovered($writer, 130_000));
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 2));
        $records = [[1, 0, 'uncertain', null, 1300, null, true, []]];
        $expected = [$open, $closed, [1, 0, 1200, 1300, 'unknown', 'uncertain', null, 1200, null, true], $tail];
        if ($move) {
            self::assertSame([[], 0], [$reader->read()->records[1], $reader->read()->snapshots[1]->cubeSliceCount]);
        }
        $changes = self::endDifferences($reader, 3, $input, $times, $expected, $records, $session);
        self::complete(self::startCovered($writer, 130_000), false);
        self::assertSame($changes, self::endDifferences($reader, 3, $input, $times, $expected, $records, $session));

        if ($loseOpening) {
            self::loseInterval($reader, 3, 0, 1250);
            $late = [AnalyticsJournalRecord::pageSessionOpen(self::PAGE, 'tab', 'home', null, 500,
                new AnalyticsPageView(self::OPENING, AnalyticsPageViewKind::Open, 0))];
            $next = self::load('late view', $late);
            self::assertGreaterThan($input, $next);
            self::complete(self::startCovered($writer, 130_000));
            self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 3));
            $records[0][7] = [['page_open', 500]];
            $restored = self::endDifferences($reader, 5, $next, [500, ...$times], $expected, $records);
            self::complete(self::startCovered($writer, 130_000), false);
            self::assertSame($restored, self::endDifferences($reader, 5, $next, [500, ...$times], $expected, $records));
            self::assertSame([], $restored, 'Replacement after losing the opening in P3');
        }

        // Without the intermediate publication the master retains only its last point.
        $this->rebuildAnalyticsSchema();
        self::load('closed', $initial);
        self::load('first point', $second);
        $input = self::load('last point', $third);
        if ($loseOpening) {
            $input = self::load('late view', $late);
        }
        self::complete(self::startCovered(self::writer(), 130_000));
        self::assertSame([], self::endDifferences($reader, 1, $input, $times, [
            $open, [1, 0, 1000, 1300, 'unknown', 'closed', 1000, null, null, false], $tail,
        ], $records, $session));
        self::assertSame([], $changes);
    }

    /** The historical exact end still has one owner after the opening interval is lost. */
    public function testSurvivingEndAfterLosingTheOpening(): void
    {
        $initial = [
            ...self::tab('tab', 'first', 0, 1000),
            ...self::lostTab('lost', self::OPENING, 100, 900),
            AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.1', 1200),
            AnalyticsJournalRecord::wsConnectionIpChange('lost', '192.0.2.2', 1300),
        ];
        $later = [AnalyticsJournalRecord::pageSessionOpen(self::PAGE, 'tab', 'home', null, 500,
            new AnalyticsPageView(self::OPENING, AnalyticsPageViewKind::Open, 0))];
        $times = [0, 99, 100, 500, 999, 1000, 1100, 1199, 1200, 1299, 1300];
        $states = [
            [1, 0, 0, 100, 'unknown', 'open', null, null, null, false],
            [1, 0, 100, 1000, 'unknown', 'open', null, null, null, true],
            [1, 0, 1000, 1200, 'unknown', 'closed', 1000, null, null, true],
            [1, 0, 1200, 1300, 'unknown', 'uncertain', null, 1200, null, true],
            [1, 0, 1300, null, 'unknown', 'uncertain', null, 1300, null, true],
        ];
        $this->checkEndRevision(
            $initial, $later, $times, $states, $states,
            [[1, 0, 'uncertain', null, 1300, null, true, []]],
            [[1, 0, 'uncertain', null, 1300, null, true, [['page_open', 500]]]], damage: true,
        );
    }

    /**
     * @param bool $instantGuest Whether two transitions at the same instant prove a separate guest
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testIdentityCutKeepsOnlyApplicableLossInThePublication(bool $instantGuest): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        $first = [
            ...self::tab('tab', 'first', 0, 1000),
            ...self::lostTab('lost', self::OPENING, 100, $instantGuest ? 600 : 200),
        ];
        if ($instantGuest) {
            array_push($first,
                AnalyticsJournalRecord::wsConnectionIpChange('lost', '192.0.2.1', 500),
                AnalyticsJournalRecord::personEvent(
                    new AnalyticsPersonEvent('first', 9, null, 8, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, -1),
                ),
            );
        }
        self::load('old identity', $first);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $point = [(array)new AnalyticsVisitSlice(1, 0, 100, null, $instantGuest ? 'signed_in' : 'unknown', 'open', null, null, null, true)];
        $stream = self::datedRows($reader, 1, 399, -1);
        self::assertSame($point, self::datedRows($reader, 1, 399));
        $boundary = [AnalyticsJournalRecord::personEvent(
            new AnalyticsPersonEvent('first', 11, null, 10, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, 400),
        )];
        if ($instantGuest) {
            array_push($boundary,
                AnalyticsJournalRecord::personEvent(
                    new AnalyticsPersonEvent('first', 9, null, 8, AnalyticsPersonEvent::SIGN_OUT, null, null, null, null, 400),
                ),
                AnalyticsJournalRecord::userAction(self::FIRST, 'tab', null, 'edit', null, 400),
                self::actor(self::FIRST, 400, AnalyticsActionActorKind::Guest),
            );
        }
        $input = self::load('identity cut', $boundary);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $whole = $reader->read();
        self::assertSame([2, $input, $instantGuest ? 3 : 2], [$whole->publishedGeneration, $whole->throughInputId, $whole->visitCount]);
        self::assertSame($point, self::datedRows($reader, 2, 399));
        self::assertSame($stream, self::datedRows($reader, 2, 399, -1));
        $edge = [
            (array)new AnalyticsVisitSlice(1, 0, 400, null, $instantGuest ? 'signed_in' : 'unknown', 'closed', 400, null, null, true),
        ];
        if ($instantGuest) {
            $edge[] = (array)new AnalyticsVisitSlice(2, 400, 400, null, 'guest', 'closed', 400, null, null, true);
        }
        $edge[] = (array)new AnalyticsVisitSlice($instantGuest ? 3 : 2, 400, 400, null, 'signed_in', 'open', null, null, null, $instantGuest);
        self::assertSame($edge, self::datedRows($reader, 2, 400));
        self::assertSame($edge, self::datedRows($reader, 2, 500));
    }

    /** A confirming tab opening at the identity cut belongs to the arriving contribution. */
    public function testConfirmingTabAtTheIdentityCut(): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $initial = [
            ...self::lostTab('lost', self::OPENING, 100, 600),
            AnalyticsJournalRecord::wsConnectionIpChange('lost', '192.0.2.1', 500),
            AnalyticsJournalRecord::personEvent(
                new AnalyticsPersonEvent('first', 9, null, 8, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, 400),
            ),
        ];
        $later = self::tab('confirming', 'first', 400, 1000);
        $before = new AnalyticsVisitSlice(1, 100, 100, null, 'unknown', 'open', null, null, null, false);
        $outgoing = new AnalyticsVisitSlice(1, 100, 400, null, 'unknown', 'closed', 400, null, null, false);
        $incoming = new AnalyticsVisitSlice(2, 400, 400, null, 'signed_in', 'open', null, null, null, true);
        $assertCut = static function (int $p, array $edge) use ($reader, $before): void {
            self::assertSame([(array)$before], self::datedRows($reader, $p, 399));
            self::assertSame([(array)$before], self::datedRows($reader, $p, 399, -1));
            self::assertSame($edge, self::datedRows($reader, $p, 400));
            self::assertSame([
                (array)new AnalyticsVisitSlice(1, 100, 100, 400, 'unknown', 'open', null, null, null, false),
                ...$edge,
            ], self::datedRows($reader, $p, 400, -1));
        };
        self::load('initial', $initial);
        self::complete(AnalyticsVisitPublisher::start(self::writer()));
        $assertCut(1, [
            (array)$outgoing,
            (array)new AnalyticsVisitSlice(2, 400, 400, null, 'signed_in', 'open', null, null, null, false),
        ]);
        $input = self::load('confirming opening', $later, 'east');
        self::complete(AnalyticsVisitPublisher::start(self::writer(2)));
        $replaced = $reader->read();
        self::assertSame([2, $input, 2], [$replaced->publishedGeneration, $replaced->throughInputId, $replaced->visitCount]);
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 1));
        $edge = [(array)$outgoing, (array)$incoming];
        $assertCut(2, $edge);
        $this->rebuildAnalyticsSchema();
        self::load('initial', $initial);
        $input = self::load('confirming opening', $later, 'east');
        self::complete(AnalyticsVisitPublisher::start(self::writer()));
        $fresh = $reader->read();
        self::assertSame([1, $input, 2], [$fresh->publishedGeneration, $fresh->throughInputId, $fresh->visitCount]);
        self::assertSame(self::content($replaced), self::content($fresh));
        $assertCut(1, $edge);
    }

    /**
     * @param string $source Connection accepting the guest attempt at the cut
     * @param int $opened Original opening of that connection
     * @param string $group Expected historical group of the departing return at its end
     */
    #[TestWith(['departing', 125_001, 'guest'])]
    #[TestWith(['arriving', 126_000, 'unknown'])]
    public function testPublishedReturnProofUsesTheAttemptConnection(string $source, int $opened, string $group): void
    {
        $at = 126_000;
        $join = 127_000;
        $input = self::load('return at identity cut', [
            ...self::tab('leading', 'first', 0, 1000),
            ...self::tab('earlier', 'first', 61_001, 65_000),
            ...self::tab('departing', 'first', 125_001, $at),
            ...self::tab('short', 'first', 125_001, 125_900),
            ...self::tab('arriving', 'first', $at, 126_500),
            AnalyticsJournalRecord::wsConnectionIpChange('leading', '192.0.2.1', $join),
            AnalyticsJournalRecord::userAction(self::FIRST, 'earlier', null, 'edit', null, 64_000),
            self::actor(self::FIRST, 64_000, AnalyticsActionActorKind::Guest),
            AnalyticsJournalRecord::userAction(self::SECOND, $source, null, 'edit', null, $at),
            self::actor(self::SECOND, $at, AnalyticsActionActorKind::Guest),
            AnalyticsJournalRecord::personEvent(
                new AnalyticsPersonEvent('first', 9, null, 8, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, $at),
            ),
        ]);
        $sources = new WeakMap();
        Database::readSnapshot(DatabaseNames::PRIMARY, static function () use ($sources, $source, $opened): void {
            $facts = new AnalyticsVisitFactReader($sources);
            $first = $facts->actions(1, limit: 1);
            $second = $facts->actions(1, $first->lastId, 1);
            self::assertSame([self::FIRST, self::SECOND], [$first->facts[0]->actionKey, $second->facts[0]->actionKey]);
            $connection = Database::sql(
                'SELECT id FROM hilos_analytics_ws_connection WHERE accept_key = ?', [$source],
                index: DatabaseConnectionDefaults::PRIMARY_INDEX,
            )->rows()[0];
            self::assertSame(['id' => (int)$connection['id'], 'opened' => $opened], $sources[$second->facts[0]]);
            self::assertGreaterThan($first->lastId, $second->lastId);
            self::assertNull($facts->actions(1, $second->lastId, 1)->lastId);
        });

        self::complete(self::startCovered(self::writer(), 130_000));
        $reader = new AnalyticsVisitPublicationReader();
        self::assertSame([], self::endDifferences($reader, 1, $input, [$at - 1, $at, $at + 1, $join], [
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, $join, 'unknown', 'closed', 1000, null, null, false],
            [3, 61_001, 61_001, 64_000, 'unknown', 'open', null, null, null, false],
            [3, 61_001, 64_000, 65_000, 'guest', 'open', null, null, null, false],
            [3, 61_001, 65_000, $join, 'guest', 'closed', 65_000, null, null, false],
            [4, 125_001, 125_001, $at, 'unknown', 'open', null, null, null, false],
            [2, $at, $at, 126_500, 'signed_in', 'open', null, null, null, false],
            [4, 125_001, $at, $join, $group, 'closed', $at, null, null, false],
            [2, $at, 126_500, $join, 'signed_in', 'closed', 126_500, null, null, false],
            [1, 0, $join, null, 'guest', 'closed', $at, null, null, false],
            [2, $at, $join, null, 'signed_in', 'uncertain', null, $join, null, true],
        ], [
            [1, 0, 'identity', $at, $at, $at, true, [['action', 64_000], ['action', $at]]],
            [2, $at, 'uncertain', null, $join, null, true, [['sign_in', $at]]],
        ], streamFrom: [125_001]));
        $publication = $reader->read();
        [$departing, $arriving] = $publication->records[1];
        self::assertSame([self::FIRST, self::SECOND], self::column($publication->events[$departing->id], 'actionKey'));
        self::assertSame([1, 2], self::column($publication->events[$departing->id], 'position'));
        self::assertSame([1], self::column($publication->events[$arriving->id], 'position'));

        $firstPage = $reader->readSlices(1, 1, $at, limit: 3);
        self::assertSame([1, 3, 2], array_map(static fn ($row): int => $row->slice->visitSeq, $firstPage->rows));
        self::assertNotNull($firstPage->next);
        self::assertSame($at, $firstPage->next->validFromTs);
        $tail = $reader->readSlices(1, 1, $at, limit: 3, after: $firstPage->next);
        self::assertSame(['ready', 1, 1, $input, 130_000, null], [
            $tail->state, $tail->attempt, $tail->publishedGeneration, $tail->throughInputId, $tail->coveredThroughTs, $tail->next,
        ]);
        self::assertCount(1, $tail->rows);
        self::assertSame($publication->snapshots[1]->id, $tail->rows[0]->snapshotId);
        self::assertSame([4, 125_001, $at, null, $group, 'closed', $at, null, null, false], array_values((array)$tail->rows[0]->slice));
    }

    /**
     * @param bool $guest Whether the final attempt conflicts with the compatible sign-in
     * @param int $signIn Source moment of the compatible sign-in
     */
    #[TestWith([true])]
    #[TestWith([false])]
    #[TestWith([true, 125_001])]
    public function testPublishedCompatibleSignInDatesTheSeparateReturn(bool $guest, int $signIn = 125_999): void
    {
        $close = 126_000;
        $join = 127_000;
        $input = self::load('compatible sign-in on return', [
            ...self::tab('leading', 'first', 0, 1000),
            ...self::tab('earlier', 'first', 61_001, 65_000),
            ...self::tab('returning', 'first', 125_001, $close),
            AnalyticsJournalRecord::wsConnectionIpChange('leading', '192.0.2.1', $join),
            AnalyticsJournalRecord::userAction(self::FIRST, 'earlier', null, 'edit', null, 64_000),
            self::actor(self::FIRST, 64_000),
            AnalyticsJournalRecord::personEvent(
                new AnalyticsPersonEvent('first', 9, null, 8, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, $signIn),
            ),
            AnalyticsJournalRecord::userAction(self::SECOND, 'returning', null, 'edit', null, $close),
            self::actor(self::SECOND, $close, $guest ? AnalyticsActionActorKind::Guest : AnalyticsActionActorKind::Account),
        ]);
        self::complete(self::startCovered(self::writer(), 130_000));
        $reader = new AnalyticsVisitPublicationReader();
        $group = $guest ? 'unknown' : 'signed_in';
        $records = $guest ? [] : [[1, 0, 'uncertain', null, $join, null, true, [
            ['action', 64_000], ['sign_in', $signIn], ['action', $close],
        ]]];
        self::assertSame([], self::endDifferences($reader, 1, $input, [$signIn - 1, $signIn, $close, $close + 1, $join], [
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, $join, 'unknown', 'closed', 1000, null, null, false],
            [2, 61_001, 61_001, 64_000, 'unknown', 'open', null, null, null, false],
            [2, 61_001, 64_000, 65_000, 'signed_in', 'open', null, null, null, false],
            [2, 61_001, 65_000, $join, 'signed_in', 'closed', 65_000, null, null, false],
            ...($signIn === 125_001 ? [] : [[3, 125_001, 125_001, $signIn, 'unknown', 'open', null, null, null, false]]),
            [3, 125_001, $signIn, $close, 'signed_in', 'open', null, null, null, false],
            [3, 125_001, $close, $join, $group, 'closed', $close, null, null, false],
            [1, 0, $join, null, $group, 'uncertain', null, $join, null, true],
        ], $records, streamFrom: [125_001]));
        $publication = $reader->read();
        if ($guest) {
            self::assertSame([true, null, [], []], [
                $publication->undecided, $publication->visitCount, $publication->records[1], $publication->events,
            ]);
        } else {
            [$visit] = $publication->records[1];
            self::assertSame(['account', 9, 0, 2], [$visit->participantKind, $visit->userId, $visit->viewCount, $visit->actionCount]);
            self::assertSame([self::FIRST, null, self::SECOND], self::column($publication->events[$visit->id], 'actionKey'));
            self::assertSame([1, 2, 3], self::column($publication->events[$visit->id], 'position'));
        }

        $firstPage = $reader->readSlices(1, 1, $close, fromTs: 125_001, limit: 3);
        self::assertSame([1, 2, 3], array_map(static fn ($row): int => $row->slice->visitSeq, $firstPage->rows));
        self::assertNotNull($firstPage->next);
        self::assertTrue($firstPage->next->matches(1, 1, $close, 125_001));
        self::assertSame(125_001, $firstPage->next->validFromTs);
        $tail = $reader->readSlices(1, 1, $close, fromTs: 125_001, limit: 3, after: $firstPage->next);
        self::assertSame(['ready', 1, 1, $input, 130_000, null], [
            $tail->state, $tail->attempt, $tail->publishedGeneration, $tail->throughInputId, $tail->coveredThroughTs, $tail->next,
        ]);
        $expectedTail = [
            ...($signIn === 125_001 ? [] : [
                [3, 125_001, $signIn, $close, 'signed_in', 'open', null, null, null, false],
            ]),
            [3, 125_001, $close, null, $group, 'closed', $close, null, null, false],
        ];
        self::assertSame($expectedTail, array_map(static fn ($row): array => array_values((array)$row->slice), $tail->rows));
        self::assertSame(array_fill(0, count($expectedTail), $publication->snapshots[1]->id), array_column($tail->rows, 'snapshotId'));
    }

    /**
     * @param ?int $signIn Source moment of the compatible sign-in, or null when absent
     * @param bool $bounded Whether the disputed return has a run end above its last point
     */
    #[TestWith([null, false])]
    #[TestWith([125_999, false])]
    #[TestWith([null, true])]
    #[TestWith([125_999, true])]
    #[TestWith([126_000, true])]
    #[TestWith([126_500, true])]
    public function testFirstPublicationDatesCompatibleSignInOnDisputedReturn(?int $signIn, bool $bounded): void
    {
        $exercise = static function () use ($signIn, $bounded): void {
            $input = self::load('compatible sign-in on disputed return', [
                ...self::disputedReturnFacts($bounded),
                ...($signIn === null ? [] : [self::returnSignIn($signIn)]),
            ]);
            self::complete(self::startCovered(self::writer(), 130_000));
            $reader = new AnalyticsVisitPublicationReader();
            $publication = $reader->read();
            [$visit] = $publication->records[1];
            self::assertSame(['account', 9, 0, 1], [$visit->participantKind, $visit->userId, $visit->viewCount, $visit->actionCount]);
            $events = $publication->events[$visit->id];
            self::assertSame($signIn === null ? [self::FIRST] : [self::FIRST, null], self::column($events, 'actionKey'));
            self::assertSame($signIn === null ? [1] : [1, 2], self::column($events, 'position'));

            $ordinaryEnd = $bounded ? 'uncertain' : 'live';
            $facts = [['action', 64_000], ...($signIn === null ? [] : [['sign_in', $signIn]])];
            $times = [125_499, 125_500, 125_998, 125_999, 126_000, 126_001, 126_499, 126_500, 126_501, 126_999, 127_000];
            self::assertSame([], self::endDifferences(
                $reader, 1, $input, $times, self::disputedReturnStates($signIn, $bounded),
                [[1, 0, $ordinaryEnd, null, 127_000, null, true, $facts]], streamFrom: [125_500],
            ));
        };
        if ($bounded) {
            $exercise();
        } else {
            self::withLiveTab($exercise);
        }
    }

    /**
     * @param int $signIn Source moment of the separately delivered sign-in
     * @param bool $pointOnly Whether the bounded return proves just its opening
     */
    #[TestWith([125_999])]
    #[TestWith([126_500])]
    #[TestWith([125_500, true])]
    public function testReplacementDatesCompatibleSignInOnDisputedReturn(int $signIn, bool $pointOnly = false): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        $coverage = $pointOnly ? 125_499 : 125_998;
        $beforeTimes = $pointOnly ? [125_499] : [125_499, 125_500, 125_998];
        $first = self::load('bounded disputed return', self::disputedReturnFacts(true, $pointOnly));
        self::complete(self::startCovered($writer, $coverage));
        $firstAnswer = $reader->read();
        $old = $firstAnswer->snapshots[1]->id;
        $originalContent = self::content($firstAnswer);
        $marker = Hilos::$db->analyticsVisitSnapshots->marker(1)?->id;
        self::assertNotNull($marker);
        self::assertSame(0, Hilos::$db->analyticsVisitSnapshots->marker(1)?->cubeSliceCount);
        $unknown = self::disputedReturnStates(null, true, $pointOnly);
        $states = self::disputedReturnStates($signIn, true, $pointOnly);
        $before = [[1, 0, 'uncertain', null, 127_000, null, true, [['action', 64_000]]]];
        $after = [[1, 0, 'uncertain', null, 127_000, null, true, [['action', 64_000], ['sign_in', $signIn]]]];
        $original = self::endDifferences($reader, 1, $first, $beforeTimes, $unknown, $before,
            streamFrom: [125_500], coverage: $coverage);
        $next = self::load('late sign-in', [self::returnSignIn($signIn)]);
        self::assertGreaterThan($first, $next);
        $pass = self::startCovered($writer, 130_000);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertSame([1], Hilos::$db->analyticsVisitSnapshots->stagedSessions(2, 0));
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->marker(2));
        self::assertSame($marker, Hilos::$db->analyticsVisitSnapshots->marker(1)?->id);
        self::assertSame($old, $reader->read()->snapshots[1]->id);
        self::assertSame($originalContent, self::content($reader->read()));
        self::assertSame($original, self::endDifferences($reader, 1, $first, $beforeTimes, $unknown, $before,
            streamFrom: [125_500], coverage: $coverage));

        do {
            $step = $pass->step();
        } while ($step === AnalyticsVisitStep::More);
        self::assertSame(AnalyticsVisitStep::Published, $step);
        self::assertSame(0, Hilos::$db->analyticsVisitSnapshots->marker(2)?->cubeSliceCount);
        self::assertNotSame($marker, Hilos::$db->analyticsVisitSnapshots->marker(2)?->id);
        $times = [125_499, 125_500, 125_998, 125_999, 126_000, 126_499, 126_500, 127_000];
        $replacement = self::endDifferences($reader, 2, $next, $times, $states, $after, streamFrom: [125_500]);
        $answer = $reader->read();
        $snapshot = $answer->snapshots[1]->id;
        $replacementContent = self::content($answer);
        self::assertNotSame($old, $snapshot);
        self::assertSame($answer->snapshots[1]->cubeSliceCount, Hilos::$db->analyticsVisitSlices->countForSnapshot($snapshot));
        foreach ([null, -1] as $from) {
            $page = $reader->readSlices(1, 1, $coverage, fromTs: $from);
            self::assertSame(['unavailable', [], null], [$page->state, $page->rows, $page->next]);
        }
        [$visit] = $answer->records[1];
        self::assertSame(['account', 9, 0, 1], [$visit->participantKind, $visit->userId, $visit->viewCount, $visit->actionCount]);
        self::assertSame([self::FIRST, null], self::column($answer->events[$visit->id], 'actionKey'));
        self::assertSame([1, 2], self::column($answer->events[$visit->id], 'position'));
        self::assertSame(count($unknown), Hilos::$db->analyticsVisitSlices->countForSnapshot($old));
        self::complete($pass, false);
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 1));
        self::assertSame(0, Hilos::$db->analyticsVisitSlices->countForSnapshot($old));
        self::complete(self::startCovered($writer, 130_000), false);
        self::assertSame($snapshot, $reader->read()->snapshots[1]->id);
        self::assertSame($replacementContent, self::content($reader->read()));
        self::assertSame($replacement, self::endDifferences($reader, 2, $next, $times, $states, $after, streamFrom: [125_500]));
        [$opening] = $reader->readSlices(1, 2, 0)->rows;
        self::loseInterval($reader, 2, 0, $pointOnly ? 125_500 : 125_999, $opening->slice->visitSeq);

        $this->rebuildAnalyticsSchema();
        $input = self::load('same evidence on the first pass', [
            ...self::disputedReturnFacts(true, $pointOnly),
            self::returnSignIn($signIn),
        ]);
        self::complete(self::startCovered(self::writer(), 130_000));
        self::assertSame($replacementContent, self::content($reader->read()));
        self::assertSame([], self::endDifferences($reader, 1, $input, $times, $states, $after, streamFrom: [125_500]));
        self::assertSame([[], []], [$original, $replacement], 'Original and replacement point and stream');
    }

    /** Two connections proving the same return point leave the published series independent. */
    public function testReplacementKeepsDisputedReturnWithTwoSharedPoints(): void
    {
        $checkBasis = static function (AnalyticsVisitPublication $publication, string $group): array {
            [$visit] = $publication->records[1];
            $points = array_filter($publication->anchors[$visit->id], static fn ($anchor): bool =>
                $anchor->startedTs === 125_500 && $anchor->lastPresentTs === 125_500);
            self::assertCount(2, $points);
            $connections = self::column($points, 'connectionId');
            self::assertCount(2, array_unique($connections));

            $series = [];
            foreach (Hilos::$db->analyticsVisitSlices->forSnapshot($publication->snapshots[1]->id) as $state) {
                if ($state->startedTs === 125_500) {
                    $series[$state->visitSeq][] = [
                        $state->validFromTs, $state->validUntilTs, $state->participantGroup, $state->endKind,
                        $state->endedTs, $state->lastPresentTs, $state->endedByTs, $state->incomplete,
                    ];
                }
            }
            self::assertSame([[
                [125_500, 126_500, $group, 'undecided', null, 125_500, null, true],
                [126_500, 127_000, $group, 'undecided', null, 125_500, 126_500, true],
            ]], array_values($series));
            sort($connections);
            return $connections;
        };
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        $facts = self::disputedReturnFacts(true, pointOnly: true, secondPoint: true);
        self::load('two tabs on the disputed return', $facts);
        self::complete(self::startCovered($writer, 125_499));
        $priorConnections = $checkBasis($reader->read(), 'unknown');

        $signIn = self::returnSignIn(125_500);
        $input = self::load('late sign-in', [$signIn]);
        self::complete(self::startCovered($writer, 130_000));
        $answer = $reader->read();
        [$visit] = $answer->records[1];
        $points = array_filter($answer->anchors[$visit->id], static fn ($anchor): bool =>
            $anchor->startedTs === 125_500 && $anchor->lastPresentTs === 125_500);
        $connections = self::column($points, 'connectionId');
        sort($connections);
        self::assertSame($priorConnections, $connections);
        $freshStates = self::disputedReturnStates(125_500, true, pointOnly: true);
        $states = [
            [1, 125_500, 125_500, 126_500, 'unknown', 'undecided', null, 125_500, null, true],
            [1, 125_500, 126_500, 127_000, 'unknown', 'undecided', null, 125_500, 126_500, true],
        ];
        foreach ($freshStates as $state) {
            ++$state[0];
            $states[] = $state;
        }
        usort($states, static fn (array $a, array $b): int => [$a[2], $a[0]] <=> [$b[2], $b[0]]);
        $times = [125_499, 125_500, 126_499, 126_500, 127_000];
        $ordinary = [[1, 0, 'uncertain', null, 127_000, null, true, [['action', 64_000], ['sign_in', 125_500]]]];
        $replacement = self::endDifferences($reader, 2, $input, $times, $states, $ordinary, streamFrom: [125_500]);

        $this->rebuildAnalyticsSchema();
        $freshInput = self::load('same evidence on the first pass', [...$facts, $signIn]);
        self::complete(self::startCovered(self::writer(), 130_000));
        $checkBasis($reader->read(), 'signed_in');
        self::assertSame([], self::endDifferences($reader, 1, $freshInput, $times, $freshStates, $ordinary, streamFrom: [125_500]));
        self::assertSame([], $replacement, 'Both published groups survive when two shared points qualify');
    }

    /** @param string $difference How the stored observation differs from the fresh return or its support */
    #[TestWith(['opposing group'])]
    #[TestWith(['different end'])]
    #[TestWith(['different incomplete flag'])]
    #[TestWith(['different validity'])]
    #[TestWith(['missing clip'])]
    #[TestWith(['competing return'])]
    public function testReplacementKeepsAnUnconfirmedDisputedReturn(string $difference): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        self::load('bounded disputed return', self::disputedReturnFacts(true));
        self::complete(self::startCovered($writer, 125_998));
        $old = $reader->read();
        $snapshot = $old->snapshots[1]->id;
        [$visit] = $old->records[1];
        $competing = $difference === 'competing return';
        $changed = match ($difference) {
            'opposing group' => "UPDATE hilos_analytics_visit_slice SET participant_group = 'guest' WHERE snapshot_id = ? AND visit_seq = 3",
            'different end' => 'UPDATE hilos_analytics_visit_slice SET ended_by_ts = 126501 WHERE snapshot_id = ? AND valid_from_ts = 126500',
            'different incomplete flag' => 'UPDATE hilos_analytics_visit_slice SET incomplete = 0 WHERE snapshot_id = ? AND visit_seq = 3',
            'different validity' => 'UPDATE hilos_analytics_visit_slice SET valid_until_ts = 125998 WHERE snapshot_id = ? AND valid_from_ts = 125500',
            'missing clip' => 'DELETE FROM hilos_analytics_visit_anchor WHERE record_id = ? AND started_ts = 125500',
            'competing return' => "INSERT INTO hilos_analytics_visit_slice (snapshot_id, visit_seq, started_ts, valid_from_ts, valid_until_ts,
                participant_group, end_kind, last_present_ts, ended_by_ts, incomplete)
                SELECT snapshot_id, 4, started_ts, valid_from_ts, valid_until_ts, 'guest', end_kind, last_present_ts, ended_by_ts, incomplete
                FROM hilos_analytics_visit_slice WHERE snapshot_id = ? AND visit_seq = 3",
        };
        Database::sql($changed, [$difference === 'missing clip' ? $visit->id : $snapshot]);
        self::assertSame(in_array($difference, ['opposing group', 'different incomplete flag', 'competing return'], true)
            ? 3 : 1, Database::affectedRows());
        if ($competing) {
            Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = cube_slice_count + 3 WHERE id = ?', [$snapshot]);
            self::assertSame(1, Database::affectedRows());
        }
        $input = self::load('late sign-in', [self::returnSignIn(125_999)]);
        self::complete(self::startCovered($writer, 130_000));

        $group = $difference === 'opposing group' ? 'guest' : 'unknown';
        $incomplete = $difference !== 'different incomplete flag';
        $oldEnd = $difference === 'different end' ? 126_501 : 126_500;
        $oldValidity = $difference === 'different validity' ? 125_998 : 126_000;
        $states = [
            [1, 125_500, 125_500, $oldValidity, $group, 'undecided', null, null, null, $incomplete],
            [1, 125_500, 126_000, 126_500, $group, 'undecided', null, 126_000, null, $incomplete],
            [1, 125_500, 126_500, 127_000, $group, 'undecided', null, 126_000, $oldEnd, $incomplete],
        ];
        if ($competing) {
            array_push($states,
                [2, 125_500, 125_500, 126_000, 'guest', 'undecided', null, null, null, true],
                [2, 125_500, 126_000, 126_500, 'guest', 'undecided', null, 126_000, null, true],
                [2, 125_500, 126_500, 127_000, 'guest', 'undecided', null, 126_000, 126_500, true],
            );
        }
        foreach (self::disputedReturnStates(125_999, true) as $state) {
            $state[0] += $competing ? 2 : 1;
            $states[] = $state;
        }
        usort($states, static fn (array $a, array $b): int => [$a[2], $a[0]] <=> [$b[2], $b[0]]);
        self::assertSame([], self::endDifferences(
            $reader, 2, $input, [125_500, 125_998, 125_999, 126_000, 126_500, 126_501, 127_000], $states,
            [[1, 0, 'uncertain', null, 127_000, null, true, [['action', 64_000], ['sign_in', 125_999]]]], streamFrom: [125_500],
        ));
    }

    /** Contradictory end fields on a comparable return stop the switch. */
    public function testReplacementRejectsContradictoryDisputedReturnBounds(): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        $input = self::load('bounded disputed return', self::disputedReturnFacts(true));
        self::complete(self::startCovered($writer, 125_998));
        $snapshot = $reader->read()->snapshots[1]->id;
        $marker = Hilos::$db->analyticsVisitSnapshots->marker(1)?->id;
        self::assertNotNull($marker);
        Database::sql('UPDATE hilos_analytics_visit_slice SET last_present_ts = 126501 WHERE snapshot_id = ? AND valid_from_ts = 126500',
            [$snapshot]);
        self::assertSame(1, Database::affectedRows());
        self::load('late sign-in', [self::returnSignIn(125_999)]);
        try {
            self::complete(self::startCovered($writer, 130_000));
            self::fail('Contradictory disputed bounds were accepted');
        } catch (ValidationException $failure) {
            self::assertStringContainsString('contradictory interval boundaries', $failure->getMessage());
        }
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->marker(2));
        self::assertSame([], Hilos::$db->analyticsVisitSnapshots->stagedSessions(2, 0));
        self::assertSame($marker, Hilos::$db->analyticsVisitSnapshots->marker(1)?->id);
        self::assertSame($snapshot, $reader->read()->snapshots[1]->id);
        self::assertSame([], self::endDifferences(
            $reader, 1, $input, [125_998], self::disputedReturnStates(null, true),
            [[1, 0, 'uncertain', null, 127_000, null, true, [['action', 64_000]]]], streamFrom: [125_500], coverage: 125_998,
        ));
    }

    /** The separate delivery of yesterday's actor keeps the accepted attempt's source moment. */
    public function testLateActorDatesTheAttemptBeforeTheMorningActivity(): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        self::load('evening attempt', [
            ...self::tab('tab', 'first', -120_000, 360_000),
            AnalyticsJournalRecord::userAction(self::FIRST, 'tab', null, 'edit', null, -60_000),
        ]);
        self::load('morning activity', [
            AnalyticsJournalRecord::userAction(self::SECOND, 'tab', null, 'open', null, 60_000),
            self::actor(self::SECOND, 60_000),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        self::assertSame([(array)new AnalyticsVisitSlice(1, -120_000, -120_000, null, 'unknown', 'open', null, null, null, false)],
            self::datedRows($reader, 1, -1));
        $input = self::load('05-minute delivery', [self::actor(self::FIRST, 300_000)]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $whole = $reader->read();
        self::assertSame([2, $input, 1], [$whole->publishedGeneration, $whole->throughInputId, $whole->visitCount]);
        $point = [(array)new AnalyticsVisitSlice(1, -120_000, -60_000, null, 'signed_in', 'open', null, null, null, false)];
        self::assertSame($point, self::datedRows($reader, 2, -1));
        self::assertSame($point, self::datedRows($reader, 2, 60_000));
        self::assertSame([
            (array)new AnalyticsVisitSlice(1, -120_000, -120_000, -60_000, 'unknown', 'open', null, null, null, false),
            ...$point,
        ], self::datedRows($reader, 2, -1, -120_000));
        $record = $whole->records[1][0];
        self::assertSame([-60_000, 60_000], self::column($whole->events[$record->id], 'createdTs'));
    }

    /**
     * The count of the returning visit is proven up to the date of the conflicting attempt.
     *
     * @param bool $separate Whether the returning participant is already proven to be different
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLaterAttemptDoesNotMoveTheDisputeToTheReturnOpening(bool $separate): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        $initial = [
            ...self::tab('first-tab', 'first', 0, 100),
            ...self::tab('return-tab', 'first', 150, 300),
            AnalyticsJournalRecord::userAction(self::FIRST, 'first-tab', null, 'edit', null, 10),
            self::actor(self::FIRST, 10, AnalyticsActionActorKind::Guest),
            AnalyticsJournalRecord::userAction(self::SECOND, 'return-tab', null, 'edit', null, 160),
            self::actor(self::SECOND, 160, $separate ? AnalyticsActionActorKind::Account : AnalyticsActionActorKind::Guest),
        ];
        self::load('return', $initial);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $before = $reader->read();
        $point = self::datedRows($reader, 1, 200);
        $stream = self::datedRows($reader, 1, 200, -1);
        $closed = (array)new AnalyticsVisitSlice(1, 0, 100, null, 'guest', 'closed', 100, null, null, false);
        self::assertSame($separate ? [
            $closed, (array)new AnalyticsVisitSlice(2, 150, 160, null, 'signed_in', 'open', null, null, null, false),
        ] : [(array)new AnalyticsVisitSlice(1, 0, 150, null, 'guest', 'open', null, null, null, false)], $point);
        self::assertSame($point, self::datedRows($reader, 1, 249));
        self::assertSame($stream, self::datedRows($reader, 1, 249, -1));
        $conflict = [
            AnalyticsJournalRecord::userAction(self::UNPROVEN, 'return-tab', null, 'other', null, 250),
            self::actor(self::UNPROVEN, 250, $separate ? AnalyticsActionActorKind::Guest : AnalyticsActionActorKind::Account),
        ];
        $input = self::load('conflict', $conflict);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $whole = $reader->read();
        self::assertSame([2, $input, true, null], [
            $whole->publishedGeneration, $whole->throughInputId, $whole->undecided, $whole->visitCount,
        ]);
        if ($separate) {
            self::assertSame([], self::visits($whole, 1));
            [$first, $return] = $before->records[1];
            $holds = iterator_to_array(Hilos::$db->analyticsVisitHolds->forSnapshot($whole->snapshots[1]->id), false);
            $expectedHolds = [
                [1, $before->anchors[$first->id][0]->connectionId, 0, 100, null],
                [1, null, null, null, 'action:' . self::FIRST],
                [2, $before->anchors[$return->id][0]->connectionId, 150, 300, null],
                [2, null, null, null, 'action:' . self::SECOND],
            ];
            $heldWitnesses = array_map(static fn ($hold): array => [
                $hold->visitNo, $hold->connectionId, $hold->startedTs, $hold->lastPresentTs, $hold->sourceKey,
            ], $holds);
            sort($expectedHolds);
            sort($heldWitnesses);
            self::assertSame($expectedHolds, $heldWitnesses);
        }
        $dispute = (array)new AnalyticsVisitSlice(2, 250, 250, null, 'unknown', 'undecided', null, null, null, true);
        $edge = $separate ? [$closed, $dispute] : [$dispute];
        $edgeStream = $stream;
        $edgeStream[array_key_last($edgeStream)]['validUntilTs'] = 250;
        $edgeStream[] = $dispute;
        $assertDispute = static function (int $p) use ($reader, $point, $stream, $edge, $edgeStream): void {
            foreach ([200, 249] as $at) {
                self::assertSame($point, self::datedRows($reader, $p, $at));
                self::assertSame($stream, self::datedRows($reader, $p, $at, -1));
            }
            self::assertSame($edge, self::datedRows($reader, $p, 250));
            self::assertSame($edgeStream, self::datedRows($reader, $p, 250, -1));
        };
        $assertDispute(2);
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 1));
        $this->rebuildAnalyticsSchema();
        self::load('return', $initial);
        $input = self::load('conflict', $conflict);
        self::complete(AnalyticsVisitPublisher::start(self::writer()));
        $fresh = $reader->read();
        self::assertSame([1, $input, true, null], [
            $fresh->publishedGeneration, $fresh->throughInputId, $fresh->undecided, $fresh->visitCount,
        ]);
        self::assertSame(self::content($whole), self::content($fresh));
        self::assertSame([], iterator_to_array(Hilos::$db->analyticsVisitHolds->forSnapshot($fresh->snapshots[1]->id), false));
        $assertDispute(1);
    }

    /** @return list<array<string, mixed>> Accepted opening and run end of a tab with no recorded close */
    private static function lostTab(string $key, string $run, int $open, int $end): array
    {
        return [
            AnalyticsJournalRecord::wsConnectionOpen($key, null, $open, $run),
            AnalyticsJournalRecord::wsConnectionAttach($key, 'first', null, null, $open),
            AnalyticsJournalRecord::wsRunEnd($run, $end),
        ];
    }

    /** @return list<array<string, mixed>> Full state fields visible in the expected publication */
    private static function datedRows(AnalyticsVisitPublicationReader $reader, int $generation, int $at, ?int $from = null): array
    {
        $page = $reader->readSlices(1, $generation, $at, fromTs: $from);
        self::assertSame(['ready', 1, $generation, null], [$page->state, $page->attempt, $page->publishedGeneration, $page->next]);
        return array_map(static fn ($row): array => (array)$row->slice, $page->rows);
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
     * @param bool $bounded Whether the disputed return has a run end above its last point
     * @param bool $pointOnly Whether the opening is the only proven point of the return
     * @param bool $secondPoint Whether a second connection proves the same opening point
     * @return list<array<string, mixed>> Journal evidence for the joining point and both returns
     */
    private static function disputedReturnFacts(bool $bounded, bool $pointOnly = false, bool $secondPoint = false): array
    {
        return [
            ...self::tab('leading', 'first', 0, 1000),
            ...self::lostTab('earlier', self::OPENING, 61_001, 66_000),
            AnalyticsJournalRecord::wsConnectionIpChange('earlier', '192.0.2.1', 65_000),
            ...($secondPoint ? [
                AnalyticsJournalRecord::wsConnectionOpen('second return tab', null, 125_500, self::RETURN_RUN),
                AnalyticsJournalRecord::wsConnectionAttach('second return tab', 'first', null, null, 125_500),
            ] : []),
            ...($bounded ? self::lostTab('tab', self::RETURN_RUN, 125_500, 126_500) : [
                AnalyticsJournalRecord::wsConnectionOpen('tab', null, 125_500),
                AnalyticsJournalRecord::wsConnectionAttach('tab', 'first', null, null, 125_500),
            ]),
            ...($pointOnly ? [] : [AnalyticsJournalRecord::wsConnectionIpChange('tab', '192.0.2.2', 126_000)]),
            AnalyticsJournalRecord::wsConnectionIpChange('leading', '192.0.2.3', 127_000),
            AnalyticsJournalRecord::userAction(self::FIRST, 'earlier', null, 'edit', null, 64_000),
            self::actor(self::FIRST, 64_000),
        ];
    }

    /**
     * @param int $ts Source moment of the compatible sign-in
     * @return array<string, mixed> Journal record
     */
    private static function returnSignIn(int $ts): array
    {
        return AnalyticsJournalRecord::personEvent(
            new AnalyticsPersonEvent('first', 9, null, 8, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, $ts),
        );
    }

    /**
     * @param ?int $signIn Source moment of the compatible sign-in, or null when absent
     * @param bool $bounded Whether the disputed return has a run end above its last point
     * @param bool $pointOnly Whether the opening is the only proven point of the return
     * @return list<array> Expected states of the leading contribution and both returns
     */
    private static function disputedReturnStates(?int $signIn, bool $bounded, bool $pointOnly = false): array
    {
        $inside = $signIn === 125_999;
        $presentUntil = $bounded ? 126_000 : 127_000;
        $tailGroup = $inside || $signIn === 126_000 ? 'signed_in' : 'unknown';
        $pointGroup = $signIn === 125_500 ? 'signed_in' : 'unknown';
        return [
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, 127_000, 'unknown', 'closed', 1000, null, null, false],
            [2, 61_001, 61_001, 64_000, 'unknown', 'open', null, null, null, true],
            [2, 61_001, 64_000, 65_000, 'signed_in', 'open', null, null, null, true],
            [2, 61_001, 65_000, 66_000, 'signed_in', 'uncertain', null, 65_000, null, true],
            [2, 61_001, 66_000, 127_000, 'signed_in', 'uncertain', null, 65_000, 66_000, true],
            ...($pointOnly ? [
                [3, 125_500, 125_500, 126_500, $pointGroup, 'undecided', null, 125_500, null, true],
                [3, 125_500, 126_500, 127_000, $pointGroup, 'undecided', null, 125_500, 126_500, true],
            ] : [
                [3, 125_500, 125_500, $inside ? 125_999 : $presentUntil, 'unknown', 'undecided', null, null, null, true],
                ...($inside ? [[3, 125_500, 125_999, $presentUntil, 'signed_in', 'undecided', null, null, null, true]] : []),
                ...($bounded ? [
                    [3, 125_500, 126_000, 126_500, $tailGroup, 'undecided', null, 126_000, null, true],
                    [3, 125_500, 126_500, 127_000, $tailGroup, 'undecided', null, 126_000, 126_500, true],
                ] : []),
            ]),
            [1, 0, 127_000, null, 'signed_in', $bounded ? 'uncertain' : 'open', null, $bounded ? 127_000 : null, null, true],
        ];
    }

    /**
     * @param list<array> $initial Recorded connection bounds
     * @param list<array> $later Additional journal
     * @param list<int> $times Inclusive cutoffs
     * @param list<array> $prior Complete original states
     * @param list<array> $changed Complete revised states
     * @param list<array> $before Original ordinary visits, empty for an undecided pair
     * @param list<array> $after Revised ordinary visits
     * @param ?int $freshNumber First number when an independent calculation has no retired predecessors
     * @param bool $damage Whether to remove the original opening interval
     * @param bool $priorUndecided Whether the prior has a dispute alongside a numbered record
     * @param ?list<array> $freshOrdinary Ordinary visits when the fresh calculation allocates a different order
     */
    private function checkEndRevision(
        array $initial, array $later, array $times, array $prior, array $changed, array $before, array $after,
        ?int $freshNumber = null, bool $damage = false, bool $priorUndecided = false, ?array $freshOrdinary = null,
    ): void {
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        $input = self::load('recorded ends', $initial);
        self::complete(self::startCovered($writer, 130_000));
        self::assertSame([],
            self::endDifferences($reader, 1, $input, $times, $prior, $before, undecided: $priorUndecided || $before === []),
            'Previous publication',
        );
        if ($damage) {
            self::loseInterval($reader, 1, 0);
        }

        $laterInput = self::load('later evidence', $later);
        self::assertGreaterThan($input, $laterInput);
        self::complete(self::startCovered($writer, 130_000));
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 1));
        $replacement = self::endDifferences($reader, 2, $laterInput, $times, $changed, $after);
        $content = self::content($reader->read(), byOpening: $freshOrdinary !== null);
        if ($damage || $freshOrdinary !== null) {
            self::complete(self::startCovered($writer, 130_000), false);
            self::assertSame($replacement, self::endDifferences($reader, 2, $laterInput, $times, $changed, $after));
        }

        $this->rebuildAnalyticsSchema();
        $input = self::load('recorded ends', $initial);
        $laterInput = self::load('later evidence', $later);
        self::assertGreaterThan($input, $laterInput);
        self::complete(self::startCovered(self::writer(), 130_000));
        self::assertSame($content, self::content($reader->read(), byOpening: $freshOrdinary !== null));
        if ($freshNumber !== null) {
            $after[0][0] = $freshNumber;
        }
        $fresh = self::endDifferences($reader, 1, $laterInput, $times, $changed, $freshOrdinary ?? $after);
        self::assertSame([[], []], [$replacement, $fresh], 'Replacement and independent publication');
    }

    /**
     * @param AnalyticsVisitPublicationReader $reader Current publication
     * @param int $generation Generation missing one row
     * @param int $fromTs Start of the missing interval
     * @param int $at Cutoff for both reads after the loss
     * @param int $sequence Contribution containing the missing interval
     */
    private static function loseInterval(
        AnalyticsVisitPublicationReader $reader, int $generation, int $fromTs, int $at = 1100, int $sequence = 1,
    ): void
    {
        Database::sql('DELETE FROM hilos_analytics_visit_slice WHERE snapshot_id = ? AND visit_seq = ? AND valid_from_ts = ?', [
            $reader->read()->snapshots[1]->id, $sequence, $fromTs,
        ]);
        self::assertSame(1, Database::affectedRows());
        foreach ([null, -1] as $from) {
            $page = $reader->readSlices(1, $generation, $at, fromTs: $from);
            self::assertSame(['unavailable', [], null, null, null, null, null], [
                $page->state, $page->rows, $page->next, $page->attempt, $page->publishedGeneration, $page->throughInputId, $page->coveredThroughTs,
            ]);
        }
    }

    /**
     * @param AnalyticsVisitPublicationReader $reader Current publication
     * @param int $generation Expected publication
     * @param int $input Accepted input
     * @param list<int> $times Cutoffs to compare
     * @param list<array> $states Expected complete stream in validity and sequence order
     * @param list<array> $records Visit numbers, bounds, flags and ordered facts
     * @param int $session Session carrying the selected contribution
     * @param ?bool $undecided Whether there is a dispute in addition to the expected records
     * @param list<int> $streamFrom Additional left edges to compare when they are within the cutoff
     * @param int $coverage Expected inclusive time coverage
     * @return array Differences in the ordinary result and the two reads at each cutoff
     */
    private static function endDifferences(
        AnalyticsVisitPublicationReader $reader, int $generation, int $input, array $times, array $states, array $records, int $session = 1,
        ?bool $undecided = null, array $streamFrom = [], int $coverage = 130_000,
    ): array {
        $answer = $reader->read();
        $undecided ??= $records === [];
        self::assertSame(['ready', 1, $generation, $input, $coverage, $undecided ? null : count($records), $undecided], [
            $answer->state, $answer->attempt, $answer->publishedGeneration, $answer->throughInputId, $answer->coveredThroughTs,
            $answer->visitCount, $answer->undecided,
        ]);
        $actual = [];
        foreach ($answer->records[$session] as $record) {
            $events = [];
            foreach ($answer->events[$record->id] as $event) {
                $events[] = [$event->kind, $event->createdTs];
            }
            $actual[] = [$record->visitNo, $record->startedTs, $record->endKind, $record->endedTs,
                $record->lastPresentTs, $record->endedByTs, $record->incomplete, $events];
        }
        $differences = $records === $actual ? [] : ['records' => [$records, $actual]];
        $count = $answer->snapshots[$session]->cubeSliceCount;
        if ($count !== count($states)) {
            $differences['sliceCount'] = [count($states), $count];
        }
        foreach ($times as $at) {
            foreach ([null, -1, ...$streamFrom] as $from) {
                if ($from !== null && $from > $at) {
                    continue;
                }
                $page = $reader->readSlices(1, $generation, $at, fromTs: $from);
                self::assertSame(['ready', 1, $generation, $input, $coverage, null], [
                    $page->state, $page->attempt, $page->publishedGeneration, $page->throughInputId, $page->coveredThroughTs, $page->next,
                ]);
                $expected = [];
                foreach ($states as $state) {
                    if ($state[2] <= $at && ($state[3] === null || $state[3] > ($from ?? $at))) {
                        if ($state[3] !== null && $state[3] > $at) {
                            $state[3] = null;
                        }
                        if ($state[8] !== null && $state[8] > $at) {
                            $state[8] = null;
                        }
                        $expected[] = $state;
                    }
                }
                $actual = [];
                foreach ($page->rows as $row) {
                    self::assertSame($answer->snapshots[$session]->id, $row->snapshotId);
                    $actual[] = array_values((array)$row->slice);
                }
                if ($expected !== $actual) {
                    $differences[$at][$from === null ? 'point' : "stream from $from"] = [$expected, $actual];
                }
            }
        }
        return $differences;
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

    /**
     * @param string $file Journal receipt name
     * @param list<array<string, mixed>> $records Source facts
     * @param string $node Node whose journal carries these facts
     * @return int Last input id of the file
     */
    private static function load(string $file, array $records, string $node = 'west'): int
    {
        $outcome = new AnalyticsJournalLoader(new AnalyticsStore())->load($node, $file, array_map(AnalyticsJournalRecord::encode(...), $records));
        self::assertSame([count($records), []], [$outcome->recordCount, $outcome->skipped]);
        self::assertNotNull($outcome->visitInputId);
        return $outcome->visitInputId;
    }

    /**
     * @param string $file Journal receipt name
     * @param int $events Lost events
     * @param int $fromTs First moment of the loss
     * @param int $toTs Last moment of the loss
     */
    private static function loadLoss(string $file, int $events, int $fromTs, int $toTs): void
    {
        $loss = AnalyticsJournalRecord::loss(AnalyticsLossReason::JOURNAL_FULL, $events, $fromTs, $toTs);
        $outcome = new AnalyticsJournalLoader(new AnalyticsStore())->load('west', $file, [AnalyticsJournalRecord::encode($loss)]);
        self::assertSame([1, [], null], [$outcome->recordCount, $outcome->skipped, $outcome->visitInputId]);
    }

    /**
     * @param AnalyticsVisitPublication $answer Ready publication
     * @return list<?int> Its generation, accepted input, proven moment and accepted losses
     */
    private static function boundaries(AnalyticsVisitPublication $answer): array
    {
        self::assertSame('ready', $answer->state);
        return [$answer->publishedGeneration, $answer->throughInputId, $answer->coveredThroughTs, $answer->throughLossId];
    }

    /**
     * @param AnalyticsVisitProgress $progress Comparison over a ready publication
     * @param array{?int, bool} $now Moment the nodes share now and whether the publication is behind the input
     * @param array<string, ?int> $lagMs Lag by node
     * @param array{int, ?int, int} $published Input, moment and losses of the publication
     */
    private static function assertProgress(AnalyticsVisitProgress $progress, array $now, array $lagMs, array $published): void
    {
        self::assertSame('ready', $progress->state);
        self::assertSame($now, [$progress->journals->coveredThroughTs, $progress->hasUnaccountedInput]);
        self::assertSame($lagMs, $progress->nodeLagMs);
        self::assertSame($published, [$progress->throughInputId, $progress->coveredThroughTs, $progress->throughLossId]);
    }

    /**
     * @param AnalyticsVisitLossPage $page Ready portion
     * @param list<?int> $basis Generation, input, moment and losses of its publication, and where the next portion starts
     * @param list<list<int|string>> $expected Losses in registration order
     */
    private static function assertLosses(AnalyticsVisitLossPage $page, array $basis, array $expected): void
    {
        self::assertSame('ready', $page->state);
        self::assertSame($basis, [
            $page->publishedGeneration, $page->throughInputId, $page->coveredThroughTs, $page->throughLossId, $page->nextAfterId,
        ]);
        self::assertSame($expected, array_map(static fn (AnalyticsVisitLoss $loss): array => array_values((array)$loss), $page->losses));
    }

    /**
     * @param AnalyticsVisitPublicationReader $reader Reader of the publication
     * @param int $generation Published generation
     * @param int $atTs Right edge
     * @return list<string> Participant group of every state at the edge
     */
    private static function groupsAt(AnalyticsVisitPublicationReader $reader, int $generation, int $atTs): array
    {
        $page = $reader->readSlices(1, $generation, $atTs);
        self::assertSame('ready', $page->state);
        return array_map(static fn (AnalyticsVisitSliceRow $row): string => $row->slice->participantGroup, $page->rows);
    }

    /** @return array<string, list<array<string, mixed>>> Every stored row of every history with its id, the markers left out */
    private static function storedHistories(): array
    {
        $rows = ['snapshot' => Database::sql(
            'SELECT * FROM hilos_analytics_visit_snapshot WHERE browser_session_id IS NOT NULL ORDER BY id', index: self::PEER,
        )->rows()];
        foreach (['record', 'event', 'anchor', 'hold', 'user_trace', 'slice'] as $part) {
            $rows[$part] = Database::sql("SELECT * FROM hilos_analytics_visit_{$part} ORDER BY id", index: self::PEER)->rows();
        }
        self::assertNotSame([], $rows['record']);
        return $rows;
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
        self::assertSame(array_fill(0, 11, null), [
            $answer->publishedGeneration, $answer->throughInputId, $answer->coveredThroughTs, $answer->throughLossId,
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
     * @param bool $byOpening Compare record content in source order when visit numbers change their order
     * @return array<int, array> Session flags and visits with source links, excluding allocated row and visit numbers
     */
    private static function content(AnalyticsVisitPublication $answer, bool $byOpening = false): array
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
            if ($byOpening) {
                usort($visits, static fn (array $a, array $b): int => $a[0]['startedTs'] <=> $b[0]['startedTs']);
            }
            $histories[$sessionId] = [$snapshot->incomplete, $snapshot->undecided, $snapshot->needsLiveness, $snapshot->hasProvisional, $visits];
        }
        return $histories;
    }
}

/**
 * The real journals of the nodes and the one cluster writer, joined by the frames they queue.
 *
 * Every batch, step and arrival has the moment the case gives it, so nothing here waits. Opening a journal
 * and loading a file still read the clock, and no boundary or visit is made of what they read.
 */
final class AnalyticsNodeJournals
{
    private readonly string $root;
    private readonly AnalyticsWriterAgent $writer;

    /** @var array<string, AnalyticsJournalDirectory> Files of each node */
    private array $directories = [];

    /** @var array<string, AnalyticsJournalAgent> Journal agent of each node */
    private array $agents = [];

    /** @param string ...$nodes Nodes the register already lists */
    public function __construct(string ...$nodes)
    {
        $this->root = sys_get_temp_dir() . '/hilos-visit-journals-' . bin2hex(random_bytes(6));
        mkdir($this->root);
        foreach ($nodes as $node) {
            $this->directories[$node] = new AnalyticsJournalDirectory($this->root . '/' . $node, $node);
            $this->agents[$node] = new AnalyticsJournalAgent();
            $this->agents[$node]->openJournal($this->directories[$node], $node, AnalyticsSettingsCatalog::DEFAULT_JOURNAL_MAX_BYTES);
        }
        $this->writer = new AnalyticsWriterAgent();
        $this->writer->onStart();
    }

    /**
     * @param string $node Node that accepts the batch
     * @param int $atMs Moment it accepts it
     * @param list<array<string, mixed>> $records Source facts
     */
    public function append(string $node, int $atMs, array $records): void
    {
        $this->directories[$node]->append(array_map(AnalyticsJournalRecord::encode(...), $records), count($records), $atMs);
    }

    /**
     * Steps the journal of one node, then the writer until no frame is left between it and any journal.
     *
     * @param string $node Node whose journal is due
     * @param int $atMs Moment of every step and arrival
     */
    public function step(string $node, int $atMs): void
    {
        $this->agents[$node]->step($atMs);
        do {
            $this->writer->step($atMs);
            $delivered = false;
            while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
                $frame = $signal->data instanceof AgentSignalData ? $signal->data->data : null;
                $arrive = match (true) {
                    $frame instanceof AnalyticsJournalReadySignalData => fn () => $this->writer->applyReady($frame, $atMs),
                    $frame instanceof AnalyticsJournalPortionSignalData => fn () => $this->writer->applyPortion($frame, $atMs),
                    $frame instanceof AnalyticsJournalProgressSignalData => fn () => $this->writer->applyProgress($frame, $atMs),
                    $frame instanceof AnalyticsJournalReadSignalData, $frame instanceof AnalyticsJournalLoadedSignalData =>
                        fn () => $this->agents[$frame->nodeId]->onSignalAgent($signal->data, 'writer', $signal->signalName->getName()),
                    default => null,
                };
                if ($arrive !== null) {
                    $arrive();
                    $delivered = true;
                }
            }
        } while ($delivered);
    }

    /** Takes the directories away with whatever the case left unread. */
    public function remove(): void
    {
        foreach (array_keys($this->directories) as $node) {
            foreach (array_diff((array)scandir($this->root . '/' . $node), ['.', '..']) as $file) {
                unlink($this->root . '/' . $node . '/' . $file);
            }
            rmdir($this->root . '/' . $node);
        }
        rmdir($this->root);
    }
}
