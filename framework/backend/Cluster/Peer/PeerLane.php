<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

/**
 * Lane declared by a peer frame in docs/agents/architecture/transport.md.
 *
 * The session numbers guaranteed control according to the frame's delivery declaration.
 * The writer schedules control, data and unguaranteed output separately.
 */
enum PeerLane: string
{
    case Control = 'control';
    case Data = 'data';
}
