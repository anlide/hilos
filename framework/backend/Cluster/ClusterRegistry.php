<?php

declare(strict_types=1);

namespace Hilos\Cluster;

use Hilos\Cluster\Placement\NodeCapacities;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Cluster\Placement\NodePlacementReading;

/**
 * Master-owned, in-memory registry of the live cluster membership.
 *
 * This is the single source of truth for "who is in the cluster", held on the
 * daemon master — never in Hilos::$rt and never behind a worker agent: the peer
 * transport and the coordinator both run on the master, so membership lives with
 * them. The local node self-seeds; peers are recorded as their handshakes
 * complete and marked offline when their sessions end or they announce their leave;
 * a cut link alone changes nothing here. A node heard of only from a
 * neighbour's gossip lies here offline, with its membership current, until this
 * node's own handshake with it (HIL-1059). The placement mode of a node is taken from
 * that node alone, and the node's statement of it holds for the session that carried
 * it: the mode outlives the session, the confirmation does not. The state of a node's browser entrance is its own
 * word as well and does not outlive the session at all. The start of a node is taken
 * first-hand only, from this master's own handshake with it, and the registry remembers the last
 * two different ones across departures, so a return of the same run is told from a restart.
 * `version()` bumps on every change so a future master->browser projection (HIL-337) can detect updates and
 * mirror snapshots downstream without the registry becoming a second source of
 * truth. Time is passed in by the caller so the registry stays testable without
 * mocking the clock.
 */
final class ClusterRegistry
{
    /** @var array<string, ClusterNode> Live nodes keyed by node id */
    private array $nodes = [];

    /** @var list<string> Stable positions of known ids in insertion order */
    private array $nodeOrder = [];

    /** @var array<string, string> Last start each node named first-hand, keyed by node id; a departure keeps it */
    private array $lastDirectStarts = [];

    /** @var array<string, string> Start each node named first-hand before the last one, keyed by node id */
    private array $previousDirectStarts = [];

    /** @var int Monotonic change counter, bumped on every membership mutation */
    private int $version = 0;

    private int $placementVersion = 0;

    /** @var array<string, int> Count of changes to each node's effective placement facts */
    private array $placementVersions = [];

    /**
     * Records the local node as an online member in the placement mode it is in.
     *
     * The local node needs no session to state its mode, so its record is always confirmed. A repeated
     * call takes the new identity, the new mode and the new start, and keeps the browser entrance recorded.
     *
     * @param NodeIdentity $self Local node identity
     * @param NodePlacementModeState $placement Placement mode the local node is in
     * @param float $now Current microtime
     * @param ?string $start Start of the local master, null to keep the one recorded
     * @return bool True when the record is new or changed
     */
    public function seedLocal(NodeIdentity $self, NodePlacementModeState $placement, float $now, ?string $start = null): bool
    {
        $existing = $this->nodes[$self->nodeId] ?? null;
        $incoming = $this->observedRecord($self, true, $now, $start)
            ->withPlacement($placement->mode, $placement->revision, $placement, $now)
            ->withBrowserEntrance($existing?->browserEntrance);

        if ($existing !== null && !self::isMeaningfulChange($existing, $incoming) && !self::isPlacementChange($existing, $incoming)) {
            return false;
        }

        $this->storeNode($incoming, $existing === null);

        return true;
    }

    /**
     * Adds or refreshes a peer node as online.
     *
     * @param NodeIdentity $peer Remote node identity learned from a handshake
     * @param float $now Current microtime
     * @param ?string $start Start the peer named in that handshake, null to keep the one recorded
     */
    public function recordPeer(NodeIdentity $peer, float $now, ?string $start = null): void
    {
        $this->merge($peer, true, $now, $start);
    }

    /**
     * Upserts an observed node and reports whether it changed the membership meaningfully.
     *
     * The path of observation: this node's own handshake with a peer, and the local
     * node itself. Gossip about a node goes through {@see mergeMembership()} instead,
     * which never touches liveness. A change of name, role, capabilities, address, online
     * status, or start counts; a repeated identical record does not. `lastSeen` alone is never a
     * meaningful change. What an online node stated about its placement mode and its browser entrance is
     * kept: this method cannot tell a new session from the one that carried the statement.
     *
     * @param NodeIdentity $node Node identity to upsert
     * @param bool $online Whether the node is currently online
     * @param float $now Current microtime
     * @param ?string $start Start the node named first-hand, null to keep the one recorded for an online node
     * @return bool True when the membership changed meaningfully
     */
    public function merge(NodeIdentity $node, bool $online, float $now, ?string $start = null): bool
    {
        $existing = $this->nodes[$node->nodeId] ?? null;
        $incoming = $this->observedRecord($node, $online, $now, $start);

        if ($existing !== null && !self::isMeaningfulChange($existing, $incoming)) {
            return false;
        }

        $record = $existing === null ? $incoming : self::keepOwnWord($existing, $incoming);
        $this->storeNode($online ? $record : $record->asOffline($now), $existing === null);

        return true;
    }

