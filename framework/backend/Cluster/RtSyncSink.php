<?php

declare(strict_types=1);

namespace Hilos\Cluster;

use Hilos\Core\Daemon\SignalDispatch;
use Closure;
use Generator;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;

use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\Stream\RtSyncStreamSnapshot;
use Hilos\TruthSource\RtReplicaConfirmation;
use Hilos\HilosException;
use LogicException as NativeLogicException;

/**
 * Local port between the peer transport and the daemon's runtime state.
 *
 * Mostly the receiving half of cross-node RT replication: when a peer broadcasts a
 * {@see PeerRtSyncStreamDTO}, the transport passes it through this seam to the daemon master, which
 * applies it to the read-only copy this node holds and fans it out to its own workers. The
 * seam exists for the same reason {@see AgentSignalSink} does — the transport must not reach
 * into the daemon, and a test supplies a fake so the transport runs without one.
 *
 * It carries one cue the other way, {@see handOverRtSnapshots()}, because only the transport
 * knows when a node became reachable and only the daemon knows what to send it.
 *
 * Replication is one-way and one hop: what arrives here is applied and never announced on.
 */
interface RtSyncSink
{
    /**
     * Applies one RT sync fact written on another node to the copy this node holds.
     *
     * @param string $originNodeId Id of the node the write happened on
     * @param string $signalType RT sync signal type the frame carried
     * @param SignalDTO $signal RT sync signal to apply and fan out locally
     * @param bool $partialOwner Whether the origin holds only part of the right over the collection
     * @param ?RtReplicaConfirmation $receipt Taken when the fact arrived ({@see self::captureRtSyncReceipt()}),
     *        or null to take it now
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws HilosException When a collection refuses to be re-read from the replaced database
     */
    public function applyRemoteRtSync(
        string $originNodeId,
        string $signalType,
        SignalDTO $signal,
        bool $partialOwner = false,
        ?RtReplicaConfirmation $receipt = null,
        ?SignalDispatch $origin = null,
    ): void;

    /**
     * Takes the receipt of an RT sync fact arriving from a node now, for its apply to confirm the
     * rows as of this moment: a loss of the node noted before the apply still freezes them.
     *
     * @param string $originNodeId Id of the node the fact arrives from
     * @return RtReplicaConfirmation Receipt to hand to {@see self::applyRemoteRtSync()}
     */
    public function captureRtSyncReceipt(string $originNodeId): RtReplicaConfirmation;

    /**
     * Stages one snapshot a linked node streamed of its area of an RT collection - the whole
     * collection, or the rows or sets it owns - into this node's copy, and publishes it.
     *
     * The snapshot is handed over at its head and its rows follow as the stream reads their parts;
     * the staging is the stream's work, and the stream reads the link's next operation only once
     * it is answered. The publication replaces the carried rows and sweeps only the missing rows of
     * the area that came from the sender and are claimed by nobody here.
     *
     * @param string $originNodeId Id of the node at the other end of the link, which owns the area
     * @param RtSyncStreamSnapshot $snapshot Snapshot at its head
     * @param Closure(bool): void $settled The stream's answer
     * @param Closure(): void $recover Lifts the holds the link's stream keeps on the rows of the collection
     * @param Closure(bool): bool $askAgain Asks the linked node for another snapshot of the collection, told
     *     whether a live change of its area here canceled this one; answers whether another is still to come
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @return Generator<int, RtWork, int, void> The staging on the stream's share, answered at its end
     * @throws LogicException While advanced: when a portion arrives beyond the generation's reserve, or the
     *     generation is published inside a transaction
     * @throws NativeLogicException While advanced: when a page lease or the selector broke under the generation
     * @throws InvalidArgumentException Never: the allowances are not negative
     * @throws HilosException While advanced: whatever a subscriber raises on an announcement of the published rows
     */
    public function stageRemoteRtSnapshot(
        string $originNodeId,
        RtSyncStreamSnapshot $snapshot,
        Closure $settled,
        Closure $recover,
        Closure $askAgain,
        ?SignalDispatch $origin = null,
    ): Generator;

    /**
     * Answers a linked node's request for one more snapshot of an RT collection: a snapshot of
     * each area of it this node owns is cut into the stream of the link to that node, as at the
     * hand-over; a node that owns nothing of it cuts none.
     *
     * @param string $nodeId Node that asked
     * @param string $collectionKey RT collection it asked about
     */
    public function answerRtSnapshotRequest(string $nodeId, string $collectionKey): void;

