<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsPresenceCalculator;
use Hilos\Core\Analytics\AnalyticsPresenceInterval;
use Hilos\Core\Analytics\AnalyticsPresenceTimeline;
use Hilos\Core\Analytics\AnalyticsVisit;
use Hilos\Core\Analytics\AnalyticsVisitCalculator;
use Hilos\Core\Analytics\AnalyticsVisitDraft;
use Hilos\Core\Analytics\AnalyticsVisitEnd;
use Hilos\Core\Analytics\AnalyticsVisitEventKind;
use Hilos\Core\Analytics\AnalyticsVisitFact;
use Hilos\Core\Analytics\AnalyticsVisitParticipant;
use Hilos\Core\Analytics\AnalyticsVisitSlice;
use Hilos\Core\Analytics\AnalyticsVisitTimeline;
use Hilos\Core\Analytics\AnalyticsVisitUnassignedFact;
use Hilos\Core\Analytics\AnalyticsVisitUnassignedReason;
use Hilos\Core\Analytics\AnalyticsWsConnectionEvidence;
use Hilos\Core\Analytics\AnalyticsWsConnectionState;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use WeakMap;

/**
 * Rows are [sequence, start, from, until, group, end kind, exact end, last presence, upper bound, incomplete].
 * Use midnight at the epoch to exercise signed milliseconds and distinguish zero from absence.
 */
final class AnalyticsVisitSliceProjectorTest extends TestCase
{
    private const int BROWSER = 4;
    private const int ADMIN = 8;
    private const int OTHER = 9;

    /** A later attempt must not move the first proof or change the ordinary visit's retrospective participant. */
    public function testFirstGuestProofInsideOrAtTheStartOfTheDay(): void
    {
        foreach ([60_000, 0] as $first) {
            $attempt = self::action($first, 'aa');
            $repeat = self::action(600_000, 'bb');
            $timeline = self::calculate([self::live(1, -60_000, 610_000)], 620_000, $attempt, $repeat);
            self::assertSame([
                [1, -60_000, -60_000, $first, 'unknown', 'open', null, null, null, false],
                [1, -60_000, $first, null, 'guest', 'open', null, null, null, false],
            ], self::rows($timeline));

            $visits = iterator_to_array($timeline);
            self::assertCount(1, $visits);
            $visit = $visits[0];
            self::assertSame(AnalyticsActionActorKind::Guest, $visit->participant->kind);
            self::assertSame([-60_000, 610_000, null, null, AnalyticsVisitEnd::LIVE, 0, 2], [
                $visit->startedTs, $visit->lastPresentTs, $visit->endedByTs, $visit->endedTs,
                $visit->end, $visit->viewCount, $visit->actionCount,
            ]);
            self::assertSame([$attempt, $repeat], array_column(iterator_to_array($visit), 'fact'));
        }
    }

    /** The reader supplies the actor on the accepted attempt even when its evidence arrived after midnight. */
    public function testLateActorUsesAcceptanceTimeInEitherDeliveryOrder(): void
    {
        $connections = [self::live(1, -120_000, 300_000)];
        $view = AnalyticsVisitFact::view(self::BROWSER, -100_000, AnalyticsVisitEventKind::PageOpen, 'aa', 0, 'ab', 'home', true);
        $missing = AnalyticsVisitFact::action(self::BROWSER, -60_000, 'bc', 'save', null, null, null, false, false, true);
        $later = self::action(300_000, 'cd', self::ADMIN);
        self::assertSame([
            [1, -120_000, -120_000, 300_000, 'unknown', 'open', null, null, null, false],
            [1, -120_000, 300_000, null, 'signed_in', 'open', null, null, null, false],
        ], self::rows(self::calculate($connections, 300_000, $view, $missing, $later)));

        $facts = [$view, self::action(-60_000, 'bc', self::ADMIN), $later];
        foreach ([$facts, array_reverse($facts)] as $order) {
            self::assertSame([
                [1, -120_000, -120_000, -60_000, 'unknown', 'open', null, null, null, false],
                [1, -120_000, -60_000, null, 'signed_in', 'open', null, null, null, false],
            ], self::rows(self::calculate($connections, 300_000, ...$order)));
        }
    }

    /** A takeover stop, direct exit, guest attempt and another account's entry share one source millisecond. */
    public function testIdentityCutsKeepBothAccountsTheTakeoverAndTheInstantGuestSeparate(): void
    {
        $facts = [
            self::boundary(-40, AnalyticsVisitEventKind::SignIn),
            self::boundary(-20, AnalyticsVisitEventKind::TakeoverStart, target: self::OTHER),
            self::boundary(0, AnalyticsVisitEventKind::TakeoverStop, target: self::OTHER),
            self::boundary(0, AnalyticsVisitEventKind::SignOut, target: self::OTHER),
            self::action(0, 'aa'),
            self::boundary(0, AnalyticsVisitEventKind::SignIn, self::OTHER),
        ];
        foreach ([$facts, array_reverse($facts)] as $order) {
            $timeline = self::calculate([self::live(1, -50, 20)], 20, ...$order);
            self::assertSame([
                [1, -50, -50, -40, 'unknown', 'open', null, null, null, false],
                [1, -50, -40, null, 'unknown', 'closed', -40, null, null, false],
                [2, -40, -40, -20, 'signed_in', 'open', null, null, null, false],
                [2, -40, -20, null, 'signed_in', 'closed', -20, null, null, false],
                [3, -20, -20, 0, 'signed_in', 'open', null, null, null, false],
                [3, -20, 0, null, 'signed_in', 'closed', 0, null, null, false],
                [4, 0, 0, null, 'guest', 'closed', 0, null, null, false],
                [5, 0, 0, null, 'signed_in', 'open', null, null, null, false],
            ], self::rows($timeline));
            self::assertSame([
                'visitSeq', 'startedTs', 'validFromTs', 'validUntilTs', 'participantGroup',
                'endKind', 'endedTs', 'lastPresentTs', 'endedByTs', 'incomplete',
            ], array_keys((array)$timeline->slices[4]));
            $visits = iterator_to_array($timeline);
            self::assertSame(self::ADMIN, $visits[2]->participant->userId);
            self::assertSame(self::OTHER, $visits[4]->participant->userId);
        }

        // The departing account is first proven by the exit itself.
        self::assertSame([
            [1, -10, -10, 0, 'unknown', 'open', null, null, null, false],
            [1, -10, 0, null, 'signed_in', 'closed', 0, null, null, false],
            [2, 0, 0, null, 'guest', 'open', null, null, null, false],
        ], self::rows(self::calculate([self::live(1, -10, 1)], 1, self::boundary(0, AnalyticsVisitEventKind::SignOut))));
    }

    /** Before the compatible return the exact disconnect is visible even if the return window has not expired. */
    public function testDisconnectAndReturnAtBothEdgesOfTheMinute(): void
    {
        $first = self::closed(1, -100, 0);
        $login = self::boundary(-101, AnalyticsVisitEventKind::SignIn);
        $open = [1, -100, -100, 0, 'signed_in', 'open', null, null, null, false];
        $closed = [1, -100, 0, null, 'signed_in', 'closed', 0, null, null, false];
        foreach ([1, 60_000] as $cutoff) {
            self::assertSame([$open, $closed], self::rows(self::calculate([$first], $cutoff, $login)));
        }
        foreach ([59_999, 60_000] as $return) {
            self::assertSame([
                $open,
                [1, -100, 0, $return, 'signed_in', 'closed', 0, null, null, false],
                [1, -100, $return, null, 'signed_in', 'open', null, null, null, false],
            ], self::rows(self::calculate([$first, self::live(2, $return, 70_000)], 70_000, $login, self::action(65_000, 'aa', self::ADMIN))));
        }
        self::assertSame([
            $open,
            $closed,
            [2, 60_001, 60_001, null, 'signed_in', 'closed', 60_001, null, null, false],
        ], self::rows(self::calculate([$first, self::closed(2, 60_001, 60_001)], null, $login)));

        // The first actor on the second connection does not identify the first connection or the idle return.
        self::assertSame([
            [1, -100, -100, 0, 'unknown', 'open', null, null, null, false],
            [1, -100, 0, 100, 'unknown', 'closed', 0, null, null, false],
            [1, -100, 100, 200, 'unknown', 'open', null, null, null, false],
            [1, -100, 200, null, 'guest', 'open', null, null, null, false],
        ], self::rows(self::calculate([$first, self::live(2, 100, 300)], 300, self::action(200, 'ab'))));
    }

