<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

/**
 * Lane declared by a peer frame in docs/agents/architecture/transport.md.
 *
 * The transport does not read this declaration yet. HIL-2382 uses it to route control and data separately.
 */
enum PeerLane: string
{
    case Control = 'control';
    case Data = 'data';
}
