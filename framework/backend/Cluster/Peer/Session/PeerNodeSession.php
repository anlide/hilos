<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Closure;
use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamKeptFrame;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Runtime\Stream\RtSyncStreamSnapshot;
use Hilos\TruthSource\RtReplicaConfirmation;
use Hilos\Utils\Logger;
use LogicException;
use Throwable;
use WeakMap;
use WeakReference;

/**
 * One node session with a single writer and, during replacement, overlapping readers.
 *
 * The session is the host of the ordinary RT stream to its node, both directions: this node's writes
 * out, and the node's in, each applied only as that node's own. The stream is opened on its first use
 * and lives until the session ends, so it goes on from the same place when the writer changes: a part
 * written to the old link and not answered is written again on the new one, in its place among the
 * numbered frames replayed there ({@see self::attachTo()}), and a write or a snapshot already begun
 * is not begun again. Between connections the stream waits for a writer: it cuts no part and writes
 * no answer. A new session is a new stream with a new id.
 *
 * The frames the node reads behind the writes streamed before them wait in the stream's queue here
 * ({@see self::writeInTurn()}), so a change of link neither moves nor drops them, and so do the waits
 * for the stream's answers ({@see self::afterRtWritesAnswered()}). Only the end of the session lets
 * go of them.
 *
 * Framework-first: the master owns these link handles and callbacks for this session's
 * lifetime. No worker or other node can use them, and a new master starts a new session. The stream,
 * the counts of frames waiting in it and the snapshot requests still open are bookkeeping of this one
 * session in this one process, read by it alone and gone with it - not a Hilos::$rt collection, which
 * would replicate them to workers and nodes that never read them.
 */
final class PeerNodeSession
{
    public readonly PeerSession $session;
    /** @var WeakMap<PeerRequestReply, Closure(): void> Withdraws deferred demand on the exact session's end */
    public readonly WeakMap $deferredReplies;
    /** Last identity certified by a writer, kept across a cut for broadcast filters. */
    public private(set) ?NodeIdentity $identity = null;
    public private(set) ?PeerLink $lastReader = null;
    /** Monotonic expiry after a writer cut, retained while the master changes event loops. */
    public ?float $disconnectDeadline = null;
    public ?EventLoopTimer $disconnectTimer = null;
    /** Invalidates callbacks from both a previous cut and a previous loop binding. */
    public private(set) int $disconnectGeneration = 0;
    /**
     * Times the session was left without a writer: its link cut or closed with no other in its place. A replacement
     * of the link by another is none. Work that must not straddle such a break compares the count it began under
     * ({@see PeerServer::nodeSessionGuard()}): the session may have a writer again by the time it looks.
     */
    public private(set) int $writerLosses = 0;
    /**
     * The node announced its own departure on this session ({@see PeerServer::onNodeLeaving()}). The session lives on
     * and its frames are still read, but no wait for the node's return follows: the close of its writer ends it at once,
     * and a silence that runs out ends it as a leave. A writer that takes the session again brings the node back.
     */
    public bool $announcedLeave = false;
    private ?PeerLink $link = null;
    private ?PeerSessionBinding $firstBinding = null;
    private ?PeerSessionBinding $lastBinding = null;
    /** @var ?Closure(): void Dispatches the already parsed frame on its source link during receive */
    private ?Closure $delivery = null;
    /** The ordinary RT stream of this session, null until its first use */
    private ?RtSyncStreamChannel $rtSyncStream = null;
    /** Whether the session ended or the master retired it: the stream takes no more, and nothing waits for it */
    private bool $rtSyncStreamClosed = false;
    /**
     * @var array<string, true> RT collections the node was asked one more snapshot of, until a snapshot of the
     *      collection reaches the stream's host ({@see self::requestRtSnapshot()})
     */
    private array $rtSnapshotsAsked = [];
    /**
     * @var array<string, true> RT collections whose last snapshot from the node a live change here canceled,
     *      until one of them is published ({@see self::requestRtSnapshotAgain()})
     */
    private array $rtSnapshotsContested = [];
    /** @var array<string, int> Frames naming each agent that wait for their turn behind the stream's writes, until written */
    private array $waitingInTurn = [];
    /** Placement announcements that a following Stop must not overtake. */
    private int $waitingPlacementTurns = 0;

