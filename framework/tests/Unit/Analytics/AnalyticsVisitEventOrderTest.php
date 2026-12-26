<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsPresenceCalculator;
use Hilos\Core\Analytics\AnalyticsVisitCalculator;
use Hilos\Core\Analytics\AnalyticsVisitEventKind;
use Hilos\Core\Analytics\AnalyticsVisitFact;
use Hilos\Core\Analytics\AnalyticsVisitParticipant;
use Hilos\Core\Analytics\AnalyticsVisitUnassignedFact;
use Hilos\Core\Analytics\AnalyticsVisitUnassignedReason;
use Hilos\Core\Analytics\AnalyticsWsConnectionEvidence;
use Hilos\Core\Analytics\AnalyticsWsConnectionState;
use PHPUnit\Framework\TestCase;

final class AnalyticsVisitEventOrderTest extends TestCase
{
    private const int BROWSER = 4;
    private const int SESSION = 12;
    private const int IVAN = 8;
    private const int MARIA = 9;
    private const int CHANGE = 100;

    public function testGuestAttemptsAndTheirOpeningPrecedeSignIn(): void
    {
        $guest = self::participant(AnalyticsActionActorKind::Guest);
        $ivan = self::participant(AnalyticsActionActorKind::Account, self::IVAN);
        $signIn = self::boundary(AnalyticsVisitEventKind::SignIn);
        $arrival = self::action('00', $ivan);
        $first = self::action('10', $guest, 'aa');
        $second = self::action('20', $guest);
        $opening = self::view('aa', 0);

        self::assertOrder(
            [[$guest, 0, self::CHANGE, 1, 2], [$ivan, self::CHANGE, 300, 0, 1]],
            [[$second, 0, 0], [$opening, 0, 1], [$first, 0, 2], [$signIn, 1, 3], [$arrival, 1, 4]],
            [],
            $signIn,
            $first,
            $opening,
            $arrival,
            $second,
        );
    }

    public function testExitAndSignInOrderTheActionsAcrossVisits(): void
    {
        $ivan = self::participant(AnalyticsActionActorKind::Account, self::IVAN);
        $maria = self::participant(AnalyticsActionActorKind::Account, self::MARIA);
        $initial = self::boundary(AnalyticsVisitEventKind::SignIn, ts: 0);
        $exit = self::boundary(AnalyticsVisitEventKind::SignOut);
        $signIn = self::boundary(AnalyticsVisitEventKind::SignIn, self::MARIA);
        $departing = self::action('ff', $ivan);
        $arriving = self::action('00', $maria);

        self::assertOrder(
            [[$ivan, 0, self::CHANGE, 0, 1], [$maria, self::CHANGE, 300, 0, 1]],
            [[$initial, 0, 0], [$departing, 0, 0], [$exit, 0, 1], [$signIn, 1, 2], [$arriving, 1, 3]],
            [],
            $signIn,
            $initial,
            $arriving,
            $departing,
            $exit,
        );
    }