    /** An uncertain end and a disputed join retain separate evidence even when neither visit has a public number. */
    public function testUnknownGroupUncertainEndAndUndecidedOpeningHaveDistinctStates(): void
    {
        $lost = new AnalyticsWsConnectionEvidence(1, -100, 0, null, 60_000, AnalyticsWsConnectionState::Incomplete, true);
        $earlier = [
            [1, -100, -100, 0, 'unknown', 'open', null, null, null, false],
            [1, -100, 0, 60_000, 'unknown', 'uncertain', null, 0, null, true],
            [1, -100, 60_000, null, 'unknown', 'uncertain', null, 0, 60_000, true],
        ];
        self::assertSame($earlier, self::rows(self::calculate([$lost], null)));
        foreach ([
            [self::live(2, 90_000, 91_000), [
                [2, 90_000, 90_000, null, 'unknown', 'undecided', null, null, null, true],
            ]],
            [self::closed(2, 90_000, 91_000), [
                [2, 90_000, 90_000, 91_000, 'unknown', 'undecided', null, null, null, true],
                [2, 90_000, 91_000, null, 'unknown', 'undecided', 91_000, 91_000, 91_000, true],
            ]],
            [new AnalyticsWsConnectionEvidence(2, 90_000, 91_000, null, 95_000, AnalyticsWsConnectionState::Incomplete, true), [
                [2, 90_000, 90_000, 91_000, 'unknown', 'undecided', null, null, null, true],
                [2, 90_000, 91_000, 95_000, 'unknown', 'undecided', null, 91_000, null, true],
                [2, 90_000, 95_000, null, 'unknown', 'undecided', null, 91_000, 95_000, true],
            ]],
        ] as [$return, $expected]) {
            self::assertSame([...$earlier, ...$expected], self::rows(self::calculate([$lost, $return], 100_000)));
        }
        self::assertSame([
            ...$earlier,
            [2, 120_001, 120_001, null, 'unknown', 'open', null, null, null, false],
        ], self::rows(self::calculate([$lost, self::live(2, 120_001, 130_000)], 130_000)));

        // The carried account and the later local actor share a group. Only the latter proves separation.
        $different = self::calculate(
            [$lost, self::live(2, 90_000, 95_000)], 100_000,
            self::boundary(-110, AnalyticsVisitEventKind::SignIn),
            self::action(92_000, 'aa', self::OTHER), self::action(94_000, 'bb', self::OTHER),
        );
        self::assertSame([
            [1, -100, -100, 0, 'signed_in', 'open', null, null, null, false],
            [1, -100, 0, 60_000, 'signed_in', 'uncertain', null, 0, null, true],
            [1, -100, 60_000, null, 'signed_in', 'uncertain', null, 0, 60_000, true],
            [2, 90_000, 90_000, 92_000, 'signed_in', 'undecided', null, null, null, true],
            [2, 90_000, 92_000, null, 'signed_in', 'open', null, null, null, false],
        ], self::rows($different));

        $bounded = self::calculate(
            [$lost], 60_000,
            self::boundary(-50, AnalyticsVisitEventKind::SignIn), self::boundary(1000, AnalyticsVisitEventKind::SignOut),
        );
        self::assertSame([
            [1, -100, -100, -50, 'unknown', 'open', null, null, null, false],
            [1, -100, -50, null, 'unknown', 'closed', -50, null, null, false],
            [2, -50, -50, 0, 'signed_in', 'open', null, null, null, false],
            [2, -50, 0, 1000, 'signed_in', 'uncertain', null, 0, null, true],
            [2, -50, 1000, null, 'signed_in', 'uncertain', null, 0, 1000, true],
        ], self::rows($bounded));

        // A proven return supersedes the earlier uncertain tail before its upper bound takes effect.
        self::assertSame([
            [1, -100, -100, 0, 'unknown', 'open', null, null, null, false],
            [1, -100, 0, 10, 'unknown', 'uncertain', null, 0, null, true],
            [1, -100, 10, 20, 'unknown', 'open', null, null, null, false],
            [1, -100, 20, 60_000, 'unknown', 'uncertain', null, 20, null, true],
            [1, -100, 60_000, null, 'unknown', 'uncertain', null, 20, 60_000, true],
        ], self::rows(self::calculate([$lost, self::closed(2, 10, 20)], 60_000)));

        $conflict = self::calculate(
            [self::live(1, 0, 400)], 400,
            self::action(50, 'aa'), self::action(100, 'bb', self::OTHER), self::boundary(200, AnalyticsVisitEventKind::SignOut, self::OTHER),
        );
        self::assertSame([
            [1, 0, 0, 50, 'unknown', 'open', null, null, null, false],
            [1, 0, 50, 100, 'guest', 'open', null, null, null, false],
            [1, 0, 100, 200, 'unknown', 'open', null, null, null, true],
            [1, 0, 200, null, 'unknown', 'closed', 200, null, null, true],
            [2, 200, 200, null, 'guest', 'open', null, null, null, false],
        ], self::rows($conflict));

        $conflictingAttempts = [self::action(100, 'aa'), self::action(100, 'bb', self::OTHER)];
        self::assertSame([
            [1, 0, 0, 100, 'unknown', 'open', null, null, null, false],
            [1, 0, 100, null, 'unknown', 'open', null, null, null, true],
        ], self::rows(self::calculate([self::live(1, 0, 200)], 200, ...$conflictingAttempts)));
    }

    /** A later incomplete tab and a participant proof at the same moment produce one new state. */
    public function testConnectionLossAndParticipantProofShareAnInclusiveEdge(): void
    {
        $lost = new AnalyticsWsConnectionEvidence(2, 0, 0, null, 200, AnalyticsWsConnectionState::Incomplete, true);
        $live = self::live(1, -100, 100);
        foreach ([[$live, $lost], [$lost, $live]] as $tabs) {
            $timeline = self::calculate($tabs, 100, self::action(0, 'aa'));
            self::assertSame([
                [1, -100, -100, 0, 'unknown', 'open', null, null, null, false],
                [1, -100, 0, null, 'guest', 'open', null, null, null, true],
            ], self::rows($timeline));
            self::assertTrue(iterator_to_array($timeline)[0]->incomplete);
        }

        self::assertSame([
            [1, -100, -100, 0, 'unknown', 'open', null, null, null, false],
            [1, -100, 0, null, 'unknown', 'closed', 0, null, null, false],
            [2, 0, 0, null, 'signed_in', 'open', null, null, null, true],
        ], self::rows(self::calculate([$live, $lost], 100, self::boundary(0, AnalyticsVisitEventKind::SignIn))));

        self::assertSame([
            [1, -100, -100, 0, 'unknown', 'open', null, null, null, false],
            [1, -100, 0, 20, 'unknown', 'open', null, null, null, true],
            [1, -100, 20, null, 'unknown', 'closed', 20, null, null, true],
            [2, 20, 20, null, 'signed_in', 'open', null, null, null, true],
        ], self::rows(self::calculate([$live, $lost], 100, self::boundary(20, AnalyticsVisitEventKind::SignIn))));

        self::assertSame([
            [1, -100, -100, 0, 'unknown', 'open', null, null, null, false],
            [1, -100, 0, 300, 'unknown', 'open', null, null, null, true],
            [1, -100, 300, null, 'unknown', 'closed', 300, null, null, true],
        ], self::rows(self::calculate([self::closed(1, -100, 300), $lost], null)));
    }