    /**
     * @param PeerServer $server Peer server of this node: the ports of the session's RT stream
     * @param string $nodeId Certified peer node
     * @param string $id Session identity minted by the acceptor
     * @param string $remoteStart Peer master start from the handshake
     * @param Closure(self, PeerSessionEndReason, PeerSessionRemainder): void $ended Reports the session and its outstanding frames
     * @param PeerCleanup $cleanup Server-owned release queue
     */
    public function __construct(
        private readonly PeerServer $server,
        public readonly string $nodeId,
        public readonly string $id,
        public readonly string $remoteStart,
        Closure $ended,
        PeerCleanup $cleanup = new PeerCleanup(),
    ) {
        $this->deferredReplies = new WeakMap();
        $this->session = new PeerSession(
            fn () => ($this->delivery)(),
            fn (PeerSessionEndReason $reason, PeerSessionRemainder $leftover) => $ended($this, $reason, $leftover),
            cleanup: $cleanup,
        );
    }

    /**
     * The master is leaving and has no successor transport for this session: its RT stream takes no more
     * and the waits for its answers end, as on a final drain ({@see self::closeRtSyncStream()}). The frames
     * still waiting behind the stream's writes are the server's to surrender first
     * ({@see self::takeUnsentTurns()}).
     *
     * @throws Throwable First failure of a wait told its answers will not come, once the session is retired
     */
    public function retire(): void
    {
        $this->releaseDisconnectTimer();
        try {
            $this->closeRtSyncStream();
        } finally {
            $this->session->retire();
            $this->releaseDeferredReplies();
            $this->link = null;
            $this->lastReader = null;
            while (($link = $this->boundLink()) !== null) {
                $link->releaseSessionBinding();
            }
        }
    }

    /** Withdraw only demands collected on this generation. A replacement writer keeps them. */
    public function releaseDeferredReplies(): void
    {
        // Withdrawing demand may release the last strong reference to its handle.
        foreach (clone $this->deferredReplies as $reply => $withdraw) {
            unset($this->deferredReplies[$reply]);
            try {
                $withdraw();
            } catch (Throwable $failure) {
                Logger::warning("Failed to withdraw a deferred peer request: {$failure->getMessage()}");
            }
        }
    }

    /** @return ?PeerLink Current writer, or null between connections */
    public function link(): ?PeerLink
    {
        return $this->link;
    }

    /** @return PeerSessionEndReason Why the session ends when its node is heard no more: a leave if the node announced one */
    public function silenceEndReason(): PeerSessionEndReason
    {
        return $this->announcedLeave ? PeerSessionEndReason::Left : PeerSessionEndReason::Silence;
    }

    /** @return ?PeerLink Current writer while it still takes frames, or null between connections and once it is closing */
    public function writer(): ?PeerLink
    {
        return $this->link === null || $this->link->shouldClose() ? null : $this->link;
    }

    /**
     * Makes the link the session's writer. What the old writer was handed and the peer has not
     * acknowledged goes to the new one in the order the old one carried it: the numbered frames the
     * session replays, and among them the parts the RT stream keeps unanswered, each behind the last
     * position that preceded it there ({@see PeerSession::attach()}). The stream then goes on where it
     * stood ({@see RtSyncStreamChannel::resumeOnWriter()}).
     *
     * @param PeerLink $link New writer, which can also receive session frames
     * @param int $peerReceivedThrough Cursor agreed in the handshake
     * @return bool Whether this link became the writer
     * @throws PeerTransportException If the peer claims a position never written
     * @throws InvalidArgumentException If a retained position cannot form a numbered envelope
     * @throws LogicException When the stream's work protocol broke as it went on, or a part it kept carries no mark
     * @throws InvalidFormatException Never: the parts and answers the stream writes are valid
     */
    public function attachTo(PeerLink $link, int $peerReceivedThrough): bool
    {
        if ($this->rtSyncStream === null) {
            return $this->attachWriter($link, $peerReceivedThrough, []);
        }
        $attached = false;
        $this->rtSyncStream->resumeOnWriter(function (array $kept) use ($link, $peerReceivedThrough, &$attached): void {
            $attached = $this->attachWriter($link, $peerReceivedThrough, $kept);
        });
        return $attached;
    }

