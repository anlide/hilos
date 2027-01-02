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
use Hilos\Core\Analytics\AnalyticsPresenceCalculator;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Analytics\AnalyticsVisitCalculator;
use Hilos\Core\Analytics\AnalyticsVisitEventKind;
use Hilos\Core\Analytics\AnalyticsVisitFactReader;
use Hilos\Core\Analytics\AnalyticsVisitInputBatch;
use Hilos\Core\Analytics\AnalyticsVisitNumberMatcher;
use Hilos\Core\Analytics\AnalyticsVisitPublication;
use Hilos\Core\Analytics\AnalyticsVisitPublicationReader;
use Hilos\Core\Analytics\AnalyticsVisitPublisher;
use Hilos\Core\Analytics\AnalyticsVisitSlice;
use Hilos\Core\Analytics\AnalyticsVisitSlicePage;
use Hilos\Core\Analytics\AnalyticsVisitSlicePosition;
use Hilos\Core\Analytics\AnalyticsVisitStep;
use Hilos\Core\Analytics\AnalyticsVisitTimeline;
use Hilos\Core\Analytics\AnalyticsWsConnectionReader;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseNames;
use Hilos\Database\View\Collection\DbCollection;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\TestWith;
use WeakMap;

/** Published interval reads on the mounted collections and the writer's two real connections. */
final class AnalyticsVisitSlicesIntegrationTest extends AnalyticsVisitWriterIntegrationTestCase
{
    /**
     * The same cutoff gives the original unknown state before and after new activity and on a first build.
     *
     * @param int $edge Midnight or 11:00, in Unix milliseconds
     * @param int $previousStart Start of the preceding day or hour
     * @param int $dayStart Start of the day containing the new activity
     */
    #[TestWith([86_400_000, 0, 86_400_000], 'midnight')]
    #[TestWith([126_000_000, 122_400_000, 86_400_000], '11:00')]
    public function testFirstGuestActivityKeepsThePreviousCalendarEdge(int $edge, int $previousStart, int $dayStart): void
    {
        $opened = $edge - 60_000;
        $cutoff = $edge - 1;
        $confirmed = $edge + 60_000;
        $opening = self::calendarTab($opened, $edge + 360_000);
        $guest = [
            AnalyticsJournalRecord::userAction('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'tab', null, 'open', null, $confirmed),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(
                'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', AnalyticsActionActorKind::Guest, null, null, $confirmed,
            )),
        ];
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        $initialInput = self::load('opening', $opening);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $initial = $reader->read()->snapshots[1]->id;
        $unknown = [1, $opened, $opened, null, 'unknown', 'open', null, null, null, false];
        foreach ([null, $previousStart] as $from) {
            self::assertSlicePage($reader->readSlices(1, 1, $cutoff, fromTs: $from), 1, $initialInput, null, [[$initial, ...$unknown]]);
        }

        $input = self::load('new guest activity', $guest);
        self::assertGreaterThan($initialInput, $input);
        $pass = self::startCovered($writer, $confirmed);
        do {
            $step = $pass->step();
        } while ($step === AnalyticsVisitStep::More);
        self::assertSame(AnalyticsVisitStep::Published, $step);
        $replacement = $reader->read()->snapshots[1]->id;
        self::assertNotSame($initial, $replacement);
        $known = [1, $opened, $confirmed, null, 'guest', 'open', null, null, null, false];
        foreach ([null, $previousStart] as $from) {
            self::assertSlicePage($reader->readSlices(1, 2, $cutoff, fromTs: $from), 2, $input, $confirmed, [[$replacement, ...$unknown]]);
        }
        self::assertTrue(isset(Hilos::$db->analyticsVisitSnapshots[$initial]));
        self::complete($pass, false);
        self::assertFalse(isset(Hilos::$db->analyticsVisitSnapshots[$initial]));
        foreach ([null, $previousStart] as $from) {
            self::assertWithheld($reader->readSlices(1, 1, $cutoff, fromTs: $from));
            self::assertSlicePage($reader->readSlices(1, 2, $cutoff, fromTs: $from), 2, $input, $confirmed, [[$replacement, ...$unknown]]);
        }
        self::assertSlicePage($reader->readSlices(1, 2, $confirmed), 2, $input, $confirmed, [[$replacement, ...$known]]);
        $historical = [1, $opened, $opened, $confirmed, 'unknown', 'open', null, null, null, false];
        self::assertSlicePage($reader->readSlices(1, 2, $confirmed, fromTs: $dayStart), 2, $input, $confirmed, [
            [$replacement, ...$historical], [$replacement, ...$known],
        ]);
        self::assertSlicePage($reader->readSlices(1, 2, $confirmed, fromTs: $confirmed), 2, $input, $confirmed, [[$replacement, ...$known]]);

