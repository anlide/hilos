<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Request\PeerPendingRequest;
use Closure;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerClientFanoutDTO;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerClockProbeDTO;
use Hilos\Cluster\Peer\DTO\PeerClockReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerCommandReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerConnectionDropDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHandshakeDTO;
use Hilos\Cluster\Peer\DTO\PeerGroupLeaveAllDTO;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerHelloDTO;
use Hilos\Cluster\Peer\DTO\PeerHttpReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerPageAccessReassessDTO;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementReportDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementViewDTO;
use Hilos\Cluster\Peer\DTO\PeerPongDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeCircleDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeDisableDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeEnableDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModePassDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeAdmitDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeProgressDTO;
use Hilos\Cluster\Peer\DTO\PeerDbReHydratedDTO;
use Hilos\Cluster\Peer\DTO\PeerDbReHydrateDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeReadyDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeRefusedDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeRefreezeDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeVerifyDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestVoteDTO;
use Hilos\Cluster\Peer\DTO\PeerRtReplicaOfferDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerDbSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadReserveDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadGrantedDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadAcceptedDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadReleaseDTO;
use Hilos\Cluster\Peer\DTO\PeerSourceInterestAnsweredDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerVoteReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerHandshakeSession;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionBinding;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionPlan;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Session\PeerUploadFileOrder;
use Hilos\Cluster\Peer\Session\PeerUploadStream;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsChange;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsPicture;
use Hilos\Socket\JsonFrameCursor;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException as SessionLogicException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Exception\SocketTlsHandshakeException;
use Hilos\Socket\SocketException;
use Hilos\Socket\Transport\SocketTransportInterface;
use Hilos\Socket\Transport\SocketWriteRetention;
use Hilos\Utils\Logger;
use LogicException;
use Random\RandomException;
use SplQueue;
use Throwable;
use WeakReference;

/**
 * One framed connection to a remote cluster node, either dialed or accepted.
 *
 * The dialing side opens the connection and sends {@see PeerHelloDTO} first; the
 * accepting side answers with {@see PeerWelcomeDTO}, which carries its verdict, decided on the hello, on
 * whether the link becomes the working one; the dialing side checks it against its own state
 * ({@see PeerServer::candidateGivesWay()}). Only a working link may exchange membership frames
 * ({@see PeerTopicSnapshotDTO}, {@see PeerTopicChangeDTO}). This link only parses and
 * frames; the registry updates and the fan-out to other peers are owned by the
 * {@see PeerServer}. A malformed frame or a rejected handshake closes the link
 * rather than propagating out of the daemon loop.
 *
 * The link speaks over a transport that vouches for the name in the peer's certificate
 * (HIL-1034), and the node id a hello or a welcome introduces must be exactly that name:
 * otherwise the handshake is refused before the link remembers the peer or tells the server
 * about it. What the frames carry after the handshake is not checked against it - a holder of a
 * valid node certificate is a member of the cluster.
 *
 * The markers a hello or a welcome carries are checked at the same place, right after the name
 * (HIL-1206): a peer that reads another database than this node is refused the same way, on both
 * ends of the link, by the rule {@see PeerMarkers::refusalFor()} states.
 *
 * A link that replaces another of the same session takes its place at once; the replaced one parses and
 * writes nothing more ({@see self::markReplaced()}). The session numbers control frames and retains them
 * across a cut and a replacement. The handshake and keepalive run below the session.
 */
final class PeerLink extends AbstractClient
{
    /** @var int Outbound-buffer backpressure cap: a peer that stops draining is dropped, not buffered to OOM */
    private const int MAX_WRITE_BUFFER_BYTES = 8 * 1024 * 1024;

    /** Maximum FIFO steps shared by frame handoffs, staged lines and skips in one writer portion. */
    private const int SESSION_FRAMES_PER_WRITE = 64;

    /** @var PeerServer Owning peer server, driven for membership fan-out */
    private PeerServer $server;

    /** @var NodeIdentity Local node identity announced to the remote peer */
    private NodeIdentity $localIdentity;

    /** @var bool True when this side dialed out (sends hello); false when it accepted (replies welcome) */
    private bool $dialer;

    /** @var ?NodeIdentity Remote node identity on an active or replaced link */
    private ?NodeIdentity $remoteIdentity = null;

    /** @var ?NodeIdentity Certified identity of a link awaiting activation */
    private ?NodeIdentity $candidateIdentity = null;

    /** @var ?string Remote start learned from this link's handshake */
    private ?string $remoteStart = null;

    /** @var int Highest term the remote node named in this link's handshake */
    private int $remoteKnownTerm = 0;

    /** The claim actually sent in hello, including on a previously unknown seed dial. */
    private ?PeerHandshakeSession $claimedSession = null;
    /** Handshake agreement awaiting activation. */
    private ?PeerSessionPlan $sessionPlan = null;
    /** Session for this reader, including while a newer link owns the writer. */
    private ?PeerNodeSession $nodeSession = null;
    private ?PeerSessionBinding $sessionBinding = null;

    /** The activation decided on the hello is waiting for close observers of the previous generation. */
    private bool $activationHeld = false;
    /** @var ?Closure(): void Activation belonging to this exact candidate */
    private ?Closure $waitingActivation = null;

    /** @var bool Whether another link of the same session replaced this one; set once ({@see self::markReplaced()}) */
    private bool $replaced = false;

    /** @var bool Whether this dialing link gave way to the link that stands ({@see self::giveWay()}) */
    private bool $gaveWay = false;

    /** @var SocketTransportInterface Transport this link was created with, asked for the peer's certificate name */
    private SocketTransportInterface $transport;

    /**
     * @var bool Whether this dialing link accepted a welcome.
     *
     * Not the same question as {@see $remoteIdentity}: a link that lost the duplicate collapse is
     * cleared of its identity after it was welcomed, and must not read as closed before welcome.
     */
    private bool $welcomed = false;

    /**
     * @var bool Whether this side dropped the link on its own - after a silence timeout, or on a frame it refused.
     *
     * A dialed link this side dropped before a welcome was not closed by the peer, and the peer's
     * log names no refusal for it.
     */
    private bool $droppedHere = false;

    /** @var bool Whether this link's own silence deadline triggered its close */
    private bool $closedBySilence = false;

    /** @var float Seconds of silence before a keepalive ping is sent */
    private float $keepaliveIntervalSec;

    /** @var float Seconds of silence after which the link is closed as dead */
    private float $linkTimeoutSec;

    /** @var float Monotonic seconds when new inbound application bytes last arrived */
    private float $lastHeardAt;

    /** @var float Monotonic seconds when the last keepalive ping was queued */
    private float $lastPingAt = 0.0;

    /** This connection's silence/quiet deadline on its actual transport loop. */
    private ?EventLoopTimer $livenessTimer = null;

    private int $livenessGeneration = 0;

    /** Only a due notification releases native-bound liveness work. */
    private bool $livenessReady = false;

    private int $uploadQueuedPosition = 0;

    /** @var array<int, int> Bytes outstanding by admission end, independent of physical lane order */
    private array $outstanding = [];

    /** @var SplQueue<PeerWriteSpan> Spans currently on the physical tape, in write order */
    private SplQueue $outboundSegments;

    /** @var SplQueue<PeerOutboundSegment> Interleaved control and RT replay ahead of new control and data */
    private SplQueue $replay;
    /** @var SplQueue<PeerOutboundSegment> */
    private SplQueue $unguaranteed;
    /** @var SplQueue<PeerOutboundSegment> */
    private SplQueue $control;
    /** @var SplQueue<PeerOutboundSegment> Link-owned upload frames, in stream order */
    private SplQueue $uploads;
    /** @var ?SplQueue<PeerOutboundSegment> Queue holding the tail of a partially materialized frame */
    private ?SplQueue $continuation = null;
    /** Numbered ranges and mixed turns whose handoffs must precede any later eager handoff. */
    private int $deferredRanges = 0;
    /** Upload gets the next contested slot after RT took one. */
    private bool $preferUpload = false;

    private int $ordinaryOutboundBytes = 0;

    private JsonFrameCursor $inputCursor;
    /** @var SplQueue<string> Read portions parked behind a reader or parser budget */
    private SplQueue $inputChunks;
    private int $queuedInputBytes = 0;

    /** Shared by eager handoffs, staged lines and skips until the next writer portion. */
    private int $writeSteps = self::SESSION_FRAMES_PER_WRITE;
    /** @var array<int, true> Reservation ends charged on early handoff in this writer portion */
    private array $chargedSegments = [];
    private bool $writing = false;

    /**
     * @param resource|object $socket Connected peer socket
     * @param PeerServer $server Owning peer server for membership fan-out
     * @param NodeIdentity $localIdentity Local node identity to announce
     * @param bool $dialer True for the dialing side, false for the accepting side
     * @param SocketTransportInterface $transport Transport over the socket; the peer channel has no default, and a
     *                                            transport that vouches for nobody makes every handshake refused
     * @throws EnvException When the socket read buffer or keepalive env values are missing or invalid
     */
    public function __construct($socket, PeerServer $server, NodeIdentity $localIdentity, bool $dialer, SocketTransportInterface $transport)
    {
        parent::__construct($socket, $transport);

        $this->transport = $transport;
        $this->server = $server;
        $this->localIdentity = $localIdentity;
        $this->dialer = $dialer;

        $this->keepaliveIntervalSec = Hilos::$env[EnvConstants::CLUSTER_LINK_KEEPALIVE_INTERVAL_MS]->int() / TimeConstants::MS_PER_SECOND;
        $this->linkTimeoutSec = Hilos::$env[EnvConstants::CLUSTER_LINK_TIMEOUT_MS]->int() / TimeConstants::MS_PER_SECOND;
        $this->maxWriteBufferBytes = self::MAX_WRITE_BUFFER_BYTES;
        $this->lastHeardAt = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $this->inputCursor = new JsonFrameCursor();
        $this->inputChunks = new SplQueue();
        $this->outboundSegments = new SplQueue();
        $this->replay = new SplQueue();
        $this->unguaranteed = new SplQueue();
        $this->control = new SplQueue();
        $this->uploads = new SplQueue();
    }

    /**
     * Whether the linked node acts on a frame trusting that the RT writes this node streamed to it
     * before the frame are already applied there - so the frame goes in its turn among the stream's
     * operations ({@see RtSyncStreamChannel::writeInTurn()}). A signal to an agent, but not the
     * budgeted portion of an upload, which keeps its own accounting. The status of an agent of this
     * node and the report of what this node hosts: told an agent stopped here, the leader places it
     * anew. The claims of this node's agents: the leader drops a claim this node no longer reports,
     * and another node's claim to the same rows then stands. A command's reply: its caller acts on
     * the outcome. An access re-decision of pages, which reads who is behind a connection from the
     * RT copy. An order to place an agent: the linked node starts the new instance, which reads and
     * writes the rows the old one wrote when it ran on this node. A refusal of an RT claim also follows
     * those writes. The answer to a source interest follows the snapshots owed for that announcement.
     *
     * Membership snapshots and changes take numbered control positions immediately in publisher order.
     * A placement query follows any waiting place, stop or query on this session. A placement verdict
     * follows a waiting frame naming its agent. Stops and restarts follow either kind of wait.
     * Freeze controls also follow a waiting freeze turn ({@see self::goesInTurn()}).
     *
     * @param PeerDTO $frame Frame to send
     * @return bool Whether it goes in its turn behind the writes streamed before it
     */
    public static function readsBehindRtWrites(PeerDTO $frame): bool
    {
        if ($frame instanceof PeerRequestOutcomeDTO) {
            return $frame->reply === null ? false : self::readsBehindRtWrites($frame->reply);
        }
        if ($frame instanceof PeerSignalDTO) {
            return $frame->uploadReservation === null;
        }
        $topic = self::topicOf($frame);
        if ($topic !== null) {
            return $topic === PeerTopicName::Freeze || $frame->frameDelivery()->afterWrites;
        }

        return $frame instanceof PeerAgentStatusDTO || $frame instanceof PeerPlacementReportDTO
            || $frame instanceof PeerCommandReplyDTO || $frame instanceof PeerPageAccessReassessDTO
            || $frame instanceof PeerPlaceAgentDTO
            || $frame instanceof PeerSourceInterestAnsweredDTO || $frame instanceof PeerRtReplicaOfferDTO;
    }

    /**
     * @param PeerDTO $frame Frame entering the session
     * @return ?PeerTopicName Topic of a snapshot or change, if this frame carries one
     */
    private static function topicOf(PeerDTO $frame): ?PeerTopicName
    {
        return $frame instanceof PeerTopicSnapshotDTO || $frame instanceof PeerTopicChangeDTO ? $frame->topic : null;
    }

    /**
     * @param PeerDTO $frame Frame entering the session
     * @return list<string> Agents whose later operations must follow this frame
     */
    private static function agentIdsOf(PeerDTO $frame): array
    {
        if ($frame instanceof PeerRequestOutcomeDTO) {
            return $frame->reply === null ? [] : self::agentIdsOf($frame->reply);
        }
        $payload = match (true) {
            $frame instanceof PeerTopicSnapshotDTO => $frame->picture,
            $frame instanceof PeerTopicChangeDTO => $frame->change,
            default => null,
        };
        if ($payload instanceof RtClaimRefusalsPicture || $payload instanceof RtClaimRefusalsChange) {
            $ids = [];
            foreach ($payload->refusals as $refusal) {
                $ids[] = self::orderAgentId($refusal->agentType, $refusal->agentIndex);
            }
            return array_values(array_unique($ids));
        }
        if (($frame instanceof PeerSignalDTO && $frame->uploadReservation === null) || $frame instanceof PeerAgentStatusDTO
            || $frame instanceof PeerPlaceAgentDTO || $frame instanceof PeerStopAgentDTO || $frame instanceof PeerAgentRestartDTO
            || $frame instanceof PeerPlacementVerdictDTO || $frame instanceof PeerPlacementRequestDTO) {
            return [self::orderAgentId($frame->agentType, $frame->agentIndex)];
        }

        return [];
    }

