<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Request;

use Closure;

/** Sender's open request, including its position once its RT turn enters the numbered stream. */
final class PeerPendingRequest
{
    public ?int $sequence = null;

    /**
     * @param int $id Number assigned by the sender before packing
     * @param Closure(PeerRequestOutcome): void $onOutcome Subsystem awaiting a later master turn
     */
    public function __construct(public readonly int $id, public readonly Closure $onOutcome)
    {
    }
}