    /**
     * Answers a linked node's announcement of what it reads: a snapshot of each area this node owns
     * of the collections the announcement added is cut into the stream of the link to that node, and
     * the answer naming the announcement follows them there ({@see RtSyncMesh::sendSourceInterestAnswered()}),
     * one that added nothing included.
     *
     * @param string $nodeId Node that announced
     * @param list<string> $addedCollectionKeys RT collections the announcement added to what that node reads
     * @param int $announcement Number of the announcement
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    public function answerSourceInterest(string $nodeId, array $addedCollectionKeys, int $announcement, ?SignalDispatch $origin = null): void;

    /**
     * Takes a linked node's answer to this node's announcement of what it reads: the copies that
     * waited for that node no longer do, and a copy nothing is awaited of any more is handed to the
     * workers that took its collection up meanwhile.
     *
     * @param string $nodeId Node that answered
     * @param int $announcement Number of the announcement it answered
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    public function noteSourceInterestAnswered(string $nodeId, int $announcement, ?SignalDispatch $origin = null): void;

    /**
     * Hands every RT collection this node owns to a node the mesh has just linked to.
     *
     * Called once per completed handshake, from the side that completed it, because that is the
     * first moment a frame can actually reach the other node. Membership is the wrong cue: a
     * node is a member as soon as a peer mentions it, which on a mesh of three is well before
     * this node has any link to it - the hand-over would be sent into nothing, and the handshake
     * that follows changes no membership and would never ask again.
     *
     * @param string $nodeId Node this one can now reach
     */
    public function handOverRtSnapshots(string $nodeId): void;

    /**
     * Asks a node the mesh has just linked to for the collections this one holds nothing of.
     *
     * The pair of {@see handOverRtSnapshots()}, called off the same completed handshake and for
     * the same reason — the link is the first moment a frame can reach the other node. It runs
     * after the hand-over rather than before it, because the answer is filtered by the reader
     * map the interest frame ahead of it fills in; asked first, the request would arrive at a
     * holder that has never heard this node reads anything.
     *
     * Which collections are missing is a question only the daemon can answer, so the transport
     * carries no list: it knows nothing of what this node holds.
     *
     * @param string $nodeId Node this one can now reach
     */
    public function askRtSnapshotsFromNode(string $nodeId): void;

    /**
     * Answers another node's request with the rows this one holds of the collections it named.
     *
     * The one path on which this node hands RT state to a peer without owning it, and it is the
     * request that opens the right: the asker holds nothing, so nothing of its can be overwritten
     * by what comes back. A collection this node holds no rows of is passed over in silence.
     *
     * @param string $nodeId Node that asked
     * @param list<string> $collectionKeys RT collections it asked about
     */
    public function answerRtSnapshotQuery(string $nodeId, array $collectionKeys): void;

    /**
     * Tops this node's copy of one RT collection up with rows it does not hold.
     *
     * The other way round from {@see stageRemoteRtSnapshot()}: nothing is replaced and nothing
     * is removed, because the sender owns none of what it sends and speaks for no scope. A row
     * already held, or claimed by an agent of this node, is passed over — the offer is a copy of
     * how things were on the holder, and anything already here is at least as current.
     *
     * That is also why the whole frame is never refused. A snapshot overlapping this node's own
     * claim is the symptom of a split truth source; an offer overlapping it is ordinary, since a
     * holder keeps replicas of rows this node writes.
     *
     * @param string $originNodeId Id of the node that wrote these rows
     * @param string $collectionKey RT collection being topped up
     * @param array<string, array<string, mixed>> $rows Rows by state id, as the holder keeps them
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws HilosException Whatever the applied write of the missing rows raises
     */
    public function applyRemoteRtReplicaOffer(string $originNodeId, string $collectionKey, array $rows, ?SignalDispatch $origin = null): void;

    /**
     * Tells the runtime that nothing more will arrive from a node until it links again.
     *
     * The replicas this node holds of that node's rows stop being kept up to date at this
     * moment, and go on being served — so the one thing that must not happen is that they stay
     * indistinguishable from rows that are current (HIL-711). The cue is the end of the node's
     * session, not the close of a link, because the session keeps what a cut link did not deliver;
     * the roster's liveness comes from the same session (HIL-1059), and a third node has no word
     * left to trust about it.
     *
     * The replicas are not all of it. Every row whose SOURCE is that node stops being current,
     * and the node's own row in the node-local cluster router is one of those — this node wrote
     * that row itself, out of its own observation, and the node it describes is exactly what can
     * no longer be heard from (HIL-876).
     *
     * @param string $nodeId Node that can no longer be reached
     * @param float $at Microtime of this node's clock when the node's session ended
     * @throws InvalidFormatException When a pending page recovery address is malformed
     */
    public function noteNodeUnreachable(string $nodeId, float $at): void;

    /**
     * Tells the runtime that a node is reachable again, thawing its router row alone.
     *
     * Called off the completed handshake, beside {@see handOverRtSnapshots()} and for the same
     * reason: the link carries the hand-over that confirms replicas. The handshake itself
     * thaws only the node's router row; replicas wait for a snapshot, delta, or holder offer.
     *
     * @param string $nodeId Node this one can reach again
     */
    public function noteNodeReachable(string $nodeId): void;
}