    /**
     * @param string $agentType Agent named by the operation
     * @param ?string $agentIndex Index of an instance, absent for a singleton
     * @return string Key shared by frames concerning this agent
     */
    private static function orderAgentId(string $agentType, ?string $agentIndex): string
    {
        return $agentIndex === null ? $agentType : $agentType . AgentConstants::ID_SEPARATOR . $agentIndex;
    }

    /**
     * Bind silence before either handshake, retaining the constructor's original age.
     * The timer only cues the existing guarded read/tick/write portion.
     *
     * @param EventLoop $loop Actual transport loop
     * @param Closure(): void $wake Guarded client portion
     * @throws SocketTlsHandshakeException When a live TLS session changes native base
     * @throws EventLoopException When the liveness deadline cannot be armed
     */
    public function attachEventLoop(EventLoop $loop, Closure $wake): void
    {
        parent::attachEventLoop($loop, $wake);
        if ($this->socket === null || $this->shouldClose) {
            return;
        }

        $generation = $this->livenessGeneration;
        $weak = WeakReference::create($this);
        $this->livenessTimer = $loop->createTimer(static function () use ($weak, $generation): void {
            $link = $weak->get();
            if ($link === null || $link->livenessGeneration !== $generation
                || $link->livenessTimer === null || $link->shouldClose || $link->socket === null) {
                return;
            }
            $link->livenessReady = true;
            $link->markReady();
        });
        $this->armLiveness();
    }

    /** Retire silence work before transport detach or close, including an activated old cue. */
    public function detachEventLoop(): void
    {
        ++$this->livenessGeneration;
        $this->livenessTimer?->close();
        $this->livenessTimer = null;
        $this->livenessReady = false;
        parent::detachEventLoop();
    }

    /**
     * Queues the opening hello frame; called by the server after a dial connects.
     */
    public function startHandshake(): void
    {
        try {
            $this->claimedSession = $this->server->sessionClaimFor($this->server->dialedNodeId($this));
        } catch (PeerTransportException $failure) {
            Logger::warning("Peer hello refused: {$failure->getMessage()}");
            $this->dropForEndedSession();
            return;
        }
        $entry = $this->server->localHandshakeEntry();
        $this->sendFrame(new PeerHelloDTO(
            protocolVersion: PeerProtocol::VERSION,
            nodeId: $entry->nodeId,
            name: $entry->name,
            role: $entry->role,
            capabilities: $entry->capabilities,
            markers: $this->server->localMarkers()->values,
            start: $this->server->localStart(),
            address: $entry->address,
            knownTerm: $this->server->localKnownTerm(),
            session: $this->claimedSession,
        ));
    }

    /** @return ?PeerSessionPlan Session agreement held by this candidate */
    public function sessionPlan(): ?PeerSessionPlan
    {
        return $this->sessionPlan;
    }

    /** @return ?PeerNodeSession Session generation this link joined */
    public function nodeSession(): ?PeerNodeSession
    {
        return $this->nodeSession;
    }

    /**
     * @param ?PeerNodeSession $session Session whose inbound frames this link can deliver
     */
    public function bindSession(?PeerNodeSession $session): void
    {
        if ($this->nodeSession !== $session) {
            $this->releaseSessionBinding();
        }
        $this->nodeSession = $session;
        $this->sessionBinding ??= $session?->addBinding($this);
    }

    /** Unlink this physical transport while keeping its generation's input and output verdict. */
    public function releaseSessionBinding(): void
    {
        if ($this->sessionBinding !== null) {
            $this->nodeSession->removeBinding($this->sessionBinding);
            $this->sessionBinding = null;
        }
    }

    /** @return bool Whether the original generation has stopped admitting work on every bound reader */
    private function sessionEnded(): bool
    {
        return $this->server->peerOwnersRetired || $this->nodeSession?->session->endReason() !== null;
    }

    /** Stop this session's link before a new handshake can replace it. */
    public function dropForEndedSession(): void
    {
        $this->droppedHere = true;
        $this->stopReading();
        $this->markShouldClose();
    }

    /**
     * @param PeerSessionEnvelope $envelope Session payload or receipt for the outbound FIFO
     * @throws PeerTransportException When the session produces an invalid receipt
     */
    public function writeSessionEnvelope(PeerSessionEnvelope $envelope): void
    {
        $lane = $envelope->isAcknowledgementOnly() ? PeerSessionAckDTO::delivery()->writeLane() : PeerWriteLane::Control;
        $this->queueOutbound(PeerSessionWire::line($envelope), $lane, false);
    }

    /**
     * Reserve an ordered span without copying the outstanding payloads. Immediate single sends retain ordinary
     * backpressure. Bulk admission and replay advance through the same FIFO on writable portions.
     *
     * @param PeerSession $session Session offering this range to its chosen writer
     * @param int $first First offered position
     * @param int $last Last offered position
     * @param int $payloadBytes Combined original payload bytes
     * @param bool $paced Whether attach or a receipt released the range together
     * @param ?PeerPayloadSpan $span Original turn containing the newly admitted prefix
     * @throws InvalidArgumentException If a retained position cannot form an envelope
     * @throws PeerTransportException If the session produces an invalid receipt
     */
    public function queueSessionRange(
        PeerSession $session, int $first, int $last, int $payloadBytes, bool $paced, ?PeerPayloadSpan $span = null,
    ): void {
        if ($this->shouldClose) {
            // A close callback can still admit a payload for redial. This socket can no longer take it.
            return;
        }
        $ack = $session->receivedThrough();
        $size = PeerSessionWire::spanBytes($first, $last, $ack, $payloadBytes);
        if (!$paced && $first < $last && $size > self::MAX_WRITE_BUFFER_BYTES && $span !== null) {
            $start = $first;
            $before = 0;
            foreach (PeerSessionWire::oversizedFrames($span, $first, $last - $first + 1, $ack, self::MAX_WRITE_BUFFER_BYTES) as $index => $bytes) {
                $seq = $first + $index;
                $wire = PeerSessionWire::spanBytes($seq, $seq, $ack, $bytes);
                $prefix = $span->prefixBytes($index);
                if ($start < $seq) {
                    $this->stageRange($session, $start, $seq - 1, $ack, PeerSessionWire::spanBytes($start, $seq - 1, $ack, $prefix - $before), false);
                }
                $this->stageRange($session, $seq, $seq, $ack, $wire, true);
                $start = $seq + 1;
                $before = $prefix + $bytes;
            }
            if ($start > $last) {
                return;
            }
            $first = $start;
            $size = PeerSessionWire::spanBytes($first, $last, $ack, $payloadBytes - $before);
        }
        $this->stageRange($session, $first, $last, $ack, $size, $paced || ($first === $last && $size > self::MAX_WRITE_BUFFER_BYTES));
    }

    /**
     * @param PeerSession $session Owner of the numbered payloads
     * @param int $first First offered position
     * @param int $last Last offered position
     * @param int $ack Reverse receipt captured at admission
     * @param int $size Exact wire bytes of this range
     * @param bool $paced Whether these bytes are covered by pacing
     * @throws InvalidArgumentException If a retained position cannot form an envelope
     * @throws PeerTransportException If the session produces an invalid receipt
     */
    private function stageRange(PeerSession $session, int $first, int $last, int $ack, int $size, bool $paced): void
    {
        $queue = $this->nodeSession === null ? $this->replay : $this->control;
        $frames = $last - $first + 1;
        $fits = $size <= self::MAX_WRITE_BUFFER_BYTES - strlen($this->writeBuffer);
        if ($fits && $this->canHandOff($frames)) {
            while (($frame = $session->takeNext($last, $ack)) !== null) {
                $this->queueOutbound(PeerSessionWire::line($frame), PeerWriteLane::Control, $paced, $queue, chargeNow: true);
            }
            return;
        }

        $range = new PeerSessionRange($last, $ack, $size);
        // An oversized frame can be handed once and copied in parts. A later receipt cannot revoke that handoff.
        if ($first === $last && $this->canHandOff(1)) {
            $range->begin($session->takeNext($last, $ack));
        }
        $this->queueSegment(new PeerOutboundSegment('', $size, PeerWriteLane::Control, $paced, $range), $queue, chargeNow: !$range->needsFrame());
    }

    /**
     * @param int $frames Consecutive frames offered for immediate handoff
     * @return bool Whether both this portion and the writer's pending slots have room
     */
    private function canHandOff(int $frames): bool
    {
        return $this->deferredRanges === 0 && $frames <= $this->writeSteps
            && $frames + count($this->outstanding) <= self::SESSION_FRAMES_PER_WRITE;
    }

    /**
     * Queues one peer frame for delivery to this link.
     *
     * A signal to an agent goes in its turn among the operations of the RT stream of this link's
     * session, once the stream is open ({@see PeerNodeSession::writeInTurn()}): an RT write this node
     * streamed to the linked node before it is out whole first, so the linked node takes the signal behind
     * the write's final part. There the part's arrival queues the master's read of it, and the signal is
     * queued for the agent behind that read, in the same order ({@see DaemonManager::deliverSignalToAgent()}).
     * The status of an agent of this node ({@see PeerAgentStatusDTO}) goes the same way: told the
     * agent stopped here or failed to start, the leader places it anew, so the status must not reach
     * the leader ahead of a write of this node still waiting for its part's credit; so do the report of
     * what this node hosts, the claims of its agents, a command's reply and an order to place an agent
     * ({@see self::readsBehindRtWrites()}). Placement and agent frames also observe earlier waiting
     * commands on this session ({@see self::goesInTurn()}). A frame packed once by its fan-out chooses the same way
     * ({@see self::sendPackedFrame()}). Every other frame - keepalive, consensus, the budgeted portions
     * of an upload, DB sync - is queued at once: none of them waits for a part's credit. A waiting frame
     * waits on the session, so a replacement of this link neither moves nor drops it. A frame sent
     * through a replaced link goes as {@see self::sendPackedFrame()} says.
     *
     * @param PeerDTO $frame Frame to send
     */
    public function sendFrame(PeerDTO $frame): void
    {
        if ($this->sessionEnded()) {
            return;
        }

        $this->sendPackedFrame($frame, $frame->toJson());
    }

    /**
     * Unnumbered link-local output. Upload frames enter their session through sendPackedFrame().
     * Numbered control payloads enter through sendPackedFrame().
     *
     * @param string $frameJson JSON of one peer frame, without the newline delimiter
     * @param PeerWriteLane $lane Writer destination from the frame's declaration
     */
    public function sendEncodedFrame(string $frameJson, PeerWriteLane $lane): void
    {
        $this->queueOutbound($frameJson, $lane, false);
    }

    /**
     * Queues one frame its fan-out packed once for every link it reaches, choosing its turn as a frame
     * of this link's own does ({@see self::sendFrame()}): a frame the linked node reads behind the
     * writes before it ({@see self::readsBehindRtWrites()}) goes in its turn among the operations of
     * the RT stream of this link's session, once the stream is open. An access re-decision of pages
     * ({@see PeerPageAccessReassessDTO}): the linked node's workers re-decide against their RT copy -
     * who is behind a connection is a row this node streams there - so a write streamed before the
     * re-decision is out whole first, and the linked node queues the re-decision for its workers behind
     * its read of that write ({@see DaemonManager::deliverPageAccessReassess()}). The claims of this
     * node's agents, which the leader folds behind its read the same way
     * ({@see DaemonManager::applyRemoteRtClaims()}), and the report of what this node hosts, broadcast
     * once its placed work is fenced. Through a replaced link upload frames enter the original upload stream.
     * Numbered control goes to the same session through {@see self::sendThroughSession()}. A frame bound to the
     * physical connection is refused.
     *
     * @param PeerDTO $frame Frame the fan-out sends
     * @param string $frameJson The same frame packed, without the newline delimiter
     * @param bool $refused Set on a local refusal known before this call returns
     * @param ?Closure(PeerSession, int): void $positionAssigned Reports the numbered position of the frame
     * @param ?Closure(): bool $mayAdmit Local permission checked after any RT wait, before admission
     * @param ?PeerPendingRequest $request Local request awaiting session numbering
     * @return PeerSendAdmission Disposition at return, with a pending or withdrawn turn counted as accepted
     */
    public function sendPackedFrame(
        PeerDTO $frame,
        string $frameJson,
        bool &$refused = false,
        ?Closure $positionAssigned = null,
        ?Closure $mayAdmit = null,
        ?PeerPendingRequest $request = null,
    ): PeerSendAdmission {
        $refused = true;
        if ($this->sessionEnded()) {
            return PeerSendAdmission::Refused;
        }
        if (PeerUploadStream::carries($frame)) {
            $admission = $this->nodeSession?->admitUpload($frame, $frameJson, $mayAdmit) ?? PeerSendAdmission::Refused;
            $refused = $admission === PeerSendAdmission::Refused;
            return $admission;
        }
        if ($this->replaced) {
            return $this->sendThroughSession($frame, $frameJson, $refused, $positionAssigned, $mayAdmit, $request);
        }
        $turn = PeerPackedTurn::pack($this->server, $frame, $frameJson, $request);
        if ($turn === null) {
            return PeerSendAdmission::Refused;
        }
        $admission = $this->queueFrame($frame, $turn, $positionAssigned, $mayAdmit);
        $refused = $admission === PeerSendAdmission::Refused;
        return $admission;
    }

