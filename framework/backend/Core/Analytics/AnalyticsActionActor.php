<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** Server evidence about the actor of one action attempt. */
final readonly class AnalyticsActionActor
{
    /**
     * @param string $actionKey Key of the action attempt
     * @param AnalyticsActionActorKind $actorKind Kind of confirmed actor
     * @param ?int $userId Authenticated actor, or null for a guest
     * @param ?int $subjectUserId Account under takeover, or null
     * @param int $ts Confirmation moment in milliseconds
     */
    public function __construct(
        public string $actionKey,
        public AnalyticsActionActorKind $actorKind,
        public ?int $userId,
        public ?int $subjectUserId,
        public int $ts,
    ) {
    }
}
