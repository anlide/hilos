<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Closure;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Generator;
use Hilos\Cluster\Peer\Topic\MembershipVoting;
use Hilos\Cluster\Peer\Topic\FreezePeerTurn;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotRequestDTO;
use Hilos\Core\Daemon\RtReadInterest;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Cluster\Peer\Topic\PeerPlacementTopicSession;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Core\EventLoop\EventLoop;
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
use Random\RandomException;
use SplQueue;
use stdClass;
use Throwable;
use WeakMap;
use WeakReference;

/**
 * One node session with a single writer. A link the writer replaced parses nothing more; what it was still to bring
 * the node sends again on the new one.
 *
 * The session is the host of the ordinary RT stream to its node, both directions: this node's writes
 * out, and the node's in, each applied only as that node's own. The stream is opened on its first use
 * and lives until the session ends, so it goes on from the same place when the writer changes: a part
 * written to the old link and not answered is written again on the new one, in its place among the
 * numbered frames replayed there ({@see self::attachTo()}), and a write or a snapshot already begun
 * is not begun again. Between connections the stream waits for a writer: it cuts no part and writes
 * no answer. A new session is a new stream with a new id.
 *
 * Waits for the stream's answers also survive a link change ({@see self::afterRtWritesAnswered()}).
 *
 * Incoming control waiting on this stream's terminal prefix belongs to the same generation. RT progress
 * schedules release on the master's peer work queue without dispatching from the RT callback.
 *
 * Framework-first: the master owns these link handles and callbacks for this session's
 * lifetime. No worker or other node can use them, and a new master starts a new session. The stream,
 * the counts of frames waiting in it and the snapshot requests still open are bookkeeping of this one
 * session in this one process, read by it alone and gone with it - not a Hilos::$rt collection, which
 * would replicate them to workers and nodes that never read them.
 */
final class PeerNodeSession
{
    public const float RT_SNAPSHOT_ANSWER_TIMEOUT_SECONDS = 30.0;

    public readonly PeerSession $session;
    /** @var WeakMap<PeerRequestReply, Closure(): void> Withdraws deferred demand on the exact session's end */
    public readonly WeakMap $deferredReplies;
    /**
     * @var WeakMap<WeakReference<PeerSession>, WeakMap<Closure, WeakReference<PeerSession>>> Pending file refusals by destination.
     * Each callback keeps its destination's weak reference in this index until handoff or refusal.
     */
    private readonly WeakMap $uploadRefusals;
    /** Highest numbered return of a known file refusal on this generation. */
    public int $uploadRefusalPosition = 0;
    /** @var WeakMap<WeakReference<PeerSession>, WeakMap<Closure, WeakReference<PeerSession>>> Ordinary relay outcomes by destination. */
    private readonly WeakMap $actionRelayRefusals;
    /** @var WeakMap<Closure, true> Proven refusals owned by the dispatcher or by a return position awaiting its first offer. */
    private readonly WeakMap $actionRefusals;
    /** Last identity certified by a writer, kept across a cut for broadcast filters. */
    public private(set) ?NodeIdentity $identity = null;
    /** Voting fact from the most recent writer agreement on this generation. */
    public private(set) ?MembershipVoting $handshakeVoting = null;
    /** Monotonic expiry after a writer cut, retained while the master changes event loops. */
    public ?float $disconnectDeadline = null;
    public ?EventLoopTimer $disconnectTimer = null;
    /** @var ?WeakMap<PeerLink, float> Original read times of eligible hellos through resume activation */
    public ?WeakMap $pendingHelloReadTimes = null;
    /** Invalidates callbacks from both a previous cut and a previous loop binding. */
    public private(set) int $disconnectGeneration = 0;
    /**
     * Times the session lost its writer with no other in its place, reported on the peer session row.
     * A live replacement does not increment it.
     */
    public private(set) int $writerLosses = 0;
    /**
     * The node announced its own departure on this session ({@see PeerServer::onNodeLeaving()}). The session lives on
     * and its frames are still read, but no wait for the node's return follows: the close of its writer ends it at once,
     * and a silence that runs out ends it as a leave. A writer that takes the session again brings the node back.
     */
    public bool $announcedLeave = false;
    /** Invalidates work accepted before an announced departure even if the same session returns. */
    public int $announcedLeaves = 0;
    /** @var ?Closure(): void Unclaimed notification for the announced leave currently on the master's stack */
    public ?Closure $pendingLeaveNotification = null;
    /** Local leaving change: null before shutdown, zero while awaiting a position, then its numbered position. */
    public ?int $leavingPosition = null;
    /** Receiver's loss moment, recorded before any other end observer runs. */
    public private(set) ?float $rtReplicaLossAt = null;
    /** The master and its original worker recipients have all taken the freeze. */
    public private(set) bool $rtReplicasFrozen = false;
    public readonly PeerRtSnapshotEnd $rtSnapshotEnd;

    /**
     * The session owes a re-read of its database copies until its first full hand-over completes
     * ({@see PeerServer::onHandshakeComplete()}). The debt expires if the session ends first.
     */
    private bool $dbReReadOwed = true;
    private ?PeerLink $link = null;
    private ?PeerSessionBinding $firstBinding = null;
    private ?PeerSessionBinding $lastBinding = null;
    private ?PeerAfterHold $incomingHold = null;
    /** Upload payloads kept for replay until a reverse upload receipt or the end of this generation. */
    public private(set) ?PeerUploadStream $uploadStream = null;
    /** Source portions awaiting acceptance, and receiver portions awaiting local consumption, respectively. */
    public readonly PeerUploadFileOrder $sentUploadFiles;
    public readonly PeerUploadFileOrder $receivedUploadFiles;
    /** The ordinary RT stream of this session, null until its first use */
    public private(set) ?RtSyncStreamChannel $rtSyncStream = null;
    /** Whether the session ended or the master retired it: the stream takes no more, and nothing waits for it */
    private bool $rtSyncStreamClosed = false;
    private ?PeerSourceInterestAdmission $sourceInterestAttempt = null;
    private ?PeerSourceInterestAdmission $admittedSourceInterest = null;
    private bool $tookSourceInterestPicture = false;
    private bool $sourceInterestStale = false;
    /** @var array<string, true> Names visited in the current physical publication */
    private array $sourceInterestVisited = [];
    /** @var array<string, true> Names in the recipient's last usable picture */
    private array $admittedSourceInterestKeys = [];
    /** @var array<string, PeerRtSnapshotWait> Latest repair per collection, including a wait that timed out */
    private array $rtSnapshotRepairs = [];
    /** @var array<int, string> Collections indexed by their current session-wide repair id */
    private array $rtSnapshotRepairCollections = [];
    private int $nextRtSnapshotRepair = PeerRtSnapshotRequestDTO::FIRST_REPAIR_ID;
    /**
     * @var array<string, RtReadInterest|true> Reading during which a live change here canceled this node's last snapshot,
     *      until one of them is published ({@see self::requestRtSnapshotAgain()})
     */
    private array $rtSnapshotsContested = [];
    /** @var array<string, PeerPlacementTopicSession> Opted-in topics keyed by name, owned by this exact session */
    private array $placementTopics = [];