    /**
     * @param PeerPackedTurn $turn Complete packed turn in wire order
     * @param ?Closure(PeerSession, int): void $positionAssigned Reports the frame position after admission into the session
     * @param ?Closure(): bool $mayAdmit Local permission for the turn to take a position or a write slot
     * @param bool $ordered Whether an unnumbered line must stay among the turns released by the RT stream
     * @return PeerSendAdmission Disposition of the main frame
     */
    private function queueSent(PeerPackedTurn $turn, ?Closure $positionAssigned, ?Closure $mayAdmit, bool $ordered = false): PeerSendAdmission
    {
        if ($mayAdmit !== null && !$mayAdmit()) {
            return $turn->request === null ? PeerSendAdmission::Accepted : PeerSendAdmission::Refused;
        }
        if ($this->sessionEnded()) {
            return PeerSendAdmission::Refused;
        }
        $ready = $turn->forAdmission();
        if ($ready === null) {
            return PeerSendAdmission::Accepted;
        }
        $session = $this->nodeSession?->link() === $this ? $this->nodeSession->session : null;
        try {
            if ($ready->batch instanceof PeerMixedTurn) {
                return $this->queueMixedTurn($ready->batch, $session);
            }
            if ($session !== null && $ready->slot !== null) {
                if ($positionAssigned === null) {
                    return $ready->sendTo($session);
                }
                $position = $session->nextPosition();
                $admission = $ready->sendTo($session);
                if ($admission === PeerSendAdmission::Accepted) {
                    $positionAssigned($session, $position);
                }
                return $admission;
            }
            if ($ready->batch instanceof PeerPlacementPrefix) {
                $span = $ready->batch->span();
                $this->queueSegment(new PeerOutboundSegment('', $span->bytes + $span->frames, PeerWriteLane::Control, false, prefix: $span));
            } else {
                $this->queueOutbound($ready->json, $ready->lane, false, $ordered ? $this->control : null);
            }
            if ($this->shouldClose || $this->sessionEnded()) {
                return PeerSendAdmission::Refused;
            }
            if ($ready->slot instanceof PeerFrameReply) {
                $ready->slot->reportOffered();
            }
            return PeerSendAdmission::Accepted;
        } catch (InvalidArgumentException | SessionLogicException $failure) {
            Logger::warning("Peer session write refused: {$failure->getMessage()}");
            $this->dropForEndedSession();
            return PeerSendAdmission::Refused;
        }
    }

    /**
     * @param PeerMixedTurn $turn Packed ordered turn released by its RT stream
     * @param ?PeerSession $session Current writer's session, absent on an unnumbered transport
     * @return PeerSendAdmission Disposition of the mixed turn's main frame
     * @throws InvalidArgumentException If an admitted position cannot form an envelope
     * @throws SessionLogicException If admission has already closed
     */
    private function queueMixedTurn(PeerMixedTurn $turn, ?PeerSession $session): PeerSendAdmission
    {
        $span = $turn->numbered->packed();
        $ack = $session?->receivedThrough() ?? 0;
        $reserve = function (int $first, int $count, int $bytes, ?int $refused) use ($turn, $span, $ack, $session): void {
            if ($this->socket === null || $this->shouldClose || $this->sessionEnded()
                || ($session !== null && $this->nodeSession?->link() !== $this)) {
                return;
            }
            $remaining = $turn->reserve($span, $first, $count, $bytes, $ack, $refused, self::MAX_WRITE_BUFFER_BYTES);
            if ($turn->reservedFrames() <= self::SESSION_FRAMES_PER_WRITE) {
                while ($turn->hasMore() && $this->canHandOff(1)) {
                    $segment = $turn->nextSegment($span);
                    $remaining -= $segment->remainingBytes;
                    if ($segment->range === null) {
                        $this->queueSegment($segment, $this->control, chargeNow: true);
                    } else {
                        $seq = $segment->range->through;
                        $this->stageRange($session, $seq, $seq, $ack, $segment->range->remainingBytes, $segment->budgeted);
                    }
                }
            }
            if ($turn->hasMore()) {
                $this->queueSegment(new PeerOutboundSegment('', $remaining, null, false, turn: $turn));
            }
        };
        if ($session === null) {
            $reserve(0, $span->frames, $span->bytes, null);
            return $this->shouldClose || $this->sessionEnded() ? PeerSendAdmission::Refused : PeerSendAdmission::Accepted;
        }
        return $turn->numbered->sendTo($session, $reserve);
    }

    /**
     * Queues one frame at once, or in its turn among the operations of the RT stream of this link's
     * session once the stream is open ({@see PeerNodeSession::writeInTurn()}): in its turn when the linked
     * node reads it behind the writes streamed before it ({@see self::readsBehindRtWrites()}), and when it
     * names an agent a frame still waiting for its turn names ({@see self::agentIdsOf()}) - then it goes
     * behind that frame, as on a worker's link ({@see WorkerClient::sendInTurn()}). The agent counts as
     * waited for until the frame naming it is written; the stream writes every frame waiting in it in the
     * end, behind an operation dropped or refused as well. The queue and its counts are the session's, so
     * a numbered turn can find a later writer ({@see self::queueForSession()}). A link-local turn
     * still waits in order, and can write only on this physical connection.
     *
     * @param PeerDTO $frame Main frame that determines the turn
     * @param PeerPackedTurn $turn Packed prefix and main frame
     * @param ?Closure(PeerSession, int): void $positionAssigned Reports the position after the RT turn runs
     * @param ?Closure(): bool $mayAdmit Local permission carried with the turn across a writer change
     * @return PeerSendAdmission Synchronous admission or acceptance into the RT stream
     */
    private function queueFrame(PeerDTO $frame, PeerPackedTurn $turn, ?Closure $positionAssigned, ?Closure $mayAdmit): PeerSendAdmission
    {
        if ($this->nodeSession !== null && self::topicOf($frame) === PeerTopicName::Membership) {
            return $this->server->membershipWrite($this->nodeSession, $turn, $positionAssigned, $mayAdmit);
        }
        if ($this->nodeSession === null || !self::goesInTurn($this->nodeSession, $frame)) {
            return $this->queueSent($turn, $positionAssigned, $mayAdmit);
        }
        $original = $turn->slot === null ? WeakReference::create($this) : null;
        return self::queueInTurn($this->server, $this->nodeSession, $frame, $turn, $positionAssigned, $mayAdmit, $original);
    }

    /**
     * Takes one packed turn for a node session that has no writer now - between connections, or while
     * its writer is closing. A frame the node reads behind the writes streamed before it, or behind a
     * frame still waiting there, takes its turn in the session's RT stream exactly as it would on a
     * link ({@see self::queueFrame()}): sent at once it would be replayed on the next connection ahead of
     * the operations and frames it must follow. Any other numbered frame takes its session position now.
     *
     * @param PeerServer $server Server that numbers a turn into a session without a writer
     * @param PeerNodeSession $held Session the turn is for
     * @param PeerDTO $frame Main frame that determines the turn
     * @param PeerPackedTurn $turn Packed prefix and main frame
     * @param ?Closure(PeerSession, int): void $positionAssigned Receives the assigned session position
     * @param ?Closure(): bool $mayAdmit Local permission checked before the turn takes a position
     * @return PeerSendAdmission Disposition of the main frame, with a waiting turn counted as accepted
     */
    public static function queueForSession(
        PeerServer $server, PeerNodeSession $held, PeerDTO $frame, PeerPackedTurn $turn, ?Closure $mayAdmit, ?Closure $positionAssigned = null,
    ): PeerSendAdmission {
        if (self::topicOf($frame) === PeerTopicName::Membership) {
            return $server->membershipWrite($held, $turn, $positionAssigned, $mayAdmit);
        }
        if ($turn->slot === null) {
            return PeerSendAdmission::Refused;
        }
        return self::goesInTurn($held, $frame)
            ? self::queueInTurn($server, $held, $frame, $turn, $positionAssigned, $mayAdmit)
            : $server->admitToSession($held, $turn, $positionAssigned, $mayAdmit);
    }

    /**
     * @param PeerNodeSession $held Session the frame is for
     * @param PeerDTO $frame Frame to send
     * @return bool Whether the frame waits for its turn among the operations of the session's RT stream
     */
    private static function goesInTurn(PeerNodeSession $held, PeerDTO $frame): bool
    {
        return ($frame instanceof PeerPlacementQueryDTO && $frame->orderedPrefix instanceof PeerPlacementPrefix)
            || self::readsBehindRtWrites($frame) || array_any(self::agentIdsOf($frame), $held->waitsInTurn(...))
            || ($held->waitsForPlacementTurn() && ($frame instanceof PeerPlacementQueryDTO || $frame instanceof PeerAgentRestartDTO
                || $frame instanceof PeerStopAgentDTO || $frame instanceof PeerProtectedModePassDTO
                || $frame instanceof PeerProtectedModeAdmitDTO || $frame instanceof PeerProtectedModeCircleDTO));
    }

    /**
     * Puts one packed turn into the queue of the session's RT stream. When its turn comes it goes to the
     * writer the session has then - numbered by the session as any frame of its class is - and without
     * one a numbered turn takes its session position for the next connection to carry, while a
     * link-local one is refused: it needs a working link.
     *
     * @param PeerServer $server Server that numbers a turn into a session without a writer
     * @param PeerNodeSession $held Session whose stream orders the turn
     * @param PeerDTO $frame Main frame that determines the turn
     * @param PeerPackedTurn $turn Packed prefix and main frame
     * @param ?Closure(PeerSession, int): void $positionAssigned Reports the position after the RT turn runs
     * @param ?Closure(): bool $mayAdmit Local permission checked when the turn comes
     * @param ?WeakReference<PeerLink> $original Physical connection of a link-local turn
     * @return PeerSendAdmission Admission of a turn that ran at once, or acceptance into the RT stream
     */
    private static function queueInTurn(
        PeerServer $server, PeerNodeSession $held, PeerDTO $frame, PeerPackedTurn $turn, ?Closure $positionAssigned, ?Closure $mayAdmit,
        ?WeakReference $original = null,
    ): PeerSendAdmission {
        $topic = self::topicOf($frame);
        $rtTopic = $topic === PeerTopicName::RtClaims || $topic === PeerTopicName::RtClaimRefusals;
        $admission = PeerSendAdmission::Accepted;
        $uploadReply = $frame instanceof PeerSignalDTO && PeerUploadFileOrder::actionFile($frame) !== null
            && $turn->slot instanceof PeerFrameReply ? $turn->slot : null;
        $reply = $uploadReply === null && ($frame instanceof PeerClientSignalDTO || ($frame instanceof PeerSignalDTO
            && ($frame->placementRecoveryRelay || $frame->actionRefusalAllowed))) && $turn->slot instanceof PeerFrameReply ? $turn->slot : null;
        $reply?->relayingActionTo($held);
        $unwritten = $uploadReply ?? $reply;
        $returned = false;
        $write = static function () use (
            $server, $held, $topic, $rtTopic, $turn, $positionAssigned, $mayAdmit, $original, $unwritten, &$admission, &$returned,
        ): void {
            $admission = PeerSendAdmission::Refused;
            if ($held->session->endReason() !== null) {
                if ($returned) {
                    $unwritten?->reportUnwritten($held->nodeId, null);
                }
                return;
            }
            $writer = $held->writer();
            if ($original !== null && ($writer === null || $writer !== $original->get())) {
                return;
            }
            $positionTaken = false;
            $assigned = $rtTopic ? static function (PeerSession $session, int $position) use (&$positionTaken, $positionAssigned): void {
                $positionTaken = true;
                $positionAssigned?->__invoke($session, $position);
            } : $positionAssigned;
            try {
                $admission = match (true) {
                    $topic === PeerTopicName::Freeze => $server->membershipWrite($held, $turn, $assigned, $mayAdmit),
                    $writer !== null => $writer->queueSent($turn, $assigned, $mayAdmit, ordered: true),
                    default => $server->admitToSession($held, $turn, $assigned, $mayAdmit),
                };
            } finally {
                // Acceptance into the stream, or a skipped send, is no session position.
                if ($rtTopic && (!$positionTaken || $admission !== PeerSendAdmission::Accepted)) {
                    $admission = PeerSendAdmission::Refused;
                    $server->refuseTopicAdmission($held);
                }
            }
            if ($admission === PeerSendAdmission::Refused) {
                if ($turn->request !== null) {
                    $server->refuseRequestAdmission($held, $turn->request);
                }
                if ($returned) {
                    $unwritten?->reportUnwritten($held->nodeId, null);
                }
            }
        };
        if ($uploadReply !== null && $held->hasUnsentTurns()) {
            $write = $held->sentUploadFiles->awaitNumbering($uploadReply, strlen($turn->json), $write);
            if ($write === null) {
                return PeerSendAdmission::Refused;
            }
        }
        $held->writeInTurn(
            $write,
            self::agentIdsOf($frame),
            $topic === PeerTopicName::Freeze || $frame instanceof PeerPlaceAgentDTO
                || $frame instanceof PeerStopAgentDTO || $frame instanceof PeerPlacementQueryDTO,
            $reply,
        );
        $returned = true;
        return $admission;
    }

