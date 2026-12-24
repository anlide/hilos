<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeStatusDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Random\RandomException;

/**
 * Outbound port {@see NodePlacementModeControl} uses to hand an order to the node it is for.
 *
 * The seam between the checks of the leader and the peer transport, as {@see PlacementMesh} is for
 * placement: the control decides whether an order may go and what its answer means, the mesh knows
 * sessions and the local node. The peer server implements it; a test supplies a fake so the control
 * runs in isolation.
 */
interface NodePlacementModeMesh
{
    /**
     * Sends the order to another node on the session this node holds with it now.
     *
     * The order takes its place in that session inside this call, with a link to the node or between two
     * links, and only when $mayAdmit agrees at that moment. Otherwise it never leaves and ends as not
     * delivered.
     *
     * @param string $nodeId Node whose placement mode is ordered
     * @param PeerPlacementModeDTO $order Mode, revision and authority term of the order
     * @param Closure(PeerRequestOutcome): void $onOutcome Told once, on a later master turn
     * @param Closure(): bool $mayAdmit Whether the leader that decided the order still stands behind it
     * @throws RandomException When peer request admission or writer cleanup cannot obtain entropy
     */
    public function orderPlacementMode(string $nodeId, PeerPlacementModeDTO $order, Closure $onOutcome, Closure $mayAdmit): void;

    /**
     * Names the session this node holds with another node now, so that the control can count what it
     * did once per session. A link that was cut and dialed again inside the session is the same session.
     *
     * @param string $nodeId Node to ask about
     * @return ?object The same object for as long as that session lives, null without a session
     */
    public function placementModeSession(string $nodeId): ?object;

    /**
     * Counts the heartbeats this node has sent to the masters as their leader. A master takes an order
     * only from the leader it heard a heartbeat of, so an order to a master waits for a later count.
     *
     * @return int Heartbeats sent so far, in every term this node led; 0 on a node with no consensus
     */
    public function leaderHeartbeatsSent(): int;

    /**
     * Carries the order out on the local node, the way a received order is carried out, with no frame.
     *
     * The outcome is what a node answers to that order: done with its {@see PeerPlacementModeStatusDTO},
     * or a refusal. A mode that changed is done whether or not the peers could be told of it, and the
     * outcome is told before an entropy refusal met on the way goes on to the caller.
     *
     * @param PeerPlacementModeDTO $order Mode, revision and authority term of the order
     * @param Closure(PeerRequestOutcome): void $onOutcome Told once, inside this call
     * @throws RandomException When announcing the new mode to the peers cannot obtain entropy
     */
    public function applyPlacementModeOrder(PeerPlacementModeDTO $order, Closure $onOutcome): void;
}