    public function testProvenGuestAttemptBetweenExitAndSignInIsAVisitEvenAtTheSameMoment(): void
    {
        $ivan = self::participant(AnalyticsActionActorKind::Account, self::IVAN);
        $maria = self::participant(AnalyticsActionActorKind::Account, self::MARIA);
        $guest = self::participant(AnalyticsActionActorKind::Guest);
        $initial = self::boundary(AnalyticsVisitEventKind::SignIn, ts: 0);
        $exit = self::boundary(AnalyticsVisitEventKind::SignOut);
        $signIn = self::boundary(AnalyticsVisitEventKind::SignIn, self::MARIA);
        $attempt = self::action('00', $guest);
        self::assertOrder(
            [[$ivan, 0, self::CHANGE, 0, 0], [$guest, self::CHANGE, self::CHANGE, 0, 1], [$maria, self::CHANGE, 300, 0, 0]],
            [[$initial, 0, 0], [$exit, 0, 0], [$attempt, 1, 1], [$signIn, 2, 2]],
            [],
            $signIn,
            $initial,
            $attempt,
            $exit,
        );

        $attempt = self::action('00', $guest, 'aa');
        $opening = self::view('aa', 0);
        $update = self::view('aa', 1);
        $laterUpdate = self::view('aa', 2, ts: 150);
        self::assertOrder(
            [[$ivan, 0, self::CHANGE, 0, 0], [$guest, self::CHANGE, self::CHANGE, 1, 1], [$maria, self::CHANGE, 300, 1, 0]],
            [[$initial, 0, 0], [$exit, 0, 0], [$opening, 1, 1], [$attempt, 1, 2], [$signIn, 2, 3], [$laterUpdate, 2, 0]],
            [new AnalyticsVisitUnassignedFact($update, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT)],
            $signIn,
            $initial,
            $attempt,
            $exit,
            $opening,
            $update,
            $laterUpdate,
        );
    }

    public function testDirectTakeoverExitFollowsTheStopInTheSameVisit(): void
    {
        $admin = self::participant(AnalyticsActionActorKind::Account, self::IVAN);
        $takeover = self::participant(AnalyticsActionActorKind::Takeover, self::IVAN, self::MARIA);
        $guest = self::participant(AnalyticsActionActorKind::Guest);
        $start = self::boundary(AnalyticsVisitEventKind::TakeoverStart, target: self::MARIA, ts: 50);
        $stop = self::boundary(AnalyticsVisitEventKind::TakeoverStop, target: self::MARIA);
        $exit = self::boundary(AnalyticsVisitEventKind::SignOut, target: self::MARIA);
        $departing = self::action('ff', $takeover);
        $arriving = self::action('00', $guest);

        self::assertOrder(
            [[$admin, 0, 50, 0, 0], [$takeover, 50, self::CHANGE, 0, 1], [$guest, self::CHANGE, 300, 0, 1]],
            [[$start, 1, 0], [$departing, 1, 0], [$stop, 1, 1], [$exit, 1, 2], [$arriving, 2, 3]],
            [],
            $exit,
            $start,
            $arriving,
            $departing,
            $stop,
        );
    }

    public function testPhysicalSubscriptionsHaveNumericViewOrderAndIndependentActions(): void
    {
        $guest = self::participant(AnalyticsActionActorKind::Guest);
        $opening = self::view('aa', 0);
        $two = self::view('aa', 2);
        $ten = self::view('aa', 10);
        $otherOpening = self::view('bb', 0, AnalyticsVisitEventKind::PageOpen);
        $otherUpdate = self::view('bb', 1);
        $matched = self::action('01', $guest, 'aa');
        $first = self::action('10', $guest);
        $unmatched = self::action('2', $guest, 'bb', false);

        self::assertOrder(
            [[$guest, 0, 300, 5, 3]],
            [[$first, 0, 0], [$unmatched, 0, 1], [$otherOpening, 0, 2], [$opening, 0, 3],
                [$matched, 0, 4], [$two, 0, 5], [$ten, 0, 6], [$otherUpdate, 0, 7]],
            [],
            $ten,
            $otherUpdate,
            $two,
            $matched,
            $opening,
            $otherOpening,
            $unmatched,
            $first,
        );
    }

