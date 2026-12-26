<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Core\Exception\InvalidArgumentException;

/** An identity boundary, page view or action attempt as seen by the visit calculator. */
final readonly class AnalyticsVisitFact
{
    private function __construct(
        public int $browserSessionId,
        public int $ts,
        public AnalyticsVisitEventKind $kind,
        public ?int $sessionId = null,
        public ?int $userId = null,
        public ?int $subjectUserId = null,
        public ?string $pageKey = null,
        public ?int $viewNo = null,
        public ?string $pageOpeningKey = null,
        public ?string $pageName = null,
        public ?string $actionKey = null,
        public ?string $actionName = null,
        public ?AnalyticsVisitParticipant $participant = null,
        public bool $hasActorConflict = false,
        public bool $hasPageMatch = false,
        public ?bool $isConnectionOpeningProven = null,
        public bool $isPageSessionOpening = false,
    ) {
    }

    /**
     * @param int $browserSessionId Resolved browser session
     * @param int $ts Source moment in Unix milliseconds
     * @param AnalyticsVisitEventKind $kind Sign-in, sign-out or takeover boundary
     * @param ?int $sessionId Application session id, if recorded
     * @param int $userId Authenticated actor
     * @param ?int $subjectUserId Account under takeover, if recorded
     * @return self Identity boundary
     * @throws InvalidArgumentException When the kind is not an identity boundary
     */
    public static function boundary(
        int $browserSessionId,
        int $ts,
        AnalyticsVisitEventKind $kind,
        ?int $sessionId,
        int $userId,
        ?int $subjectUserId,
    ): self {
        if ($kind === AnalyticsVisitEventKind::Action || $kind === AnalyticsVisitEventKind::PageOpen
            || $kind === AnalyticsVisitEventKind::PageUpdate
        ) {
            throw new InvalidArgumentException('Visit boundary requires a sign-in, sign-out or takeover');
        }

        return new self($browserSessionId, $ts, $kind, $sessionId, $userId, $subjectUserId);
    }

    /**
     * @param int $browserSessionId Resolved browser session
     * @param int $ts Source moment in Unix milliseconds
     * @param AnalyticsVisitEventKind $kind Page opening or parameter change
     * @param string $pageKey Physical page subscription key in hex
     * @param int $viewNo Position in that subscription, with zero at its opening even on a change
     * @param string $pageOpeningKey Shared key of the logical page opening in hex
     * @param string $pageName Name of the viewed page
     * @param bool $isConnectionOpeningProven Whether the view's connection has a recorded opening
     * @return self Page view
     * @throws InvalidArgumentException When the kind is not a page view
     */
    public static function view(
        int $browserSessionId,
        int $ts,
        AnalyticsVisitEventKind $kind,
        string $pageKey,
        int $viewNo,
        string $pageOpeningKey,
        string $pageName,
        bool $isConnectionOpeningProven,
    ): self {
        if ($kind !== AnalyticsVisitEventKind::PageOpen && $kind !== AnalyticsVisitEventKind::PageUpdate) {
            throw new InvalidArgumentException('Visit view requires a page opening or change');
        }

        return new self(
            $browserSessionId,
            $ts,
            $kind,
            pageKey: $pageKey,
            viewNo: $viewNo,
            pageOpeningKey: $pageOpeningKey,
            pageName: $pageName,
            isConnectionOpeningProven: $isConnectionOpeningProven,
            isPageSessionOpening: $viewNo === 0,
        );
    }

    /**
     * @param int $browserSessionId Resolved browser session
     * @param int $ts Attempt moment in Unix milliseconds
     * @param ?string $actionKey Source attempt key in hex, if recorded
     * @param string $actionName Name of the attempted action
     * @param ?string $pageKey Page subscription key recorded at acceptance, in hex
     * @param ?string $pageName Name of the matching page, if found
     * @param ?AnalyticsVisitParticipant $participant Proven actor at acceptance, or null when unknown
     * @param bool $hasActorConflict Whether the stored actor evidence conflicts
     * @param bool $hasPageMatch Whether the recorded page key matches a subscription on the attempt's connection
     * @param bool $isConnectionOpeningProven Whether the attempt's connection has a recorded opening
     * @return self Action attempt
     */
    public static function action(
        int $browserSessionId,
        int $ts,
        ?string $actionKey,
        string $actionName,
        ?string $pageKey,
        ?string $pageName,
        ?AnalyticsVisitParticipant $participant,
        bool $hasActorConflict,
        bool $hasPageMatch,
        bool $isConnectionOpeningProven,
    ): self {
        return new self(
            $browserSessionId,
            $ts,
            AnalyticsVisitEventKind::Action,
            pageKey: $pageKey,
            pageName: $pageName,
            actionKey: $actionKey,
            actionName: $actionName,
            participant: $participant,
            hasActorConflict: $hasActorConflict,
            hasPageMatch: $hasPageMatch,
            isConnectionOpeningProven: $isConnectionOpeningProven,
        );
    }
}