    /** A cut gets the loss only when the source can reach it. */
    public function testIdentityCutKeepsLossOnItsSourceSide(): void
    {
        $main = self::closed(1, 0, 1000);
        $lost = new AnalyticsWsConnectionEvidence(2, 100, 100, null, 200, AnalyticsWsConnectionState::Incomplete, true);
        $timeline = self::calculate([$main, $lost], null, self::boundary(400, AnalyticsVisitEventKind::SignIn));
        self::assertSame([
            [1, 0, 0, 100, 'unknown', 'open', null, null, null, false],
            [1, 0, 100, 400, 'unknown', 'open', null, null, null, true],
            [1, 0, 400, null, 'unknown', 'closed', 400, null, null, true],
            [2, 400, 400, 1000, 'signed_in', 'open', null, null, null, false],
            [2, 400, 1000, null, 'signed_in', 'closed', 1000, null, null, false],
        ], self::rows($timeline));
        self::assertSame([true, true], array_column(iterator_to_array($timeline), 'incomplete'));
    }

    /** A run-end contradiction after a cut and the earlier overlap apply to different contributions. */
    public function testRunEndContradictionAndEarlierOverlapHaveSeparateDates(): void
    {
        $main = self::closed(1, 0, 1000);
        $late = new AnalyticsWsConnectionEvidence(2, 100, 100, 500, null, AnalyticsWsConnectionState::Closed, true, 500, 200);
        $timeline = self::calculate([$main, $late], null, self::boundary(400, AnalyticsVisitEventKind::SignIn));
        self::assertSame([
            [1, 0, 0, 100, 'unknown', 'open', null, null, null, false],
            [1, 0, 100, 400, 'unknown', 'open', null, null, null, true],
            [1, 0, 400, null, 'unknown', 'closed', 400, null, null, true],
            [2, 400, 400, 500, 'signed_in', 'open', null, null, null, false],
            [2, 400, 500, 1000, 'signed_in', 'open', null, null, null, true],
            [2, 400, 1000, null, 'signed_in', 'closed', 1000, null, null, true],
        ], self::rows($timeline));
    }

