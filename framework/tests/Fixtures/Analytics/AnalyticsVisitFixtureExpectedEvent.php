<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Analytics;

use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsPageViewKind;
use Hilos\Core\Analytics\AnalyticsVisitEvent;
use Hilos\Core\Analytics\AnalyticsVisitEventKind;
use Hilos\Core\Exception\InvalidArgumentException;

/**
 * Independent expected event in a logical visit of {@see AnalyticsVisitFixturePlan}.
 *
 * Captures source order, connection/page links, logical roles, resolved user identifiers, and
 * canonical source keys without reading from {@see AnalyticsVisitEvent} builders or UI readers.
 */
final readonly class AnalyticsVisitFixtureExpectedEvent
{
    /**
     * @param string $eventKey Logical event identifier within the fixture plan
     * @param int $ts Expected source moment in Unix milliseconds
     * @param AnalyticsVisitEventKind $kind Expected calculator event kind
     * @param ?string $nodeId Node whose journal file carries the source record
     * @param ?string $tabKey WebSocket accept key for connection-bound events, or null for boundaries
     * @param ?string $entryKey Arrival entry key of the connection in lowercase hex, or null for boundaries
     * @param ?string $pageKey Page session key in lowercase hex, or null when absent
     * @param ?string $pageOpeningKey Shared page opening key in lowercase hex, or null for non-view events
     * @param ?string $pageName Page name, or null when no page matches
     * @param ?int $viewNo Zero-based view number in the physical page session, or null for non-view events
     * @param ?AnalyticsPageViewKind $pageViewKind View kind for page open/update events, or null otherwise
     * @param ?string $actionKey Source attempt key in lowercase hex for actions, or null otherwise
     * @param ?string $actionName Action name for actions, or null otherwise
     * @param ?AnalyticsActionActorKind $actorKind Proven actor kind for actions, or null otherwise
     * @param ?string $actorRole Logical actor role, or null for guest and view events
     * @param ?string $targetRole Logical takeover target role, or null outside takeover
     * @param ?int $userId Expected authenticated user id, or null for guest and view events
     * @param ?int $subjectUserId Expected takeover target user id, or null outside takeover
     * @param ?int $applicationSessionId Expected application session id on identity boundaries, or null otherwise
     * @param int $occurrence Expected zero-based occurrence for identical unnamed tuples
     * @param int $positionInMillisecond Expected zero-based session-wide position at the source millisecond
     */
    public function __construct(
        public string $eventKey,
        public int $ts,
        public AnalyticsVisitEventKind $kind,
        public ?string $nodeId,
        public ?string $tabKey,
        public ?string $entryKey,
        public ?string $pageKey,
        public ?string $pageOpeningKey,
        public ?string $pageName,
        public ?int $viewNo,
        public ?AnalyticsPageViewKind $pageViewKind,
        public ?string $actionKey,
        public ?string $actionName,
        public ?AnalyticsActionActorKind $actorKind,
        public ?string $actorRole,
        public ?string $targetRole,
        public ?int $userId,
        public ?int $subjectUserId,
        public ?int $applicationSessionId,
        public int $occurrence = 0,
        public int $positionInMillisecond = 0,
    ) {
    }

    /**
     * @param string $eventKey Logical event identifier
     * @param int $ts Source moment in Unix milliseconds
     * @param string $nodeId Node carrying the page opening
     * @param string $tabKey WebSocket accept key
     * @param string $entryKey Browser entry key of the tab
     * @param string $pageKey Physical page session key
     * @param string $pageOpeningKey Logical page opening key
     * @param string $pageName Opened page name
     * @return self Expected page-open view event
     */
    public static function pageOpen(
        string $eventKey,
        int $ts,
        string $nodeId,
        string $tabKey,
        string $entryKey,
        string $pageKey,
        string $pageOpeningKey,
        string $pageName,
    ): self {
        return new self(
            eventKey: $eventKey,
            ts: $ts,
            kind: AnalyticsVisitEventKind::PageOpen,
            nodeId: $nodeId,
            tabKey: $tabKey,
            entryKey: $entryKey,
            pageKey: $pageKey,
            pageOpeningKey: $pageOpeningKey,
            pageName: $pageName,
            viewNo: 0,
            pageViewKind: AnalyticsPageViewKind::Open,
            actionKey: null,
            actionName: null,
            actorKind: null,
            actorRole: null,
            targetRole: null,
            userId: null,
            subjectUserId: null,
            applicationSessionId: null,
        );
    }

    /**
     * @param string $eventKey Logical event identifier
     * @param int $ts Source moment in Unix milliseconds
     * @param string $nodeId Node carrying the page update
     * @param string $tabKey WebSocket accept key
     * @param string $entryKey Browser entry key of the tab
     * @param string $pageKey Physical page session key
     * @param string $pageOpeningKey Logical page opening key
     * @param string $pageName Updated page name
     * @param int $viewNo Positive view number within the page session
     * @return self Expected parameter-change view event
     */
    public static function pageChange(
        string $eventKey,
        int $ts,
        string $nodeId,
        string $tabKey,
        string $entryKey,
        string $pageKey,
        string $pageOpeningKey,
        string $pageName,
        int $viewNo,
    ): self {
        return new self(
            eventKey: $eventKey,
            ts: $ts,
            kind: AnalyticsVisitEventKind::PageUpdate,
            nodeId: $nodeId,
            tabKey: $tabKey,
            entryKey: $entryKey,
            pageKey: $pageKey,
            pageOpeningKey: $pageOpeningKey,
            pageName: $pageName,
            viewNo: $viewNo,
            pageViewKind: AnalyticsPageViewKind::Change,
            actionKey: null,
            actionName: null,
            actorKind: null,
            actorRole: null,
            targetRole: null,
            userId: null,
            subjectUserId: null,
            applicationSessionId: null,
        );
    }

    /**
     * @param string $eventKey Logical event identifier
     * @param int $ts Source moment in Unix milliseconds
     * @param string $nodeId Node carrying the attempt
     * @param string $tabKey WebSocket accept key
     * @param string $entryKey Browser entry key of the tab
     * @param ?string $pageKey Captured page session key, or null when no page was open
     * @param ?string $pageName Matching page name on the tab, or null when no page was open
     * @param string $actionKey Source attempt key in lowercase hex
     * @param string $actionName Attempted action name
     * @param AnalyticsActionActorKind $actorKind Proven actor kind at acceptance
     * @param ?string $actorRole Logical actor role for authenticated attempts
     * @param ?string $targetRole Logical target role during takeover attempts
     * @param ?int $userId Resolved actor user id, or null for guest attempts
     * @param ?int $subjectUserId Resolved takeover target user id, or null outside takeover
     * @return self Expected action attempt event
     */
    public static function action(
        string $eventKey,
        int $ts,
        string $nodeId,
        string $tabKey,
        string $entryKey,
        ?string $pageKey,
        ?string $pageName,
        string $actionKey,
        string $actionName,
        AnalyticsActionActorKind $actorKind,
        ?string $actorRole = null,
        ?string $targetRole = null,
        ?int $userId = null,
        ?int $subjectUserId = null,
    ): self {
        return new self(
            eventKey: $eventKey,
            ts: $ts,
            kind: AnalyticsVisitEventKind::Action,
            nodeId: $nodeId,
            tabKey: $tabKey,
            entryKey: $entryKey,
            pageKey: $pageKey,
            pageOpeningKey: null,
            pageName: $pageName,
            viewNo: null,
            pageViewKind: null,
            actionKey: $actionKey,
            actionName: $actionName,
            actorKind: $actorKind,
            actorRole: $actorRole,
            targetRole: $targetRole,
            userId: $userId,
            subjectUserId: $subjectUserId,
            applicationSessionId: null,
        );
    }

    /**
     * @param string $eventKey Logical event identifier
     * @param int $ts Source moment in Unix milliseconds
     * @param AnalyticsVisitEventKind $kind Sign-in, sign-out, takeover-start or takeover-stop kind
     * @param string $nodeId Node carrying the person event
     * @param string $actorRole Logical role of the authenticated actor
     * @param ?string $targetRole Logical role of the takeover target, or null
     * @param int $userId Resolved authenticated actor user id
     * @param ?int $subjectUserId Resolved takeover target user id, or null
     * @param int $applicationSessionId Application session id of the transition
     * @return self Expected identity boundary event
     */
    public static function boundary(
        string $eventKey,
        int $ts,
        AnalyticsVisitEventKind $kind,
        string $nodeId,
        string $actorRole,
        ?string $targetRole,
        int $userId,
        ?int $subjectUserId,
        int $applicationSessionId,
    ): self {
        return new self(
            eventKey: $eventKey,
            ts: $ts,
            kind: $kind,
            nodeId: $nodeId,
            tabKey: null,
            entryKey: null,
            pageKey: null,
            pageOpeningKey: null,
            pageName: null,
            viewNo: null,
            pageViewKind: null,
            actionKey: null,
            actionName: null,
            actorKind: null,
            actorRole: $actorRole,
            targetRole: $targetRole,
            userId: $userId,
            subjectUserId: $subjectUserId,
            applicationSessionId: $applicationSessionId,
        );
    }

    /**
     * @return string Expected source key produced for this event
     */
    public function expectedSourceKey(): string
    {
        return match ($this->kind) {
            AnalyticsVisitEventKind::Action => (string)$this->actionKey,
            AnalyticsVisitEventKind::PageOpen,
            AnalyticsVisitEventKind::PageUpdate => $this->pageKey . ':' . $this->viewNo,
            AnalyticsVisitEventKind::SignIn,
            AnalyticsVisitEventKind::SignOut,
            AnalyticsVisitEventKind::TakeoverStart,
            AnalyticsVisitEventKind::TakeoverStop => implode(':', [
                $this->ts,
                $this->kind->value,
                $this->applicationSessionId,
                $this->userId,
                $this->subjectUserId,
            ]),
        };
    }

    /**
     * @param int $userAId Persisted user id for logical role A
     * @param int $adminBId Persisted user id for logical administrator role B
     * @return self Copy with logical roles resolved to the given user ids
     */
    public function withResolvedUsers(int $userAId, int $adminBId): self
    {
        AnalyticsVisitFixturePlan::assertDistinctPositiveUsers($userAId, $adminBId);

        return new self(
            eventKey: $this->eventKey,
            ts: $this->ts,
            kind: $this->kind,
            nodeId: $this->nodeId,
            tabKey: $this->tabKey,
            entryKey: $this->entryKey,
            pageKey: $this->pageKey,
            pageOpeningKey: $this->pageOpeningKey,
            pageName: $this->pageName,
            viewNo: $this->viewNo,
            pageViewKind: $this->pageViewKind,
            actionKey: $this->actionKey,
            actionName: $this->actionName,
            actorKind: $this->actorKind,
            actorRole: $this->actorRole,
            targetRole: $this->targetRole,
            userId: self::resolveRole($this->actorRole, $userAId, $adminBId),
            subjectUserId: self::resolveRole($this->targetRole, $userAId, $adminBId),
            applicationSessionId: $this->applicationSessionId,
            occurrence: $this->occurrence,
            positionInMillisecond: $this->positionInMillisecond,
        );
    }

    /**
     * @param AnalyticsVisitEvent $event Calculated event at the matching position
     * @return ?string Mismatch reason, or null when every field matches
     */
    public function describeMismatch(AnalyticsVisitEvent $event): ?string
    {
        $fact = $event->fact;
        if ($fact->ts !== $this->ts) {
            return "Event {$this->eventKey} ts expected {$this->ts}, got {$fact->ts}";
        }
        if ($fact->kind !== $this->kind) {
            return "Event {$this->eventKey} kind expected {$this->kind->value}, got {$fact->kind->value}";
        }
        if ($event->sourceKey !== $this->expectedSourceKey()) {
            return "Event {$this->eventKey} sourceKey expected {$this->expectedSourceKey()}, got {$event->sourceKey}";
        }
        if ($event->occurrence !== $this->occurrence) {
            return "Event {$this->eventKey} occurrence expected {$this->occurrence}, got {$event->occurrence}";
        }
        if ($event->positionInMillisecond !== $this->positionInMillisecond) {
            return "Event {$this->eventKey} position expected {$this->positionInMillisecond}, got {$event->positionInMillisecond}";
        }
        if ($fact->pageKey !== $this->pageKey || $fact->pageOpeningKey !== $this->pageOpeningKey || $fact->pageName !== $this->pageName) {
            return "Event {$this->eventKey} page fields do not match expectation";
        }
        if ($fact->viewNo !== $this->viewNo) {
            return "Event {$this->eventKey} viewNo does not match expectation";
        }
        if ($fact->actionKey !== $this->actionKey || $fact->actionName !== $this->actionName) {
            return "Event {$this->eventKey} action fields do not match expectation";
        }

        if ($this->kind === AnalyticsVisitEventKind::Action) {
            if ($fact->userId !== null || $fact->subjectUserId !== null || $fact->sessionId !== null) {
                return "Action event {$this->eventKey} carried boundary identity fields";
            }
            if ($fact->participant?->kind !== $this->actorKind
                || $fact->participant?->userId !== $this->userId
                || $fact->participant?->subjectUserId !== $this->subjectUserId
            ) {
                return "Action event {$this->eventKey} participant does not match expectation";
            }
            if ($fact->hasPageMatch !== ($this->pageKey !== null) || $fact->isConnectionOpeningProven !== true) {
                return "Action event {$this->eventKey} connection/page flags do not match expectation";
            }

            return null;
        }

        if ($this->kind === AnalyticsVisitEventKind::PageOpen || $this->kind === AnalyticsVisitEventKind::PageUpdate) {
            if ($fact->participant !== null || $fact->userId !== null || $fact->subjectUserId !== null || $fact->sessionId !== null) {
                return "View event {$this->eventKey} carried unexpected actor fields";
            }
            if ($fact->isConnectionOpeningProven !== true || $fact->isPageSessionOpening !== ($this->viewNo === 0)) {
                return "View event {$this->eventKey} opening flags do not match expectation";
            }

            return null;
        }

        if ($fact->participant !== null
            || $fact->sessionId !== $this->applicationSessionId
            || $fact->userId !== $this->userId
            || $fact->subjectUserId !== $this->subjectUserId
        ) {
            return "Boundary event {$this->eventKey} identity fields do not match expectation";
        }

        return null;
    }

    private static function resolveRole(?string $role, int $userAId, int $adminBId): ?int
    {
        return match ($role) {
            null => null,
            AnalyticsVisitFixturePlan::ROLE_USER_A => $userAId,
            AnalyticsVisitFixturePlan::ROLE_ADMIN_B => $adminBId,
            default => throw new InvalidArgumentException("Unknown fixture actor role: {$role}"),
        };
    }
}
