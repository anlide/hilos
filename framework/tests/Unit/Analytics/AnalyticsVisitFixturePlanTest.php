<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Closure;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsJournalDirectory;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsPageViewKind;
use Hilos\Core\Analytics\AnalyticsPresenceCalculator;
use Hilos\Core\Analytics\AnalyticsVisitBoundary;
use Hilos\Core\Analytics\AnalyticsVisitEnd;
use Hilos\Core\Analytics\AnalyticsVisitEventKind;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Hilos;
use Hilos\Tests\Fixtures\Analytics\AnalyticsVisitFixture;
use Hilos\Tests\Fixtures\Analytics\AnalyticsVisitFixtureExpectedEvent;
use Hilos\Tests\Fixtures\Analytics\AnalyticsVisitFixtureExpectedVisit;
use Hilos\Tests\Fixtures\Analytics\AnalyticsVisitFixturePlan;
use PHPUnit\Framework\TestCase;

final class AnalyticsVisitFixturePlanTest extends TestCase
{
    public function testTwoPlansWithSameBaseHaveDistinctScopesPeopleAndPathsWithoutSideEffectsAndShiftWithBase(): void
    {
        $baseTs = 1_770_000_000_000;
        $shiftMs = 86_400_123;

        $first = AnalyticsVisitFixture::create($baseTs);
        $second = AnalyticsVisitFixture::create($baseTs);
        $shifted = AnalyticsVisitFixture::create($baseTs + $shiftMs);

        $firstPlan = $first->plan();
        $secondPlan = $second->plan();
        $shiftedPlan = $shifted->plan();

        $this->assertNull(Hilos::$db);
        $this->assertNull(Hilos::$rt);
        $this->assertDirectoryDoesNotExist($firstPlan->journalRoot);
        $this->assertDirectoryDoesNotExist($secondPlan->journalRoot);
        $this->assertDirectoryDoesNotExist($shiftedPlan->journalRoot);
        $this->assertFileDoesNotExist($firstPlan->nodeJournalFilePath($firstPlan->nodeA));
        $this->assertFileDoesNotExist($firstPlan->nodeJournalFilePath($firstPlan->nodeB));

        $this->assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $firstPlan->scope);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $secondPlan->scope);
        $this->assertNotSame($firstPlan->scope, $secondPlan->scope);
        $this->assertSame(sys_get_temp_dir() . '/hilos-visit-fixture-' . $firstPlan->scope, $firstPlan->journalRoot);
        $this->assertSame(sys_get_temp_dir() . '/hilos-visit-fixture-' . $secondPlan->scope, $secondPlan->journalRoot);
        $this->assertNotSame($firstPlan->journalRoot, $secondPlan->journalRoot);

        $this->assertNotSame($firstPlan->nodeA, $firstPlan->nodeB);
        $this->assertSame([], array_intersect($firstPlan->nodeIds(), $secondPlan->nodeIds()));
        $this->assertTrue(AnalyticsJournalDirectory::isReadyName($firstPlan->nodeAFileName));
        $this->assertTrue(AnalyticsJournalDirectory::isReadyName($firstPlan->nodeBFileName));
        $this->assertNotSame($firstPlan->nodeAFileName, $firstPlan->nodeBFileName);
        $this->assertNotSame($firstPlan->nodeAFileName, $secondPlan->nodeAFileName);
        $this->assertNotSame($firstPlan->userAgent, $secondPlan->userAgent);
        $this->assertNotSame($firstPlan->acceptLanguage, $secondPlan->acceptLanguage);

        $this->assertSame([], array_intersect($firstPlan->allSessionTokens(), $secondPlan->allSessionTokens()));
        $this->assertSame([], array_intersect($firstPlan->ownedAcceptKeys(), $secondPlan->ownedAcceptKeys()));
        $this->assertSame([], array_intersect($firstPlan->ownedEntryKeys(), $secondPlan->ownedEntryKeys()));
        $this->assertSame([], array_intersect($firstPlan->ownedPageKeys(), $secondPlan->ownedPageKeys()));
        $this->assertSame([], array_intersect($firstPlan->ownedPageOpeningKeys(), $secondPlan->ownedPageOpeningKeys()));
        $this->assertSame([], array_intersect($firstPlan->ownedActionKeys(), $secondPlan->ownedActionKeys()));
        $this->assertSame([], array_intersect($firstPlan->ownedPageNames(), $secondPlan->ownedPageNames()));
        $this->assertSame([], array_intersect($firstPlan->ownedActionNames(), $secondPlan->ownedActionNames()));

        foreach ([
            ...$firstPlan->ownedEntryKeys(),
            ...$firstPlan->ownedPageKeys(),
            ...$firstPlan->ownedPageOpeningKeys(),
            ...$firstPlan->ownedActionKeys(),
            ...array_values($firstPlan->runKeysByNode()),
        ] as $hexKey) {
            $this->assertMatchesRegularExpression(AnalyticsJournalRecord::SESSION_KEY_PATTERN, $hexKey);
        }

        $this->assertFalse($firstPlan->isRoleAdmin(AnalyticsVisitFixturePlan::ROLE_USER_A));
        $this->assertTrue($firstPlan->isRoleAdmin(AnalyticsVisitFixturePlan::ROLE_ADMIN_B));
        $this->assertNotSame(
            $firstPlan->roleUserName(AnalyticsVisitFixturePlan::ROLE_USER_A),
            $firstPlan->roleUserName(AnalyticsVisitFixturePlan::ROLE_ADMIN_B),
        );
        $this->assertNotSame(
            $firstPlan->roleUserName(AnalyticsVisitFixturePlan::ROLE_USER_A),
            $secondPlan->roleUserName(AnalyticsVisitFixturePlan::ROLE_USER_A),
        );
        $this->assertNotSame(
            $firstPlan->roleUserName(AnalyticsVisitFixturePlan::ROLE_ADMIN_B),
            $secondPlan->roleUserName(AnalyticsVisitFixturePlan::ROLE_ADMIN_B),
        );
        $this->assertGreaterThan(0, $firstPlan->userAId);
        $this->assertGreaterThan(0, $firstPlan->adminBId);
        $this->assertNotSame($firstPlan->userAId, $firstPlan->adminBId);
        $this->assertNotSame($firstPlan->appSessionAId, $firstPlan->appSessionBId);
        $this->assertNotSame($firstPlan->userIdsByRole(), $secondPlan->userIdsByRole());

        $firstResult = $first->calculate();
        $shiftedResult = $shifted->calculate();
        $this->assertCount(8, $firstResult->visits);
        $this->assertCount(8, $shiftedResult->visits);
        foreach ($firstResult->visits as $visitIndex => $visit) {
            $shiftedVisit = $shiftedResult->visits[$visitIndex];
            $this->assertSame($visit->visitKey, $shiftedVisit->visitKey);
            $this->assertSame($visit->startedTs + $shiftMs, $shiftedVisit->startedTs);
            $this->assertSame($visit->lastPresentTs + $shiftMs, $shiftedVisit->lastPresentTs);
            $this->assertSame($visit->endedByTs + $shiftMs, $shiftedVisit->endedByTs);
            $this->assertSame($visit->endedTs + $shiftMs, $shiftedVisit->endedTs);
            foreach ($visit->events as $eventIndex => $event) {
                $this->assertSame($event->ts + $shiftMs, $shiftedVisit->events[$eventIndex]->ts);
            }
        }

        $firstNodeATimestamps = self::extractRecordTimestamps($firstPlan->journalRecordsForNode($firstPlan->nodeA));
        $shiftedNodeATimestamps = self::extractRecordTimestamps($shiftedPlan->journalRecordsForNode($shiftedPlan->nodeA));
        $this->assertSame(
            array_map(static fn (int $ts): int => $ts + $shiftMs, $firstNodeATimestamps),
            $shiftedNodeATimestamps,
        );
        $this->assertDirectoryDoesNotExist($firstPlan->journalRoot);
        $this->assertDirectoryDoesNotExist($shiftedPlan->journalRoot);
    }

    public function testExplicitExpectationsMatchReconnectBoundariesAndStandaloneDisconnectCoverage(): void
    {
        $baseTs = 1_780_000_000_000;
        $reconnectFixture = AnalyticsVisitFixture::createTabReconnects($baseTs, includeReturns: true);
        $plan = $reconnectFixture->plan();

        $this->assertSame([AnalyticsVisitFixturePlan::EXAMPLE_TAB_RECONNECTS], $plan->enabledExampleKeys());
        $evidence = $plan->extractSessionEvidence();
        $connections = $evidence[AnalyticsVisitFixturePlan::SESSION_TAB_RECONNECTS]['connections'];
        $this->assertCount(6, $connections);

        usort($connections, static fn ($left, $right): int => $left->openedTs <=> $right->openedTs);
        $this->assertSame($baseTs, $connections[0]->openedTs);
        $this->assertSame($baseTs + 6_000, $connections[0]->closedTs);
        $this->assertSame($baseTs + 2_000, $connections[1]->openedTs);
        $this->assertSame($baseTs + 10_000, $connections[1]->closedTs);
        $this->assertSame(20_000, $connections[2]->openedTs - $connections[1]->closedTs);
        $this->assertSame(59_999, $connections[3]->openedTs - $connections[2]->closedTs);
        $this->assertSame(60_000, $connections[4]->openedTs - $connections[3]->closedTs);
        $this->assertSame(60_001, $connections[5]->openedTs - $connections[4]->closedTs);

        $firstVisitCloseTs = $baseTs + 165_000;
        $secondVisitOpenTs = $baseTs + 225_001;
        $secondVisitCloseTs = $baseTs + 230_001;
        $this->assertSame($firstVisitCloseTs, $plan->tabReconnectsFirstVisitCloseTs());
        $this->assertSame($secondVisitCloseTs, $plan->tabReconnectsFinalCloseTs());

        $provisionalResult = $reconnectFixture->calculate($secondVisitCloseTs + 59_999);
        $this->assertSame([
            [
                'visitKey' => AnalyticsVisitFixturePlan::VISIT_RECONNECTS_JOINED,
                'startedTs' => $baseTs,
                'endedTs' => $firstVisitCloseTs,
                'end' => AnalyticsVisitEnd::CLOSED,
                'boundary' => AnalyticsVisitBoundary::FIRST,
                'participantKind' => AnalyticsActionActorKind::Guest,
                'viewCount' => 5,
                'actionCount' => 5,
                'tabKeys' => [
                    $plan->tabAcceptKeys[AnalyticsVisitFixturePlan::TAB_INITIAL_A],
                    $plan->tabAcceptKeys[AnalyticsVisitFixturePlan::TAB_OVERLAP_B],
                    $plan->tabAcceptKeys[AnalyticsVisitFixturePlan::TAB_RETURN_20000],
                    $plan->tabAcceptKeys[AnalyticsVisitFixturePlan::TAB_RETURN_59999],
                    $plan->tabAcceptKeys[AnalyticsVisitFixturePlan::TAB_RETURN_60000],
                ],
                'actionTimestamps' => [
                    $baseTs + 500,
                    $baseTs + 3_000,
                    $baseTs + 30_500,
                    $baseTs + 95_499,
                    $baseTs + 160_500,
                ],
            ],
            [
                'visitKey' => AnalyticsVisitFixturePlan::VISIT_RECONNECTS_SEPARATED,
                'startedTs' => $secondVisitOpenTs,
                'endedTs' => $secondVisitCloseTs,
                'end' => AnalyticsVisitEnd::PROVISIONAL,
                'boundary' => AnalyticsVisitBoundary::SEPARATE,
                'participantKind' => AnalyticsActionActorKind::Guest,
                'viewCount' => 1,
                'actionCount' => 1,
                'tabKeys' => [
                    $plan->tabAcceptKeys[AnalyticsVisitFixturePlan::TAB_RETURN_60001],
                ],
                'actionTimestamps' => [
                    $baseTs + 225_501,
                ],
            ],
        ], array_map(self::summarizeReconnectVisit(...), $provisionalResult->visits));

        $settledResult = $reconnectFixture->calculate($secondVisitCloseTs + AnalyticsPresenceCalculator::RECONNECT_WINDOW_MS);
        $this->assertSame(
            AnalyticsVisitEnd::CLOSED,
            $settledResult->visit(AnalyticsVisitFixturePlan::VISIT_RECONNECTS_SEPARATED)->end,
        );
        $this->assertSame(
            $secondVisitCloseTs,
            $settledResult->visit(AnalyticsVisitFixturePlan::VISIT_RECONNECTS_SEPARATED)->endedTs,
        );

        $noReturnFixture = AnalyticsVisitFixture::createTabReconnects($baseTs, includeReturns: false);
        $noReturnPlan = $noReturnFixture->plan();
        $closedTs = $noReturnPlan->tabReconnectsFinalCloseTs();
        $this->assertSame($baseTs + 10_000, $closedTs);

        $beforeWindow = $noReturnFixture->calculate($closedTs + 59_999);
        $this->assertCount(1, $beforeWindow->visits);
        $this->assertSame(AnalyticsVisitEnd::PROVISIONAL, $beforeWindow->visits[0]->end);
        $this->assertSame($closedTs, $beforeWindow->visits[0]->endedTs);
        $this->assertSame(2, $beforeWindow->visits[0]->viewCount);
        $this->assertSame(2, $beforeWindow->visits[0]->actionCount);

        $atWindow = $noReturnFixture->calculate($closedTs + 60_000);
        $this->assertCount(1, $atWindow->visits);
        $this->assertSame(AnalyticsVisitEnd::CLOSED, $atWindow->visits[0]->end);
        $this->assertSame($closedTs, $atWindow->visits[0]->endedTs);
        $this->assertDirectoryDoesNotExist($plan->journalRoot);
        $this->assertDirectoryDoesNotExist($noReturnPlan->journalRoot);
    }

    public function testEventsCountsAndAttributionHoldAcrossBothExamplesUnderFactAndNodePermutations(): void
    {
        $baseTs = 1_790_000_000_000;
        $coveredThroughTs = $baseTs + 300_000;
        $fixture = AnalyticsVisitFixture::create($baseTs, $coveredThroughTs);
        $plan = $fixture->plan();

        $forwardEvidence = $plan->extractSessionEvidence([$plan->nodeA, $plan->nodeB]);
        $reverseNodeEvidence = $plan->extractSessionEvidence([$plan->nodeB, $plan->nodeA]);
        $this->assertSame(0, $forwardEvidence[AnalyticsVisitFixturePlan::SESSION_TAB_RECONNECTS]['mergedSessionCount']);
        $this->assertSame(1, $reverseNodeEvidence[AnalyticsVisitFixturePlan::SESSION_TAB_RECONNECTS]['mergedSessionCount']);

        $noReturnPlan = AnalyticsVisitFixture::createTabReconnects($baseTs, includeReturns: false)->plan();
        $this->assertSame(
            1,
            $noReturnPlan->extractSessionEvidence([$noReturnPlan->nodeB, $noReturnPlan->nodeA])[
                AnalyticsVisitFixturePlan::SESSION_TAB_RECONNECTS
            ]['mergedSessionCount'],
        );

        $forwardResult = $fixture->calculate();
        $reverseNodesResult = $fixture->calculate($coveredThroughTs, [$plan->nodeB, $plan->nodeA], false);
        $reverseFactsResult = $fixture->calculate($coveredThroughTs, [$plan->nodeA, $plan->nodeB], true);
        $reverseBothResult = $fixture->calculate($coveredThroughTs, [$plan->nodeB, $plan->nodeA], true);

        $expectedSnapshot = array_map(self::snapshotExpectedVisit(...), $forwardResult->visits);
        $this->assertSame($expectedSnapshot, array_map(self::snapshotExpectedVisit(...), $reverseNodesResult->visits));
        $this->assertSame($expectedSnapshot, array_map(self::snapshotExpectedVisit(...), $reverseFactsResult->visits));
        $this->assertSame($expectedSnapshot, array_map(self::snapshotExpectedVisit(...), $reverseBothResult->visits));

        $transitionsOnly = AnalyticsVisitFixture::createAccountTransitions($baseTs, $coveredThroughTs)->calculate();
        $transitionVisits = $transitionsOnly->visitsForExample(AnalyticsVisitFixturePlan::EXAMPLE_ACCOUNT_TRANSITIONS);
        $this->assertCount(6, $transitionVisits);

        $transitionsPlan = $transitionsOnly->plan;
        $transitionsEvidence = $transitionsPlan->extractSessionEvidence()[AnalyticsVisitFixturePlan::SESSION_ACCOUNT_TRANSITIONS];
        $this->assertCount(2, $transitionsEvidence['connections']);
        $pauseMs = $transitionsEvidence['connections'][1]->openedTs - $transitionsEvidence['connections'][0]->closedTs;
        $this->assertSame(AnalyticsVisitFixturePlan::TRANSITIONS_PAUSE_MS, $pauseMs);
        $this->assertLessThan(AnalyticsPresenceCalculator::RECONNECT_WINDOW_MS, $pauseMs);

        $userA = $transitionsPlan->userAId;
        $adminB = $transitionsPlan->adminBId;
        $this->assertSame([
            [
                'visitKey' => AnalyticsVisitFixturePlan::VISIT_TRANSITIONS_GUEST_INITIAL,
                'participant' => [AnalyticsActionActorKind::Guest, null, null, null, null],
                'end' => AnalyticsVisitEnd::IDENTITY_CHANGE,
                'views' => 2,
                'actions' => 2,
                'events' => [
                    [AnalyticsVisitEventKind::Action, false, null, AnalyticsActionActorKind::Guest, null, null],
                    [AnalyticsVisitEventKind::PageOpen, true, AnalyticsPageViewKind::Open, null, null, null],
                    [AnalyticsVisitEventKind::PageUpdate, true, AnalyticsPageViewKind::Change, null, null, null],
                    [AnalyticsVisitEventKind::Action, true, null, AnalyticsActionActorKind::Guest, null, null],
                ],
            ],
            [
                'visitKey' => AnalyticsVisitFixturePlan::VISIT_TRANSITIONS_USER_A,
                'participant' => [AnalyticsActionActorKind::Account, AnalyticsVisitFixturePlan::ROLE_USER_A, null, $userA, null],
                'end' => AnalyticsVisitEnd::IDENTITY_CHANGE,
                'views' => 0,
                'actions' => 2,
                'events' => [
                    [AnalyticsVisitEventKind::SignIn, false, null, null, $userA, null],
                    [AnalyticsVisitEventKind::Action, true, null, AnalyticsActionActorKind::Account, $userA, null],
                    [AnalyticsVisitEventKind::Action, true, null, AnalyticsActionActorKind::Account, $userA, null],
                    [AnalyticsVisitEventKind::SignOut, false, null, null, $userA, null],
                ],
            ],
            [
                'visitKey' => AnalyticsVisitFixturePlan::VISIT_TRANSITIONS_GUEST_BETWEEN,
                'participant' => [AnalyticsActionActorKind::Guest, null, null, null, null],
                'end' => AnalyticsVisitEnd::IDENTITY_CHANGE,
                'views' => 1,
                'actions' => 2,
                'events' => [
                    [AnalyticsVisitEventKind::Action, true, null, AnalyticsActionActorKind::Guest, null, null],
                    [AnalyticsVisitEventKind::PageOpen, true, AnalyticsPageViewKind::Open, null, null, null],
                    [AnalyticsVisitEventKind::Action, true, null, AnalyticsActionActorKind::Guest, null, null],
                ],
            ],
            [
                'visitKey' => AnalyticsVisitFixturePlan::VISIT_TRANSITIONS_ADMIN_B_BEFORE,
                'participant' => [AnalyticsActionActorKind::Account, AnalyticsVisitFixturePlan::ROLE_ADMIN_B, null, $adminB, null],
                'end' => AnalyticsVisitEnd::IDENTITY_CHANGE,
                'views' => 0,
                'actions' => 2,
                'events' => [
                    [AnalyticsVisitEventKind::SignIn, false, null, null, $adminB, null],
                    [AnalyticsVisitEventKind::Action, true, null, AnalyticsActionActorKind::Account, $adminB, null],
                    [AnalyticsVisitEventKind::Action, true, null, AnalyticsActionActorKind::Account, $adminB, null],
                ],
            ],
            [
                'visitKey' => AnalyticsVisitFixturePlan::VISIT_TRANSITIONS_TAKEOVER_B_AS_A,
                'participant' => [
                    AnalyticsActionActorKind::Takeover,
                    AnalyticsVisitFixturePlan::ROLE_ADMIN_B,
                    AnalyticsVisitFixturePlan::ROLE_USER_A,
                    $adminB,
                    $userA,
                ],
                'end' => AnalyticsVisitEnd::IDENTITY_CHANGE,
                'views' => 0,
                'actions' => 2,
                'events' => [
                    [AnalyticsVisitEventKind::TakeoverStart, false, null, null, $adminB, $userA],
                    [AnalyticsVisitEventKind::Action, true, null, AnalyticsActionActorKind::Takeover, $adminB, $userA],
                    [AnalyticsVisitEventKind::Action, true, null, AnalyticsActionActorKind::Takeover, $adminB, $userA],
                    [AnalyticsVisitEventKind::TakeoverStop, false, null, null, $adminB, $userA],
                ],
            ],
            [
                'visitKey' => AnalyticsVisitFixturePlan::VISIT_TRANSITIONS_ADMIN_B_AFTER,
                'participant' => [AnalyticsActionActorKind::Account, AnalyticsVisitFixturePlan::ROLE_ADMIN_B, null, $adminB, null],
                'end' => AnalyticsVisitEnd::CLOSED,
                'views' => 0,
                'actions' => 1,
                'events' => [
                    [AnalyticsVisitEventKind::Action, true, null, AnalyticsActionActorKind::Account, $adminB, null],
                ],
            ],
        ], array_map(self::summarizeTransitionVisit(...), $transitionVisits));

        $resolved = $forwardResult->withResolvedUsers(501, 502);
        $this->assertSame(501, $resolved->userIdForRole(AnalyticsVisitFixturePlan::ROLE_USER_A));
        $this->assertSame(502, $resolved->userIdForRole(AnalyticsVisitFixturePlan::ROLE_ADMIN_B));
        $takeoverVisit = $resolved->visit(AnalyticsVisitFixturePlan::VISIT_TRANSITIONS_TAKEOVER_B_AS_A);
        $this->assertSame(502, $takeoverVisit->userId);
        $this->assertSame(501, $takeoverVisit->subjectUserId);

        $visitNumbersBySession = [];
        $nextVisitNo = 10;
        foreach ($resolved->visits as $visit) {
            foreach ($visit->actionKeys as $actionKey) {
                $visitNumbersBySession[$visit->sessionKey][$actionKey] = $nextVisitNo;
            }
            ++$nextVisitNo;
        }
        $bound = $resolved->withPublicationBindings(
            publishedGeneration: 3,
            browserSessionIds: [
                AnalyticsVisitFixturePlan::SESSION_TAB_RECONNECTS => 71,
                AnalyticsVisitFixturePlan::SESSION_ACCOUNT_TRANSITIONS => 72,
            ],
            visitNumbersBySession: $visitNumbersBySession,
        );
        $this->assertSame(3, $bound->publishedGeneration);
        $assignedNumbers = [];
        foreach ($bound->visits as $boundVisit) {
            $this->assertSame(3, $boundVisit->publishedGeneration);
            $this->assertGreaterThan(0, $boundVisit->browserSessionId);
            $this->assertGreaterThan(0, $boundVisit->visitNo);
            $assignedNumbers[] = $boundVisit->visitNo;
        }
        $this->assertCount(8, array_unique($assignedNumbers));
    }

    public function testInvalidArgumentsLoaderLimitsAndNodeOrdersAreRejectedBeforeEffects(): void
    {
        $validFixture = AnalyticsVisitFixture::create();
        $validPlan = $validFixture->plan();

        $this->assertSame([$validPlan->nodeA, $validPlan->nodeB], $validPlan->validateNodeOrder());
        $this->assertSame(
            [$validPlan->nodeB, $validPlan->nodeA],
            $validPlan->validateNodeOrder([$validPlan->nodeB, $validPlan->nodeA]),
        );

        $invalidCases = [
            'negative baseTs' => static fn () => AnalyticsVisitFixture::create(-1),
            'overflow baseTs' => static fn () => AnalyticsVisitFixture::create(PHP_INT_MAX - 1_000),
            'negative coveredThroughTs on create' => static fn () => AnalyticsVisitFixture::create(
                AnalyticsVisitFixture::DEFAULT_BASE_TS,
                -1,
            ),
            'negative coveredThroughTs on calculate' => static fn () => $validFixture->calculate(-5),
            'both examples disabled' => static fn () => AnalyticsVisitFixture::create(
                includeTabReconnects: false,
                includeAccountTransitions: false,
            ),
            'returns disabled without Example 1' => static fn () => AnalyticsVisitFixture::create(
                includeTabReconnects: false,
                includeAccountTransitions: true,
                includeTabReturns: false,
            ),
            'single node order' => static fn () => $validPlan->validateNodeOrder([$validPlan->nodeA]),
            'duplicate node order' => static fn () => $validPlan->validateNodeOrder([$validPlan->nodeA, $validPlan->nodeA]),
            'foreign node order' => static fn () => $validPlan->validateNodeOrder(['other-node', $validPlan->nodeB]),
            'three-item node order' => static fn () => $validPlan->validateNodeOrder([
                $validPlan->nodeA,
                $validPlan->nodeB,
                $validPlan->nodeA,
            ]),
            'associative node order' => static fn () => $validPlan->journalFiles([
                'first' => $validPlan->nodeA,
                'second' => $validPlan->nodeB,
            ]),
            'non-positive resolved user id' => static fn () => $validPlan->withResolvedUsers(0, 2),
            'duplicate resolved user ids' => static fn () => $validPlan->withResolvedUsers(9, 9),
            'uppercase scope' => fn () => $this->clonePlanWith($validPlan, scope: '0123456789ABCDEF'),
            'mismatched journalRoot' => fn () => $this->clonePlanWith(
                $validPlan,
                journalRoot: sys_get_temp_dir() . '/hilos-visit-fixture-other',
            ),
            'overlong node id' => fn () => $this->clonePlanWith(
                $validPlan,
                nodeA: str_repeat('a', AnalyticsVisitFixturePlan::NODE_ID_MAX_CHARS + 1),
            ),
            'duplicate node ids' => fn () => $this->clonePlanWith($validPlan, nodeB: $validPlan->nodeA),
            'non-ready file name' => fn () => $this->clonePlanWith($validPlan, nodeAFileName: 'not-ready.open'),
            'overlong session token' => fn () => $this->clonePlanWith(
                $validPlan,
                sessionToken: str_repeat('t', AnalyticsVisitFixturePlan::LOADER_NAME_MAX_CHARS + 1),
            ),
            'empty session token' => fn () => $this->clonePlanWith($validPlan, rotatedToken: ''),
            'non-hex action key' => fn () => $this->clonePlanWith(
                $validPlan,
                actionKeys: [
                    ...$validPlan->actionKeys,
                    AnalyticsVisitFixturePlan::ACTION_TAB_INITIAL_A => 'ZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZ',
                ],
            ),
            'duplicate entry keys' => fn () => $this->clonePlanWith(
                $validPlan,
                entryKeys: [
                    ...$validPlan->entryKeys,
                    AnalyticsVisitFixturePlan::TAB_OVERLAP_B => $validPlan->entryKeys[AnalyticsVisitFixturePlan::TAB_INITIAL_A],
                ],
            ),
        ];

        foreach ($invalidCases as $label => $attempt) {
            $this->assertRejectsWithInvalidArgument($attempt, $label);
        }

        $calculated = $validFixture->calculate();
        $validNumbers = [];
        $counter = 1;
        foreach ($calculated->visits as $visit) {
            foreach ($visit->actionKeys as $actionKey) {
                $validNumbers[$visit->sessionKey][$actionKey] = $counter;
            }
            ++$counter;
        }
        $duplicateNumbers = $validNumbers;
        foreach ($calculated->visits[1]->actionKeys as $actionKey) {
            $duplicateNumbers[$calculated->visits[1]->sessionKey][$actionKey] = 1;
        }
        $splitVisitNumbers = $validNumbers;
        $firstVisitActions = $calculated->visits[0]->actionKeys;
        $splitVisitNumbers[$calculated->visits[0]->sessionKey][$firstVisitActions[1]] = 999;

        $this->assertRejectsWithInvalidArgument(
            static fn () => $calculated->withPublicationBindings(
                0,
                [
                    AnalyticsVisitFixturePlan::SESSION_TAB_RECONNECTS => 1,
                    AnalyticsVisitFixturePlan::SESSION_ACCOUNT_TRANSITIONS => 2,
                ],
                $validNumbers,
            ),
            'zero publishedGeneration',
        );
        $this->assertRejectsWithInvalidArgument(
            static fn () => $calculated->withPublicationBindings(
                1,
                [
                    AnalyticsVisitFixturePlan::SESSION_TAB_RECONNECTS => 1,
                    AnalyticsVisitFixturePlan::SESSION_ACCOUNT_TRANSITIONS => 2,
                ],
                $duplicateNumbers,
            ),
            'duplicate visitNo across visits',
        );
        $this->assertRejectsWithInvalidArgument(
            static fn () => $calculated->withPublicationBindings(
                1,
                [
                    AnalyticsVisitFixturePlan::SESSION_TAB_RECONNECTS => 1,
                    AnalyticsVisitFixturePlan::SESSION_ACCOUNT_TRANSITIONS => 2,
                ],
                $splitVisitNumbers,
            ),
            'inconsistent visitNo within one visit',
        );

        $this->assertDirectoryDoesNotExist($validPlan->journalRoot);
    }

    /**
     * @param list<array<string, mixed>> $records Journal records
     * @return list<int> Ordered record timestamps
     */
    private static function extractRecordTimestamps(array $records): array
    {
        $timestamps = [];
        foreach ($records as $record) {
            if (isset($record[AnalyticsJournalRecord::KEY_TS]) && is_int($record[AnalyticsJournalRecord::KEY_TS])) {
                $timestamps[] = $record[AnalyticsJournalRecord::KEY_TS];
            }
        }

        return $timestamps;
    }

    /**
     * @return array<string, mixed> Compact reconnect visit projection for explicit boundary assertions
     */
    private static function summarizeReconnectVisit(AnalyticsVisitFixtureExpectedVisit $visit): array
    {
        $actionTimestamps = [];
        foreach ($visit->events as $event) {
            if ($event->kind === AnalyticsVisitEventKind::Action) {
                $actionTimestamps[] = $event->ts;
            }
        }

        return [
            'visitKey' => $visit->visitKey,
            'startedTs' => $visit->startedTs,
            'endedTs' => $visit->endedTs,
            'end' => $visit->end,
            'boundary' => $visit->boundary,
            'participantKind' => $visit->participantKind,
            'viewCount' => $visit->viewCount,
            'actionCount' => $visit->actionCount,
            'tabKeys' => $visit->tabKeys,
            'actionTimestamps' => $actionTimestamps,
        ];
    }

    /**
     * @return array<string, mixed> Compact account-transition visit projection
     */
    private static function summarizeTransitionVisit(AnalyticsVisitFixtureExpectedVisit $visit): array
    {
        return [
            'visitKey' => $visit->visitKey,
            'participant' => [
                $visit->participantKind,
                $visit->actorRole,
                $visit->targetRole,
                $visit->userId,
                $visit->subjectUserId,
            ],
            'end' => $visit->end,
            'views' => $visit->viewCount,
            'actions' => $visit->actionCount,
            'events' => array_map(
                static fn (AnalyticsVisitFixtureExpectedEvent $event): array => [
                    $event->kind,
                    $event->pageKey !== null,
                    $event->pageViewKind,
                    $event->actorKind,
                    $event->userId,
                    $event->subjectUserId,
                ],
                $visit->events,
            ),
        ];
    }

    /**
     * @return array<string, mixed> Full comparable snapshot of an expected visit and its events
     */
    private static function snapshotExpectedVisit(AnalyticsVisitFixtureExpectedVisit $visit): array
    {
        return [
            'visitKey' => $visit->visitKey,
            'participantKind' => $visit->participantKind->value,
            'actorRole' => $visit->actorRole,
            'targetRole' => $visit->targetRole,
            'userId' => $visit->userId,
            'subjectUserId' => $visit->subjectUserId,
            'startedTs' => $visit->startedTs,
            'lastPresentTs' => $visit->lastPresentTs,
            'endedByTs' => $visit->endedByTs,
            'endedTs' => $visit->endedTs,
            'end' => $visit->end->name,
            'boundary' => $visit->boundary->name,
            'viewCount' => $visit->viewCount,
            'actionCount' => $visit->actionCount,
            'tabKeys' => $visit->tabKeys,
            'actionKeys' => $visit->actionKeys,
            'events' => array_map(
                static fn (AnalyticsVisitFixtureExpectedEvent $event): array => [
                    'eventKey' => $event->eventKey,
                    'ts' => $event->ts,
                    'kind' => $event->kind->value,
                    'sourceKey' => $event->expectedSourceKey(),
                    'pageKey' => $event->pageKey,
                    'viewNo' => $event->viewNo,
                    'actionKey' => $event->actionKey,
                    'actorKind' => $event->actorKind?->value,
                    'userId' => $event->userId,
                    'subjectUserId' => $event->subjectUserId,
                ],
                $visit->events,
            ),
        ];
    }

    /**
     * @param Closure(): mixed $attempt Operation expected to fail validation
     */
    private function assertRejectsWithInvalidArgument(Closure $attempt, string $label): void
    {
        try {
            $attempt();
        } catch (InvalidArgumentException $exception) {
            $this->assertNotSame('', $exception->getMessage());
            return;
        }

        self::fail("Expected InvalidArgumentException for case: {$label}");
    }

    /**
     * @param ?array<string, string> $entryKeys Optional replacement entry key map
     * @param ?array<string, string> $actionKeys Optional replacement action key map
     */
    private function clonePlanWith(
        AnalyticsVisitFixturePlan $base,
        ?string $scope = null,
        ?string $journalRoot = null,
        ?string $nodeA = null,
        ?string $nodeB = null,
        ?string $nodeAFileName = null,
        ?string $sessionToken = null,
        ?string $rotatedToken = null,
        ?array $entryKeys = null,
        ?array $actionKeys = null,
    ): AnalyticsVisitFixturePlan {
        $effectiveScope = $scope ?? $base->scope;
        $effectiveRoot = $journalRoot ?? (
            $scope !== null ? sys_get_temp_dir() . '/hilos-visit-fixture-' . $scope : $base->journalRoot
        );

        return new AnalyticsVisitFixturePlan(
            scope: $effectiveScope,
            baseTs: $base->baseTs,
            journalRoot: $effectiveRoot,
            nodeA: $nodeA ?? $base->nodeA,
            nodeB: $nodeB ?? $base->nodeB,
            nodeAFileName: $nodeAFileName ?? $base->nodeAFileName,
            nodeBFileName: $base->nodeBFileName,
            runKeyA: $base->runKeyA,
            runKeyB: $base->runKeyB,
            userAgent: $base->userAgent,
            acceptLanguage: $base->acceptLanguage,
            clientIp: $base->clientIp,
            includeTabReconnects: $base->includeTabReconnects,
            includeAccountTransitions: $base->includeAccountTransitions,
            includeTabReturns: $base->includeTabReturns,
            sessionToken: $sessionToken ?? $base->sessionToken,
            rotatedToken: $rotatedToken ?? $base->rotatedToken,
            transitionsSessionToken: $base->transitionsSessionToken,
            userAName: $base->userAName,
            adminBName: $base->adminBName,
            userAId: $base->userAId,
            adminBId: $base->adminBId,
            appSessionAId: $base->appSessionAId,
            appSessionBId: $base->appSessionBId,
            reconnectPageName: $base->reconnectPageName,
            transitionsPageName: $base->transitionsPageName,
            tabAcceptKeys: $base->tabAcceptKeys,
            entryKeys: $entryKeys ?? $base->entryKeys,
            pageKeys: $base->pageKeys,
            pageOpeningKeys: $base->pageOpeningKeys,
            actionKeys: $actionKeys ?? $base->actionKeys,
            actionNames: $base->actionNames,
        );
    }
}
