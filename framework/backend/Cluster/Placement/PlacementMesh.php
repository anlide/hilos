<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Closure;
use Hilos\Cluster\Consensus\ConsensusMesh;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\PeerLink;
use Random\RandomException;

/**
 * Outbound port the placement coordinator uses to reach nodes and read their
 * advertised capabilities.
 *
 * This is the seam between the pure placement logic and the peer transport, mirroring
 * {@see ConsensusMesh}: the coordinator never touches sockets
 * or the registry directly, it asks the mesh for a node's capabilities and hands it
 * frames to deliver. Unlike the consensus mesh — which only reaches the master set —
 * placement targets any node (a data-plane slave hosts placed agents), so delivery is
 * addressed by node id. The peer server implements it over node sessions and the
 * membership registry; a test supplies a fake so the coordinator runs in isolation.
 */
interface PlacementMesh
{
    /**
     * Sends an addressed placement frame to the target node.
     *
     * @param string $nodeId Target node id
     * @param PeerDTO $frame Placement frame to send
     * @return bool True when the peer transport accepted the main frame or queued its RT turn
     * @throws RandomException When peer admission or writer cleanup cannot obtain entropy
     */
    public function sendToNode(string $nodeId, PeerDTO $frame): bool;

    /**
     * @param string $nodeId Destination of the peer request
     * @param PeerDTO $frame Request payload
     * @param Closure(PeerRequestOutcome): void $onOutcome Completion on a later master turn
     * @param ?Closure(): bool $mayAdmit Permission checked before the request takes its session position
     * @param ?Closure(): void $positionAssigned Told once the request takes its session position
     * @throws RandomException When peer request admission or writer cleanup cannot obtain entropy
     */
    public function request(
        string $nodeId, PeerDTO $frame, Closure $onOutcome, ?Closure $mayAdmit = null, ?Closure $positionAssigned = null,
    ): void;

    /**
     * Delivers a placement frame to every handshaked peer.
     *
     * @param PeerDTO $frame Placement frame to broadcast
     * @throws RandomException When a recipient cannot obtain entropy during admission or writer cleanup
     */
    public function broadcastToNodes(PeerDTO $frame): void;

    /**
     * Returns the advertised capability tags of an online node, or null when the node
     * is unknown or offline.
     *
     * Backs the capability hard-constraint: the leader reads the target node's
     * advertised capabilities from the membership registry and refuses a placement whose
     * required tags are not all present.
     *
     * @param string $nodeId Node id to look up
     * @return ?list<string> Advertised capability tags, or null when unknown or offline
     */
    public function nodeCapabilities(string $nodeId): ?array;

    /**
     * Returns whether a node is open to new placed work, blocked, or neither for certain.
     *
     * Backs the first check of the placement gate ({@see PlacementCandidate::refusal()}). Open and
     * Blocked are said only of a mode this node has first-hand: its own always, another node's from
     * that node's own statement on their current session. Everything else is Unknown.
     *
     * @param string $nodeId Node id to look up
     * @return NodePlacementReading Confirmed placement mode, or Unknown without a confirmation
     */
    public function nodePlacementReading(string $nodeId): NodePlacementReading;

    /**
     * Returns the ids of every currently-online node, including the local node.
     *
     * Backs best-fit node-selection: the leader builds the candidate set from the online nodes
     * so the {@see PlacementPolicy} can rank them, both for the automatic placement entry and
     * for re-placing an orphaned agent onto a surviving node during failover.
     *
     * @return list<string> Online node ids
     */
    public function onlineNodeIds(): array;

    /**
     * $then once every live node session answers the RT operations taken before its wait was registered,
     * or ends; at once when nobody is awaited. Each stream captures its operation revision when its wait is
     * registered; later writes do not extend that boundary. A cut or a replacement of a session's link ends
     * no wait: the session's stream goes on on the next link, and its answers come there. The end of the
     * session bounds it; no timer does. A ready callback's failure follows the other ready waits and
     * cleanup. This is a barrier on answers; the order of application across a replacement is the session's:
     * the replaced link parses nothing more ({@see PeerLink::markReplaced()}), and its numbered frames come
     * again on the new one.
     *
     * @param Closure(): void $then Told the RT writes are answered
     */
    public function afterRtWritesAnswered(Closure $then): void;
}
