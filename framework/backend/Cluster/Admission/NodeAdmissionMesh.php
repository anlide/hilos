<?php

declare(strict_types=1);

namespace Hilos\Cluster\Admission;

/**
 * Port through which {@see NodeAdmissionControl} asks the peer transport about a node.
 *
 * Questions only: an admission sends nothing and changes nothing in the transport. The control
 * decides what the answers mean, the mesh knows links, sessions, dials and the startup
 * configuration. The peer server implements it; a test supplies a fake so the control runs in isolation.
 */
interface NodeAdmissionMesh
{
    /**
     * @param string $nodeId Node to ask about
     * @return bool Whether a working link carries the current session with the node; always true for the local node
     */
    public function hasActiveRoute(string $nodeId): bool;

    /**
     * Reports a handshake under way, from this node's dial to the moment the node is online.
     *
     * The replacement of a session is a part of it: a new run of the node that waits for the end of the
     * session with the previous one is still in its handshake.
     *
     * @param string $nodeId Node to ask about
     * @return bool Whether a link or a session with the node is on its way to work
     */
    public function hasHandshakeInProgress(string $nodeId): bool;

    /**
     * Reads the reason back from a bounded memory of refusals, the oldest of which make room for new names.
     *
     * A handshake that brings the node in clears its reason. One that only replaces the working link of a
     * node already in does not.
     *
     * @param string $nodeId Node to ask about
     * @return ?string Why this node last refused a handshake under that name, null when it remembers no refusal
     */
    public function lastHandshakeRefusal(string $nodeId): ?string;

    /**
     * Reports whether the configuration this process started with knows the node, by its name or by its address.
     *
     * Such a node belongs to the cluster by configuration, and its first run is no news to the leader.
     *
     * @param string $nodeId Node to ask about
     * @return bool True for the local node, a master with a vote and a seed
     */
    public function isStartupKnownNode(string $nodeId): bool;

    /**
     * @param string $nodeId Node to ask about
     * @return bool Whether the master set this node counts the quorum over names the node; false on a node with no consensus
     */
    public function isVoter(string $nodeId): bool;
}
