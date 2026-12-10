<?php

declare(strict_types=1);

namespace Hilos\Socket\Client;

use Closure;

/** Admission attached to an exact unstarted line in the worker link's existing byte buffer. */
final readonly class WorkerWritePermission
{
    /**
     * @param int $offset Logical byte at which the line starts
     * @param int $length Line's byte length including newline
     * @param Closure(): bool $permitted Current authority to start the line
     * @param bool $batchable Whether adjacent direct signal permissions can share one transport write
     * @param bool $checkAtOffset Whether to check permission at the first byte
     * @param ?string $replacement Complete replacement line on revocation, or null to discard
     * @param ?Closure(): void $onStarted Observation of the first accepted byte
     * @param ?Closure(): void $onRevoked Outcome owed if permission fails before that byte
     */
    public function __construct(
        public int $offset, public int $length, public Closure $permitted, public bool $batchable, public bool $checkAtOffset,
        public ?string $replacement, public ?Closure $onStarted,
        public ?Closure $onRevoked,
    ) {
    }
}
