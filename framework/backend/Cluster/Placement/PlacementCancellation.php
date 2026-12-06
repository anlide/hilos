<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\Peer\Request\PeerRequestReply;

/** Waiters detached from ordinary demand by one accepted cancellation. */
final class PlacementCancellation
{
    /** @param array<int, array{int, PeerRequestReply}|PlacementAsk> $waiters Exact handles still owed this result */
    public function __construct(public array $waiters)
    {
    }
}