    /**
     * @param PeerLink $link Newly bound transport
     * @return PeerSessionBinding Exact membership handle for its physical close
     */
    public function addBinding(PeerLink $link): PeerSessionBinding
    {
        $binding = new PeerSessionBinding($link);
        $binding->previous = $this->lastBinding;
        if ($this->lastBinding === null) {
            $this->firstBinding = $binding;
        } else {
            $this->lastBinding->next = $binding;
        }
        $this->lastBinding = $binding;
        return $binding;
    }

    /**
     * The RT stream stays where it is and waits for the next writer: nothing of it is dropped or told.
     *
     * @param PeerLink $link Closing link that owned the writer
     */
    public function detachFrom(PeerLink $link): void
    {
        if ($this->link === $link) {
            $this->session->detach();
            $this->link = null;
            ++$this->writerLosses;
        }
    }

    /**
     * The ordinary RT stream of this session, opened on first use.
     *
     * An operation is received with the receipt taken when its final part arrived, and applied by the
     * server as this session's node even if the link it came on closed in between. A snapshot of a
     * collection is handed to the server at its head, and the server hands its staging back as the
     * stream's work ({@see PeerServer::onRtSyncStreamReceived()}); a link closing does not stop its
     * reading - the rest of it comes on the next writer's link, and only the end of the session gives it up.
     *
     * A row the stream holds after refusing the node's write is marked by the master, which tells the
     * workers that read the row, since their copies came from this node's and froze with it; there is
     * no writing worker to leave out. Without a master's mark it is marked in this process alone.
     * Either way the first row held of a collection asks the node for a snapshot of it
     * ({@see self::requestRtSnapshot()}).
     *
     * Each part is kept with the session position admitted as it was written
     * ({@see PeerSession::admittedThrough()}): the place it goes back to among the frames replayed on
     * another writer.
     *
     * @return RtSyncStreamChannel Stream of this session
     */
    public function rtSyncStream(): RtSyncStreamChannel
    {
        return $this->rtSyncStream ??= $this->openRtSyncStream();
    }

    /**
     * Writes a frame for the node in its turn among the operations of the session's RT stream
     * ({@see RtSyncStreamChannel::writeInTurn()}): at once while the stream is not open or has nothing
     * unsent, otherwise behind the final part of the last operation taken before it. The frame is
     * counted as waiting until its turn comes - by the agent it names, and as a placement turn - so the
     * sender can put a later frame of the same agent, or a Stop, behind it ({@see self::waitsInTurn()},
     * {@see self::waitsForPlacementTurn()}). The queue is the session's: a frame waiting in it stays
     * through a cut and through a change of writer, and the writer is chosen when its turn comes.
     *
     * @param Closure(): void $write Writes the frame to the writer the session has at that moment, or keeps it without one
     * @param ?string $agentId Agent the frame names, or null when it names none
     * @param bool $placementTurn Whether a following Stop must not overtake the frame
     */
    public function writeInTurn(Closure $write, ?string $agentId = null, bool $placementTurn = false): void
    {
        if ($this->rtSyncStream === null) {
            $write();

            return;
        }
        if ($agentId !== null) {
            $this->waitingInTurn[$agentId] = ($this->waitingInTurn[$agentId] ?? 0) + 1;
        }
        if ($placementTurn) {
            ++$this->waitingPlacementTurns;
        }
        $this->rtSyncStream->writeInTurn(function () use ($write, $agentId, $placementTurn): void {
            if ($agentId !== null && --$this->waitingInTurn[$agentId] === 0) {
                unset($this->waitingInTurn[$agentId]);
            }
            if ($placementTurn) {
                --$this->waitingPlacementTurns;
            }
            $write();
        });
    }

    /**
     * @param ?string $agentId Agent a frame names, or null when it names none
     * @return bool Whether a frame naming that agent still waits for its turn behind the stream's writes
     */
    public function waitsInTurn(?string $agentId): bool
    {
        return $agentId !== null && isset($this->waitingInTurn[$agentId]);
    }

    /** @return bool Whether a placement query or release still waits for its turn behind the stream's writes */
    public function waitsForPlacementTurn(): bool
    {
        return $this->waitingPlacementTurns > 0;
    }

