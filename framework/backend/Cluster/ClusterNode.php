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
 *
 * The state of the browser entrance is the node's own word too, and it holds only for the session that carried
 * it: nothing of it is remembered once that session is over or the node announces its leave.
 *
 * `start` tells one run of the node's master from another. It is taken from this master's own handshake
 * with the node, never from gossip, and holds while the node is online; `previousStart` is the run seen
 * before that one, and it outlives the session.
 *
 * Only a record read from the registry carries the placement mode, the starts and the browser entrance: the records
 * given to {@see MembershipObserver::onNodeJoined()} and {@see MembershipObserver::onNodeLeft()} are built from
 * the identity alone, always say open at revision 0 and name neither a start nor an entrance.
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
     * @param ?string $start Start the node's master named in its handshake with this one; null while the node is
     *                       offline or known only from gossip
     * @param ?string $previousStart Last other start of this node id this master saw first-hand, null before a second one
     * @param ?BrowserEntranceState $browserEntrance State the node names for its browser entrance on its current session,
     *                                               null for a node without an entrance and while its word is missing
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
        public readonly ?string $start = null,
        public readonly ?string $previousStart = null,
        public readonly ?BrowserEntranceState $browserEntrance = null,
    ) {
    }

    /**
     * Builds a node record from a resolved identity, with no word of the node about its placement mode or browser entrance.
     *
     * @param NodeIdentity $identity Node identity
     * @param bool $online Whether the node is currently connected
     * @param float $lastSeen Microtime the node was last observed; for a node known only from
     *                        gossip, the moment this node learned of it
     * @param ?string $start Start the node named first-hand, null when none is known; an offline record drops it
     * @return self Node record, with no previous start
     */
    public static function fromIdentity(NodeIdentity $identity, bool $online, float $lastSeen, ?string $start = null): self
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
            $online ? $start : null,
            null,
        );
    }

    /**
     * Returns a copy of this node marked offline as of the given time.
     *
     * The mode, its revision and the previous start stay known; the statement, the current start and the browser
     * entrance go with the session that carried them.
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
            null,
            $this->previousStart,
        );
    }

    /**
     * Returns a copy of this node with another placement mode, its identity, liveness, starts and browser entrance as they are.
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
            $this->start,
            $this->previousStart,
            $this->browserEntrance,
        );
    }

    /**
     * Returns a copy of this node with other starts, everything else as it is.
     *
     * @param ?string $start Start of the current online session, null when none is known
     * @param ?string $previousStart Last other start seen first-hand, null when there was none
     * @return self Copy with the starts
     */
    public function withStarts(?string $start, ?string $previousStart): self
    {
        return new self(
            $this->nodeId,
            $this->name,
            $this->role,
            $this->capabilities,
            $this->address,
            $this->online,
            $this->lastSeen,
            $this->placementMode,
            $this->placementRevision,
            $this->placementStatedRevision,
            $this->placementStatedMode,
            $start,
            $previousStart,
            $this->browserEntrance,
        );
    }

    /**
     * Returns a copy of this node with another state of its browser entrance, everything else as it is.
     *
     * @param ?BrowserEntranceState $state State the node names on its current session, null for none
     * @return self Copy with the browser entrance
     */
    public function withBrowserEntrance(?BrowserEntranceState $state): self
    {
        return new self(
            $this->nodeId,
            $this->name,
            $this->role,
            $this->capabilities,
            $this->address,
            $this->online,
            $this->lastSeen,
            $this->placementMode,
            $this->placementRevision,
            $this->placementStatedRevision,
            $this->placementStatedMode,
            $this->start,
            $this->previousStart,
            $state,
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
