<?php

declare(strict_types=1);

namespace Hilos\Cluster;

use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\Session\PeerNodeSession;

use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\TruthSource\RtReplicaOriginMap;
use Hilos\Core\Router\DTO\SignalDTO;
use LogicException;
use Random\RandomException;

/**
 * Outbound peer port the daemon announces its own RT writes through.
 *
 * The mirror of {@see RtSyncSink}: that one carries a replica in, this one carries a local
 * fact out. It hides the {@see PeerServer} behind the single send replication needs, for the
 * reason every mesh port in this framework exists — the announcing side stays logic a test
 * can drive with a fake instead of a listener and a live link.
 *
 * There is no addressed form and there will not be one: a fact about an RT collection is
 * either everybody's or nobody's, however many nodes hold a piece of the right to write it.
 */
interface RtSyncMesh
{
    /**
     * Announces one RT sync fact written on this node to every other node of the mesh.
     *
     * @param string $signalType RT sync signal type being announced
     * @param SignalDTO $signal RT sync signal the other nodes apply
     * @param bool $partialOwner Whether this node holds only part of the right over the collection
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    public function broadcastRtSync(string $signalType, SignalDTO $signal, bool $partialOwner = false, ?SignalDispatch $origin = null): void;

    /**
     * Captures the recipients of an ownership change, including sessions between writers.
     *
     * @return list<PeerNodeSession> Exact live peer sessions
     */
    public function rtSnapshotSessions(): array;

    /**
     * Hands one area this node owns of an RT collection - the whole collection, or the rows or
     * sets of it it owns - to one node, as a snapshot cut into the stream of the link to it.
     *
     * Addressed, unlike the announcement above: a node that has just come up, or whose copy lost
     * its base, is the only one behind on the collection, and the others hold a copy the deltas
     * have kept current. Cut where the stream takes it, so every write streamed there before
     * reaches the node ahead of it and every write after behind it.
     *
     * @param string $nodeId Node being handed the area
     * @param string $collectionKey RT collection this node owns all or part of
     * @param RtSnapshotScope $scope The area this node owns
     * @param bool $partialOwner Whether this node holds only part of the right over the collection
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws InvalidFormatException When a standalone row's set field is malformed
     * @throws LogicException When the source's version pages have closed
     */
    public function streamRtSnapshotToNode(
        string $nodeId,
        string $collectionKey,
        RtSnapshotScope $scope,
        bool $partialOwner,
        ?SignalDispatch $origin = null,
    ): void;

    /**
     * @param PeerNodeSession $session Exact recipient, including between writers
     * @param string $collectionKey Collection being handed over
     * @param RtSnapshotScope $scope Area this node owns
     * @param bool $partialOwner Whether this node holds only part of the collection
     * @param ?SignalDispatch $origin Causal operation
     * @return PeerSendAdmission Whether the session took the snapshot
     * @throws InvalidFormatException When a standalone row's set field is malformed
     * @throws LogicException When the source's version pages have closed
     */
    public function streamRtSnapshotToSession(
        PeerNodeSession $session,
        string $collectionKey,
        RtSnapshotScope $scope,
        bool $partialOwner,
        ?SignalDispatch $origin = null,
    ): PeerSendAdmission;

    /**
     * @param PeerNodeSession $session Exact reader receiving the disposition
     * @param int $version Reader interest version processed
     * @param list<string> $refusedCollections Collections whose snapshots could not be taken
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    public function sendSourceInterestAnswered(PeerNodeSession $session, int $version, array $refusedCollections): void;

    /**
     * @param PeerNodeSession $session Exact node that asked for the repair
     * @param int $repairId Attempt that was served
     * @param bool $refused Whether the snapshot could not be taken
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    public function sendRtRepairAnswered(PeerNodeSession $session, int $repairId, bool $refused): void;

    /**
     * Asks one node for the collections this one holds nothing of.
     *
     * The other direction of the hand-over above, and the reason there is one: the owner-driven
     * path cannot cover the window in which a collection is claimed by nobody, so a node that
     * comes back to a mesh whose worker fleet is being replaced is answered with silence by
     * neighbours that hold every row of it. Sent on a completed handshake, addressed to the peer
     * that handshaked.
     *
     * @param PeerNodeSession $session Exact recipient after its interest picture
     * @param list<string> $collectionKeys RT collections this node holds nothing of, each named once
     * @throws RandomException When peer admission or writer cleanup cannot obtain entropy
     */
    public function sendRtSnapshotQueryToNode(PeerNodeSession $session, array $collectionKeys): void;

    /**
     * Asks every linked node for the collections this one holds nothing of.
     *
     * The broadcast form, sent when this node's own reader interest changes — the other moment
     * at which the answer could have become a different one. It reaches every linked node rather
     * than the readers of each collection: a holder need not read what it holds, an owner that
     * writes a collection without reading it being the ordinary case, and the precise filter
     * would drop exactly the node worth asking.
     *
     * @param list<string> $collectionKeys RT collections this node holds nothing of, each named once
     * @throws RandomException When a recipient cannot obtain entropy during admission or writer cleanup
     */
    public function broadcastRtSnapshotQuery(array $collectionKeys): void;

    /**
     * Offers a node the rows of a collection it asked for, as written by one node.
     *
     * The answer to the two asks above, and the one send of this port whose caller need not own
     * what it sends: that right is opened by the request and by nothing else. One call per node
     * that wrote the rows, because the origin is what replica staleness is marked by. Rows this
     * node wrote itself name no origin and are signed by the transport, which is the only layer
     * that knows the local id — the same answer {@see RtReplicaOriginMap::nodeOfRow()} gives.
     *
     * @param PeerNodeSession $session Exact session that asked for the collection
     * @param ?string $originNodeId Node that wrote these rows, or null when this node wrote them
     * @param string $collectionKey RT collection the rows belong to
     * @param array<string, array<string, mixed>> $rows Rows by state id, as this node holds them
     * @throws RandomException When peer admission or writer cleanup cannot obtain entropy
     */
    public function sendRtReplicaOfferToNode(
        PeerNodeSession $session,
        ?string $originNodeId,
        string $collectionKey,
        array $rows,
    ): void;
}
