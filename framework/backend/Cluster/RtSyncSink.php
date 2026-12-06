<?php

declare(strict_types=1);

namespace Hilos\Cluster;

use Hilos\Core\Daemon\RtCopyConfirmation;
use Hilos\Core\Daemon\SignalDispatch;
use Closure;
use Generator;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;

use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerSourceInterestAnsweredDTO;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\Stream\RtSyncStreamSnapshot;
use Hilos\TruthSource\RtReplicaConfirmation;
use Hilos\HilosException;
use LogicException as NativeLogicException;
use Throwable;

/**
 * Local port between the peer transport and the daemon's runtime state.
 *
 * Mostly the receiving half of cross-node RT replication: when a peer broadcasts a
 * {@see PeerRtSyncStreamDTO}, the transport passes it through this seam to the daemon master, which
 * applies it to the read-only copy this node holds and fans it out to its own workers. The
 * seam exists for the same reason {@see AgentSignalSink} does — the transport must not reach
 * into the daemon, and a test supplies a fake so the transport runs without one.
 *
 * The transport starts the lookup for missing collections through {@see askRtSnapshotsFromNode()}
 * after publishing this node's interest. The daemon knows which collections need holders.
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
     * @param PeerNodeSession $session Exact reader asking for the snapshot
     * @param string $collectionKey RT collection whose area is missing
     * @param int $repairId Exact attempt in that session
     * @param ?SignalDispatch $origin Causal FIFO operation
     */
    public function answerRtSnapshotRequest(PeerNodeSession $session, string $collectionKey, int $repairId, ?SignalDispatch $origin = null): void;

    /**
     * @param PeerNodeSession $session Exact reader that published its interest
     * @param list<string> $addedCollectionKeys RT collections newly read by that session
     * @param int $version Version to answer after taking the snapshots
     * @param ?SignalDispatch $origin Causal FIFO operation
     */
    public function answerSourceInterest(PeerNodeSession $session, array $addedCollectionKeys, int $version, ?SignalDispatch $origin = null): void;

    /** @param PeerNodeSession $session Exact recipient whose initial addressing was queued */
    public function beginSourceInterestSubscription(PeerNodeSession $session): void;

    /**
     * @param PeerNodeSession $session Exact recipient whose initial addressing finished
     * @param SignalDispatch $dispatch The subscription's source operation
     * @return ?Generator<int, void> Waiting readers that can proceed when the addressing barrier lifts
     */
    public function finishSourceInterestSubscription(PeerNodeSession $session, SignalDispatch $dispatch): ?Generator;

    /**
     * @param PeerNodeSession $session Exact recipient about to take a version
     * @param int $version Version about to be written
     * @param list<string> $collections RT interest advertised in the frame
     * @param bool $snapshot Whether the session starts from this picture
     */
    public function addressSourceInterest(PeerNodeSession $session, int $version, array $collections, bool $snapshot): void;

    /**
     * @param PeerNodeSession $session Live recipient whose admission failed
     * @param int $version Refused version
     * @param list<string> $collections RT interest advertised in the frame
     * @return Generator<int, void> Applies the refusal to the addressed debts
     */
    public function refuseSourceInterest(PeerNodeSession $session, int $version, array $collections): Generator;

    /**
     * @param PeerNodeSession $session Exact sender of the version or repair answer
     * @param PeerSourceInterestAnsweredDTO $answer Outcome after preceding snapshots
     * @param ?SignalDispatch $origin Causal FIFO operation
     */
    public function noteSourceInterestAnswered(PeerNodeSession $session, PeerSourceInterestAnsweredDTO $answer, ?SignalDispatch $origin = null): void;

    /**
     * @param PeerNodeSession $session Exact source of the missing area
     * @param string $collectionKey Collection whose area is missing
     * @param int $repairId Repair taken by that session before sending
     */
    public function noteRtSnapshotRepair(PeerNodeSession $session, string $collectionKey, int $repairId): void;

    /**
     * @param list<string> $collectionKeys Collections selected for a holder query
     * @return list<string> Collections that can still be asked about at delivery
     */
    public function rtCopiesAvailableForQuery(array $collectionKeys): array;

    /** @return ?RtCopyConfirmation Local master gate for exact peer work, when present */
    public function rtCopyConfirmation(): ?RtCopyConfirmation;

    /**
     * @param string $collectionKey Collection to check again before sending a query
     * @param bool $evenHeld Whether local rows leave the question applicable
     * @return bool Whether this reader can still benefit from the requested rows
     */
    public function canQueryRtHolder(string $collectionKey, bool $evenHeld): bool;

    /**
     * @param PeerNodeSession $session Exact recipient now able to serve the interest
     * @param string $collectionKey Collection whose deferred request was reconsidered
     * @param bool $reconsideredRepair Whether a former repair barrier may now be open for other readers
     */
    public function noteRtInterestAdmissionProgress(PeerNodeSession $session, string $collectionKey, bool $reconsideredRepair = false): void;

    /**
     * Asks a node the mesh has just linked to for the collections this one holds nothing of.
     *
     * The initial query follows the session's source interest snapshot. The holder filters its
     * offers through the reader map that the snapshot fills in.
     *
     * Which collections are missing is a question only the daemon can answer, so the transport
     * carries no list: it knows nothing of what this node holds.
     *
     * @param PeerNodeSession $session Exact initial recipient after its interest snapshot
     */
    public function askRtSnapshotsFromNode(PeerNodeSession $session): void;

    /**
     * Answers another node's request with the rows this one holds of the collections it named.
     *
     * The one path on which this node hands RT state to a peer without owning it, and it is the
     * request that opens the right: the asker holds nothing, so nothing of its can be overwritten
     * by what comes back. A collection this node holds no rows of is passed over in silence.
     *
     * @param PeerNodeSession $session Exact session that asked
     * @param list<string> $collectionKeys RT collections it asked about
     * @return Generator<int, void> Preparation and delivery in the query's FIFO position
     * @throws InvalidArgumentException When the pass allowance refuses a request
     * @throws InvalidFormatException When a stored row identity is malformed
     * @throws NativeLogicException When a source's version pages closed under the read
     */
    public function answerRtSnapshotQuery(PeerNodeSession $session, array $collectionKeys): Generator;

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
     * @param PeerNodeSession $session Exact session of the holder offering these rows
     * @param string $originNodeId Id of the node that wrote these rows
     * @param string $collectionKey RT collection being topped up
     * @param array<string, array<string, mixed>> $rows Rows by state id, as the holder keeps them
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws HilosException Whatever the applied write of the missing rows raises
     */
    public function applyRemoteRtReplicaOffer(
        PeerNodeSession $session, string $originNodeId, string $collectionKey, array $rows, ?SignalDispatch $origin = null,
    ): void;

    /**
     * Captures receipt loss and freezes this copy before other end observers resume work. The sink
     * confirms the session freeze once its original worker visits have finished.
     *
     * @param PeerNodeSession $session Exact session whose incoming receipts have ended
     * @param float $at Receiver's loss moment
     * @throws Throwable When an original worker visit refuses the freeze
     */
    public function freezeRtSessionReplicas(PeerNodeSession $session, float $at): void;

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
     * @param ?PeerNodeSession $ended Exact generation whose debt the freeze completes, if there is one
     * @throws Throwable When a legacy freeze or pending page recovery fails
     */
    public function noteNodeUnreachable(string $nodeId, float $at, ?PeerNodeSession $ended = null): void;

    /**
     * Tells the runtime that a node is reachable again, thawing its router row alone.
     *
     * The completed handshake thaws only the node's router row. Replicas wait for a snapshot,
     * delta, or holder offer.
     *
     * @param string $nodeId Node this one can reach again
     */
    public function noteNodeReachable(string $nodeId): void;
}
