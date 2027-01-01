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
use Hilos\Core\Analytics\AnalyticsVisitAuthority;
use Hilos\Core\Analytics\AnalyticsVisitBuild;
use Hilos\Core\Analytics\AnalyticsVisitInput;
use Hilos\Core\Analytics\AnalyticsVisitInputBatch;
use Hilos\Core\Analytics\AnalyticsVisitPublication;
use Hilos\Core\Analytics\AnalyticsVisitPublicationReader;
use Hilos\Core\Analytics\AnalyticsVisitPublisher;
use Hilos\Core\Analytics\AnalyticsVisitSlice as VisitSlice;
use Hilos\Core\Analytics\AnalyticsVisitSlicePage;
use Hilos\Core\Analytics\AnalyticsVisitStep;
use Hilos\Core\Analytics\AnalyticsVisitStoredPlan;
use Hilos\Core\Analytics\AnalyticsWindowOrder;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Database\Actions\Collection\AnalyticsVisitUserTracesActions;
use Hilos\Database\Actions\Item\AnalyticsVisitSliceActions;
use Hilos\Database\Actions\Item\AnalyticsVisitSnapshotActions;
use Hilos\Database\Database;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Object\Item\AnalyticsVisitSlice as ObjectAnalyticsVisitSlice;
use Hilos\Database\View\Item\AnalyticsVisitSlice;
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

    /** A legacy zero-input publication with no sessions still needs a switch once. */
    public function testPreparationAlsoPublishesAnEmptyLegacyGeneration(): void
    {
        $writer = self::writer();
        self::complete(AnalyticsVisitPublisher::start($writer));
        $versions = Hilos::$db->analyticsVisitSnapshots;
        self::assertSame(0, $versions->marker(1)->cubeSliceCount);
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL', index: self::PEER);
        $reader = new AnalyticsVisitPublicationReader();
        self::assertSame(0, $reader->read()->visitCount);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $whole = $reader->read();
        self::assertSame([2, 0, null, [], 0, 0], [
            $whole->publishedGeneration, $whole->throughInputId, $whole->coveredThroughTs, $whole->snapshots,
            $whole->visitCount, $versions->marker(2)->cubeSliceCount,
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer), false);
        self::assertSame(2, $reader->read()->publishedGeneration);
    }

    /** The only evidence is the publication. Even an unbounded anchor and a view keep their original shape. */
    public function testPreparationKeepsPublishedEvidenceAndNumbersWithoutRawInput(): void
    {
        $writer = self::writer();
        self::complete(AnalyticsVisitPublisher::start($writer));
        Database::sql('UPDATE hilos_analytics_visit_head SET next_visit_no = 44');
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL');
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (id, browser_session_id, from_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional, cube_slice_count)
            VALUES (11, 1, 1, 0, 0, 0, 0, 1, NULL), (12, 2, 1, 0, 0, 0, 0, 0, NULL), (13, 3, 1, 0, 0, 0, 0, 0, 0)');
        self::seedLegacyHeldVisit();
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET user_trace_count = 2 WHERE id = 14');
        Database::sql('INSERT INTO hilos_analytics_visit_user_trace (snapshot_id, user_id) VALUES (14, 9), (14, 17)');
        Database::sql("INSERT INTO hilos_analytics_visit_record
            (id, snapshot_id, visit_no, participant_kind, user_id, started_ts, last_present_ts, ended_ts,
             end_kind, incomplete, view_count, action_count)
            VALUES (21, 11, 42, 'account', 9, -10, 0, 0, 'identity', 0, 0, 0),
                   (22, 11, 41, 'guest', NULL, 0, 60, 60, 'provisional', 0, 1, 1)");
        Database::sql("INSERT INTO hilos_analytics_visit_event (record_id, position, created_ts, kind, user_id, occurrence)
            VALUES (21, 1, -10, 'sign_in', 9, 0)");
        Database::sql("INSERT INTO hilos_analytics_visit_event (record_id, position, created_ts, kind, page_key, view_no)
            VALUES (22, 1, 2, 'page_open', ?, 0)", [self::PAGE]);
        Database::sql("INSERT INTO hilos_analytics_visit_event (record_id, position, created_ts, kind, action_key, action_name)
            VALUES (22, 2, 10, 'action', ?, 'save')", [self::FIRST]);
        Database::sql('INSERT INTO hilos_analytics_visit_anchor (record_id, connection_id, started_ts, last_present_ts)
            VALUES (21, 7, -10, 0), (22, 7, 0, 20), (22, 8, NULL, NULL), (22, 9, 40, 60)');
        $reader = new AnalyticsVisitPublicationReader();
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $before = $reader->read();
        $readBrowser = static fn (int $sessionId): array => ['browser' => 'Browser ' . $sessionId];
        $cardBefore = $reader->readVisit(41, $readBrowser);
        $heldBefore = $reader->readVisit(43, $readBrowser);
        self::assertSame(['ready', 41, 'unavailable', null, null], [
            $cardBefore->publication->state, $cardBefore->visit?->visitNo, $heldBefore->publication->state,
            $heldBefore->publication->visitCount, $heldBefore->visit,
        ]);
        $marker = $versions->marker(1);
        self::assertSame([41, 42], array_map(static fn ($row) => $row->visitNo, $before->records[1]));
        self::assertSame([0, 20, null, 40, 60], [
            $before->anchors[22][0]->startedTs, $before->anchors[22][0]->lastPresentTs, $before->anchors[22][1]->startedTs,
            $before->anchors[22][2]->startedTs, $before->anchors[22][2]->lastPresentTs,
        ]);
        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertSame([1], $versions->stagedSessions(2, 0));
        $old = $reader->read();
        self::assertSame(['ready', 1, 11, 2, null, [41, 42], $marker->id], [
            $old->state, $old->publishedGeneration, $old->snapshots[1]->id, $old->snapshots[1]->untilGeneration,
            $old->snapshots[1]->cubeSliceCount, array_map(static fn ($row) => $row->visitNo, $old->records[1]),
            $versions->marker(1)->id,
        ]);
        self::assertNull($versions->marker(2));
        self::assertNull($versions->marker(1)->cubeSliceCount);
        self::assertSame([], self::sliceRows(11));
        self::assertTraceSet($old->snapshots[4], [9, 17]);
        self::complete($pass);
        $whole = $reader->read();
        self::assertSame(['ready', 1, 2, 0, null, 0, 44, true], [
            $whole->state, $whole->attempt, $whole->publishedGeneration, $whole->throughInputId, $whole->coveredThroughTs,
            $versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1])->cubeSliceCount,
            Hilos::$db->analyticsVisitHeads[1]->nextVisitNo, $whole->undecided,
        ]);
        self::assertSame([1, 2, 3, 4], array_keys($whole->snapshots));
        self::assertSame([2, 2, 1, 2], array_map(static fn ($row) => $row->fromGeneration, array_values($whole->snapshots)));
        self::assertSame(13, $whole->snapshots[3]->id);
        self::assertSame([], $whole->records[2]);
        self::assertSame([], self::sliceRows($whole->snapshots[2]->id));
        $id = $whole->snapshots[1]->id;
        self::assertNotSame(11, $id);
        self::assertSame([41, 42], array_map(static fn ($row) => $row->visitNo, $whole->records[1]));
        foreach ($whole->records[1] as $i => $record) {
            $original = $before->records[1][$i];
            self::assertSame($id, $record->snapshotId);
            self::assertSame(array_slice($original->toArray(), 2), array_slice($record->toArray(), 2));
            foreach (['events', 'anchors'] as $children) {
                self::assertCount(count($before->{$children}[$original->id]), $whole->{$children}[$record->id]);
                foreach ($whole->{$children}[$record->id] as $j => $child) {
                    self::assertSame($record->id, $child->recordId);
                    self::assertSame(array_slice($before->{$children}[$original->id][$j]->toArray(), 2), array_slice($child->toArray(), 2));
                }
            }
        }
        self::assertSame([
            [$id, 1, -10, -10, 0, 'signed_in', 'open', null, null, null, false],
            [$id, 1, -10, 0, null, 'signed_in', 'closed', 0, null, null, false],
            [$id, 2, 0, 0, 10, 'unknown', 'open', null, null, null, false],
            [$id, 2, 0, 10, 20, 'guest', 'open', null, null, null, false],
            [$id, 2, 0, 20, 40, 'guest', 'uncertain', null, 20, null, true],
            [$id, 2, 0, 40, 60, 'guest', 'open', null, null, null, false],
            [$id, 2, 0, 60, null, 'guest', 'closed', 60, null, null, false],
        ], self::sliceRows($id));
        self::assertTraceSet($whole->snapshots[4], [9, 17]);
        $held = $whole->snapshots[4]->id;
        $expectedSlices = self::legacyHeldSliceRows($held);
        $slices = self::sliceRows($held);
        self::assertSame($expectedSlices, $slices);
        foreach ([80 => 0, 89 => 0, 90 => 1, 95 => 1, 100 => 2, 103 => 2, 104 => 2, 105 => 2, 109 => 2, 110 => 3, 115 => 4] as $at => $index) {
            self::assertSame([$expectedSlices[$index]], array_values(array_filter(
                $slices, static fn (array $row): bool => $row[3] <= $at && ($row[4] === null || $at < $row[4]),
            )), 'Cutoff ' . $at);
        }
        self::assertSame([7, 0, 0, 5], array_map(static fn ($row) => $row->cubeSliceCount, array_values($whole->snapshots)));
        self::assertSame([], $whole->records[4]);
        $card = $reader->readVisit(41, $readBrowser);
        $heldCard = $reader->readVisit(43, $readBrowser);
        self::assertEquals($cardBefore->visit, $card->visit);
        self::assertSame(['ready', 2, 'unavailable', null, null, null], [
            $card->publication->state, $card->publication->publishedGeneration, $heldCard->publication->state,
            $heldCard->publication->publishedGeneration, $heldCard->publication->visitCount, $heldCard->visit,
        ]);
        $holds = iterator_to_array(Hilos::$db->analyticsVisitHolds->forSnapshot($held), false);
        self::assertSame([
            [12, 103, 105], [13, 80, 90], [14, 104, 110], [15, 100, 103],
            [16, 100, 101], [17, 105, 106], [18, 103, 105], [19, 115, 115], [20, 105, 105],
        ], array_map(static fn ($hold): array => [$hold->connectionId, $hold->startedTs, $hold->lastPresentTs], $holds));
        foreach ($holds as $hold) {
            self::assertSame([$held, 43, 'guest', null, null, null], [
                $hold->snapshotId, $hold->visitNo, $hold->participantKind, $hold->userId, $hold->subjectUserId, $hold->sourceKey,
            ]);
        }
        self::complete(AnalyticsVisitPublisher::start($writer), false);
        self::assertSame($id, $reader->read()->snapshots[1]->id);

        // The original sources are gone. A new session mark cannot erase their closed contributions.
        Database::sql("INSERT INTO hilos_analytics_browser_session (id, session_token, first_seen_ts, last_seen_ts) VALUES (1, 'one', 90000, 90010)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (1, 'new', 'west', 90000, 90010)");
        Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES ('session', 1)");
        $past = self::sliceRows($id);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $later = $reader->read();
        $next = $later->snapshots[1];
        self::assertSame([4, 9, 44, 90000], [
            $next->fromGeneration, $next->cubeSliceCount, $later->records[1][0]->visitNo, $later->records[1][0]->startedTs,
        ]);
        foreach ($past as &$row) {
            $row[0] = $next->id;
        }
        unset($row);
        self::assertSame([
            ...$past,
            [$next->id, 3, 90000, 90000, 90010, 'unknown', 'open', null, null, null, false],
            [$next->id, 3, 90000, 90010, null, 'unknown', 'closed', 90010, null, null, false],
        ], self::sliceRows($next->id));
    }

    /**
     * The same anchors give the same early state whether or not a later action is published.
     *
     * @param string $participant Final participant in the old record
     * @param ?int $proofAt Source moment of the action, when retained
     * @param string $lateGroup Expected group at the later cutoff
     * @param bool $incomplete Expected flag on the proven open interval
     */
    #[TestWith(['guest', 60_000, 'guest', false])]
    #[TestWith(['unknown', null, 'unknown', false])]
    #[TestWith(['guest', null, 'unknown', true])]
    public function testPreparationDatesTheFirstParticipantProof(
        string $participant,
        ?int $proofAt,
        string $lateGroup,
        bool $incomplete,
    ): void {
        $writer = self::writer();
        self::complete(AnalyticsVisitPublisher::start($writer));
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL');
        Database::sql('UPDATE hilos_analytics_visit_head SET next_visit_no = 42');
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (id, browser_session_id, from_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional)
            VALUES (11, 1, 1, 0, 0, 0, 0, 0)');
        Database::sql("INSERT INTO hilos_analytics_visit_record
            (id, snapshot_id, visit_no, participant_kind, started_ts, last_present_ts, end_kind, incomplete, view_count, action_count)
            VALUES (21, 11, 41, ?, -60000, 61000, 'live', 0, 1, ?)", [$participant, (int)($proofAt !== null)]);
        Database::sql("INSERT INTO hilos_analytics_visit_event (record_id, position, created_ts, kind, page_key, view_no)
            VALUES (21, 1, -50000, 'page_open', ?, 0)", [self::PAGE]);
        if ($proofAt !== null) {
            Database::sql("INSERT INTO hilos_analytics_visit_event (record_id, position, created_ts, kind, action_key, action_name)
                VALUES (21, 2, ?, 'action', ?, 'save')", [$proofAt, self::FIRST]);
        }
        Database::sql('INSERT INTO hilos_analytics_visit_anchor (record_id, connection_id, started_ts, last_present_ts)
            VALUES (21, 7, -60000, 61000)');

        $reader = new AnalyticsVisitPublicationReader();
        $before = $reader->read();
        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        $visible = $reader->read();
        self::assertSame(['ready', 1, 11], [$visible->state, $visible->publishedGeneration, $visible->snapshots[1]->id]);
        self::assertSame('unavailable', $reader->readSlices(1, 1, -1)->state);
        self::complete($pass);
        $prepared = $reader->read();
        self::assertSame([2, 0, null, 1, 42], [
            $prepared->publishedGeneration, $prepared->throughInputId, $prepared->coveredThroughTs,
            $prepared->visitCount, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo,
        ]);
        $record = $prepared->records[1][0];
        $old = $before->records[1][0];
        self::assertSame(array_slice($old->toArray(), 2), array_slice($record->toArray(), 2));
        $fields = static fn (array $rows): array => array_map(static fn ($row): array => array_slice($row->toArray(), 2), $rows);
        foreach (['events', 'anchors'] as $children) {
            self::assertSame($fields($before->{$children}[$old->id]), $fields($prepared->{$children}[$record->id]));
        }
        self::assertSame($proofAt === null ? 1 : 2, $prepared->snapshots[1]->cubeSliceCount);
        $read = static function (int $at) use ($reader, $prepared): array {
            $page = $reader->readSlices(1, 2, $at);
            self::assertSame(['ready', 1, 2, 0, null, null], [
                $page->state, $page->attempt, $page->publishedGeneration, $page->throughInputId, $page->coveredThroughTs, $page->next,
            ]);
            self::assertCount(1, $page->rows);
            self::assertSame($prepared->snapshots[1]->id, $page->rows[0]->snapshotId);
            return (array)$page->rows[0]->slice;
        };
        $early = $read(-1);
        $atProof = $read(60_000);
        self::complete(AnalyticsVisitPublisher::start(self::writer(2)), false);
        self::assertSame([$early, $atProof], [$read(-1), $read(60_000)]);

        self::assertSame((array)new VisitSlice(1, -60_000, -60_000, null, 'unknown', 'open', null, null, null, $incomplete), $early);
        self::assertSame(
            (array)new VisitSlice(1, -60_000, $proofAt ?? -60_000, null, $lateGroup, 'open', null, null, null, $incomplete),
            $atProof,
        );
    }

    /** @param bool $prepareFirst Whether the predecessor already stores both sets */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testIndependentInputKeepsDisputedIntervalsInTheReplacement(bool $prepareFirst): void
    {
        $writer = self::writer();
        self::complete(AnalyticsVisitPublisher::start($writer));
        Database::sql('UPDATE hilos_analytics_visit_head SET next_visit_no = 44');
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL');
        self::seedLegacyHeldVisit();
        if ($prepareFirst) {
            self::complete(AnalyticsVisitPublisher::start($writer));
        } else {
            Database::sql('UPDATE hilos_analytics_visit_snapshot SET user_trace_count = NULL WHERE browser_session_id = 4');
        }

        $reader = new AnalyticsVisitPublicationReader();
        $old = $reader->read();
        $oldVersion = $old->snapshots[4];
        self::assertSame($prepareFirst ? 2 : 1, $old->publishedGeneration);
        self::assertSame($prepareFirst ? 5 : null, $oldVersion->cubeSliceCount);
        self::assertSame($prepareFirst ? 0 : null, $oldVersion->userTraceCount);
        $before = $prepareFirst ? self::legacyHeldSliceRows($oldVersion->id) : [];
        self::assertSame($before, self::sliceRows($oldVersion->id));

        Database::sql("INSERT INTO hilos_analytics_browser_session (id, session_token, first_seen_ts, last_seen_ts)
            VALUES (4, 'four', 90000, 90010)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (4, 'late', 'west', 90000, 90010)");
        Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES ('session', 4)");

        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $nextGeneration = $old->publishedGeneration + 1;
        self::assertSame($nextGeneration, $versions->forSession(4, $nextGeneration)?->fromGeneration);
        self::assertSame([4], $versions->stagedSessions($nextGeneration, 0));
        $during = $reader->read();
        self::assertSame([$old->publishedGeneration, $oldVersion->id, $oldVersion->cubeSliceCount, []], [
            $during->publishedGeneration, $during->snapshots[4]->id, $during->snapshots[4]->cubeSliceCount, $during->records[4],
        ]);
        self::assertSame($before, self::sliceRows($oldVersion->id));
        self::assertNull($versions->marker($nextGeneration));
        $readBrowser = static fn (int $sessionId): array => ['browser' => 'Browser ' . $sessionId];
        $held = $reader->readVisit(43, $readBrowser);
        $events = $reader->readVisitEvents(43, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 10, null, $readBrowser);
        self::assertSame(['unavailable', null, 'unavailable', null, []], [
            $held->publication->state, $held->visit, $events->publication->state, $events->total, $events->events,
        ]);

        self::complete($pass);
        $whole = $reader->read();
        $version = $whole->snapshots[4];
        self::assertSame($nextGeneration, $whole->publishedGeneration);
        self::assertSame(0, $versions->marker($nextGeneration)->cubeSliceCount);
        self::assertNull($versions->forSession(4, $old->publishedGeneration));
        self::assertSame([], self::sliceRows($oldVersion->id));
        $rows = self::sliceRows($version->id);
        $disputed = self::legacyHeldSliceRows($version->id);
        self::assertSame([
            ...$disputed,
            [$version->id, 2, 90000, 90000, 90010, 'unknown', 'open', null, null, null, false],
            [$version->id, 2, 90000, 90010, null, 'unknown', 'closed', 90010, null, null, false],
        ], $rows);
        self::assertSame(7, $version->cubeSliceCount);
        self::assertSame([$disputed[1]], array_values(array_filter(
            $rows, static fn (array $row): bool => $row[3] <= 95 && ($row[4] === null || 95 < $row[4]),
        )));
        self::assertSame([44], array_map(static fn ($row) => $row->visitNo, $whole->records[4]));
        $visit = $reader->readVisit(44, $readBrowser);
        self::assertSame(['ready', 90000, 90010], [$visit->publication->state, $visit->visit?->startedTs, $visit->visit?->endedTs]);
        $retired = $reader->readVisit(43, $readBrowser);
        $events = $reader->readVisitEvents(43, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 10, null, $readBrowser);
        self::assertSame(['ready', 0, null, 'ready', 0, null, []], [
            $retired->publication->state, $retired->publication->visitCount, $retired->visit,
            $events->publication->state, $events->publication->visitCount, $events->total, $events->events,
        ]);

        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (4, 'early', 'west', 80, 85)");
        Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES ('session', 4)");
        $replacement = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $replacement->step());
        self::assertSame($version->id, $reader->read()->snapshots[4]->id);
        $staged = $versions->forSession(4, $replacement->buildGeneration);
        $expected = [
            ...self::legacyHeldSliceRows($staged->id),
            [$staged->id, 2, 80, 80, 85, 'unknown', 'open', null, null, null, false],
            [$staged->id, 2, 80, 85, null, 'unknown', 'closed', 85, null, null, false],
            [$staged->id, 3, 90000, 90000, 90010, 'unknown', 'open', null, null, null, false],
            [$staged->id, 3, 90000, 90010, null, 'unknown', 'closed', 90010, null, null, false],
        ];
        self::assertSame([9, $expected], [$staged->cubeSliceCount, self::sliceRows($staged->id)]);
        self::assertSame(AnalyticsVisitStep::Published, $replacement->step());
        self::assertSame($staged->id, $reader->read()->snapshots[4]->id);
        self::complete($replacement, false);
        self::assertSame([], self::sliceRows($version->id));
        self::assertSame([44, 45], array_map(static fn ($row) => $row->visitNo, $reader->read()->records[4]));
        self::complete(AnalyticsVisitPublisher::start($writer), false);
        self::assertSame($expected, self::sliceRows($reader->read()->snapshots[4]->id));
    }

    /**
     * @param bool $losePrefix Whether the competing history has only its terminal observation
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testMovingAHoldKeepsBothUnattributedTailsOfTheSameOpening(bool $losePrefix): void
    {
        $writer = self::writer();
        self::complete(AnalyticsVisitPublisher::start($writer));
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL');
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (id, browser_session_id, from_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional, user_trace_count)
            VALUES (14, 4, 1, 0, 1, 1, 0, 0, 0)');
        Database::sql("INSERT INTO hilos_analytics_visit_hold (snapshot_id, visit_no, participant_kind, connection_id, started_ts, last_present_ts)
            VALUES (14, 1, 'guest', 19, 80, 90)");
        Database::sql('UPDATE hilos_analytics_visit_head SET next_visit_no = 2');
        self::complete(AnalyticsVisitPublisher::start($writer));

        $reader = new AnalyticsVisitPublicationReader();
        $before = $reader->read()->snapshots[4];
        Database::sql('UPDATE hilos_analytics_visit_slice SET ended_by_ts = 92 WHERE snapshot_id = ? AND valid_from_ts = 90', [$before->id]);
        Database::sql("INSERT INTO hilos_analytics_visit_slice
            (snapshot_id, visit_seq, started_ts, valid_from_ts, valid_until_ts, participant_group, end_kind, last_present_ts, incomplete)
            VALUES (?, 2, 80, 80, 90, 'unknown', 'undecided', NULL, 1), (?, 2, 80, 90, NULL, 'unknown', 'undecided', 90, 1)",
            [$before->id, $before->id]);
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = 4 WHERE id = ?', [$before->id]);
        $expected = [
            [$before->id, 1, 80, 80, 90, 'unknown', 'undecided', null, null, null, true],
            [$before->id, 1, 80, 90, null, 'unknown', 'undecided', null, 90, 92, true],
            [$before->id, 2, 80, 80, 90, 'unknown', 'undecided', null, null, null, true],
            [$before->id, 2, 80, 90, null, 'unknown', 'undecided', null, 90, null, true],
        ];
        if ($losePrefix) {
            Database::sql('DELETE FROM hilos_analytics_visit_slice WHERE snapshot_id = ? AND visit_seq = 1 AND valid_from_ts = 80', [$before->id]);
            array_shift($expected);
        }
        self::assertSame($expected, self::sliceRows($before->id));
        Database::sql("INSERT INTO hilos_analytics_browser_session (id, session_token, first_seen_ts, last_seen_ts)
            VALUES (4, 'four', 80, 90), (5, 'five', 80, 90)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (id, browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (19, 5, 'moved', 'west', 80, 90)");
        Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id, target_session_id) VALUES (?, 4, 5)',
            [AnalyticsVisitInputBatch::MOVE]);

        $pass = AnalyticsVisitPublisher::start($writer, 70_000);
        $versions = Hilos::$db->analyticsVisitSnapshots;
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        $published = $versions->forSession(4, $before->fromGeneration);
        self::assertSame([$before->fromGeneration, $before->id, 4], [
            Hilos::$db->analyticsVisitHeads[1]->publishedGeneration, $published?->id, $published?->cubeSliceCount,
        ]);
        self::assertSame($expected, self::sliceRows($before->id));
        self::assertNull($versions->marker($pass->buildGeneration));
        $staged = $versions->forSession(4, $pass->buildGeneration);
        $expected = $losePrefix ? [
            [$staged->id, 1, 80, 80, 90, 'unknown', 'undecided', null, null, null, true],
            [$staged->id, 1, 80, 90, null, 'unknown', 'undecided', null, 90, null, true],
            [$staged->id, 2, 80, 90, null, 'unknown', 'undecided', null, 90, 92, true],
        ] : self::rowsAtSnapshot($expected, $staged->id);
        self::assertSame([count($expected), $expected], [$staged->cubeSliceCount, self::sliceRows($staged->id)]);
        $ends = array_column(self::rowsAtTime(self::sliceRows($staged->id), 90), 9);
        self::assertSame($losePrefix ? [null, 92] : [92, null], $ends);
        $target = $versions->forSession(5, $pass->buildGeneration);
        $targetRows = [
            [$target->id, 1, 80, 80, 90, 'unknown', 'open', null, null, null, false],
            [$target->id, 1, 80, 90, null, 'unknown', 'closed', 90, null, null, false],
        ];
        self::assertSame([2, $targetRows], [$target->cubeSliceCount, self::sliceRows($target->id)]);
        self::assertSame(AnalyticsVisitStep::Published, $pass->step());
        $whole = $reader->read();
        self::assertSame([70_000, 0, $staged->id], [
            $whole->coveredThroughTs, $versions->marker($whole->publishedGeneration)?->cubeSliceCount, $whole->snapshots[4]->id,
        ]);
        self::assertSame($expected, self::sliceRows($whole->snapshots[4]->id));
        self::assertSame($targetRows, self::sliceRows($whole->snapshots[5]->id));
        self::assertSame([[1, 0, 80, 90, 'closed', []]], $this->visits(5));
        self::complete($pass, false);
        self::assertSame([], self::sliceRows($before->id));
        self::assertSame($expected, self::sliceRows($staged->id));
        Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES ('session', 4)");
        self::complete(AnalyticsVisitPublisher::start($writer, 70_000));
        $repeat = $reader->read()->snapshots[4];
        self::assertSame([count($expected), self::rowsAtSnapshot($expected, $repeat->id)], [$repeat->cubeSliceCount, self::sliceRows($repeat->id)]);
    }

    /** Two related clips replace their own windows within one previously continuous dispute. */
    public function testRelatedClipsLeaveTheEarlierMiddleAndLaterPresence(): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        self::complete(AnalyticsVisitPublisher::start($writer));
        Database::sql('UPDATE hilos_analytics_visit_head SET next_visit_no = 44');
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL');
        self::seedLegacyHeldVisit();
        Database::sql('DELETE FROM hilos_analytics_visit_hold WHERE snapshot_id = 14');
        Database::sql("INSERT INTO hilos_analytics_visit_hold (snapshot_id, visit_no, participant_kind, connection_id, started_ts, last_present_ts)
            VALUES (14, 43, 'guest', 19, 80, 110), (14, 43, 'guest', 20, 110, 140)");
        self::complete(AnalyticsVisitPublisher::start($writer, 70_000));
        $source = $reader->read()->snapshots[4];
        self::assertSame([2, [
            [$source->id, 1, 80, 80, 140, 'unknown', 'undecided', null, null, null, true],
            [$source->id, 1, 80, 140, null, 'unknown', 'undecided', null, 140, null, true],
        ]], [$source->cubeSliceCount, self::sliceRows($source->id)]);
        $previous = $reader->read();
        foreach ([null, 94, 95] as $from) {
            $page = $reader->readSlices(1, $previous->publishedGeneration, 110, fromTs: $from);
            self::assertSame([1, $previous->publishedGeneration, 0, 70_000], self::slicePageCoordinates($page));
            self::assertSame([[$source->id, 1, 80, 80, null, 'unknown', 'undecided', null, null, null, true]], self::readSliceRows($page));
        }

        Database::sql("INSERT INTO hilos_analytics_browser_session (id, session_token, first_seen_ts, last_seen_ts)
            VALUES (4, 'four', 80, 140), (5, 'five', 90, 100), (6, 'six', 120, 130)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (id, browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (19, 5, 'inside-first', 'west', 90, 100), (20, 6, 'inside-second', 'west', 120, 130)");
        Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id, target_session_id)
            VALUES ('move', 4, 5), ('move', 4, 6)");
        $pass = AnalyticsVisitPublisher::start($writer, 70_000);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        $versions = Hilos::$db->analyticsVisitSnapshots;
        self::assertNull($versions->marker($pass->buildGeneration));
        self::assertSame($source->id, $versions->forSession(4, $source->fromGeneration)?->id);
        $staged = $versions->forSession(4, $pass->buildGeneration);
        $expected = [
            [$staged->id, 1, 80, 80, 90, 'unknown', 'undecided', null, null, null, true],
            [$staged->id, 1, 80, 100, 120, 'unknown', 'undecided', null, null, null, true],
            [$staged->id, 1, 80, 130, 140, 'unknown', 'undecided', null, null, null, true],
            [$staged->id, 1, 80, 140, null, 'unknown', 'undecided', null, 140, null, true],
        ];
        self::assertSame([4, $expected], [$staged->cubeSliceCount, self::sliceRows($staged->id)]);
        foreach ([5 => [90, 100], 6 => [120, 130]] as $session => [$from, $to]) {
            $destination = $versions->forSession($session, $pass->buildGeneration);
            self::assertSame([2, [
                [$destination->id, 1, $from, $from, $to, 'unknown', 'open', null, null, null, false],
                [$destination->id, 1, $from, $to, null, 'unknown', 'closed', $to, null, null, false],
            ]], [$destination->cubeSliceCount, self::sliceRows($destination->id)]);
        }
        $p = $pass->buildGeneration;
        do {
            $step = $pass->step();
        } while ($step === AnalyticsVisitStep::More);
        self::assertSame(AnalyticsVisitStep::Published, $step);
        $destination = $versions->forSession(5, $p);
        self::assertNotNull($destination);
        $input = $staged->observedInputId;
        self::assertGreaterThan($previous->throughInputId, $input);
        self::assertNotEmpty(self::sliceRows($source->id));
        self::assertRelatedClipReads($reader, $p, $input, $staged->id, $destination->id);
        self::complete($pass, false);
        self::assertSame([], self::sliceRows($source->id));
        self::assertRelatedClipReads($reader, $p, $input, $staged->id, $destination->id);
        foreach ([null, 94, 95] as $from) {
            $page = $reader->readSlices(1, $previous->publishedGeneration, 110, fromTs: $from);
            self::assertSame(['unavailable', null, []], [$page->state, $page->next, $page->rows]);
        }
        $published = $reader->read();
        self::assertSame([44, 45], [$published->records[5][0]->visitNo, $published->records[6][0]->visitNo]);
        self::complete(AnalyticsVisitPublisher::start($writer, 70_000), false);
        self::assertSame($expected, self::sliceRows($reader->read()->snapshots[4]->id));
        Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id)
            VALUES ('session', 4), ('session', 5), ('session', 6)");
        self::complete(AnalyticsVisitPublisher::start($writer, 70_000));
        $repeat = $reader->read()->snapshots[4];
        self::assertNotSame($staged->id, $repeat->id);
        self::assertSame([4, self::rowsAtSnapshot($expected, $repeat->id)], [$repeat->cubeSliceCount, self::sliceRows($repeat->id)]);
    }

    /** Equal openings leave distinct bounds intact. Identical unattributed observations have one representation. */
    public function testUnattributedDisputesUseTheirFullContent(): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        self::complete(AnalyticsVisitPublisher::start($writer));
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL');
        self::seedLegacyHeldVisit();
        self::complete(AnalyticsVisitPublisher::start($writer));
        $prior = $reader->read()->snapshots[4];
        Database::sql('DELETE FROM hilos_analytics_visit_hold WHERE snapshot_id = ?', [$prior->id]);
        Database::sql("INSERT INTO hilos_analytics_visit_slice
            (snapshot_id, visit_seq, started_ts, valid_from_ts, valid_until_ts, participant_group, end_kind, last_present_ts, ended_by_ts, incomplete)
            VALUES (?, 2, 80, 80, 90, 'unknown', 'undecided', NULL, NULL, 1),
                   (?, 2, 80, 90, NULL, 'unknown', 'undecided', 90, 92, 1),
                   (?, 3, 80, 80, 90, 'unknown', 'undecided', NULL, NULL, 1),
                   (?, 3, 80, 90, NULL, 'unknown', 'undecided', 90, 94, 1),
                   (?, 4, 80, 80, 90, 'unknown', 'undecided', NULL, NULL, 1),
                   (?, 4, 80, 90, NULL, 'unknown', 'undecided', 90, 94, 1)",
            array_fill(0, 6, $prior->id));
        Database::sql(
            'UPDATE hilos_analytics_visit_snapshot SET undecided = 0, user_trace_count = NULL, cube_slice_count = 11 WHERE id = ?',
            [$prior->id],
        );
        Database::sql("INSERT INTO hilos_analytics_browser_session (id, session_token, first_seen_ts, last_seen_ts)
            VALUES (4, 'four', 80, 85)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (4, 'early', 'west', 80, 85)");
        Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES ('session', 4)");
        self::assertCount(11, self::sliceRows($prior->id));
        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertSame($prior->id, $reader->read()->snapshots[4]->id);
        $staged = Hilos::$db->analyticsVisitSnapshots->forSession(4, $pass->buildGeneration);
        $expected = [
            ...self::legacyHeldSliceRows($staged->id),
            [$staged->id, 2, 80, 80, 90, 'unknown', 'undecided', null, null, null, true],
            [$staged->id, 2, 80, 90, null, 'unknown', 'undecided', null, 90, 92, true],
            [$staged->id, 3, 80, 80, 90, 'unknown', 'undecided', null, null, null, true],
            [$staged->id, 3, 80, 90, null, 'unknown', 'undecided', null, 90, 94, true],
            [$staged->id, 4, 80, 80, 85, 'unknown', 'open', null, null, null, false],
            [$staged->id, 4, 80, 85, null, 'unknown', 'closed', 85, null, null, false],
        ];
        self::assertSame([11, $expected], [$staged->cubeSliceCount, self::sliceRows($staged->id)]);
        self::complete($pass);
        self::assertSame([], self::sliceRows($prior->id));
        Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES ('session', 4)");
        self::complete(AnalyticsVisitPublisher::start($writer));
        $repeat = $reader->read()->snapshots[4];
        self::assertNotSame($staged->id, $repeat->id);
        self::assertSame([11, self::rowsAtSnapshot($expected, $repeat->id)], [$repeat->cubeSliceCount, self::sliceRows($repeat->id)]);
    }

    /**
     * @param bool $prepareFirst Whether the moved witness already has stored intervals
     * @param bool $independent Whether the next visit has a different source connection
     */
    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([true, true])]
    public function testMovedOpeningReplacesDisputedEvidenceAtItsSourceTime(bool $prepareFirst, bool $independent = false): void
    {
        $writer = self::writer();
        self::complete(AnalyticsVisitPublisher::start($writer));
        Database::sql('UPDATE hilos_analytics_visit_head SET next_visit_no = 44');
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL');
        self::seedLegacyHeldVisit();
        if ($prepareFirst) {
            self::complete(AnalyticsVisitPublisher::start($writer));
        }

        // The connection that supplied the point at 115 moves and now has a proven close.
        Database::sql("INSERT INTO hilos_analytics_browser_session (id, session_token, first_seen_ts, last_seen_ts)
            VALUES (4, 'four', 115, 115), (5, 'five', 115, 125)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (id, browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (19, 5, 'moved', 'west', 115, 125)");
        Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id, target_session_id) VALUES (?, 4, 5)',
            [AnalyticsVisitInputBatch::MOVE]);
        self::complete(AnalyticsVisitPublisher::start($writer));

        $reader = new AnalyticsVisitPublicationReader();
        $whole = $reader->read();
        $moved = $whole->snapshots[5];
        self::assertSame([0, [], []], [$whole->snapshots[4]->cubeSliceCount, $whole->records[4], self::sliceRows($whole->snapshots[4]->id)]);
        self::assertSame([44], array_map(static fn ($row) => $row->visitNo, $whole->records[5]));
        self::assertSame(6, $moved->cubeSliceCount);
        self::assertSame([
            ...array_slice(self::legacyHeldSliceRows($moved->id), 0, 4),
            [$moved->id, 1, 115, 115, 125, 'unknown', 'open', null, null, null, false],
            [$moved->id, 1, 115, 125, null, 'unknown', 'closed', 125, null, null, false],
        ], self::sliceRows($moved->id));

        if ($independent) {
            $this->checkIndependentOpeningKeepsDisputedPrefix($writer, $moved);
            return;
        }

        Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES ('session', 5)");
        self::complete(AnalyticsVisitPublisher::start($writer));
        $repeated = $reader->read();
        $version = $repeated->snapshots[5];
        self::assertSame([6, [44]], [$version->cubeSliceCount, array_map(static fn ($row) => $row->visitNo, $repeated->records[5])]);
        self::assertSame([
            ...array_slice(self::legacyHeldSliceRows($version->id), 0, 4),
            [$version->id, 1, 115, 115, 125, 'unknown', 'open', null, null, null, false],
            [$version->id, 1, 115, 125, null, 'unknown', 'closed', 125, null, null, false],
        ], self::sliceRows($version->id));

        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (5, 'earlier', 'west', 112, 120)");
        Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES ('session', 5)");
        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertSame($version->id, $reader->read()->snapshots[5]->id);
        $staged = Hilos::$db->analyticsVisitSnapshots->forSession(5, $pass->buildGeneration);
        $expected = [
            ...array_slice(self::legacyHeldSliceRows($staged->id), 0, 4),
            [$staged->id, 2, 112, 112, 125, 'unknown', 'open', null, null, null, false],
            [$staged->id, 2, 112, 125, null, 'unknown', 'closed', 125, null, null, false],
        ];
        self::assertSame([6, $expected], [$staged->cubeSliceCount, self::sliceRows($staged->id)]);
        self::assertSame([$expected[3], $expected[4]], self::rowsAtTime(self::sliceRows($staged->id), 112));
        self::assertSame([$expected[4]], self::rowsAtTime(self::sliceRows($staged->id), 115));
        self::assertSame(AnalyticsVisitStep::Published, $pass->step());
        self::assertSame($staged->id, $reader->read()->snapshots[5]->id);
        self::complete($pass, false);
        self::assertSame([], self::sliceRows($version->id));
        $readBrowser = static fn (int $sessionId): array => ['browser' => 'Browser ' . $sessionId];
        $card = $reader->readVisit(44, $readBrowser);
        $events = $reader->readVisitEvents(44, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 10, null, $readBrowser);
        self::assertSame([112, 125, 'ready', 0, true, []], [
            $card->visit?->startedTs, $card->visit?->endedTs, $events->publication->state,
            $events->total?->totalCount, $events->total?->totalExact, $events->events,
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer), false);
        self::assertSame($expected, self::sliceRows($reader->read()->snapshots[5]->id));
    }

    /**
     * @param bool $prepareFirst Whether the predecessor already stores its disputed intervals
     * @param bool $moveLast Whether a second part consumes the isolated point while the interior point moves
     * @param bool $differentProjection Whether the opening's only stored candidate differs from the held observation
     * @param bool $losePrefix Whether the only stored support lost its first presence interval
     */
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    #[TestWith([true, true, true])]
    #[TestWith([true, true, false, true])]
    public function testMovingAnInteriorWitnessKeepsIndependentPresenceAndGaps(
        bool $prepareFirst,
        bool $moveLast,
        bool $differentProjection = false,
        bool $losePrefix = false,
    ): void {
        $writer = self::writer();
        self::complete(AnalyticsVisitPublisher::start($writer));
        Database::sql('UPDATE hilos_analytics_visit_head SET next_visit_no = 44');
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL');
        self::seedLegacyHeldVisit();
        if ($prepareFirst) {
            self::complete(AnalyticsVisitPublisher::start($writer));
        }
        $reader = new AnalyticsVisitPublicationReader();
        $before = $reader->read()->snapshots[4];
        $oldRows = $prepareFirst ? self::legacyHeldSliceRows($before->id) : [];
        if ($differentProjection) {
            Database::sql('UPDATE hilos_analytics_visit_slice SET ended_by_ts = 99 WHERE snapshot_id = ? AND valid_from_ts = 90', [$before->id]);
            $oldRows[1][9] = 99;
        }
        if ($losePrefix) {
            Database::sql('DELETE FROM hilos_analytics_visit_slice WHERE snapshot_id = ? AND valid_from_ts = 80', [$before->id]);
            array_shift($oldRows);
        }
        self::assertSame($oldRows, self::sliceRows($before->id));
        Database::sql("INSERT INTO hilos_analytics_browser_session (id, session_token, first_seen_ts, last_seen_ts)
            VALUES (4, 'four', 80, 115), (5, 'five', 102, 106)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (id, browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (20, 5, 'inside', 'west', 105, 106)");
        Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id, target_session_id) VALUES (?, 4, 5)',
            [AnalyticsVisitInputBatch::MOVE]);
        if ($moveLast) {
            Database::sql("INSERT INTO hilos_analytics_browser_session (id, session_token, first_seen_ts, last_seen_ts)
                VALUES (6, 'six', 115, 125)");
            Database::sql("INSERT INTO hilos_analytics_ws_connection (id, browser_session_id, accept_key, node_id, opened_ts, closed_ts)
                VALUES (19, 6, 'last', 'west', 115, 125), (21, 5, 'opening', 'west', 102, 106)");
            Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id, target_session_id) VALUES (?, 4, 6)',
                [AnalyticsVisitInputBatch::MOVE]);
        }
        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        $versions = Hilos::$db->analyticsVisitSnapshots;
        self::assertSame($before->id, $versions->forSession(4, $before->fromGeneration)?->id);
        self::assertNull($versions->marker($pass->buildGeneration));
        $origin = $versions->forSession(4, $pass->buildGeneration);
        $inside = $versions->forSession(5, $pass->buildGeneration);
        $expected = self::legacyHeldSliceRows($origin->id);
        if ($differentProjection) {
            $expected[1][9] = 99;
        } elseif ($moveLast) {
            array_pop($expected);
        }
        self::assertSame([count($expected), $expected], [$origin->cubeSliceCount, self::sliceRows($origin->id)]);
        self::assertSame([$expected[1]], self::rowsAtTime(self::sliceRows($origin->id), 95));
        self::assertSame([$expected[2]], self::rowsAtTime(self::sliceRows($origin->id), 107));
        self::assertSame($moveLast && !$differentProjection ? [] : [$expected[4]], self::rowsAtTime(self::sliceRows($origin->id), 115));
        $from = $moveLast ? 102 : 105;
        self::assertSame([2, [
            [$inside->id, 1, $from, $from, 106, 'unknown', 'open', null, null, null, false],
            [$inside->id, 1, $from, 106, null, 'unknown', 'closed', 106, null, null, false],
        ]], [$inside->cubeSliceCount, self::sliceRows($inside->id)]);
        if ($moveLast) {
            $last = $versions->forSession(6, $pass->buildGeneration);
            self::assertSame([2, [
                [$last->id, 1, 115, 115, 125, 'unknown', 'open', null, null, null, false],
                [$last->id, 1, 115, 125, null, 'unknown', 'closed', 125, null, null, false],
            ]], [$last->cubeSliceCount, self::sliceRows($last->id)]);
        }
        self::complete($pass);
        self::assertSame($origin->id, $reader->read()->snapshots[4]->id);
        self::assertSame([], self::sliceRows($before->id));
        self::complete(AnalyticsVisitPublisher::start($writer), false);
        self::assertSame($expected, self::sliceRows($reader->read()->snapshots[4]->id));
    }

    /**
     * A later attempt is in the ordinary input. The first attempt survives only in the published visit.
     *
     * @param bool $together Whether the later input already exists when preparation starts
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testOrdinaryInputWinsAndPreservesEarlierProofThroughAMoveAndSplit(bool $together): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        $this->load('tab', [
            AnalyticsJournalRecord::wsConnectionOpen('tab', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('tab', 'first', null, null, 0),
            AnalyticsJournalRecord::wsConnectionClose('tab', 100),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $first = $reader->read();
        Database::sql('DELETE FROM hilos_analytics_visit_slice');
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL');
        Database::sql("UPDATE hilos_analytics_visit_record SET participant_kind = 'guest', action_count = 1");
        Database::sql("INSERT INTO hilos_analytics_visit_event (record_id, position, created_ts, kind, action_key, action_name)
            VALUES (?, 1, 10, 'action', ?, 'early')", [$first->records[1][0]->id, self::FIRST]);
        if (!$together) {
            self::complete(AnalyticsVisitPublisher::start($writer));
        }
        $cutoff = $this->load('later', [
            AnalyticsJournalRecord::userAction(self::SECOND, 'tab', null, 'later', null, 80),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(self::SECOND, AnalyticsActionActorKind::Guest, null, null, 80)),
        ]);
        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        $old = $reader->read();
        self::assertSame(self::FIRST, $old->events[$old->records[1][0]->id][0]->actionKey);
        self::complete($pass);
        $whole = $reader->read();
        $record = $whole->records[1][0];
        $id = $whole->snapshots[1]->id;
        self::assertSame([$together ? 2 : 3, $cutoff, 1, 1, self::SECOND, 80, 3], [
            $whole->publishedGeneration, $whole->throughInputId, $record->visitNo, $record->actionCount,
            $whole->events[$record->id][0]->actionKey, $whole->events[$record->id][0]->createdTs, $whole->snapshots[1]->cubeSliceCount,
        ]);
        self::assertSame([
            [$id, 1, 0, 0, 10, 'unknown', 'open', null, null, null, false],
            [$id, 1, 0, 10, 100, 'guest', 'open', null, null, null, false],
            [$id, 1, 0, 100, null, 'guest', 'closed', 100, null, null, false],
        ], self::sliceRows($id));
        $this->load('moved', [
            AnalyticsJournalRecord::wsConnectionAttach('tab', 'second', null, null, 110),
            AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                'second', 9, null, 8, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, 90,
            )),
        ]);
        self::complete(AnalyticsVisitPublisher::start(self::writer(2)));
        $moved = $reader->read();
        self::assertSame([], $moved->records[1]);
        self::assertSame([2, 3], array_map(static fn ($row) => $row->visitNo, $moved->records[2]));
        $target = $moved->snapshots[2]->id;
        self::assertSame([
            [$target, 1, 0, 0, 10, 'unknown', 'open', null, null, null, false],
            [$target, 1, 0, 10, 90, 'guest', 'open', null, null, null, false],
            [$target, 1, 0, 90, null, 'guest', 'closed', 90, null, null, false],
            [$target, 2, 90, 90, 100, 'signed_in', 'open', null, null, null, false],
            [$target, 2, 90, 100, null, 'signed_in', 'closed', 100, null, null, false],
        ], self::sliceRows($target));
        self::assertSame([], self::sliceRows($id));
    }

    /**
     * A final account without an attributed actor cannot date that account.
     *
     * @param ?int $upper Proven upper bound
     * @param ?int $newStart Independent or disjoint connection opening
     * @param int $connectionId Witness for the new opening, if any
     * @param int $newEnd Last presence on the current clip
     * @param bool $prepareFirst Whether the previous version is ready before replacement
     */
    #[TestWith([5, null, 8])]
    #[TestWith([5, 5, 8])]
    #[TestWith([5, -2, 8])]
    #[TestWith([5, 0, 7])]
    #[TestWith([null, null, 8])]
    #[TestWith([5, -10, 7, -5, false])]
    #[TestWith([5, -10, 7, -5, true])]
    #[TestWith([5, -10, 7, 10, true])]
    public function testPreparationDistinguishesAStoredParticipantFromAnOpeningAndKeepsBothEndBounds(
        ?int $upper,
        ?int $newStart,
        int $connectionId,
        int $newEnd = 10,
        bool $prepareFirst = true,
    ): void
    {
        $writer = self::writer();
        self::complete(AnalyticsVisitPublisher::start($writer));
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL');
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (id, browser_session_id, from_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional)
            VALUES (11, 1, 1, 0, 1, 0, 0, 0)');
        Database::sql("INSERT INTO hilos_analytics_visit_record
            (id, snapshot_id, visit_no, participant_kind, user_id, started_ts, last_present_ts, ended_by_ts,
             end_kind, incomplete, view_count, action_count)
            VALUES (21, 11, 1, 'account', 9, -10, 0, ?, 'uncertain', 1, 0, 0)", [$upper]);
        Database::sql('INSERT INTO hilos_analytics_visit_anchor (record_id, connection_id, started_ts, last_present_ts) VALUES (21, 7, -10, 0)');
        Database::sql('UPDATE hilos_analytics_visit_head SET next_visit_no = 2');
        if ($prepareFirst) {
            self::complete(AnalyticsVisitPublisher::start($writer));
        }
        $reader = new AnalyticsVisitPublicationReader();
        $prepared = $reader->read();
        self::assertSame('account', $prepared->records[1][0]->participantKind);
        $id = $prepared->snapshots[1]->id;
        $expected = [
            [$id, 1, -10, -10, 0, 'unknown', 'open', null, null, null, true],
            [$id, 1, -10, 0, $upper, 'unknown', 'uncertain', null, 0, null, true],
        ];
        if ($upper !== null) {
            $expected[] = [$id, 1, -10, $upper, null, 'unknown', 'uncertain', null, 0, $upper, true];
        }
        $before = $prepareFirst ? $expected : [];
        self::assertSame([$prepareFirst ? count($expected) : null, $before], [
            $prepared->snapshots[1]->cubeSliceCount, self::sliceRows($id),
        ]);
        if ($newStart !== null) {
            Database::sql("INSERT INTO hilos_analytics_browser_session (id, session_token, first_seen_ts, last_seen_ts)
                VALUES (1, 'first', ?, ?)", [$newStart, $newEnd]);
            Database::sql("INSERT INTO hilos_analytics_ws_connection (id, browser_session_id, accept_key, node_id, opened_ts, closed_ts)
                VALUES (?, 1, 'short', 'west', ?, ?)", [$connectionId, $newStart, $newEnd]);
        }
        Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES ('session', 1)");
        $coverage = $newStart === null ? null : 70_000;
        $pass = AnalyticsVisitPublisher::start($writer, $coverage);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        $versions = Hilos::$db->analyticsVisitSnapshots;
        self::assertSame($id, $reader->read()->snapshots[1]->id);
        self::assertSame($before, self::sliceRows($id));
        self::assertNull($versions->marker($pass->buildGeneration));
        $staged = $versions->forSession(1, $pass->buildGeneration);
        $next = $staged->id;
        $expected = self::rowsAtSnapshot($expected, $next);
        if ($newStart === -10) {
            $expected = $newEnd === -5 ? [
                [$next, 1, -10, -5, 0, 'unknown', 'undecided', null, null, null, true],
                [$next, 1, -10, 0, 5, 'unknown', 'undecided', null, 0, null, true],
                [$next, 1, -10, 5, null, 'unknown', 'undecided', null, 0, 5, true],
            ] : [];
        }
        if ($newStart !== null) {
            $seq = $expected === [] ? 1 : 2;
            $firstEnd = $newStart === -10 && $newEnd > 0 ? 0 : $newEnd;
            $expected[] = [$next, $seq, $newStart, $newStart, $firstEnd, 'unknown', 'open', null, null, null, $newStart === -10];
            if ($firstEnd < $newEnd) {
                $expected[] = [$next, $seq, $newStart, $firstEnd, $newEnd, 'unknown', 'open', null, null, null, false];
            }
            $expected[] = [$next, $seq, $newStart, $newEnd, null, 'unknown', 'closed', $newEnd, null, null, false];
        }
        self::assertSame([count($expected), $expected], [$staged->cubeSliceCount, self::sliceRows($next)]);
        self::assertSame(AnalyticsVisitStep::Published, $pass->step());
        $later = $reader->read();
        self::assertSame([$prepareFirst ? 3 : 2, $coverage, 0, $next], [
            $later->publishedGeneration, $later->coveredThroughTs, $versions->marker($later->publishedGeneration)?->cubeSliceCount,
            $later->snapshots[1]->id,
        ]);
        self::assertNotSame($id, $next);
        if ($newStart === -10) {
            self::assertSame([[1, 0, -10, $newEnd, 'closed', []]], $this->visits(1));
            self::assertSame($newEnd, $later->records[1][0]->lastPresentTs);
        }
        $readings = static function (array $rows): array {
            return array_map(static fn (int $at): array => self::rowsAtTime($rows, $at), [-7, -3, 0, 5]);
        };
        self::assertSame($readings($expected), $readings(self::sliceRows($next)));
        self::complete($pass, false);
        self::assertSame([], self::sliceRows($id));
        self::assertSame($readings($expected), $readings(self::sliceRows($next)));
        if ($newStart === -10) {
            Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES ('session', 1)");
            self::complete(AnalyticsVisitPublisher::start($writer, $coverage));
            $repeat = $reader->read()->snapshots[1];
            $expected = self::rowsAtSnapshot($expected, $repeat->id);
            self::assertSame([count($expected), $expected], [$repeat->cubeSliceCount, self::sliceRows($repeat->id)]);
            self::assertSame($readings($expected), $readings(self::sliceRows($repeat->id)));
        }
    }

    /**
     * The last inherited version is on the second page and has no ordinary candidate.
     *
     * @param ?int $declared Missing or incorrect slice count, or the exact count when testing participant admission
     * @param bool $shortTrace The disputed last version declares more actors than it has
     */
    #[TestWith([null])]
    #[TestWith([1])]
    #[TestWith([3])]
    #[TestWith([2, true])]
    public function testAdmissionChecksEveryVisibleVersion(?int $declared, bool $shortTrace = false): void
    {
        $writer = self::writer();
        self::complete(AnalyticsVisitPublisher::start($writer));
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (browser_session_id, from_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional, cube_slice_count)
            SELECT seq, 1, 0, 0, 0, 0, 0, 0 FROM seq_1_to_501');
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $last = $versions->forSession(501, 1);
        Database::sql("INSERT INTO hilos_analytics_visit_slice
            (snapshot_id, visit_seq, started_ts, valid_from_ts, valid_until_ts, participant_group, end_kind, ended_ts, incomplete)
            VALUES (?, 1, 0, 0, 5, 'unknown', 'open', NULL, 0), (?, 1, 0, 5, NULL, 'unknown', 'closed', 5, 0)", [$last->id, $last->id]);
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = ? WHERE id = ?', [$declared, $last->id]);
        if ($shortTrace) {
            Database::sql('UPDATE hilos_analytics_visit_snapshot SET undecided = 1, user_trace_count = 2 WHERE id = ?', [$last->id]);
            Database::sql('INSERT INTO hilos_analytics_visit_user_trace (snapshot_id, user_id) VALUES (?, 9)', [$last->id]);
            Database::sql("INSERT INTO hilos_analytics_browser_session (id, session_token, first_seen_ts, last_seen_ts) VALUES (1, 'one', 0, 5)");
            Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
                VALUES (1, 'first', 'west', 0, 5)");
            Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES (?, 1)', [AnalyticsVisitInputBatch::SESSION]);
        }
        $pass = AnalyticsVisitPublisher::start($writer, 0);
        if ($shortTrace) {
            self::assertSame(AnalyticsVisitStep::More, $pass->step());
            self::assertSame(2, $versions->forSession(1, 2)->cubeSliceCount);
        }
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame($shortTrace ? [1] : [], $versions->stagedSessions(2, 0));
        try {
            $pass->step();
            self::fail('An inherited version without its exact count was published.');
        } catch (ValidationException $failure) {
            self::assertStringContainsString($shortTrace ? 'exact participant count' : 'exact slice count', $failure->getMessage());
        }
        self::assertNull($versions->marker(2));
        self::assertSame([1, null, 'failed'], [
            Hilos::$db->analyticsVisitHeads[1]->publishedGeneration, $versions->marker(1)->untilGeneration, Hilos::$db->analyticsVisitHeads[1]->phase,
        ]);
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = 2 WHERE id = ?', [$last->id], index: self::PEER);
        if ($shortTrace) {
            self::assertSame([2, [9]], [$versions->forSession(501, 1)->userTraceCount, self::storedActors($last->id)]);
            Database::sql('UPDATE hilos_analytics_visit_snapshot SET user_trace_count = 1 WHERE id = ?', [$last->id], index: self::PEER);
        }
        self::complete(AnalyticsVisitPublisher::start($writer, 0));
        $whole = (new AnalyticsVisitPublicationReader())->read();
        self::assertSame([3, 0, 0, $last->id, 2, 2], [
            $whole->publishedGeneration, $versions->marker(3)->cubeSliceCount, $whole->coveredThroughTs, $whole->snapshots[501]->id,
            $whole->snapshots[501]->cubeSliceCount, Hilos::$db->analyticsVisitSlices->countForSnapshot($last->id),
        ]);
        if ($shortTrace) {
            self::assertTraceSet($whole->snapshots[501], [9]);
            self::assertSame([2], array_map(static fn ($row): int => $row->visitNo, $whole->records[1]));
        }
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
     * Equal openings after a move leave the actor on the side with its event.
     *
     * @param bool $loseFirstTab Whether a surviving later anchor leaves earlier evidence outside the merge's clips
     * @param ?string $damage Change to the stored intervals before recalculation
     */
    #[TestWith([false])]
    #[TestWith([false, 'separate close'])]
    #[TestWith([false, 'separate close without exact'])]
    #[TestWith([false, 'empty dated interval'])]
    #[TestWith([false, 'missing close'])]
    #[TestWith([false, 'competing opening'])]
    #[TestWith([false, 'contradictory bounds'])]
    #[TestWith([false, 'open with exact'])]
    #[TestWith([false, 'closed without exact'])]
    #[TestWith([false, 'uncertain with exact'])]
    #[TestWith([false, 'undecided with conflicting exact'])]
    #[TestWith([true])]
    public function testSplitAndMergeUseTheApplicableParticipantProof(bool $loseFirstTab, ?string $damage = null): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        $this->load('original', [
            AnalyticsJournalRecord::wsConnectionOpen('first', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('first', 'main', null, null, 0),
            AnalyticsJournalRecord::wsConnectionClose('first', 20),
            AnalyticsJournalRecord::wsConnectionOpen('second', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('second', 'main', null, null, 0),
            AnalyticsJournalRecord::wsConnectionClose('second', 30),
            AnalyticsJournalRecord::userAction(self::FIRST, 'first', null, 'edit', null, 5),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(self::FIRST, AnalyticsActionActorKind::Guest, null, null, 5)),
            AnalyticsJournalRecord::wsConnectionOpen('neighbor', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('neighbor', 'other', null, null, 0),
            AnalyticsJournalRecord::wsConnectionClose('neighbor', 50),
        ]);
        if ($loseFirstTab) {
            $this->load('tail', [
                AnalyticsJournalRecord::wsConnectionOpen('tail', null, 24),
                AnalyticsJournalRecord::wsConnectionAttach('tail', 'main', null, null, 24),
                AnalyticsJournalRecord::wsConnectionClose('tail', 26),
            ]);
        }
        self::complete(AnalyticsVisitPublisher::start($writer, 70_000));
        $old = $reader->read();
        self::assertSame([[1, 1, 0, 30, 'closed', [self::FIRST]]], $this->visits(1));
        $neighbor = $old->snapshots[2]->id;
        $this->load('move', [AnalyticsJournalRecord::wsConnectionAttach('second', 'target', null, null, 0)]);
        $split = AnalyticsVisitPublisher::start($writer, 70_000);
        self::assertSame(AnalyticsVisitStep::More, $split->step());
        $versions = Hilos::$db->analyticsVisitSnapshots;
        self::assertSame($old->snapshots[1]->id, $versions->forSession(1, $old->publishedGeneration)?->id);
        self::assertNull($versions->marker($split->buildGeneration));
        $other = $versions->forSession(3, $split->buildGeneration);
        self::assertSame([2, [
            [$other->id, 1, 0, 0, 30, 'unknown', 'open', null, null, null, false],
            [$other->id, 1, 0, 30, null, 'unknown', 'closed', 30, null, null, false],
        ]], [$other->cubeSliceCount, self::sliceRows($other->id)]);
        self::complete($split);
        self::assertSame([[3, 1, 0, $loseFirstTab ? 26 : 20, 'closed', [self::FIRST]]], $this->visits(1));
        self::assertSame([[4, 0, 0, 30, 'closed', []]], $this->visits(3));
        $first = $reader->read()->snapshots[1];
        $splitRows = [
            [$first->id, 1, 0, 0, 5, 'unknown', 'open', null, null, null, false],
            [$first->id, 1, 0, 5, 20, 'guest', 'open', null, null, null, false],
            [$first->id, 1, 0, 20, $loseFirstTab ? 24 : null, 'guest', 'closed', 20, null, null, false],
        ];
        if ($loseFirstTab) {
            $splitRows[] = [$first->id, 1, 0, 24, 26, 'guest', 'open', null, null, null, false];
            $splitRows[] = [$first->id, 1, 0, 26, null, 'guest', 'closed', 26, null, null, false];
        }
        self::assertSame([count($splitRows), $splitRows], [$first->cubeSliceCount, self::sliceRows($first->id)]);

        $readBrowser = static fn (int $sessionId): array => ['browser' => 'Browser ' . $sessionId];
        $outcomes = static function (int $number) use ($reader, $readBrowser): array {
            $card = $reader->readVisit($number, $readBrowser);
            $events = $reader->readVisitEvents($number, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 10, null, $readBrowser);
            return [
                $card->publication->state, $card->publication->visitCount, $card->visit?->visitNo, $card->visit?->endedTs,
                $events->publication->state, $events->total?->totalCount, $events->total?->totalExact,
                array_map(static fn ($event): array => [$event->position, $event->createdTs, $event->kind, $event->actionName], $events->events),
            ];
        };
        self::assertSame(['ready', 1, 3, $loseFirstTab ? 26 : 20, 'ready', 1, true, [[1, 5, 'action', 'edit']]], $outcomes(3));
        self::assertSame(['ready', 1, 4, 30, 'ready', 0, true, []], $outcomes(4));
        Database::sql('DELETE FROM hilos_analytics_user_action');
        if ($loseFirstTab) {
            Database::sql('DELETE FROM hilos_analytics_ws_connection WHERE id = 1');
        }
        Database::sql('UPDATE hilos_analytics_ws_connection SET browser_session_id = 1 WHERE browser_session_id = 3');
        Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id, target_session_id) VALUES (?, 3, 1)',
            [AnalyticsVisitInputBatch::MERGE]);
        $merge = AnalyticsVisitPublisher::start($writer, 70_000);
        self::assertSame(AnalyticsVisitStep::More, $merge->step());
        self::assertSame($first->id, $versions->forSession(1, $split->buildGeneration)?->id);
        self::assertSame($other->id, $versions->forSession(3, $split->buildGeneration)?->id);
        self::assertSame($splitRows, self::sliceRows($first->id));
        foreach ([3, 4, 5] as $number) {
            self::assertSame(['unavailable', null, null, null, 'unavailable', null, null, []], $outcomes($number));
        }
        self::assertNull($versions->marker($merge->buildGeneration));
        $joined = $versions->forSession(1, $merge->buildGeneration);
        $expected = $loseFirstTab ? [
            [$joined->id, 1, 0, 0, 5, 'unknown', 'undecided', null, null, null, true],
            [$joined->id, 1, 0, 5, 20, 'guest', 'undecided', null, null, null, true],
            [$joined->id, 1, 0, 20, 24, 'guest', 'undecided', null, 20, 20, true],
            [$joined->id, 1, 0, 24, 26, 'guest', 'undecided', null, null, null, true],
            [$joined->id, 1, 0, 26, null, 'guest', 'undecided', null, 26, 26, true],
            [$joined->id, 2, 0, 0, 30, 'unknown', 'open', null, null, null, false],
            [$joined->id, 2, 0, 30, null, 'unknown', 'closed', 30, null, null, false],
        ] : [
            [$joined->id, 1, 0, 0, 5, 'unknown', 'open', null, null, null, false],
            [$joined->id, 1, 0, 5, 20, 'guest', 'open', null, null, null, false],
            [$joined->id, 1, 0, 20, 30, 'unknown', 'open', null, null, null, false],
            [$joined->id, 1, 0, 30, null, 'unknown', 'closed', 30, null, null, false],
        ];
        self::assertSame([count($expected), $expected], [$joined->cubeSliceCount, self::sliceRows($joined->id)]);
        $definite = static function (array $rows, int $at): array {
            return array_values(array_filter(self::rowsAtTime($rows, $at), static fn (array $row): bool => $row[6] !== 'undecided'));
        };
        foreach ([10, 22, 25] as $at) {
            self::assertCount(1, $definite(self::sliceRows($joined->id), $at));
        }
        self::assertSame($loseFirstTab ? 'unknown' : 'guest', $definite(self::sliceRows($joined->id), 10)[0][5]);
        self::assertSame(AnalyticsVisitStep::Published, $merge->step());
        $whole = $reader->read();
        self::assertSame([1, 2], array_keys($whole->snapshots));
        self::assertSame([70_000, 0, $joined->id], [
            $whole->coveredThroughTs, $versions->marker($whole->publishedGeneration)?->cubeSliceCount, $whole->snapshots[1]->id,
        ]);
        self::assertSame($expected, self::sliceRows($whole->snapshots[1]->id));
        foreach ([3, 4] as $number) {
            self::assertSame(['ready', 0, null, null, 'ready', null, null, []], $outcomes($number));
        }
        self::assertSame(['ready', 1, 5, 30, 'ready', 0, true, []], $outcomes(5));
        self::assertSame($neighbor, $whole->snapshots[2]->id);
        self::assertSame([[5, 0, 0, 30, 'closed', []]], $this->visits(1));
        self::complete($merge, false);
        self::assertSame([], self::sliceRows($first->id));
        self::assertSame([], self::sliceRows($other->id));
        self::assertSame($expected, self::sliceRows($joined->id));
        $surviving = $expected;
        $detached = in_array($damage, ['separate close', 'separate close without exact'], true);
        if ($detached) {
            $exact = $damage === 'separate close' ? 30 : null;
            Database::sql('UPDATE hilos_analytics_visit_slice SET visit_seq = 2, ended_ts = ? WHERE snapshot_id = ? AND valid_from_ts = 30',
                [$exact, $joined->id]);
            $surviving[3][1] = 2;
            $surviving[3][7] = $exact;
        } elseif ($damage === 'empty dated interval') {
            Database::sql('UPDATE hilos_analytics_visit_slice SET valid_until_ts = 5 WHERE snapshot_id = ? AND valid_from_ts = 5', [$joined->id]);
            $surviving[1][4] = 5;
        } elseif ($damage !== null) {
            Database::sql('DELETE FROM hilos_analytics_visit_slice WHERE snapshot_id = ? AND valid_from_ts = 30', [$joined->id]);
            array_pop($surviving);
        }
        if ($damage === 'competing opening') {
            Database::sql('UPDATE hilos_analytics_visit_slice SET visit_seq = 2 WHERE snapshot_id = ? AND valid_from_ts = 20', [$joined->id]);
            $surviving[2][1] = 2;
        } elseif ($damage === 'contradictory bounds') {
            Database::sql('UPDATE hilos_analytics_visit_slice SET last_present_ts = 6 WHERE snapshot_id = ? AND valid_from_ts = 5', [$joined->id]);
            $surviving[1][8] = 6;
        }
        $end = match ($damage) {
            'open with exact' => ['open', 4, null, null, false],
            'closed without exact' => ['closed', null, null, null, false],
            'uncertain with exact' => ['uncertain', 4, 3, 5, true],
            'undecided with conflicting exact' => ['undecided', 3, 4, 5, true],
            default => null,
        };
        if ($end !== null) {
            Database::sql('UPDATE hilos_analytics_visit_slice SET end_kind = ?, ended_ts = ?, last_present_ts = ?, ended_by_ts = ?, incomplete = ?
                WHERE snapshot_id = ? AND valid_from_ts = 5', [$end[0], $end[1], $end[2], $end[3], (int)$end[4], $joined->id]);
            array_splice($surviving[1], 6, 5, $end);
        }
        $marker = $versions->marker($whole->publishedGeneration);
        self::assertSame([count($expected), $surviving], [$joined->cubeSliceCount, self::sliceRows($joined->id)]);
        Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES ('session', 1)");
        $replacement = AnalyticsVisitPublisher::start($writer, 70_000);
        if (in_array($damage, ['contradictory bounds', 'separate close without exact', 'empty dated interval'], true) || $end !== null) {
            try {
                $replacement->step();
                $staged = $versions->forSession(1, $replacement->buildGeneration);
                self::fail('A replacement accepted contradictory interval boundaries: ' . json_encode([
                    $staged->cubeSliceCount, self::sliceRows($staged->id),
                ]));
            } catch (ValidationException $failure) {
                self::assertStringContainsString('contradictory interval boundaries', $failure->getMessage());
            }
            $stillPublished = $reader->read();
            self::assertSame(['ready', 'failed', $whole->publishedGeneration, $joined->id, 4, $surviving], [
                $stillPublished->state, $stillPublished->phase, $stillPublished->publishedGeneration, $stillPublished->snapshots[1]->id,
                $stillPublished->snapshots[1]->cubeSliceCount, self::sliceRows($joined->id),
            ]);
            $head = Hilos::$db->analyticsVisitHeads[1];
            $stillSelected = $versions->publishedMarker($head);
            self::assertSame([$whole->publishedGeneration, $whole->coveredThroughTs, $marker->id, 0, null], [
                $head->publishedGeneration, $head->coveredThroughTs, $stillSelected?->id, $stillSelected?->cubeSliceCount,
                $stillPublished->snapshots[1]->untilGeneration,
            ]);
            self::assertNull($versions->marker($replacement->buildGeneration));
            self::assertSame([], $versions->stagedSessions($replacement->buildGeneration, 0));
            self::assertSame(['ready', 1, 5, 30, 'ready', 0, true, []], $outcomes(5));
            return;
        }

        self::assertSame(AnalyticsVisitStep::More, $replacement->step());
        $stage = $versions->forSession(1, $replacement->buildGeneration);
        $stagedRows = $damage === 'competing opening' ? [
            [$stage->id, 1, 0, 5, 20, 'guest', 'undecided', null, null, null, true],
            [$stage->id, 2, 0, 0, 30, 'unknown', 'open', null, null, null, false],
            [$stage->id, 2, 0, 30, null, 'unknown', 'closed', 30, null, null, false],
        ] : self::rowsAtSnapshot($expected, $stage->id);
        self::assertSame([$joined->id, count($expected), $surviving], [
            $reader->read()->snapshots[1]->id, $reader->read()->snapshots[1]->cubeSliceCount, self::sliceRows($joined->id),
        ]);
        self::assertNull($versions->marker($replacement->buildGeneration));
        self::assertSame([count($stagedRows), $stagedRows], [$stage->cubeSliceCount, self::sliceRows($stage->id)]);
        $groupAtProof = $loseFirstTab || $damage === 'competing opening' ? 'unknown' : 'guest';
        foreach ([4 => 'unknown', 10 => $groupAtProof, 22 => 'unknown', 25 => 'unknown'] as $at => $group) {
            self::assertSame([$group], array_column($definite(self::sliceRows($stage->id), $at), 5));
        }
        self::assertSame(AnalyticsVisitStep::Published, $replacement->step());
        self::assertSame([0, $stage->id, $stagedRows], [
            $versions->marker($replacement->buildGeneration)?->cubeSliceCount,
            $reader->read()->snapshots[1]->id, self::sliceRows($stage->id),
        ]);
        self::complete($replacement, false);
        self::assertSame([], self::sliceRows($joined->id));
        self::assertSame($stagedRows, self::sliceRows($stage->id));
        self::complete(AnalyticsVisitPublisher::start($writer, 70_000), false);
        $repeat = $reader->read()->snapshots[1];
        self::assertNotSame($joined->id, $repeat->id);
        self::assertSame([count($stagedRows), self::rowsAtSnapshot($stagedRows, $repeat->id)], [
            $repeat->cubeSliceCount, self::sliceRows($repeat->id),
        ]);
        self::assertSame($neighbor, $reader->read()->snapshots[2]->id);
        self::assertSame(['ready', 1, 5, 30, 'ready', 0, true, []], $outcomes(5));
    }

    /**
     * @param bool $loseAction Whether the source action disappears
     * @param bool $loseFirstTab Whether a later third tab is the only clip left at the source
     * @param int $secondStart Opening of the moved tab, which can fall after the original proof
     */
    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([true, true])]
    #[TestWith([true, true, 12])]
    public function testSplitKeepsAViewSeparateFromParticipantProof(bool $loseAction, bool $loseFirstTab = false, int $secondStart = 0): void
    {
        $firstStart = $loseFirstTab ? 12 : 0;
        $viewTs = max(5, $secondStart);
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $this->loadVisitWithActionAndView($secondStart, $viewTs);
        if ($loseFirstTab) {
            $this->load('later tab', [
                AnalyticsJournalRecord::wsConnectionOpen('later', null, 12),
                AnalyticsJournalRecord::wsConnectionAttach('later', 'main', null, null, 12),
                AnalyticsJournalRecord::wsConnectionClose('later', 20),
            ]);
        }
        self::complete(AnalyticsVisitPublisher::start($writer, 70_000));
        $old = $reader->read();
        $previous = $old->snapshots[1];
        $marker = $versions->marker($old->publishedGeneration);
        $publishedRows = [
            [$previous->id, 1, 0, 0, 5, 'unknown', 'open', null, null, null, false],
            [$previous->id, 1, 0, 5, 30, 'guest', 'open', null, null, null, false],
            [$previous->id, 1, 0, 30, null, 'guest', 'closed', 30, null, null, false],
        ];
        self::assertSame([3, $publishedRows], [$previous->cubeSliceCount, self::sliceRows($previous->id)]);
        $readBrowser = static fn (int $sessionId): array => ['browser' => 'Browser ' . $sessionId];
        $events = static function (int $number) use ($reader, $readBrowser): array {
            $window = $reader->readVisitEvents($number, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 10, null, $readBrowser);
            return [
                $window->publication->state, $window->total?->totalCount, $window->total?->totalExact,
                array_map(static fn ($row): array => [$row->createdTs, $row->kind], $window->events),
            ];
        };
        $before = $events(1);
        self::assertSame(['ready', 2, true], array_slice($before, 0, 3));
        self::assertEqualsCanonicalizing([[5, 'action'], [$viewTs, 'page_open']], $before[3]);
        if ($loseAction) {
            Database::sql('DELETE FROM hilos_analytics_user_action');
        }
        if ($loseFirstTab) {
            Database::sql('DELETE FROM hilos_analytics_ws_connection WHERE id = 1');
        }

        $this->load('move', [AnalyticsJournalRecord::wsConnectionAttach('second', 'target', null, null, $secondStart)]);
        $split = AnalyticsVisitPublisher::start($writer, 70_000);
        self::assertSame(AnalyticsVisitStep::More, $split->step());
        $head = Hilos::$db->analyticsVisitHeads[1];
        $stillSelected = $versions->publishedMarker($head);
        $visible = $versions->forSession(1, $old->publishedGeneration);
        self::assertSame([$old->publishedGeneration, 70_000, $marker->id, 0, $previous->id, 3, $publishedRows], [
            $head->publishedGeneration, $head->coveredThroughTs, $stillSelected?->id, $stillSelected?->cubeSliceCount,
            $visible?->id, $visible?->cubeSliceCount, self::sliceRows($previous->id),
        ]);
        self::assertNull($versions->marker($split->buildGeneration));
        $first = $versions->forSession(1, $split->buildGeneration);
        $second = $versions->forSession(2, $split->buildGeneration);
        $firstRows = $loseAction ? [
            [$first->id, 1, 0, 5, 30, 'guest', 'undecided', null, null, null, true],
            [$first->id, 1, 0, 30, null, 'guest', 'undecided', null, 30, 30, true],
            [$first->id, 2, $firstStart, $firstStart, 20, 'unknown', 'open', null, null, null, false],
            [$first->id, 2, $firstStart, 20, null, 'unknown', 'closed', 20, null, null, false],
        ] : [
            [$first->id, 1, 0, 0, 5, 'unknown', 'open', null, null, null, false],
            [$first->id, 1, 0, 5, 20, 'guest', 'open', null, null, null, false],
            [$first->id, 1, 0, 20, null, 'guest', 'closed', 20, null, null, false],
        ];
        $secondRows = [
            [$second->id, 1, $secondStart, $secondStart, 30, 'unknown', 'open', null, null, null, false],
            [$second->id, 1, $secondStart, 30, null, 'unknown', 'closed', 30, null, null, false],
        ];
        $dispute = $firstRows[0];
        if ($secondStart > 5) {
            array_unshift($firstRows, [$first->id, 1, 0, 0, 5, 'unknown', 'open', null, null, null, false]);
        }
        self::assertSame([2, $secondRows], [$second->cubeSliceCount, self::sliceRows($second->id)]);
        self::assertSame([count($firstRows), $firstRows], [$first->cubeSliceCount, self::sliceRows($first->id)]);
        $groups = $loseFirstTab ? [
            4 => ['unknown'],
            10 => $secondStart === 0 ? ['unknown'] : [],
            12 => ['unknown', 'unknown'],
        ] : [4 => ['unknown', 'unknown'], 10 => [$loseAction ? 'unknown' : 'guest', 'unknown']];
        foreach ($groups as $at => $expectedGroups) {
            $definite = array_filter(
                self::rowsAtTime([...self::sliceRows($first->id), ...self::sliceRows($second->id)], $at),
                static fn (array $row): bool => $row[6] !== 'undecided',
            );
            self::assertSame($expectedGroups, array_column($definite, 5));
        }
        if ($loseFirstTab) {
            self::assertSame([$dispute], self::rowsAtTime(self::sliceRows($first->id), 10));
            self::assertSame([$dispute, $firstRows[array_key_last($firstRows) - 1]], self::rowsAtTime(self::sliceRows($first->id), 12));
        }
        do {
            $step = $split->step();
        } while ($step === AnalyticsVisitStep::More);
        self::assertSame(AnalyticsVisitStep::Published, $step);
        $whole = $reader->read();
        self::assertSame([$split->buildGeneration, 70_000, 0, $first->id, $second->id], [
            $whole->publishedGeneration, $whole->coveredThroughTs, $versions->marker($split->buildGeneration)?->cubeSliceCount,
            $whole->snapshots[1]->id, $whole->snapshots[2]->id,
        ]);
        self::assertSame([count($firstRows), $firstRows], [
            $whole->snapshots[1]->cubeSliceCount, self::sliceRows($whole->snapshots[1]->id),
        ]);
        self::assertSame([2, $secondRows], [$whole->snapshots[2]->cubeSliceCount, self::sliceRows($whole->snapshots[2]->id)]);
        self::assertSame([[2, $loseAction ? 0 : 1, $firstStart, 20, 'closed', $loseAction ? [] : [self::FIRST]]], $this->visits(1));
        self::assertSame([[3, 0, $secondStart, 30, 'closed', [null]]], $this->visits(2));
        self::assertSame(['ready', $loseAction ? 0 : 1, true, $loseAction ? [] : [[5, 'action']]], $events(2));
        self::assertSame(['ready', 1, true, [[$viewTs, 'page_open']]], $events(3));
        $retired = $reader->readVisit(1, $readBrowser);
        self::assertSame(['ready', null], [$retired->publication->state, $retired->visit]);
        self::assertSame(['ready', null, null, []], $events(1));
        self::complete($split, false);
        self::assertSame([], self::sliceRows($previous->id));
        self::assertSame([], iterator_to_array(Hilos::$db->analyticsVisitRecords->forSnapshot($previous->id)));
        foreach ([1 => $firstRows, 2 => $secondRows] as $session => $expected) {
            Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES (?, ?)',
                [AnalyticsVisitInputBatch::SESSION, $session]);
            self::complete(AnalyticsVisitPublisher::start($writer, 70_000));
            $repeat = $reader->read()->snapshots[$session];
            self::assertSame([count($expected), self::rowsAtSnapshot($expected, $repeat->id)], [
                $repeat->cubeSliceCount, self::sliceRows($repeat->id),
            ]);
        }
        self::assertSame(['ready', $loseAction ? 0 : 1, true, $loseAction ? [] : [[5, 'action']]], $events(2));
        self::assertSame(['ready', 1, true, [[$viewTs, 'page_open']]], $events(3));
    }

    /** @param bool $damageOpening Whether the sole stored opening witness has an inapplicable exact end */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testSplitKeepsAViewSeparateFromParticipantProofWithOneOpeningWitness(bool $damageOpening): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $this->loadVisitWithActionAndView(0, 5);
        self::complete(AnalyticsVisitPublisher::start($writer, 70_000));
        $initial = $reader->read()->snapshots[1];
        self::assertSame([[1, 1, 0, 30, 'closed', [self::FIRST, null]]], $this->visits(1));
        Database::sql('DELETE FROM hilos_analytics_user_action');
        self::assertSame(1, Database::affectedRows());
        Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES (?, 1)', [AnalyticsVisitInputBatch::SESSION]);
        self::complete(AnalyticsVisitPublisher::start($writer, 70_000));
        self::assertFalse(isset($versions[$initial->id]));
        self::assertSame([], iterator_to_array(Hilos::$db->analyticsVisitRecords->forSnapshot($initial->id)));

        $published = $reader->read();
        $prior = $published->snapshots[1];
        $marker = $versions->marker($published->publishedGeneration);
        $expected = [
            [$prior->id, 1, 0, 0, 5, 'unknown', 'open', null, null, null, false],
            [$prior->id, 1, 0, 5, 30, 'guest', 'open', null, null, null, false],
            [$prior->id, 1, 0, 30, null, 'guest', 'closed', 30, null, null, false],
        ];
        self::assertSame([3, $expected], [$prior->cubeSliceCount, self::sliceRows($prior->id)]);
        $assertOrdinary = function () use ($reader): void {
            self::assertSame([[1, 0, 0, 30, 'closed', [null]]], $this->visits(1));
            $browser = static fn (int $id): array => ['browser' => 'Browser ' . $id];
            $window = $reader->readVisitEvents(1, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 10, null, $browser);
            self::assertSame(['ready', 1, true, [[5, 'page_open']]], [
                $window->publication->state, $window->total?->totalCount, $window->total?->totalExact,
                array_map(static fn ($row): array => [$row->createdTs, $row->kind], $window->events),
            ]);
        };
        $assertOrdinary();
        Database::sql('UPDATE hilos_analytics_visit_slice SET started_ts = 1 WHERE snapshot_id = ? AND valid_from_ts >= 5', [$prior->id]);
        self::assertSame(2, Database::affectedRows());
        $surviving = $expected;
        $surviving[1][2] = $surviving[2][2] = 1;
        if ($damageOpening) {
            Database::sql('UPDATE hilos_analytics_visit_slice SET ended_ts = 0 WHERE snapshot_id = ? AND valid_from_ts = 0', [$prior->id]);
            self::assertSame(1, Database::affectedRows());
            $surviving[0][7] = 0;
        }
        self::assertSame([3, $surviving], [$prior->cubeSliceCount, self::sliceRows($prior->id)]);
        Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES (?, 1)', [AnalyticsVisitInputBatch::SESSION]);
        $pass = AnalyticsVisitPublisher::start($writer, 70_000);
        if ($damageOpening) {
            self::assertIntervalReplacementRefused($pass);
        } else {
            self::assertSame(AnalyticsVisitStep::More, $pass->step());
        }
        $stillPublished = $reader->read();
        $head = Hilos::$db->analyticsVisitHeads[1];
        $visible = $stillPublished->snapshots[1];
        $selected = $versions->publishedMarker($head);
        self::assertSame([
            'ready', $published->publishedGeneration, $published->throughInputId, 70_000,
            $published->publishedGeneration, $published->throughInputId, 70_000, $marker->id, 0, $prior->id, 3, $surviving,
        ], [
            $stillPublished->state, $stillPublished->publishedGeneration, $stillPublished->throughInputId, $stillPublished->coveredThroughTs,
            $head->publishedGeneration, $head->throughInputId, $head->coveredThroughTs, $selected?->id, $selected?->cubeSliceCount,
            $visible->id, $visible->cubeSliceCount, self::sliceRows($visible->id),
        ]);
        self::assertNull($versions->marker($pass->buildGeneration));
        $assertOrdinary();
        if ($damageOpening) {
            self::assertSame('failed', $head->phase);
            self::assertNull($visible->untilGeneration);
            return;
        }

        $staged = $versions->forSession(1, $pass->buildGeneration);
        $stagedRows = self::rowsAtSnapshot($expected, $staged->id);
        self::assertSame([3, $stagedRows], [$staged->cubeSliceCount, self::sliceRows($staged->id)]);
        self::assertSame([$stagedRows[1]], self::rowsAtTime($stagedRows, 10));
        self::assertSame([$stagedRows[2]], self::rowsAtTime($stagedRows, 30));
        self::assertSame(AnalyticsVisitStep::Published, $pass->step());
        $whole = $reader->read();
        $active = $whole->snapshots[1];
        self::assertSame([$pass->buildGeneration, 70_000, 0, $staged->id, 3, $stagedRows], [
            $whole->publishedGeneration, $whole->coveredThroughTs, $versions->marker($pass->buildGeneration)?->cubeSliceCount,
            $active->id, $active->cubeSliceCount, self::sliceRows($active->id),
        ]);
        $assertOrdinary();
        self::complete($pass, false);
        self::assertSame([], self::sliceRows($prior->id));
        self::assertSame([], iterator_to_array(Hilos::$db->analyticsVisitRecords->forSnapshot($prior->id)));
        self::assertFalse(isset($versions[$prior->id]));

        Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES (?, 1)', [AnalyticsVisitInputBatch::SESSION]);
        self::complete(AnalyticsVisitPublisher::start($writer, 70_000));
        $repeat = $reader->read()->snapshots[1];
        self::assertSame([3, self::rowsAtSnapshot($expected, $repeat->id)], [$repeat->cubeSliceCount, self::sliceRows($repeat->id)]);
        $assertOrdinary();
        self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
    }

    /** A view can match the old visit without replacing its unknown participant evidence. */
    public function testReplacementRetainsLegacyLossOnTheSharedAnchor(): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        $this->load('original', [
            AnalyticsJournalRecord::wsConnectionOpen('tab', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('tab', 'main', null, null, 0),
            AnalyticsJournalRecord::wsConnectionClose('tab', 1000),
            AnalyticsJournalRecord::pageSessionOpen(self::PAGE, 'tab', 'home', null, 20,
                new AnalyticsPageView(self::OPENING, AnalyticsPageViewKind::Open, 0)),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        Database::sql("UPDATE hilos_analytics_visit_record SET participant_kind = 'guest'");
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL');
        self::complete(AnalyticsVisitPublisher::start($writer));
        $prior = $reader->read();
        $record = $prior->records[1][0];
        $anchors = $prior->anchors[$record->id];
        self::assertSame([2, 'guest', [[1, 0, 1000]]], [
            $prior->publishedGeneration, $record->participantKind,
            array_map(static fn ($row): array => [$row->connectionId, $row->startedTs, $row->lastPresentTs], $anchors),
        ]);
        $loss = new VisitSlice(1, 0, 0, null, 'unknown', 'open', null, null, null, true);
        self::assertSame([(array)$loss], self::lossRows($reader, 2, 500));
        $input = $this->load('later view', [AnalyticsJournalRecord::pageSessionOpen(self::SECOND, 'tab', 'other', null, 800,
            new AnalyticsPageView(self::OPENING, AnalyticsPageViewKind::Open, 0))]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $next = $reader->read();
        self::assertSame([3, $input, 1], [$next->publishedGeneration, $next->throughInputId, $next->records[1][0]->visitNo]);
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 2));
        self::assertSame([(array)$loss], self::lossRows($reader, 3, 500));
        self::assertSame([(array)$loss], self::lossRows($reader, 3, 500, -1));
        self::complete(AnalyticsVisitPublisher::start(self::writer(2)), false);
        self::assertSame([(array)$loss], self::lossRows($reader, 3, 500));
    }

    /**
     * @param bool $recover Whether a damaged count needs to recover the dated loss on its ordinary opening
     * @param ?string $damage An additional discrepancy in the surviving witness
     * @param bool $splitRecovery Whether the first stored event divides the reconstructed open state
     */
    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([true, 'unsupported opening'])]
    #[TestWith([true, 'competing opening'])]
    #[TestWith([true, 'contradictory end'])]
    #[TestWith([true, null, true])]
    #[TestWith([true, 'different exact end', true])]
    public function testDatedLossSurvivesAReplacementWithOrWithoutItsSource(
        bool $recover,
        ?string $damage = null,
        bool $splitRecovery = false,
    ): void {
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        $opening = [
            AnalyticsJournalRecord::wsConnectionOpen('tab', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('tab', 'main', null, null, 0),
            AnalyticsJournalRecord::wsConnectionClose('tab', 1000),
            AnalyticsJournalRecord::wsConnectionOpen('lost', null, 100, self::OPENING),
            AnalyticsJournalRecord::wsConnectionAttach('lost', 'main', null, null, 100),
            AnalyticsJournalRecord::wsRunEnd(self::OPENING, 200),
        ];
        if ($recover) {
            $attemptAt = $splitRecovery ? 500 : 10;
            array_push($opening,
                AnalyticsJournalRecord::userAction(self::FIRST, 'tab', null, 'edit', null, $attemptAt),
                AnalyticsJournalRecord::actionActor(
                    new AnalyticsActionActor(self::FIRST, AnalyticsActionActorKind::Account, 9, null, $attemptAt),
                ),
            );
            if ($splitRecovery) {
                $opening[] = AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                    'main', 9, null, 8, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, -1,
                ));
            }
        } else {
            array_push($opening,
                AnalyticsJournalRecord::wsConnectionOpen('return', null, 2000),
                AnalyticsJournalRecord::wsConnectionAttach('return', 'main', null, null, 2000),
                AnalyticsJournalRecord::wsConnectionClose('return', 3000),
            );
        }
        $originalInput = $this->load('original loss', $opening);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $published = $reader->read();
        $prior = $published->snapshots[1];
        $group = $recover ? 'signed_in' : 'unknown';
        $loss = new VisitSlice(1, 0, 100, null, $group, 'open', null, null, null, true);
        self::assertSame([(array)$loss], self::lossRows($reader, 1, 500));
        self::assertSame($splitRecovery ? 3 : ($recover ? 4 : 5), $prior->cubeSliceCount);
        if ($splitRecovery) {
            $reconstruction = new AnalyticsVisitStoredPlan($published->records[1][0]);
            self::assertSame([
                (array)new VisitSlice(1, 0, 0, 500, 'unknown', 'open', null, null, null, false),
                (array)new VisitSlice(1, 0, 500, 1000, 'signed_in', 'open', null, null, null, false),
                (array)new VisitSlice(1, 0, 1000, null, 'signed_in', 'closed', 1000, null, null, false),
            ], array_map(static fn (VisitSlice $slice): array => (array)$slice, $reconstruction->slices(1)));
        }
        if ($recover) {
            Database::sql('DELETE FROM hilos_analytics_visit_slice WHERE snapshot_id = ? AND valid_from_ts = ?', [
                $prior->id, $splitRecovery ? 0 : 10,
            ]);
            self::assertSame(1, Database::affectedRows());
            if ($damage === 'unsupported opening') {
                Database::sql('UPDATE hilos_analytics_visit_slice SET started_ts = 50 WHERE snapshot_id = ? AND valid_from_ts = 100',
                    [$prior->id]);
            } elseif ($damage === 'competing opening') {
                Database::sql('UPDATE hilos_analytics_visit_slice SET visit_seq = 2 WHERE snapshot_id = ? AND valid_from_ts = 1000',
                    [$prior->id]);
            } elseif ($damage === 'contradictory end') {
                Database::sql('UPDATE hilos_analytics_visit_slice SET ended_ts = 90 WHERE snapshot_id = ? AND valid_from_ts = 100',
                    [$prior->id]);
            } elseif ($damage === 'different exact end') {
                Database::sql(
                    'UPDATE hilos_analytics_visit_slice SET ended_ts = 1100, valid_from_ts = 1100 WHERE snapshot_id = ? AND valid_from_ts = 1000',
                    [$prior->id],
                );
            }
            if ($damage !== null) {
                self::assertSame(1, Database::affectedRows());
            }
            $damaged = $reader->readSlices(1, 1, 500);
            self::assertSame(['unavailable', [], null], [$damaged->state, $damaged->rows, $damaged->next]);
            $input = $this->load('new view', [
                AnalyticsJournalRecord::pageSessionOpen(self::PAGE, 'tab', 'home', null, 900,
                    new AnalyticsPageView(self::OPENING, AnalyticsPageViewKind::Open, 0)),
                AnalyticsJournalRecord::wsConnectionClose('lost', 200),
            ]);
        } else {
            Database::sql('DELETE FROM hilos_analytics_ws_connection');
            self::assertSame(3, Database::affectedRows());
            $input = $this->load('independent source', [
                AnalyticsJournalRecord::wsConnectionOpen('new', null, 2500),
                AnalyticsJournalRecord::wsConnectionAttach('new', 'main', null, null, 2500),
                AnalyticsJournalRecord::wsConnectionClose('new', 2600),
            ]);
        }
        self::assertGreaterThan($originalInput, $input);
        $pass = AnalyticsVisitPublisher::start($writer);
        if ($damage === 'contradictory end') {
            self::assertIntervalReplacementRefused($pass);
            $visible = $reader->read();
            self::assertSame(['ready', 'failed', 1, $originalInput, $prior->id, 1], [
                $visible->state, $visible->phase, $visible->publishedGeneration, $visible->throughInputId, $visible->snapshots[1]->id,
                $visible->visitCount,
            ]);
            self::assertEquals($published->records, $visible->records);
            foreach ([null, -1] as $from) {
                $page = $reader->readSlices(1, 1, 500, fromTs: $from);
                self::assertSame(['unavailable', [], null], [$page->state, $page->rows, $page->next]);
            }
            return;
        }
        self::complete($pass);
        $next = $reader->read();
        self::assertSame(['ready', 2, $input, 1], [$next->state, $next->publishedGeneration, $next->throughInputId, $next->visitCount]);
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 1));
        if ($damage === 'different exact end') {
            $prefix = (array)new VisitSlice(2, 0, 0, 100, 'signed_in', 'open', null, null, null, false);
            $open = (array)new VisitSlice(2, 0, 100, null, 'signed_in', 'open', null, null, null, true);
            $closed = (array)new VisitSlice(2, 0, 1000, null, 'signed_in', 'closed', 1000, null, null, false);
            $lateDispute = (array)new VisitSlice(1, 0, 1100, null, 'signed_in', 'undecided', null, 1100, 1100, true);
            foreach ([999, 1000, 1099, 1100, 1101] as $at) {
                $point = match (true) {
                    $at < 1000 => [$open],
                    $at < 1100 => [$closed],
                    default => [$closed, $lateDispute],
                };
                $stream = $at < 1000 ? [$prefix, $open] : [$prefix, [...$open, 'validUntilTs' => 1000], ...$point];
                self::assertSame($point, self::lossRows($reader, 2, $at), "R=$at point");
                self::assertSame($stream, self::lossRows($reader, 2, $at, -1), "R=$at stream");
            }
            self::assertSame([1000, [500, 900]], [
                $next->records[1][0]->endedTs,
                array_map(static fn ($event): int => $event->createdTs, $next->events[$next->records[1][0]->id]),
            ]);
            return;
        }
        if ($damage !== null) {
            $competing = $damage === 'competing opening';
            self::assertSame([
                (array)new VisitSlice($competing ? 3 : 2, 0, 10, null, 'signed_in', 'open', null, null, null, false),
                (array)new VisitSlice(1, $competing ? 0 : 50, 100, null, 'signed_in', 'undecided', null, null, null, true),
            ], self::lossRows($reader, 2, 500));
            return;
        }
        $expected = $recover ? $loss : new VisitSlice(1, 0, 100, null, 'unknown', 'undecided', null, null, null, true);
        self::assertSame([(array)$expected], self::lossRows($reader, 2, 500));
        if ($splitRecovery) {
            $this->assertRecoveredLossAcrossGroupProof($reader, $next, $loss);
            return;
        }
        $prefix = self::lossRows($reader, 2, 99);
        $stream = self::lossRows($reader, 2, 500, -1);
        $throughClose = self::lossRows($reader, 2, 1000, -1);
        self::assertSame($recover ? [
            (array)new VisitSlice(1, 0, 10, null, 'signed_in', 'open', null, null, null, false),
        ] : [], $prefix);
        self::assertSame($recover ? [
            (array)new VisitSlice(1, 0, 0, 10, 'unknown', 'open', null, null, null, false),
            (array)new VisitSlice(1, 0, 10, 100, 'signed_in', 'open', null, null, null, false),
            (array)new VisitSlice(1, 0, 100, 1000, 'signed_in', 'open', null, null, null, true),
            (array)new VisitSlice(1, 0, 1000, null, 'signed_in', 'closed', 1000, null, null, true),
        ] : [
            (array)new VisitSlice(1, 0, 100, 1000, 'unknown', 'undecided', null, null, null, true),
            (array)new VisitSlice(1, 0, 1000, null, 'unknown', 'undecided', null, 1000, 1000, true),
        ], $throughClose);
        if (!$recover) {
            self::assertSame([
                (array)new VisitSlice(1, 0, 100, 1000, 'unknown', 'undecided', null, null, null, true),
                (array)new VisitSlice(1, 0, 1000, 2000, 'unknown', 'undecided', null, 1000, 1000, true),
            ], self::lossRows($reader, 2, 2000, 99));
            self::assertSame([], self::lossRows($reader, 2, 2000));
        }
        self::complete(AnalyticsVisitPublisher::start(self::writer(2)), false);
        self::assertSame($stream, self::lossRows($reader, 2, 500, -1));
    }

    /** Two distinct ordinary records starting at the same instant cannot absorb a surviving row by opening alone. */
    public function testDamagedLossKeepsItsDisputeWithTwoReconstructedOpenings(): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        $originalInput = $this->load('original loss after identity changes', [
            AnalyticsJournalRecord::wsConnectionOpen('tab', null, -10),
            AnalyticsJournalRecord::wsConnectionAttach('tab', 'main', null, null, -10),
            AnalyticsJournalRecord::wsConnectionClose('tab', 1000),
            AnalyticsJournalRecord::wsConnectionOpen('lost', null, 100, self::OPENING),
            AnalyticsJournalRecord::wsConnectionAttach('lost', 'main', null, null, 100),
            AnalyticsJournalRecord::wsRunEnd(self::OPENING, 200),
            AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                'main', 9, null, 8, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, -11,
            )),
            AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                'main', 9, null, 8, AnalyticsPersonEvent::SIGN_OUT, null, null, null, null, 0,
            )),
            AnalyticsJournalRecord::userAction(self::SECOND, 'tab', null, 'edit', null, 0),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(self::SECOND, AnalyticsActionActorKind::Guest, null, null, 0)),
            AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                'main', 11, null, 10, AnalyticsPersonEvent::SIGN_IN, null, null, null, null, 0,
            )),
            AnalyticsJournalRecord::userAction(self::FIRST, 'tab', null, 'edit', null, 500),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(self::FIRST, AnalyticsActionActorKind::Account, 11, null, 500)),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $prior = $reader->read();
        self::assertSame([[-10, 0], [0, 0], [0, 1000]], array_map(
            static fn ($record): array => [$record->startedTs, $record->endedTs],
            $prior->records[1],
        ));
        self::assertSame([
            (array)new VisitSlice(3, 0, 100, null, 'signed_in', 'open', null, null, null, true),
        ], array_slice(self::lossRows($reader, 1, 500), -1));
        // Remove the early rows. Both ordinary records opened at zero still supply their own basis.
        Database::sql('DELETE FROM hilos_analytics_visit_slice WHERE snapshot_id = ? AND valid_from_ts = 0', [$prior->snapshots[1]->id]);
        self::assertSame(3, Database::affectedRows());
        $damaged = $reader->readSlices(1, 1, 500);
        self::assertSame(['unavailable', [], null], [$damaged->state, $damaged->rows, $damaged->next]);
        $input = $this->load('new view and exact close', [
            AnalyticsJournalRecord::pageSessionOpen(self::PAGE, 'tab', 'home', null, 900,
                new AnalyticsPageView(self::OPENING, AnalyticsPageViewKind::Open, 0)),
            AnalyticsJournalRecord::wsConnectionClose('lost', 200),
        ]);
        self::assertGreaterThan($originalInput, $input);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $next = $reader->read();
        self::assertSame([2, $input, 3], [$next->publishedGeneration, $next->throughInputId, $next->visitCount]);
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(1, 1));
        self::assertSame([[-10, 0], [0, 0], [0, 1000]], array_map(
            static fn ($record): array => [$record->startedTs, $record->endedTs],
            $next->records[1],
        ));
        $prefix = (array)new VisitSlice(2, -10, -10, 0, 'signed_in', 'open', null, null, null, false);
        $closed = (array)new VisitSlice(2, -10, 0, null, 'signed_in', 'closed', 0, null, null, false);
        $guest = (array)new VisitSlice(3, 0, 0, null, 'guest', 'closed', 0, null, null, false);
        $open = (array)new VisitSlice(4, 0, 0, null, 'signed_in', 'open', null, null, null, false);
        $dispute = (array)new VisitSlice(1, 0, 100, null, 'signed_in', 'undecided', null, null, null, true);
        $atClose = (array)new VisitSlice(4, 0, 1000, null, 'signed_in', 'closed', 1000, null, null, false);
        $disputedClose = (array)new VisitSlice(1, 0, 1000, null, 'signed_in', 'undecided', null, 1000, 1000, true);
        foreach ([99, 100, 500, 999, 1000, 1001] as $at) {
            $point = [$closed, $guest, $open];
            $stream = [$prefix, ...$point];
            if ($at >= 1000) {
                $point = [$closed, $guest, $disputedClose, $atClose];
                $stream = [
                    $prefix, $closed, $guest, [...$open, 'validUntilTs' => 1000], [...$dispute, 'validUntilTs' => 1000],
                    $disputedClose, $atClose,
                ];
            } elseif ($at >= 100) {
                $point[] = $dispute;
                $stream[] = $dispute;
            }
            self::assertSame($point, self::lossRows($reader, 2, $at), "R=$at point");
            self::assertSame($stream, self::lossRows($reader, 2, $at, -11), "R=$at stream");
        }
    }

    /**
     * @param AnalyticsVisitPublicationReader $reader Reader after replacement
     * @param AnalyticsVisitPublication $publication Ordinary result of the replacement
     * @param VisitSlice $loss Preserved state across the reconstructed group boundary
     */
    private function assertRecoveredLossAcrossGroupProof(
        AnalyticsVisitPublicationReader $reader,
        AnalyticsVisitPublication $publication,
        VisitSlice $loss,
    ): void {
        $record = $publication->records[1][0];
        self::assertSame([1, 'account', 1000, [500, 900]], [
            $record->visitNo, $record->participantKind, $record->endedTs,
            array_map(static fn ($event): int => $event->createdTs, $publication->events[$record->id]),
        ]);
        $closed = (array)new VisitSlice(1, 0, 1000, null, 'signed_in', 'closed', 1000, null, null, true);
        $stream = [
            (array)new VisitSlice(1, 0, 0, 100, 'signed_in', 'open', null, null, null, false),
            (array)new VisitSlice(1, 0, 100, 1000, 'signed_in', 'open', null, null, null, true),
            $closed,
        ];
        $assertRows = static function () use ($reader, $loss, $closed, $stream): void {
            foreach ([100, 499, 500, 999] as $at) {
                self::assertSame([(array)$loss], self::lossRows($reader, 2, $at));
            }
            self::assertSame([$closed], self::lossRows($reader, 2, 1000));
            self::assertSame($stream, self::lossRows($reader, 2, 1000, -1));
        };
        $assertRows();
        self::complete(AnalyticsVisitPublisher::start(self::writer(2)), false);
        $assertRows();
    }

    /** @return list<array<string, mixed>> Full state fields visible in the expected publication */
    private static function lossRows(AnalyticsVisitPublicationReader $reader, int $generation, int $at, ?int $from = null): array
    {
        $page = $reader->readSlices(1, $generation, $at, fromTs: $from);
        self::assertSame(['ready', 1, $generation, null], [$page->state, $page->attempt, $page->publishedGeneration, $page->next]);
        return array_map(static fn ($row): array => (array)$row->slice, $page->rows);
    }

    /** Loss of both source clips and events leaves dated evidence without an ordinary recipient. */
    public function testSplitKeepsAViewSeparateFromParticipantProofWithoutOrdinaryLinks(): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $this->loadVisitWithActionAndView(0, 5);
        self::complete(AnalyticsVisitPublisher::start($writer, 70_000));
        $old = $reader->read();
        $previous = $old->snapshots[1];
        $marker = $versions->marker($old->publishedGeneration);
        $publishedRows = [
            [$previous->id, 1, 0, 0, 5, 'unknown', 'open', null, null, null, false],
            [$previous->id, 1, 0, 5, 30, 'guest', 'open', null, null, null, false],
            [$previous->id, 1, 0, 30, null, 'guest', 'closed', 30, null, null, false],
        ];
        self::assertSame([3, $publishedRows], [$previous->cubeSliceCount, self::sliceRows($previous->id)]);
        self::assertSame([[1, 1, 0, 30, 'closed', [self::FIRST, null]]], $this->visits(1));
        Database::sql('DELETE FROM hilos_analytics_user_action');
        Database::sql('DELETE FROM hilos_analytics_page_session');
        Database::sql('DELETE FROM hilos_analytics_ws_connection');
        $this->load('independent connection', [
            AnalyticsJournalRecord::wsConnectionOpen('new', null, 12),
            AnalyticsJournalRecord::wsConnectionAttach('new', 'main', null, null, 12),
            AnalyticsJournalRecord::wsConnectionClose('new', 20),
        ]);

        $pass = AnalyticsVisitPublisher::start($writer, 70_000);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        $stage = $versions->forSession(1, $pass->buildGeneration);
        $expected = [
            [$stage->id, 1, 0, 5, 30, 'guest', 'undecided', null, null, null, true],
            [$stage->id, 1, 0, 30, null, 'guest', 'undecided', null, 30, 30, true],
            [$stage->id, 2, 12, 12, 20, 'unknown', 'open', null, null, null, false],
            [$stage->id, 2, 12, 20, null, 'unknown', 'closed', 20, null, null, false],
        ];
        $head = Hilos::$db->analyticsVisitHeads[1];
        $selected = $versions->publishedMarker($head);
        $visible = $versions->forSession(1, $old->publishedGeneration);
        self::assertSame([$old->publishedGeneration, 70_000, $marker->id, 0, $previous->id, 3, $publishedRows], [
            $head->publishedGeneration, $head->coveredThroughTs, $selected?->id, $selected?->cubeSliceCount,
            $visible?->id, $visible?->cubeSliceCount, self::sliceRows($previous->id),
        ]);
        self::assertNull($versions->marker($pass->buildGeneration));
        $rows = self::sliceRows($stage->id);
        self::assertSame([4, $expected], [$stage->cubeSliceCount, $rows]);
        self::assertSame([$expected[0]], self::rowsAtTime($rows, 10));
        self::assertSame([$expected[0], $expected[2]], self::rowsAtTime($rows, 12));

        self::assertSame(AnalyticsVisitStep::Published, $pass->step());
        $whole = $reader->read();
        $active = $whole->snapshots[1];
        self::assertSame([$pass->buildGeneration, 70_000, 0, $stage->id, 4, $expected], [
            $whole->publishedGeneration, $whole->coveredThroughTs, $versions->marker($pass->buildGeneration)?->cubeSliceCount,
            $active->id, $active->cubeSliceCount, self::sliceRows($active->id),
        ]);
        $readBrowser = static fn (int $sessionId): array => ['browser' => 'Browser ' . $sessionId];
        $retired = $reader->readVisit(1, $readBrowser);
        self::assertSame(['ready', null], [$retired->publication->state, $retired->visit]);
        $retiredEvents = $reader->readVisitEvents(1, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 10, null, $readBrowser);
        self::assertSame(['ready', null, []], [$retiredEvents->publication->state, $retiredEvents->total, $retiredEvents->events]);
        self::assertSame([[2, 0, 12, 20, 'closed', []]], $this->visits(1));
        $window = $reader->readVisitEvents(2, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 10, null, $readBrowser);
        self::assertSame(['ready', 0, true, []], [
            $window->publication->state, $window->total?->totalCount, $window->total?->totalExact, $window->events,
        ]);
        self::complete($pass, false);
        self::assertSame([], self::sliceRows($previous->id));
        self::assertSame([], iterator_to_array(Hilos::$db->analyticsVisitRecords->forSnapshot($previous->id)));
        self::assertFalse(isset($versions[$previous->id]));
        self::assertSame([4, $expected], [$reader->read()->snapshots[1]->cubeSliceCount, self::sliceRows($active->id)]);

        Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES (?, 1)', [AnalyticsVisitInputBatch::SESSION]);
        self::complete(AnalyticsVisitPublisher::start($writer, 70_000));
        $repeat = $reader->read()->snapshots[1];
        self::assertSame([4, self::rowsAtSnapshot($expected, $repeat->id)], [$repeat->cubeSliceCount, self::sliceRows($repeat->id)]);
        self::assertSame([[2, 0, 12, 20, 'closed', []]], $this->visits(1));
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
        if (!$merge) {
            $empty = $versions->forSession(1, 3);
            self::assertSame(0, $empty->cubeSliceCount);
            self::assertSame([], self::sliceRows($empty->id));
        }
        $target = $versions->forSession(2, 3);
        self::assertSame(2, $target->cubeSliceCount);
        self::assertSame([
            [$target->id, 1, 0, 0, 50, 'unknown', 'open', null, null, null, false],
            [$target->id, 1, 0, 50, null, 'unknown', 'closed', 50, null, null, false],
        ], self::sliceRows($target->id));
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

        // The next group replaces both versions with the same counts but different intervals.
        Database::sql('UPDATE hilos_analytics_ws_connection SET browser_session_id = 500 WHERE id = 1');
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (501, 'other', 'west', -10, 0)");
        Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id, target_session_id) VALUES (?, 501, 500)',
            [AnalyticsVisitInputBatch::MOVE]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $moved = $versions->forSession(500, 3);
        $other = $versions->forSession(501, 3);
        self::assertSame([3, 3, 2, 2], [$moved->fromGeneration, $other->fromGeneration, $moved->cubeSliceCount, $other->cubeSliceCount]);
        self::assertSame([
            [$moved->id, 1, 0, 0, 100, 'unknown', 'open', null, null, null, false],
            [$moved->id, 1, 0, 100, null, 'unknown', 'closed', 100, null, null, false],
        ], self::sliceRows($moved->id));
        self::assertSame([
            [$other->id, 1, -10, -10, 0, 'unknown', 'open', null, null, null, false],
            [$other->id, 1, -10, 0, null, 'unknown', 'closed', 0, null, null, false],
        ], self::sliceRows($other->id));
    }

    /** A missing interval rolls back its record, siblings and version before the predecessor closes. */
    public function testTheGroupChecksTheStoredSliceCountBeforeClosingThePredecessor(): void
    {
        $writer = self::writer();
        $this->load('tab', [
            AnalyticsJournalRecord::wsConnectionOpen('tab', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('tab', 'first', null, null, 0),
            AnalyticsJournalRecord::wsConnectionClose('tab', 20),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $reader = new AnalyticsVisitPublicationReader();
        $previous = $reader->read();
        $old = $previous->snapshots[1];
        $before = self::sliceRows($old->id);
        self::assertCount(2, $before);
        $this->load('correction', [AnalyticsJournalRecord::wsConnectionClose('tab', 10)]);
        $slices = Hilos::$db->analyticsVisitSlices;
        $inserted = [];
        $slices->actions->setCreateDbItemCallback(static function (ObjectAnalyticsVisitSlice $object) use ($slices, &$inserted): AnalyticsVisitSlice {
            $row = $slices[$object->id];
            $inserted[] = $row->id;
            if ($row->endedTs === 10) {
                self::assertSame(2, $slices->countForSnapshot($row->snapshotId));
                self::assertSame(2, Hilos::$db->analyticsVisitSnapshots[$row->snapshotId]->cubeSliceCount);
                self::assertSame(1, iterator_count(Hilos::$db->analyticsVisitRecords->forSnapshot($row->snapshotId)));
                self::assertSame(2, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_slice', index: self::PEER)->field('n'));
                $row->actions->delete();
            }
            return $row;
        });
        $pass = AnalyticsVisitPublisher::start($writer);
        try {
            $pass->step();
            self::fail('A short set of intervals was accepted.');
        } catch (ValidationException $failure) {
            self::assertStringContainsString('slice count', $failure->getMessage());
        }
        self::assertFalse(Database::hasOpenTransactions());
        self::assertCount(2, $inserted);
        self::assertSame([], Hilos::$db->analyticsVisitSnapshots->stagedSessions(2, 0));
        $visible = $reader->read();
        self::assertSame(['failed', 1, $old->id, null], [
            $visible->phase, $visible->publishedGeneration, $visible->snapshots[1]->id, $visible->snapshots[1]->untilGeneration,
        ]);
        self::assertSame($previous->records[1][0]->toArray(), $visible->records[1][0]->toArray());
        self::assertSame($before, self::sliceRows($old->id));
        self::assertSame(2, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_slice', index: self::PEER)->field('n'));
        self::assertSame(1, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_record', index: self::PEER)->field('n'));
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

    /**
     * Each cleanup loses its cursor. When the actor set fits, intervals use the rest of the same portion.
     *
     * @param int $actorCount Published actor count before the next input
     */
    #[TestWith([501])]
    #[TestWith([495])]
    public function testTraceCleanupResumesWithoutTouchingThePublishedSet(int $actorCount): void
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
            SELECT 1, seq, ?, 0 FROM seq_1_to_501 WHERE seq <= ?', [AnalyticsPersonEvent::PAGE_OPEN, $actorCount]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        self::assertTraceSet($reader->read()->snapshots[1], null);
        $this->load('return', [
            AnalyticsJournalRecord::wsConnectionOpen('later', null, 90_000),
            AnalyticsJournalRecord::wsConnectionAttach('later', 'first', null, null, 90_000),
            AnalyticsJournalRecord::wsConnectionClose('later', 91_000),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $old = $reader->read()->snapshots[1];
        self::assertTraceSet($old, range(1, $actorCount));
        self::assertSame(2, iterator_count(Hilos::$db->analyticsVisitHolds->forSnapshot($old->id)));

        $this->load('late', [AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
            'first', $actorCount + 1, null, null, AnalyticsPersonEvent::PAGE_OPEN, null, 'home', null, null, 5,
        ))]);
        $interrupted = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $interrupted->step());
        $future = $versions->forSession(1, 3);
        self::assertTraceSet($future, range(1, $actorCount + 1));
        self::assertSame(2, iterator_count(Hilos::$db->analyticsVisitHolds->forSnapshot($future->id)));
        $futureSlices = self::sliceRows($future->id);
        $oldSlices = self::sliceRows($old->id);
        self::assertGreaterThan(2, count($futureSlices));
        self::assertGreaterThan(3, count($oldSlices));
        self::assertNull($versions->marker(3));
        self::assertSame($old->id, $reader->read()->snapshots[1]->id);
        self::assertTraceSet($reader->read()->snapshots[1], range(1, $actorCount));

        $recover = AnalyticsVisitPublisher::start(self::writer(2));
        self::assertSame(AnalyticsVisitStep::More, $recover->step());
        self::assertSame(0, iterator_count(Hilos::$db->analyticsVisitHolds->forSnapshot($future->id)));
        self::assertSame(array_slice(range(1, $actorCount + 1), 498), self::storedActors($future->id));
        self::assertSame(array_slice($futureSlices, max(0, 498 - ($actorCount + 1))), self::sliceRows($future->id));
        self::assertArrayHasKey($future->id, $versions);
        self::assertSame($oldSlices, self::sliceRows($old->id));
        self::assertSame(3, $reader->read()->snapshots[1]->untilGeneration);
        self::assertTraceSet($reader->read()->snapshots[1], range(1, $actorCount));
        $resume = AnalyticsVisitPublisher::start(self::writer(3));
        self::assertSame(AnalyticsVisitStep::More, $resume->step());
        self::assertSame([], self::storedActors($future->id));
        self::assertSame([], self::sliceRows($future->id));
        self::assertArrayNotHasKey($future->id, $versions);
        self::assertSame(AnalyticsVisitStep::More, $resume->step());
        self::assertNull($reader->read()->snapshots[1]->untilGeneration);
        do {
            $step = $resume->step();
        } while ($step === AnalyticsVisitStep::More);
        self::assertSame(AnalyticsVisitStep::Published, $step);
        $current = $reader->read()->snapshots[1];
        self::assertNotSame($old->id, $current->id);
        self::assertTraceSet($current, range(1, $actorCount + 1));
        self::assertSame(range(1, $actorCount), self::storedActors($old->id));
        self::assertSame(AnalyticsVisitStep::More, $resume->step());
        self::assertSame(array_slice(range(1, $actorCount), 498), self::storedActors($old->id));
        self::assertSame(array_slice($oldSlices, max(0, 498 - $actorCount)), self::sliceRows($old->id));
        self::assertArrayHasKey($old->id, $versions);
        self::assertTraceSet($reader->read()->snapshots[1], range(1, $actorCount + 1));
        self::complete(AnalyticsVisitPublisher::start(self::writer(4)), false);
        self::assertArrayNotHasKey($old->id, $versions);
        self::assertSame([], self::storedActors($old->id));
        self::assertSame($current->id, $reader->read()->snapshots[1]->id);
        self::assertTraceSet($reader->read()->snapshots[1], range(1, $actorCount + 1));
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
        $published = $versions->forSession(1, 4);
        $before = self::sliceRows($published->id);
        self::assertCount(2, $before);

        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (1, 'earlier', 'west', -80000, -70000), (1, 'uncertain', 'west', 10, NULL), (1, 'later', 'west', 70000, 70010)");
        Database::sql('INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id) VALUES (8, ?, 1)', [AnalyticsVisitInputBatch::SESSION]);
        $affected = [
            [2, 0, 0, 10, 'signed_in', 'open', null, null, null, false],
            [2, 0, 10, 100, 'signed_in', 'open', null, null, null, true],
            [2, 0, 100, null, 'signed_in', 'uncertain', null, 100, null, true],
            [3, 70_000, 70_000, 70_010, 'signed_in', 'undecided', null, null, null, true],
            [3, 70_000, 70_010, null, 'signed_in', 'undecided', 70_010, 70_010, 70_010, true],
        ];
        $replacement = self::writer(3);
        $dispute = AnalyticsVisitPublisher::start($replacement);
        $versions->setItemActionsClass(VisitObservedClosureActions::class);
        VisitObservedClosureActions::$onClose = static function () use ($affected): void {
            self::assertSame(1002, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_hold WHERE visit_no = 2')->field('n'));
            self::assertSame([], Database::sql('SELECT id FROM hilos_analytics_visit_hold', index: self::PEER)->rows());
            self::assertSame(4, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
            self::assertSame(5, Hilos::$db->analyticsVisitSnapshots->forSession(1, 4)->untilGeneration);
            $future = Hilos::$db->analyticsVisitSnapshots->forSession(1, 5);
            self::assertSame(7, $future->cubeSliceCount);
            self::assertSame(array_map(
                static fn (array $row): array => [$future->id, ...$row], $affected,
            ), array_slice(self::sliceRows($future->id), -5));
            self::assertSame(2, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_slice', index: self::PEER)->field('n'));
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
        self::assertSame($published->id, $versions->forSession(1, 4)->id);
        self::assertSame($before, self::sliceRows($published->id));
        self::assertSame(2, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_slice', index: self::PEER)->field('n'));
        self::assertSame(3, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        self::assertSame(2, $this->visits(1)[0][0]);

        $interrupted = AnalyticsVisitPublisher::start($replacement);
        self::assertSame(AnalyticsVisitStep::More, $interrupted->step());
        self::assertSame(1002, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_hold', index: self::PEER)->field('n'));
        $reader = new AnalyticsVisitPublicationReader();
        $future = $reader->readSlices(1, 6, 100);
        self::assertSame(['unavailable', [], null], [$future->state, $future->rows, $future->next]);
        $prior = $reader->readSlices(1, 4, 100, fromTs: 0);
        self::assertSame([1, 4, 7, null], self::slicePageCoordinates($prior));
        self::assertSame($before, self::readSliceRows($prior));

        $successor = self::writer(4);
        $recover = AnalyticsVisitPublisher::start($successor);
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

        $whole = $reader->read();
        $current = $whole->snapshots[1];
        $marker = $versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1]);
        self::assertNotNull($marker);
        self::assertSame(['ready', 1, 7, 8, null, 7, 8, 0, 7, 8, 7], [
            $whole->state, $whole->attempt, $whole->publishedGeneration, $whole->throughInputId, $whole->coveredThroughTs,
            $marker->fromGeneration, $marker->observedInputId, $marker->cubeSliceCount,
            $current->fromGeneration, $current->observedInputId, $current->cubeSliceCount,
        ]);
        self::assertNotSame($published->id, $current->id);
        self::assertSame([], self::sliceRows($published->id));
        $rows = array_map(static fn (array $row): array => [$current->id, ...$row], [
            [1, -80_000, -80_000, -70_000, 'unknown', 'open', null, null, null, false],
            [1, -80_000, -70_000, null, 'unknown', 'closed', -70_000, null, null, false],
            ...$affected,
        ]);
        self::assertSame($rows, self::sliceRows($current->id));
        self::assertSame(7, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_slice', index: self::PEER)->field('n'));
        $assertPages = static function () use ($reader, $rows): void {
            foreach ([9, 10, 100, 70_010] as $at) {
                $page = $reader->readSlices(1, 7, $at);
                self::assertSame([1, 7, 8, null], self::slicePageCoordinates($page));
                $expected = self::rowsAtTime($rows, $at);
                foreach ($expected as &$row) {
                    $row[4] = null;
                }
                unset($row);
                self::assertSame($expected, self::readSliceRows($page));
            }
            $stream = $reader->readSlices(1, 7, 70_010, fromTs: 0);
            self::assertSame([1, 7, 8, null], self::slicePageCoordinates($stream));
            self::assertSame(array_slice($rows, 1), self::readSliceRows($stream));
        };
        $assertPages();
        self::complete(AnalyticsVisitPublisher::start($successor), false);
        self::assertSame($marker->id, $versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1])->id);
        self::assertSame($current->id, $reader->read()->snapshots[1]->id);
        $assertPages();
    }

    /** A failed cleanup resumes from the remaining intervals before undoing the abandoned upper bound. */
    public function testInterruptedSliceCleanupKeepsThePublishedVersionUntilTheNextWholePass(): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        Database::sql("INSERT INTO hilos_analytics_browser_session (session_token, first_seen_ts, last_seen_ts) VALUES ('first', 0, 1)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (1, 'first', 'west', 0, 1)");
        self::complete(AnalyticsVisitPublisher::start($writer));
        $old = $reader->read()->snapshots[1];
        $before = [
            [$old->id, 1, 0, 0, 1, 'unknown', 'open', null, null, null, false],
            [$old->id, 1, 0, 1, null, 'unknown', 'closed', 1, null, null, false],
        ];
        self::assertSame($before, self::sliceRows($old->id));
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            SELECT 1, CONCAT('return-', seq), 'west', seq * 2, seq * 2 + 1 FROM seq_1_to_250");
        Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES (?, 1)', [AnalyticsVisitInputBatch::SESSION]);
        $abandoned = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $abandoned->step());
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $future = $versions->forSession(1, 2);
        self::assertSame([2, 502], [$future->fromGeneration, $future->cubeSliceCount]);
        $pending = self::sliceRows($future->id);
        self::assertCount(502, $pending);

        $recovery = AnalyticsVisitPublisher::start(self::writer(2));
        self::assertSame(AnalyticsVisitStep::More, $recovery->step());
        // The record and 251 anchors leave 248 places for intervals in the first transaction.
        self::assertSame(array_slice($pending, 248), self::sliceRows($future->id));
        $slices = Hilos::$db->analyticsVisitSlices;
        $slices->setItemActionsClass(VisitInterruptedSliceRemoval::class);
        try {
            $recovery->step();
            self::fail('Expected the second cleanup portion to fail.');
        } catch (ValidationException $failure) {
            self::assertSame('Stop after deleting an interval.', $failure->getMessage());
        } finally {
            $slices->setItemActionsClass(AnalyticsVisitSliceActions::class);
        }
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame(array_slice($pending, 248), self::sliceRows($future->id));
        $visible = $reader->read();
        self::assertSame([1, $old->id, 2, 1], [
            $visible->publishedGeneration, $visible->snapshots[1]->id, $visible->snapshots[1]->untilGeneration, $visible->records[1][0]->endedTs,
        ]);
        self::assertSame($before, self::sliceRows($old->id));

        $retry = AnalyticsVisitPublisher::start(self::writer(3));
        self::assertSame(AnalyticsVisitStep::More, $retry->step());
        self::assertSame([], self::sliceRows($future->id));
        self::assertSame([], $versions->stagedSessions(2, 0));
        self::assertSame(2, $versions->forSession(1, 1)->untilGeneration);
        self::assertSame(AnalyticsVisitStep::More, $retry->step());
        self::assertNull($versions->forSession(1, 1)->untilGeneration);
        self::assertSame($before, self::sliceRows($old->id));
        self::complete($retry);
        $whole = $reader->read();
        $current = $whole->snapshots[1];
        self::assertSame([4, 1, 1, 501, 502], [
            $whole->publishedGeneration, $whole->visitCount, $whole->records[1][0]->visitNo, $whole->records[1][0]->endedTs, $current->cubeSliceCount,
        ]);
        $expected = [];
        for ($start = 0; $start <= 500; $start += 2) {
            $expected[] = [$current->id, 1, 0, $start, $start + 1, 'unknown', 'open', null, null, null, false];
            $expected[] = [$current->id, 1, 0, $start + 1, $start === 500 ? null : $start + 2, 'unknown', 'closed', $start + 1, null, null, false];
        }
        self::assertSame($expected, self::sliceRows($current->id));
        self::assertSame(502, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_slice', index: self::PEER)->field('n'));
        self::assertSame([], self::sliceRows($old->id));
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

    /** A connection without its opening needs a liveness check but supplies no intervals. */
    public function testLivenessDistinguishesAnUnpreparedVersionFromAnEmptyProjection(): void
    {
        $writer = self::writer();
        Database::sql("INSERT INTO hilos_analytics_browser_session (session_token, first_seen_ts, last_seen_ts) VALUES ('first', 0, 0)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, opened_ts) VALUES (1, 'pending', 0)");
        self::complete(AnalyticsVisitPublisher::start($writer));
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $empty = $versions->forSession(1, 1);
        self::assertSame([true, true, 0, []], [$empty->needsLiveness, $empty->incomplete, $empty->cubeSliceCount, self::sliceRows($empty->id)]);
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL WHERE id = ?', [$empty->id], index: self::PEER);
        self::assertNull($versions->forSession(1, 1)->cubeSliceCount);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $prepared = $versions->forSession(1, 2);
        self::assertNotSame($empty->id, $prepared->id);
        self::assertSame([2, 0, []], [$prepared->fromGeneration, $prepared->cubeSliceCount, self::sliceRows($prepared->id)]);
        self::complete(AnalyticsVisitPublisher::start($writer), false);
        self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->publishedGeneration);
        self::assertSame($prepared->id, $versions->forSession(1, 2)->id);
    }

    /**
     * Keep the ordinary visit and its events while varying the stored projection.
     *
     * @param bool $allExact Whether every stored interval carries an inapplicable exact end
     * @param bool $emptyInterval Whether the signed-in open interval has zero width
     */
    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([false, true])]
    public function testLivenessComparesTheIntervalsEvenWhenTheDeclaredCountMatches(bool $allExact, bool $emptyInterval = false): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        $cutoff = $this->load('tab', [
            AnalyticsJournalRecord::wsConnectionOpen('tab', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('tab', 'first', null, null, 0),
            AnalyticsJournalRecord::userAction(self::FIRST, 'tab', null, 'edit', null, 10),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(self::FIRST, AnalyticsActionActorKind::Account, 9, null, 10)),
        ]);
        Database::sql('UPDATE hilos_analytics_ws_connection SET last_present_ts = 100 WHERE id = 1');
        self::complete(AnalyticsVisitPublisher::start($writer));
        $published = $reader->read();
        $record = $published->records[1][0];
        self::assertSame([1, 'account', 9, 1, 'uncertain'], [
            $record->visitNo, $record->participantKind, $record->userId, $record->actionCount, $record->endKind,
        ]);
        $old = $published->snapshots[1];
        self::assertSame([3, true], [$old->cubeSliceCount, $old->needsLiveness]);
        if ($emptyInterval) {
            $this->checkLivenessRefusesEmptyInterval($writer, $old, $cutoff);
            return;
        }
        if ($allExact) {
            $this->checkLivenessReplacesEveryDamagedEnd($writer, $old, $cutoff);
            return;
        }

        foreach ([
            'UPDATE hilos_analytics_visit_slice SET valid_until_ts = 11 WHERE valid_until_ts = 10',
            'UPDATE hilos_analytics_visit_slice SET valid_from_ts = 11 WHERE valid_from_ts = 10',
            'UPDATE hilos_analytics_visit_slice SET started_ts = -1 WHERE valid_from_ts = 100',
            'UPDATE hilos_analytics_visit_slice SET visit_seq = 2 WHERE valid_from_ts = 100',
            "UPDATE hilos_analytics_visit_slice SET participant_group = 'guest' WHERE valid_from_ts = 100",
            "UPDATE hilos_analytics_visit_slice SET end_kind = 'undecided' WHERE valid_from_ts = 100",
            'UPDATE hilos_analytics_visit_slice SET ended_ts = 100 WHERE valid_from_ts = 100',
            'UPDATE hilos_analytics_visit_slice SET last_present_ts = 99 WHERE valid_from_ts = 100',
            'UPDATE hilos_analytics_visit_slice SET ended_by_ts = 101 WHERE valid_from_ts = 100',
            'UPDATE hilos_analytics_visit_slice SET incomplete = 0 WHERE valid_from_ts = 100',
            'DELETE FROM hilos_analytics_visit_slice WHERE valid_from_ts = 100',
            "INSERT INTO hilos_analytics_visit_slice (snapshot_id, visit_seq, started_ts, valid_from_ts, participant_group, end_kind, incomplete)
                SELECT snapshot_id, 2, 200, 200, 'unknown', 'open', 0 FROM hilos_analytics_visit_slice WHERE valid_from_ts = 100",
        ] as $change) {
            Database::sql($change, index: self::PEER);
            self::assertSame(1, Database::affectedRows(self::PEER), $change);
            self::complete(AnalyticsVisitPublisher::start($writer));
            $whole = $reader->read();
            $version = $whole->snapshots[1];
            self::assertNotSame($old->id, $version->id, $change);
            self::assertSame([$old->fromGeneration + 1, $cutoff, 3, true, false, true, false], [
                $whole->publishedGeneration, $whole->throughInputId, $version->cubeSliceCount, $version->incomplete, $version->undecided,
                $version->needsLiveness, $version->hasProvisional,
            ]);
            self::assertSame(array_slice($record->toArray(), 2), array_slice($whole->records[1][0]->toArray(), 2));
            self::assertSame([
                [$version->id, 1, 0, 0, 10, 'unknown', 'open', null, null, null, false],
                [$version->id, 1, 0, 10, 100, 'signed_in', 'open', null, null, null, false],
                [$version->id, 1, 0, 100, null, 'signed_in', 'uncertain', null, 100, null, true],
            ], self::sliceRows($version->id));
            $old = $version;
        }
        self::complete(AnalyticsVisitPublisher::start($writer), false);
        self::assertSame($old->id, $reader->read()->snapshots[1]->id);
        self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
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

    /**
     * @param bool $damage Whether the held predecessor has lost a slice before the ordinary replacement
     * @param bool $loseWitnesses Whether some holds are also missing from the damaged predecessor
     * @param bool $loseOrdinarySlice Whether a later count discrepancy affects an ordinary slice after hold cleanup
     */
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    #[TestWith([false, false, true])]
    public function testReplacementRecoversEvidenceAcrossCoverageLossOrADamagedCount(
        bool $damage,
        bool $loseWitnesses,
        bool $loseOrdinarySlice = false,
    ): void {
        $writer = self::writer();
        $coverage = 160_010;
        self::complete(AnalyticsVisitPublisher::start($writer, $coverage));
        Database::sql('UPDATE hilos_analytics_visit_head SET next_visit_no = 44');
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL');
        self::seedLegacyHeldVisit();
        self::complete(AnalyticsVisitPublisher::start($writer, $coverage));
        $reader = new AnalyticsVisitPublicationReader();
        $old = $reader->read()->snapshots[4];
        if ($damage) {
            Database::sql('DELETE FROM hilos_analytics_visit_slice WHERE snapshot_id = ? AND valid_from_ts = 100', [$old->id]);
            if ($loseWitnesses) {
                Database::sql('DELETE FROM hilos_analytics_visit_hold WHERE snapshot_id = ? AND connection_id NOT IN (13, 19)', [$old->id]);
            }
        }
        $before = self::legacyHeldSliceRows($old->id);
        if ($damage) {
            array_splice($before, 2, 1);
        }
        self::assertSame([5, $before], [$old->cubeSliceCount, self::sliceRows($old->id)]);
        Database::sql("INSERT INTO hilos_analytics_browser_session (id, session_token, first_seen_ts, last_seen_ts)
            VALUES (4, 'four', 90000, 90010)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (4, 'late', 'west', 90000, 90010)");
        Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES ('session', 4)");
        $pass = AnalyticsVisitPublisher::start($writer, $coverage);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertSame($old->id, $reader->read()->snapshots[4]->id);
        self::assertSame($before, self::sliceRows($old->id));
        $versions = Hilos::$db->analyticsVisitSnapshots;
        self::assertNull($versions->marker($pass->buildGeneration));
        $staged = $versions->forSession(4, $pass->buildGeneration);
        $disputes = self::legacyHeldSliceRows($staged->id);
        if ($loseWitnesses) {
            $disputes[2] = [$staged->id, 1, 80, 100, 110, 'unknown', 'undecided', null, 90, null, true];
        }
        $expected = [
            ...$disputes,
            [$staged->id, 2, 90000, 90000, 90010, 'unknown', 'open', null, null, null, false],
            [$staged->id, 2, 90000, 90010, null, 'unknown', 'closed', 90010, null, null, false],
        ];
        self::assertSame([7, $expected], [$staged->cubeSliceCount, self::sliceRows($staged->id)]);
        self::assertSame(AnalyticsVisitStep::Published, $pass->step());
        $whole = $reader->read();
        self::assertSame([$coverage, 0, $staged->id], [
            $whole->coveredThroughTs, $versions->marker($whole->publishedGeneration)?->cubeSliceCount, $whole->snapshots[4]->id,
        ]);
        self::assertSame($expected, self::sliceRows($whole->snapshots[4]->id));
        self::complete($pass, false);
        self::assertSame([], self::sliceRows($old->id));
        self::assertSame($expected, self::sliceRows($staged->id));
        self::assertSame([], iterator_to_array(Hilos::$db->analyticsVisitHolds->forSnapshot($staged->id)));
        if ($loseOrdinarySlice) {
            Database::sql('DELETE FROM hilos_analytics_visit_slice WHERE snapshot_id = ? AND valid_from_ts = 90000', [$staged->id]);
            $surviving = $expected;
            array_splice($surviving, 5, 1);
            self::assertSame([7, $surviving], [$staged->cubeSliceCount, self::sliceRows($staged->id)]);
            Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES ('session', 4)");
            $pass = AnalyticsVisitPublisher::start($writer, $coverage);
            self::assertSame(AnalyticsVisitStep::More, $pass->step());
            self::assertSame($staged->id, $reader->read()->snapshots[4]->id);
            self::assertSame($surviving, self::sliceRows($staged->id));
            self::assertNull($versions->marker($pass->buildGeneration));
            $previous = $staged;
            $staged = $versions->forSession(4, $pass->buildGeneration);
            $expected = self::rowsAtSnapshot($expected, $staged->id);
            self::assertSame([7, $expected], [$staged->cubeSliceCount, self::sliceRows($staged->id)]);
            self::assertSame(AnalyticsVisitStep::Published, $pass->step());
            $whole = $reader->read();
            self::assertSame([$coverage, 0, $staged->id], [
                $whole->coveredThroughTs, $versions->marker($whole->publishedGeneration)?->cubeSliceCount, $whole->snapshots[4]->id,
            ]);
            self::assertSame($expected, self::sliceRows($whole->snapshots[4]->id));
            self::complete($pass, false);
            self::assertSame([], self::sliceRows($previous->id));
            self::assertSame($expected, self::sliceRows($staged->id));
        }
        foreach ([150_000, null] as $lessCoverage) {
            $pass = AnalyticsVisitPublisher::start($writer, $lessCoverage);
            self::assertSame(AnalyticsVisitStep::More, $pass->step());
            self::assertSame($staged->id, $reader->read()->snapshots[4]->id);
            $staged = $versions->forSession(4, $pass->buildGeneration);
            self::assertSame($pass->buildGeneration, $staged->fromGeneration);
            self::assertNull($versions->marker($pass->buildGeneration));
            do {
                $step = $pass->step();
            } while ($step === AnalyticsVisitStep::More);
            self::assertSame(AnalyticsVisitStep::Published, $step);
            $whole = $reader->read();
            self::assertSame([$lessCoverage, 0, $staged->id], [
                $whole->coveredThroughTs, $versions->marker($whole->publishedGeneration)->cubeSliceCount, $whole->snapshots[4]->id,
            ]);
            self::assertSame([[44, 0, 90000, 90010, 'provisional', []]], $this->visits(4));
            foreach ($disputes as &$row) {
                $row[0] = $staged->id;
            }
            unset($row);
            self::assertSame([count($disputes) + 2, [
                ...$disputes,
                [$staged->id, 2, 90000, 90000, 90010, 'unknown', 'open', null, null, null, false],
                [$staged->id, 2, 90000, 90010, null, 'unknown', 'closed', 90010, null, null, false],
            ]], [$staged->cubeSliceCount, self::sliceRows($staged->id)]);
            self::complete($pass, false);
        }
        self::complete(AnalyticsVisitPublisher::start($writer), false);
        self::assertSame($staged->id, $reader->read()->snapshots[4]->id);
        $nextRule = AnalyticsVisitPublisher::start($writer, ruleVersion: AnalyticsVisitPublisher::RULE_VERSION + 1);
        self::complete($nextRule);
        $whole = $reader->read();
        $changed = $whole->snapshots[4];
        self::assertSame([$nextRule->attempt, null, 0, 2, [
            [$changed->id, 1, 90000, 90000, 90010, 'unknown', 'open', null, null, null, false],
            [$changed->id, 1, 90000, 90010, null, 'unknown', 'closed', 90010, null, null, false],
        ]], [
            $whole->attempt, $whole->coveredThroughTs, $versions->marker($whole->publishedGeneration)->cubeSliceCount,
            $changed->cubeSliceCount, self::sliceRows($changed->id),
        ]);
    }

    /**
     * @param bool $loseInterval Whether a row is missing or the complete dispute must carry forward without a hold
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testDamagedDisputedBoundsKeepThePreviousPublication(bool $loseInterval): void
    {
        $writer = self::writer();
        self::complete(AnalyticsVisitPublisher::start($writer));
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL');
        self::seedLegacyHeldVisit();
        self::complete(AnalyticsVisitPublisher::start($writer));
        $reader = new AnalyticsVisitPublicationReader();
        Database::sql("INSERT INTO hilos_analytics_browser_session (id, session_token, first_seen_ts, last_seen_ts)
            VALUES (4, 'four', 90000, 90010)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (4, 'late', 'west', 90000, 90010)");
        if (!$loseInterval) {
            Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES ('session', 4)");
            self::complete(AnalyticsVisitPublisher::start($writer, 160_010));
        }
        $before = $reader->read();
        $version = $before->snapshots[4];
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $marker = $versions->marker($before->publishedGeneration);
        $expected = self::legacyHeldSliceRows($version->id);
        $expected[3][8] = 116;
        if ($loseInterval) {
            Database::sql('DELETE FROM hilos_analytics_visit_slice WHERE snapshot_id = ? AND valid_from_ts = 100', [$version->id]);
            array_splice($expected, 2, 1);
            $count = 5;
        } else {
            self::assertSame([], iterator_to_array(Hilos::$db->analyticsVisitHolds->forSnapshot($version->id)));
            $expected[] = [$version->id, 2, 90000, 90000, 90010, 'unknown', 'open', null, null, null, false];
            $expected[] = [$version->id, 2, 90000, 90010, null, 'unknown', 'closed', 90010, null, null, false];
            $count = 7;
        }
        Database::sql('UPDATE hilos_analytics_visit_slice SET last_present_ts = 116 WHERE snapshot_id = ? AND valid_from_ts = 110', [$version->id]);
        self::assertSame([$count, $expected], [$version->cubeSliceCount, self::sliceRows($version->id)]);

        Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES ('session', 4)");
        $pass = AnalyticsVisitPublisher::start($writer, 160_010);
        try {
            $pass->step();
            self::fail('A replacement used contradictory disputed bounds: ' . json_encode(
                self::sliceRows($versions->forSession(4, $pass->buildGeneration)->id),
            ));
        } catch (ValidationException $failure) {
            self::assertStringContainsString('contradictory interval boundaries', $failure->getMessage());
        }
        $whole = $reader->read();
        self::assertSame(['ready', 'failed', $before->publishedGeneration, $before->coveredThroughTs, $version->id, null], [
            $whole->state, $whole->phase, $whole->publishedGeneration, $whole->coveredThroughTs,
            $whole->snapshots[4]->id, $whole->snapshots[4]->untilGeneration,
        ]);
        $stillSelected = $versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1]);
        self::assertSame([$marker->id, 0], [$stillSelected?->id, $stillSelected?->cubeSliceCount]);
        self::assertSame([$count, $expected], [$whole->snapshots[4]->cubeSliceCount, self::sliceRows($version->id)]);
        self::assertNull($versions->marker($pass->buildGeneration));
        self::assertSame([], $versions->stagedSessions($pass->buildGeneration, 0));
    }

    /**
     * @param ?int $exact Known end of the disputed interval, if one was recorded
     */
    #[TestWith([90])]
    #[TestWith([null])]
    public function testDamagedCountKeepsExactEndForms(?int $exact): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $this->load('instant and later visits', [
            AnalyticsJournalRecord::wsConnectionOpen('instant', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('instant', 'one', null, null, 0),
            AnalyticsJournalRecord::wsConnectionClose('instant', 0),
            AnalyticsJournalRecord::wsConnectionOpen('later', null, 90_000),
            AnalyticsJournalRecord::wsConnectionAttach('later', 'one', null, null, 90_000),
            AnalyticsJournalRecord::wsConnectionClose('later', 90_010),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer, 160_010));
        $whole = $reader->read();
        $previous = $whole->snapshots[1];
        $marker = $versions->marker($whole->publishedGeneration);
        $before = [
            [$previous->id, 1, 0, 0, null, 'unknown', 'closed', 0, null, null, false],
            [$previous->id, 2, 90_000, 90_000, 90_010, 'unknown', 'open', null, null, null, false],
            [$previous->id, 2, 90_000, 90_010, null, 'unknown', 'closed', 90_010, null, null, false],
        ];
        self::assertSame([3, $before], [$previous->cubeSliceCount, self::sliceRows($previous->id)]);
        Database::sql("UPDATE hilos_analytics_visit_slice SET end_kind = 'undecided', started_ts = 80, valid_from_ts = 90,
            valid_until_ts = 100, ended_ts = ?, last_present_ts = 89, ended_by_ts = 91, incomplete = 1
            WHERE snapshot_id = ? AND valid_from_ts = 90000", [$exact, $previous->id]);
        Database::sql('DELETE FROM hilos_analytics_visit_slice WHERE snapshot_id = ? AND valid_from_ts = 90010', [$previous->id]);
        $dispute = [$previous->id, 2, 80, 90, 100, 'unknown', 'undecided', $exact, 89, 91, true];
        self::assertSame([3, [$before[0], $dispute]], [$previous->cubeSliceCount, self::sliceRows($previous->id)]);

        Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES (?, 1)', [AnalyticsVisitInputBatch::SESSION]);
        $pass = AnalyticsVisitPublisher::start($writer, 160_010);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        $stage = $versions->forSession(1, $pass->buildGeneration);
        $expected = self::rowsAtSnapshot([
            [0, 1, 80, 90, 100, 'unknown', 'undecided', null, $exact === null ? 89 : 90, $exact === null ? 91 : 90, true],
            [0, 2, 0, 0, null, 'unknown', 'closed', 0, null, null, false],
            [0, 3, 90_000, 90_000, 90_010, 'unknown', 'open', null, null, null, false],
            [0, 3, 90_000, 90_010, null, 'unknown', 'closed', 90_010, null, null, false],
        ], $stage->id);
        $head = Hilos::$db->analyticsVisitHeads[1];
        $selected = $versions->publishedMarker($head);
        $visible = $versions->forSession(1, $whole->publishedGeneration);
        self::assertSame([$whole->publishedGeneration, $whole->coveredThroughTs, $marker->id, 0, $previous->id, 3, [$before[0], $dispute]], [
            $head->publishedGeneration, $head->coveredThroughTs, $selected?->id, $selected?->cubeSliceCount,
            $visible?->id, $visible?->cubeSliceCount, self::sliceRows($previous->id),
        ]);
        self::assertNull($versions->marker($pass->buildGeneration));
        self::assertSame([4, $expected], [$stage->cubeSliceCount, self::sliceRows($stage->id)]);
        self::assertSame(AnalyticsVisitStep::Published, $pass->step());
        $visible = $reader->read();
        self::assertSame([$pass->buildGeneration, 160_010, 0, $stage->id, 4, $expected], [
            $visible->publishedGeneration, $visible->coveredThroughTs, $versions->marker($pass->buildGeneration)?->cubeSliceCount,
            $visible->snapshots[1]->id, $visible->snapshots[1]->cubeSliceCount, self::sliceRows($stage->id),
        ]);
        self::complete($pass, false);
        self::assertSame([], self::sliceRows($previous->id));
        $clean = $reader->read()->snapshots[1];
        self::assertSame([$stage->id, 4, $expected], [$clean->id, $clean->cubeSliceCount, self::sliceRows($clean->id)]);
        self::complete(AnalyticsVisitPublisher::start($writer, 160_010), false);
        $repeat = $reader->read()->snapshots[1];
        self::assertSame([$stage->id, 4, $expected], [$repeat->id, $repeat->cubeSliceCount, self::sliceRows($repeat->id)]);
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
     * @param int $secondStart Opening of the connection with the page view
     * @param int $viewTs Source time of that view
     */
    private function loadVisitWithActionAndView(int $secondStart, int $viewTs): void
    {
        $this->load('original', [
            AnalyticsJournalRecord::wsConnectionOpen('first', null, 0),
            AnalyticsJournalRecord::wsConnectionAttach('first', 'main', null, null, 0),
            AnalyticsJournalRecord::wsConnectionClose('first', 20),
            AnalyticsJournalRecord::wsConnectionOpen('second', null, $secondStart),
            AnalyticsJournalRecord::wsConnectionAttach('second', 'main', null, null, $secondStart),
            AnalyticsJournalRecord::wsConnectionClose('second', 30),
            AnalyticsJournalRecord::userAction(self::FIRST, 'first', null, 'edit', null, 5),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(self::FIRST, AnalyticsActionActorKind::Guest, null, null, 5)),
            AnalyticsJournalRecord::pageSessionOpen(self::PAGE, 'second', 'home', null, $viewTs,
                new AnalyticsPageView(self::OPENING, AnalyticsPageViewKind::Open, 0)),
        ]);
    }

    /**
     * @param AnalyticsVisitAuthority $writer Owner of the current publication
     * @param AnalyticsVisitSnapshot $prior Published mixed history of session 5
     */
    private function checkIndependentOpeningKeepsDisputedPrefix(AnalyticsVisitAuthority $writer, AnalyticsVisitSnapshot $prior): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $marker = $versions->marker($prior->fromGeneration);
        $priorRows = self::sliceRows($prior->id);
        self::assertSame([[44, 0, 115, 125, 'provisional', []]], $this->visits(5));
        Database::sql('DELETE FROM hilos_analytics_ws_connection WHERE id = 19');
        self::assertSame(1, Database::affectedRows());
        Database::sql("INSERT INTO hilos_analytics_ws_connection (id, browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (20, 5, 'independent', 'west', 120, 130)");
        Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES ('session', 5)");

        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        $whole = $reader->read();
        $selected = $versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1]);
        self::assertSame([$prior->fromGeneration, null, $marker->id, 0, $prior->id, 6, $priorRows], [
            $whole->publishedGeneration, $whole->coveredThroughTs, $selected?->id, $selected?->cubeSliceCount,
            $whole->snapshots[5]->id, $whole->snapshots[5]->cubeSliceCount, self::sliceRows($prior->id),
        ]);
        self::assertNull($versions->marker($pass->buildGeneration));
        $staged = $versions->forSession(5, $pass->buildGeneration);
        $expected = [
            ...array_slice(self::legacyHeldSliceRows($staged->id), 0, 4),
            [$staged->id, 2, 120, 120, 130, 'unknown', 'open', null, null, null, false],
            [$staged->id, 2, 120, 130, null, 'unknown', 'closed', 130, null, null, false],
        ];
        $rows = self::sliceRows($staged->id);
        self::assertSame([6, $expected], [$staged->cubeSliceCount, $rows]);
        foreach ([85, 95, 105, 112] as $index => $time) {
            self::assertSame([$expected[$index]], self::rowsAtTime($rows, $time));
        }

        self::assertSame(AnalyticsVisitStep::Published, $pass->step());
        $whole = $reader->read();
        $active = $whole->snapshots[5];
        self::assertSame([$pass->buildGeneration, null, 0, $staged->id, 6, $expected], [
            $whole->publishedGeneration, $whole->coveredThroughTs, $versions->marker($pass->buildGeneration)?->cubeSliceCount,
            $active->id, $active->cubeSliceCount, self::sliceRows($active->id),
        ]);
        self::complete($pass, false);
        self::assertSame([], self::sliceRows($prior->id));
        self::assertSame([], iterator_to_array(Hilos::$db->analyticsVisitRecords->forSnapshot($prior->id)));
        self::assertFalse(isset($versions[$prior->id]));
        self::assertSame($expected, self::sliceRows($active->id));

        $readBrowser = static fn (int $sessionId): array => ['browser' => 'Browser ' . $sessionId];
        $assertVisits = function () use ($reader, $readBrowser): void {
            $retired = $reader->readVisit(44, $readBrowser);
            self::assertSame(['ready', null], [$retired->publication->state, $retired->visit]);
            $oldWindow = $reader->readVisitEvents(44, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 10, null, $readBrowser);
            self::assertSame(['ready', null, []], [$oldWindow->publication->state, $oldWindow->total, $oldWindow->events]);
            self::assertSame([[45, 0, 120, 130, 'provisional', []]], $this->visits(5));
            $window = $reader->readVisitEvents(45, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 10, null, $readBrowser);
            self::assertSame([120, 130, 'ready', 0, true, []], [
                $window->visit?->startedTs, $window->visit?->endedTs, $window->publication->state,
                $window->total?->totalCount, $window->total?->totalExact, $window->events,
            ]);
        };
        $assertVisits();
        Database::sql("INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES ('session', 5)");
        self::complete(AnalyticsVisitPublisher::start($writer));
        $repeat = $reader->read()->snapshots[5];
        self::assertNotSame($active->id, $repeat->id);
        self::assertSame([6, self::rowsAtSnapshot($expected, $repeat->id)], [$repeat->cubeSliceCount, self::sliceRows($repeat->id)]);
        self::assertSame([], self::sliceRows($active->id));
        $assertVisits();
    }

    /**
     * @param AnalyticsVisitAuthority $writer Owner of the current publication
     * @param AnalyticsVisitSnapshot $prior Published liveness version before shortening its signed-in interval
     * @param int $cutoff Input shared by the old and recalculated versions
     */
    private function checkLivenessRefusesEmptyInterval(AnalyticsVisitAuthority $writer, AnalyticsVisitSnapshot $prior, int $cutoff): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $marker = $versions->marker($prior->fromGeneration);
        Database::sql('UPDATE hilos_analytics_visit_slice SET valid_until_ts = 10 WHERE snapshot_id = ? AND valid_from_ts = 10',
            [$prior->id], index: self::PEER);
        self::assertSame(1, Database::affectedRows(self::PEER));
        $expected = [
            [$prior->id, 1, 0, 0, 10, 'unknown', 'open', null, null, null, false],
            [$prior->id, 1, 0, 10, 10, 'signed_in', 'open', null, null, null, false],
            [$prior->id, 1, 0, 100, null, 'signed_in', 'uncertain', null, 100, null, true],
        ];
        self::assertSame([3, $expected], [$prior->cubeSliceCount, self::sliceRows($prior->id)]);
        self::assertSame([[1, 1, 0, null, 'uncertain', [self::FIRST]]], $this->visits(1));
        self::assertIntervalReplacementRefused(AnalyticsVisitPublisher::start($writer));

        $published = $reader->read();
        $visible = $published->snapshots[1];
        $head = Hilos::$db->analyticsVisitHeads[1];
        $selected = $versions->publishedMarker($head);
        self::assertSame(['ready', 'failed', $prior->fromGeneration, $cutoff, null, $marker->id, 0, $prior->id, null, 3, $expected], [
            $published->state, $head->phase, $head->publishedGeneration, $head->throughInputId, $head->coveredThroughTs,
            $selected?->id, $selected?->cubeSliceCount, $visible->id, $visible->untilGeneration, $visible->cubeSliceCount,
            self::sliceRows($visible->id),
        ]);
        self::assertSame([[1, 1, 0, null, 'uncertain', [self::FIRST]]], $this->visits(1));
    }

    /** @param AnalyticsVisitPublisher $pass Replacement whose prior evidence has contradictory bounds */
    private static function assertIntervalReplacementRefused(AnalyticsVisitPublisher $pass): void
    {
        $versions = Hilos::$db->analyticsVisitSnapshots;
        try {
            $pass->step();
            $staged = $versions->forSession(1, $pass->buildGeneration);
            self::fail('A replacement accepted contradictory interval boundaries: ' . json_encode(
                $staged === null ? null : [$staged->cubeSliceCount, self::sliceRows($staged->id)],
            ));
        } catch (ValidationException $failure) {
            self::assertStringContainsString('contradictory interval boundaries', $failure->getMessage());
        }
        self::assertNull($versions->marker($pass->buildGeneration));
        self::assertSame([], $versions->stagedSessions($pass->buildGeneration, 0));
    }

    /**
     * @param AnalyticsVisitAuthority $writer Owner of the current publication
     * @param AnalyticsVisitSnapshot $prior Published liveness version before corrupting its intervals
     * @param int $cutoff Input shared by the old and recalculated versions
     */
    private function checkLivenessReplacesEveryDamagedEnd(AnalyticsVisitAuthority $writer, AnalyticsVisitSnapshot $prior, int $cutoff): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $marker = $versions->marker($prior->fromGeneration);
        Database::sql('UPDATE hilos_analytics_visit_slice SET ended_ts = valid_from_ts WHERE snapshot_id = ?', [$prior->id], index: self::PEER);
        self::assertSame(3, Database::affectedRows(self::PEER));
        $damaged = [
            [$prior->id, 1, 0, 0, 10, 'unknown', 'open', 0, null, null, false],
            [$prior->id, 1, 0, 10, 100, 'signed_in', 'open', 10, null, null, false],
            [$prior->id, 1, 0, 100, null, 'signed_in', 'uncertain', 100, 100, null, true],
        ];
        self::assertSame([3, $damaged], [$prior->cubeSliceCount, self::sliceRows($prior->id)]);
        self::assertSame([[1, 1, 0, null, 'uncertain', [self::FIRST]]], $this->visits(1));

        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        $stillPublished = $reader->read();
        $visible = $stillPublished->snapshots[1];
        $selected = $versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1]);
        self::assertSame([$prior->fromGeneration, $cutoff, null, $marker->id, 0, $prior->id, 3, $damaged], [
            $stillPublished->publishedGeneration, $stillPublished->throughInputId, $stillPublished->coveredThroughTs,
            $selected?->id, $selected?->cubeSliceCount, $visible->id, $visible->cubeSliceCount, self::sliceRows($visible->id),
        ]);
        self::assertNull($versions->marker($pass->buildGeneration));
        $staged = $versions->forSession(1, $pass->buildGeneration);
        $expected = [
            [$staged->id, 1, 0, 0, 10, 'unknown', 'open', null, null, null, false],
            [$staged->id, 1, 0, 10, 100, 'signed_in', 'open', null, null, null, false],
            [$staged->id, 1, 0, 100, null, 'signed_in', 'uncertain', null, 100, null, true],
        ];
        self::assertSame([3, $expected], [$staged->cubeSliceCount, self::sliceRows($staged->id)]);

        self::assertSame(AnalyticsVisitStep::Published, $pass->step());
        $whole = $reader->read();
        $active = $whole->snapshots[1];
        self::assertSame([$pass->buildGeneration, $cutoff, null, 0, $staged->id, 3, $expected], [
            $whole->publishedGeneration, $whole->throughInputId, $whole->coveredThroughTs,
            $versions->marker($pass->buildGeneration)?->cubeSliceCount, $active->id, $active->cubeSliceCount, self::sliceRows($active->id),
        ]);
        self::assertSame([[1, 1, 0, null, 'uncertain', [self::FIRST]]], $this->visits(1));
        $readBrowser = static fn (int $sessionId): array => ['browser' => 'Browser ' . $sessionId];
        $window = $reader->readVisitEvents(1, AnalyticsWindowOrder::NUMBER, null, TableAnchorDirection::After, 10, null, $readBrowser);
        self::assertSame(['ready', 1, true, [[10, 'action']]], [
            $window->publication->state, $window->total?->totalCount, $window->total?->totalExact,
            array_map(static fn ($row): array => [$row->createdTs, $row->kind], $window->events),
        ]);
        self::complete($pass, false);
        self::assertSame([], self::sliceRows($prior->id));
        self::assertSame([], iterator_to_array(Hilos::$db->analyticsVisitRecords->forSnapshot($prior->id)));
        self::assertFalse(isset($versions[$prior->id]));

        self::complete(AnalyticsVisitPublisher::start($writer), false);
        $repeat = $reader->read();
        self::assertSame([$pass->buildGeneration, $cutoff, $active->id, 3, $expected], [
            $repeat->publishedGeneration, $repeat->throughInputId, $repeat->snapshots[1]->id,
            $repeat->snapshots[1]->cubeSliceCount, self::sliceRows($active->id),
        ]);
        self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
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

    /** A held number with a collected actor set has two intervals, an interior point and a separate point. */
    private static function seedLegacyHeldVisit(): void
    {
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (id, browser_session_id, from_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional,
             user_trace_count, cube_slice_count)
            VALUES (14, 4, 1, 0, 1, 1, 0, 0, 0, NULL)');
        Database::sql("INSERT INTO hilos_analytics_visit_hold (snapshot_id, visit_no, participant_kind, connection_id, started_ts, last_present_ts)
            VALUES (14, 43, 'guest', 12, 103, 105), (14, 43, 'guest', 13, 80, 90), (14, 43, 'guest', 14, 104, 110),
                   (14, 43, 'guest', 15, 100, 103), (14, 43, 'guest', 16, 100, 101), (14, 43, 'guest', 17, 105, 106),
                   (14, 43, 'guest', 18, 103, 105), (14, 43, 'guest', 19, 115, 115), (14, 43, 'guest', 20, 105, 105)");
    }

    /**
     * @param int $snapshotId Session version containing the disputed history
     * @return list<list<mixed>> Complete expected rows for the legacy hold
     */
    private static function legacyHeldSliceRows(int $snapshotId): array
    {
        return [
            [$snapshotId, 1, 80, 80, 90, 'unknown', 'undecided', null, null, null, true],
            [$snapshotId, 1, 80, 90, 100, 'unknown', 'undecided', null, 90, null, true],
            [$snapshotId, 1, 100, 100, 110, 'unknown', 'undecided', null, null, null, true],
            [$snapshotId, 1, 100, 110, 115, 'unknown', 'undecided', null, 110, null, true],
            [$snapshotId, 1, 115, 115, null, 'unknown', 'undecided', null, 115, null, true],
        ];
    }

    /**
     * @param int $snapshotId Session version
     * @return list<list<mixed>> Parent id and all interval fields in visit and validity order
     */
    private static function sliceRows(int $snapshotId): array
    {
        $rows = [];
        foreach (Hilos::$db->analyticsVisitSlices->forSnapshot($snapshotId) as $slice) {
            $rows[] = array_values($slice->toArray(withId: false));
        }
        return $rows;
    }

    /**
     * @param AnalyticsVisitPublicationReader $reader Reads the completed replacement
     * @param int $generation Published replacement
     * @param int $input Input included by the replacement
     * @param int $source Snapshot with the split remainder
     * @param int $destination Snapshot with the moved connection
     */
    private static function assertRelatedClipReads(
        AnalyticsVisitPublicationReader $reader, int $generation, int $input, int $source, int $destination,
    ): void {
        $leading = [$source, 1, 80, 80, null, 'unknown', 'undecided', null, null, null, true];
        $moved = [$destination, 1, 90, 90, null, 'unknown', 'open', null, null, null, false];
        $middle = [$source, 1, 80, 100, null, 'unknown', 'undecided', null, null, null, true];
        $closed = [$destination, 1, 90, 100, null, 'unknown', 'closed', 100, null, null, false];
        $movedUntilClose = [$destination, 1, 90, 90, 100, 'unknown', 'open', null, null, null, false];
        foreach ([
            [89, null, [$leading]], [90, null, [$moved]], [94, null, [$moved]], [95, null, [$moved]],
            [99, null, [$moved]], [100, null, [$middle, $closed]], [110, null, [$middle, $closed]],
            [110, 94, [$movedUntilClose, $middle, $closed]], [110, 95, [$movedUntilClose, $middle, $closed]],
        ] as [$right, $left, $expected]) {
            $page = $reader->readSlices(1, $generation, $right, fromTs: $left);
            self::assertSame([1, $generation, $input, 70_000], self::slicePageCoordinates($page));
            self::assertSame($expected, self::readSliceRows($page), "cutoff $right, interval start " . var_export($left, true));
        }
    }

    /**
     * @param AnalyticsVisitSlicePage $page Materialized portion
     * @return list<?int> Attempt, generation, input and coverage
     */
    private static function slicePageCoordinates(AnalyticsVisitSlicePage $page): array
    {
        self::assertSame(['ready', null], [$page->state, $page->next]);
        return [$page->attempt, $page->publishedGeneration, $page->throughInputId, $page->coveredThroughTs];
    }

    /**
     * @param AnalyticsVisitSlicePage $page Materialized portion
     * @return list<list<mixed>> Snapshot ids and full state fields in reading order
     */
    private static function readSliceRows(AnalyticsVisitSlicePage $page): array
    {
        return array_map(static fn ($row): array => [$row->snapshotId, ...array_values((array)$row->slice)], $page->rows);
    }

    /**
     * @param list<list<mixed>> $rows Expected rows before replacement
     * @param int $snapshotId Parent id in the new generation
     * @return list<list<mixed>> Same expected row values under the new parent
     */
    private static function rowsAtSnapshot(array $rows, int $snapshotId): array
    {
        foreach ($rows as &$row) {
            $row[0] = $snapshotId;
        }
        unset($row);
        return $rows;
    }

    /**
     * @param list<list<mixed>> $rows Published or staged interval rows
     * @param int $time Source time of the read
     * @return list<list<mixed>> Complete valid states at that time
     */
    private static function rowsAtTime(array $rows, int $time): array
    {
        return array_values(array_filter($rows, static fn (array $row): bool => $row[3] <= $time && ($row[4] === null || $time < $row[4])));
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

final class VisitInterruptedSliceRemoval extends AnalyticsVisitSliceActions
{
    /** Fail after the real removal so the rollback has a row to restore. */
    public function delete(): void
    {
        parent::delete();
        throw new ValidationException('Stop after deleting an interval.');
    }
}