    /** @return int End of the latest admission on this writer, including bytes still waiting for a slot */
    public function uploadOutboundPosition(): int
    {
        return $this->uploadQueuedPosition;
    }

    /**
     * @param int $position End of a particular serialized portion
     * @return bool Whether transport no longer retains any bytes of that portion
     */
    public function hasRemovedUploadThrough(int $position): bool
    {
        $first = array_key_first($this->outstanding);
        return $position <= ($first === null ? $this->uploadQueuedPosition : $first - $this->outstanding[$first]);
    }

    /**
     * Move staged bytes only as transport room opens; count only actual native removal.
     *
     * @throws SocketException When transport writing fails
     * @throws HilosException When a transport callback cannot complete
     */
    public function write(): void
    {
        if ($this->writing || $this->replaced || $this->sessionEnded()) {
            return;
        }
        $this->writing = true;
        try {
            $this->writePortion();
        } finally {
            $this->writing = false;
            $this->writeSteps = self::SESSION_FRAMES_PER_WRITE;
            $this->chargedSegments = [];
        }
    }

    /**
     * @throws SocketException When transport writing fails
     * @throws HilosException When a transport callback cannot complete
     */
    private function writePortion(): void
    {
        $this->fillOutboundBuffer();
        $beforeBytes = strlen($this->writeBuffer);
        $closeWhenDrained = $this->closeWhenOutputDrained;
        $this->closeWhenOutputDrained = false;
        try {
            parent::write();
        } finally {
            if (!$this->shouldClose) {
                $this->recordOutboundRemoval($beforeBytes - strlen($this->writeBuffer));
            } else {
                $this->discardOutbound();
            }
            $this->closeWhenOutputDrained = $closeWhenDrained;
            if ($closeWhenDrained && !$this->hasPendingWrite()) {
                $this->closeWhenOutputDrained = false;
                $this->markShouldClose();
            }
            if (!$this->shouldClose && !$this->replaced && $this->writeBuffer === '') {
                if ($this->hasRtWriteSlot()) {
                    $this->nodeSession?->rtSyncStream?->writerReady();
                }
                if ($this->writeBuffer !== '' || $this->nextQueue() !== null
                    || ($this->writeSteps === 0 && $this->nodeSession?->rtSyncStream?->hasWritableFrame())) {
                    $this->markReady();
                }
            }
        }
    }

    /** @return bool Whether native or staged serialized bytes still need transport */
    public function hasPendingWrite(): bool
    {
        return !$this->outboundSegments->isEmpty() || !$this->replay->isEmpty() || !$this->unguaranteed->isEmpty()
            || !$this->control->isEmpty() || !$this->uploads->isEmpty() || $this->hasSessionUpload();
    }

    /** Reports the eligibility change before the server disposes of the socket. */
    public function markShouldClose(): void
    {
        if (!$this->shouldClose) {
            parent::markShouldClose();
            $this->server->onLinkMarkedClosing($this);
        }
    }

    /** Close after the entire FIFO, including deferred upload spans, has drained. */
    public function closeOnceWritten(): void
    {
        if (!$this->hasPendingWrite()) {
            $this->markShouldClose();
            return;
        }
        $this->closeWhenOutputDrained = true;
        $this->markReady();
    }

    /**
     * Returns the remote node identity once the handshake has completed.
     *
     * @return ?NodeIdentity Remote identity, or null before the handshake completes
     */
    public function remoteIdentity(): ?NodeIdentity
    {
        return $this->remoteIdentity;
    }

    /** @return ?NodeIdentity Certified identity awaiting activation */
    public function candidateIdentity(): ?NodeIdentity
    {
        return $this->candidateIdentity;
    }

    /** @return ?string Start the remote node named in this link's handshake, or null until learned */
    public function remoteStart(): ?string
    {
        return $this->remoteStart;
    }

    /** @return int Highest term the remote node named in this link's handshake */
    public function remoteKnownTerm(): int
    {
        return $this->remoteKnownTerm;
    }

    /** @return ?string Name in the verified peer certificate, if TLS has completed */
    public function certifiedPeerName(): ?string
    {
        return $this->transport->verifiedPeerName();
    }

    /** @return bool Whether another link of the same session replaced this one ({@see self::markReplaced()}) */
    public function isReplaced(): bool
    {
        return $this->replaced;
    }

    /**
     * @param NodeIdentity $remote Certified identity of the new active link
     * @throws EventLoopException When the newly eligible ping deadline cannot be armed
     */
    public function activate(NodeIdentity $remote): void
    {
        $this->armLiveness(activating: true);
        $this->remoteIdentity = $remote;
        $this->candidateIdentity = null;
    }

    /**
     * Marks this link replaced by another link of the same session, which already writes for it. Set once:
     * from here this link's unread and further input is not parsed, nothing more is written to it - what it
     * still held for the peer is dropped, and the session sends its numbered frames again on the link that
     * replaced it - and no ping goes on it. Its close is not the node's departure: it is no longer the
     * working link ({@see PeerServer::onLinkClosed()}). The side that dialed the replacing link closes it at
     * once; the other side waits for that close or for its own silence deadline.
     *
     * @param bool $close Whether this side closes the link now
     * @throws EventLoopException When the remaining silence deadline cannot be armed
     */
    public function markReplaced(bool $close): void
    {
        if ($this->replaced) {
            return;
        }
        $this->replaced = true;
        $this->stopReading();
        $this->discardOutbound();
        if ($close) {
            $this->markShouldClose();
        }
        $this->armLiveness();
    }

    /** @param Closure(): void $activate Revalidated activation after the previous generation finishes closing */
    public function holdActivation(Closure $activate): void
    {
        $this->activationHeld = true;
        $this->waitingActivation = $activate;
    }

    /**
     * @param bool $inCandidateRead Whether the original handshake handler is still on this stack
     * @throws HilosException When the activation encounters a protocol or observer failure
     * @throws RandomException When a peer callback encounters an entropy refusal
     */
    public function releaseActivation(bool $inCandidateRead): void
    {
        $this->activationHeld = false;
        if ($inCandidateRead) {
            $this->completeWaitingActivation();
        } else {
            // The candidate's normal read owner contains its protocol and observer failures.
            $this->continueReadBuffer();
            $this->markReady();
        }
    }

    /**
     * @throws HilosException When a link, RT or membership callback fails
     * @throws RandomException When a peer callback encounters an entropy refusal
     */
    private function completeWaitingActivation(): void
    {
        $activate = $this->waitingActivation;
        $this->waitingActivation = null;
        $activate?->__invoke();
    }

    /**
     * Reports whether this side opened the connection (sent the hello).
     *
     * The duplicate-link tie-break keeps the connection dialed by the smaller node
     * id, so the collapse needs to know each link's direction.
     *
     * @return bool True for the dialing side, false for the accepting side
     */
    public function isDialer(): bool
    {
        return $this->dialer;
    }

    /** @return bool Whether this side dialed the link and still waits for the peer's welcome */
    public function awaitsWelcome(): bool
    {
        return $this->dialer && !$this->welcomed && !$this->shouldClose;
    }

    /**
     * Reports whether the peer closed this dialed link after TLS came up but before it welcomed us.
     *
     * In TLS 1.3 a refusal of the dialer's certificate is known only to the accepting side: the
     * dialer finishes its own handshake and then finds the connection closed. A duplicate or a
     * transport failure may also close before welcome, so the server logs a neutral warning.
     *
     * @return bool True for a dialing link whose TLS handshake completed, that never accepted a
     *              welcome, and that this side did not drop on its own
     */
    public function closedUnwelcomed(): bool
    {
        return $this->dialer && !$this->welcomed && !$this->droppedHere && !$this->transport->needsHandshake();
    }

    /** @return bool Whether this link closed on its own silence timeout */
    public function closedBySilence(): bool
    {
        return $this->closedBySilence;
    }

    /** @return float Monotonic seconds when this transport last received new bytes */
    public function lastHeardAt(): float
    {
        return $this->lastHeardAt;
    }

    /** @return float Monotonic seconds this transport falls silent at unless its peer is heard before then */
    public function silenceDeadline(): float
    {
        return $this->lastHeardAt + $this->linkTimeoutSec;
    }

    /**
     * Silently closes this link after it lost the duplicate-link tie-break.
     *
     * The peer is still reachable over the surviving link, so this must not look
     * like a departure: the remote identity is cleared first, which makes
     * {@see onClose()} unable to report a departure. Already queued handshake control
     * frames are written before the socket closes.
     *
     * @throws EventLoopException When the remaining silence deadline cannot be armed
     */
    public function discardAsDuplicate(): void
    {
        $this->candidateIdentity = null;
        $this->remoteIdentity = null;
        $this->droppedHere = true;
        $this->stopReading();
        $this->closeOnceWritten();
        $this->armLiveness();
    }

    /**
     * A retired generation cannot accept more input while its sockets await their close portion.
     *
     * @throws SocketException When the transport refuses input
     * @throws HilosException When a protocol handler refuses a frame
     * @throws RandomException When activation cannot obtain entropy
     */
    public function read(): void
    {
        if ($this->shouldClose || $this->sessionEnded()) {
            return;
        }
        if (!$this->activationHeld && $this->waitingActivation !== null) {
            $this->completeWaitingActivation();
        }
        parent::read();
    }

    /** @param string $bytes Next application read, retained whole until this reader gets its turn */
    protected function appendReadBytes(string $bytes): void
    {
        $this->inputChunks->enqueue($bytes);
        $this->queuedInputBytes += strlen($bytes);
    }

    /** @return bool Whether the cursor or a later parked portion still holds input */
    protected function hasBufferedInput(): bool
    {
        return $this->queuedInputBytes !== 0 || $this->inputCursor->consumed < strlen($this->readBuffer);
    }

    /**
     * Dispatches a bounded portion of whole peer frames, closing on a bad frame. A replaced link parses nothing
     * more, not even the frames already in its buffer ({@see self::markReplaced()}).
     *
     * @throws SocketException If buffer size or JSON depth exceeds limits
     * @throws PeerTransportException When a peer control frame arrives out of sequence
     * @throws InvalidArgumentException When the re-hydrate signal cannot be named
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws RandomException When peer activation cannot obtain entropy
     * @throws HilosException Whatever the project's own leadership duties raise when this node wins a term
     */
    protected function processReadBuffer(): void
    {
        $bytesLeft = $this->readBufferSize;
        $chunksLeft = self::MAX_MESSAGES_PER_READ;
        $processed = 0;
        while ($this->hasBufferedInput()) {
            // Handling a frame can tear this link down mid-buffer. Once it is closing, stop
            // parsing the frames that followed in the same read, or a trailing gossip frame
            // would be mis-flagged as arriving before the (now-undone) handshake. A replacement that its
            // own hello or welcome has just held stops before the next frame, which stays in the buffer.
            if ($this->shouldClose || $this->activationHeld || $this->sessionEnded() || $this->replaced || $this->gaveWay) {
                break;
            }

            if (!$this->hasCompleteJsonMessage($this->readBuffer, $this->inputCursor, $this->queuedInputBytes)) {
                if ($this->inputChunks->isEmpty()) {
                    break;
                }
                if ($chunksLeft === 0 || strlen($this->inputChunks->bottom()) > $bytesLeft) {
                    $this->continueReadBuffer();
                    break;
                }
                $this->inputCursor->compact($this->readBuffer);
                $chunk = $this->inputChunks->dequeue();
                $this->queuedInputBytes -= strlen($chunk);
                $bytesLeft -= strlen($chunk);
                --$chunksLeft;
                $this->readBuffer .= $chunk;
                unset($chunk);
                continue;
            }
            if ($processed === self::MAX_MESSAGES_PER_READ) {
                $this->continueReadBuffer();
                break;
            }
            $message = $this->inputCursor->take($this->readBuffer);
            ++$processed;

            try {
                $data = json_decode($message, true);
                if (!is_array($data)) {
                    throw new PeerTransportException('Peer frame is not a JSON object');
                }
                $frame = PeerDTO::fromWireData($data, $message);
                $request = PeerRequestWire::envelopeOf($data);
                $envelope = $this->incomingEnvelope($frame, $data, $message);
                if (($request !== null || $frame instanceof PeerRequestOutcomeDTO) && $envelope === null) {
                    throw new PeerTransportException('Peer requests and outcomes require a numbered session');
                }
                if (PeerUploadStream::carries($frame)) {
                    if ($this->nodeSession === null || $this->nodeSession->writer() !== $this || $this->remoteIdentity === null) {
                        throw new PeerTransportException('Upload frame arrived outside its active node session');
                    }
                    $this->nodeSession->uploadStream()->receive($data, fn () => $this->handleFrame($frame));
                } elseif (array_key_exists(PeerUploadStream::FIELD_SEQUENCE, $data)
                    || array_key_exists(PeerUploadStream::FIELD_ACKNOWLEDGED, $data)) {
                    throw new PeerTransportException('Only upload frames may carry upload positions');
                } elseif ($envelope === null) {
                    $this->handleFrame($frame);
                } elseif ($envelope->isAcknowledgementOnly()) {
                    $this->nodeSession->session->receive($envelope);
                } else {
                    $this->nodeSession->receive($envelope, fn () => $this->handleFrame($frame, $request));
                }
            } catch (PeerTransportException $e) {
                Logger::warning("Peer link dropped: {$e->getMessage()}");
                $this->droppedHere = true;
                $this->markShouldClose();
                return;
            }
        }
        if ($this->inputCursor->consumed === strlen($this->readBuffer)) {
            $this->inputCursor->compact($this->readBuffer);
        }
        $this->nodeSession?->session->flushAcknowledgement();
    }

