<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** A proven guest, account holder, or administrator acting in another account. */
final readonly class AnalyticsVisitParticipant
{
    /**
     * @param AnalyticsActionActorKind $kind Form of the participant
     * @param ?int $userId Proven actor, or null for a guest
     * @param ?int $subjectUserId Account under takeover, or null
     */
    private function __construct(
        public AnalyticsActionActorKind $kind,
        public ?int $userId,
        public ?int $subjectUserId,
    ) {
    }

    /**
     * @param AnalyticsActionActorKind $kind Form claimed by the evidence
     * @param ?int $userId Claimed actor
     * @param ?int $subjectUserId Claimed takeover target
     * @return ?self Participant, or null when the ids do not fit the claimed form
     */
    public static function tryCreate(AnalyticsActionActorKind $kind, ?int $userId, ?int $subjectUserId): ?self
    {
        $valid = match ($kind) {
            AnalyticsActionActorKind::Guest => $userId === null && $subjectUserId === null,
            AnalyticsActionActorKind::Account => $userId !== null && $userId > 0 && $subjectUserId === null,
            AnalyticsActionActorKind::Takeover => $userId !== null && $userId > 0
                && $subjectUserId !== null && $subjectUserId > 0 && $userId !== $subjectUserId,
        };

        return $valid ? new self($kind, $userId, $subjectUserId) : null;
    }
}
