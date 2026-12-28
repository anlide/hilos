<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsPresenceCalculator;
use Hilos\Core\Analytics\AnalyticsPresenceSegment;
use Hilos\Core\Analytics\AnalyticsPresenceTimeline;
use Hilos\Core\Analytics\AnalyticsVisit;
use Hilos\Core\Analytics\AnalyticsVisitBoundary;
use Hilos\Core\Analytics\AnalyticsVisitCalculator;
use Hilos\Core\Analytics\AnalyticsVisitEnd;
use Hilos\Core\Analytics\AnalyticsVisitEvent;
use Hilos\Core\Analytics\AnalyticsVisitEventKind;
use Hilos\Core\Analytics\AnalyticsVisitFact;
use Hilos\Core\Analytics\AnalyticsVisitParticipant;
use Hilos\Core\Analytics\AnalyticsVisitUnassignedFact;
use Hilos\Core\Analytics\AnalyticsVisitUnassignedReason;
use Hilos\Core\Analytics\AnalyticsWsConnectionEvidence;
use Hilos\Core\Analytics\AnalyticsWsConnectionState;
use Hilos\Core\Exception\InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnalyticsVisitCalculatorTest extends TestCase
{
    private const int BROWSER = 4;
    private const int SESSION = 12;
    private const int ADMIN = 8;
    private const int OTHER = 9;

    public function testNoProvenOpeningLeavesNoVisit(): void
    {
        $login = self::boundary(20, AnalyticsVisitEventKind::SignIn);
        $view = self::view(25, false);
        self::assertCalculation(
            self::presence(null, new AnalyticsWsConnectionEvidence(1, null, null, 30, null, AnalyticsWsConnectionState::Unknown, true)),
            [],
            [
                new AnalyticsVisitUnassignedFact($login, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE),
                new AnalyticsVisitUnassignedFact($view, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE),
            ],
            $login,
            $view,
        );
        self::assertCalculation(self::presence(0), [], []);
    }

    public function testForeignFactIsRejectedEvenOnEmptyPresence(): void
    {
        $foreign = AnalyticsVisitFact::boundary(
            self::BROWSER + 1,
            0,
            AnalyticsVisitEventKind::SignIn,
            self::SESSION,
            self::ADMIN,
            null,
        );
        $this->expectException(InvalidArgumentException::class);
        (new AnalyticsVisitCalculator())->calculate(self::presence(null), self::boundary(-1, AnalyticsVisitEventKind::SignIn), $foreign);
    }

    public function testSharedBrowserHasFourVisitsWithAttemptsOnTheProvenSide(): void
    {
        $failedLogin = self::action(60_000, self::guest(), name: 'signIn');
        $successfulLogin = self::action(300_000, self::guest(), name: 'signIn');
        $login = self::boundary(300_000, AnalyticsVisitEventKind::SignIn);
        $exitAction = self::action(600_000, self::account(), name: 'signOut');
        $exit = self::boundary(600_000, AnalyticsVisitEventKind::SignOut);
        $guestAction = self::action(610_000, self::guest());
        $otherLogin = self::boundary(660_000, AnalyticsVisitEventKind::SignIn, self::OTHER);

        self::assertCalculation(
            self::presence(null, self::closed(1, 0, 1_200_000)),
            [
                self::visit(self::guest(), 0, 300_000, AnalyticsVisitEnd::IDENTITY_CHANGE,
                    facts: [$failedLogin, $successfulLogin], actions: 2),
                self::visit(self::account(), 300_000, 600_000, AnalyticsVisitEnd::IDENTITY_CHANGE,
                    facts: [$login, $exitAction, $exit], actions: 1),
                self::visit(self::guest(), 600_000, 660_000, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$guestAction], actions: 1),
                self::visit(self::account(self::OTHER), 660_000, 1_200_000, AnalyticsVisitEnd::PROVISIONAL, facts: [$otherLogin]),
            ],
            [],
            $failedLogin,
            $successfulLogin,
            $login,
            $exitAction,
            $exit,
            $guestAction,
            $otherLogin,
        );
    }

    public function testTakeoverReturnsToTheAdministrator(): void
    {
        $start = self::boundary(1000, AnalyticsVisitEventKind::TakeoverStart, target: self::OTHER);
        $stop = self::boundary(2000, AnalyticsVisitEventKind::TakeoverStop, target: self::OTHER);
        self::assertCalculation(
            self::presence(null, self::closed(1, 0, 3000)),
            [
                self::visit(self::account(), 0, 1000, AnalyticsVisitEnd::IDENTITY_CHANGE),
                self::visit(self::takeover(), 1000, 2000, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$start, $stop]),
                self::visit(self::account(), 2000, 3000, AnalyticsVisitEnd::PROVISIONAL),
            ],
            [],
            $stop,
            $start,
        );
    }

    public function testDirectTakeoverSignOutConsumesBothBoundariesWithoutAnAccountTail(): void
    {
        $start = self::boundary(1000, AnalyticsVisitEventKind::TakeoverStart, target: self::OTHER);
        $stop = self::boundary(2000, AnalyticsVisitEventKind::TakeoverStop, target: self::OTHER);
        foreach ([2000, 2001] as $signOutTs) {
            $exit = self::boundary($signOutTs, AnalyticsVisitEventKind::SignOut, target: self::OTHER);
            self::assertCalculation(
                self::presence(null, self::closed(1, 0, 2000)),
                [
                    self::visit(self::account(), 0, 1000, AnalyticsVisitEnd::IDENTITY_CHANGE),
                    self::visit(self::takeover(), 1000, 2000, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$start, $stop, $exit]),
                ],
                [],
                $exit,
                $start,
                $stop,
            );
        }

        $exit = self::boundary(2001, AnalyticsVisitEventKind::SignOut, target: self::OTHER);
        self::assertCalculation(
            self::presence(null, self::closed(1, 0, 3000)),
            [
                self::visit(self::account(), 0, 1000, AnalyticsVisitEnd::IDENTITY_CHANGE),
                self::visit(self::takeover(), 1000, 2000, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$start, $stop, $exit]),
                self::visit(self::guest(), 2000, 3000, AnalyticsVisitEnd::PROVISIONAL),
            ],
            [],
            $start,
            $stop,
            $exit,
        );

        $wrongSession = self::boundary(2001, AnalyticsVisitEventKind::SignOut, target: self::OTHER, sessionId: self::SESSION + 1);
        self::assertCalculation(
            self::presence(null, self::closed(1, 0, 2000)),
            [
                self::visit(self::account(), 0, 1000, AnalyticsVisitEnd::IDENTITY_CHANGE),
                self::visit(self::takeover(), 1000, 2000, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$start, $stop]),
            ],
            [new AnalyticsVisitUnassignedFact($wrongSession, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT)],
            $start,
            $stop,
            $wrongSession,
        );

        $arrival = self::boundary(2001, AnalyticsVisitEventKind::SignIn, self::OTHER, sessionId: self::SESSION + 1);
        $interruptedExit = self::boundary(2002, AnalyticsVisitEventKind::SignOut, target: self::OTHER);
        self::assertCalculation(
            self::presence(null, self::closed(1, 0, 3000)),
            [
                self::visit(self::account(), 0, 1000, AnalyticsVisitEnd::IDENTITY_CHANGE),
                self::visit(self::takeover(), 1000, 2000, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$start, $stop]),
                self::visit(self::account(), 2000, 2001, AnalyticsVisitEnd::IDENTITY_CHANGE),
                self::visit(null, 2001, 3000, AnalyticsVisitEnd::PROVISIONAL, participantUndecided: true, facts: [$arrival]),
            ],
            [new AnalyticsVisitUnassignedFact($interruptedExit, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT)],
            $interruptedExit,
            $start,
            $arrival,
            $stop,
        );
    }

    public function testDirectSignOutConfirmsTheReturningContextAtItsSourceMoment(): void
    {
        $start = self::boundary(1000, AnalyticsVisitEventKind::TakeoverStart, target: self::OTHER);
        $out = self::boundary(2001, AnalyticsVisitEventKind::SignOut, target: self::OTHER);
        $first = self::closed(1, 0, 2000);
        foreach ([
            [2000, 22_000, []],
            [2000, 2001, []],
            [1900, 2001, [self::visit(self::guest(), 1900, 2000, AnalyticsVisitEnd::CLOSED)]],
        ] as [$stopTs, $opening, $guestVisits]) {
            $stop = self::boundary($stopTs, AnalyticsVisitEventKind::TakeoverStop, target: self::OTHER);
            $login = self::boundary($opening, AnalyticsVisitEventKind::SignIn);
            $attempt = self::action($opening, self::account(), key: 'a1');
            self::assertCalculation(
                self::presence(null, $first, self::closed(2, $opening, 30_000)),
                [
                    self::visit(self::account(), 0, 1000, AnalyticsVisitEnd::IDENTITY_CHANGE),
                    self::visit(self::takeover(), 1000, $stopTs, AnalyticsVisitEnd::IDENTITY_CHANGE,
                        facts: [$start, $stop, $out],
                        sourceKeys: ['1000:takeover_start:12:8:9', $stopTs . ':takeover_stop:12:8:9', '2001:sign_out:12:8:9']),
                    ...$guestVisits,
                    self::visit(self::account(), $opening, 30_000, AnalyticsVisitEnd::PROVISIONAL,
                        facts: [$login, $attempt], actions: 1, sourceKeys: [$opening . ':sign_in:12:8:', 'a1']),
                ],
                [],
                $start,
                $stop,
                $out,
                $login,
                $attempt,
            );
        }
    }

    public function testDirectSignOutCanConfirmAfterAnotherProvenOpeningWithoutCuttingIt(): void
    {
        $start = self::boundary(1000, AnalyticsVisitEventKind::TakeoverStart, target: self::OTHER);
        $stop = self::boundary(2000, AnalyticsVisitEventKind::TakeoverStop, target: self::OTHER);
        $out = self::boundary(2002, AnalyticsVisitEventKind::SignOut, target: self::OTHER);
        $guest = self::action(2001, self::guest(), key: 'a1');
        $login = self::boundary(22_000, AnalyticsVisitEventKind::SignIn);
        $attempt = self::action(22_000, self::account(), key: 'a2');
        $first = self::closed(1, 0, 2000);
        self::assertCalculation(
            self::presence(null, $first, self::closed(2, 2001, 2001), self::closed(3, 22_000, 30_000)),
            [
                self::visit(self::account(), 0, 1000, AnalyticsVisitEnd::IDENTITY_CHANGE),
                self::visit(self::takeover(), 1000, 2000, AnalyticsVisitEnd::IDENTITY_CHANGE,
                    facts: [$start, $stop, $out],
                    sourceKeys: ['1000:takeover_start:12:8:9', '2000:takeover_stop:12:8:9', '2002:sign_out:12:8:9']),
                self::visit(self::guest(), 2001, 2001, AnalyticsVisitEnd::CLOSED, facts: [$guest], actions: 1, sourceKeys: ['a1']),
                self::visit(self::account(), 22_000, 30_000, AnalyticsVisitEnd::PROVISIONAL,
                    facts: [$login, $attempt], actions: 1, sourceKeys: ['22000:sign_in:12:8:', 'a2']),
            ],
            [],
            $start,
            $stop,
            $guest,
            $out,
            $login,
            $attempt,
        );

        // The guest already had presence after the cut. Before the later sign-out,
        // the returning opening can establish a different participant.
        $earlierStop = self::boundary(1900, AnalyticsVisitEventKind::TakeoverStop, target: self::OTHER);
        $maria = self::action(2001, self::account(self::OTHER), key: 'a1');
        $following = self::action(2002, self::account(self::OTHER), key: 'a2');
        self::assertCalculation(
            self::presence(null, $first, self::closed(2, 2001, 3000)),
            [
                self::visit(self::account(), 0, 1000, AnalyticsVisitEnd::IDENTITY_CHANGE),
                self::visit(self::takeover(), 1000, 1900, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$start, $earlierStop, $out]),
                self::visit(self::guest(), 1900, 2000, AnalyticsVisitEnd::CLOSED),
                self::visit(self::account(self::OTHER), 2001, 3000, AnalyticsVisitEnd::PROVISIONAL,
                    facts: [$maria, $following], actions: 2, sourceKeys: ['a1', 'a2']),
            ],
            [],
            $start,
            $earlierStop,
            $maria,
            $out,
            $following,
        );
    }

    public function testTheFirstBoundaryInTheGapUsesTheLaterSourceEvidence(): void
    {
        $start = self::boundary(1000, AnalyticsVisitEventKind::TakeoverStart, target: self::OTHER);
        $stop = self::boundary(1900, AnalyticsVisitEventKind::TakeoverStop, target: self::OTHER);
        $out = self::boundary(2002, AnalyticsVisitEventKind::SignOut, target: self::OTHER);
        $maria = self::action(2001, self::account(self::OTHER), key: 'a1');
        $following = self::action(2003, self::account(self::OTHER), key: 'a2');
        $restart = self::boundary(3100, AnalyticsVisitEventKind::TakeoverStart, self::OTHER, self::ADMIN);
        $view = self::view(4001, true);
        $presence = self::presence(null, self::closed(1, 0, 2000), self::closed(2, 2001, 3000), self::closed(3, 4000, 5000));
        $initialVisits = [
            self::visit(self::account(), 0, 1000, AnalyticsVisitEnd::IDENTITY_CHANGE),
            self::visit(self::takeover(), 1000, 1900, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$start, $stop, $out],
                sourceKeys: ['1000:takeover_start:12:8:9', '1900:takeover_stop:12:8:9', '2002:sign_out:12:8:9']),
            self::visit(self::guest(), 1900, 2000, AnalyticsVisitEnd::CLOSED),
        ];

        $atSignOut = self::action(2002, self::account(self::OTHER), key: 'a1');
        foreach ([$maria, $atSignOut] as $attempt) {
            self::assertCalculation(
                $presence,
                [
                    ...$initialVisits,
                    self::visit(self::account(self::OTHER), 2001, 3000, AnalyticsVisitEnd::PROVISIONAL,
                        undecidedAfter: true, facts: [$attempt], sourceKeys: ['a1']),
                    self::visit(null, 4000, 5000, AnalyticsVisitEnd::PROVISIONAL, undecidedBefore: true, facts: [$view]),
                ],
                [new AnalyticsVisitUnassignedFact($restart, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT)],
                $start,
                $stop,
                $attempt,
                $out,
                $restart,
                $view,
            );
        }

        self::assertCalculation(
            $presence,
            [
                ...$initialVisits,
                self::visit(self::account(self::OTHER), 2001, 3000, AnalyticsVisitEnd::CLOSED, facts: [$maria, $following], actions: 2),
                self::visit(AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Takeover, self::OTHER, self::ADMIN),
                    4000, 5000, AnalyticsVisitEnd::PROVISIONAL, facts: [$view], views: 1),
            ],
            [new AnalyticsVisitUnassignedFact($restart, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE)],
            $start,
            $stop,
            $maria,
            $out,
            $following,
            $restart,
            $view,
        );
    }

    public function testLateSignOutConfirmationLeavesIndependentBoundariesInControl(): void
    {
        $start = self::boundary(1000, AnalyticsVisitEventKind::TakeoverStart, target: self::OTHER);
        $stop = self::boundary(1900, AnalyticsVisitEventKind::TakeoverStop, target: self::OTHER);
        $out = self::boundary(2001, AnalyticsVisitEventKind::SignOut, target: self::OTHER);
        $loginInGap = self::boundary(2001, AnalyticsVisitEventKind::SignIn, self::OTHER);
        $login = self::boundary(22_000, AnalyticsVisitEventKind::SignIn);
        $attempt = self::action(22_000, self::account(), key: 'a1');
        $maria = self::action(22_000, self::account(self::OTHER), key: 'a2');
        $presence = self::presence(null, self::closed(1, 0, 2000), self::closed(2, 22_000, 30_000));

        self::assertCalculation(
            $presence,
            [
                self::visit(self::account(), 0, 1000, AnalyticsVisitEnd::IDENTITY_CHANGE),
                self::visit(self::takeover(), 1000, 1900, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$start, $stop, $out]),
                self::visit(self::guest(), 1900, 2000, AnalyticsVisitEnd::CLOSED),
                self::visit(self::account(self::OTHER), 22_000, 22_000, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$maria], actions: 1),
                self::visit(self::account(), 22_000, 30_000, AnalyticsVisitEnd::PROVISIONAL, facts: [$login, $attempt], actions: 1),
            ],
            [new AnalyticsVisitUnassignedFact($loginInGap, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE)],
            $start,
            $stop,
            $out,
            $loginInGap,
            $login,
            $attempt,
            $maria,
        );

        $initialLogin = self::boundary(0, AnalyticsVisitEventKind::SignIn);
        self::assertCalculation(
            $presence,
            [
                self::visit(null, 0, 2000, AnalyticsVisitEnd::CLOSED, participantUndecided: true, facts: [$initialLogin]),
                self::visit(self::account(), 22_000, 30_000, AnalyticsVisitEnd::PROVISIONAL, facts: [$login]),
            ],
            [
                new AnalyticsVisitUnassignedFact($stop, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
                new AnalyticsVisitUnassignedFact($out, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
                new AnalyticsVisitUnassignedFact($attempt, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
            ],
            $initialLogin,
            $stop,
            $out,
            $login,
            $attempt,
        );
    }

    /**
     * @param list<AnalyticsVisitFact> $earlierFacts Evidence assigned before the unresolved stop
     * @param list<string> $earlierKeys Source keys of the preserved events
     */
    #[DataProvider('participantEvidenceBeforeUnresolvedStop')]
    public function testUnresolvedStopDoesNotDisputeAnIndependentTakeoverInTheGap(array $earlierFacts, array $earlierKeys): void
    {
        $stop = self::boundary(1900, AnalyticsVisitEventKind::TakeoverStop, target: self::OTHER);
        $out = self::boundary(2001, AnalyticsVisitEventKind::SignOut, target: self::OTHER);
        $start = self::boundary(3100, AnalyticsVisitEventKind::TakeoverStart, self::OTHER, self::ADMIN);
        $view = self::view(4001, true);
        $unassigned = [
            new AnalyticsVisitUnassignedFact($stop, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
            new AnalyticsVisitUnassignedFact($out, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
            new AnalyticsVisitUnassignedFact($start, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE),
        ];
        self::assertSame(
            ['1900:takeover_stop:12:8:9', '2001:sign_out:12:8:9', '3100:takeover_start:12:9:8'],
            array_column($unassigned, 'sourceKey'),
        );
        self::assertCalculation(
            self::presence(null, self::closed(1, 0, 2000), self::closed(2, 4000, 5000)),
            [
                self::visit(null, 0, 2000, AnalyticsVisitEnd::CLOSED,
                    participantUndecided: true, facts: $earlierFacts, sourceKeys: $earlierKeys),
                self::visit(AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Takeover, self::OTHER, self::ADMIN),
                    4000, 5000, AnalyticsVisitEnd::PROVISIONAL, facts: [$view], views: 1, sourceKeys: ['aa:0']),
            ],
            $unassigned,
            ...[...$earlierFacts, $stop, $out, $start, $view],
        );
    }

    /** @return iterable<string, array{list<AnalyticsVisitFact>, list<string>}> Earlier evidence and its source keys */
    public static function participantEvidenceBeforeUnresolvedStop(): iterable
    {
        $login = self::boundary(0, AnalyticsVisitEventKind::SignIn);
        $attempt = self::action(100, self::account(), key: 'a1');

        yield 'only a sign-in' => [[$login], ['0:sign_in:12:8:']];
        yield 'a sign-in and a compatible attempt' => [[$login, $attempt], ['0:sign_in:12:8:', 'a1']];
        yield 'only local evidence from an attempt' => [[$attempt], ['a1']];
    }

    public function testDepartureAtTheExactEdgeConfirmsTheArrivingContext(): void
    {
        $initialLogin = self::boundary(0, AnalyticsVisitEventKind::SignIn);
        $logout = self::boundary(2000, AnalyticsVisitEventKind::SignOut);
        $start = self::boundary(1000, AnalyticsVisitEventKind::TakeoverStart, target: self::OTHER);
        $stop = self::boundary(2000, AnalyticsVisitEventKind::TakeoverStop, target: self::OTHER);
        $out = self::boundary(2000, AnalyticsVisitEventKind::SignOut, target: self::OTHER);
        $presence = self::presence(null, self::closed(1, 0, 2000), self::closed(2, 22_000, 30_000));
        $administrator = self::visit(self::account(), 0, 1000, AnalyticsVisitEnd::IDENTITY_CHANGE);
        foreach ([
            [
                [$initialLogin, $logout],
                [self::visit(self::account(), 0, 2000, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$initialLogin, $logout],
                    sourceKeys: ['0:sign_in:12:8:', '2000:sign_out:12:8:'])],
                self::ADMIN,
            ],
            [
                [$start, $stop, $out],
                [$administrator, self::visit(self::takeover(), 1000, 2000, AnalyticsVisitEnd::IDENTITY_CHANGE,
                    facts: [$start, $stop, $out],
                    sourceKeys: ['1000:takeover_start:12:8:9', '2000:takeover_stop:12:8:9', '2000:sign_out:12:8:9'])],
                self::ADMIN,
            ],
            [
                [$start, $stop],
                [$administrator, self::visit(self::takeover(), 1000, 2000, AnalyticsVisitEnd::IDENTITY_CHANGE,
                    facts: [$start, $stop], sourceKeys: ['1000:takeover_start:12:8:9', '2000:takeover_stop:12:8:9'])],
                self::OTHER,
            ],
        ] as [$boundaries, $visits, $userId]) {
            $login = self::boundary(22_000, AnalyticsVisitEventKind::SignIn, $userId);
            $attempt = self::action(22_000, self::account($userId), key: 'a1');
            self::assertCalculation(
                $presence,
                [...$visits, self::visit(self::account($userId), 22_000, 30_000, AnalyticsVisitEnd::PROVISIONAL,
                    facts: [$login, $attempt], actions: 1, sourceKeys: ['22000:sign_in:12:' . $userId . ':', 'a1'])],
                [],
                ...[...$boundaries, $login, $attempt],
            );
        }
    }

    public function testLocalActivityCanEstablishTheParticipantAfterReturning(): void
    {
        $login = self::boundary(0, AnalyticsVisitEventKind::SignIn);
        $logout = self::boundary(200, AnalyticsVisitEventKind::SignOut);
        $guest = self::action(500, self::guest());
        $maria = self::action(21_000, self::account(self::OTHER), key: 'a1');
        $presence = self::presence(null, self::closed(1, 0, 1000), self::closed(2, 21_000, 30_000));
        $ivanVisit = self::visit(self::account(), 0, 200, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$login, $logout]);
        $guestVisit = self::visit(self::guest(), 200, 1000, AnalyticsVisitEnd::CLOSED, facts: [$guest], actions: 1);

        self::assertCalculation(
            $presence,
            [
                $ivanVisit,
                $guestVisit,
                self::visit(self::account(self::OTHER), 21_000, 30_000, AnalyticsVisitEnd::PROVISIONAL,
                    facts: [$maria], actions: 1, sourceKeys: ['a1']),
            ],
            [],
            $login,
            $logout,
            $guest,
            $maria,
        );

        $guestAtReturn = self::action(21_000, self::guest(), key: 'a2');
        $unknown = self::action(21_001, null, key: 'a3');
        self::assertCalculation(
            $presence,
            [
                $ivanVisit,
                self::visit(self::guest(), 200, 1000, AnalyticsVisitEnd::PROVISIONAL, undecidedAfter: true, facts: [$guest]),
                self::visit(null, 21_000, 30_000, AnalyticsVisitEnd::PROVISIONAL, undecidedBefore: true, participantUndecided: true),
            ],
            [
                new AnalyticsVisitUnassignedFact($maria, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
                new AnalyticsVisitUnassignedFact($guestAtReturn, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
                new AnalyticsVisitUnassignedFact($unknown, AnalyticsVisitUnassignedReason::UNKNOWN_ACTOR),
            ],
            $login,
            $logout,
            $guest,
            $maria,
            $guestAtReturn,
            $unknown,
        );

        $return = self::boundary(22_000, AnalyticsVisitEventKind::SignIn);
        $beforeReturn = self::action(22_000, self::account(self::OTHER), key: 'a2');
        $atReturn = self::action(22_000, self::account(), key: 'a3');
        self::assertCalculation(
            $presence,
            [
                $ivanVisit,
                $guestVisit,
                self::visit(self::account(self::OTHER), 21_000, 22_000, AnalyticsVisitEnd::IDENTITY_CHANGE,
                    facts: [$maria, $beforeReturn], actions: 2, sourceKeys: ['a1', 'a2']),
                self::visit(self::account(), 22_000, 30_000, AnalyticsVisitEnd::PROVISIONAL,
                    facts: [$return, $atReturn], actions: 1, sourceKeys: ['22000:sign_in:12:8:', 'a3']),
            ],
            [],
            $login,
            $logout,
            $guest,
            $maria,
            $beforeReturn,
            $return,
            $atReturn,
        );

        self::assertCalculation(
            $presence,
            [$ivanVisit, self::visit(self::guest(), 200, 30_000, AnalyticsVisitEnd::PROVISIONAL, facts: [$guest], actions: 1)],
            [new AnalyticsVisitUnassignedFact($unknown, AnalyticsVisitUnassignedReason::UNKNOWN_ACTOR)],
            $login,
            $logout,
            $guest,
            $unknown,
        );
    }

    public function testTheFirstBoundaryInTheGapUsesTheParticipantProvenOnTheLastConnection(): void
    {
        $login = self::boundary(0, AnalyticsVisitEventKind::SignIn);
        $logout = self::boundary(200, AnalyticsVisitEventKind::SignOut);
        $guest = self::action(500, self::guest());
        $maria = self::action(21_000, self::account(self::OTHER), key: 'a1');
        $start = self::boundary(31_000, AnalyticsVisitEventKind::TakeoverStart, self::OTHER, self::ADMIN);
        $view = self::view(40_001, true);
        $presence = self::presence(null, self::closed(1, 0, 1000), self::closed(2, 21_000, 30_000), self::closed(3, 40_000, 41_000));
        $initialVisits = [
            self::visit(self::account(), 0, 200, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$login, $logout]),
            self::visit(self::guest(), 200, 1000, AnalyticsVisitEnd::CLOSED, facts: [$guest], actions: 1),
            self::visit(self::account(self::OTHER), 21_000, 30_000, AnalyticsVisitEnd::CLOSED, facts: [$maria], actions: 1),
        ];

        self::assertCalculation(
            $presence,
            [
                ...$initialVisits,
                self::visit(AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Takeover, self::OTHER, self::ADMIN),
                    40_000, 41_000, AnalyticsVisitEnd::PROVISIONAL, facts: [$view], views: 1),
            ],
            [new AnalyticsVisitUnassignedFact($start, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE)],
            $login,
            $logout,
            $guest,
            $maria,
            $start,
            $view,
        );

        $stop = self::boundary(32_000, AnalyticsVisitEventKind::TakeoverStop, self::OTHER, self::ADMIN);
        self::assertCalculation(
            $presence,
            [
                ...$initialVisits,
                self::visit(self::account(self::OTHER), 40_000, 41_000, AnalyticsVisitEnd::PROVISIONAL, facts: [$view], views: 1),
            ],
            [
                new AnalyticsVisitUnassignedFact($start, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE),
                new AnalyticsVisitUnassignedFact($stop, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE),
            ],
            $login,
            $logout,
            $guest,
            $maria,
            $start,
            $stop,
            $view,
        );
    }

    public function testDisputedLocalParticipantsLeaveTheGapTakeoverUnresolved(): void
    {
        $login = self::boundary(0, AnalyticsVisitEventKind::SignIn);
        $logout = self::boundary(200, AnalyticsVisitEventKind::SignOut);
        $guest = self::action(500, self::guest());
        $maria = self::action(21_000, self::account(self::OTHER), key: 'a1');
        $ivan = self::action(21_001, self::account(), key: 'a2');
        $start = self::boundary(31_000, AnalyticsVisitEventKind::TakeoverStart, self::OTHER, self::ADMIN);
        $view = self::view(40_001, true);
        $presence = self::presence(null, self::closed(1, 0, 1000), self::closed(2, 21_000, 30_000), self::closed(3, 40_000, 41_000));
        $initialVisits = [
            self::visit(self::account(), 0, 200, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$login, $logout]),
            self::visit(self::guest(), 200, 1000, AnalyticsVisitEnd::PROVISIONAL, undecidedAfter: true, facts: [$guest]),
        ];
        $unassigned = [
            new AnalyticsVisitUnassignedFact($maria, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
            new AnalyticsVisitUnassignedFact($ivan, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
            new AnalyticsVisitUnassignedFact($start, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
        ];

        self::assertCalculation(
            $presence,
            [
                ...$initialVisits,
                self::visit(null, 21_000, 30_000, AnalyticsVisitEnd::PROVISIONAL,
                    undecidedAfter: true, undecidedBefore: true, participantUndecided: true),
                self::visit(null, 40_000, 41_000, AnalyticsVisitEnd::PROVISIONAL, undecidedBefore: true, facts: [$view]),
            ],
            $unassigned,
            $login,
            $logout,
            $guest,
            $maria,
            $ivan,
            $start,
            $view,
        );

        $restart = self::boundary(32_000, AnalyticsVisitEventKind::TakeoverStart, self::OTHER, self::ADMIN);
        self::assertCalculation(
            $presence,
            [
                ...$initialVisits,
                self::visit(null, 21_000, 30_000, AnalyticsVisitEnd::CLOSED, undecidedBefore: true, participantUndecided: true),
                self::visit(AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Takeover, self::OTHER, self::ADMIN),
                    40_000, 41_000, AnalyticsVisitEnd::PROVISIONAL, facts: [$view], views: 1, sourceKeys: ['aa:0']),
            ],
            [...$unassigned, new AnalyticsVisitUnassignedFact($restart, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE)],
            $login,
            $logout,
            $guest,
            $maria,
            $ivan,
            $start,
            $restart,
            $view,
        );
    }

    public function testLocalTakeoverCanEstablishTheParticipantAfterReturning(): void
    {
        $login = self::boundary(0, AnalyticsVisitEventKind::SignIn);
        $logout = self::boundary(200, AnalyticsVisitEventKind::SignOut);
        $guest = self::action(500, self::guest());
        $start = self::boundary(21_000, AnalyticsVisitEventKind::TakeoverStart, target: self::OTHER);
        $attempt = self::action(21_000, self::takeover(), key: 'a1');
        $following = self::action(21_001, self::takeover(), key: 'a2');

        self::assertCalculation(
            self::presence(null, self::closed(1, 0, 1000), self::closed(2, 21_000, 30_000)),
            [
                self::visit(self::account(), 0, 200, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$login, $logout]),
                self::visit(self::guest(), 200, 1000, AnalyticsVisitEnd::CLOSED, facts: [$guest], actions: 1),
                self::visit(self::takeover(), 21_000, 30_000, AnalyticsVisitEnd::PROVISIONAL,
                    facts: [$start, $attempt, $following], actions: 2, sourceKeys: ['21000:takeover_start:12:8:9', 'a1', 'a2']),
            ],
            [],
            $login,
            $logout,
            $guest,
            $start,
            $attempt,
            $following,
        );
    }

    public function testIdentityChangesBetweenOpeningsCutAtThePresenceEdges(): void
    {
        $login = self::boundary(-1, AnalyticsVisitEventKind::SignIn);
        $newLogin = self::boundary(10_000, AnalyticsVisitEventKind::SignIn, self::OTHER);
        $back = self::boundary(15_000, AnalyticsVisitEventKind::SignIn);
        $presence = self::presence(null, self::closed(1, 0, 1000), self::closed(2, 21_000, 30_000));
        $before = new AnalyticsVisitUnassignedFact($login, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE);
        $between = new AnalyticsVisitUnassignedFact($newLogin, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE);
        foreach ([self::account(self::OTHER), self::account()] as $arriving) {
            $returns = $arriving == self::account();
            self::assertCalculation(
                $presence,
                [
                    self::visit(self::account(), 0, 1000, AnalyticsVisitEnd::CLOSED),
                    self::visit($arriving, 21_000, 30_000, AnalyticsVisitEnd::PROVISIONAL),
                ],
                $returns ? [$before, $between, new AnalyticsVisitUnassignedFact($back, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE)]
                    : [$before, $between],
                ...($returns ? [$login, $newLogin, $back] : [$login, $newLogin]),
            );
        }

        // Evidence on the returning part can distinguish the participants without a boundary in the gap.
        $ivan = self::action(700, self::account());
        $maria = self::action(22_000, self::account(self::OTHER));
        self::assertCalculation(
            $presence,
            [
                self::visit(self::account(), 0, 1000, AnalyticsVisitEnd::CLOSED, facts: [$ivan], actions: 1),
                self::visit(self::account(self::OTHER), 21_000, 30_000, AnalyticsVisitEnd::PROVISIONAL, facts: [$maria], actions: 1),
            ],
            [],
            $ivan,
            $maria,
        );

        $logoutInGap = self::boundary(10_000, AnalyticsVisitEventKind::SignOut);
        $return = self::boundary(21_000, AnalyticsVisitEventKind::SignIn);
        $attemptAtOpening = self::action(21_000, self::account(self::OTHER));
        self::assertCalculation(
            $presence,
            [
                self::visit(self::account(), 0, 1000, AnalyticsVisitEnd::CLOSED),
                self::visit(self::account(), 21_000, 30_000, AnalyticsVisitEnd::PROVISIONAL, facts: [$return]),
            ],
            [
                $before,
                new AnalyticsVisitUnassignedFact($logoutInGap, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE),
                new AnalyticsVisitUnassignedFact($attemptAtOpening, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
            ],
            $login,
            $logoutInGap,
            $attemptAtOpening,
            $return,
        );
    }

    public function testDisputedDepartureInTheGapStillConfirmsGuestBeforeTheReturn(): void
    {
        $login = self::boundary(0, AnalyticsVisitEventKind::SignIn);
        $exit = self::boundary(10_000, AnalyticsVisitEventKind::SignOut, self::OTHER);
        $return = self::boundary(21_000, AnalyticsVisitEventKind::SignIn);
        $attempt = self::action(21_000, self::account(), key: 'a1');
        self::assertCalculation(
            self::presence(null, self::closed(1, 0, 1000), self::closed(2, 21_000, 30_000)),
            [
                self::visit(self::account(), 0, 1000, AnalyticsVisitEnd::CLOSED, facts: [$login]),
                self::visit(self::account(), 21_000, 30_000, AnalyticsVisitEnd::PROVISIONAL,
                    facts: [$return, $attempt], actions: 1, sourceKeys: ['21000:sign_in:12:8:', 'a1']),
            ],
            [new AnalyticsVisitUnassignedFact($exit, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT)],
            $login,
            $exit,
            $return,
            $attempt,
        );
    }

    public function testSimultaneousExitAndSignInAtReturnCanUseTheCompatibleDeparture(): void
    {
        $login = self::boundary(0, AnalyticsVisitEventKind::SignIn);
        $exit = self::boundary(21_000, AnalyticsVisitEventKind::SignOut);
        $return = self::boundary(21_000, AnalyticsVisitEventKind::SignIn, self::OTHER);
        $attempt = self::action(21_000, self::account(self::OTHER), key: 'a1');
        self::assertCalculation(
            self::presence(null, self::closed(1, 0, 1000), self::closed(2, 21_000, 30_000)),
            [
                self::visit(self::account(), 0, 21_000, AnalyticsVisitEnd::IDENTITY_CHANGE,
                    facts: [$login, $exit], sourceKeys: ['0:sign_in:12:8:', '21000:sign_out:12:8:']),
                self::visit(self::account(self::OTHER), 21_000, 30_000, AnalyticsVisitEnd::PROVISIONAL,
                    facts: [$return, $attempt], actions: 1, sourceKeys: ['21000:sign_in:12:9:', 'a1']),
            ],
            [],
            $login,
            $exit,
            $return,
            $attempt,
        );
    }

    public function testAttemptAtTheReturningOpeningProvesTheParticipantBeforeSignIn(): void
    {
        $guest = self::action(500, self::guest());
        $maria = self::action(21_000, self::account(self::OTHER));
        $login = self::boundary(21_000, AnalyticsVisitEventKind::SignIn);
        $initialLogin = self::boundary(0, AnalyticsVisitEventKind::SignIn);
        $logout = self::boundary(200, AnalyticsVisitEventKind::SignOut);
        $presence = self::presence(null, self::closed(1, 0, 1000), self::closed(2, 21_000, 30_000));
        $ivanVisit = self::visit(self::account(), 21_000, 30_000, AnalyticsVisitEnd::PROVISIONAL, facts: [$login]);
        $guestAtReturn = self::action(21_000, self::guest(), key: 'other');
        $ivanAtReturn = self::action(21_000, self::account());

        foreach ([
            [[], [self::visit(self::guest(), 0, 1000, AnalyticsVisitEnd::CLOSED, facts: [$guest], actions: 1)]],
            [
                [$initialLogin, $logout],
                [
                    self::visit(self::account(), 0, 200, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$initialLogin, $logout]),
                    self::visit(self::guest(), 200, 1000, AnalyticsVisitEnd::CLOSED, facts: [$guest], actions: 1),
                ],
            ],
        ] as [$initialBoundaries, $initialVisits]) {
            self::assertCalculation(
                $presence,
                [
                    ...$initialVisits,
                    self::visit(self::account(self::OTHER), 21_000, 21_000, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$maria], actions: 1),
                    $ivanVisit,
                ],
                [],
                ...[...$initialBoundaries, $guest, $maria, $login],
            );

            self::assertCalculation(
                $presence,
                [...$initialVisits, $ivanVisit],
                [
                    new AnalyticsVisitUnassignedFact($maria, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
                    new AnalyticsVisitUnassignedFact($guestAtReturn, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
                ],
                ...[...$initialBoundaries, $guest, $maria, $guestAtReturn, $login],
            );

            self::assertCalculation(
                $presence,
                [...$initialVisits, $ivanVisit],
                [new AnalyticsVisitUnassignedFact($ivanAtReturn, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT)],
                ...[...$initialBoundaries, $guest, $ivanAtReturn, $login],
            );
        }

        self::assertCalculation(
            $presence,
            [self::visit(self::account(), 0, 30_000, AnalyticsVisitEnd::PROVISIONAL, facts: [$initialLogin, $ivanAtReturn, $login], actions: 1)],
            [],
            $initialLogin,
            $login,
            $ivanAtReturn,
        );

        $laterLogin = self::boundary(22_000, AnalyticsVisitEventKind::SignIn);
        $laterAttempt = self::action(22_000, self::account(self::OTHER));
        self::assertCalculation(
            $presence,
            [
                self::visit(self::guest(), 0, 22_000, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$guest, $guestAtReturn], actions: 2),
                self::visit(self::account(), 22_000, 30_000, AnalyticsVisitEnd::PROVISIONAL, facts: [$laterLogin]),
            ],
            [new AnalyticsVisitUnassignedFact($laterAttempt, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT)],
            $guest,
            $guestAtReturn,
            $laterAttempt,
            $laterLogin,
        );
    }

    public function testSignInAfterTheReturningOpeningUsesCompatibleCarriedContext(): void
    {
        $initialLogin = self::boundary(0, AnalyticsVisitEventKind::SignIn);
        $logout = self::boundary(200, AnalyticsVisitEventKind::SignOut);
        $guest = self::action(500, self::guest());
        $view = self::view(21_001, true);
        $login = self::boundary(22_000, AnalyticsVisitEventKind::SignIn);
        $attempt = self::action(22_000, self::account(), key: 'a1');

        self::assertCalculation(
            self::presence(null, self::closed(1, 0, 1000), self::closed(2, 21_000, 30_000)),
            [
                self::visit(self::account(), 0, 200, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$initialLogin, $logout]),
                self::visit(self::guest(), 200, 22_000, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$guest, $view], views: 1, actions: 1),
                self::visit(self::account(), 22_000, 30_000, AnalyticsVisitEnd::PROVISIONAL,
                    facts: [$login, $attempt], actions: 1, sourceKeys: ['22000:sign_in:12:8:', 'a1']),
            ],
            [],
            $initialLogin,
            $logout,
            $guest,
            $view,
            $login,
            $attempt,
        );
    }

    public function testUnchangedTakeoverInheritsTheReconnectDecision(): void
    {
        $start = self::boundary(0, AnalyticsVisitEventKind::TakeoverStart, target: self::OTHER);
        foreach ([1000, 21_000, 60_999, 61_000, 61_001] as $opening) {
            $expected = $opening === 61_001
                ? [
                    self::visit(self::takeover(), 0, 1000, AnalyticsVisitEnd::CLOSED, facts: [$start]),
                    self::visit(self::takeover(), $opening, 70_000, AnalyticsVisitEnd::PROVISIONAL),
                ]
                : [self::visit(self::takeover(), 0, 70_000, AnalyticsVisitEnd::PROVISIONAL, facts: [$start])];
            self::assertCalculation(
                self::presence(null, self::closed(1, 0, 1000), self::closed(2, $opening, 70_000)),
                $expected,
                [],
                $start,
            );
        }
    }

    public function testLivePresenceThroughMidnightAndSettlementOfAnExactEnd(): void
    {
        $login = self::boundary(-1001, AnalyticsVisitEventKind::SignIn);
        $before = new AnalyticsVisitUnassignedFact($login, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE);
        $live = new AnalyticsWsConnectionEvidence(1, -1000, 200, null, null, AnalyticsWsConnectionState::Live, false);
        self::assertCalculation(
            self::presence(1000, $live),
            [self::visit(self::account(), -1000, 200, AnalyticsVisitEnd::LIVE)],
            [$before],
            $login,
        );
        foreach ([60_199 => AnalyticsVisitEnd::PROVISIONAL, 60_200 => AnalyticsVisitEnd::CLOSED] as $cutoff => $end) {
            self::assertCalculation(
                self::presence($cutoff, self::closed(1, -1000, 200)),
                [self::visit(self::account(), -1000, 200, $end)],
                [$before],
                $login,
            );
        }
    }

    public function testLostCloseCanLeaveTheReturnUndecidedOrRevealOneExactEnd(): void
    {
        $login = self::boundary(0, AnalyticsVisitEventKind::SignIn);
        $first = self::lost(1, 0, 59_000, 60_000);
        self::assertCalculation(
            self::presence(null, $first, self::closed(2, 119_030, 120_000)),
            [
                self::visit(self::account(), 0, 59_000, AnalyticsVisitEnd::UNCERTAIN, 60_000, true, true, facts: [$login]),
                self::visit(self::account(), 119_030, 120_000, AnalyticsVisitEnd::PROVISIONAL, undecidedBefore: true),
            ],
            [],
            $login,
        );
        self::assertCalculation(
            self::presence(null, self::lost(1, 0, 59_040, 60_000), self::closed(2, 119_030, 120_000)),
            [self::visit(self::account(), 0, 120_000, AnalyticsVisitEnd::PROVISIONAL, incomplete: true, facts: [$login])],
            [],
            $login,
        );
        self::assertCalculation(
            self::presence(null, $first, self::closed(2, 120_001, 130_000)),
            [
                self::visit(self::account(), 0, 59_000, AnalyticsVisitEnd::UNCERTAIN, 60_000, true, facts: [$login]),
                self::visit(self::account(), 120_001, 130_000, AnalyticsVisitEnd::PROVISIONAL),
            ],
            [],
            $login,
        );
        self::assertCalculation(
            self::presence(null, $first, self::closed(2, 58_000, 62_000), self::closed(3, 120_001, 130_000)),
            [self::visit(self::account(), 0, 130_000, AnalyticsVisitEnd::PROVISIONAL, incomplete: true, facts: [$login])],
            [],
            $login,
        );
        self::assertCalculation(
            self::presence(null, self::lost(1, 0, 1000, 100_000), self::closed(2, 20_000, 30_000)),
            [self::visit(self::account(), 0, 30_000, AnalyticsVisitEnd::UNCERTAIN, 100_000, true, facts: [$login])],
            [],
            $login,
        );
    }

    public function testIdentityChangeBoundsThePossibleTailAndSettlesOnlyItsOwnContinuations(): void
    {
        $login = self::boundary(0, AnalyticsVisitEventKind::SignIn);
        $newLogin = self::boundary(40_000, AnalyticsVisitEventKind::SignIn, self::OTHER);
        $first = self::lost(1, 0, 1000, 200_000);
        $second = self::closed(2, 100_000, 101_000);
        $third = self::closed(3, 170_000, 171_000);
        $presence = self::presence(null, $first, $second, $third);
        self::assertCalculation(
            $presence,
            [
                self::visit(self::account(), 0, 1000, AnalyticsVisitEnd::UNCERTAIN, 200_000, true, true, facts: [$login]),
                self::visit(self::account(), 100_000, 101_000, AnalyticsVisitEnd::PROVISIONAL, undecidedAfter: true, undecidedBefore: true),
                self::visit(self::account(), 170_000, 171_000, AnalyticsVisitEnd::PROVISIONAL, undecidedBefore: true),
            ],
            [],
            $login,
        );
        self::assertCalculation(
            $presence,
            [
                self::visit(self::account(), 0, 1000, AnalyticsVisitEnd::UNCERTAIN, 40_000, true, facts: [$login]),
                self::visit(self::account(self::OTHER), 100_000, 101_000, AnalyticsVisitEnd::CLOSED),
                self::visit(self::account(self::OTHER), 170_000, 171_000, AnalyticsVisitEnd::PROVISIONAL),
            ],
            [new AnalyticsVisitUnassignedFact($newLogin, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE)],
            $login,
            $newLogin,
        );
        $exit = self::boundary(150_000, AnalyticsVisitEventKind::SignOut);
        self::assertCalculation(
            $presence,
            [
                self::visit(self::account(), 0, 1000, AnalyticsVisitEnd::UNCERTAIN, 150_000, true, true, facts: [$login]),
                self::visit(self::account(), 100_000, 101_000, AnalyticsVisitEnd::CLOSED, undecidedBefore: true),
                self::visit(self::guest(), 170_000, 171_000, AnalyticsVisitEnd::PROVISIONAL),
            ],
            [new AnalyticsVisitUnassignedFact($exit, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE)],
            $login,
            $exit,
        );
    }

    public function testExactDisconnectDoesNotSettleAVisitWithAnUndecidedReturn(): void
    {
        $guest = self::action(300, self::guest());
        $ivan = self::action(700, self::account());
        $return = self::action(22_000, self::account());
        self::assertCalculation(
            self::presence(null, self::closed(1, 0, 1000), self::closed(2, 21_000, 30_000)),
            [
                self::visit(null, 0, 1000, AnalyticsVisitEnd::PROVISIONAL, undecidedAfter: true, participantUndecided: true),
                self::visit(self::account(), 21_000, 30_000, AnalyticsVisitEnd::PROVISIONAL, undecidedBefore: true, facts: [$return]),
            ],
            [
                new AnalyticsVisitUnassignedFact($guest, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
                new AnalyticsVisitUnassignedFact($ivan, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
            ],
            $guest,
            $ivan,
            $return,
        );
    }

    public function testMissedIdentityChangeLeavesOnlyThePartBeforeSignOutDisputed(): void
    {
        $login = self::boundary(0, AnalyticsVisitEventKind::SignIn);
        $ivan = self::action(50, self::account());
        $maria = self::action(100, self::account(self::OTHER));
        $exit = self::boundary(200, AnalyticsVisitEventKind::SignOut, self::OTHER);
        $guest = self::action(300, self::guest());
        $view = self::view(300, true, 1);
        self::assertCalculation(
            self::presence(null, self::closed(1, 0, 400)),
            [
                self::visit(null, 0, 200, AnalyticsVisitEnd::IDENTITY_CHANGE, participantUndecided: true, facts: [$login, $ivan]),
                self::visit(self::guest(), 200, 400, AnalyticsVisitEnd::PROVISIONAL, facts: [$guest, $view], views: 1, actions: 1),
            ],
            [
                new AnalyticsVisitUnassignedFact($maria, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
                new AnalyticsVisitUnassignedFact($exit, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
            ],
            $login,
            $ivan,
            $maria,
            $exit,
            $guest,
            $view,
        );

        $return = self::boundary(400, AnalyticsVisitEventKind::SignIn);
        $attempt = self::action(400, self::account(), key: 'a1');
        self::assertCalculation(
            self::presence(null, self::closed(1, 0, 200), self::closed(2, 400, 500)),
            [
                self::visit(null, 0, 200, AnalyticsVisitEnd::IDENTITY_CHANGE, participantUndecided: true,
                    facts: [$login, $ivan], sourceKeys: ['0:sign_in:12:8:', '32']),
                self::visit(self::account(), 400, 500, AnalyticsVisitEnd::PROVISIONAL,
                    facts: [$return, $attempt], actions: 1, sourceKeys: ['400:sign_in:12:8:', 'a1']),
            ],
            [
                new AnalyticsVisitUnassignedFact($maria, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
                new AnalyticsVisitUnassignedFact($exit, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
            ],
            $login,
            $ivan,
            $maria,
            $exit,
            $return,
            $attempt,
        );
    }

    public function testAttemptsRequireTheirOwnKeyActorAndOpening(): void
    {
        $save = self::action(500, self::account(), key: '10');
        $refused = AnalyticsVisitFact::action(self::BROWSER, 500, '20', 'save', 'aa', 'settings', self::account(), false, true, true);
        $unknown = self::action(500, null, key: '30');
        $conflict = AnalyticsVisitFact::action(self::BROWSER, 500, '40', 'save', null, null, null, true, false, true);
        $keyless = AnalyticsVisitFact::action(self::BROWSER, 500, null, 'save', null, null, self::account(), false, false, true);
        $unopened = self::action(500, self::account(), false, key: '50');
        $disputed = self::action(500, self::account(), key: '60');
        $differentCopy = self::action(500, self::account(self::OTHER), key: '60');
        $guest = self::action(750, self::guest());
        $exit = self::boundary(700, AnalyticsVisitEventKind::SignOut);

        self::assertCalculation(
            self::presence(null, self::closed(1, 0, 1000), self::closed(2, 100, 1000)),
            [
                self::visit(self::account(), 0, 700, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$save, $refused, $exit], actions: 2),
                self::visit(self::guest(), 700, 1000, AnalyticsVisitEnd::PROVISIONAL, facts: [$guest], actions: 1),
            ],
            [
                new AnalyticsVisitUnassignedFact($keyless, AnalyticsVisitUnassignedReason::MISSING_ACTION_KEY),
                new AnalyticsVisitUnassignedFact($keyless, AnalyticsVisitUnassignedReason::MISSING_ACTION_KEY, 1),
                new AnalyticsVisitUnassignedFact($unknown, AnalyticsVisitUnassignedReason::UNKNOWN_ACTOR),
                new AnalyticsVisitUnassignedFact($conflict, AnalyticsVisitUnassignedReason::ACTOR_CONFLICT),
                new AnalyticsVisitUnassignedFact($unopened, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE),
                new AnalyticsVisitUnassignedFact($disputed, AnalyticsVisitUnassignedReason::CONFLICTING_SOURCE),
            ],
            $refused,
            $save,
            $refused,
            $unknown,
            $conflict,
            $keyless,
            $unopened,
            $keyless,
            $guest,
            $exit,
            $differentCopy,
            $disputed,
        );
    }

    public function testPhysicalViewsAreCountedAtTheirOwnMoments(): void
    {
        $open = self::view(0, true);
        $first = self::view(100, true, 1);
        $second = self::view(200, true, 2);
        $third = self::view(400, true, 3);
        $unopened = self::view(450, false, 4);
        $guest = self::action(300, self::guest());
        $login = self::boundary(300, AnalyticsVisitEventKind::SignIn);
        $presence = self::presence(null, self::closed(1, 0, 500));

        self::assertCalculation(
            $presence,
            [
                self::visit(self::guest(), 0, 300, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$open, $first, $second, $guest], views: 3, actions: 1),
                self::visit(self::account(), 300, 500, AnalyticsVisitEnd::PROVISIONAL, facts: [$login, $third], views: 1),
            ],
            [new AnalyticsVisitUnassignedFact($unopened, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE)],
            $login,
            $guest,
            $third,
            $second,
            $open,
            $first,
            $first,
            $unopened,
        );
        self::assertCalculation(
            $presence,
            [self::visit(null, 0, 500, AnalyticsVisitEnd::PROVISIONAL, facts: [$open, $first], views: 2)],
            [],
            $first,
            $open,
        );
    }

    /** A zero-length guest interval is inside the spanning tab alone. */
    public function testInstantGuestHasNoAnchorFromTabsThatOnlyTouchTheCut(): void
    {
        $parts = iterator_to_array((new AnalyticsVisitCalculator())->calculate(
            self::presence(null, self::closed(1, 0, 30), self::closed(2, 0, 10), self::closed(3, 10, 30)),
            self::boundary(0, AnalyticsVisitEventKind::SignIn),
            self::boundary(10, AnalyticsVisitEventKind::SignOut),
            self::boundary(10, AnalyticsVisitEventKind::SignIn, self::OTHER),
            self::action(10, self::guest()),
        ));
        self::assertCount(3, $parts);
        self::assertEquals(self::guest(), $parts[1]->participant);
        self::assertEquals([new AnalyticsPresenceSegment(1, 10, 10)], $parts[1]->segments);
        self::assertSame([1, 2], array_column($parts[0]->segments, 'connectionId'));
        self::assertSame([1, 3], array_column($parts[2]->segments, 'connectionId'));
    }

    public function testEqualMomentsCanProveARealZeroLengthVisit(): void
    {
        $login = self::boundary(-10, AnalyticsVisitEventKind::SignIn);
        $exit = self::boundary(0, AnalyticsVisitEventKind::SignOut);
        $arrival = self::boundary(0, AnalyticsVisitEventKind::SignIn, self::OTHER);
        self::assertCalculation(
            self::presence(null, self::closed(1, -10, 0)),
            [
                self::visit(self::account(), -10, 0, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$login, $exit]),
                self::visit(self::account(self::OTHER), 0, 0, AnalyticsVisitEnd::PROVISIONAL, facts: [$arrival]),
            ],
            [],
            $exit,
            $arrival,
            $login,
        );
        $instant = self::presence(null, self::closed(1, 0, 0));
        self::assertCalculation($instant, [self::visit(null, 0, 0, AnalyticsVisitEnd::PROVISIONAL)], []);
        self::assertCalculation(
            $instant,
            [self::visit(
                self::account(self::OTHER),
                0,
                0,
                AnalyticsVisitEnd::PROVISIONAL,
                facts: [$arrival, $arrival],
                sourceKeys: ['0:sign_in:12:9:', '0:sign_in:12:9:'],
            )],
            [],
            $arrival,
            $arrival,
        );
        self::assertCalculation(
            self::presence(null, self::closed(1, -10, 0)),
            [self::visit(null, -10, 0, AnalyticsVisitEnd::PROVISIONAL, participantUndecided: true)],
            [
                new AnalyticsVisitUnassignedFact($arrival, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
                new AnalyticsVisitUnassignedFact($exit, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
            ],
            $exit,
            $arrival,
        );
    }

    public function testActivityEvidenceIsLimitedToItsProvenPartAndDoesNotResolveATie(): void
    {
        $guest = self::action(10, self::guest());
        $unopened = self::action(15, self::account(), false);
        $late = self::action(35, self::account());
        $view = self::view(20, true);
        $login = self::boundary(20, AnalyticsVisitEventKind::SignIn);
        $presence = self::presence(null, self::closed(1, 0, 30));

        self::assertCalculation(
            $presence,
            [
                self::visit(self::guest(), 0, 20, AnalyticsVisitEnd::IDENTITY_CHANGE, facts: [$guest], actions: 1),
                self::visit(self::account(), 20, 30, AnalyticsVisitEnd::PROVISIONAL, facts: [$login]),
            ],
            [
                new AnalyticsVisitUnassignedFact($unopened, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE),
                new AnalyticsVisitUnassignedFact($view, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
                new AnalyticsVisitUnassignedFact($late, AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE),
            ],
            $guest,
            $unopened,
            $view,
            $login,
            $late,
        );

        $conflicting = self::action(11, self::account());
        self::assertCalculation(
            $presence,
            [self::visit(null, 0, 30, AnalyticsVisitEnd::PROVISIONAL, participantUndecided: true)],
            [
                new AnalyticsVisitUnassignedFact($guest, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
                new AnalyticsVisitUnassignedFact($conflicting, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT),
            ],
            $guest,
            $conflicting,
        );
    }

    private static function assertCalculation(
        AnalyticsPresenceTimeline $presence,
        array $expected,
        array $unassigned,
        AnalyticsVisitFact ...$facts,
    ): void {
        $calculator = new AnalyticsVisitCalculator();
        foreach ([$facts, array_reverse($facts)] as $ordered) {
            $result = $calculator->calculate($presence, ...$ordered);
            self::assertSame(self::BROWSER, $result->browserSessionId);
            self::assertSame($presence->coveredThroughTs, $result->coveredThroughTs);
            self::assertSame($presence->incomplete, $result->incomplete);
            self::assertEquals($unassigned, iterator_to_array($result->unassignedFacts()));
            $visits = iterator_to_array($result);
            self::assertCount(count($expected), $visits);

            $positions = [];
            $occurrences = [];
            foreach ($visits as $index => $visit) {
                [
                    $participant, $start, $last, $upper, $end, $status, $before, $after, $incomplete, $disputed, $counts, $source, $sourceKeys,
                ] = $expected[$index];
                if ($index === 0) {
                    $before = AnalyticsVisitBoundary::FIRST;
                }
                self::assertEquals($participant, $visit->participant);
                self::assertSame(
                    [$start, $last, $upper, $end, $status, $before, $after, $incomplete, $disputed, ...$counts],
                    self::visitFields($visit),
                );
                $events = iterator_to_array($visit);
                self::assertSame($source, array_map(static fn (AnalyticsVisitEvent $event) => $event->fact, $events));
                if ($sourceKeys !== []) {
                    self::assertSame($sourceKeys, array_column($events, 'sourceKey'));
                }
                foreach ($events as $event) {
                    $ts = $event->fact->ts;
                    $position = $positions[$ts] ?? 0;
                    $occurrence = $occurrences[$event->fact->kind->value][$event->sourceKey] ?? 0;
                    self::assertSame($position, $event->positionInMillisecond);
                    self::assertSame($occurrence, $event->occurrence);
                    $positions[$ts] = $position + 1;
                    $occurrences[$event->fact->kind->value][$event->sourceKey] = $occurrence + 1;
                }
            }
        }
    }

    private static function visitFields(AnalyticsVisit $visit): array
    {
        return [
            $visit->startedTs, $visit->lastPresentTs, $visit->endedByTs, $visit->endedTs, $visit->end,
            $visit->boundary, $visit->hasUndecidedSuccessor, $visit->incomplete, $visit->participantUndecided,
            $visit->viewCount, $visit->actionCount,
        ];
    }

    private static function visit(
        ?AnalyticsVisitParticipant $participant,
        int $start,
        int $last,
        AnalyticsVisitEnd $end,
        ?int $upper = null,
        bool $incomplete = false,
        bool $undecidedAfter = false,
        bool $undecidedBefore = false,
        bool $participantUndecided = false,
        array $facts = [],
        int $views = 0,
        int $actions = 0,
        array $sourceKeys = [],
    ): array {
        $exact = $end === AnalyticsVisitEnd::UNCERTAIN || $end === AnalyticsVisitEnd::LIVE ? null : $last;
        $relation = $undecidedBefore ? AnalyticsVisitBoundary::UNDECIDED : AnalyticsVisitBoundary::SEPARATE;

        return [
            $participant, $start, $last, $upper ?? $exact, $exact, $end, $relation,
            $undecidedAfter, $incomplete, $participantUndecided,
            $undecidedBefore || $undecidedAfter || $participantUndecided ? [null, null] : [$views, $actions],
            $facts, $sourceKeys,
        ];
    }

    private static function presence(?int $covered, AnalyticsWsConnectionEvidence ...$connections): AnalyticsPresenceTimeline
    {
        return (new AnalyticsPresenceCalculator())->calculate(self::BROWSER, $covered, ...$connections);
    }

    private static function closed(int $id, int $open, int $close): AnalyticsWsConnectionEvidence
    {
        return new AnalyticsWsConnectionEvidence($id, $open, $close, $close, null, AnalyticsWsConnectionState::Closed, false);
    }

    private static function lost(int $id, int $open, int $last, int $upper): AnalyticsWsConnectionEvidence
    {
        return new AnalyticsWsConnectionEvidence($id, $open, $last, null, $upper, AnalyticsWsConnectionState::Incomplete, true);
    }

    private static function boundary(
        int $ts,
        AnalyticsVisitEventKind $kind,
        int $actor = self::ADMIN,
        ?int $target = null,
        int $sessionId = self::SESSION,
    ): AnalyticsVisitFact {
        return AnalyticsVisitFact::boundary(self::BROWSER, $ts, $kind, $sessionId, $actor, $target);
    }

    private static function view(int $ts, bool $connectionProven, int $number = 0): AnalyticsVisitFact
    {
        $kind = $number === 0 ? AnalyticsVisitEventKind::PageOpen : AnalyticsVisitEventKind::PageUpdate;

        return AnalyticsVisitFact::view(self::BROWSER, $ts, $kind, 'aa', $number, 'bb', 'home', $connectionProven);
    }

    private static function action(
        int $ts,
        ?AnalyticsVisitParticipant $actor,
        bool $connectionProven = true,
        ?string $key = null,
        string $name = 'save',
    ): AnalyticsVisitFact {
        return AnalyticsVisitFact::action(self::BROWSER, $ts, $key ?? dechex($ts), $name, null, null, $actor, false, false, $connectionProven);
    }

    private static function account(int $userId = self::ADMIN): AnalyticsVisitParticipant
    {
        return AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Account, $userId, null);
    }

    private static function guest(): AnalyticsVisitParticipant
    {
        return AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Guest, null, null);
    }

    private static function takeover(): AnalyticsVisitParticipant
    {
        return AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Takeover, self::ADMIN, self::OTHER);
    }
}