    /** Freeze publications that have a turn but no final numbered part yet. */
    private int $waitingFreezeTurns = 0;
    /** A single idle turn does not need to construct the RT channel. */
    private ?FreezePeerTurn $unboundFreezeTurn = null;
    private bool $awaitingBootstrapReservation = false;
    private ?FreezePeerTurn $bootstrapFreeze = null;
    /** @var ?SplQueue<array{Closure(): void, ?Closure(): void}> Membership and hand-over at the initial freeze boundary */
    private ?SplQueue $bootstrapMembership = null;
    private bool $bootstrapMembershipReady = false;
    private ?stdClass $workingActivation = null;

    private int $lastFreezeFollower = 0;
    /** @var ?array{int, SplQueue<array{Closure(): void, ?Closure(): void}>, int} Root and current offer holding the placement order */
    private ?array $freezePlacementTail = null;
    /** @var array<string, array{int, SplQueue<array{Closure(): void, ?Closure(): void}>, int}> Root and offer for each contending agent */
    private array $freezeAgentTails = [];

    /** @var array<int, array{int, Closure(): PeerSendAdmission, ?Closure(): void}> Unnumbered Maintenance subscriptions */
    private array $windowSubscribes = [];
    private int $windowSubscribeBytes = 0;
    /** @var array<int, true> Publication and physical continuations, including canceled turns until their visit */
    private array $windowSubscribeTurns = [];
    private int $lastWindowSubscribe = 0;

    /** Window reassessments awaiting their paid sender visit. */
    private int $waitingWindowTurns = 0;

    /** @var array<string, stdClass> Exact hold periods reported by the stream */
    private array $rtRowHolds = [];

    /**
     * @param PeerServer $server Peer server of this node: the ports of the session's RT stream
     * @param string $nodeId Certified peer node
     * @param string $id Session identity minted by the acceptor
     * @param string $remoteStart Peer master start from the handshake
     * @param Closure(self, PeerSessionEndReason, PeerSessionRemainder): void $ended Reports the session and its outstanding frames
     * @param PeerCleanup $cleanup Server-owned release queue
     * @param ?int $slot Monotone server roster slot, retained through writer changes
     * @param int $resendLimitBytes Maximum resend window and waiting payload bytes for this session
     * @param int $incomingHoldLimitBytes Maximum combined incoming after-hold bytes for this session
     */
    public function __construct(
        private readonly PeerServer $server,
        public readonly string $nodeId,
        public readonly string $id,
        public readonly string $remoteStart,
        Closure $ended,
        private readonly PeerCleanup $cleanup = new PeerCleanup(),
        public readonly ?int $slot = null,
        int $resendLimitBytes = PeerSession::RESEND_LIMIT_BYTES,
        private readonly int $incomingHoldLimitBytes = PeerAfterHold::LIMIT_BYTES,
    ) {
        $this->deferredReplies = new WeakMap();
        $this->uploadRefusals = new WeakMap();
        $this->actionRelayRefusals = new WeakMap();
        $this->actionRefusals = new WeakMap();
        $this->sentUploadFiles = new PeerUploadFileOrder($cleanup, $resendLimitBytes);
        $this->receivedUploadFiles = new PeerUploadFileOrder($cleanup, $resendLimitBytes);
        $this->rtSnapshotEnd = new PeerRtSnapshotEnd();
        $this->session = new PeerSession(
            null,
            function (PeerSessionEndReason $reason, PeerSessionRemainder $leftover) use ($ended): void {
                $this->incomingHold?->close();
                $this->server->recordRtSnapshotEnd($this);
                $ended($this, $reason, $leftover);
            },
            resendLimitBytes: $resendLimitBytes,
            cleanup: $cleanup,
            freezeWriterRoom: fn (int $bytes): bool => $this->writer()?->hasFreezeWriteRoom($bytes) === true,
            onReceipt: $this->placementTopicProgress(...),
        );
    }

    /**
     * @param PeerTopicName $topic Opted-in topic
     * @return ?PeerPlacementTopicSession State, if this exact session has used the topic
     */
    public function placementTopic(PeerTopicName $topic): ?PeerPlacementTopicSession
    {
        return $this->placementTopics[$topic->value] ?? null;
    }

    /**
     * @param PeerTopicName $topic Opted-in topic
     * @param PeerPlacementTopicSession $delivery Both directions of the exact topic
     */
    public function storePlacementTopic(PeerTopicName $topic, PeerPlacementTopicSession $delivery): void
    {
        $this->placementTopics[$topic->value] = $delivery;
    }

    /** @param ?EventLoop $loop Current transport loop or null during detach */
    public function bindPlacementTopics(?EventLoop $loop): void
    {
        foreach ($this->placementTopics as $delivery) {
            $delivery->bind($loop);
        }
    }

    /** Cues affected topics after this exact session advanced its receipt or current writer. */
    public function placementTopicProgress(): void
    {
        foreach ($this->placementTopics as $delivery) {
            $delivery->progress();
        }
    }

