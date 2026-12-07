<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

/**
 * Lane declared by a peer frame in docs/agents/architecture/transport.md.
 *
 * The peer link reads the lane to choose numbered control frames. Separate lane scheduling
 * belongs to HIL-2382.
 */
enum PeerLane: string
{
    case Control = 'control';
    case Data = 'data';
}
