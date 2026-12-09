<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

/**
 * Order group declared by a peer frame in docs/agents/architecture/transport.md.
 *
 * The type declares membership and the receiving transport keys it by the addressed agent,
 * the sending node or the session's protected-mode flow.
 */
enum PeerOrderGroup: string
{
    case Agent = 'agent';
    case Placement = 'placement';
    case ProtectedMode = 'protected_mode';
}