    /**
     * @param PeerDTO $frame Parsed frame, including its instance-specific delivery lane
     * @param array<string, mixed> $data Fields decoded from the same line
     * @param string $message Original wire bytes
     * @return ?PeerSessionEnvelope Validated session input, or null for a frame dispatched directly
     * @throws PeerTransportException When the positions do not belong to this frame or connection
     * @throws InvalidArgumentException If the envelope refuses the validated positions
     */
    private function incomingEnvelope(PeerDTO $frame, array $data, string $message): ?PeerSessionEnvelope
    {
        $envelope = PeerSessionWire::envelopeOf($data, $message);
        if ($envelope !== null) {
            if ($this->nodeSession === null || !$frame->frameDelivery()->isNumbered()) {
                throw new PeerTransportException('Only guaranteed control frames on a peer session may carry a sequence');
            }
            return $envelope;
        }
        if ($frame instanceof PeerSessionAckDTO) {
            if ($this->nodeSession === null) {
                throw new PeerTransportException('Session acknowledgment arrived before peer activation');
            }
            return PeerSessionEnvelope::acknowledgement($frame->acknowledged);
        }
        if (array_key_exists(PeerSessionWire::FIELD_ACKNOWLEDGED, $data)) {
            throw new PeerTransportException('Only a standalone peer acknowledgment may carry ack without seq');
        }
        if ($this->nodeSession !== null && $frame->frameDelivery()->isNumbered()) {
            throw new PeerTransportException('Guaranteed control frame arrived without peer session positions');
        }
        return null;
    }

    /**
     * Actual inbound application bytes renew liveness, including an incomplete frame's new tail.
     *
     * @throws EventLoopException When the renewed liveness deadline cannot be armed
     */
    protected function onReadData(): void
    {
        $this->lastHeardAt = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $this->armLiveness();
    }

    /**
     * Runs the per-link keepalive: closes a silent link, otherwise pings a quiet one.
     *
     * A link that has heard nothing for the timeout is closed as dead — a hung-but-connected
     * node whose event loop froze with the socket open; its close ends the node's session when
     * no other link of the node's start was heard either ({@see self::onClose()}), and that end
     * departs the node into the offline/failover path; the same timeout also bounds a stalled
     * half-open handshake. Before that, a link quiet for the keepalive interval sends a
     * {@see PeerPingDTO} (spaced by the interval) to draw a pong and prove the peer alive; a
     * busy link resets its clock on new inbound application bytes and never pings. Pinging waits for the
     * handshake, so a half-open link only times out.
     * Native-bound links ignore unrelated polling passes until their own timer is due.
     *
     * @throws EventLoopException When the next liveness deadline cannot be armed
     */
    public function onTick(): void
    {
        if ($this->shouldClose || $this->sessionEnded()
            || $this->socket === null || ($this->livenessTimer !== null && !$this->livenessReady)) {
            return;
        }
        $this->livenessReady = false;
        $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $silentFor = $now - $this->lastHeardAt;

        if ($silentFor >= $this->linkTimeoutSec) {
            Logger::warning("Peer link timed out after {$silentFor}s of silence"
                . ($this->remoteIdentity !== null ? " to {$this->remoteIdentity->nodeId}" : ' (handshake never completed)'));
            $this->droppedHere = true;
            $this->closedBySilence = true;
            $this->markShouldClose();
            $this->armLiveness();
            return;
        }

        if ($this->remoteIdentity !== null && !$this->replaced
            && $silentFor >= $this->keepaliveIntervalSec
            && ($now - $this->lastPingAt) >= $this->keepaliveIntervalSec) {
            $this->sendFrame(new PeerPingDTO());
            $this->lastPingAt = $now;
        }
        $this->armLiveness();
    }

