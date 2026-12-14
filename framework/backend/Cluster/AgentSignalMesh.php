<?php

declare(strict_types=1);

namespace Hilos\Cluster;

use Closure;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Core\Router\DTO\SignalDTO;
use Random\RandomException;

/**
 * Outbound peer port the daemon hands a signal for an agent on another node through.
 *
 * The mirror of {@see AgentSignalSink}: that one carries a resolved signal into this node,
 * this one carries a resolved signal out of it. It hides the {@see PeerServer} behind the
 * single send the delivery path needs, for the reason every mesh port in this framework
 * exists — the sending side stays logic a test can drive with a fake instead of a listener
 * and a live link.
 *
 * Addressed and never broadcast, unlike {@see RtSyncMesh}: the placement lookup has already
 * named the one node hosting the agent, so there is nobody else to tell.
 */
interface AgentSignalMesh
{
    /**
     * Forwards one resolved signal to an agent running on another node.
     *
     * Numbered control uses the addressed session. A budgeted upload needs the link
     * on which its reservation was granted.
     *
     * @param string $targetNodeId Id of the node hosting the target agent
     * @param string $agentType Resolved target agent type
     * @param ?string $agentIndex Resolved target agent index, or null for a singleton agent
     * @param SignalDTO $signal Signal to deliver on the target node
     * @param bool $placementRecoveryRelay Whether this frame has already crossed to an earlier placement
     * @param ?Closure(PeerRequestOutcome): void $onOutcome Receives the confirmed agent signal's outcome on a later turn
     * @return bool True when the transport took responsibility for the request, or accepted or skipped an ordinary send
     * @throws RandomException When peer admission or writer cleanup cannot obtain entropy
     */
    public function sendSignalToNode(
        string $targetNodeId,
        string $agentType,
        ?string $agentIndex,
        SignalDTO $signal,
        bool $placementRecoveryRelay = false,
        ?Closure $onOutcome = null,
    ): bool;
}