    /** A prior close applies until the next opening, provided the other tabs did not already outlast it. */
    public function testEarlierCloseRequiresTheWholePartToHaveEnded(): void
    {
        $late = new AnalyticsWsConnectionEvidence(1, 0, 1200, 1000, null, AnalyticsWsConnectionState::Closed, true, 1200);
        self::assertSame([
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, 1100, 'unknown', 'closed', 1000, null, null, false],
            [1, 0, 1100, 1200, 'unknown', 'open', null, null, null, false],
            [1, 0, 1200, 1400, 'unknown', 'open', null, null, null, true],
            [1, 0, 1400, null, 'unknown', 'uncertain', null, 1400, null, true],
        ], self::rows(self::calculate([$late, self::closed(2, 1100, 1400)], null)));
        self::assertSame([
            [1, 0, 0, 1200, 'unknown', 'open', null, null, null, false],
            [1, 0, 1200, 1400, 'unknown', 'open', null, null, null, true],
            [1, 0, 1400, null, 'unknown', 'uncertain', null, 1400, null, true],
        ], self::rows(self::calculate([$late, self::closed(2, 900, 1400)], null)));
    }

    /** A run-bound contradiction before the closing tab's later presence limits the old close. */
    public function testEarlierCloseEndsAtTheFirstContradictingPresence(): void
    {
        $main = new AnalyticsWsConnectionEvidence(1, 0, 1300, 1000, null, AnalyticsWsConnectionState::Closed, true, 1300);
        $lost = new AnalyticsWsConnectionEvidence(2, 100, 1200, null, null, AnalyticsWsConnectionState::Incomplete, true, 1200, 900);
        self::assertSame([
            [1, 0, 0, 100, 'unknown', 'open', null, null, null, false],
            [1, 0, 100, 1000, 'unknown', 'open', null, null, null, true],
            [1, 0, 1000, 1200, 'unknown', 'closed', 1000, null, null, true],
            [1, 0, 1200, 1250, 'unknown', 'uncertain', null, 1200, null, true],
            [1, 0, 1250, 1400, 'unknown', 'open', null, null, null, true],
            [1, 0, 1400, null, 'unknown', 'uncertain', null, 1400, null, true],
        ], self::rows(self::calculate([$main, $lost, self::closed(3, 1250, 1400)], null)));
        $lost = new AnalyticsWsConnectionEvidence(2, 100, 950, null, null, AnalyticsWsConnectionState::Incomplete, true, 950, 900);
        self::assertSame([
            [1, 0, 0, 100, 'unknown', 'open', null, null, null, false],
            [1, 0, 100, 1000, 'unknown', 'open', null, null, null, true],
            [1, 0, 1000, 1300, 'unknown', 'uncertain', null, 1000, null, true],
            [1, 0, 1300, null, 'unknown', 'uncertain', null, 1300, null, true],
        ], self::rows(self::calculate([$main, $lost], null)));
    }

    /** Each retained source point narrows uncertainty even when an exact close follows it. */
    public function testRunEndPointAndExactCloseHaveDistinctEdges(): void
    {
        $tab = new AnalyticsWsConnectionEvidence(1, 0, 1100, 1200, null, AnalyticsWsConnectionState::Closed, true, 1100, 900);
        self::assertSame([
            [1, 0, 0, 900, 'unknown', 'uncertain', null, 0, null, true],
            [1, 0, 900, 1100, 'unknown', 'uncertain', null, 0, 900, true],
            [1, 0, 1100, 1200, 'unknown', 'uncertain', null, 1100, null, true],
            [1, 0, 1200, null, 'unknown', 'closed', 1200, null, null, true],
        ], self::rows(self::calculate([$tab], null)));

        $cut = self::boundary(1000, AnalyticsVisitEventKind::SignIn);
        $later = new AnalyticsWsConnectionEvidence(1, 0, 1200, null, null, AnalyticsWsConnectionState::Incomplete, true, 1200, 1100);
        self::assertSame([
            [1, 0, 0, 1000, 'unknown', 'uncertain', null, 0, null, true],
            [1, 0, 1000, 1200, 'unknown', 'uncertain', null, 0, 1000, true],
            [1, 0, 1200, null, 'unknown', 'closed', 1000, null, null, false],
            [2, 1000, 1200, null, 'signed_in', 'uncertain', null, 1200, null, true],
        ], self::rows(self::calculate([$later], null, $cut)));
    }

    /** Proof on a later return applies there until the earlier connection reaches it. */
    public function testProofOnASeparateReturnBeforeTheJoin(): void
    {
        $tab = new AnalyticsWsConnectionEvidence(1, 0, 63_000, 1000, null, AnalyticsWsConnectionState::Closed, true, 63_000);
        $return = self::closed(2, 61_001, 62_000);
        $action = self::action(61_500, 'aa');
        $sources = new WeakMap();
        $sources[$action] = ['id' => 2, 'opened' => 61_001];
        $presence = new AnalyticsPresenceCalculator()->calculate(self::BROWSER, null, $tab, $return);
        $timeline = new AnalyticsVisitCalculator($sources)->calculate($presence, $action);
        self::assertSame([
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, 63_000, 'unknown', 'closed', 1000, null, null, false],
            [1, 0, 63_000, null, 'guest', 'uncertain', null, 63_000, null, true],
            [2, 61_001, 61_001, 61_500, 'unknown', 'open', null, null, null, false],
            [2, 61_001, 61_500, 62_000, 'guest', 'open', null, null, null, false],
            [2, 61_001, 62_000, 63_000, 'guest', 'closed', 62_000, null, null, false],
        ], self::rows($timeline));
        self::assertSame([1], array_column(iterator_to_array($timeline), 'actionCount'));

        $short = new AnalyticsWsConnectionEvidence(2, 61_001, 61_001, null, 62_000, AnalyticsWsConnectionState::Incomplete, true);
        self::assertSame([
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, 63_000, 'unknown', 'closed', 1000, null, null, false],
            [1, 0, 63_000, null, 'unknown', 'uncertain', null, 63_000, null, true],
            [2, 61_001, 61_001, 62_000, 'unknown', 'uncertain', null, 61_001, null, true],
            [2, 61_001, 62_000, 63_000, 'unknown', 'uncertain', null, 61_001, 62_000, true],
        ], self::rows(self::calculate([$tab, $short], null)));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSeparateReturnKeepsOneContributionBeforeALateConflict(bool $conflicting): void
    {
        $presence = new AnalyticsPresenceCalculator()->calculate(
            self::BROWSER, null, self::closed(1, -2000, -1000),
            new AnalyticsWsConnectionEvidence(2, 0, 63_000, 1000, null, AnalyticsWsConnectionState::Closed, true, 63_000),
            self::closed(3, 61_001, 62_000),
        );
        $guest = self::action(61_500, 'aa');
        $account = self::action(63_000, 'bb', self::ADMIN);
        $sources = new WeakMap();
        $sources[$guest] = ['id' => 3, 'opened' => 61_001];
        $sources[$account] = ['id' => 2, 'opened' => 0];
        $facts = $conflicting ? [$guest, $account] : [$guest];
        $timeline = new AnalyticsVisitCalculator($sources)->calculate($presence, ...$facts);

        self::assertSame($conflicting ? [1 => 0] : [], $timeline->disputePrefixes);
        $sequence = $conflicting ? 3 : 2;
        self::assertSame([
            [$sequence, 61_001, 61_001, 61_500, 'unknown', 'open', null, null, null, false],
            [$sequence, 61_001, 61_500, 62_000, 'guest', 'open', null, null, null, false],
            [$sequence, 61_001, 62_000, 63_000, 'guest', 'closed', 62_000, null, null, false],
        ], array_values(array_filter(self::rows($timeline), static fn (array $row): bool => $row[1] === 61_001)));
    }

    public function testIdentityCutAtTheExactEndOfASeparateReturn(): void
    {
        $tab = new AnalyticsWsConnectionEvidence(1, 0, 63_000, 1000, null, AnalyticsWsConnectionState::Closed, true, 63_000);
        $return = self::closed(2, 61_001, 62_000);
        $timeline = self::calculate(
            [$tab, $return], null, self::action(10, 'aa'), self::action(61_001, 'bb'), self::boundary(62_000, AnalyticsVisitEventKind::SignIn),
        );
        self::assertSame([
            [1, 0, 0, 10, 'unknown', 'open', null, null, null, false],
            [1, 0, 10, 1000, 'guest', 'open', null, null, null, false],
            [1, 0, 1000, 63_000, 'guest', 'closed', 1000, null, null, false],
            [1, 0, 63_000, null, 'guest', 'closed', 62_000, null, null, false],
            [2, 62_000, 62_000, 63_000, 'signed_in', 'closed', 62_000, null, null, false],
            [2, 62_000, 63_000, null, 'signed_in', 'uncertain', null, 63_000, null, true],
            [3, 61_001, 61_001, 62_000, 'guest', 'open', null, null, null, false],
            [3, 61_001, 62_000, 63_000, 'guest', 'closed', 62_000, null, null, false],
        ], self::rows($timeline));
    }

    /** @param ?int $upper Run end of the tab overlapping the separate return, if present */
    #[TestWith([null])]
    #[TestWith([62_000])]
    #[TestWith([64_000])]
    public function testSeparateReturnKeepsItsOwnOverlapDate(?int $upper): void
    {
        $tab = new AnalyticsWsConnectionEvidence(1, 0, 63_000, 1000, null, AnalyticsWsConnectionState::Closed, true, 63_000);
        $return = self::closed(2, 61_001, 65_000);
        $early = new AnalyticsWsConnectionEvidence(3, 500, 500, null, 900, AnalyticsWsConnectionState::Incomplete, true);
        $action = self::action(61_500, 'aa');
        $repeat = self::action(61_700, 'bb');
        $cut = self::boundary(62_000, AnalyticsVisitEventKind::SignIn);
        $sources = new WeakMap();
        $sources[$action] = $sources[$repeat] = ['id' => 2, 'opened' => 61_001];
        $first = [
            [1, 0, 0, 500, 'unknown', 'open', null, null, null, false],
            [1, 0, 500, 1000, 'unknown', 'open', null, null, null, true],
            [1, 0, 1000, 63_000, 'unknown', 'closed', 1000, null, null, true],
            [1, 0, 63_000, null, 'guest', 'closed', 62_000, null, null, true],
        ];
        $tabs = [$tab, $return, $early];
        if ($upper !== null) {
            $tabs[] = new AnalyticsWsConnectionEvidence(4, 61_500, 61_500, null, $upper, AnalyticsWsConnectionState::Incomplete, true);
        }
        $presence = new AnalyticsPresenceCalculator()->calculate(self::BROWSER, null, ...$tabs);
        $timeline = new AnalyticsVisitCalculator($sources)->calculate($presence, $action, $repeat, $cut);
        $arriving = $upper === 64_000 ? [] : [[2, 62_000, 62_000, 63_000, 'signed_in', 'open', null, null, null, false]];
        self::assertSame([
            ...$first,
            ...$arriving,
            [2, 62_000, $upper === 64_000 ? 62_000 : 63_000, 65_000, 'signed_in', 'open', null, null, null, true],
            [2, 62_000, 65_000, null, 'signed_in', 'uncertain', null, 65_000, null, true],
            [3, 61_001, 61_001, 61_500, 'unknown', 'open', null, null, null, false],
            [3, 61_001, 61_500, 62_000, 'guest', 'open', null, null, null, $upper !== null],
            [3, 61_001, 62_000, 63_000, 'guest', 'closed', 62_000, null, null, $upper !== null],
        ], self::rows($timeline), "Return upper bound: $upper");
    }

    /** Both historical returns keep their own loss and closed bounds until the common join. */
    public function testMultipleSeparateReturnsKeepIndependentLosses(): void
    {
        $tabs = [
            new AnalyticsWsConnectionEvidence(1, 0, 126_000, 1000, null, AnalyticsWsConnectionState::Closed, true, 126_000),
            self::closed(2, 61_001, 65_000),
            self::closed(3, 125_001, 129_000),
            new AnalyticsWsConnectionEvidence(4, 61_500, 61_500, null, 64_000, AnalyticsWsConnectionState::Incomplete, true),
            new AnalyticsWsConnectionEvidence(5, 125_500, 125_500, null, 128_000, AnalyticsWsConnectionState::Incomplete, true),
        ];
        self::assertSame([
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, 126_000, 'unknown', 'closed', 1000, null, null, false],
            [1, 0, 126_000, 129_000, 'unknown', 'open', null, null, null, true],
            [1, 0, 129_000, null, 'unknown', 'uncertain', null, 129_000, null, true],
            [2, 61_001, 61_001, 61_500, 'unknown', 'open', null, null, null, false],
            [2, 61_001, 61_500, 65_000, 'unknown', 'open', null, null, null, true],
            [2, 61_001, 65_000, 126_000, 'unknown', 'closed', 65_000, null, null, true],
            [3, 125_001, 125_001, 125_500, 'unknown', 'open', null, null, null, false],
            [3, 125_001, 125_500, 126_000, 'unknown', 'open', null, null, null, true],
        ], self::rows(self::calculate($tabs, null)));
    }

    /**
     * @param int $lastProof Date of the second return's first guest attempt
     * @param string $group Expected group of the second return after its exact end
     * @param ?int $shortAttempt Moment of another attempt after its source tab ends
     */
    #[TestWith([126_000, 'guest'])]
    #[TestWith([126_001, 'unknown'])]
    #[TestWith([126_000, 'guest', 125_999])]
    #[TestWith([126_000, 'guest', 126_000])]
    public function testSeparateReturnProofAtItsExactEnd(int $lastProof, string $group, ?int $shortAttempt = null): void
    {
        $first = self::action(64_000, 'aa');
        $repeat = self::action(64_999, 'bb');
        $last = self::action($lastProof, 'cc');
        $sources = new WeakMap();
        $sources[$first] = $sources[$repeat] = ['id' => 2, 'opened' => 61_001];
        $sources[$last] = ['id' => 3, 'opened' => 125_001];
        $facts = [$first, $repeat, $last];
        if ($shortAttempt !== null) {
            $outside = self::action($shortAttempt, 'bc');
            $sources[$outside] = ['id' => 5, 'opened' => 125_001];
            array_splice($facts, 2, 0, [$outside]);
        }
        $presence = self::separateReturnPresence(self::closed(5, 125_001, 125_900));
        $timeline = new AnalyticsVisitCalculator($sources)->calculate($presence, ...array_reverse($facts));
        self::assertSame([
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, 127_000, 'unknown', 'closed', 1000, null, null, false],
            [1, 0, 127_000, null, 'guest', 'uncertain', null, 127_000, null, true],
            [2, 61_001, 61_001, 64_000, 'unknown', 'open', null, null, null, false],
            [2, 61_001, 64_000, 65_000, 'guest', 'open', null, null, null, false],
            [2, 61_001, 65_000, 127_000, 'guest', 'closed', 65_000, null, null, false],
            [3, 125_001, 125_001, 126_000, 'unknown', 'open', null, null, null, false],
            [3, 125_001, 126_000, 127_000, $group, 'closed', 126_000, null, null, false],
        ], self::rows($timeline));
        self::assertSame([$facts], self::visitFacts($timeline));
    }

    /**
     * @param int $at Moment of guest evidence
     * @param ?int $opening Proven source opening
     * @param ?int $conflictAt Moment of an incompatible attempt
     * @param string $returnGroup Expected group on the closed return
     */
    #[TestWith([126_000, 125_001, null, 'guest'])]
    #[TestWith([126_001, 125_001, null, 'unknown'])]
    #[TestWith([126_000, 125_001, 126_001, 'guest'])]
    #[TestWith([126_000, 125_001, 126_000, 'unknown'])]
    #[TestWith([126_000, null, null, 'unknown'])]
    #[TestWith([126_000, 61_001, null, 'unknown'])]
    public function testSeparateReturnRequiresPresenceOnTheActionSource(int $at, ?int $opening, ?int $conflictAt, string $returnGroup): void
    {
        $action = self::action($at, 'aa');
        $facts = [$action];
        $sources = new WeakMap();
        if ($opening !== null) {
            $sources[$action] = ['id' => $opening === 61_001 ? 2 : 3, 'opened' => $opening];
        }
        $events = [$action];
        $unassigned = [];
        if ($conflictAt !== null) {
            $conflict = self::action($conflictAt, 'bb', self::OTHER);
            array_unshift($facts, $conflict);
            $sources[$conflict] = ['id' => 3, 'opened' => 125_001];
            $events = [];
            $unassigned = [
                new AnalyticsVisitUnassignedFact($action, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
                new AnalyticsVisitUnassignedFact($conflict, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
            ];
        }
        $timeline = new AnalyticsVisitCalculator($sources)->calculate(self::separateReturnPresence(), ...$facts);
        self::assertSame([$events], self::visitFacts($timeline));
        self::assertEquals($unassigned, iterator_to_array($timeline->unassignedFacts()));
        self::assertSame([
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, 127_000, 'unknown', 'closed', 1000, null, null, false],
            [1, 0, 127_000, null, $conflictAt === null ? 'guest' : 'unknown', 'uncertain', null, 127_000, null, true],
            [2, 61_001, 61_001, 65_000, 'unknown', 'open', null, null, null, false],
            [2, 61_001, 65_000, 127_000, 'unknown', 'closed', 65_000, null, null, false],
            [3, 125_001, 125_001, 126_000, 'unknown', 'open', null, null, null, false],
            [3, 125_001, 126_000, 127_000, $returnGroup, 'closed', 126_000, null, null, false],
        ], self::rows($timeline));
    }

    /**
     * @param ?int $actor Account on the attempt, or null for a guest
     * @param bool $signedIn Whether SignIn already established the participant
     * @param string $returnGroup Expected group on the closed return
     * @param bool $reconfirmed Whether a compatible sign-in occurs inside the return
     */
    #[TestWith([null, true, 'unknown'])]
    #[TestWith([self::OTHER, true, 'unknown'])]
    #[TestWith([self::ADMIN, true, 'signed_in'])]
    #[TestWith([null, false, 'guest'])]
    #[TestWith([null, true, 'unknown', true])]
    public function testSeparateReturnComparesTheFirstAttemptWithConfirmedContext(
        ?int $actor, bool $signedIn, string $returnGroup, bool $reconfirmed = false,
    ): void {
        $attempt = self::action(126_000, 'aa', $actor);
        $signIn = self::boundary(0, AnalyticsVisitEventKind::SignIn);
        $sources = new WeakMap();
        $sources[$attempt] = ['id' => 3, 'opened' => 125_001];
        $conflict = $signedIn && $actor !== self::ADMIN;
        $boundaries = $signedIn ? [$signIn] : [];
        if ($reconfirmed) {
            $boundaries[] = self::boundary(125_999, AnalyticsVisitEventKind::SignIn);
        }
        $timeline = new AnalyticsVisitCalculator($sources)->calculate(self::separateReturnPresence(), $attempt, ...$boundaries);
        self::assertSame([$conflict ? $boundaries : [...$boundaries, $attempt]], self::visitFacts($timeline));
        self::assertEquals(
            $conflict ? [new AnalyticsVisitUnassignedFact($attempt, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT)] : [],
            iterator_to_array($timeline->unassignedFacts()),
        );
        $visit = iterator_to_array($timeline)[0];
        self::assertSame([0, 127_000, null, null, AnalyticsVisitEnd::UNCERTAIN, true, $conflict ? null : 1], [
            $visit->startedTs, $visit->lastPresentTs, $visit->endedByTs, $visit->endedTs,
            $visit->end, $visit->incomplete, $visit->actionCount,
        ]);
        $prefix = $signedIn ? 'signed_in' : 'unknown';
        self::assertSame([
            [1, 0, 0, 1000, $prefix, 'open', null, null, null, false],
            [1, 0, 1000, 127_000, $prefix, 'closed', 1000, null, null, false],
            [1, 0, 127_000, null, $returnGroup, 'uncertain', null, 127_000, null, true],
            [2, 61_001, 61_001, 65_000, $prefix, 'open', null, null, null, false],
            [2, 61_001, 65_000, 127_000, $prefix, 'closed', 65_000, null, null, false],
            [3, 125_001, 125_001, 126_000, $prefix, 'open', null, null, null, false],
            [3, 125_001, 126_000, 127_000, $returnGroup, 'closed', 126_000, null, null, false],
        ], self::rows($timeline));
    }

    /**
     * @param ?int $signInTs Source moment of the compatible sign-in, or null when absent
     * @param ?int $actor Account on the last attempt, or null for a guest
     * @param ?int $shortOpening Opening of an overlapping tab, or null when absent
     */
    #[TestWith([125_999, null])]
    #[TestWith([125_999, self::ADMIN])]
    #[TestWith([null, null])]
    #[TestWith([125_000, null])]
    #[TestWith([125_001, null])]
    #[TestWith([126_000, null])]
    #[TestWith([125_999, null, 125_001])]
    #[TestWith([125_999, null, 125_999])]
    public function testCompatibleSignInDatesTheSeparateReturn(?int $signInTs, ?int $actor, ?int $shortOpening = null): void
    {
        $earlier = self::action(64_000, 'aa', self::ADMIN);
        $last = self::action(126_000, 'bb', $actor);
        $signIn = $signInTs === null ? null : self::boundary($signInTs, AnalyticsVisitEventKind::SignIn);
        $sources = new WeakMap();
        $sources[$earlier] = ['id' => 2, 'opened' => 61_001];
        $sources[$last] = ['id' => 3, 'opened' => 125_001];
        $tabs = $shortOpening === null ? [] : [self::closed(4, $shortOpening, max($shortOpening, 125_900))];
        $timeline = new AnalyticsVisitCalculator($sources)->calculate(
            self::separateReturnPresence(...$tabs), ...($signIn === null ? [$last, $earlier] : [$last, $signIn, $earlier]),
        );
        $conflict = $actor === null;
        $events = $signIn === null ? [] : [$signIn];
        if (!$conflict) {
            $events = [$earlier, $signIn, $last];
        }
        self::assertSame([$events], self::visitFacts($timeline));
        self::assertEquals(
            $conflict ? [
                new AnalyticsVisitUnassignedFact($earlier, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
                new AnalyticsVisitUnassignedFact($last, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
            ] : [],
            iterator_to_array($timeline->unassignedFacts()),
        );
        $visit = iterator_to_array($timeline)[0];
        self::assertSame([
            $conflict ? null : self::ADMIN, 0, 127_000, null, null, AnalyticsVisitEnd::UNCERTAIN, true,
            $conflict, $conflict ? null : 0, $conflict ? null : 2,
        ], [
            $visit->participant?->userId, $visit->startedTs, $visit->lastPresentTs, $visit->endedByTs, $visit->endedTs,
            $visit->end, $visit->incomplete, $visit->participantUndecided, $visit->viewCount, $visit->actionCount,
        ]);
        self::assertSame(array_fill(0, count($events), 0), array_column(iterator_to_array($visit), 'positionInMillisecond'));

        $openReturn = match ($signInTs) {
            125_001 => [[3, 125_001, 125_001, 126_000, 'signed_in', 'open', null, null, null, false]],
            125_999 => [
                [3, 125_001, 125_001, 125_999, 'unknown', 'open', null, null, null, false],
                [3, 125_001, 125_999, 126_000, 'signed_in', 'open', null, null, null, false],
            ],
            default => [[3, 125_001, 125_001, 126_000, 'unknown', 'open', null, null, null, false]],
        };
        $closedGroup = !$conflict ? 'signed_in' : ($signIn === null ? 'guest' : 'unknown');
        self::assertSame([
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, 127_000, 'unknown', 'closed', 1000, null, null, false],
            [1, 0, 127_000, null, $conflict ? 'unknown' : 'signed_in', 'uncertain', null, 127_000, null, true],
            [2, 61_001, 61_001, 64_000, 'unknown', 'open', null, null, null, false],
            [2, 61_001, 64_000, 65_000, 'signed_in', 'open', null, null, null, false],
            [2, 61_001, 65_000, 127_000, 'signed_in', 'closed', 65_000, null, null, false],
            ...$openReturn,
            [3, 125_001, 126_000, 127_000, $closedGroup, 'closed', 126_000, null, null, false],
        ], self::rows($timeline));
    }

    /**
     * @param ?int $signInTs Source moment of the compatible sign-in, or null when absent
     * @param bool $bounded Whether the disputed return has a run end above its last point
     */
    #[TestWith([null, false])]
    #[TestWith([125_999, false])]
    #[TestWith([null, true])]
    #[TestWith([125_999, true])]
    #[TestWith([126_000, true])]
    #[TestWith([126_500, true])]
    public function testCompatibleSignInDatesTheDisputedReturn(?int $signInTs, bool $bounded): void
    {
        $earlier = self::action(64_000, 'aa', self::ADMIN);
        $facts = $signInTs === null ? [$earlier] : [$earlier, self::boundary($signInTs, AnalyticsVisitEventKind::SignIn)];
        $sources = new WeakMap();
        $sources[$earlier] = ['id' => 2, 'opened' => 61_001];
        $presence = new AnalyticsPresenceCalculator()->calculate(
            self::BROWSER, null,
            new AnalyticsWsConnectionEvidence(1, 0, 127_000, 1000, null, AnalyticsWsConnectionState::Closed, true, 127_000),
            new AnalyticsWsConnectionEvidence(2, 61_001, 65_000, null, 66_000, AnalyticsWsConnectionState::Incomplete, true),
            $bounded
                ? new AnalyticsWsConnectionEvidence(3, 125_500, 126_000, null, 126_500, AnalyticsWsConnectionState::Incomplete, true)
                : self::live(3, 125_500, 126_000),
        );
        $timeline = new AnalyticsVisitCalculator($sources)->calculate($presence, ...$facts);
        self::assertSame([$facts], self::visitFacts($timeline));
        self::assertSame([], iterator_to_array($timeline->unassignedFacts()));
        $visit = iterator_to_array($timeline)[0];
        self::assertSame([
            self::ADMIN, 0, 127_000, null, null, $bounded ? AnalyticsVisitEnd::UNCERTAIN : AnalyticsVisitEnd::LIVE, true, false, 0, 1,
        ], [
            $visit->participant?->userId, $visit->startedTs, $visit->lastPresentTs, $visit->endedByTs, $visit->endedTs,
            $visit->end, $visit->incomplete, $visit->participantUndecided, $visit->viewCount, $visit->actionCount,
        ]);
        self::assertSame(array_fill(0, count($facts), 0), array_column(iterator_to_array($visit), 'positionInMillisecond'));

        $presentUntil = $bounded ? 126_000 : 127_000;
        $inside = $signInTs === 125_999;
        $tailGroup = $inside || $signInTs === 126_000 ? 'signed_in' : 'unknown';
        self::assertSame([
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, 127_000, 'unknown', 'closed', 1000, null, null, false],
            [1, 0, 127_000, null, 'signed_in', $bounded ? 'uncertain' : 'open', null, $bounded ? 127_000 : null, null, true],
            [2, 61_001, 61_001, 64_000, 'unknown', 'open', null, null, null, true],
            [2, 61_001, 64_000, 65_000, 'signed_in', 'open', null, null, null, true],
            [2, 61_001, 65_000, 66_000, 'signed_in', 'uncertain', null, 65_000, null, true],
            [2, 61_001, 66_000, 127_000, 'signed_in', 'uncertain', null, 65_000, 66_000, true],
            [3, 125_500, 125_500, $inside ? 125_999 : $presentUntil, 'unknown', 'undecided', null, null, null, true],
            ...($inside ? [[3, 125_500, 125_999, $presentUntil, 'signed_in', 'undecided', null, null, null, true]] : []),
            ...($bounded ? [
                [3, 125_500, 126_000, 126_500, $tailGroup, 'undecided', null, 126_000, null, true],
                [3, 125_500, 126_500, 127_000, $tailGroup, 'undecided', null, 126_000, 126_500, true],
            ] : []),
        ], self::rows($timeline));
    }

    /** @param ?int $earlierLast Last proven point of the earlier return, or null if still present */
    #[TestWith([65_000])]
    #[TestWith([null])]
    public function testSignInOnAnotherOpeningRequiresAUniqueHistoricalReturn(?int $earlierLast): void
    {
        $participant = AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Account, self::ADMIN, null);
        $draft = new AnalyticsVisitDraft(0, 1, null, true);
        $draft->earlierBounds = [
            new AnalyticsPresenceInterval(65_000, 127_000, $earlierLast, null, null, 61_001),
            new AnalyticsPresenceInterval(125_001, 126_000, null, null, null, 125_001),
        ];
        $draft->retainReturnSignIn($participant, 125_001, $draft->earlierBounds);
        self::assertSame($earlierLast === null ? [] : [125_001 => [125_001 => $participant]], $draft->returnParticipantChanges());
    }

    /**
     * @param ?int $firstActor Account on the first attempt, or null for a guest
     * @param bool $includeCommonConflict Whether an unlocated conflict precedes the final attempt
     * @param bool $includeLast Whether the final attempt is present
     * @param ?int $lastActor Account on the final attempt, or null for a guest
     * @param int $lastOpening Proven opening of the final attempt's source
     * @param string $returnGroup Expected group on the closed return
     * @param int $firstAt Moment of the first attempt
     */
    #[TestWith([null, true, true, self::OTHER, 125_001, 'unknown'])]
    #[TestWith([null, false, true, self::OTHER, 125_001, 'unknown'])]
    #[TestWith([null, true, false, self::OTHER, 125_001, 'guest'])]
    #[TestWith([null, true, true, null, 125_001, 'guest'])]
    #[TestWith([null, true, true, self::OTHER, 61_001, 'guest'])]
    #[TestWith([self::ADMIN, true, true, self::OTHER, 125_001, 'unknown'])]
    #[TestWith([null, true, true, self::OTHER, 125_500, 'guest'])]
    #[TestWith([null, true, true, self::OTHER, 125_001, 'unknown', 125_999])]
    #[TestWith([null, true, true, self::OTHER, 125_500, 'guest', 125_999])]
    public function testSeparateReturnConflictUsesItsOwnParticipants(
        ?int $firstActor, bool $includeCommonConflict, bool $includeLast, ?int $lastActor, int $lastOpening, string $returnGroup,
        int $firstAt = 126_000,
    ): void {
        $at = 126_000;
        $first = self::action($firstAt, 'aa', $firstActor);
        $commonConflict = self::action($at, 'bb', self::OTHER);
        $last = self::action($at, 'cc', $lastActor);
        $sources = new WeakMap();
        $sources[$first] = ['id' => 3, 'opened' => 125_001];
        $sources[$last] = ['id' => match ($lastOpening) {
            61_001 => 2,
            125_001 => 3,
            125_500 => 5,
        }, 'opened' => $lastOpening];
        $facts = [$first];
        if ($includeCommonConflict) {
            $facts[] = $commonConflict;
        }
        if ($includeLast) {
            $facts[] = $last;
        }
        $presence = self::separateReturnPresence(self::closed(5, 125_500, 125_900));
        $timeline = new AnalyticsVisitCalculator($sources)->calculate($presence, ...array_reverse($facts));
        self::assertSame([[]], self::visitFacts($timeline));
        self::assertEquals(
            array_map(
                static fn (AnalyticsVisitFact $fact): AnalyticsVisitUnassignedFact =>
                    new AnalyticsVisitUnassignedFact($fact, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
                $facts,
            ),
            iterator_to_array($timeline->unassignedFacts()),
        );
        self::assertSame([
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, 127_000, 'unknown', 'closed', 1000, null, null, false],
            [1, 0, 127_000, null, 'unknown', 'uncertain', null, 127_000, null, true],
            [2, 61_001, 61_001, 65_000, 'unknown', 'open', null, null, null, false],
            [2, 61_001, 65_000, 127_000, 'unknown', 'closed', 65_000, null, null, false],
            [3, 125_001, 125_001, $firstAt, 'unknown', 'open', null, null, null, false],
            ...($firstAt < $at ? [[3, 125_001, $firstAt, $at, 'guest', 'open', null, null, null, false]] : []),
            [3, 125_001, 126_000, 127_000, $returnGroup, 'closed', 126_000, null, null, false],
        ], self::rows($timeline));
    }

    /** Another return can have its own first proof after the common contribution becomes disputed. */
    public function testSeparateReturnsKeepIndependentProofAfterACommonConflict(): void
    {
        $first = self::action(64_000, 'aa');
        $conflict = self::action(64_000, 'bb', self::OTHER);
        $next = self::action(126_000, 'cc', self::OTHER);
        $sources = new WeakMap();
        $sources[$first] = ['id' => 2, 'opened' => 61_001];
        $sources[$next] = ['id' => 3, 'opened' => 125_001];
        $timeline = new AnalyticsVisitCalculator($sources)->calculate(self::separateReturnPresence(), $next, $conflict, $first);
        self::assertSame([[]], self::visitFacts($timeline));
        self::assertEquals([
            new AnalyticsVisitUnassignedFact($first, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
            new AnalyticsVisitUnassignedFact($conflict, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
            new AnalyticsVisitUnassignedFact($next, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
        ], iterator_to_array($timeline->unassignedFacts()));
        self::assertSame([
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, 127_000, 'unknown', 'closed', 1000, null, null, false],
            [1, 0, 127_000, null, 'unknown', 'uncertain', null, 127_000, null, true],
            [2, 61_001, 61_001, 64_000, 'unknown', 'open', null, null, null, false],
            [2, 61_001, 64_000, 65_000, 'guest', 'open', null, null, null, false],
            [2, 61_001, 65_000, 127_000, 'guest', 'closed', 65_000, null, null, false],
            [3, 125_001, 125_001, 126_000, 'unknown', 'open', null, null, null, false],
            [3, 125_001, 126_000, 127_000, 'signed_in', 'closed', 126_000, null, null, false],
        ], self::rows($timeline));
    }

    /**
     * @param ?int $actor User on the attempt at the cut, null for a guest
     * @param ?string $key Attempt key, null when only context can be used
     * @param ?int $sourceId Row number of the source tab, or null if absent
     * @param bool $withArrivingTab Whether an additional tab opens at the cut
     * @param string $returnGroup Expected group on the departing return
     * @param int $shortOpening Opening of the short tab that ends before the cut
     */
    #[TestWith([null, 'bb', 3, false, 'guest'])]
    #[TestWith([null, null, 3, false, 'guest'])]
    #[TestWith([self::ADMIN, 'bb', 3, false, 'unknown'])]
    #[TestWith([self::OTHER, 'bb', 3, false, 'unknown'])]
    #[TestWith([null, 'bb', 3, true, 'guest'])]
    #[TestWith([null, 'bb', 5, true, 'unknown'])]
    #[TestWith([null, 'bb', 5, true, 'unknown', 125_500])]
    #[TestWith([null, 'bb', 4, true, 'unknown'])]
    #[TestWith([null, 'bb', 6, true, 'unknown'])]
    #[TestWith([null, 'bb', null, true, 'unknown'])]
    public function testSeparateReturnProofBelongsToTheChosenSideOfTheCut(
        ?int $actor, ?string $key, ?int $sourceId, bool $withArrivingTab, string $returnGroup, int $shortOpening = 125_001,
    ): void {
        $first = self::action(64_000, 'aa');
        $atCut = self::action(126_000, $key, $actor);
        $cut = self::boundary(126_000, AnalyticsVisitEventKind::SignIn);
        $sources = new WeakMap();
        $sources[$first] = ['id' => 2, 'opened' => 61_001];
        if ($sourceId !== null) {
            $sources[$atCut] = ['id' => $sourceId, 'opened' => match ($sourceId) {
                4 => 126_000,
                5 => $shortOpening,
                6, 3 => 125_001,
            }];
        }
        $tabs = $withArrivingTab ? [self::closed(4, 126_000, 126_500), self::closed(5, $shortOpening, 125_900)] : [];
        $timeline = new AnalyticsVisitCalculator($sources)->calculate(self::separateReturnPresence(...$tabs), $cut, $atCut, $first);
        $before = $actor === null && $key !== null ? [$first, $atCut] : [$first];
        $after = $actor === self::ADMIN ? [$cut, $atCut] : [$cut];
        self::assertSame([$before, $after], self::visitFacts($timeline));
        if ($actor === null && $key !== null) {
            [$departure, $arrival] = iterator_to_array($timeline);
            self::assertSame([0, 0], array_column(iterator_to_array($departure), 'positionInMillisecond'));
            self::assertSame([1], array_column(iterator_to_array($arrival), 'positionInMillisecond'));
        }
        $reason = match (true) {
            $key === null => AnalyticsVisitUnassignedReason::MISSING_ACTION_KEY,
            $actor === self::OTHER => AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT,
            default => null,
        };
        self::assertEquals(
            $reason === null ? [] : [new AnalyticsVisitUnassignedFact($atCut, $reason)],
            iterator_to_array($timeline->unassignedFacts()),
        );
        self::assertSame([
            [1, 0, 0, 1000, 'unknown', 'open', null, null, null, false],
            [1, 0, 1000, 127_000, 'unknown', 'closed', 1000, null, null, false],
            [1, 0, 127_000, null, 'guest', 'closed', 126_000, null, null, false],
            ...($withArrivingTab ? [[2, 126_000, 126_000, 126_500, 'signed_in', 'open', null, null, null, false]] : []),
            [2, 126_000, $withArrivingTab ? 126_500 : 126_000, 127_000, 'signed_in', 'closed',
                $withArrivingTab ? 126_500 : 126_000, null, null, false],
            [2, 126_000, 127_000, null, 'signed_in', 'uncertain', null, 127_000, null, true],
            [3, 61_001, 61_001, 64_000, 'unknown', 'open', null, null, null, false],
            [3, 61_001, 64_000, 65_000, 'guest', 'open', null, null, null, false],
            [3, 61_001, 65_000, 127_000, 'guest', 'closed', 65_000, null, null, false],
            [4, 125_001, 125_001, 126_000, 'unknown', 'open', null, null, null, false],
            [4, 125_001, 126_000, 127_000, $returnGroup, 'closed', 126_000, null, null, false],
        ], self::rows($timeline));
    }

    /** A later exact bound can apply from the moment it disproves the preceding one. */
    public function testSuccessiveEarlierClosesKeepTheirOwnEdges(): void
    {
        $main = new AnalyticsWsConnectionEvidence(1, 0, 1300, 1000, null, AnalyticsWsConnectionState::Closed, true, 1300);
        $other = new AnalyticsWsConnectionEvidence(2, 100, 1400, 1250, null, AnalyticsWsConnectionState::Closed, true, 1250, 900);
        self::assertSame([
            [1, 0, 0, 100, 'unknown', 'open', null, null, null, false],
            [1, 0, 100, 1000, 'unknown', 'open', null, null, null, true],
            [1, 0, 1000, 1250, 'unknown', 'closed', 1000, null, null, true],
            [1, 0, 1250, 1300, 'unknown', 'closed', 1250, null, null, true],
            [1, 0, 1300, 1400, 'unknown', 'uncertain', null, 1300, null, true],
            [1, 0, 1400, null, 'unknown', 'uncertain', null, 1400, null, true],
        ], self::rows(self::calculate([$main, $other], null)));
    }

    /** The guest proven between two transitions shares the loss at that instant. */
    public function testInstantGuestKeepsOverlappingLoss(): void
    {
        $main = self::closed(1, 0, 1000);
        $lost = new AnalyticsWsConnectionEvidence(2, 100, 500, null, 600, AnalyticsWsConnectionState::Incomplete, true);
        $facts = [
            self::boundary(-1, AnalyticsVisitEventKind::SignIn),
            self::boundary(400, AnalyticsVisitEventKind::SignOut),
            self::action(400, 'aa'),
            self::boundary(400, AnalyticsVisitEventKind::SignIn, self::OTHER),
        ];
        $timeline = self::calculate([$main, $lost], null, ...$facts);
        self::assertSame([
            [1, 0, 0, 100, 'signed_in', 'open', null, null, null, false],
            [1, 0, 100, 400, 'signed_in', 'open', null, null, null, true],
            [1, 0, 400, null, 'signed_in', 'closed', 400, null, null, true],
            [2, 400, 400, null, 'guest', 'closed', 400, null, null, true],
            [3, 400, 400, 1000, 'signed_in', 'open', null, null, null, true],
            [3, 400, 1000, null, 'signed_in', 'closed', 1000, null, null, true],
        ], self::rows($timeline));
    }

    /** The later disagreement starts a disputed range inside a proven return. */
    public function testAttemptConflictKeepsTheReturnBeforeItsSourceMoment(): void
    {
        $tabs = [self::closed(1, 0, 100), self::closed(2, 150, 300)];
        $first = self::action(10, 'aa');
        $return = self::action(160, 'bb');
        $conflict = self::action(250, 'cc', self::OTHER);
        $timeline = self::calculate($tabs, null, $first, $return, $conflict);
        self::assertSame([
            [1, 0, 0, 10, 'unknown', 'open', null, null, null, false],
            [1, 0, 10, 100, 'guest', 'open', null, null, null, false],
            [1, 0, 100, 150, 'guest', 'closed', 100, null, null, false],
            [1, 0, 150, 250, 'guest', 'open', null, null, null, false],
            [2, 250, 250, 300, 'unknown', 'undecided', null, null, null, true],
            [2, 250, 300, null, 'unknown', 'undecided', 300, 300, 300, true],
        ], self::rows($timeline));
    }

    /** The underlying action count and last proof advance while the entire slice set stays fixed. */
    public function testRepeatedActivityAndPresenceDoNotGrowTheProjection(): void
    {
        $first = self::action(0, 'aa');
        $expected = [[1, 0, 0, null, 'guest', 'open', null, null, null, false]];
        self::assertSame($expected, self::rows(self::calculate([self::live(1, 0, 0)], 0, $first)));
        $later = self::calculate(
            [self::live(1, 0, 86_400_000), self::live(2, 10, 80_000)], 90_000_000,
            $first, $first, self::action(3_600_000, 'bb'), self::action(86_400_000, 'cc'),
        );
        self::assertSame($expected, self::rows($later));
        $visit = iterator_to_array($later)[0];
        self::assertSame(3, $visit->actionCount);
        self::assertSame(86_400_000, $visit->lastPresentTs);
    }

    /**
     * @param list<AnalyticsWsConnectionEvidence> $connections Source connections of one session
     * @param ?int $cutoff Inclusive settled moment
     * @param AnalyticsVisitFact ...$facts Raw attempts, views and boundaries in delivery order
     * @return AnalyticsVisitTimeline Combined result before publication
     */
    private static function calculate(array $connections, ?int $cutoff, AnalyticsVisitFact ...$facts): AnalyticsVisitTimeline
    {
        $presence = new AnalyticsPresenceCalculator()->calculate(self::BROWSER, $cutoff, ...$connections);
        return new AnalyticsVisitCalculator()->calculate($presence, ...$facts);
    }

    /**
     * @param AnalyticsVisitTimeline $timeline Calculated session
     * @return list<list<mixed>> Complete rows in projection order
     */
    private static function rows(AnalyticsVisitTimeline $timeline): array
    {
        return array_map(static fn (AnalyticsVisitSlice $slice): array => array_values((array)$slice), $timeline->slices);
    }

    private static function live(int $id, int $start, int $last): AnalyticsWsConnectionEvidence
    {
        return new AnalyticsWsConnectionEvidence($id, $start, $last, null, null, AnalyticsWsConnectionState::Live, false);
    }

    private static function closed(int $id, int $start, int $end): AnalyticsWsConnectionEvidence
    {
        return new AnalyticsWsConnectionEvidence($id, $start, $end, $end, null, AnalyticsWsConnectionState::Closed, false);
    }

    private static function separateReturnPresence(AnalyticsWsConnectionEvidence ...$tabs): AnalyticsPresenceTimeline
    {
        return new AnalyticsPresenceCalculator()->calculate(
            self::BROWSER, null,
            new AnalyticsWsConnectionEvidence(1, 0, 127_000, 1000, null, AnalyticsWsConnectionState::Closed, true, 127_000),
            self::closed(2, 61_001, 65_000),
            self::closed(3, 125_001, 126_000),
            ...$tabs,
        );
    }

    /**
     * @param AnalyticsVisitTimeline $timeline Calculated session
     * @return list<list<AnalyticsVisitFact>> Ordinary facts grouped by visit in causal order
     */
    private static function visitFacts(AnalyticsVisitTimeline $timeline): array
    {
        return array_map(static fn (AnalyticsVisit $visit): array => array_column(iterator_to_array($visit), 'fact'), iterator_to_array($timeline));
    }

    private static function action(int $ts, ?string $key, ?int $user = null): AnalyticsVisitFact
    {
        $kind = $user === null ? AnalyticsActionActorKind::Guest : AnalyticsActionActorKind::Account;
        $actor = AnalyticsVisitParticipant::tryCreate($kind, $user, null);
        return AnalyticsVisitFact::action(self::BROWSER, $ts, $key, 'save', null, null, $actor, false, false, true);
    }

    private static function boundary(int $ts, AnalyticsVisitEventKind $kind, int $actor = self::ADMIN, ?int $target = null): AnalyticsVisitFact
    {
        return AnalyticsVisitFact::boundary(self::BROWSER, $ts, $kind, 12, $actor, $target);
    }
}