    /**
     * Tells $then once the node answered every RT operation the session's stream took before this call
     * ({@see RtSyncStreamChannel::afterAnswered()}). A cut or a change of link does not end the wait: the
     * stream goes on on the next writer, and the answers come there. The end of the session does, and so
     * does the master's exit ({@see self::retire()}). At once when the stream took nothing or the session
     * is over. Ready callbacks all run before their first failure is rethrown - to this call, or to the
     * read of the answer they waited for. At the end of the session nothing is rethrown: the server tells
     * the waits on its own pass and reports what one raises ({@see self::takeRtAnswerWaits()}).
     *
     * @param Closure(): void $then Told the writes are answered
     */
    public function afterRtWritesAnswered(Closure $then): void
    {
        if ($this->rtSyncStream === null || $this->rtSyncStreamClosed) {
            $then();

            return;
        }
        $this->rtSyncStream->afterAnswered($then);
    }

    /**
     * Lifts the hold the session's stream keeps on the rows of a collection whose operation it refused,
     * once the node's snapshot of the collection was applied here; the snapshot also ends a run of its
     * canceled predecessors ({@see self::requestRtSnapshotAgain()}). A session that never opened its
     * stream holds nothing.
     *
     * @param string $collectionKey Collection the snapshot replaced
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    public function recoverRtSyncStream(string $collectionKey, ?SignalDispatch $origin = null): void
    {
        unset($this->rtSnapshotsContested[$collectionKey]);
        $this->rtSyncStream?->recover($collectionKey, $origin);
    }

    /**
     * Asks the node for one more snapshot of an RT collection whose last snapshot was canceled here
     * before its publication ({@see self::requestRtSnapshot()}). A live change of the area that cancels
     * the second snapshot in a row is a writer here every cut of that node misses - a second owner of
     * the area - and asking again would only be canceled again: that one is not asked again, and the
     * next event asks (a hold, a hand-over), as after a refusal. A publication of the collection's
     * snapshot ends the run ({@see self::recoverRtSyncStream()}), and so does a cancellation for another
     * cause. The run is the session's and outlives a change of link. Between connections nothing is asked
     * and nothing is to come of this call: the link that continues the session hands the collection over on
     * its handshake.
     *
     * @param string $collectionKey Collection whose snapshot was canceled
     * @param bool $byLiveChange Whether a live change of the snapshot's area here canceled it
     * @return bool Whether another snapshot of the collection is asked for and still to come
     */
    public function requestRtSnapshotAgain(string $collectionKey, bool $byLiveChange): bool
    {
        if ($this->writer() === null) {
            return false;
        }
        if ($byLiveChange && isset($this->rtSnapshotsContested[$collectionKey])) {
            Logger::warning("A write here canceled the RT snapshot of {$collectionKey} from node '{$this->nodeId}'"
                . ' twice in a row: two owners of its area; another is asked for on the next event only');

            return false;
        }
        if ($byLiveChange) {
            $this->rtSnapshotsContested[$collectionKey] = true;
        } else {
            unset($this->rtSnapshotsContested[$collectionKey]);
        }
        $this->requestRtSnapshot($collectionKey);

        return isset($this->rtSnapshotsAsked[$collectionKey]);
    }

    /**
     * Asks the node for one more snapshot of an RT collection, this node's copy of its rows having lost
     * its base: the stream holds a row of it after refusing its operation, or a snapshot of it was
     * canceled before its publication. One request waits per collection, until a snapshot of it reaches
     * the stream's host, through a change of link as well. Between connections nothing is asked: the
     * link that continues the session hands the collection over on its handshake. A node that owns
     * nothing of the collection any more answers with no snapshot, and the request goes on waiting until
     * the next hand-over of the collection in this session.
     *
     * @param string $collectionKey Collection to ask a snapshot of
     */
    public function requestRtSnapshot(string $collectionKey): void
    {
        $writer = $this->writer();
        if (isset($this->rtSnapshotsAsked[$collectionKey]) || $writer === null) {
            return;
        }
        $this->rtSnapshotsAsked[$collectionKey] = true;
        $writer->sendRtSnapshotRequest($collectionKey);
    }