    /**
     * Merges what a neighbour's gossip says a node is made of, never whether it is alive.
     *
     * An unknown node is recorded offline - known, not yet seen - with `lastSeen` set to
     * the moment this node learned of it. A known node takes the new name, role, capabilities
     * or address and keeps the `online` and `lastSeen` it had: liveness is taken only
     * from this node's own link (HIL-1059). Its placement mode and browser entrance are not touched either:
     * gossip does not carry them. Nor are its starts: a neighbour's word about a start is not first-hand.
     * A repeated identical record changes nothing, so membership gossip converges instead of
     * echoing forever.
     *
     * @param NodeIdentity $node Node identity the gossip carries
     * @param float $now Current microtime
     * @return bool True when the node was new or its name, role, capabilities or address changed
     */
    public function mergeMembership(NodeIdentity $node, float $now): bool
    {
        $existing = $this->nodes[$node->nodeId] ?? null;
        $incoming = $existing === null
            ? ClusterNode::fromIdentity($node, false, $now)
            : ClusterNode::fromIdentity($node, $existing->online, $existing->lastSeen)
                ->withStarts($existing->start, $existing->previousStart);

        if ($existing !== null && !self::isMembershipChange($existing, $incoming)) {
            return false;
        }

        $this->storeNode($existing === null ? $incoming : self::keepOwnWord($existing, $incoming), $existing === null);

        return true;
    }

    /**
     * Marks a known node offline; no-op when it is unknown or already offline.
     *
     * The node's statement of its placement mode and the state of its browser entrance go with it. A node
     * already offline may still hold them, from a session that ended before its handshake completed: see
     * {@see withdrawPlacementStatement()} and {@see noteBrowserEntrance()}.
     *
     * @param string $nodeId Node id that went offline
     * @param float $now Current microtime
     * @return bool True when a known online node was flipped offline
     */
    public function markOffline(string $nodeId, float $now): bool
    {
        $node = $this->nodes[$nodeId] ?? null;
        if ($node === null || !$node->online) {
            return false;
        }

        $this->storeNode($node->asOffline($now), false);

        return true;
    }

    /**
     * Takes what a node states about its own placement mode on its current session.
     *
     * A revision not below the highest one stated before is the node's present mode, and the node
     * confirms it. A lower one means that the node has forgotten a change it once stated: the later
     * mode stays known, the node does not confirm it, and what it states instead is kept beside it.
     * The caller answers for the statement being the node's own and for its session being the current one.
     *
     * @param string $nodeId Node that states its mode
     * @param NodePlacementMode $mode Mode the node states
     * @param int $revision Revision the node states
     * @param float $now Current microtime
     * @return bool True when the record changed; false for an unknown node and for a repeated statement
     */
    public function notePlacementMode(string $nodeId, NodePlacementMode $mode, int $revision, float $now): bool
    {
        $node = $this->nodes[$nodeId] ?? null;
        if ($node === null) {
            return false;
        }

        $stated = new NodePlacementModeState($mode, $revision);

        return $this->storePlacement($node, $revision >= $node->placementRevision
            ? $node->withPlacement($mode, $revision, $stated, $now)
            : $node->withPlacement($node->placementMode, $node->placementRevision, $stated, $now));
    }

    /**
     * Drops the statement a node made of its placement mode; the mode and its revision stay known.
     *
     * @param string $nodeId Node whose session no longer vouches for its mode
     * @return bool True when there was a statement to drop
     */
    public function withdrawPlacementStatement(string $nodeId): bool
    {
        $node = $this->nodes[$nodeId] ?? null;
        if ($node === null) {
            return false;
        }

        return $this->storePlacement($node, $node->withPlacement($node->placementMode, $node->placementRevision, null, $node->lastSeen));
    }

