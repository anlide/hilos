<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

/**
 * Order group declared by a peer frame in docs/agents/architecture/transport.md.
 *
 * The type declares membership. The frame supplies the key, as in {@see PeerLink::agentIdOf()} for an agent.
 * The transport does not read this declaration yet. HIL-2383 uses it to keep frames of the same group in order.
 */
enum PeerOrderGroup: string
{
    case Agent = 'agent';
    case Placement = 'placement';
    case ProtectedMode = 'protected_mode';
}