    /**
     * Notifies the server, which takes this link off the node's route ({@see PeerServer::onLinkClosed()}). The close
     * alone is no departure of the node: that comes with the end of the node's session. The RT stream is the session's
     * and is left as it is: its frames waiting behind a write, its waits for answers and a snapshot it is reading all
     * go on on the session's next writer, and only the end of the session gives them up
     * ({@see PeerServer::onSessionEnded()}). The server notification finishes even when an earlier step
     * raises. The closer receives the first entropy refusal if either phase encounters one, or the first other failure.
     * A writer closed on its own silence ends the session at once only when no other link of the node's start number
     * has heard it within the timeout either ({@see PeerServer::sessionSilenceDeadline()}); otherwise its close is a
     * cut, and the session waits from the latest input on those links. The end is a leave when the node announced one.
     * On an ordinary cut the node session keeps numbered payloads after this link discards its outbound FIFO.
     *
     * @throws HilosException When the disconnect deadline, terminal upload settlement or RT stream close fails
     * @throws ClusterException With the original RandomException when session cleanup cannot obtain entropy
     */
    protected function onClose(): void
    {
        if (!$this->shouldClose) {
            $this->shouldClose = true;
            $this->server->onLinkMarkedClosing($this);
        }
        $this->waitingActivation = null;
        $this->readBuffer = '';
        if (!$this->inputChunks->isEmpty()) {
            $chunks = $this->inputChunks;
            $this->inputChunks = new SplQueue();
            $this->queuedInputBytes = 0;
            $this->server->discardPeerData(static function () use ($chunks): bool {
                $chunks->dequeue();
                return !$chunks->isEmpty();
            });
        }
        $this->discardOutbound();
        $this->releaseSessionBinding();
        $failure = null;
        try {
            if ($this->closedBySilence && $this->nodeSession?->link() === $this
                && $this->server->sessionSilenceDeadline($this->nodeSession, $this->silenceDeadline())
                    <= hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND) {
                $this->nodeSession->session->end($this->nodeSession->silenceEndReason());
            }
        } catch (Throwable $raised) {
            $failure = $raised;
        }
        try {
            $this->server->onLinkClosed($this);
        } catch (Throwable $raised) {
            if ($failure === null || ($raised instanceof RandomException && !$failure instanceof RandomException)) {
                $failure = $raised;
            }
        }
        if ($failure instanceof RandomException) {
            throw new ClusterException('Could not obtain entropy while closing the peer link', previous: $failure);
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @return int Pending ordinary bytes outside paced session ranges and upload grants
     */
    protected function outboundBackpressureBytes(): int
    {
        return $this->ordinaryOutboundBytes;
    }

    /**
     * Equal future deadlines retain their native generation; outbound traffic never renews silence.
     *
     * @param bool $activating Include the ping deadline before publishing the new route
     * @throws EventLoopException When the nearest action cannot be armed
     */
    private function armLiveness(bool $activating = false): void
    {
        if ($this->livenessTimer === null) {
            return;
        }
        if ($this->shouldClose || $this->socket === null) {
            $this->livenessTimer->armAt(null);
            return;
        }

        $at = $this->silenceDeadline();
        if (($activating || $this->remoteIdentity !== null) && !$this->replaced) {
            $at = min($at, max(
                $this->lastHeardAt + $this->keepaliveIntervalSec,
                $this->lastPingAt + $this->keepaliveIntervalSec,
            ));
        }
        $this->livenessTimer->armAt($at);
    }

    /**
     * Takes a frame sent through this link after another link of its session replaced it. A numbered frame
     * goes to the session: to the writer it has now, or, while it has none, into its queue for the next
     * connection to carry ({@see self::queueForSession()}). An unnumbered frame - a vote, the leader's beat,
     * the clock - is bound to the connection it was sent on and is refused.
     *
     * @param PeerDTO $frame Frame sent through this link
     * @param string $frameJson The same frame packed, without the newline delimiter
     * @param bool $refused Set on a local refusal known before this call returns
     * @param ?Closure(PeerSession, int): void $positionAssigned Reports the numbered position of the frame
     * @param ?Closure(): bool $mayAdmit Local permission checked before admission
     * @param ?PeerPendingRequest $request Local request awaiting session numbering
     * @return PeerSendAdmission Disposition of the frame in its session
     */
    private function sendThroughSession(
        PeerDTO $frame, string $frameJson, bool &$refused, ?Closure $positionAssigned, ?Closure $mayAdmit, ?PeerPendingRequest $request,
    ): PeerSendAdmission {
        $held = $this->nodeSession;
        if ($held === null || !$frame->frameDelivery()->isNumbered()) {
            return PeerSendAdmission::Refused;
        }
        $writer = $held->writer();
        if ($writer !== null) {
            return $writer->sendPackedFrame($frame, $frameJson, $refused, $positionAssigned, $mayAdmit, $request);
        }
        $turn = PeerPackedTurn::pack($this->server, $frame, $frameJson, $request);
        if ($turn === null) {
            return PeerSendAdmission::Refused;
        }
        $admission = self::queueForSession($this->server, $held, $frame, $turn, $mayAdmit, $positionAssigned);
        $refused = $admission === PeerSendAdmission::Refused;
        return $admission;
    }

    /**
     * @param string $frameJson Packed peer frame
     * @param PeerWriteLane $lane Writer destination of the frame
     * @param bool $budgeted Whether the session portion budget or both upload grants cover these bytes
     * @param ?SplQueue<PeerOutboundSegment> $queue Explicit destination for an ordered sequence
     * @param bool $chargeNow Whether this numbered line consumes its writer step now
     */
    private function queueOutbound(string $frameJson, PeerWriteLane $lane, bool $budgeted, ?SplQueue $queue = null, bool $chargeNow = false): void
    {
        $bytes = $frameJson . "\n";
        $this->queueSegment(new PeerOutboundSegment($bytes, strlen($bytes), $lane, $budgeted), $queue, $chargeNow);
    }

    /** @param PeerRtSyncStreamDTO $part Kept part at its original place among the attach offers */
    public function replayRtFrame(PeerRtSyncStreamDTO $part): void
    {
        $this->queueOutbound($part->toJson(), $part->frameDelivery()->writeLane(), false, $this->replay);
    }

    /** Wake on new upload work when transport can take another line. */
    public function wakeUploadWriter(): void
    {
        if ($this->writeBuffer === '') {
            $this->markReady();
        }
    }

    /** @return bool Whether this writer can pull another session upload frame */
    private function hasSessionUpload(): bool
    {
        return !$this->shouldClose && !$this->replaced && $this->nodeSession?->link() === $this
            && $this->nodeSession->uploadStream?->hasWritableFrame();
    }

    /**
     * @param string $line Upload frame with its current stream prefix
     * @param bool $budgeted Whether source and receiver grants cover the portion
     * @return int Physical end of this copy on this writer
     */
    public function stageUpload(string $line, bool $budgeted): int
    {
        $bytes = $line . "\n";
        $segment = new PeerOutboundSegment($bytes, strlen($bytes), PeerWriteLane::Data, $budgeted);
        $this->reserveSegment($segment);
        $this->uploads->enqueue($segment);
        return $segment->endPosition;
    }

    /** @return bool Whether a live RT part or answer can take the physical tape now */
    public function hasRtWriteSlot(): bool
    {
        return $this->writeSteps > 0 && !$this->shouldClose && !$this->replaced && !$this->sessionEnded()
            && $this->writeBuffer === '' && $this->outboundSegments->isEmpty()
            && $this->replay->isEmpty() && $this->unguaranteed->isEmpty() && $this->control->isEmpty()
            && $this->continuation === null && (!$this->preferUpload || ($this->uploads->isEmpty() && !$this->hasSessionUpload()));
    }

    /** @param PeerRtSyncStreamDTO $frame Part or answer the session has just obtained a physical slot for */
    public function writeRtFrame(PeerRtSyncStreamDTO $frame): void
    {
        $bytes = $frame->toJson() . "\n";
        $segment = new PeerOutboundSegment($bytes, strlen($bytes), $frame->frameDelivery()->writeLane(), false);
        --$this->writeSteps;
        $this->reserveSegment($segment);
        $this->appendSpan($segment, $bytes);
        $this->preferUpload = true;
        $this->markReady();
    }

    /**
     * @param PeerOutboundSegment $segment New line or ordered reservation for this writer
     * @param ?SplQueue<PeerOutboundSegment> $queue Explicit destination for a member of an ordered turn
     * @param bool $chargeNow Whether taking this frame uses a step before it enters the tape
     */
    private function queueSegment(PeerOutboundSegment $segment, ?SplQueue $queue = null, bool $chargeNow = false): void
    {
        if ($this->shouldClose || $this->sessionEnded() || $this->replaced) {
            return;
        }
        $queue ??= match (true) {
            // The handshake prefix shares the first FIFO with the urgent lines that follow it.
            $this->nodeSession === null && $this->remoteIdentity === null => $this->unguaranteed,
            $segment->lane === PeerWriteLane::Unguaranteed => $this->unguaranteed,
            $segment->lane === PeerWriteLane::Data => $this->uploads,
            default => $this->control,
        };
        $this->reserveSegment($segment);
        if ($chargeNow) {
            --$this->writeSteps;
            $this->chargedSegments[$segment->endPosition] = true;
        }
        if ($segment->turn !== null || $segment->range !== null) {
            ++$this->deferredRanges;
        }
        $queue->enqueue($segment);
        // A lower lane may already be queued but waiting for the scheduled RT pass.
        if (($this->writeBuffer === '' && $queue->count() === 1) || $this->ordinaryOutboundBytes > self::MAX_WRITE_BUFFER_BYTES) {
            $this->markReady();
        }
    }

    /** @param PeerOutboundSegment $segment Reservation charged once, before the writer chooses a lane */
    private function reserveSegment(PeerOutboundSegment $segment): void
    {
        $this->uploadQueuedPosition += $segment->remainingBytes;
        $segment->endPosition = $this->uploadQueuedPosition;
        $this->outstanding[$segment->endPosition] = $segment->remainingBytes;
        if (!$segment->budgeted) {
            $this->ordinaryOutboundBytes += $segment->turn?->ordinaryBytes ?? $segment->remainingBytes;
        }
    }

    /** @return ?SplQueue<PeerOutboundSegment> Next queue with a frame eligible for the tape */
    private function nextQueue(): ?SplQueue
    {
        if ($this->continuation !== null) {
            return $this->continuation;
        }
        foreach ([$this->unguaranteed, $this->replay, $this->control] as $queue) {
            if (!$queue->isEmpty()) {
                return $queue;
            }
        }
        if ($this->writeBuffer !== '' || ($this->uploads->isEmpty() && !$this->hasSessionUpload())
            || (!$this->preferUpload && $this->nodeSession?->rtSyncStream?->hasWritableFrame())) {
            return null;
        }
        return $this->uploads;
    }

    /**
     * Refill only an empty native buffer. An ordered turn stays at its place in its queue.
     *
     * @throws InvalidArgumentException If a retained position cannot form a numbered envelope
     */
    private function fillOutboundBuffer(): void
    {
        if ($this->writeBuffer !== '' || $this->shouldClose) {
            return;
        }
        while (strlen($this->writeBuffer) < self::MAX_WRITE_BUFFER_BYTES && ($queue = $this->nextQueue()) !== null) {
            $segment = $queue->isEmpty() ? null : $queue->bottom();
            $charged = $segment !== null && isset($this->chargedSegments[$segment->endPosition]);
            if (!$charged && $this->writeSteps === 0) {
                break;
            }
            if ($segment?->turn !== null) {
                $child = $segment->turn->nextSegment();
                $child->endPosition = $segment->endPosition;
                $segment->remainingBytes -= $child->remainingBytes;
                if (!$segment->turn->hasMore()) {
                    $queue->dequeue();
                    --$this->deferredRanges;
                }
                if ($child->range !== null) {
                    ++$this->deferredRanges;
                }
                $queue->unshift($child);
                continue;
            }
            if ($segment !== null && $this->writeBuffer !== '' && ($segment->lane === PeerWriteLane::Data
                || ($segment->range !== null && $segment->remainingBytes > self::MAX_WRITE_BUFFER_BYTES
                    && !$segment->range->needsFrame()))) {
                break;
            }
            if ($charged) {
                unset($this->chargedSegments[$segment->endPosition]);
            } else {
                --$this->writeSteps;
            }
            if ($segment === null) {
                $this->nodeSession->uploadStream->writeNext($this);
                $segment = $queue->bottom();
            }
            $room = self::MAX_WRITE_BUFFER_BYTES - strlen($this->writeBuffer);
            $session = $this->nodeSession?->link() === $this ? $this->nodeSession->session : null;
            $bytes = $segment->takeBytes($session, $room);
            $this->appendSpan($segment, $bytes, $segment->range?->skippedBytes ?? 0);
            $this->continuation = $segment->isPartialFrame() ? $queue : null;
            if ($segment->remainingBytes === 0) {
                $queue->dequeue();
                if ($segment->range !== null) {
                    --$this->deferredRanges;
                }
            }
            if ($segment->lane === PeerWriteLane::Data) {
                if ($queue === $this->uploads) {
                    $this->preferUpload = false;
                }
                break;
            }
        }
    }

    /**
     * @param PeerOutboundSegment $segment Source reservation
     * @param string $bytes Bytes taking their physical place in this write
     * @param int $skipped Tail of a range acknowledged before handoff
     */
    private function appendSpan(PeerOutboundSegment $segment, string $bytes, int $skipped = 0): void
    {
        $size = strlen($bytes);
        $this->writeBuffer .= $bytes;
        $segment->remainingBytes -= $size + $skipped;
        $this->outboundSegments->enqueue(new PeerWriteSpan($segment->endPosition, $size, $skipped, $segment->budgeted));
    }

    /** @param int $bytes Bytes actually removed by the parent writer */
    private function recordOutboundRemoval(int $bytes): void
    {
        while (!$this->outboundSegments->isEmpty()) {
            $span = $this->outboundSegments->bottom();
            $removed = min($bytes, $span->remainingBytes);
            $bytes -= $removed;
            $span->remainingBytes -= $removed;
            if ($span->remainingBytes === 0) {
                $removed += $span->skipped;
                $this->outboundSegments->dequeue();
            }
            $this->retireBytes($span->endPosition, $removed);
            if (!$span->budgeted) {
                $this->ordinaryOutboundBytes -= $removed;
            }
            if ($span->remainingBytes !== 0) {
                break;
            }
        }
    }

    /**
     * @param int $end End position assigned before lane selection
     * @param int $bytes Bytes released from that reservation
     */
    private function retireBytes(int $end, int $bytes): void
    {
        $this->outstanding[$end] -= $bytes;
        if ($this->outstanding[$end] === 0) {
            unset($this->outstanding[$end]);
        }
    }

    /** Detach all queues together once native TLS releases its prefix. Clean them on the server's ordinary budget. */
    private function discardOutbound(): void
    {
        if ($this->transport instanceof SocketWriteRetention && $this->transport->pendingWriteBytes() > 0) {
            return;
        }
        $this->writeBuffer = '';
        if (!$this->hasPendingWrite()) {
            return;
        }
        $queues = [$this->outboundSegments, $this->replay, $this->unguaranteed, $this->control, $this->uploads];
        $this->outboundSegments = new SplQueue();
        $this->replay = new SplQueue();
        $this->unguaranteed = new SplQueue();
        $this->control = new SplQueue();
        $this->uploads = new SplQueue();
        $this->continuation = null;
        $this->deferredRanges = 0;
        $this->ordinaryOutboundBytes = 0;
        $this->server->startPeerCleanup(function () use ($queues): bool {
            foreach ($queues as $queue) {
                if ($queue->isEmpty()) {
                    continue;
                }
                $segment = $queue->bottom();
                if ($segment instanceof PeerOutboundSegment && $segment->turn?->discardBlock()) {
                    return true;
                }
                $queue->dequeue();
                $end = $segment->endPosition;
                $released = $segment->remainingBytes + ($segment instanceof PeerWriteSpan ? $segment->skipped : 0);
                unset($segment);
                $this->retireBytes($end, $released);
                break;
            }
            return array_any($queues, static fn (SplQueue $queue): bool => !$queue->isEmpty());
        });
    }

    /**
     * Routes a parsed frame to its handler.
     *
     * @param PeerDTO $frame Parsed peer frame
     * @param ?PeerRequestWire $request Coordinates of a numbered request
     * @throws PeerTransportException When the frame is out of sequence or of an unknown type
     * @throws RandomException When peer activation cannot obtain entropy
     * @throws ClusterException When the local leadership claim cannot be published
     */
    private function handleFrame(PeerDTO $frame, ?PeerRequestWire $request = null): void
    {
        match (true) {
            $frame instanceof PeerHelloDTO => $this->onHello($frame),
            $frame instanceof PeerWelcomeDTO => $this->onWelcome($frame),
            $frame instanceof PeerTopicSnapshotDTO => $this->onTopicSnapshot($frame),
            $frame instanceof PeerTopicChangeDTO => $this->onTopicChange($frame),
            $frame instanceof PeerRequestVoteDTO => $this->onRequestVote($frame),
            $frame instanceof PeerVoteReplyDTO => $this->onVoteReply($frame),
            $frame instanceof PeerHeartbeatDTO => $this->onHeartbeat($frame),
            $frame instanceof PeerPlaceAgentDTO => $this->onPlaceAgent($frame, $request),
            $frame instanceof PeerStopAgentDTO => $this->onStopAgent($frame, $request),
            $frame instanceof PeerAgentStatusDTO => $this->onAgentStatus($frame),
            $frame instanceof PeerPlacementQueryDTO => $this->onPlacementQuery($frame),
            $frame instanceof PeerPlacementReportDTO => $this->onPlacementReport($frame),
            $frame instanceof PeerPlacementViewDTO => $this->onPlacementView($frame),
            $frame instanceof PeerPlacementRequestDTO => $this->onPlacementRequest($frame, $request),
            $frame instanceof PeerAgentRestartDTO => $this->onAgentRestart($frame, $request),
            $frame instanceof PeerRequestOutcomeDTO => $this->onRequestOutcome($frame),
            $frame instanceof PeerSignalDTO => $this->onSignal($frame, $request),
            $frame instanceof PeerUploadReserveDTO, $frame instanceof PeerUploadGrantedDTO,
            $frame instanceof PeerUploadAcceptedDTO, $frame instanceof PeerUploadReleaseDTO => $this->onUploadControl($frame),
            $frame instanceof PeerRtSyncStreamDTO => $this->onRtSyncStream($frame),
            $frame instanceof PeerDbSyncDTO => $this->onDbSync($frame),
            $frame instanceof PeerSourceInterestAnsweredDTO => $this->onSourceInterestAnswered($frame),
            $frame instanceof PeerRtSnapshotQueryDTO => $this->onRtSnapshotQuery($frame),
            $frame instanceof PeerRtSnapshotRequestDTO => $this->onRtSnapshotRequest($frame),
            $frame instanceof PeerRtReplicaOfferDTO => $this->onRtReplicaOffer($frame),
            $frame instanceof PeerClientSignalDTO => $this->onClientSignal($frame),
            $frame instanceof PeerClientFanoutDTO => $this->onClientFanout($frame),
            $frame instanceof PeerConnectionDropDTO => $this->onConnectionDrop($frame),
            $frame instanceof PeerPageAccessReassessDTO => $this->onPageAccessReassess($frame),
            $frame instanceof PeerGroupLeaveAllDTO => $this->onGroupLeaveAll($frame),
            $frame instanceof PeerHttpReplyDTO => $this->onHttpReply($frame),
            $frame instanceof PeerCommandReplyDTO => $this->onCommandReply($frame),
            $frame instanceof PeerProtectedModeEnableDTO => $this->onProtectedModeEnable($frame),
            $frame instanceof PeerProtectedModeReadyDTO => $this->onProtectedModeReady($frame),
            $frame instanceof PeerProtectedModeRefusedDTO => $this->onProtectedModeRefused($frame),
            $frame instanceof PeerProtectedModeDisableDTO => $this->onProtectedModeDisable($frame),
            $frame instanceof PeerProtectedModeNodeReportDTO => $this->onProtectedModeNodeReport($frame),
            $frame instanceof PeerDbReHydrateDTO => $this->onDbReHydrate($frame),
            $frame instanceof PeerDbReHydratedDTO => $this->onDbReHydrated($frame),
            $frame instanceof PeerProtectedModeVerifyDTO => $this->onProtectedModeVerify($frame),
            $frame instanceof PeerProtectedModeProgressDTO => $this->onProtectedModeProgress($frame),
            $frame instanceof PeerProtectedModePassDTO => $this->onProtectedModePass($frame),
            $frame instanceof PeerProtectedModeAdmitDTO => $this->onProtectedModeAdmit($frame),
            $frame instanceof PeerProtectedModeCircleDTO => $this->onProtectedModeCircle($frame),
            $frame instanceof PeerProtectedModeRefreezeDTO => $this->onProtectedModeRefreeze($frame),
            $frame instanceof PeerPingDTO => $this->onPing($frame),
            $frame instanceof PeerPongDTO => $this->onPong(),
            $frame instanceof PeerClockProbeDTO => $this->onClockProbe($frame),
            $frame instanceof PeerClockReplyDTO => $this->onClockReply($frame),
            default => throw new PeerTransportException('Unexpected peer frame type: ' . $frame->getType()),
        };
    }

    /**
     * Accepting side: certifies a candidate, decides whether it becomes the working link
     * ({@see PeerServer::shouldKeepCandidate()}), and answers with a welcome carrying that verdict. A kept
     * candidate is activated behind its welcome; a refused one is closed once the welcome is written.
     *
     * @param PeerHelloDTO $hello Incoming hello frame
     * @throws PeerTransportException When a hello arrives on the dialing side, the version is incompatible,
     *                                the node id is not the name the peer's certificate carries, or the
     *                                peer's markers differ from this node's
     * @throws RandomException When peer activation cannot obtain entropy
     * @throws HilosException When activation or liveness scheduling fails
     */
    private function onHello(PeerHelloDTO $hello): void
    {
        if ($this->dialer || $this->candidateIdentity !== null || $this->remoteIdentity !== null) {
            throw new PeerTransportException('Unexpected peer hello');
        }

        $this->requireCompatible($hello);
        $this->requireCertifiedAs($hello->nodeId);
        $this->requireSameMarkers($hello);

        $remote = NodeIdentity::of($hello->nodeId, $hello->name, $hello->role, $hello->capabilities, $hello->address);
        try {
            $this->server->registerCandidate($this, $remote);
        } catch (PeerTransportException) {
            // A losing dial still learns which certified seed it reached.
            $fresh = $this->server->planAcceptedSession($hello->nodeId, $hello->start, null);
            $this->sendWelcome(new PeerHandshakeSession($fresh->id, 0), keepNew: false);
            $this->stopReading();
            $this->closeOnceWritten();
            return;
        }
        $this->candidateIdentity = $remote;
        $this->remoteStart = $hello->start;
        $this->remoteKnownTerm = $hello->knownTerm;
        $this->sessionPlan = $this->server->planAcceptedSession($hello->nodeId, $hello->start, $hello->session);
        $offer = $this->sessionPlan->resume
            ? $this->server->sessionClaimFor($hello->nodeId)
            : new PeerHandshakeSession($this->sessionPlan->id, 0);
        $keepNew = $this->server->shouldKeepCandidate($this, $remote->nodeId);
        // The welcome must precede application frames queued by activation on this socket.
        $this->sendWelcome($offer, $keepNew);
        if ($keepNew) {
            $this->server->activateCandidate($this, $remote);
        } else {
            $this->discardAsDuplicate();
        }
    }

    /**
     * @param PeerHandshakeSession $offer Session id and this node's accepted prefix
     * @param bool $keepNew Whether this node keeps the link as the working one
     */
    private function sendWelcome(PeerHandshakeSession $offer, bool $keepNew): void
    {
        $entry = $this->server->localHandshakeEntry();
        $this->sendFrame(new PeerWelcomeDTO(
            protocolVersion: PeerProtocol::VERSION,
            nodeId: $entry->nodeId,
            name: $entry->name,
            role: $entry->role,
            capabilities: $entry->capabilities,
            markers: $this->server->localMarkers()->values,
            start: $this->server->localStart(),
            keepNew: $keepNew,
            address: $entry->address,
            knownTerm: $this->server->localKnownTerm(),
            session: $offer,
        ));
    }

    /**
     * Dialing side: certifies the welcome and names the seed, then follows the accepting node's verdict. A
     * refusal closes the link. A kept link is activated unless the rule does not hold on this node's own state
     * ({@see PeerServer::candidateGivesWay()}): it then gives way ({@see self::giveWay()}).
     *
     * @param PeerWelcomeDTO $welcome Incoming welcome frame
     * @throws PeerTransportException When a welcome arrives on the accepting side, the version is incompatible,
     *                                the node id is not the name the peer's certificate carries, the peer's markers
     *                                differ from this node's, or the session offer is invalid
     * @throws RandomException When peer activation cannot obtain entropy
     * @throws HilosException When activation or liveness scheduling fails
     */
    private function onWelcome(PeerWelcomeDTO $welcome): void
    {
        if (!$this->dialer || $this->welcomed || $this->remoteIdentity !== null) {
            throw new PeerTransportException('Unexpected peer welcome');
        }

        $this->requireCompatible($welcome);
        $this->requireCertifiedAs($welcome->nodeId);
        $this->requireSameMarkers($welcome);
        $this->welcomed = true;

        $remote = NodeIdentity::of($welcome->nodeId, $welcome->name, $welcome->role, $welcome->capabilities, $welcome->address);
        $this->server->stampDialRemote($this, $remote->nodeId);
        if (!$welcome->keepNew) {
            $this->discardAsDuplicate();
            return;
        }
        $this->sessionPlan = $this->server->planDialedSession($remote->nodeId, $welcome->start, $welcome->session, $this->claimedSession);
        $this->remoteStart = $welcome->start;
        $this->remoteKnownTerm = $welcome->knownTerm;
        if ($this->server->candidateGivesWay($this, $remote->nodeId)) {
            $this->giveWay();
            return;
        }
        $this->server->registerCandidate($this, $remote);
        $this->candidateIdentity = $remote;
        $this->server->activateCandidate($this, $remote);
    }

    /**
     * Gives way on a dialed link the accepting node kept, because the rule does not hold on this node's own state
     * ({@see PeerServer::candidateGivesWay()}): this node works over a link the peer dialed to the same start, or one
     * such link waits, or a link of this node's own waits for its activation. This side parses nothing more on the
     * link, not even the frames already in its buffer. When the link that stands is the peer's, the accepting node
     * closes this one once it switches to it; otherwise this side closes it on its own silence deadline. Its close
     * is not a departure: it never became the working link.
     *
     * @throws EventLoopException When the silence deadline cannot be armed
     */
    private function giveWay(): void
    {
        $this->gaveWay = true;
        $this->stopReading();
        $this->armLiveness();
    }

    /**
     * @param PeerTopicSnapshotDTO $frame Incoming version of the peer's topic
     * @throws HilosException When the handshake is incomplete or applying membership fails
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function onTopicSnapshot(PeerTopicSnapshotDTO $frame): void
    {
        $this->requireHandshaked(PeerTopicSnapshotDTO::MESSAGE_TYPE);
        $this->server->onTopicSnapshotReceived($this, $frame);
    }

    /**
     * @param PeerTopicChangeDTO $frame Incoming version of the peer's topic
     * @throws HilosException When the handshake is incomplete or applying membership fails
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function onTopicChange(PeerTopicChangeDTO $frame): void
    {
        $this->requireHandshaked(PeerTopicChangeDTO::MESSAGE_TYPE);
        $this->server->onTopicChangeReceived($this, $frame);
    }

    /**
     * Hands a received request-vote to the server for the coordinator to answer.
     *
     * @param PeerRequestVoteDTO $frame Incoming request-vote frame
     * @throws PeerTransportException When the frame arrives before the handshake
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws ClusterException When the local leadership claim cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function onRequestVote(PeerRequestVoteDTO $frame): void
    {
        $this->requireHandshaked('request vote');
        $this->server->onRequestVote($frame);
    }

    /**
     * Hands a received vote-reply to the server for the coordinator to count.
     *
     * @param PeerVoteReplyDTO $frame Incoming vote-reply frame
     * @throws PeerTransportException When the frame arrives before the handshake
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function onVoteReply(PeerVoteReplyDTO $frame): void
    {
        $this->requireHandshaked('vote reply');
        $this->server->onVoteReply($frame);
    }

    /**
     * Hands a received heartbeat to the server for the coordinator to accept.
     *
     * @param PeerHeartbeatDTO $frame Incoming heartbeat frame
     * @throws PeerTransportException When the frame arrives before the handshake
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws ClusterException When the local leadership claim cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     */
    private function onHeartbeat(PeerHeartbeatDTO $frame): void
    {
        $this->requireHandshaked('heartbeat');
        $this->server->onHeartbeat($frame, $this->nodeSession);
    }

    /**
     * Hands a received place-agent request to the server so this node launches it.
     *
     * @param PeerPlaceAgentDTO $frame Incoming place-agent frame
     * @param PeerRequestWire $request Validated sender coordinates
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onPlaceAgent(PeerPlaceAgentDTO $frame, PeerRequestWire $request): void
    {
        $this->requireHandshaked('place agent');
        $this->server->receiveRequest(
            $this->nodeSession, $request,
            fn (PeerRequestReply $reply) => $this->server->onPlaceAgentReceived($this, $frame, $reply),
        );
    }

    /**
     * Hands a received stop-agent request to the server so this node stops it.
     *
     * @param PeerStopAgentDTO $frame Incoming stop-agent frame
     * @param ?PeerRequestWire $request Validated sender coordinates, absent in a query prefix
     * @throws PeerTransportException When the frame arrives before the handshake
     * @throws InvalidFormatException When a prefixed stop has an invalid completion address
     * @throws EventLoopException When the executor cannot arm a prefixed stop's deadline
     */
    private function onStopAgent(PeerStopAgentDTO $frame, ?PeerRequestWire $request): void
    {
        $this->requireHandshaked('stop agent');
        if ($request === null) {
            $this->server->onStopAgentReceived($this, $frame, null);
            return;
        }
        $this->server->receiveRequest(
            $this->nodeSession, $request,
            fn (PeerRequestReply $reply) => $this->server->onStopAgentReceived($this, $frame, $reply),
        );
    }

    /**
     * Hands a received agent-status reply to the server for the leader to track.
     *
     * @param PeerAgentStatusDTO $frame Incoming agent-status frame
     * @throws PeerTransportException When the frame arrives before the handshake
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    private function onAgentStatus(PeerAgentStatusDTO $frame): void
    {
        $this->requireHandshaked('agent status');
        $this->server->onAgentStatusReceived($this, $frame);
    }

    /**
     * Hands a received placement query to the server so this node reports what it hosts.
     *
     * @param PeerPlacementQueryDTO $frame Incoming placement-query frame
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onPlacementQuery(PeerPlacementQueryDTO $frame): void
    {
        $this->requireHandshaked('placement query');
        $this->server->onPlacementQueryReceived($this, $frame);
    }

    /**
     * Hands a received placement request to the server so the leader places the wanted agent.
     *
     * @param PeerPlacementRequestDTO $frame Incoming placement-request frame
     * @param PeerRequestWire $request Validated sender coordinates
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onPlacementRequest(PeerPlacementRequestDTO $frame, PeerRequestWire $request): void
    {
        $this->requireHandshaked('placement request');
        $this->server->receiveRequest(
            $this->nodeSession, $request,
            fn (PeerRequestReply $reply) => $this->server->onPlacementRequestReceived($this, $frame, $reply),
        );
    }

    /**
     * @param PeerAgentRestartDTO $frame Incoming restart request
     * @param PeerRequestWire $request Validated sender coordinates
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onAgentRestart(PeerAgentRestartDTO $frame, PeerRequestWire $request): void
    {
        $this->requireHandshaked('agent restart');
        $this->server->receiveRequest(
            $this->nodeSession, $request,
            fn (PeerRequestReply $reply) => $this->server->onAgentRestartReceived($this, $frame, $reply),
        );
    }

    /**
     * Hands a received placement report to the server for the leader to rebuild its view.
     *
     * @param PeerPlacementReportDTO $frame Incoming placement-report frame
     * @throws PeerTransportException When the frame arrives before the handshake
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the restart reply cannot read the runtime roster
     */
    private function onPlacementReport(PeerPlacementReportDTO $frame): void
    {
        $this->requireHandshaked('placement report');
        $this->server->onPlacementReportReceived($this, $frame);
    }

    /**
     * Hands a received cross-node signal to the server for local delivery.
     *
     * @param PeerSignalDTO $frame Incoming signal-forward frame
     * @param ?PeerRequestWire $request Coordinates of a confirmed agent signal on this session
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onSignal(PeerSignalDTO $frame, ?PeerRequestWire $request): void
    {
        $this->requireHandshaked('signal');
        if ($request !== null && $frame->uploadReservation === null && PeerRequestWire::confirmsSignal($frame->signal)) {
            $this->server->receiveRequest(
                $this->nodeSession, $request,
                fn (PeerRequestReply $reply) => $this->server->onSignalReceived($this, $frame, $reply), signal: true,
            );
            return;
        }
        $this->server->onSignalReceived($this, $frame);
    }

    /**
     * @param PeerDTO $frame Upload control frame on its original established link
     * @throws PeerTransportException When control arrives before identity establishment or is malformed
     * @throws HilosException When the owning master cannot reconcile its ledger
     */
    private function onUploadControl(PeerDTO $frame): void
    {
        $this->requireHandshaked('upload control');
        $this->server->onUploadControlReceived($this, $frame);
    }

    /**
     * Hands a part or an answer of the ordinary RT stream to the stream of this link's session: the
     * stream reads what either of the session's links brings as one row, and a repeat of what the old
     * link already brought is answered as a repeat.
     *
     * @param PeerRtSyncStreamDTO $frame Incoming RT stream frame
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onRtSyncStream(PeerRtSyncStreamDTO $frame): void
    {
        $this->requireHandshaked('RT sync');
        $this->nodeSession?->rtSyncStream()->receive($frame->frame);
    }

    /**
     * The ordinary RT stream this link carries: the stream of its session
     * ({@see PeerNodeSession::rtSyncStream()}), shared with every other link of that session and going on
     * past this one.
     *
     * @return ?RtSyncStreamChannel Stream of this link's session, or null before the link joined one
     */
    public function rtSyncStream(): ?RtSyncStreamChannel
    {
        return $this->nodeSession?->rtSyncStream();
    }

    /**
     * Hands a received DB replica to the server for the rows this node holds to be updated.
     *
     * @param PeerDbSyncDTO $frame Incoming DB sync frame
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onDbSync(PeerDbSyncDTO $frame): void
    {
        $this->requireHandshaked('DB sync');
        $this->server->onDbSyncReceived($this, $frame);
    }

    /**
     * Hands a received request for a collection to the server so this node answers with what it holds.
     *
     * @param PeerRtSnapshotQueryDTO $frame Incoming RT-snapshot-query frame
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onRtSnapshotQuery(PeerRtSnapshotQueryDTO $frame): void
    {
        $this->requireHandshaked('RT snapshot query');
        $this->server->onRtSnapshotQueryReceived($this, $frame);
    }

    /**
     * Hands a received request for one more snapshot of a collection to the server, so this node
     * cuts its areas of the collection into this link's stream.
     *
     * @param PeerRtSnapshotRequestDTO $frame Incoming RT-snapshot-request frame
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onRtSnapshotRequest(PeerRtSnapshotRequestDTO $frame): void
    {
        $this->requireHandshaked('RT snapshot request');
        $this->server->onRtSnapshotRequestReceived($this, $frame);
    }

    /**
     * Hands a received offer of replica rows to the server for this node's copy to be topped up.
     *
     * @param PeerRtReplicaOfferDTO $frame Incoming RT-replica-offer frame
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onRtReplicaOffer(PeerRtReplicaOfferDTO $frame): void
    {
        $this->requireHandshaked('RT replica offer');
        $this->server->onRtReplicaOfferReceived($this, $frame);
    }

    /**
     * Hands a received answer to this node's announcement of what it reads to the server.
     *
     * @param PeerSourceInterestAnsweredDTO $frame Incoming answer to an interest frame
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onSourceInterestAnswered(PeerSourceInterestAnsweredDTO $frame): void
    {
        $this->requireHandshaked('source interest answer');
        $this->server->onSourceInterestAnsweredReceived($this, $frame);
    }

    /**
     * Hands a received placement view to the server for this node to answer lookups from.
     *
     * @param PeerPlacementViewDTO $frame Incoming placement-view frame
     * @throws PeerTransportException When the frame arrives before the handshake
     * @throws EnvException When placement source confirmation cannot read cluster mode
     */
    private function onPlacementView(PeerPlacementViewDTO $frame): void
    {
        $this->requireHandshaked('placement view');
        $this->server->onPlacementViewReceived($this, $frame);
    }

    /**
     * Resolves a request of the session that received the outcome.
     *
     * @param PeerRequestOutcomeDTO $frame Recipient outcome
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onRequestOutcome(PeerRequestOutcomeDTO $frame): void
    {
        $this->requireHandshaked('request outcome');
        $this->server->receiveRequestOutcome($this->nodeSession, $frame);
    }

    /**
     * Hands a received client signal to the server for the browser on this node.
     *
     * @param PeerClientSignalDTO $frame Incoming client signal-forward frame
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onClientSignal(PeerClientSignalDTO $frame): void
    {
        $this->requireHandshaked('client signal');
        $this->server->onClientSignalReceived($this, $frame);
    }

    /**
     * Hands a received HTTP reply to the server for the connection this node parked.
     *
     * @param PeerHttpReplyDTO $frame Incoming HTTP reply-forward frame
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onHttpReply(PeerHttpReplyDTO $frame): void
    {
        $this->requireHandshaked('HTTP reply');
        $this->server->onHttpReplyReceived($this, $frame);
    }

    /**
     * Hands a received command reply to the server for the connection this node parked.
     *
     * @param PeerCommandReplyDTO $frame Incoming command reply-forward frame
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onCommandReply(PeerCommandReplyDTO $frame): void
    {
        $this->requireHandshaked('command reply');
        $this->server->onCommandReplyReceived($this, $frame);
    }

    /**
     * Hands a received fan-out job to the server for this node's own browsers.
     *
     * @param PeerClientFanoutDTO $frame Incoming client fan-out frame
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onClientFanout(PeerClientFanoutDTO $frame): void
    {
        $this->requireHandshaked('client fanout');
        $this->server->onClientFanoutReceived($this, $frame);
    }

    /**
     * Hands a rotated session's sibling-drop request to the local server.
     *
     * @param PeerConnectionDropDTO $frame Incoming connection-drop frame
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onConnectionDrop(PeerConnectionDropDTO $frame): void
    {
        $this->requireHandshaked('connection drop');
        $this->server->onConnectionDropReceived($this, $frame);
    }

    /**
     * Hands a cross-node page access re-decision to this node's server.
     *
     * @param PeerPageAccessReassessDTO $frame Incoming re-decision frame
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onPageAccessReassess(PeerPageAccessReassessDTO $frame): void
    {
        $this->requireHandshaked('page access re-decision');
        $this->server->onPageAccessReassessReceived($this, $frame);
    }

    /**
     * Hands a cross-node group leave-all to this node's server (HIL-1284).
     *
     * @param PeerGroupLeaveAllDTO $frame Incoming leave-all frame
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onGroupLeaveAll(PeerGroupLeaveAllDTO $frame): void
    {
        $this->requireHandshaked('group leave-all');
        $this->server->onGroupLeaveAllReceived($this, $frame);
    }

    /**
     * Hands a received protected-mode enable request to the server for the leader to act on.
     *
     * @param PeerProtectedModeEnableDTO $frame Incoming protected-mode enable frame
     * @throws PeerTransportException When the frame arrives before the handshake
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function onProtectedModeEnable(PeerProtectedModeEnableDTO $frame): void
    {
        $this->requireHandshaked('protected-mode enable');
        $this->server->onProtectedModeEnableReceived($this, $frame);
    }

    /**
     * Hands a received protected-mode ready confirmation to the server for the initiator to act on.
     *
     * @param PeerProtectedModeReadyDTO $frame Incoming protected-mode ready frame
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onProtectedModeReady(PeerProtectedModeReadyDTO $frame): void
    {
        $this->requireHandshaked('protected-mode ready');
        $this->server->onProtectedModeReadyReceived($this, $frame);
    }

    /**
     * Hands a received protected-mode refused notice to the server for the initiator to act on.
     *
     * @param PeerProtectedModeRefusedDTO $frame Incoming protected-mode refused frame
     * @throws PeerTransportException When the frame arrives before the handshake
     * @throws EnvException When current leadership cannot be read
     */
    private function onProtectedModeRefused(PeerProtectedModeRefusedDTO $frame): void
    {
        $this->requireHandshaked('protected-mode refused');
        $this->server->onProtectedModeRefusedReceived($this, $frame);
    }

    /**
     * Hands a received protected-mode disable request to the server for the leader to act on.
     *
     * @param PeerProtectedModeDisableDTO $frame Incoming protected-mode disable frame
     * @throws PeerTransportException When the frame arrives before the handshake
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     */
    private function onProtectedModeDisable(PeerProtectedModeDisableDTO $frame): void
    {
        $this->requireHandshaked('protected-mode disable');
        $this->server->onProtectedModeDisableReceived($this, $frame);
    }

    /**
     * @param PeerProtectedModeNodeReportDTO $frame Diagnostic snapshot with identity supplied by this link
     * @throws PeerTransportException When the frame precedes the authenticated handshake
     * @throws EnvException When the local consensus configuration is invalid
     */
    private function onProtectedModeNodeReport(PeerProtectedModeNodeReportDTO $frame): void
    {
        $this->requireHandshaked('protected-mode node report');
        $this->server->onProtectedModeNodeReportReceived($this, $frame);
    }

    /**
     * Hands a received database re-hydrate announcement to the server for this node to re-read.
     *
     * @param PeerDbReHydrateDTO $frame Incoming database re-hydrate frame
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onDbReHydrate(PeerDbReHydrateDTO $frame): void
    {
        $this->requireHandshaked('db re-hydrate');
        $this->server->onDbReHydrateReceived($this, $frame);
    }

    /**
     * Hands a received database re-hydrated report to the server for the initiator to track.
     *
     * @param PeerDbReHydratedDTO $frame Incoming database re-hydrated frame
     * @throws PeerTransportException When the frame arrives before the handshake
     */
    private function onDbReHydrated(PeerDbReHydratedDTO $frame): void
    {
        $this->requireHandshaked('db re-hydrated');
        $this->server->onDbReHydratedReceived($this, $frame);
    }

    /**
     * Hands a received protected-mode verify frame to the server for this node to act on.
     *
     * @param PeerProtectedModeVerifyDTO $frame Incoming protected-mode verify frame
     * @throws PeerTransportException When the frame arrives before the handshake
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function onProtectedModeVerify(PeerProtectedModeVerifyDTO $frame): void
    {
        $this->requireHandshaked('protected-mode verify');
        $this->server->onProtectedModeVerifyReceived($this, $frame);
    }

    /**
     * Hands a received protected-mode progress frame to the server for the leader to stamp.
     *
     * @param PeerProtectedModeProgressDTO $frame Incoming protected-mode progress frame
     * @throws PeerTransportException When the frame arrives before the handshake
     * @throws EnvException When current leadership cannot be read
     */
    private function onProtectedModeProgress(PeerProtectedModeProgressDTO $frame): void
    {
        $this->requireHandshaked('protected-mode progress');
        $this->server->onProtectedModeProgressReceived($this, $frame);
    }

    /**
     * Hands a received protected-mode pass frame to the server for this node to record.
     *
     * @param PeerProtectedModePassDTO $frame Incoming protected-mode pass frame
     * @throws PeerTransportException When the frame arrives before the handshake
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function onProtectedModePass(PeerProtectedModePassDTO $frame): void
    {
        $this->requireHandshaked('protected-mode pass');
        $this->server->onProtectedModePassReceived($this, $frame);
    }

    /**
     * @param PeerProtectedModeAdmitDTO $frame Incoming verifier admission
     * @throws PeerTransportException When the frame arrives before the handshake
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function onProtectedModeAdmit(PeerProtectedModeAdmitDTO $frame): void
    {
        $this->requireHandshaked('protected-mode admit');
        $this->server->onProtectedModeAdmitReceived($this, $frame);
    }

    /**
     * Hands a received protected-mode circle frame to the server for this node to record.
     *
     * @param PeerProtectedModeCircleDTO $frame Incoming protected-mode circle frame
     * @throws PeerTransportException When the frame arrives before the handshake
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function onProtectedModeCircle(PeerProtectedModeCircleDTO $frame): void
    {
        $this->requireHandshaked('protected-mode circle');
        $this->server->onProtectedModeCircleReceived($this, $frame);
    }

    /**
     * Hands a received protected-mode refreeze frame to the server for this node to act on.
     *
     * @param PeerProtectedModeRefreezeDTO $frame Incoming protected-mode refreeze frame
     * @throws PeerTransportException When the frame arrives before the handshake
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     */
    private function onProtectedModeRefreeze(PeerProtectedModeRefreezeDTO $frame): void
    {
        $this->requireHandshaked('protected-mode refreeze');
        $this->server->onProtectedModeRefreezeReceived($this, $frame);
    }

    /**
     * Answers a keepalive ping with a pong echoing its nonce.
     *
     * Liveness frames carry no membership meaning and may arrive at any point in a link's
     * life, so — unlike the gossip frames — they are not gated on the handshake: replying
     * keeps a transient race from tearing the link down. The refresh of the last-heard clock
     * already happened when the bytes were read.
     *
     * @param PeerPingDTO $frame Incoming ping frame
     */
    private function onPing(PeerPingDTO $frame): void
    {
        $this->sendFrame(new PeerPongDTO($frame->nonce));
    }

    /**
     * @param PeerClockProbeDTO $frame Incoming clock probe
     * @throws PeerTransportException When the probe arrives before the handshake
     */
    private function onClockProbe(PeerClockProbeDTO $frame): void
    {
        $this->requireHandshaked('clock probe');
        $this->server->onClockProbeReceived($this, $frame);
    }

    /**
     * @param PeerClockReplyDTO $frame Incoming clock reply
     * @throws PeerTransportException When the reply arrives before the handshake
     */
    private function onClockReply(PeerClockReplyDTO $frame): void
    {
        $this->requireHandshaked('clock reply');
        $this->server->onClockReplyReceived($this, $frame);
    }

    /**
     * Accepts a keepalive pong; its newly received application bytes already renewed liveness.
     *
     * A buffered parser continuation does not renew the clock again. Like {@see onPing()},
     * this handler is not gated on the handshake.
     */
    private function onPong(): void
    {
    }

    /**
     * Rejects a handshake frame whose protocol version is incompatible.
     *
     * @param PeerHandshakeDTO $frame Handshake frame to check
     * @throws PeerTransportException When the protocol version does not match
     */
    private function requireCompatible(PeerHandshakeDTO $frame): void
    {
        if (!PeerProtocol::isCompatible($frame->protocolVersion)) {
            throw new PeerTransportException(
                "Incompatible peer protocol version {$frame->protocolVersion}, expected " . PeerProtocol::VERSION,
            );
        }
    }

    /**
     * Rejects a handshake frame whose node id is not the name the peer's certificate carries.
     *
     * The transport has checked the certificate's chain; this checks that the certificate is the
     * introduced node's own. A transport that vouches for nobody fails it too - the peer channel
     * has no plain mode.
     *
     * @param string $nodeId Node id the handshake frame introduces
     * @throws PeerTransportException When the transport vouches for no name, or for another one
     */
    private function requireCertifiedAs(string $nodeId): void
    {
        $certificateName = $this->transport->verifiedPeerName();
        if ($certificateName === null) {
            throw new PeerTransportException(
                "Peer handshake names node '{$nodeId}' but the connection vouches for no certificate name",
            );
        }

        if ($certificateName !== $nodeId) {
            throw new PeerTransportException(
                "Peer handshake names node '{$nodeId}' but its certificate names '{$certificateName}'",
            );
        }
    }

    /**
     * Rejects a handshake frame whose markers differ from this node's.
     *
     * Judged after the certificate name, so the refusal names a node the transport vouched for.
     * The rule and the words of the refusal are {@see PeerMarkers::refusalFor()}'s.
     *
     * @param PeerHandshakeDTO $frame Handshake frame to check
     * @throws PeerTransportException When a kind either side names is missing on the other or carries another value
     */
    private function requireSameMarkers(PeerHandshakeDTO $frame): void
    {
        $refusal = $this->server->localMarkers()->refusalFor($frame->nodeId, $frame->markers);
        if ($refusal !== null) {
            throw new PeerTransportException($refusal);
        }
    }

    /**
     * Rejects a gossip frame that arrives before the handshake has completed.
     *
     * @param string $frameKind Frame kind for the error message
     * @throws PeerTransportException When the link has no remote identity yet
     */
    private function requireHandshaked(string $frameKind): void
    {
        if ($this->remoteIdentity === null) {
            throw new PeerTransportException("Received a peer {$frameKind} before the handshake completed");
        }
    }
}
