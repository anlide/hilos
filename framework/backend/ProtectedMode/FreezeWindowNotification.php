<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Closure;

/** One notification after this node has installed the accepted verification window. */
final readonly class FreezeWindowNotification
{
    /**
     * @param Closure(): bool $isCurrent Checks the authority when the opening or addressed effect runs
     * @param ?string $sessionTokenHash One session that just earned access, or null for the window opening
     * @param ?FreezeWindowSessionNotice $sessionNotice Retained progress for an addressed notification
     */
    public function __construct(
        public Closure $isCurrent,
        public ?string $sessionTokenHash = null,
        public ?FreezeWindowSessionNotice $sessionNotice = null,
    ) {
    }
}
