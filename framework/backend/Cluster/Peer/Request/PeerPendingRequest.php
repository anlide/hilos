<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Request;

use Closure;
use Hilos\Core\Router\LocalAgentSignalSend;

/** Sender's open request, including its position once its RT turn enters the numbered stream. */
final class PeerPendingRequest
{
    public ?int $sequence = null;
    public ?int $expiresAtMs = null;
    public ?int $workingUntil = null;

    /**
     * @param int $id Number assigned by the sender before packing
     * @param Closure(PeerRequestOutcome): void $onOutcome Subsystem awaiting a later master turn
     * @param ?LocalAgentSignalSend $workerSend Return path when the original worker still needs its numbered outcome at retirement
     * @param ?string $nodeId Destination for diagnostics, absent when there was no route
     * @param bool $acceptsWorking Whether this confirmed peer signal can extend the wait
     */
    public function __construct(
        public readonly int $id,
        public readonly Closure $onOutcome,
        public readonly ?LocalAgentSignalSend $workerSend = null,
        public readonly ?string $nodeId = null,
        public readonly bool $acceptsWorking = false,
    ) {
    }
}