        $this->rebuildAnalyticsSchema();
        self::load('opening', $opening);
        $freshInput = self::load('new guest activity', $guest);
        self::complete(self::startCovered(self::writer(), $confirmed));
        $fresh = $reader->read()->snapshots[1]->id;
        foreach ([null, $previousStart] as $from) {
            self::assertSlicePage($reader->readSlices(1, 1, $cutoff, fromTs: $from), 1, $freshInput, $confirmed, [[$fresh, ...$unknown]]);
        }
        self::assertSlicePage($reader->readSlices(1, 1, $confirmed), 1, $freshInput, $confirmed, [[$fresh, ...$known]]);
        self::assertSlicePage($reader->readSlices(1, 1, $confirmed, fromTs: $dayStart), 1, $freshInput, $confirmed, [
            [$fresh, ...$historical], [$fresh, ...$known],
        ]);
    }

    /** A confirmation received at 00:05 supplies proof for the action accepted at 23:59. */
    public function testLateConfirmationUsesTheAcceptedAttemptDateInEitherDeliveryOrder(): void
    {
        $opened = 86_280_000;
        $accepted = 86_340_000;
        $cutoff = 86_399_999;
        $opening = self::calendarTab($opened, 86_760_000);
        $attempt = AnalyticsJournalRecord::userAction('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'tab', null, 'edit', null, $accepted);
        $evening = [...$opening, $attempt];
        $morning = [
            AnalyticsJournalRecord::userAction('bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 'tab', null, 'open', null, 86_460_000),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(
                'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', AnalyticsActionActorKind::Guest, null, null, 86_460_000,
            )),
        ];
        $proof = [AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(
            'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', AnalyticsActionActorKind::Guest, null, null, 86_700_000,
        ))];
        $reader = new AnalyticsVisitPublicationReader();
        $writer = self::writer();
        self::load('accepted evening action', $evening);
        $input = self::load('morning activity', $morning);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $before = $reader->read()->snapshots[1]->id;
        foreach ([null, 0] as $from) {
            self::assertSlicePage($reader->readSlices(1, 1, $cutoff, fromTs: $from), 1, $input, null, [
                [$before, 1, $opened, $opened, null, 'unknown', 'open', null, null, null, false],
            ]);
        }

        $lateInput = self::load('05-minute delivery', $proof);
        self::assertGreaterThan($input, $lateInput);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $after = $reader->read()->snapshots[1]->id;
        self::assertNotSame($before, $after);
        self::assertFalse(isset(Hilos::$db->analyticsVisitSnapshots[$before]));
        $guest = [1, $opened, $accepted, null, 'guest', 'open', null, null, null, false];
        $unknown = [1, $opened, $opened, $accepted, 'unknown', 'open', null, null, null, false];
        self::assertSlicePage($reader->readSlices(1, 2, $cutoff), 2, $lateInput, null, [[$after, ...$guest]]);
        self::assertSlicePage($reader->readSlices(1, 2, $cutoff, fromTs: 0), 2, $lateInput, null, [[$after, ...$unknown], [$after, ...$guest]]);

        $this->rebuildAnalyticsSchema();
        self::load('accepted evening action', $evening);
        self::load('same confirmation delivered first', $proof);
        $freshInput = self::load('morning activity', $morning);
        self::complete(AnalyticsVisitPublisher::start(self::writer()));
        $fresh = $reader->read()->snapshots[1]->id;
        self::assertSlicePage($reader->readSlices(1, 1, $cutoff), 1, $freshInput, null, [[$fresh, ...$guest]]);
        self::assertSlicePage($reader->readSlices(1, 1, $cutoff, fromTs: 0), 1, $freshInput, null, [[$fresh, ...$unknown], [$fresh, ...$guest]]);

        $this->rebuildAnalyticsSchema();
        $openedInput = self::load('opened tab before either action', $opening);
        $actorOnly = new AnalyticsJournalLoader(new AnalyticsStore())->load(
            'west', 'actor before its attempt', array_map(AnalyticsJournalRecord::encode(...), $proof),
        );
        self::assertSame([1, [], null], [$actorOnly->recordCount, $actorOnly->skipped, $actorOnly->visitInputId]);
        $attemptInput = self::load('evening attempt delivered after its actor', [$attempt]);
        $morningInput = self::load('separate morning activity', $morning);
        self::assertGreaterThan($openedInput, $attemptInput);
        self::assertGreaterThan($attemptInput, $morningInput);
        self::complete(AnalyticsVisitPublisher::start(self::writer()));
        $actorFirst = $reader->read()->snapshots[1];
        self::assertSame(1, $actorFirst->fromGeneration);
        self::assertSlicePage($reader->readSlices(1, 1, $cutoff), 1, $morningInput, null, [[$actorFirst->id, ...$guest]]);
        self::assertSlicePage($reader->readSlices(1, 1, $cutoff, fromTs: 0), 1, $morningInput, null, [
            [$actorFirst->id, ...$unknown], [$actorFirst->id, ...$guest],
        ]);
    }

    /**
     * Read the same dated contributions on a first publication and on a replacement of the prior join.
     *
     * @param ?int $closing Exact disconnect of B, or null for a live tab
     * @param bool $replace Whether to publish the facts once before adding the conflict
     * @param int $conflictAt Date of Account evidence
     * @param ?int $runEnd Upper bound of A on its own run
     * @param bool $missingOpening Whether the earlier snapshot loses its first open state
     */
    #[TestWith([62_000, false], 'first publication, one dispute state')]
    #[TestWith([62_000, true], 'replacement, one dispute state')]
    #[TestWith([64_000, false], 'first publication, two dispute states')]
    #[TestWith([64_000, true], 'replacement, two dispute states')]
    #[TestWith([64_000, false, 63_500], 'first publication, conflict after join')]
    #[TestWith([64_000, true, 63_500], 'replacement, conflict after join')]
    #[TestWith([64_000, false, 63_000, 63_500], 'first publication, exact end')]
    #[TestWith([64_000, true, 63_000, 63_500], 'replacement, exact end')]
    #[TestWith([null, false], 'first publication, live return')]
    #[TestWith([null, true], 'replacement, live return')]
    #[TestWith([64_000, false, 63_000, null, true], 'first publication, guest at join')]
    #[TestWith([64_000, true, 63_000, null, true], 'replacement, recovered end')]
    public function testSeparateReturnKeepsOnePublishedContributionBeforeALateConflict(
        ?int $closing, bool $replace, int $conflictAt = 63_000, ?int $runEnd = null, bool $missingOpening = false,
    ): void {
        $exercise = static function () use ($closing, $replace, $conflictAt, $runEnd, $missingOpening): void {
            self::publishSeparateReturn($closing, $replace, $conflictAt, $runEnd, $missingOpening);
        };
        if ($closing === null) {
            self::withLiveTab($exercise, 'b');
        } else {
            $exercise();
        }
    }

    /**
     * @param string $difference Why the earlier contribution cannot be credited to the fresh pair
     * @param ?string $sharedPageKey Subscription of a view at the old exact end
     */
    #[TestWith(['competing number'])]
    #[TestWith(['shortened clip'])]
    #[TestWith(['different prefix end'])]
    #[TestWith(['prefix crossing the cut'], 'crossing without a shared view')]
    #[TestWith(['prefix crossing the cut', 'cccccccccccccccccccccccccccccccc'], 'crossing with a shared view')]
    #[TestWith(['different recovered end'])]
    public function testSeparateReturnKeepsUnreproducedEvidence(string $difference, ?string $sharedPageKey = null): void
    {
        $conflictAt = $difference === 'prefix crossing the cut' ? 63_500 : 63_000;
        self::publishSeparateReturn(64_000, true, $conflictAt, null, $difference === 'different recovered end', $difference, $sharedPageKey);
    }

    /** A later id opens earlier. The next 500 openings tie across the page boundary. */
    public function testPaginationKeepsOnePublicationAcrossAPeerSwitch(): void
    {
        $writer = self::writer();
        Database::sql("INSERT INTO hilos_analytics_browser_session (id, session_token, first_seen_ts, last_seen_ts)
            SELECT seq, CONCAT('token-', seq), 0, 100 FROM seq_1_to_501");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (id, browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            SELECT seq, seq, CONCAT('tab-', seq), 'west', IF(seq = 501, -10, 0), 100 FROM seq_1_to_501");
        self::complete(AnalyticsVisitPublisher::start($writer));
        $versions = array_map(intval(...), array_column(Database::sql(
            'SELECT id FROM hilos_analytics_visit_snapshot WHERE browser_session_id IS NOT NULL ORDER BY browser_session_id',
            index: self::PEER,
        )->rows(), 'id'));
        self::assertCount(501, $versions);
        $expected = [[$versions[500], 1, -10, -10, null, 'unknown', 'open', null, null, null, false]];
        foreach (array_slice($versions, 0, 500) as $version) {
            $expected[] = [$version, 1, 0, 0, null, 'unknown', 'open', null, null, null, false];
        }

        $reader = new AnalyticsVisitPublicationReader();
        $one = $reader->readSlices(1, 1, 20, limit: 1);
        self::assertSame([$expected[0]], self::rows($one));
        self::assertNotNull($one->next);
        $rest = $reader->readSlices(1, 1, 20, limit: 500, after: $one->next);
        self::assertSame(array_slice($expected, 1), self::rows($rest));
        self::assertNull($rest->next);

        Database::sql('UPDATE hilos_analytics_ws_connection SET closed_ts = 15 WHERE id = 500', index: self::PEER);
        Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES (?, 500)',
            [AnalyticsVisitInputBatch::SESSION], index: self::PEER);
        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        $replacement = Hilos::$db->analyticsVisitSnapshots->forSession(500, 2);
        self::assertSame(2, $replacement->fromGeneration);
        self::assertNotSame($versions[499], $replacement->id);
        $first = $reader->readSlices(1, 1, 20, limit: 500);
        self::assertSame(array_slice($expected, 0, 500), self::rows($first));
        self::assertSame([1, 1, 0, null], [$first->attempt, $first->publishedGeneration, $first->throughInputId, $first->coveredThroughTs]);
        $anchor = $first->next;
        self::assertNotNull($anchor);
        self::assertSame([0, (int)Database::sql(
            'SELECT id FROM hilos_analytics_visit_slice WHERE snapshot_id = ? AND valid_from_ts = 0', [$versions[498]],
        )->field('id')], [$anchor->validFromTs, $anchor->id]);
        self::assertWithheld($reader->readSlices(1, 1, 20, after: new AnalyticsVisitSlicePosition(1, 1, 20, null, -10, $anchor->id)));
        self::assertWithheld($reader->readSlices(1, 1, 20, fromTs: 20, after: $anchor));
        self::assertWithheld($reader->readSlices(1, 1, 21, after: $anchor));
        self::assertWithheld($reader->readSlices(1, 1, 20, limit: 0));
        self::assertWithheld($reader->readSlices(1, 1, 20, limit: 501));
        self::assertWithheld($reader->readSlices(1, 1, 20, fromTs: 21));

        $during = self::readAcrossSwitch($reader, $anchor, $replacement->observedInputId);
        self::assertSame([$expected[500]], self::rows($during));
        self::assertSame([1, 1, 0, null, null], [
            $during->attempt, $during->publishedGeneration, $during->throughInputId, $during->coveredThroughTs, $during->next,
        ]);
        self::assertWithheld($reader->readSlices(1, 1, 20, after: $anchor));
        self::assertWithheld($reader->readSlices(1, 2, 20, after: $anchor));
        self::assertWithheld($reader->readSlices(2, 2, 20));
        $new = $reader->readSlices(1, 2, 20);
        self::assertSame([1, 2, $replacement->observedInputId, 20], [
            $new->attempt, $new->publishedGeneration, $new->throughInputId, $new->coveredThroughTs,
        ]);
        self::assertNotNull($new->next);
        self::assertSame($anchor->id, $new->next->id);
        $last = $reader->readSlices(1, 2, 20, limit: 1, after: $new->next);
        self::assertNull($last->next);
        $expected[500] = [$replacement->id, 1, 0, 15, null, 'unknown', 'closed', 15, null, null, false];
        self::assertSame($expected, [...self::rows($new), ...self::rows($last)]);

        Database::sql('UPDATE hilos_analytics_visit_head SET attempt = 2', index: self::PEER);
        self::assertWithheld($reader->readSlices(1, 2, 20, after: $new->next));
        self::assertWithheld($reader->readSlices(2, 2, 20));
        Database::sql('UPDATE hilos_analytics_visit_head SET published_attempt = 2', index: self::PEER);
        self::assertWithheld($reader->readSlices(2, 2, 20, after: $new->next));
        self::assertSame([$expected[0]], self::rows($reader->readSlices(2, 2, 20, limit: 1)));
    }

    /** Select half-open states while preserving the original opening, gaps and uncertain end bounds. */
    public function testCutoffAndIntervalKeepOnlyEvidenceThroughTheRightEdge(): void
    {
        self::complete(AnalyticsVisitPublisher::start(self::writer()));
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (id, browser_session_id, from_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional, cube_slice_count)
            VALUES (11, 1, 1, 0, 1, 1, 0, 0, 6)');
        $slices = Hilos::$db->analyticsVisitSlices;
        $slices->actions->create(11, 1, -10, -10, 0, AnalyticsVisitSlice::UNKNOWN, AnalyticsVisitSlice::OPEN, null, null, null, false);
        $slices->actions->create(11, 1, -10, 0, 20, AnalyticsVisitSlice::GUEST, AnalyticsVisitSlice::OPEN, null, null, null, false);
        // Even a stored upper bound beyond the cutoff must stay out of both answers.
        $slices->actions->create(11, 1, -10, 20, 40, AnalyticsVisitSlice::GUEST, AnalyticsVisitSlice::UNCERTAIN, null, 20, 40, true);
        $slices->actions->create(11, 1, -10, 40, null, AnalyticsVisitSlice::GUEST, AnalyticsVisitSlice::UNCERTAIN, null, 20, 40, true);
        $slices->actions->create(11, 2, 10, 10, 15, AnalyticsVisitSlice::SIGNED_IN, AnalyticsVisitSlice::UNDECIDED, null, null, null, true);
        $slices->actions->create(11, 2, 10, 20, 30, AnalyticsVisitSlice::SIGNED_IN, AnalyticsVisitSlice::UNDECIDED, null, 20, 20, true);

        $reader = new AnalyticsVisitPublicationReader();
        self::assertSame([], self::rows($reader->readSlices(1, 1, -11)));
        self::assertSame([[11, 1, -10, -10, null, 'unknown', 'open', null, null, null, false]], self::rows($reader->readSlices(1, 1, -1)));
        self::assertSame([[11, 1, -10, 0, null, 'guest', 'open', null, null, null, false]], self::rows($reader->readSlices(1, 1, 15)));
        $point = [
            [11, 1, -10, 20, null, 'guest', 'uncertain', null, 20, null, true],
            [11, 2, 10, 20, null, 'signed_in', 'undecided', null, 20, 20, true],
        ];
        self::assertSame($point, self::rows($reader->readSlices(1, 1, 20)));
        self::assertSame([[11, 1, -10, 40, null, 'guest', 'uncertain', null, 20, 40, true]], self::rows($reader->readSlices(1, 1, 40)));
        $first = $reader->readSlices(1, 1, 20, fromTs: 5, limit: 1);
        self::assertSame([[11, 1, -10, 0, 20, 'guest', 'open', null, null, null, false]], self::rows($first));
        self::assertNotNull($first->next);
        self::assertWithheld($reader->readSlices(1, 1, 20, fromTs: 6, after: $first->next));
        self::assertWithheld($reader->readSlices(1, 1, 21, fromTs: 5, after: $first->next));
        self::assertWithheld($reader->readSlices(1, 1, 20, after: $first->next));
        $rest = $reader->readSlices(1, 1, 20, fromTs: 5, after: $first->next);
        self::assertSame([[11, 2, 10, 10, 15, 'signed_in', 'undecided', null, null, null, true], ...$point], self::rows($rest));
        self::assertNull($rest->next);
        self::assertSame([...self::rows($first), ...$point], self::rows($reader->readSlices(1, 1, 20, fromTs: 15)));
    }

    /** A prepared empty publication survives a failed replacement. Legacy markers still serve ordinary visits. */
    public function testWaitingFailureAndCheckedZeroWithoutTimeCoverage(): void
    {
        $reader = new AnalyticsVisitPublicationReader();
        self::assertWithheld($reader->readSlices(1, 1, 0), 'waiting');
        $writer = self::writer();
        self::assertWithheld($reader->readSlices(1, 1, 0), 'waiting');
        Database::sql('UPDATE hilos_analytics_visit_head SET phase = ?', [AnalyticsVisitPublisher::FAILED], index: self::PEER);
        self::assertWithheld($reader->readSlices(1, 1, 0), 'failed');
        self::complete(AnalyticsVisitPublisher::start($writer));
        $zero = $reader->readSlices(1, 1, 0);
        self::assertSame([1, 1, 0, null, [], null], [
            $zero->attempt, $zero->publishedGeneration, $zero->throughInputId, $zero->coveredThroughTs, self::rows($zero), $zero->next,
        ]);
        Database::sql('UPDATE hilos_analytics_visit_head SET phase = ?', [AnalyticsVisitPublisher::FAILED], index: self::PEER);
        self::assertEquals($zero, $reader->readSlices(1, 1, 0));
        Database::sql('UPDATE hilos_analytics_visit_head SET phase = ?', [AnalyticsVisitPublisher::READY], index: self::PEER);
        foreach ([null, 1] as $count) {
            Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = ?', [$count], index: self::PEER);
            self::assertSame(0, $reader->read()->visitCount);
            self::assertWithheld($reader->readSlices(1, 1, 0));
        }
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = 0', index: self::PEER);
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (from_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional, cube_slice_count)
            VALUES (1, 0, 0, 0, 0, 0, 0)', index: self::PEER);
        self::assertWithheld($reader->readSlices(1, 1, 0), 'failed');
        self::assertFalse(Database::hasOpenTransactions());
        Database::sql('DELETE FROM hilos_analytics_visit_snapshot WHERE browser_session_id IS NULL', index: self::PEER);
        self::assertWithheld($reader->readSlices(1, 1, 0));
    }

    /**
     * The inherited session opens beyond the requested window. Its count still governs each page.
     *
     * @param ?int $declared Changed number of expected rows in that session
     * @param bool $loseOnlyRow Whether the stored interval disappears
     */
    #[TestWith([null, false])]
    #[TestWith([0, false])]
    #[TestWith([1, true])]
    public function testAdmissionChecksTheWholePublicationOnEveryPage(?int $declared, bool $loseOnlyRow): void
    {
        $writer = self::writer();
        self::complete(AnalyticsVisitPublisher::start($writer));
        self::complete(self::startCovered($writer, 0));
        Database::sql('INSERT INTO hilos_analytics_visit_snapshot
            (id, browser_session_id, from_generation, until_generation, observed_input_id,
             incomplete, undecided, needs_liveness, has_provisional, cube_slice_count)
            VALUES (11, 1, 1, 2, 0, 0, 0, 0, 0, NULL), (12, 1, 2, 3, 0, 0, 0, 0, 0, 2),
                   (13, 1, 3, NULL, 0, 0, 0, 0, 0, NULL), (14, 2, 1, NULL, 0, 0, 0, 0, 0, 1),
                   (15, 3, 1, NULL, 0, 0, 0, 0, 0, 0)');
        $slices = Hilos::$db->analyticsVisitSlices;
        foreach ([11, 12, 13] as $version) {
            $slices->actions->create($version, 1, 0, 0, null, AnalyticsVisitSlice::GUEST, AnalyticsVisitSlice::OPEN, null, null, null, false);
        }
        $slices->actions->create(12, 2, 5, 5, null, AnalyticsVisitSlice::SIGNED_IN, AnalyticsVisitSlice::OPEN, null, null, null, false);
        $slices->actions->create(14, 1, 50, 50, null, AnalyticsVisitSlice::UNKNOWN, AnalyticsVisitSlice::OPEN, null, null, null, false);
        $reader = new AnalyticsVisitPublicationReader();
        $page = $reader->readSlices(1, 2, 10, limit: 1);
        self::assertSame([[12, 1, 0, 0, null, 'guest', 'open', null, null, null, false]], self::rows($page));
        self::assertSame(0, $page->coveredThroughTs);
        self::assertNotNull($page->next);
        self::assertSame([[12, 2, 5, 5, null, 'signed_in', 'open', null, null, null, false]],
            self::rows($reader->readSlices(1, 2, 10, after: $page->next)));
        self::assertSame([12, 12, 14], array_column(self::rows($reader->readSlices(1, 2, 50, fromTs: 0)), 0));
        if ($loseOnlyRow) {
            Database::sql('DELETE FROM hilos_analytics_visit_slice WHERE snapshot_id = 14', index: self::PEER);
        } else {
            Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = ? WHERE id = 14', [$declared], index: self::PEER);
        }
        self::assertWithheld($reader->readSlices(1, 2, 10, after: $page->next));
        self::assertWithheld($reader->readSlices(1, 2, 10, limit: 1));
        self::assertWithheld($reader->readSlices(1, 2, 50, fromTs: 0));
        self::assertSame(AnalyticsVisitPublication::READY, $reader->read()->state);
        if ($loseOnlyRow) {
            Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = 0 WHERE id = 14', index: self::PEER);
            self::assertSame([12, 12], array_column(self::rows($reader->readSlices(1, 2, 50)), 0));
            Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = 1, until_generation = NULL WHERE id = 11',
                index: self::PEER);
            self::assertWithheld($reader->readSlices(1, 2, 50));
        }
    }

    /** A transfer beyond the mark blocks even a previously issued continuation. A missing table fails the read. */
    public function testTransferAndReadFailureWithholdRowsAndContinuation(): void
    {
        Database::sql("INSERT INTO hilos_analytics_browser_session (session_token, first_seen_ts, last_seen_ts)
            VALUES ('one', 0, 10), ('two', 0, 10)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (1, 'tab', 'west', 0, 10)");
        self::complete(AnalyticsVisitPublisher::start(self::writer()));
        $reader = new AnalyticsVisitPublicationReader();
        $first = $reader->readSlices(1, 1, 10, fromTs: 0, limit: 1);
        self::assertNotNull($first->next);
        Database::sql('RENAME TABLE hilos_analytics_visit_slice TO test_hidden_visit_slice');
        try {
            self::assertWithheld($reader->readSlices(1, 1, 10, fromTs: 0, after: $first->next), 'failed');
            self::assertFalse(Database::hasOpenTransactions());
        } finally {
            Database::sql('RENAME TABLE test_hidden_visit_slice TO hilos_analytics_visit_slice');
        }
        Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES (?, 1)',
            [AnalyticsVisitInputBatch::SESSION], index: self::PEER);
        self::assertSame([[1, 1, 0, 10, null, 'unknown', 'closed', 10, null, null, false]],
            self::rows($reader->readSlices(1, 1, 10, fromTs: 0, after: $first->next)));
        Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id, target_session_id) VALUES (?, 1, 2)',
            [AnalyticsVisitInputBatch::MOVE], index: self::PEER);
        self::assertWithheld($reader->readSlices(1, 1, 10, fromTs: 0, after: $first->next));
        self::assertWithheld($reader->readSlices(1, 1, 10));
    }

    /**
     * @param int $opening Original tab opening in milliseconds
     * @param int $closing Exact disconnect in milliseconds
     * @param string $key Connection key in the journal
     * @return list<array<string, mixed>> Accepted facts for a tab spanning the requested edges
     */
    private static function calendarTab(int $opening, int $closing, string $key = 'tab'): array
    {
        return [
            AnalyticsJournalRecord::wsConnectionOpen($key, null, $opening),
            AnalyticsJournalRecord::wsConnectionAttach($key, 'browser', null, null, $opening),
            AnalyticsJournalRecord::wsConnectionClose($key, $closing),
        ];
    }

    /**
     * @param ?int $closing Exact disconnect of B, or null for a live tab
     * @param bool $replace Whether to publish the facts once before adding the conflict
     * @param int $conflictAt Date of Account evidence
     * @param ?int $runEnd Upper bound of A on its own run
     * @param bool $missingOpening Whether the earlier snapshot loses its first open state
     * @param ?string $difference Independent evidence in the earlier publication
     * @param ?string $sharedPageKey Subscription of a view replayed with the conflict
     */
    private static function publishSeparateReturn(
        ?int $closing,
        bool $replace,
        int $conflictAt,
        ?int $runEnd,
        bool $missingOpening,
        ?string $difference = null,
        ?string $sharedPageKey = null,
    ): void {
        $runKey = $runEnd === null ? null : 'dddddddddddddddddddddddddddddddd';
        $guestAt = $missingOpening ? 63_000 : 61_500;
        $accountTab = $conflictAt === 63_000 ? 'a' : 'b';
        $facts = [
            ...self::calendarTab(-2000, -1000, 'first'),
            AnalyticsJournalRecord::wsConnectionOpen('a', null, 0, $runKey),
            AnalyticsJournalRecord::wsConnectionAttach('a', 'browser', null, null, 0),
            AnalyticsJournalRecord::wsConnectionClose('a', 1000),
            ...($runEnd === null ? [] : [AnalyticsJournalRecord::wsRunEnd($runKey, $runEnd)]),
            AnalyticsJournalRecord::wsConnectionOpen('b', null, 61_001),
            AnalyticsJournalRecord::wsConnectionAttach('b', 'browser', null, null, 61_001),
            $closing === null
                ? AnalyticsJournalRecord::wsConnectionIpChange('b', '192.0.2.2', 64_000)
                : AnalyticsJournalRecord::wsConnectionClose('b', $closing),
            AnalyticsJournalRecord::wsConnectionIpChange('a', '192.0.2.1', 63_000),
            AnalyticsJournalRecord::userAction('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'b', null, 'open', null, $guestAt),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(
                'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', AnalyticsActionActorKind::Guest, null, null, $guestAt,
            )),
        ];
        $conflict = [
            AnalyticsJournalRecord::userAction('bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', $accountTab, null, 'edit', null, $conflictAt),
            AnalyticsJournalRecord::actionActor(new AnalyticsActionActor(
                'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', AnalyticsActionActorKind::Account, 9, null, $conflictAt,
            )),
        ];
        if ($sharedPageKey !== null) {
            $view = AnalyticsJournalRecord::pageSessionOpen(
                $sharedPageKey, 'a', 'home', null, 1000, new AnalyticsPageView($sharedPageKey, AnalyticsPageViewKind::Open, 0),
            );
            $facts[] = $view;
            $conflict[] = $view;
        }
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        $expected = self::separateReturnStates(true, $closing, $conflictAt, $runEnd, $guestAt);
        if (!$replace) {
            $input = self::load('both actions on the first pass', [...$facts, ...$conflict]);
            self::complete(AnalyticsVisitPublisher::start($writer));
            $fresh = $reader->read()->snapshots[1];
            self::assertSeparateReturnPages($reader, 1, $input, $fresh->id, $expected);
            return;
        }

        $initialInput = self::load('separate return and connecting point', $facts);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $published = $reader->read();
        $before = $published->snapshots[1];
        $prior = self::separateReturnStates(false, $closing, $conflictAt, $runEnd, $guestAt);
        self::assertSeparateReturnPages($reader, 1, $initialInput, $before->id, $prior);
        if ($difference !== null) {
            $residual = self::alterJoinedEvidence($difference, $before->id, $published->records[1][0]->id, $prior);
            foreach ($expected as &$state) {
                ++$state[0];
            }
            unset($state);
            $expected = [...$residual, ...$expected];
            usort($expected, static fn (array $a, array $b): int => [$a[2], $a[0]] <=> [$b[2], $b[0]]);
        }
        if ($missingOpening) {
            self::assertSame(1, Database::sql(
                'DELETE FROM hilos_analytics_visit_slice WHERE snapshot_id = ? AND visit_seq = 1 AND valid_from_ts = -2000',
                [$before->id], index: self::PEER,
            )->affectedRows());
            self::assertWithheld($reader->readSlices(1, 1, 62_999));
            self::assertWithheld($reader->readSlices(1, 1, 64_000, fromTs: -2000));
        }

        $input = self::load('conflicting action', $conflict);
        self::assertGreaterThan($initialInput, $input);
        if ($sharedPageKey !== null) {
            self::assertSharedPageOpening($published, $sharedPageKey);
        }
        $pass = AnalyticsVisitPublisher::start($writer);
        $step = $pass->step();
        self::assertSame(AnalyticsVisitStep::More, $step);
        while ($step === AnalyticsVisitStep::More) {
            if ($missingOpening) {
                self::assertWithheld($reader->readSlices(1, 1, 62_999));
                self::assertWithheld($reader->readSlices(1, 1, 64_000, fromTs: -2000));
            } else {
                self::assertSeparateReturnPages($reader, 1, $initialInput, $before->id, $prior);
            }
            $step = $pass->step();
        }
        self::assertSame(AnalyticsVisitStep::Published, $step);
        $replacement = $reader->read()->snapshots[1];
        self::assertNotSame($before->id, $replacement->id);
        self::assertSeparateReturnPages($reader, 2, $input, $replacement->id, $expected);
        self::assertTrue(isset(Hilos::$db->analyticsVisitSnapshots[$before->id]));
        self::complete($pass, false);
        self::assertFalse(isset(Hilos::$db->analyticsVisitSnapshots[$before->id]));
        self::assertSame(0, Hilos::$db->analyticsVisitSlices->countForSnapshot($before->id));
        self::assertSeparateReturnPages($reader, 2, $input, $replacement->id, $expected);
    }

    /**
     * The calculated pair supplies source evidence before the writer omits its disputed ordinary records.
     *
     * @param AnalyticsVisitPublication $published Earlier publication with one numbered visit
     * @param string $pageKey Expected subscription of the shared view
     */
    private static function assertSharedPageOpening(AnalyticsVisitPublication $published, string $pageKey): void
    {
        self::assertCount(1, $published->records[1]);
        $record = $published->records[1][0];
        self::assertSame(1, $record->visitNo);
        $events = array_values(array_filter(
            $published->events[$record->id], static fn ($event): bool => $event->kind === AnalyticsVisitEventKind::PageOpen->value,
        ));
        self::assertCount(1, $events);
        self::assertSame([$pageKey, 0, 1000], [$events[0]->pageKey, $events[0]->viewNo, $events[0]->createdTs]);

        $timeline = Database::readSnapshot(DatabaseNames::PRIMARY, static function () use ($pageKey): AnalyticsVisitTimeline {
            $sources = new WeakMap();
            $facts = new AnalyticsVisitFactReader($sources);
            $connections = (new AnalyticsWsConnectionReader())->forSession(1);
            $views = $facts->views(1)->facts;
            self::assertSame(
                [[$pageKey, 0, 1000, true]],
                array_map(static fn ($view): array => [$view->pageKey, $view->viewNo, $view->ts, $view->isConnectionOpeningProven], $views),
            );
            return (new AnalyticsVisitCalculator($sources))->calculate(
                (new AnalyticsPresenceCalculator())->calculate(1, null, ...$connections),
                ...$facts->boundaries(1)->facts,
                ...$facts->actions(1)->facts,
                ...$views,
            );
        });
        self::assertSame([1 => 0], $timeline->disputePrefixes);
        $parts = iterator_to_array($timeline);
        self::assertSame(-2000, $parts[0]->startedTs);
        $clips = array_map(static fn ($clip): array => [$clip->connectionId, $clip->startedTs, $clip->lastPresentTs],
            [...$parts[0]->segments, ...$parts[1]->segments]);
        self::assertSame(array_map(static fn ($anchor): array => [$anchor->connectionId, $anchor->startedTs, $anchor->lastPresentTs],
            $published->anchors[$record->id]), $clips);

        $shared = [];
        foreach ($parts as $index => $visit) {
            foreach ($visit as $event) {
                if ($event->fact->kind === AnalyticsVisitEventKind::PageOpen) {
                    $shared[] = [$index, AnalyticsVisitNumberMatcher::eventKey($event), $event->fact->ts];
                }
            }
        }
        // A's view belongs to the physical part that supplies the disputed suffix.
        self::assertSame([[1, 'view:' . $pageKey . ':0', 1000]], $shared);
    }

    /**
     * @param string $difference Reason to preserve a separate earlier observation
     * @param int $snapshot Earlier visible snapshot
     * @param int $record Earlier joined ordinary record
     * @param list<list<mixed>> $prior Expected states of the earlier publication after the fixture change
     * @return list<list<mixed>> Expected retained observations and their own dates
     */
    private static function alterJoinedEvidence(string $difference, int $snapshot, int $record, array &$prior): array
    {
        $retainedEnd = 1000;
        if ($difference === 'competing number') {
            self::assertSame(1, Database::sql(
                "INSERT INTO hilos_analytics_visit_hold (snapshot_id, visit_no, participant_kind, connection_id, started_ts, last_present_ts)
                SELECT ?, 7, 'guest', connection_id, started_ts, 62000
                FROM hilos_analytics_visit_anchor WHERE record_id = ? AND started_ts = 61001",
                [$snapshot, $record], index: self::PEER,
            )->affectedRows());
            self::assertSame(1, Database::sql(
                'UPDATE hilos_analytics_visit_head SET next_visit_no = 8 WHERE id = 1', index: self::PEER,
            )->affectedRows());
        } elseif ($difference === 'shortened clip') {
            self::assertSame(1, Database::sql(
                'UPDATE hilos_analytics_visit_anchor SET last_present_ts = 64001 WHERE record_id = ? AND started_ts = 61001',
                [$record], index: self::PEER,
            )->affectedRows());
        } elseif ($difference === 'prefix crossing the cut') {
            self::assertSame(2, Database::sql(
                'UPDATE hilos_analytics_visit_slice
                SET valid_until_ts = IF(valid_from_ts = 1000, 63501, valid_until_ts),
                    valid_from_ts = IF(valid_from_ts = 63000, 63501, valid_from_ts)
                WHERE snapshot_id = ? AND visit_seq = 1 AND valid_from_ts IN (1000, 63000)',
                [$snapshot], index: self::PEER,
            )->affectedRows());
            $prior[3][3] = 63_501;
            $prior[6][2] = 63_501;
            return [[1, -2000, 63_000, 63_501, 'unknown', 'closed', 1000, null, null, false]];
        } else {
            $retainedEnd = 999;
            $prior[3][6] = $retainedEnd;
            self::assertSame(1, Database::sql(
                'UPDATE hilos_analytics_visit_slice SET ended_ts = ? WHERE snapshot_id = ? AND visit_seq = 1 AND valid_from_ts = 1000',
                [$retainedEnd, $snapshot], index: self::PEER,
            )->affectedRows());
        }
        if ($difference === 'different recovered end') {
            return [[1, -2000, 1000, 63_000, 'unknown', 'undecided', null, $retainedEnd, $retainedEnd, true]];
        }
        $residual = [[1, -2000, 1000, 63_000, 'unknown', 'closed', $retainedEnd, null, null, false]];
        if ($difference === 'shortened clip') {
            $residual[] = [1, -2000, 64_000, null, 'guest', 'uncertain', null, 64_000, null, true];
        }
        return $residual;
    }

    /**
     * @param AnalyticsVisitPublicationReader $reader Reads the specified publication
     * @param int $generation Published generation
     * @param int $input Accepted input
     * @param int $snapshot Visible version of the session
     * @param list<list<mixed>> $history Expected unmasked states in validity order
     */
    private static function assertSeparateReturnPages(
        AnalyticsVisitPublicationReader $reader, int $generation, int $input, int $snapshot, array $history,
    ): void {
        foreach ([64_000, 62_999, 63_000, 63_499, 63_500, 63_501, 63_999, -2000, -1000, 0, 1000, 61_001, 61_500, 62_000] as $at) {
            $point = [];
            $stream = [];
            foreach ($history as $state) {
                if ($state[2] > $at) {
                    break;
                }
                $active = $state[3] === null || $state[3] > $at;
                $row = [$snapshot, ...$state];
                if ($active) {
                    $row[4] = null;
                    $point[] = $row;
                }
                $stream[] = $row;
            }
            self::assertSlicePage($reader->readSlices(1, $generation, $at, fromTs: -2000), $generation, $input, null, $stream);
            self::assertSlicePage($reader->readSlices(1, $generation, $at), $generation, $input, null, $point);
        }
        self::assertSame(count($history), Hilos::$db->analyticsVisitSlices->countForSnapshot($snapshot));
    }

    /**
     * @param bool $conflicting Whether Account evidence is published
     * @param ?int $closing Exact disconnect of B, or null for a live tab
     * @param int $conflictAt Date of Account evidence
     * @param ?int $runEnd Upper bound of A on its own run
     * @param int $guestAt Date of Guest evidence
     * @return list<list<mixed>> Expected states in validity order, with unmasked end times
     */
    private static function separateReturnStates(bool $conflicting, ?int $closing, int $conflictAt, ?int $runEnd, int $guestAt): array
    {
        $join = 63_000;
        $return = $conflicting ? 3 : 2;
        $states = [
            [1, -2000, -2000, -1000, 'unknown', 'open', null, null, null, false],
            [1, -2000, -1000, 0, 'unknown', 'closed', -1000, null, null, false],
            [1, -2000, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, -2000, 1000, $join, 'unknown', 'closed', 1000, null, null, false],
            [$return, 61_001, 61_001, $guestAt, 'unknown', 'open', null, null, null, false],
        ];
        if ($guestAt < $join) {
            $states[] = [$return, 61_001, $guestAt, min($closing ?? $join, $join), 'guest', 'open', null, null, null, false];
        }
        if ($closing !== null && $closing < $join) {
            $states[] = [$return, 61_001, $closing, $join, 'guest', 'closed', $closing, null, null, false];
        }
        if ($conflicting && $conflictAt > $join) {
            $states[] = [1, -2000, $join, $conflictAt, 'guest', 'open', null, null, null, true];
        }

        $number = $conflicting ? 2 : 1;
        $start = $conflicting ? $conflictAt : -2000;
        $from = $conflicting ? $conflictAt : $join;
        $group = $conflicting ? 'unknown' : 'guest';
        $open = $conflicting ? 'undecided' : 'open';
        if ($closing === null || $closing > $join) {
            $states[] = [$number, $start, $from, $closing, $group, $open, null, null, null, true];
        }
        if ($closing !== null) {
            $end = max($join, $closing);
            if ($runEnd !== null) {
                $states[] = $conflicting
                    ? [$number, $start, $end, null, $group, 'undecided', $end, $end, $end, true]
                    : [$number, $start, $end, null, $group, 'closed', $end, null, null, true];
            } else {
                $states[] = [$number, $start, $end, null, $group, $conflicting ? 'undecided' : 'uncertain', null, $end, null, true];
            }
        }
        return $states;
    }

    /**
     * @param string $file Journal receipt name
     * @param list<array<string, mixed>> $records Facts supplied by that file
     * @return int Last accepted input mark of the file
     */
    private static function load(string $file, array $records): int
    {
        $result = new AnalyticsJournalLoader(new AnalyticsStore())->load('west', $file, array_map(AnalyticsJournalRecord::encode(...), $records));
        self::assertSame([count($records), []], [$result->recordCount, $result->skipped]);
        self::assertNotNull($result->visitInputId);
        return $result->visitInputId;
    }

    /**
     * @param AnalyticsVisitSlicePage $page Materialized portion
     * @param int $generation Expected published generation
     * @param int $input Expected input mark
     * @param ?int $coverage Expected inclusive time coverage
     * @param list<list<mixed>> $expected Ordered contribution keys and state fields
     */
    private static function assertSlicePage(AnalyticsVisitSlicePage $page, int $generation, int $input, ?int $coverage, array $expected): void
    {
        self::assertSame([1, $generation, $input, $coverage, 0, null], [
            $page->attempt, $page->publishedGeneration, $page->throughInputId, $page->coveredThroughTs, $page->throughLossId, $page->next,
        ]);
        self::assertSame($expected, self::rows($page));
    }

    /**
     * The peer installs the staged replacement and retires its predecessor after the reader has seen the marker.
     *
     * @param AnalyticsVisitPublicationReader $reader Reader of generation one
     * @param AnalyticsVisitSlicePosition $anchor Last key of the first page
     * @param int $cutoff Input included by the replacement
     * @return AnalyticsVisitSlicePage Last portion begun before the switch
     */
    private static function readAcrossSwitch(
        AnalyticsVisitPublicationReader $reader, AnalyticsVisitSlicePosition $anchor, int $cutoff,
    ): AnalyticsVisitSlicePage {
        $db = new class extends HilosDbContext {
            public ?Closure $beforeSlices = null;

            /**
             * @param string $name Mounted collection
             * @return DbCollection Original collection after the peer commits
             */
            public function __get(string $name): DbCollection
            {
                if ($name === self::analyticsVisitSlices && $this->beforeSlices !== null) {
                    ($this->beforeSlices)();
                    $this->beforeSlices = null;
                }
                return parent::__get($name);
            }
        };
        $db->configure();
        Hilos::$db = $db;
        $db->beforeSlices = static function () use ($cutoff): void {
            self::assertTrue(Database::canReadInApplicationTransaction(DatabaseNames::PRIMARY));
            Database::transactionStart(self::PEER);
            try {
                Database::sql('INSERT INTO hilos_analytics_visit_snapshot
                    (from_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional, cube_slice_count)
                    VALUES (2, ?, 0, 0, 0, 0, 0)', [$cutoff], index: self::PEER);
                Database::sql('UPDATE hilos_analytics_visit_head
                    SET published_generation = 2, through_input_id = ?, covered_through_ts = 20, phase = ?',
                    [$cutoff, AnalyticsVisitPublisher::READY], index: self::PEER);
                Database::sql('DELETE FROM hilos_analytics_visit_snapshot WHERE until_generation = 2
                    OR (browser_session_id IS NULL AND from_generation = 1)', index: self::PEER);
                Database::transactionCommit(self::PEER);
            } finally {
                Database::transactionRollback(self::PEER);
            }
        };
        Database::sql('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED', index: DatabaseConnectionDefaults::PRIMARY_INDEX);
        try {
            $page = $reader->readSlices(1, 1, 20, after: $anchor);
            self::assertNull($db->beforeSlices);
            self::assertFalse(Database::hasOpenTransactions());
            return $page;
        } finally {
            Database::close(DatabaseConnectionDefaults::PRIMARY_INDEX);
            Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
        }
    }

    /**
     * @param AnalyticsVisitSlicePage $page Materialized portion
     * @return list<array> Contribution keys and all state fields in reading order
     */
    private static function rows(AnalyticsVisitSlicePage $page): array
    {
        self::assertSame('ready', $page->state);
        $rows = [];
        foreach ($page->rows as $row) {
            $slice = $row->slice;
            $rows[] = [
                $row->snapshotId, $slice->visitSeq, $slice->startedTs, $slice->validFromTs, $slice->validUntilTs,
                $slice->participantGroup, $slice->endKind, $slice->endedTs, $slice->lastPresentTs, $slice->endedByTs, $slice->incomplete,
            ];
        }
        return $rows;
    }

    /**
     * @param AnalyticsVisitSlicePage $page Withheld portion
     * @param string $state Expected reason
     */
    private static function assertWithheld(AnalyticsVisitSlicePage $page, string $state = AnalyticsVisitPublication::UNAVAILABLE): void
    {
        self::assertSame([$state, null, null, null, null, null, null, []], [
            $page->state, $page->attempt, $page->publishedGeneration, $page->throughInputId, $page->coveredThroughTs, $page->throughLossId,
            $page->next, $page->rows,
        ]);
    }
}
