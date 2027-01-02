<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Analytics;

use Hilos\Core\Analytics\AnalyticsPresenceCalculator;
use Hilos\Core\Analytics\AnalyticsVisitCalculator;
use Hilos\Core\Analytics\AnalyticsVisitTimeline;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Database\View\Collection\AnalyticsVisitEvents;
use Hilos\Database\View\Collection\AnalyticsVisitSnapshots;
use LogicException;

/**
 * Verified expectations and optional publication bindings for {@see AnalyticsVisitFixturePlan}.
 *
 * `calculate()` feeds the plan's journal-derived connection evidence and facts into
 * {@see AnalyticsPresenceCalculator} and {@see AnalyticsVisitCalculator}, compares every visit and
 * event against the plan's independent specification, and never reads `AnalyticsSectionReader`.
 */
final readonly class AnalyticsVisitFixtureResult
{
    /**
     * @param AnalyticsVisitFixturePlan $plan Verified fixture plan
     * @param ?int $coveredThroughTs Inclusive coverage moment used for this result, or null
     * @param array<string, int> $userIdsByRole User ids indexed by logical role constant
     * @param list<AnalyticsVisitFixtureExpectedVisit> $visits Verified expected visits in plan order
     * @param array<string, AnalyticsVisitTimeline> $timelinesBySession Calculated timelines by logical session key
     * @param ?int $publishedGeneration Bound published generation, or null before publication binding
     * @param array<string, int> $browserSessionIds Bound persisted browser session ids by logical session key
     */
    public function __construct(
        public AnalyticsVisitFixturePlan $plan,
        public ?int $coveredThroughTs,
        public array $userIdsByRole,
        public array $visits,
        public array $timelinesBySession,
        public ?int $publishedGeneration = null,
        public array $browserSessionIds = [],
    ) {
    }

    /**
     * Runs presence and visit calculation on the plan and verifies full agreement with expectations.
     *
     * @param AnalyticsVisitFixturePlan $plan Fixture plan to evaluate
     * @param ?int $coveredThroughTs Inclusive settled coverage moment in Unix milliseconds, or null
     * @param array<mixed> $nodeOrder Empty for `[nodeA, nodeB]`, or a validated permutation
     * @param bool $reverseEvidence Whether to reverse connection and fact input arrays before calculation
     * @return self Verified calculation result
     */
    public static function calculate(
        AnalyticsVisitFixturePlan $plan,
        ?int $coveredThroughTs = null,
        array $nodeOrder = [],
        bool $reverseEvidence = false,
    ): self {
        AnalyticsVisitFixturePlan::assertValidCoveredThrough($coveredThroughTs);

        $evidenceBySession = $plan->extractSessionEvidence($nodeOrder);
        $presenceCalculator = new AnalyticsPresenceCalculator();
        $visitCalculator = new AnalyticsVisitCalculator();

        $expectedVisits = $plan->expectedVisits($coveredThroughTs);
        $expectedBySession = [];
        foreach ($expectedVisits as $visit) {
            $expectedBySession[$visit->sessionKey][] = $visit;
        }

        $timelinesBySession = [];
        foreach ($plan->enabledSessionKeys() as $sessionKey) {
            $sessionEvidence = $evidenceBySession[$sessionKey];
            $connections = $sessionEvidence['connections'];
            $facts = $sessionEvidence['facts'];
            if ($reverseEvidence) {
                $connections = array_reverse($connections);
                $facts = array_reverse($facts);
            }

            $presence = $presenceCalculator->calculate(
                $sessionEvidence['browserSessionId'],
                $coveredThroughTs,
                ...$connections,
            );
            $timeline = $visitCalculator->calculate($presence, ...$facts);
            if ($timeline->incomplete) {
                throw new LogicException("Fixture session {$sessionKey} unexpectedly produced an incomplete timeline");
            }
            $unassigned = iterator_to_array($timeline->unassignedFacts(), false);
            if ($unassigned !== []) {
                throw new LogicException("Fixture session {$sessionKey} unexpectedly produced unassigned facts");
            }

            $actualVisits = iterator_to_array($timeline, false);
            $sessionExpected = $expectedBySession[$sessionKey] ?? [];
            if (count($actualVisits) !== count($sessionExpected)) {
                throw new LogicException(
                    "Fixture session {$sessionKey} expected " . count($sessionExpected) . ' visits, got ' . count($actualVisits),
                );
            }
            foreach ($sessionExpected as $index => $expectedVisit) {
                $mismatch = $expectedVisit->describeMismatch($actualVisits[$index]);
                if ($mismatch !== null) {
                    throw new LogicException($mismatch);
                }
            }

            $timelinesBySession[$sessionKey] = $timeline;
        }

        return new self(
            plan: $plan,
            coveredThroughTs: $coveredThroughTs,
            userIdsByRole: $plan->userIdsByRole(),
            visits: $expectedVisits,
            timelinesBySession: $timelinesBySession,
        );
    }

    /**
     * @param string $exampleKey One of the `AnalyticsVisitFixturePlan::EXAMPLE_*` constants
     * @return list<AnalyticsVisitFixtureExpectedVisit> Expected visits belonging to that example
     */
    public function visitsForExample(string $exampleKey): array
    {
        $filtered = [];
        foreach ($this->visits as $visit) {
            if ($visit->exampleKey === $exampleKey) {
                $filtered[] = $visit;
            }
        }

        return $filtered;
    }

    /**
     * @param string $sessionKey One of the `AnalyticsVisitFixturePlan::SESSION_*` constants
     * @return list<AnalyticsVisitFixtureExpectedVisit> Expected visits belonging to that browser session
     */
    public function visitsForSession(string $sessionKey): array
    {
        $filtered = [];
        foreach ($this->visits as $visit) {
            if ($visit->sessionKey === $sessionKey) {
                $filtered[] = $visit;
            }
        }

        return $filtered;
    }

    /**
     * @param string $visitKey Logical visit key constant from {@see AnalyticsVisitFixturePlan}
     * @return AnalyticsVisitFixtureExpectedVisit Matching expected visit
     */
    public function visit(string $visitKey): AnalyticsVisitFixtureExpectedVisit
    {
        foreach ($this->visits as $visit) {
            if ($visit->visitKey === $visitKey) {
                return $visit;
            }
        }

        throw new InvalidArgumentException("Unknown fixture visit key: {$visitKey}");
    }

    /**
     * @param string $role Logical role constant from {@see AnalyticsVisitFixturePlan}
     * @return int Resolved positive user id for that role
     */
    public function userIdForRole(string $role): int
    {
        if (!isset($this->userIdsByRole[$role])) {
            throw new InvalidArgumentException("Unknown fixture role: {$role}");
        }

        return $this->userIdsByRole[$role];
    }

    /**
     * @param int $userAId Persisted user id for logical role A
     * @param int $adminBId Persisted user id for logical administrator role B
     * @return self Recalculated result with roles resolved to the persisted user ids
     */
    public function withResolvedUsers(int $userAId, int $adminBId): self
    {
        return self::calculate($this->plan->withResolvedUsers($userAId, $adminBId), $this->coveredThroughTs);
    }

    /**
     * Binds published session ids, visit numbers and generation from action-key lookups.
     *
     * Requires complete action-key correspondence, a single positive visit number per expected
     * visit, and distinct positive visit numbers across all distinct visits.
     *
     * @param int $publishedGeneration Positive published generation
     * @param array<string, int> $browserSessionIds Persisted browser session id by logical session key
     * @param array<string, array<string, int>> $visitNumbersBySession Map of `sessionKey => [actionKey => visitNo]`
     * @return self Copy carrying verified publication bindings on every expected visit
     */
    public function withPublicationBindings(
        int $publishedGeneration,
        array $browserSessionIds,
        array $visitNumbersBySession,
    ): self {
        if ($publishedGeneration <= 0) {
            throw new InvalidArgumentException('publishedGeneration must be a positive integer');
        }

        $enabledSessions = $this->plan->enabledSessionKeys();
        $normalizedSessionIds = [];
        $seenSessionIds = [];
        foreach ($enabledSessions as $sessionKey) {
            $browserSessionId = $browserSessionIds[$sessionKey] ?? null;
            if (!is_int($browserSessionId) || $browserSessionId <= 0) {
                throw new InvalidArgumentException("Missing positive browserSessionId for session {$sessionKey}");
            }
            if (isset($seenSessionIds[$browserSessionId])) {
                throw new InvalidArgumentException('Distinct fixture browser sessions must resolve to distinct browserSessionIds');
            }
            $seenSessionIds[$browserSessionId] = true;
            $normalizedSessionIds[$sessionKey] = $browserSessionId;
        }
        if (count($browserSessionIds) !== count($enabledSessions)) {
            throw new InvalidArgumentException('Unexpected browserSessionIds entry outside enabled fixture sessions');
        }

        $boundVisits = [];
        $usedVisitNumbers = [];
        $consumedActionKeysBySession = [];
        foreach ($this->visits as $visit) {
            $sessionActionMap = $visitNumbersBySession[$visit->sessionKey] ?? null;
            if (!is_array($sessionActionMap)) {
                throw new InvalidArgumentException("Missing visitNumbers map for session {$visit->sessionKey}");
            }
            if ($visit->actionKeys === []) {
                throw new LogicException("Expected visit {$visit->visitKey} has no action keys to bind visitNo");
            }

            $resolvedVisitNo = null;
            foreach ($visit->actionKeys as $actionKey) {
                $candidateNo = $sessionActionMap[$actionKey] ?? null;
                if (!is_int($candidateNo) || $candidateNo <= 0) {
                    throw new InvalidArgumentException("Missing positive visitNo for action {$actionKey} in {$visit->visitKey}");
                }
                if ($resolvedVisitNo === null) {
                    $resolvedVisitNo = $candidateNo;
                } elseif ($resolvedVisitNo !== $candidateNo) {
                    throw new InvalidArgumentException("Actions of {$visit->visitKey} mapped to multiple visit numbers");
                }
                $consumedActionKeysBySession[$visit->sessionKey][$actionKey] = true;
            }

            if ($resolvedVisitNo === null || isset($usedVisitNumbers[$resolvedVisitNo])) {
                throw new InvalidArgumentException("Duplicate visitNo {$resolvedVisitNo} across distinct expected visits");
            }
            $usedVisitNumbers[$resolvedVisitNo] = true;

            $boundVisits[] = $visit->withPublication(
                $normalizedSessionIds[$visit->sessionKey],
                $resolvedVisitNo,
                $publishedGeneration,
            );
        }

        foreach ($enabledSessions as $sessionKey) {
            $provided = $visitNumbersBySession[$sessionKey] ?? [];
            $consumed = $consumedActionKeysBySession[$sessionKey] ?? [];
            if (count($provided) !== count($consumed)) {
                throw new InvalidArgumentException("Unmatched action keys remained in visitNumbers for session {$sessionKey}");
            }
        }

        return new self(
            plan: $this->plan,
            coveredThroughTs: $this->coveredThroughTs,
            userIdsByRole: $this->userIdsByRole,
            visits: $boundVisits,
            timelinesBySession: $this->timelinesBySession,
            publishedGeneration: $publishedGeneration,
            browserSessionIds: $normalizedSessionIds,
        );
    }

    /**
     * Reads visible session snapshots and action visit numbers from ORM collections and binds them.
     *
     * @param int $publishedGeneration Accepted published generation
     * @param array<string, int> $browserSessionIds Persisted browser session id by logical session key
     * @param AnalyticsVisitSnapshots $snapshots Mounted visit snapshots collection
     * @param AnalyticsVisitEvents $events Mounted visit events collection
     * @return self Copy carrying verified publication bindings from the published snapshot
     */
    public function bindPublishedVisits(
        int $publishedGeneration,
        array $browserSessionIds,
        AnalyticsVisitSnapshots $snapshots,
        AnalyticsVisitEvents $events,
    ): self {
        if ($publishedGeneration <= 0) {
            throw new InvalidArgumentException('publishedGeneration must be a positive integer');
        }

        $visitNumbersBySession = [];
        foreach ($this->plan->enabledSessionKeys() as $sessionKey) {
            $browserSessionId = $browserSessionIds[$sessionKey] ?? null;
            if (!is_int($browserSessionId) || $browserSessionId <= 0) {
                throw new InvalidArgumentException("Missing positive browserSessionId for session {$sessionKey}");
            }
            $snapshot = $snapshots->forSession($browserSessionId, $publishedGeneration);
            if ($snapshot === null) {
                throw new InvalidArgumentException(
                    "No visible visit snapshot for browserSessionId {$browserSessionId} at generation {$publishedGeneration}",
                );
            }

            $actionKeys = [];
            foreach ($this->visitsForSession($sessionKey) as $visit) {
                array_push($actionKeys, ...$visit->actionKeys);
            }
            $visitNumbersBySession[$sessionKey] = $events->visitNumbers($snapshot->id, ...$actionKeys);
        }

        return $this->withPublicationBindings($publishedGeneration, $browserSessionIds, $visitNumbersBySession);
    }
}
