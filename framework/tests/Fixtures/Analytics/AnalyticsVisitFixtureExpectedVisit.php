<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Analytics;

use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsPresenceCalculator;
use Hilos\Core\Analytics\AnalyticsVisit;
use Hilos\Core\Analytics\AnalyticsVisitBoundary;
use Hilos\Core\Analytics\AnalyticsVisitEnd;
use Hilos\Core\Exception\InvalidArgumentException;

/**
 * Independent expected visit in {@see AnalyticsVisitFixturePlan}, before and after publication binding.
 */
final readonly class AnalyticsVisitFixtureExpectedVisit
{
    /**
     * @param string $visitKey Logical visit identifier within the fixture plan
     * @param string $exampleKey Example identifier owning this visit
     * @param string $sessionKey Logical browser session key within the plan
     * @param string $canonicalSessionToken Surviving browser session token after token rotation
     * @param AnalyticsActionActorKind $participantKind Expected participant kind (guest, account, takeover)
     * @param ?string $actorRole Logical actor role, or null for a guest visit
     * @param ?string $targetRole Logical takeover target role, or null outside takeover
     * @param ?int $userId Expected participant user id, or null for a guest visit
     * @param ?int $subjectUserId Expected takeover target user id, or null outside takeover
     * @param int $startedTs Expected visit start moment in Unix milliseconds
     * @param int $lastPresentTs Expected last proven presence moment in Unix milliseconds
     * @param int $endedByTs Expected upper bound on the visit end in Unix milliseconds
     * @param int $endedTs Expected exact visit end moment in Unix milliseconds
     * @param AnalyticsVisitEnd $end Expected visit end classification for the evaluated coverage
     * @param AnalyticsVisitBoundary $boundary Expected boundary relation to the preceding visit
     * @param int $viewCount Expected attributed page view count
     * @param int $actionCount Expected attributed WebSocket action count
     * @param list<string> $tabKeys Ordered WebSocket accept keys contributing to this visit
     * @param list<string> $actionKeys Ordered source attempt keys in lowercase hex attributed to this visit
     * @param list<AnalyticsVisitFixtureExpectedEvent> $events Ordered expected events in this visit
     * @param ?int $browserSessionId Bound persisted browser session id after publication, or null before binding
     * @param ?int $visitNo Bound positive visit number after publication, or null before binding
     * @param ?int $publishedGeneration Bound published generation after publication, or null before binding
     */
    public function __construct(
        public string $visitKey,
        public string $exampleKey,
        public string $sessionKey,
        public string $canonicalSessionToken,
        public AnalyticsActionActorKind $participantKind,
        public ?string $actorRole,
        public ?string $targetRole,
        public ?int $userId,
        public ?int $subjectUserId,
        public int $startedTs,
        public int $lastPresentTs,
        public int $endedByTs,
        public int $endedTs,
        public AnalyticsVisitEnd $end,
        public AnalyticsVisitBoundary $boundary,
        public int $viewCount,
        public int $actionCount,
        public array $tabKeys,
        public array $actionKeys,
        public array $events,
        public ?int $browserSessionId = null,
        public ?int $visitNo = null,
        public ?int $publishedGeneration = null,
    ) {
    }

    /**
     * @param ?int $coveredThroughTs Inclusive settled coverage moment in Unix milliseconds, or null
     * @param bool $isFollowedInSession Whether another visit follows in the same browser session
     * @return self Copy with its end state evaluated for the given coverage
     */
    public function withCoveredThrough(?int $coveredThroughTs, bool $isFollowedInSession): self
    {
        $end = $this->end;
        if ($end !== AnalyticsVisitEnd::IDENTITY_CHANGE) {
            $end = $isFollowedInSession
                || ($coveredThroughTs !== null && $coveredThroughTs - $this->endedTs >= AnalyticsPresenceCalculator::RECONNECT_WINDOW_MS)
                ? AnalyticsVisitEnd::CLOSED
                : AnalyticsVisitEnd::PROVISIONAL;
        }

        return new self(
            visitKey: $this->visitKey,
            exampleKey: $this->exampleKey,
            sessionKey: $this->sessionKey,
            canonicalSessionToken: $this->canonicalSessionToken,
            participantKind: $this->participantKind,
            actorRole: $this->actorRole,
            targetRole: $this->targetRole,
            userId: $this->userId,
            subjectUserId: $this->subjectUserId,
            startedTs: $this->startedTs,
            lastPresentTs: $this->lastPresentTs,
            endedByTs: $this->endedByTs,
            endedTs: $this->endedTs,
            end: $end,
            boundary: $this->boundary,
            viewCount: $this->viewCount,
            actionCount: $this->actionCount,
            tabKeys: $this->tabKeys,
            actionKeys: $this->actionKeys,
            events: $this->events,
            browserSessionId: $this->browserSessionId,
            visitNo: $this->visitNo,
            publishedGeneration: $this->publishedGeneration,
        );
    }

    /**
     * @param int $userAId Persisted user id for logical role A
     * @param int $adminBId Persisted user id for logical administrator role B
     * @return self Copy with participant and event roles resolved to the given user ids
     */
    public function withResolvedUsers(int $userAId, int $adminBId): self
    {
        AnalyticsVisitFixturePlan::assertDistinctPositiveUsers($userAId, $adminBId);

        $resolvedUserId = match ($this->actorRole) {
            null => null,
            AnalyticsVisitFixturePlan::ROLE_USER_A => $userAId,
            AnalyticsVisitFixturePlan::ROLE_ADMIN_B => $adminBId,
            default => throw new InvalidArgumentException("Unknown visit actor role: {$this->actorRole}"),
        };
        $resolvedTargetId = match ($this->targetRole) {
            null => null,
            AnalyticsVisitFixturePlan::ROLE_USER_A => $userAId,
            AnalyticsVisitFixturePlan::ROLE_ADMIN_B => $adminBId,
            default => throw new InvalidArgumentException("Unknown visit target role: {$this->targetRole}"),
        };

        $events = [];
        foreach ($this->events as $event) {
            $events[] = $event->withResolvedUsers($userAId, $adminBId);
        }

        return new self(
            visitKey: $this->visitKey,
            exampleKey: $this->exampleKey,
            sessionKey: $this->sessionKey,
            canonicalSessionToken: $this->canonicalSessionToken,
            participantKind: $this->participantKind,
            actorRole: $this->actorRole,
            targetRole: $this->targetRole,
            userId: $resolvedUserId,
            subjectUserId: $resolvedTargetId,
            startedTs: $this->startedTs,
            lastPresentTs: $this->lastPresentTs,
            endedByTs: $this->endedByTs,
            endedTs: $this->endedTs,
            end: $this->end,
            boundary: $this->boundary,
            viewCount: $this->viewCount,
            actionCount: $this->actionCount,
            tabKeys: $this->tabKeys,
            actionKeys: $this->actionKeys,
            events: $events,
            browserSessionId: $this->browserSessionId,
            visitNo: $this->visitNo,
            publishedGeneration: $this->publishedGeneration,
        );
    }

    /**
     * @param int $browserSessionId Positive persisted browser session id
     * @param int $visitNo Positive published visit number
     * @param int $publishedGeneration Positive published generation
     * @return self Copy carrying the bound publication coordinates
     */
    public function withPublication(int $browserSessionId, int $visitNo, int $publishedGeneration): self
    {
        if ($browserSessionId <= 0 || $visitNo <= 0 || $publishedGeneration <= 0) {
            throw new InvalidArgumentException('Published session id, visit number and generation must be positive integers');
        }

        return new self(
            visitKey: $this->visitKey,
            exampleKey: $this->exampleKey,
            sessionKey: $this->sessionKey,
            canonicalSessionToken: $this->canonicalSessionToken,
            participantKind: $this->participantKind,
            actorRole: $this->actorRole,
            targetRole: $this->targetRole,
            userId: $this->userId,
            subjectUserId: $this->subjectUserId,
            startedTs: $this->startedTs,
            lastPresentTs: $this->lastPresentTs,
            endedByTs: $this->endedByTs,
            endedTs: $this->endedTs,
            end: $this->end,
            boundary: $this->boundary,
            viewCount: $this->viewCount,
            actionCount: $this->actionCount,
            tabKeys: $this->tabKeys,
            actionKeys: $this->actionKeys,
            events: $this->events,
            browserSessionId: $browserSessionId,
            visitNo: $visitNo,
            publishedGeneration: $publishedGeneration,
        );
    }

    /**
     * @param AnalyticsVisit $visit Calculated visit at the matching position
     * @return ?string Mismatch reason, or null when the visit and all its events match
     */
    public function describeMismatch(AnalyticsVisit $visit): ?string
    {
        if ($visit->participant === null
            || $visit->participant->kind !== $this->participantKind
            || $visit->participant->userId !== $this->userId
            || $visit->participant->subjectUserId !== $this->subjectUserId
        ) {
            return "Visit {$this->visitKey} participant does not match expectation";
        }
        if ($visit->startedTs !== $this->startedTs
            || $visit->lastPresentTs !== $this->lastPresentTs
            || $visit->endedByTs !== $this->endedByTs
            || $visit->endedTs !== $this->endedTs
        ) {
            return "Visit {$this->visitKey} interval bounds do not match expectation";
        }
        if ($visit->end !== $this->end) {
            return "Visit {$this->visitKey} end expected {$this->end->name}, got {$visit->end->name}";
        }
        if ($visit->boundary !== $this->boundary) {
            return "Visit {$this->visitKey} boundary expected {$this->boundary->name}, got {$visit->boundary->name}";
        }
        if ($visit->hasUndecidedSuccessor || $visit->incomplete || $visit->participantUndecided) {
            return "Visit {$this->visitKey} carried unexpected dispute or incomplete flags";
        }
        if ($visit->viewCount !== $this->viewCount || $visit->actionCount !== $this->actionCount) {
            return "Visit {$this->visitKey} counts expected ({$this->viewCount}, {$this->actionCount}),"
                . " got ({$visit->viewCount}, {$visit->actionCount})";
        }
        if (count($visit->segments) !== count($this->tabKeys)) {
            return "Visit {$this->visitKey} segment count expected " . count($this->tabKeys) . ', got ' . count($visit->segments);
        }

        $actualEvents = iterator_to_array($visit, false);
        if (count($actualEvents) !== count($this->events)) {
            return "Visit {$this->visitKey} event count expected " . count($this->events) . ', got ' . count($actualEvents);
        }
        foreach ($this->events as $index => $expectedEvent) {
            $mismatch = $expectedEvent->describeMismatch($actualEvents[$index]);
            if ($mismatch !== null) {
                return "Visit {$this->visitKey}: {$mismatch}";
            }
        }

        return null;
    }
}
