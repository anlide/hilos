<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsPresenceCalculator;
use Hilos\Core\Analytics\AnalyticsPresenceSegment;
use Hilos\Core\Analytics\AnalyticsVisit;
use Hilos\Core\Analytics\AnalyticsVisitBoundary;
use Hilos\Core\Analytics\AnalyticsVisitCalculator;
use Hilos\Core\Analytics\AnalyticsVisitEnd;
use Hilos\Core\Analytics\AnalyticsVisitEventKind;
use Hilos\Core\Analytics\AnalyticsVisitFact;
use Hilos\Core\Analytics\AnalyticsVisitHoldPlan;
use Hilos\Core\Analytics\AnalyticsVisitNumberMatcher;
use Hilos\Core\Analytics\AnalyticsVisitParticipant;
use Hilos\Core\Analytics\AnalyticsVisitPlan;
use Hilos\Core\Analytics\AnalyticsWsConnectionEvidence;
use Hilos\Core\Analytics\AnalyticsWsConnectionState;
use Hilos\Core\Exception\InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AnalyticsVisitNumberMatcherTest extends TestCase
{
    /** A shifted event matches by source. Another view on the same subscription does not. */
    public function testReplayAndTimeShiftPreserveTheUniqueSourceOccurrence(): void
    {
        $matcher = new AnalyticsVisitNumberMatcher();
        $matcher->rememberEvent(41, AnalyticsVisitEventKind::Action, 'attempt', 0);
        $matcher->rememberEvent(42, AnalyticsVisitEventKind::PageUpdate, 'page:2', 0);
        $matcher->rememberEvent(43, AnalyticsVisitEventKind::SignIn, '40:sign_in:8:9:', 1);
        $boundary = AnalyticsVisitFact::boundary(1, 40, AnalyticsVisitEventKind::SignIn, 8, 9, null);
        foreach ([10, 11] as $at) {
            $action = AnalyticsVisitFact::action(1, $at, 'attempt', 'save', null, null,
                AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Account, 9, null), false, false, true);
            self::assertSame([41], $matcher->match(...self::visits([self::tab(1, 0, 20)], $action, $action)));
        }
        foreach ([1, 2] as $number) {
            $view = AnalyticsVisitFact::view(1, 10, AnalyticsVisitEventKind::PageUpdate, 'page', $number, 'opening', 'home', true);
            self::assertSame($number === 2 ? [42] : [null], $matcher->match(...self::visits([self::tab(2, 0, 20)], $view)));
        }
        self::assertSame([null], $matcher->match(...self::visits([self::tab(3, 40, 50)], $boundary)));
        self::assertSame([43], $matcher->match(...self::visits([self::tab(3, 40, 50)], $boundary, $boundary)));
    }

    /** Other tabs can enlarge the visit without enlarging the common tab's proof. */
    public function testInactiveVisitNeedsAPositiveCommonIntervalOnOneConnection(): void
    {
        $matcher = new AnalyticsVisitNumberMatcher();
        $matcher->rememberConnection(41, new AnalyticsPresenceSegment(5, 0, 20), null);
        $visits = self::visits([self::tab(6, -10, 100), self::tab(5, 19, 30)]);
        self::assertSame([], iterator_to_array($visits[0]));
        self::assertSame([41], $matcher->match(...$visits));
        self::assertSame([null], $matcher->match(...self::visits([self::tab(6, -10, 100), self::tab(5, 20, 30)])));
        self::assertSame([null], $matcher->match(...self::visits([self::tab(6, 0, 20)])));
    }

    /** A sign-out before opening proves the guest without adding any event to the visit. */
    public function testSamePointKeepsOneNumberForTheSameGuest(): void
    {
        $matcher = new AnalyticsVisitNumberMatcher();
        $guest = AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Guest, null, null);
        $matcher->rememberConnection(41, new AnalyticsPresenceSegment(5, 0, 0), $guest);
        $signOut = AnalyticsVisitFact::boundary(1, -1, AnalyticsVisitEventKind::SignOut, 8, 9, null);
        $point = self::visits([self::tab(5, 0, 0)], $signOut)[0];
        self::assertSame(AnalyticsActionActorKind::Guest, $point->participant->kind);
        self::assertSame([], iterator_to_array($point));
        self::assertSame([41], $matcher->match($point));
        self::assertSame([null], $matcher->match(...self::visits([self::tab(5, 0, 0)])));
        self::assertSame([null, null], $matcher->match($point, $point));
        $matcher->rememberConnection(42, new AnalyticsPresenceSegment(5, 0, 0), $guest);
        self::assertSame([null], $matcher->match($point));
    }

    /** A point identifies neither a touching interval nor another participant at the same instant. */
    public function testPointRequiresTheSameInstantConnectionActorAndTakeoverTarget(): void
    {
        $matcher = new AnalyticsVisitNumberMatcher();
        $takeover = AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Takeover, 9, 11);
        $matcher->rememberConnection(41, new AnalyticsPresenceSegment(5, 0, 0), $takeover);
        $start = AnalyticsVisitFact::boundary(1, -10, AnalyticsVisitEventKind::TakeoverStart, 8, 9, 11);
        $point = self::visits([self::tab(5, 0, 0)], $start)[0];
        self::assertSame([41], $matcher->match($point));
        self::assertSame([null], $matcher->match(...self::visits([self::tab(5, 1, 1)], $start)));
        self::assertSame([null], $matcher->match(...self::visits([self::tab(6, 0, 0)], $start)));
        foreach ([[10, 11], [9, 12]] as [$actor, $target]) {
            $changed = AnalyticsVisitFact::boundary(1, -10, AnalyticsVisitEventKind::TakeoverStart, 8, $actor, $target);
            self::assertSame([null], $matcher->match(...self::visits([self::tab(5, 0, 0)], $changed)));
        }
        foreach ([[-1, 0], [0, 1], [-1, 1]] as [$open, $close]) {
            self::assertSame([null], $matcher->match(...self::visits([self::tab(5, $open, $close)], $start)));
            $interval = new AnalyticsVisitNumberMatcher();
            $interval->rememberConnection(42, new AnalyticsPresenceSegment(5, $open, $close), $takeover);
            self::assertSame([null], $interval->match($point));
        }
        $unknown = new AnalyticsVisitNumberMatcher();
        $unknown->rememberConnection(43, new AnalyticsPresenceSegment(5, 0, 0), null);
        $signOut = AnalyticsVisitFact::boundary(1, -1, AnalyticsVisitEventKind::SignOut, 8, 9, null);
        self::assertSame([null], $unknown->match(...self::visits([self::tab(5, 0, 0)], $signOut)));
        self::assertSame([null], $unknown->match(...self::visits([self::tab(5, 0, 0)])));
    }

    /** The longer tab stays in the first session while the point grows in the second. */
    public function testMovingAndExtendingAPointKeepsTheOtherTabsNumber(): void
    {
        $matcher = new AnalyticsVisitNumberMatcher();
        $guest = AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Guest, null, null);
        $matcher->rememberConnection(41, new AnalyticsPresenceSegment(1, 0, 0), $guest);
        $matcher->rememberConnection(41, new AnalyticsPresenceSegment(2, 0, 100), $guest);
        $signOut = AnalyticsVisitFact::boundary(1, -1, AnalyticsVisitEventKind::SignOut, 8, 9, null);
        $stayed = self::visits([self::tab(2, 0, 100)], $signOut)[0];
        $moved = self::visits([self::tab(1, 0, 10)], $signOut)[0];
        self::assertSame([41, null], $matcher->match($stayed, $moved));
        self::assertSame([null, 41], $matcher->match($moved, $stayed));
        $point = self::visits([self::tab(1, 0, 0)], $signOut)[0];
        self::assertSame([null, null], $matcher->match($stayed, $point));
        self::assertSame([41], $matcher->match(...self::visits([self::tab(1, 0, 0), self::tab(2, 0, 100)], $signOut)));
    }

    /** Catch a misplaced id, a reversed interval or a second contribution for one record and tab. */
    public function testPlanRequiresOneOrderedSegmentPerConnection(): void
    {
        foreach ([new AnalyticsPresenceSegment(0, 0, 1), new AnalyticsPresenceSegment(2, 1, 0), new AnalyticsPresenceSegment(1, 0, 1)] as $invalid) {
            $visit = new AnalyticsVisit(
                null, 0, 1, 1, 1, AnalyticsVisitEnd::CLOSED, AnalyticsVisitBoundary::FIRST, false, false, false, 0, 0,
                [new AnalyticsPresenceSegment(1, 0, 1), $invalid],
            );
            try {
                new AnalyticsVisitPlan($visit, null);
                self::fail('An invalid connection interval reached the publisher.');
            } catch (InvalidArgumentException $failure) {
                self::assertStringContainsString('one ordered interval', $failure->getMessage());
            }
        }
    }

    /** A sign-in inside one connection leaves two disjoint pieces, even with adjacent other tabs. */
    public function testIdentityCutOnTheSameConnectionDoesNotMergeNeighbors(): void
    {
        $matcher = new AnalyticsVisitNumberMatcher();
        $matcher->rememberConnection(12, new AnalyticsPresenceSegment(1, 10, 20), null);
        $matcher->rememberConnection(17, new AnalyticsPresenceSegment(1, 0, 10), null);
        $visits = self::visits(
            [self::tab(1, 0, 20), self::tab(2, 5, 10), self::tab(3, 10, 15)],
            AnalyticsVisitFact::boundary(1, 10, AnalyticsVisitEventKind::SignIn, 8, 9, null),
        );
        self::assertEquals([new AnalyticsPresenceSegment(1, 0, 10), new AnalyticsPresenceSegment(2, 5, 10)], $visits[0]->segments);
        self::assertEquals([new AnalyticsPresenceSegment(1, 10, 20), new AnalyticsPresenceSegment(3, 10, 15)], $visits[1]->segments);
        self::assertSame([17, 12], $matcher->match(...$visits));
        self::assertSame([null], $matcher->match(...self::visits([self::tab(1, 0, 20)])));
        $uncut = new AnalyticsVisitNumberMatcher();
        $uncut->rememberConnection(11, new AnalyticsPresenceSegment(1, 0, 20), null);
        self::assertSame([null, null], $uncut->match(...$visits));

        $guest = AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Guest, null, null);
        $withPoint = self::visits(
            [self::tab(1, 0, 20)],
            AnalyticsVisitFact::boundary(1, 0, AnalyticsVisitEventKind::SignIn, 8, 9, null),
            AnalyticsVisitFact::boundary(1, 10, AnalyticsVisitEventKind::SignOut, 8, 9, null),
            AnalyticsVisitFact::boundary(1, 10, AnalyticsVisitEventKind::SignIn, 8, 11, null),
            AnalyticsVisitFact::action(1, 10, 'attempt', 'enter', null, null, $guest, false, false, true),
        );
        $matcher->rememberConnection(18, new AnalyticsPresenceSegment(1, 10, 10), $guest);
        self::assertSame([17, 18, 12], $matcher->match(...$withPoint));
        $matcher->rememberEvent(17, AnalyticsVisitEventKind::Action, 'attempt', 0);
        self::assertSame([null, null, 12], $matcher->match(...$withPoint));
    }

    /** A late disconnect leaves a gap just beyond the reconnect window. */
    public function testSplitRetiresTheNumberOnBothSides(): void
    {
        $matcher = new AnalyticsVisitNumberMatcher();
        $matcher->rememberConnection(41, new AnalyticsPresenceSegment(1, 0, 70_000), null);
        $matcher->rememberConnection(41, new AnalyticsPresenceSegment(2, 0, 70_000), null);
        $visits = self::visits([self::tab(1, 0, 1000), self::tab(2, 61_001, 70_000)]);
        self::assertCount(2, $visits);
        self::assertSame([null, null], $matcher->match(...$visits));
    }

    /** A bridging tab joins the two returns, requiring another new number. */
    public function testMergeRetiresBothNumbers(): void
    {
        $matcher = new AnalyticsVisitNumberMatcher();
        $matcher->rememberConnection(42, new AnalyticsPresenceSegment(1, 0, 1000), null);
        $matcher->rememberConnection(43, new AnalyticsPresenceSegment(2, 61_001, 70_000), null);
        $visits = self::visits([self::tab(1, 0, 1000), self::tab(2, 61_001, 70_000), self::tab(3, 500, 61_000)]);
        self::assertCount(1, $visits);
        self::assertSame([1, 3, 2], array_column($visits[0]->segments, 'connectionId'));
        self::assertSame([null], $matcher->match(...$visits));
    }

    /** The first new visit touches two old visits and the second shares one of those. */
    public function testChainRetiresEveryAffectedNumberAndKeepsItsNeighbor(): void
    {
        $matcher = new AnalyticsVisitNumberMatcher();
        $matcher->rememberConnection(4, new AnalyticsPresenceSegment(1, 0, 10), null);
        $matcher->rememberConnection(5, new AnalyticsPresenceSegment(2, 0, 80_000), null);
        $matcher->rememberConnection(5, new AnalyticsPresenceSegment(3, 0, 80_000), null);
        $matcher->rememberConnection(6, new AnalyticsPresenceSegment(4, 150_000, 160_000), null);
        $visits = self::visits([self::tab(1, 0, 10), self::tab(2, 5, 15), self::tab(3, 70_000, 80_000), self::tab(4, 150_000, 160_000)]);
        self::assertCount(3, $visits);
        self::assertSame([null, null, 6], $matcher->match(...$visits));

        $disputed = self::visits([
            new AnalyticsWsConnectionEvidence(1, 0, 10, null, null, AnalyticsWsConnectionState::Unknown, true),
            self::tab(3, 70_000, 80_000),
        ]);
        self::assertNull($disputed[0]->actionCount);
        self::assertSame([], $matcher->match(...$disputed));
    }

    /** A stable point is enough for a guest. Repeated evidence, including a held copy, still gives one edge. */
    public function testHeldPointNeedsItsOriginalParticipantAndDoesNotMatchAnInterval(): void
    {
        $guest = AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Guest, null, null);
        $proof = new AnalyticsVisitHoldPlan(41, $guest, new AnalyticsPresenceSegment(1, 0, 0));
        $matcher = new AnalyticsVisitNumberMatcher();
        $matcher->rememberHold($proof);
        $matcher->rememberHold($proof);
        $signOut = AnalyticsVisitFact::boundary(1, -1, AnalyticsVisitEventKind::SignOut, 8, 9, null);
        $disputed = self::visits([
            new AnalyticsWsConnectionEvidence(1, 0, 0, null, null, AnalyticsWsConnectionState::Unknown, true),
            self::tab(2, 70_000, 80_000),
        ], $signOut);
        self::assertSame([], $matcher->match(...$disputed));
        self::assertEquals([$proof], iterator_to_array($matcher->holds(0)));
        self::assertSame([], iterator_to_array($matcher->holds(1)));
        self::assertSame([41], $matcher->match(...self::visits([self::tab(1, 0, 0)], $signOut)));
        self::assertSame([], iterator_to_array($matcher->holds(0)));
        self::assertSame([null], $matcher->match(...self::visits([self::tab(1, 0, 0)])));
        self::assertSame([null], $matcher->match(...self::visits([self::tab(1, 0, 10)], $signOut)));
    }

    /** A former point with a different participant cannot delay another tab's positive match. */
    public function testDisputedPointWithoutItsParticipantOnlyKeepsAnOtherwiseUnmatchedNumber(): void
    {
        $guest = AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Guest, null, null);
        $proof = new AnalyticsVisitHoldPlan(41, $guest, new AnalyticsPresenceSegment(1, 0, 0));
        $matcher = new AnalyticsVisitNumberMatcher();
        $matcher->rememberHold($proof);
        $disputed = self::visits([
            new AnalyticsWsConnectionEvidence(1, 0, 0, null, null, AnalyticsWsConnectionState::Unknown, true),
            self::tab(3, 90_000, 90_000),
        ]);
        self::assertNull($disputed[0]->participant);
        self::assertSame([], $matcher->match(...$disputed));
        self::assertEquals([$proof], iterator_to_array($matcher->holds(0)));

        $matcher->rememberConnection(41, new AnalyticsPresenceSegment(2, 5, 50), $guest);
        $tab = self::visits([self::tab(2, 5, 50)])[0];
        self::assertSame([0 => 41], $matcher->match($tab, ...$disputed));
        self::assertSame([], iterator_to_array($matcher->holds(1)));
    }

    /** A lost interval can delay reuse without proving another match or undoing a definite replacement. */
    public function testDisputedOpeningCanHoldButCannotClaimTheMovedTabsNumber(): void
    {
        $matcher = new AnalyticsVisitNumberMatcher();
        $lost = new AnalyticsVisitHoldPlan(41, null, new AnalyticsPresenceSegment(1, 0, 90_000));
        $moved = new AnalyticsVisitHoldPlan(41, null, new AnalyticsPresenceSegment(2, 5, 50));
        $matcher->rememberHold($lost);
        $matcher->rememberHold($moved);
        $matcher->rememberConnection(42, new AnalyticsPresenceSegment(4, 0, 10), null);
        $disputed = self::visits([
            new AnalyticsWsConnectionEvidence(1, 0, 0, null, null, AnalyticsWsConnectionState::Unknown, true),
            self::tab(3, 90_000, 90_000),
        ]);
        $tab = self::visits([self::tab(2, 5, 50)])[0];
        self::assertSame([], $matcher->match($tab, ...$disputed));
        self::assertEquals([$moved], iterator_to_array($matcher->holds(0)));
        self::assertEquals([$lost], iterator_to_array($matcher->holds(1)));
        self::assertSame([], iterator_to_array($matcher->holds(2)));
        $point = self::visits([self::tab(1, 0, 0)])[0];
        self::assertSame([null, 41], $matcher->match($point, $tab));

        $merged = self::visits([self::tab(2, 5, 50), self::tab(4, 0, 10)])[0];
        self::assertSame([0 => null], $matcher->match($merged, ...$disputed));
        self::assertSame([], iterator_to_array($matcher->holds(1)));
        $matcher->rememberConnection(41, new AnalyticsPresenceSegment(5, 10, 20), null);
        $other = self::visits([self::tab(5, 10, 20)])[0];
        self::assertSame([0 => null, 1 => null], $matcher->match($tab, $other, ...$disputed));
        self::assertSame([], iterator_to_array($matcher->holds(2)));
    }

    /** A third disputed contribution cannot resurrect a number already replaced by a definite split or merge. */
    public function testDefiniteReplacementRetiresTheNumberEvenWithAnUnsettledContribution(): void
    {
        $matcher = new AnalyticsVisitNumberMatcher();
        foreach ([1, 2, 3] as $id) {
            $matcher->rememberHold(new AnalyticsVisitHoldPlan(41, null, new AnalyticsPresenceSegment($id, 0, 10)));
        }
        $matcher->rememberConnection(42, new AnalyticsPresenceSegment(4, 0, 10), null);
        $unsettled = self::visits([
            new AnalyticsWsConnectionEvidence(1, 0, 10, null, null, AnalyticsWsConnectionState::Unknown, true),
            self::tab(5, 70_000, 80_000),
        ]);
        $first = self::visits([self::tab(2, 0, 10)])[0];
        $second = self::visits([self::tab(3, 0, 10)])[0];
        $merged = self::visits([self::tab(2, 0, 10), self::tab(4, 0, 10)])[0];
        self::assertSame([0 => null, 3 => null], $matcher->match($first, $unsettled[0], $unsettled[1], $second));
        self::assertSame([], iterator_to_array($matcher->holds(1)));
        self::assertSame([2 => null], $matcher->match($unsettled[0], $unsettled[1], $merged));
        self::assertSame([], iterator_to_array($matcher->holds(0)));
    }

    /**
     * @param list<AnalyticsWsConnectionEvidence> $tabs Whole session
     * @param AnalyticsVisitFact ...$facts Activity and identity evidence
     * @return list<AnalyticsVisit> Calculated visits
     */
    private static function visits(array $tabs, AnalyticsVisitFact ...$facts): array
    {
        return iterator_to_array((new AnalyticsVisitCalculator())->calculate(
            (new AnalyticsPresenceCalculator())->calculate(1, null, ...$tabs), ...$facts,
        ));
    }

    private static function tab(int $id, int $open, int $close): AnalyticsWsConnectionEvidence
    {
        return new AnalyticsWsConnectionEvidence($id, $open, $close, $close, null, AnalyticsWsConnectionState::Closed, false);
    }
}
