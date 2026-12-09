<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Closure;

/** An agent's local continuation while a queued protected-mode request travels to its master. */
final readonly class ProtectedModeAgentRequest
{
    public const int DEFAULT_DEADLINE_MS = 30_000;

    /**
     * @param int $deadlineAtMs Absolute recipient deadline in UTC milliseconds
     * @param ?Closure(ProtectedModeRequestOutcome): void $onOutcome Explicit recipient, or null for the enable adapter
     * @param ?string $entryMode Requested enable mode, null for a disable
     * @param ?string $freezeAttemptId Attempt named by the enable, null for a disable
     */
    public function __construct(
        public int $deadlineAtMs,
        public ?Closure $onOutcome,
        public ?string $entryMode = null,
        public ?string $freezeAttemptId = null,
    ) {
    }
}