    /**
     * The session's writer drains with no successor to carry the rest: every frame still waiting behind
     * the stream's writes is written at once, in the order it was queued
     * ({@see RtSyncStreamChannel::releaseWaiting()}), and the waits for the stream's answers end. The waits
     * are told even when a frame's write raises; the first failure reaches the caller.
     *
     * @throws Throwable First failure of a released frame or of a wait told its answers will not come
     */
    public function drainRtSyncStream(): void
    {
        if ($this->rtSyncStream === null) {
            return;
        }
        $failure = null;
        try {
            $this->rtSyncStream->releaseWaiting();
        } catch (Throwable $raised) {
            $failure = $raised;
        }
        try {
            $this->rtSyncStream->endAnswerWaits();
        } catch (Throwable $raised) {
            $failure ??= $raised;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Takes the frames still waiting for their turn behind the stream's writes, for the owner to
     * surrender once the session is over or the master leaves ({@see RtSyncStreamChannel::takeUnsentWrites()}):
     * no writer will carry them.
     *
     * @return ?Closure(): bool Discards one waiting frame per call until empty, or null when none waits
     */
    public function takeUnsentTurns(): ?Closure
    {
        $this->waitingInTurn = [];
        $this->waitingPlacementTurns = 0;

        return $this->rtSyncStream?->takeUnsentWrites();
    }

    /**
     * Takes the waits for the stream's answers out of the stream, for the server to end on its own pass
     * when the session ends ({@see RtSyncStreamChannel::takeAnswerWaits()}): whoever ended the session, and
     * on whatever stack, the end then tells none of them there.
     *
     * @return ?Closure(): void Ends the waits taken, raising the first failure once all are told; null when none waits
     */
    public function takeRtAnswerWaits(): ?Closure
    {
        return $this->rtSyncStream?->takeAnswerWaits();
    }

    /**
     * The session is over: its RT stream takes no more. A snapshot whose parts were still being read is
     * given up - its rest will never come, and the staging of it here cancels what it staged
     * ({@see RtSyncStreamChannel::close()}) - and the waits for the stream's answers end, as no answer
     * comes any more ({@see self::afterRtWritesAnswered()}). The waits are told even when the stream's
     * close raises; the first failure reaches the caller. Only the master's exit leaves waits to be told
     * here ({@see self::retire()}): at the end of a session the server has taken them out before this call
     * ({@see self::takeRtAnswerWaits()}).
     *
     * @throws Throwable First failure of the close or of a wait told its answers will not come
     */
    public function closeRtSyncStream(): void
    {
        $this->rtSyncStreamClosed = true;
        if ($this->rtSyncStream === null) {
            return;
        }
        $failure = null;
        try {
            $this->rtSyncStream->close();
        } catch (Throwable $raised) {
            $failure = $raised;
        }
        try {
            $this->rtSyncStream->endAnswerWaits();
        } catch (Throwable $raised) {
            $failure ??= $raised;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @param bool $keepDeadline Preserve the original cut's expiry for a new loop binding */
    public function releaseDisconnectTimer(bool $keepDeadline = false): void
    {
        ++$this->disconnectGeneration;
        $this->disconnectTimer?->close();
        $this->disconnectTimer = null;
        if (!$keepDeadline) {
            $this->disconnectDeadline = null;
        }
    }

    /** @return ?PeerLink Next transport still bound to this generation */
    public function boundLink(): ?PeerLink
    {
        return $this->firstBinding?->link;
    }

    /** @return list<PeerLink> Every transport still bound to this generation, the earliest bound first */
    public function boundLinks(): array
    {
        $links = [];
        for ($binding = $this->firstBinding; $binding !== null; $binding = $binding->next) {
            $links[] = $binding->link;
        }
        return $links;
    }

    /**
     * @param PeerLink $link Reader whose inbound ended
     * @param ?PeerLink $previous Reader still holding its input
     */
    public function releaseReader(PeerLink $link, ?PeerLink $previous): void
    {
        if ($this->lastReader === $link) {
            $this->lastReader = $previous;
        }
    }

    /** @param PeerSessionBinding $binding Exact membership released by the closing transport */
    public function removeBinding(PeerSessionBinding $binding): void
    {
        if ($binding->previous === null) {
            $this->firstBinding = $binding->next;
        } else {
            $binding->previous->next = $binding->next;
        }
        if ($binding->next !== null) {
            $binding->next->previous = $binding->previous;
        } else {
            $this->lastBinding = $binding->previous;
        }
    }

    /**
     * @param PeerSessionEnvelope $envelope Numbered frame from either reader
     * @param Closure(): void $deliver Dispatches this frame on the connection it arrived on
     * @throws PeerTransportException If a position is invalid or the handler refuses the frame
     * @throws InvalidArgumentException If a newly admitted position cannot form a numbered envelope
     */
    public function receive(PeerSessionEnvelope $envelope, Closure $deliver): void
    {
        $previous = $this->delivery;
        $this->delivery = $deliver;
        try {
            $this->session->receive($envelope);
        } finally {
            $this->delivery = $previous;
        }
    }

    /**
     * @param PeerLink $link New writer
     * @param int $peerReceivedThrough Cursor agreed in the handshake
     * @param list<RtSyncStreamKeptFrame> $kept Parts the RT stream keeps unanswered, in ascending position
     * @return bool Whether this link became the writer
     * @throws PeerTransportException If the peer claims a position never written
     * @throws InvalidArgumentException If a retained position cannot form a numbered envelope
     * @throws LogicException When a kept part carries no mark: this session's stream gives every part one
     */
    private function attachWriter(PeerLink $link, int $peerReceivedThrough, array $kept): bool
    {
        $marks = [];
        foreach ($kept as $part) {
            if ($part->mark === null) {
                // Not read as zero: zero is a mark of its own, the place ahead of every frame replayed.
                throw new LogicException("A part kept by the RT stream of the session to '{$this->nodeId}' carries no mark");
            }
            $marks[] = $part->mark;
        }
        $attached = $this->session->attach(
            $link->writeSessionEnvelope(...),
            $peerReceivedThrough,
            $link->queueSessionRange(...),
            $marks,
            // Straight into the link's FIFO: the link is this session's writer only once the attach returns.
            static fn (int $index) => $link->sendEncodedFrame(new PeerRtSyncStreamDTO($kept[$index]->frame)->toJson()),
        );
        if (!$attached) {
            return false;
        }
        $this->releaseDisconnectTimer();
        $this->link = $link;
        $this->identity = $link->remoteIdentity();
        $link->bindSession($this);
        $this->lastReader = $link;
        return true;
    }

    /** @return RtSyncStreamChannel New stream of this session, wired to its server's ports and its current writer */
    private function openRtSyncStream(): RtSyncStreamChannel
    {
        $session = WeakReference::create($this);
        $server = $this->server;
        $nodeId = $this->nodeId;
        $hold = $server->rtSyncStreamHold();

        return new RtSyncStreamChannel(
            static function (RtSyncStreamFrame $frame) use ($session): void {
                $session->get()?->writer()?->sendFrame(new PeerRtSyncStreamDTO($frame));
            },
            static function (
                RtSyncStreamOperation|RtSyncStreamSnapshot $operation,
                Closure $settled,
                ?RtReplicaConfirmation $receipt = null,
                ?SignalDispatch $origin = null,
            ) use ($session, $server, $nodeId): ?Generator {
                $owner = $session->get();
                if ($owner !== null && $operation instanceof RtSyncStreamSnapshot) {
                    unset($owner->rtSnapshotsAsked[$operation->collectionKey]);
                }

                return $server->onRtSyncStreamReceived($nodeId, $operation, $settled, $receipt, $origin, $owner);
            },
            $server->rtSyncStreamWake(),
            receipt: static fn (): ?RtReplicaConfirmation => $server->rtSyncReceipt($nodeId),
            staleness: static function (
                string $collectionKey,
                array $stateIds,
                ?float $since,
                ?SignalDispatch $origin = null,
            ) use ($session, $hold): void {
                if ($hold !== null) {
                    $hold(null, $collectionKey, $stateIds, $since, $origin);
                } elseif ($since === null) {
                    RtStaleness::clear($collectionKey, $stateIds);
                } else {
                    RtStaleness::mark($collectionKey, $stateIds, $since);
                }
                if ($since !== null) {
                    $session->get()?->requestRtSnapshot($collectionKey);
                }
            },
            hasWriter: static fn (): bool => $session->get()?->writer() !== null,
            // A part is written only to the session's writer, so the session is there to be asked; zero is a mark of its own.
            mark: static fn (): int => $session->get()?->session->admittedThrough()
                ?? throw new LogicException("The RT stream of the session to '{$nodeId}' wrote a part after its session was gone"),
        );
    }
}