    /**
     * Takes the state a node names for its own browser entrance on its current session, or drops it.
     *
     * Placement does not depend on it, so {@see placementVersion()} stays as it is. The caller answers for the
     * state being the node's own and for its session being the current one.
     *
     * @param string $nodeId Node whose entrance it is
     * @param ?BrowserEntranceState $state State the node names, null when it has no entrance or its word no longer counts
     * @return bool True when the record changed; false for an unknown node and for a repeated state
     */
    public function noteBrowserEntrance(string $nodeId, ?BrowserEntranceState $state): bool
    {
        $node = $this->nodes[$nodeId] ?? null;
        if ($node === null || $node->browserEntrance === $state) {
            return false;
        }

        $this->storeNode($node->withBrowserEntrance($state), false);

        return true;
    }

    /**
     * Answers whether a node is open to new placed work, blocked, or not to be relied on in either sense.
     *
     * @param string $nodeId Node to ask about
     * @return NodePlacementReading Mode the node confirms, or Unknown without a confirmation and for an unknown node
     */
    public function placementReading(string $nodeId): NodePlacementReading
    {
        $node = $this->nodes[$nodeId] ?? null;
        if ($node === null || !$node->placementConfirmed()) {
            return NodePlacementReading::Unknown;
        }

        return match ($node->placementMode) {
            NodePlacementMode::Open => NodePlacementReading::Open,
            NodePlacementMode::Blocked => NodePlacementReading::Blocked,
        };
    }

    /**
     * Returns the current membership snapshot.
     *
     * TODO(HIL-178): per docs/agents/code-style/internal-backend-api.md ("typed
     * collections for lists of same-kind business objects") this raw list should
     * become a typed ClusterNodeCollection (pattern:
     * Core/Table/Collection/TableMutationSignalCollection). Deferred: the registry
     * is keyed by node id with upsert / mark-offline semantics and will want
     * key-based accessor contracts, so a proper keyed collection is non-trivial
     * and out of this slice.
     *
     * @return list<ClusterNode> Every known node, online or not
     */
    public function snapshot(): array
    {
        return array_values($this->nodes);
    }

    /**
     * @param ?string $nodeId Address whose placement facts are read, or null for all addresses
     * @return int Change count for online membership, effective advertisement and confirmed mode
     */
    public function placementVersion(?string $nodeId = null): int
    {
        return $nodeId === null ? $this->placementVersion : ($this->placementVersions[$nodeId] ?? 0);
    }

    /** @return iterable<string> Known ids, including offline nodes, bounded at this call */
    public function knownNodeIds(): iterable
    {
        return $this->walkKnownNodeIds(count($this->nodeOrder));
    }

    /**
     * @param int $count Number of known ids at capture
     * @return iterable<string> Original membership in insertion order
     */
    private function walkKnownNodeIds(int $count): iterable
    {
        for ($position = 0; $position < $count; ++$position) {
            yield $this->nodeOrder[$position];
        }
    }

    /** @return iterable<ClusterNode> Membership in insertion order, ending when the captured revision changes */
    public function visitNodes(): iterable
    {
        return $this->walkNodes($this->version, count($this->nodeOrder));
    }

    /**
     * @param int $version Membership revision captured by the reader
     * @param int $limit Last position exclusive
     * @return iterable<ClusterNode> Records read individually from the live keyed registry
     */
    private function walkNodes(int $version, int $limit): iterable
    {
        for ($position = 0; $position < $limit && $this->version === $version; ++$position) {
            yield $this->nodes[$this->nodeOrder[$position]];
        }
    }

    /**
     * @param string $nodeId Exact node id
     * @return ?ClusterNode Last membership record, including an offline node
     */
    public function node(string $nodeId): ?ClusterNode
    {
        return $this->nodes[$nodeId] ?? null;
    }

    /**
     * @param string $nodeId Node to inspect
     * @return bool Whether this master currently considers the node online
     */
    public function isOnline(string $nodeId): bool
    {
        return $this->nodes[$nodeId]->online ?? false;
    }

    /**
     * @return int Monotonic membership change counter
     */
    public function version(): int
    {
        return $this->version;
    }

