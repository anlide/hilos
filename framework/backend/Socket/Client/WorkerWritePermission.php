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
     * @param string $replacement Bytes to write at this position on revocation, or an empty string to discard
     * @param ?Closure(): void $onStarted Observation of this line's first byte accepted by the transport
     */
    public function __construct(
        public int $offset, public int $length, public Closure $permitted, public bool $batchable,
        public string $replacement, public ?Closure $onStarted,
    ) {
    }
}
