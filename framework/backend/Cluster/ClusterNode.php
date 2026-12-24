<?php

declare(strict_types=1);

namespace Hilos\Cluster;

use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeState;

/**
 * Immutable snapshot of one cluster node's identity and liveness.
 *
 * Held by the master-owned {@see ClusterRegistry} as a value object, replaced
 * wholesale on every membership change rather than mutated. `address` is the
 * endpoint peers dial to reach the node; `online` and `lastSeen` describe
 * liveness as this master observed it over its own links. Only three events set
 * `online`: this node's own handshake with the node, the end of its session with
 * the node, and the leave frame the node sends about itself; a neighbour's gossip
 * never does (HIL-1059), and neither does a cut link. Per-link keepalive closes the
 * link to a hung node, and the session that then hears nothing ends and marks it
 * offline (HIL-183).
 *
 * The placement mode is the node's own word about itself, kept with the revision that orders
 * its changes. What the node states on its current session is kept beside it: a node that lost its
 * file states less than it once did, and a leader that remembers the later mode orders it back.
 * Only a record read from the registry carries it: the records given to
 * {@see MembershipObserver::onNodeJoined()} and {@see MembershipObserver::onNodeLeft()} are built from
 * the identity alone and always say open at revision 0.
 */
final class ClusterNode
{
    /**
     * @param string $nodeId Node id
     * @param string $name Readable node name
     * @param NodeRole $role Node role
     * @param list<string> $capabilities Declared capability tags
     * @param ?PeerAddress $address Advertised address peers dial to reach the node
     * @param bool $online Whether the node is currently connected
     * @param float $lastSeen Microtime the node was last observed; for a node known only from
     *                        gossip, the moment this node learned of it
     * @param NodePlacementMode $placementMode Last known placement mode of the node
     * @param int $placementRevision Highest revision the node has stated to this master, 0 before any
     * @param ?int $placementStatedRevision Revision the node states on its current session, null while it states none
     * @param ?NodePlacementMode $placementStatedMode Mode the node states on its current session, null while it states none;
     *                                                it differs from the last known mode only under a revision below the highest
     */
    private function __construct(
        public readonly string $nodeId,
        public readonly string $name,
        public readonly NodeRole $role,
        public readonly array $capabilities,
        public readonly ?PeerAddress $address,
        public readonly bool $online,
        public readonly float $lastSeen,
        public readonly NodePlacementMode $placementMode,
        public readonly int $placementRevision,
        public readonly ?int $placementStatedRevision,
        public readonly ?NodePlacementMode $placementStatedMode,
    ) {
    }

    /**
     * Builds a node record from a resolved identity, with no word of the node about its placement mode.
     *
     * @param NodeIdentity $identity Node identity
     * @param bool $online Whether the node is currently connected
     * @param float $lastSeen Microtime the node was last observed; for a node known only from
     *                        gossip, the moment this node learned of it
     * @return self Node record
     */
    public static function fromIdentity(NodeIdentity $identity, bool $online, float $lastSeen): self
    {
        return new self(
            $identity->nodeId,
            $identity->name,
            $identity->role,
            $identity->capabilities,
            $identity->address,
            $online,
            $lastSeen,
            NodePlacementMode::Open,
            0,
            null,
            null,
        );
    }

    /**
     * Returns a copy of this node marked offline as of the given time.
     *
     * The mode and its revision stay known; the statement goes with the session that carried it.
     *
     * @param float $lastSeen Microtime the node went offline
     * @return self Offline copy
     */
    public function asOffline(float $lastSeen): self
    {
        return new self(
            $this->nodeId,
            $this->name,
            $this->role,
            $this->capabilities,
            $this->address,
            false,
            $lastSeen,
            $this->placementMode,
            $this->placementRevision,
            null,
            null,
        );
    }

    /**
     * Returns a copy of this node with another placement mode, its identity and liveness as they are.
     *
     * @param NodePlacementMode $mode Last known placement mode
     * @param int $revision Highest revision the node has stated
     * @param ?NodePlacementModeState $stated Mode and revision the node states on its current session, null for no statement
     * @param float $lastSeen Microtime the node was last observed
     * @return self Copy with the placement mode
     */
    public function withPlacement(NodePlacementMode $mode, int $revision, ?NodePlacementModeState $stated, float $lastSeen): self
    {
        return new self(
            $this->nodeId,
            $this->name,
            $this->role,
            $this->capabilities,
            $this->address,
            $this->online,
            $lastSeen,
            $mode,
            $revision,
            $stated?->revision,
            $stated?->mode,
        );
    }

    /**
     * @return ?NodePlacementModeState Mode and revision the node states on its current session, null while it states none
     */
    public function placementStatement(): ?NodePlacementModeState
    {
        return $this->placementStatedRevision === null || $this->placementStatedMode === null
            ? null
            : new NodePlacementModeState($this->placementStatedMode, $this->placementStatedRevision);
    }

    /**
     * Reports whether the node itself states the mode on its current session and has stated no later one.
     *
     * @return bool False without a statement, and when the node states an earlier revision than it once did
     */
    public function placementConfirmed(): bool
    {
        return $this->placementStatedRevision === $this->placementRevision;
    }
}