    /**
     * Remembers the start of a first-hand observation and builds the record that observation makes.
     *
     * An observation without a start leaves an online node the one it already had.
     *
     * @param NodeIdentity $node Observed node identity
     * @param bool $online Whether the node is online by this observation
     * @param float $now Current microtime
     * @param ?string $start Start the observation names, null when it names none
     * @return ClusterNode Record with the starts known now and no word about the placement mode or the browser entrance
     */
    private function observedRecord(NodeIdentity $node, bool $online, float $now, ?string $start): ClusterNode
    {
        if ($start !== null && $start !== '') {
            $last = $this->lastDirectStarts[$node->nodeId] ?? null;
            if ($last !== null && $last !== $start) {
                $this->previousDirectStarts[$node->nodeId] = $last;
            }
            $this->lastDirectStarts[$node->nodeId] = $start;
        } else {
            $start = ($this->nodes[$node->nodeId] ?? null)?->start;
        }

        $record = ClusterNode::fromIdentity($node, $online, $now, $start);

        return $record->withStarts($record->start, $this->previousDirectStarts[$node->nodeId] ?? null);
    }

    /**
     * @param ClusterNode $node Record to install
     * @param bool $isNew Whether the node needs an insertion position
     */
    private function storeNode(ClusterNode $node, bool $isNew): void
    {
        if ($isNew) {
            $this->nodeOrder[] = $node->nodeId;
        }
        $old = $this->nodes[$node->nodeId] ?? null;
        if ($node->online !== ($old?->online ?? false) || ($node->online
            && (($node->capabilities !== $old->capabilities
                && !NodeCapacities::fromTags($node->capabilities)->sameAdvertisementAs(NodeCapacities::fromTags($old->capabilities)))
                || $node->placementConfirmed() !== $old->placementConfirmed()
                || ($node->placementConfirmed() && $node->placementMode !== $old->placementMode)))) {
            ++$this->placementVersion;
            $this->placementVersions[$node->nodeId] = ($this->placementVersions[$node->nodeId] ?? 0) + 1;
        }
        $this->nodes[$node->nodeId] = $node;
        ++$this->version;
    }

    /**
     * @param ClusterNode $existing Current node record
     * @param ClusterNode $incoming The same record with another placement mode or statement
     * @return bool True when the two differ, and the incoming one is installed
     */
    private function storePlacement(ClusterNode $existing, ClusterNode $incoming): bool
    {
        if (!self::isPlacementChange($existing, $incoming)) {
            return false;
        }

        $this->storeNode($incoming, false);

        return true;
    }

    /**
     * @param ClusterNode $existing Current node record
     * @param ClusterNode $incoming Record built from an identity, which knows nothing the node said about itself
     * @return ClusterNode Incoming record with the placement mode and the browser entrance known before it
     */
    private static function keepOwnWord(ClusterNode $existing, ClusterNode $incoming): ClusterNode
    {
        return $incoming->withPlacement(
            $existing->placementMode,
            $existing->placementRevision,
            $existing->placementStatement(),
            $incoming->lastSeen,
        )->withBrowserEntrance($existing->browserEntrance);
    }

    /**
     * Reports whether what is known of a node's placement mode differs between two records.
     *
     * No part of a meaningful change: a mode is neither a join nor a reason to count the quorum again.
     *
     * @param ClusterNode $existing Current node record
     * @param ClusterNode $incoming Candidate node record
     * @return bool True when the mode, its revision or the node's statement differs
     */
    private static function isPlacementChange(ClusterNode $existing, ClusterNode $incoming): bool
    {
        return $existing->placementMode !== $incoming->placementMode
            || $existing->placementRevision !== $incoming->placementRevision
            || $existing->placementStatedRevision !== $incoming->placementStatedRevision
            || $existing->placementStatedMode !== $incoming->placementStatedMode;
    }

    /**
     * Reports whether an observed node record differs from the one held.
     *
     * @param ClusterNode $existing Current node record
     * @param ClusterNode $incoming Candidate node record
     * @return bool True when name, role, capabilities, address, online status, or a start differs
     */
    private static function isMeaningfulChange(ClusterNode $existing, ClusterNode $incoming): bool
    {
        return $existing->online !== $incoming->online
            || $existing->start !== $incoming->start
            || $existing->previousStart !== $incoming->previousStart
            || self::isMembershipChange($existing, $incoming);
    }

    /**
     * Reports whether what a node is made of differs between two records, liveness and starts aside.
     *
     * @param ClusterNode $existing Current node record
     * @param ClusterNode $incoming Candidate node record
     * @return bool True when name, role, capabilities, or address differs
     */
    private static function isMembershipChange(ClusterNode $existing, ClusterNode $incoming): bool
    {
        return $existing->name !== $incoming->name
            || $existing->role !== $incoming->role
            || $existing->capabilities !== $incoming->capabilities
            || $existing->address?->toString() !== $incoming->address?->toString();
    }
}