    /**
     * Withdraws the exact session's subscriptions, copies and pending turns.
     *
     * @throws Throwable First observer or cleanup failure after canceling both topics
     */
    public function retirePlacementTopics(): void
    {
        $topics = $this->placementTopics;
        $this->placementTopics = [];
        $failure = null;
        foreach ($topics as $delivery) {
            try {
                $delivery->close();
            } catch (Throwable $raised) {
                if ($failure === null || $raised instanceof RandomException) {
                    $failure = $raised;
                }
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * The master is leaving and has no successor transport for this session: its RT stream takes no more
     * and the waits for its answers end ({@see self::closeRtSyncStream()}).
     *
     * @throws Throwable First failure of a wait told its answers will not come, once the session is retired
     */
    public function retire(): void
    {
        $this->incomingHold?->close();
        $this->closeUploadStream();
        $this->releaseDisconnectTimer();
        try {
            $unsent = $this->takeUnsentTurns();
            if ($unsent !== null) {
                $this->server->discardPeerData($unsent);
            }
            $this->closeRtSyncStream();
        } finally {
            $this->session->retire();
            $this->releaseDeferredReplies();
            $this->endRtSnapshotRepairs();
            $this->link = null;
            while (($link = $this->boundLink()) !== null) {
                $link->releaseSessionBinding();
            }
        }
    }

    /**
     * @param Closure $refuse Callback released on first handoff or after reporting the refusal
     * @param PeerNodeSession $destination Generation that took the relayed action
     */
    public function trackUploadRefusal(Closure $refuse, PeerNodeSession $destination): void
    {
        $generation = WeakReference::create($destination->session);
        $refusals = $this->uploadRefusals[$generation] ??= new WeakMap();
        $refusals[$refuse] = $generation;
    }

    /**
     * @param Closure $refuse Callback released on first handoff or after reporting the refusal
     * @param PeerNodeSession $destination Generation that took the relayed ordinary action
     */
    public function trackActionRefusal(Closure $refuse, PeerNodeSession $destination): void
    {
        $generation = WeakReference::create($destination->session);
        $refusals = $this->actionRelayRefusals[$generation] ??= new WeakMap();
        $refusals[$refuse] = $generation;
    }

    /**
     * @return Closure(): void Releases the drain obligation. Discarding the effect or position releases it too.
     */
    public function holdActionRefusal(): Closure
    {
        $pending = $this->actionRefusals;
        $finish = static function () use ($pending): void {
            unset($pending[Closure::getCurrent()]);
        };
        $pending[$finish] = true;
        return $finish;
    }

    /** @return bool Whether a file action can still report a known refusal through this session */
    public function hasKnownUploadRefusal(): bool
    {
        return $this->uploadRefusalPosition > $this->session->writtenThrough()
            || self::hasEndedRelayRefusal($this->uploadRefusals);
    }

    /** @return bool Whether an ordinary action's proven refusal can still be handed to this session's writer */
    public function hasKnownActionRefusal(): bool
    {
        return count($this->actionRefusals) > 0 || self::hasEndedRelayRefusal($this->actionRelayRefusals);
    }

    /**
     * @param WeakMap<WeakReference<PeerSession>, WeakMap<Closure, WeakReference<PeerSession>>> $relays Outcomes still owned by an action's relay turn
     * @return bool Whether the destination ended while one of its relay actions still owed an unwritten outcome
     */
    private static function hasEndedRelayRefusal(WeakMap $relays): bool
    {
        foreach ($relays as $destination => $refusals) {
            $session = $destination->get();
            if (count($refusals) > 0 && ($session === null || $session->endReason() !== null)) {
                return true;
            }
        }
        return false;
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

    /** @return bool Whether windows can still be used, including while this session awaits a writer */
    public function acceptsUploads(): bool
    {
        return !$this->server->peerOwnersRetired && $this->session->endReason() === null;
    }

    /** @return PeerUploadStream The upload stream shared by every writer of this generation */
    public function uploadStream(): PeerUploadStream
    {
        return $this->uploadStream ??= new PeerUploadStream($this, $this->cleanup);
    }

    /**
     * @param PeerDTO $frame Upload control or reserved signal
     * @param string $json Previously packed payload
     * @param ?Closure(): bool $mayAdmit Permission checked before assigning a position
     * @return PeerSendAdmission Disposition on this exact generation
     */
    public function admitUpload(PeerDTO $frame, string $json, ?Closure $mayAdmit): PeerSendAdmission
    {
        if ($mayAdmit !== null && !$mayAdmit()) {
            return PeerSendAdmission::Accepted;
        }
        if ($this->server->uploadSessionToNode($this->nodeId) !== $this) {
            return PeerSendAdmission::Refused;
        }
        try {
            $this->uploadStream()->send($frame, $json);
        } catch (PeerTransportException $failure) {
            Logger::warning($failure->getMessage());
            return PeerSendAdmission::Refused;
        }
        return PeerSendAdmission::Accepted;
    }

    /** Release the packed payloads when the generation ends. */
    public function closeUploadStream(): void
    {
        $this->sentUploadFiles->close();
        $this->receivedUploadFiles->close();
        $this->uploadStream?->close();
        $this->uploadStream = null;
    }

    /** @return ?PeerLink Current writer, or null between connections */
    public function link(): ?PeerLink
    {
        return $this->link;
    }

    /** @return bool Whether the first full hand-over and its database re-read are still owed */
    public function owesDbReRead(): bool
    {
        return $this->dbReReadOwed;
    }

    /** @return bool Whether this activation took the session's one database re-read */
    public function takeOwedDbReRead(): bool
    {
        $owed = $this->dbReReadOwed;
        $this->dbReReadOwed = false;
        return $owed;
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
            $this->placementTopicProgress();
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
        if ($this->rtSyncStream === null) {
            $this->rtSyncStream = $this->openRtSyncStream();
            if ($this->unboundFreezeTurn !== null) {
                $turn = $this->unboundFreezeTurn;
                $this->unboundFreezeTurn = null;
                $this->installPeerFreezeTurn($turn);
            }
        }

        return $this->rtSyncStream;
    }

    /** The next reservation is the first snapshot subscribed by this exact session. */
    public function expectBootstrapFreeze(): void
    {
        $this->awaitingBootstrapReservation = true;
    }

    /**
     * @param FreezePeerTurn $turn Publication placed behind earlier RT writes on the exact session
     * @throws Throwable When opening the turn wakes synchronous sender work
     */
    public function reservePeerFreezeTurn(FreezePeerTurn $turn): void
    {
        ++$this->waitingFreezeTurns;
        if ($this->awaitingBootstrapReservation) {
            $this->awaitingBootstrapReservation = false;
            $this->bootstrapFreeze = $turn;
        }
        if ($this->rtSyncStream === null && $this->unboundFreezeTurn === null) {
            $this->unboundFreezeTurn = $turn;
            $turn->open();
            return;
        }
        $this->rtSyncStream();
        $this->installPeerFreezeTurn($turn);
    }

    /**
     * @param FreezePeerTurn $turn Publication whose final part has a position
     * @throws Throwable When the stream cannot release the first subsequent write
     */
    public function releasePeerFreezeTurn(FreezePeerTurn $turn): void
    {
        --$this->waitingFreezeTurns;
        $followers = null;
        if ($this->bootstrapFreeze === $turn) {
            $this->bootstrapFreeze = null;
            $followers = $this->bootstrapMembership;
            $this->bootstrapMembershipReady = $followers?->isEmpty() === false;
        }
        if ($this->unboundFreezeTurn === $turn) {
            $this->unboundFreezeTurn = null;
            if ($this->bootstrapMembershipReady && $followers !== null) {
                $this->rtSyncStream()->readyPeerFreezeFollowers($followers);
            }
            return;
        }
        $this->rtSyncStream?->releasePeerFreezeTurn($turn, $followers);
    }

    /**
     * @param FreezePeerTurn $turn Peer turn presented to the stream when it exists
     * @throws Throwable When opening the turn wakes synchronous sender work
     */
    private function installPeerFreezeTurn(FreezePeerTurn $turn): void
    {
        $this->rtSyncStream->reservePeerFreezeTurn(
            $turn,
            $turn->canVisit(...),
            static function () use ($turn): bool {
                if ($turn->isClosed()) {
                    return true;
                }
                $turn->open();
                return false;
            },
        );
    }

    /**
     * @param ?int $after Required terminal RT prefix of the next hosted snapshot
     * @return bool Whether parking the reader leaves admitted hosted control and RT work runnable
     */
    public function canPauseForHostedCover(?int $after): bool
    {
        return ($after ?? 0) <= ($this->rtSyncStream?->incomingCompletedThrough() ?? 0)
            && !($this->incomingHold?->holdsGroup(PeerTopicName::HostedAgents->orderKey()) ?? false);
    }

    /** @return int Last RT operation taken by this generation's outgoing stream */
    public function outgoingRtRevision(): int
    {
        return $this->rtSyncStream?->outgoingRevision() ?? 0;
    }

    /**
     * @param int $bytes Size of the packed line with its original RT mark
     * @param Closure(): PeerSendAdmission $write Admits the original packed line to this session
     * @param ?Closure(): void $unwritten Correlated refusal while the original socket address stands
     * @return ?int A bounded continuation's identity, or null when the reserve cannot admit it
     */
    public function holdWindowSubscribe(int $bytes, Closure $write, ?Closure $unwritten): ?int
    {
        if ($this->session->endReason() !== null || !$this->session->canRetainPayload($bytes)
            || $bytes > $this->session->resendWindowBytes() - $this->windowSubscribeBytes
            || count($this->windowSubscribeTurns) >= PeerAfterHold::FRAME_LIMIT) {
            return null;
        }
        $id = ++$this->lastWindowSubscribe;
        $this->windowSubscribes[$id] = [$bytes, $write, $unwritten];
        $this->windowSubscribeBytes += $bytes;
        $this->windowSubscribeTurns[$id] = true;

        return $id;
    }

    /**
     * @param int $id Addressed continuation reaching its admission or abandonment
     * @return ?array{int, Closure(): PeerSendAdmission, ?Closure(): void} Original payload owner, if it survived
     */
    public function takeWindowSubscribe(int $id): ?array
    {
        unset($this->windowSubscribeTurns[$id]);

        return $this->releaseWindowSubscribe($id);
    }

    /** @param int $id Turn canceled by replacement of the exact socket return */
    public function withdrawWindowSubscribe(int $id): void
    {
        $this->releaseWindowSubscribe($id);
    }

    /**
     * @param int $id Original unnumbered send
     * @return ?array{int, Closure(): PeerSendAdmission, ?Closure(): void} Released write and its original outcome
     */
    private function releaseWindowSubscribe(int $id): ?array
    {
        $original = $this->windowSubscribes[$id] ?? null;
        if ($original !== null) {
            unset($this->windowSubscribes[$id]);
            $this->windowSubscribeBytes -= $original[0];
        }

        return $original;
    }

    /**
     * @param Closure(): void $write Work ordered after this session's pending freeze publications
     * @param list<string> $keys Agent addresses named by the original offer
     * @param bool $placement Whether the frame also follows and holds the shared placement order
     * @param ?Closure(): void $unwritten Refusal if this accepted follower ends before its admission runs
     * @param ?Closure(Closure(): void, ?Closure(): void=): void $afterWindowInput Attaches the physical turn at its exact visit
     */
    public function writeAfterFreezePublication(
        Closure $write, array $keys, bool $placement, ?Closure $unwritten = null, ?Closure $afterWindowInput = null,
    ): void
    {
        // Physical roots are ordered by the RT FIFO. The latest matching root follows every earlier one.
        $preceding = $placement ? $this->freezePlacementTail : null;
        foreach ($keys as $key) {
            $tail = $this->freezeAgentTails[$key] ?? null;
            if ($tail !== null && ($preceding === null || $tail[0] > $preceding[0])) {
                $preceding = $tail;
            }
        }
        $physical = $afterWindowInput !== null || ($placement && $this->waitingFreezeTurns > 0);
        if (!$physical && $preceding === null) {
            $write();
            return;
        }

        $ordinal = ++$this->lastFreezeFollower;
        $followers = $physical ? new SplQueue() : $preceding[1];
        $tail = [$physical ? $ordinal : $preceding[0], $followers, $ordinal];
        foreach ($keys as $key) {
            $this->freezeAgentTails[$key] = $tail;
        }
        if ($placement) {
            $this->freezePlacementTail = $tail;
        }
        $followers->enqueue([function () use ($write, $keys, $ordinal): void {
            try {
                // The next admission stage can claim these keys while this entry still owns them.
                $write();
            } finally {
                foreach ($keys as $key) {
                    if (($this->freezeAgentTails[$key][2] ?? null) === $ordinal) {
                        unset($this->freezeAgentTails[$key]);
                    }
                }
                if (($this->freezePlacementTail[2] ?? null) === $ordinal) {
                    $this->freezePlacementTail = null;
                }
            }
        }, $unwritten]);
        if ($afterWindowInput !== null) {
            $attach = function () use ($followers): void {
                $stream = $this->rtSyncStream();
                if ($this->waitingFreezeTurns === 0 && !$stream->hasPeerFreezeFollowers()) {
                    $stream->readyPeerFreezeFollowers($followers);
                } else {
                    $stream->writePeerFreezeFollower($followers);
                }
            };
            $afterWindowInput($attach, function () use ($attach, $unwritten): void {
                $unwritten?->__invoke();
                if ($this->session->endReason() === null) {
                    $attach();
                }
            });
        } elseif ($physical) {
            $this->rtSyncStream()->writePeerFreezeFollower($followers);
        }
    }

    /**
     * @internal
     * @param Closure(): void $write Admit a Membership delta following bootstrap
     */
    public function writeBootstrapMembership(Closure $write): void
    {
        $followers = $this->bootstrapMembership ??= new SplQueue();
        $first = $followers->isEmpty();
        $followers->enqueue([$write, null]);
        if ($first) {
            $this->bootstrapMembershipReady = false;
            $this->wakeBootstrapMembership();
        }
    }

    /**
     * @internal
     * @return bool Whether a Membership delta following bootstrap still awaits or is taking admission
     */
    public function hasPendingBootstrapMembership(): bool
    {
        return $this->workingActivation !== null || $this->bootstrapMembership?->isEmpty() === false;
    }

    /**
     * @internal
     * @param Closure(): void $activate The full hand-over of the current writer
     * @param bool $native Whether the writer is on the master's native dispatch
     * @throws Throwable The first ordinary failure or the first entropy refusal
     */
    public function duringWorkingActivation(Closure $activate, bool $native): void
    {
        $previous = $this->workingActivation;
        $this->workingActivation = $activation = new stdClass();
        $failure = null;
        try {
            $activate();
        } catch (Throwable $raised) {
            $failure = $raised;
        } finally {
            if ($this->workingActivation === $activation) {
                $this->workingActivation = $previous;
                try {
                    $this->wakeBootstrapMembership($native);
                } catch (Throwable $raised) {
                    if ($failure === null || ($raised instanceof RandomException && !$failure instanceof RandomException)) {
                        $failure = $raised;
                    }
                }
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @param bool $native Whether released work uses the master's Ordinary pass */
    private function wakeBootstrapMembership(bool $native = true): void
    {
        if (!$this->bootstrapMembershipReady && !$this->awaitingBootstrapReservation && $this->bootstrapFreeze === null
            && $this->workingActivation === null && $this->bootstrapMembership?->isEmpty() === false) {
            $this->bootstrapMembershipReady = true;
            if ($native) {
                $this->rtSyncStream()->readyPeerFreezeFollowers($this->bootstrapMembership);
            } else {
                $this->releaseUnboundBootstrapMembership($this->bootstrapMembership);
            }
        }
    }

    /**
     * @param SplQueue<array{Closure(): void, ?Closure(): void}> $followers Membership admitted on the synchronous hand-over stack
     * @throws Throwable When a Membership admission fails
     */
    private function releaseUnboundBootstrapMembership(SplQueue $followers): void
    {
        $failure = null;
        while ($this->bootstrapMembership === $followers && !$followers->isEmpty()) {
            try {
                $followers->bottom()[0]();
            } catch (Throwable $raised) {
                if ($failure === null || ($raised instanceof RandomException && !$failure instanceof RandomException)) {
                    $failure = $raised;
                }
            } finally {
                $followers->dequeue();
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param Closure(): void $write Check exact authority and admit the numbered reassessment
     * @param ?EventLoop $loop Master dispatch owning the native budget, null on the unbound path
     * @param Closure(): bool $reserve Reserve the complete reassessment before releasing its native RT turn
     * @param int $bytes Wire bytes kept in this turn until dispatch or retirement
     * @param Closure(): void $unwritten Reconsiders the original recipient if this session ends before publication
     */
    public function writeWindowInTurn(Closure $write, ?EventLoop $loop, Closure $reserve, int $bytes, Closure $unwritten): void
    {
        ++$this->waitingWindowTurns;
        $release = function () use ($write): void {
            --$this->waitingWindowTurns;
            $write();
        };
        if ($loop !== null || $this->rtSyncStream !== null || $this->unboundFreezeTurn !== null) {
            $this->rtSyncStream()->writeWindowInTurn($release, $loop, $reserve, $bytes, $unwritten);
        } elseif ($reserve()) {
            $release();
        }
    }

    /** @return bool Whether RT or pending freeze work still owns the outgoing stream */
    public function hasUnsentTurns(): bool
    {
        return $this->waitingFreezeTurns > 0 || $this->waitingWindowTurns > 0
            || ($this->rtSyncStream?->isWriting() ?? false) || ($this->rtSyncStream?->hasPeerFreezeFollowers() ?? false);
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
     * A cancellation replaces only the current repair for its collection. Two consecutive
     * cancellations by local writes leave the next attempt to a new regular repair event.
     *
     * @param string $collectionKey Collection whose snapshot was canceled
     * @param bool $byLiveChange Whether a local change to the area canceled this snapshot
     * @return bool Whether a repair of this collection is still outstanding
     * @throws RandomException When sending the snapshot repair request encounters an entropy refusal
     */
    public function requestRtSnapshotAgain(string $collectionKey, bool $byLiveChange): bool
    {
        $wait = $this->prepareRtSnapshotRepair($collectionKey, retry: $byLiveChange);
        if ($wait !== null) {
            $this->server->sendRtSnapshotRepair($this, $collectionKey, $wait->repairId);
        }

        $active = $this->rtSnapshotRepairs[$collectionKey] ?? null;

        return $active !== null && $active->outcome === null;
    }

    /**
     * @param string $collectionKey Collection whose canceled import needs a new attempt
     * @param bool $byLiveChange Whether a local change canceled the snapshot
     * @param RtReadInterest|true $read Current reading, or a standalone stream without a master gate
     * @return bool Whether the retry limit permits taking a new repair
     */
    private function admitsRtSnapshotRetry(string $collectionKey, bool $byLiveChange, RtReadInterest|true $read): bool
    {
        if ($byLiveChange && ($this->rtSnapshotsContested[$collectionKey] ?? null) === $read) {
            Logger::warning("A write here canceled the RT snapshot of {$collectionKey} from node '{$this->nodeId}'"
                . ' twice in a row: two owners of its area; another is asked for on the next event only');

            return false;
        }
        if ($byLiveChange) {
            $this->rtSnapshotsContested[$collectionKey] = $read;
        } else {
            unset($this->rtSnapshotsContested[$collectionKey]);
        }
        $previous = $this->rtSnapshotRepairs[$collectionKey] ?? null;
        if ($previous !== null) {
            $previous->expireIfDue();
            $previous->finish(PeerRtSnapshotOutcome::Superseded);
            $this->takeRtSnapshotRepair($previous->repairId);
        }
        return true;
    }

    /**
     * Registers the repair before admission. A snapshot carries no repair coordinate.
     * An elapsed attempt leaves its coordinate usable until the next repair for this collection.
     *
     * @param string $collectionKey Collection to ask a snapshot of
     * @throws RandomException When sending the snapshot repair request encounters an entropy refusal
     */
    public function requestRtSnapshot(string $collectionKey): void
    {
        $wait = $this->prepareRtSnapshotRepair($collectionKey);
        if ($wait !== null) {
            $this->server->sendRtSnapshotRepair($this, $collectionKey, $wait->repairId);
        }
    }

    /**
     * Reserves the exact wait before any repair in an ownership change can reach its writer.
     *
     * @param string $collectionKey Collection to ask a snapshot of
     * @param ?Closure(PeerNodeSession): bool $claim Revalidates a selected remote claim if it has to wait for interest
     * @param ?bool $retry Whether an import was canceled by a live change, absent for a regular repair
     * @return ?PeerRtSnapshotWait New wait still to send, if admission permits one
     */
    public function prepareRtSnapshotRepair(
        string $collectionKey, ?Closure $claim = null, ?bool $retry = null,
    ): ?PeerRtSnapshotWait {
        if ($this->rtSyncStreamClosed || $this->session->endReason() !== null || !$this->server->needsRemoteRtSnapshot($collectionKey)) {
            return null;
        }
        $confirmation = $this->server->rtCopyConfirmation();
        if ($confirmation !== null) {
            $read = $confirmation->readInterest($collectionKey);
            if ($read === null) {
                return null;
            }
            if ($this->sourceInterestIsStale()) {
                $confirmation->markUnserviceableCopy($this, $collectionKey);
                return null;
            }
            if ($claim !== null && $confirmation->versionCoversRelease($this, $collectionKey)) {
                return null;
            }
            if (!$this->hasAdmittedRtInterest($collectionKey, $read->version)) {
                $session = WeakReference::create($this);
                $cause = match (true) {
                    $retry !== null => PeerRtSnapshotRepairCause::CanceledImport,
                    $claim !== null => PeerRtSnapshotRepairCause::ClaimRelease,
                    default => PeerRtSnapshotRepairCause::HeldRows,
                };
                $hold = $this->rtRowHolds[$collectionKey] ?? null;
                $confirmation->deferRepair($this, $collectionKey, $cause, static function () use (
                    $session, $confirmation, $collectionKey, $read, $cause, $claim, $retry, $hold,
                ): void {
                    $peer = $session->get();
                    if ($peer === null || $confirmation->readInterest($collectionKey) !== $read
                        || !$peer->server->needsRemoteRtSnapshot($collectionKey) || ($claim !== null && !$claim($peer))
                        || ($cause === PeerRtSnapshotRepairCause::HeldRows
                            && ($hold === null || ($peer->rtRowHolds[$collectionKey] ?? null) !== $hold))) {
                        return;
                    }
                    $wait = $peer->prepareRtSnapshotRepair($collectionKey, $claim, $retry);
                    if ($wait !== null) {
                        $peer->server->sendRtSnapshotRepair($peer, $collectionKey, $wait->repairId);
                    }
                });

                return null;
            }
        }
        if ($retry !== null && !$this->admitsRtSnapshotRetry($collectionKey, $retry, $read ?? true)) {
            return null;
        }
        $previous = $this->rtSnapshotRepairs[$collectionKey] ?? null;
        if ($previous !== null) {
            $previous->expireIfDue();
            if ($previous->outcome === null) {
                $this->server->registerRtSnapshotRepair($this, $collectionKey, $previous->repairId);
                return null;
            }
            $this->takeRtSnapshotRepair($previous->repairId);
        }
        $repairId = $this->nextRtSnapshotRepair++;
        $wait = $this->rtSnapshotRepairs[$collectionKey] = $this->startRtSnapshotWait($collectionKey, repairId: $repairId);
        $this->rtSnapshotRepairCollections[$repairId] = $collectionKey;
        $this->server->registerRtSnapshotRepair($this, $collectionKey, $repairId);

        return $wait;
    }

    /**
     * @param int $version Version about to visit this session
     * @param bool $snapshot Whether it starts the recipient's topic
     * @return PeerSourceInterestAdmission Fact shared by this physical attempt's waits
     */
    public function beginSourceInterestAdmission(int $version, bool $snapshot): PeerSourceInterestAdmission
    {
        $this->sourceInterestVisited = [];

        return $this->sourceInterestAttempt = new PeerSourceInterestAdmission($version, $snapshot);
    }

    /** @param string $collectionKey Interest named in the current physical publication */
    public function visitSourceInterest(string $collectionKey): void
    {
        $this->sourceInterestVisited[$collectionKey] = true;
    }

    /**
     * @param PeerSourceInterestAdmission $attempt Publication accepted into the stream
     */
    public function acceptSourceInterest(PeerSourceInterestAdmission $attempt): void
    {
        if ($this->sourceInterestStale || ($attempt->snapshot && $this->tookSourceInterestPicture)) {
            $attempt->settle(false, null);
            return;
        }
        $this->tookSourceInterestPicture = $this->tookSourceInterestPicture || $attempt->snapshot;
        $usable = $attempt->snapshot || $this->admittedSourceInterest?->version === $attempt->version - 1;
        $attempt->settle($usable, null);
        $this->sourceInterestStale = !$usable;
        $this->admittedSourceInterest = $usable ? $attempt : null;
        $this->admittedSourceInterestKeys = $usable ? $this->sourceInterestVisited : [];
    }

    /** @return bool Whether a re-sent initial picture would already have a copy at the recipient */
    public function tookSourceInterestPicture(): bool
    {
        return $this->tookSourceInterestPicture;
    }

    /** @return bool Whether a known version gap permanently prevents this generation from serving its interest */
    public function sourceInterestIsStale(): bool
    {
        return $this->sourceInterestStale;
    }

    /** @return ?PeerSourceInterestAdmission Latest physical attempt on this session */
    public function sourceInterestAttempt(): ?PeerSourceInterestAdmission
    {
        return $this->sourceInterestAttempt;
    }

    /**
     * @param string $collectionKey Collection the recipient must already know it is serving
     * @param ?int $sinceVersion Version that began the current period of interest
     * @return bool Whether the recipient will have this interest at the next position
     */
    public function hasAdmittedRtInterest(string $collectionKey, ?int $sinceVersion): bool
    {
        $admitted = $this->admittedSourceInterest;

        return $admitted !== null && ($sinceVersion === null || $admitted->version >= $sinceVersion)
            && isset($this->admittedSourceInterestKeys[$collectionKey]);
    }

    /**
     * @param string $collectionKey Collection owed
     * @param ?int $version Version of the interest
     * @param ?int $repairId Addressed repair
     * @param ?PeerSourceInterestAdmission $admission Physical publication owing the collection
     * @return PeerRtSnapshotWait Local wait registered before the session takes the frame
     */
    public function startRtSnapshotWait(
        string $collectionKey, ?int $version = null, ?int $repairId = null, ?PeerSourceInterestAdmission $admission = null,
    ): PeerRtSnapshotWait {
        return $this->server->startRtSnapshotWait($this, $collectionKey, $version, $repairId, $admission);
    }

    /**
     * @param int $repairId Exact coordinate on this session
     * @return ?PeerRtSnapshotWait Latest repair matching that coordinate
     */
    public function rtSnapshotRepair(int $repairId): ?PeerRtSnapshotWait
    {
        $collectionKey = $this->rtSnapshotRepairCollections[$repairId] ?? null;

        return $collectionKey === null ? null : $this->rtSnapshotRepairs[$collectionKey];
    }

    /**
     * @param int $repairId Exact coordinate on this session
     * @return ?PeerRtSnapshotWait Matching repair before removing its indexes
     */
    public function takeRtSnapshotRepair(int $repairId): ?PeerRtSnapshotWait
    {
        $wait = $this->rtSnapshotRepair($repairId);
        if ($wait !== null) {
            unset($this->rtSnapshotRepairCollections[$repairId], $this->rtSnapshotRepairs[$wait->collectionKey]);
        }

        return $wait;
    }

    /** @param PeerRtSnapshotWait $wait Reserved repair that could never reach this session's writer */
    public function cancelUnsentRtSnapshotRepair(PeerRtSnapshotWait $wait): void
    {
        if ($this->session->endReason() === null && $this->rtSnapshotRepair($wait->repairId) === $wait) {
            $this->takeRtSnapshotRepair($wait->repairId);
            $wait->expireIfDue();
            $wait->finish(PeerRtSnapshotOutcome::Superseded);
            $this->server->rtCopyConfirmation()?->forgetUnsentRepair($this, $wait);
        }
    }

    /** Release remaining repair coordinates after the generation's replica freeze. */
    public function endRtSnapshotRepairs(): void
    {
        foreach ($this->endRtSnapshotRepairsDelivery() as $_) {
        }
    }

    /** @return Generator<int, void> One remaining repair coordinate per retirement step */
    public function endRtSnapshotRepairsDelivery(): Generator
    {
        $repairs = $this->rtSnapshotRepairs;
        $this->rtSnapshotRepairs = [];
        $this->rtSnapshotRepairCollections = [];
        foreach ($repairs as $wait) {
            $wait->finish(PeerRtSnapshotOutcome::SessionEnded);
            yield;
        }
    }

    /** @param float $at First loss of this generation's replica receipts */
    public function noteRtReplicaLoss(float $at): void
    {
        $this->rtReplicaLossAt ??= $at;
    }

    /** Records successful completion of the original replica freeze. */
    public function confirmRtReplicaFreeze(): void
    {
        $this->rtReplicasFrozen = true;
    }

    /**
     * Takes the frames still waiting for their turn behind the stream's writes, for the owner to
     * surrender once the session is over or the master leaves ({@see RtSyncStreamChannel::takeUnsentWrites()}):
     * no writer will carry them.
     *
     * @param ?Closure(Generator<int, int>): void $retireWindows Owner of the abandoned freeze reassessments
     * @return ?Closure(): bool Discards one waiting frame per call until empty, or null when none waits
     */
    public function takeUnsentTurns(?Closure $retireWindows = null): ?Closure
    {
        $this->waitingFreezeTurns = 0;
        $this->waitingWindowTurns = 0;
        $this->unboundFreezeTurn = null;
        $this->awaitingBootstrapReservation = false;
        $this->bootstrapFreeze = null;
        $this->workingActivation = null;
        $membership = $this->bootstrapMembership;
        $this->bootstrapMembership = null;
        if (!$this->bootstrapMembershipReady && $membership?->isEmpty() === false) {
            $this->server->discardPeerData(static function () use ($membership): bool {
                $membership->dequeue();
                return !$membership->isEmpty();
            });
        }
        $this->bootstrapMembershipReady = false;
        $this->freezePlacementTail = null;
        if ($this->freezeAgentTails !== []) {
            $tails = $this->freezeAgentTails;
            $this->freezeAgentTails = [];
            $this->server->discardPeerData(static function () use (&$tails): bool {
                array_pop($tails);
                return $tails !== [];
            });
        }

        $unsent = $this->rtSyncStream?->takeUnsentWrites($retireWindows);
        $this->windowSubscribeTurns = [];
        if ($this->windowSubscribes === []) {
            return $unsent;
        }
        return function () use ($unsent): bool {
            $id = array_key_first($this->windowSubscribes);
            if ($id === null) {
                return $unsent?->__invoke() ?? false;
            }
            $original = $this->releaseWindowSubscribe($id);
            $original[2]?->__invoke();

            return $this->windowSubscribes !== [] || $unsent !== null;
        };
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
     * @param Closure(Closure(): void): void $admit Admits this frame and publishes its receipt once accepted
     * @throws PeerTransportException If a position is invalid or the handler refuses the frame
     * @throws InvalidArgumentException If a newly admitted position cannot form a numbered envelope
     */
    public function receive(PeerSessionEnvelope $envelope, Closure $admit): void
    {
        $this->session->receive($envelope, $admit);
    }

    /**
     * @param PeerAfterHoldFrame $frame Validated control frame with local group keys
     * @param ?Closure(): void $accepted Publishes the numbered receipt after admission
     * @throws Throwable If immediate dispatch or the session end raises
     */
    public function acceptIncoming(PeerAfterHoldFrame $frame, ?Closure $accepted = null): void
    {
        if ($this->session->endReason() !== null || $this->rtSyncStreamClosed) {
            return;
        }
        ($this->incomingHold ??= $this->openIncomingHold())->accept($frame, $accepted);
    }

    /** @return array<string, true> Agent order keys named by hosted facts still held on this generation */
    public function heldHostedAgentGroups(): array
    {
        return $this->incomingHold?->heldHostedAgentGroups() ?? [];
    }

    /**
     * @param string $agentId Agent id ("type" or "type:index")
     * @return bool Whether a hosted fact naming that agent was received on this generation and is not applied yet
     */
    public function holdsHostedFact(string $agentId): bool
    {
        return isset($this->heldHostedAgentGroups()[PeerOrderGroup::Agent->value . ':' . $agentId]);
    }

    /**
     * @param string $acceptKey Original socket named by this publisher
     * @param int $generation Original membership generation
     * @param string $attemptId Admission id assigned by this publisher
     * @return ConnectionOrderResult Whether a subscribe admitted by this session took the cancellation
     */
    public function cancelHeldGroupAdmission(string $acceptKey, int $generation, string $attemptId): ConnectionOrderResult
    {
        return $this->incomingHold?->cancelGroupAdmission($acceptKey, $generation, $attemptId) ?? ConnectionOrderResult::Stale;
    }

    /** @return PeerAfterHold Receive hold for this generation, seeded from any RT work it already read */
    private function openIncomingHold(): PeerAfterHold
    {
        $session = WeakReference::create($this);
        return new PeerAfterHold(
            $this->cleanup,
            $this->server->incomingRequestDeadlines(),
            static function () use ($session): void {
                $session->get()?->session->end(PeerSessionEndReason::AfterHoldFull);
            },
            $this->rtSyncStream?->incomingCompletedThrough() ?? 0,
            limitBytes: $this->incomingHoldLimitBytes,
        );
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
            static function (int $index) use ($link, $kept): void {
                $link->replayRtFrame(new PeerRtSyncStreamDTO($kept[$index]->frame));
            },
        );
        if (!$attached) {
            return false;
        }
        $this->releaseDisconnectTimer();
        if ($this->link !== null && $this->link !== $link) {
            $this->server->onWorkingFreezeWriterLost($this);
        }
        $this->link = $link;
        $this->identity = $link->remoteIdentity();
        $this->handshakeVoting = $link->remoteVoting();
        $link->bindSession($this);
        $this->uploadStream?->resume();
        $this->session->wakeFreezePart();
        $this->placementTopicProgress();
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
                $session->get()?->writer()?->writeRtFrame(new PeerRtSyncStreamDTO($frame));
            },
            static function (
                RtSyncStreamOperation|RtSyncStreamSnapshot $operation,
                Closure $settled,
                ?RtReplicaConfirmation $receipt = null,
                ?SignalDispatch $origin = null,
            ) use ($session, $server, $nodeId): ?Generator {
                return $server->onRtSyncStreamReceived($nodeId, $operation, $settled, $receipt, $origin, $session->get());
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
                $session->get()?->noteRtRowHold($collectionKey, $since);
            },
            hasWriter: static fn (): bool => $session->get()?->writer() !== null,
            hasWriteSlot: static fn (): bool => $session->get()?->writer()?->hasRtWriteSlot() ?? false,
            // At a data slot every already admitted control position precedes the part on this writer.
            mark: static fn (): int => $session->get()?->session->admittedThrough()
                ?? throw new LogicException("The RT stream of the session to '{$nodeId}' wrote a part after its session was gone"),
            wakeAfterIncomingAdvance: static function (RtSyncStreamChannel $stream) use ($session): void {
                $session->get()?->incomingHold?->advanceThrough($stream->incomingCompletedThrough());
            },
            onGap: static function () use ($session): void {
                $session->get()?->session->end(PeerSessionEndReason::RtStreamGap);
            },
        );
    }

    /**
     * @param string $collectionKey Collection affected by the stream
     * @param ?float $since Hold timestamp, absent when the stream released the rows
     */
    private function noteRtRowHold(string $collectionKey, ?float $since): void
    {
        if ($since !== null) {
            $this->rtRowHolds[$collectionKey] ??= new stdClass();
            $this->requestRtSnapshot($collectionKey);
            return;
        }
        unset($this->rtRowHolds[$collectionKey]);
        $this->server->noteRtRowHoldRecovered($this, $collectionKey);
    }
}
