<?php

declare(strict_types=1);

namespace Hilos\Database;

use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;

/**
 * ReHydrateBarrierSink - where answers to a database re-hydrate announcement are credited.
 *
 * The barrier state lives on the daemon side ({@see AgentManagerDaemon}), but answers arrive on
 * two different transports: workers reply over the worker link, cluster nodes over the peer mesh.
 * This is the narrow seam the peer side is given, so {@see PeerServer} can credit a node's answer
 * without knowing anything about agents or workers - the same shape as the protected-mode relays
 * the cluster context already registers.
 */
interface ReHydrateBarrierSink
{
    /**
     * Records one participant's answer to the open re-hydrate barrier.
     *
     * The number the participant echoed back travels with the answer, because the label alone
     * cannot tell this round's answer from the previous one's (HIL-694).
     *
     * @param int $round Number the answering participant echoed back, 0 when the frame carried none
     * @param PeerNodeSession $peer Exact session that delivered the node's answer
     * @param bool $ok Whether that participant re-read its collections successfully
     * @param ?string $error Failure text when it did not
     */
    public function ackReHydratePeer(int $round, PeerNodeSession $peer, bool $ok, ?string $error): void;

    /**
     * @param PeerNodeSession $peer Session that can no longer deliver its application answer
     * @param PeerSessionEndReason $reason Why that session ended
     */
    public function endReHydratePeerSession(PeerNodeSession $peer, PeerSessionEndReason $reason): void;
}