    public function testAmbiguousViewsAndConflictingBoundariesPreserveProvenMembership(): void
    {
        $guest = self::participant(AnalyticsActionActorKind::Guest);
        $ivan = self::participant(AnalyticsActionActorKind::Account, self::IVAN);
        $maria = self::participant(AnalyticsActionActorKind::Account, self::MARIA);
        $signIn = self::boundary(AnalyticsVisitEventKind::SignIn);
        $opening = self::view('aa', 0);
        $update = self::view('aa', 1);
        $unmatchedOpening = self::view('bb', 0);
        $departing = self::action('20', $guest, 'aa');
        $unmatched = self::action('10', $guest, 'bb', false);
        $arrival = self::action('00', $ivan);
        $conflict = self::boundary(AnalyticsVisitEventKind::SignOut, self::MARIA, ts: 200);
        $atConflict = self::action('30', $maria, ts: 200);

        self::assertOrder(
            [[$guest, 0, self::CHANGE, 1, 2], [null, self::CHANGE, 200, null, null], [$guest, 200, 300, 0, 0]],
            [[$unmatched, 0, 0], [$opening, 0, 1], [$departing, 0, 2], [$signIn, 1, 3], [$arrival, 1, 4]],
            [
                new AnalyticsVisitUnassignedFact($update, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
                new AnalyticsVisitUnassignedFact($unmatchedOpening, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
                new AnalyticsVisitUnassignedFact($atConflict, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
                new AnalyticsVisitUnassignedFact($conflict, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
            ],
            $unmatchedOpening,
            $arrival,
            $signIn,
            $atConflict,
            $departing,
            $unmatched,
            $conflict,
            $update,
            $opening,
        );
    }

    private static function assertOrder(array $parts, array $sequence, array $unassigned, AnalyticsVisitFact ...$facts): void
    {
        $presence = (new AnalyticsPresenceCalculator())->calculate(
            self::BROWSER,
            null,
            new AnalyticsWsConnectionEvidence(1, 0, 300, 300, null, AnalyticsWsConnectionState::Closed, false),
        );
        $calculator = new AnalyticsVisitCalculator();
        $result = $calculator->calculate($presence, ...$facts);
        $visits = [];
        $events = [];
        foreach ($result as $index => $visit) {
            $visits[] = [$visit->participant, $visit->startedTs, $visit->lastPresentTs, $visit->viewCount, $visit->actionCount];
            foreach ($visit as $event) {
                $events[] = [$event->fact, $index, $event->positionInMillisecond];
            }
        }
        usort($events, static fn (array $a, array $b): int => ($a[0]->ts <=> $b[0]->ts) ?: ($a[2] <=> $b[2]));
        self::assertEquals($parts, $visits);
        self::assertSame($sequence, $events);
        self::assertEquals($unassigned, iterator_to_array($result->unassignedFacts()));
        self::assertEquals($result, $calculator->calculate($presence, ...array_reverse($facts)));
        self::assertEquals($result, $calculator->calculate($presence, ...array_merge(array_slice($facts, 1), [$facts[0]])));
        self::assertEquals($result, $calculator->calculate($presence, ...$facts));
    }

    private static function boundary(
        AnalyticsVisitEventKind $kind,
        int $user = self::IVAN,
        ?int $target = null,
        int $ts = self::CHANGE,
    ): AnalyticsVisitFact {
        return AnalyticsVisitFact::boundary(self::BROWSER, $ts, $kind, self::SESSION, $user, $target);
    }

    private static function view(
        string $page,
        int $number,
        AnalyticsVisitEventKind $kind = AnalyticsVisitEventKind::PageUpdate,
        int $ts = self::CHANGE,
    ): AnalyticsVisitFact {
        return AnalyticsVisitFact::view(self::BROWSER, $ts, $kind, $page, $number, 'cc', 'settings', true);
    }

    private static function action(
        string $key,
        AnalyticsVisitParticipant $actor,
        ?string $page = null,
        bool $matched = true,
        int $ts = self::CHANGE,
    ): AnalyticsVisitFact {
        $hasPage = $page !== null && $matched;

        return AnalyticsVisitFact::action(self::BROWSER, $ts, $key, 'save', $page, $hasPage ? 'settings' : null, $actor, false, $hasPage, true);
    }

    private static function participant(AnalyticsActionActorKind $kind, ?int $user = null, ?int $target = null): AnalyticsVisitParticipant
    {
        return AnalyticsVisitParticipant::tryCreate($kind, $user, $target);
    }
}
