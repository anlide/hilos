<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Hilos\Cluster\Peer\DTO\PeerVisitClaimDTO;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestWorkingDTO;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Request\PeerPendingRequest;
use Closure;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerClientFanoutDTO;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerClockProbeDTO;
use Hilos\Cluster\Peer\DTO\PeerClockReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHandshakeDTO;
use Hilos\Cluster\Peer\DTO\PeerHandshakeLimits;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerHelloDTO;
use Hilos\Cluster\Peer\DTO\PeerHttpReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerPongDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Cluster\Peer\DTO\PeerDbReHydratedDTO;
use Hilos\Cluster\Peer\DTO\PeerDbReHydrateDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestVoteDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeConfirmDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeDecisionDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotRequestDTO;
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
use Hilos\Cluster\Peer\DTO\PeerTopicResyncDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerHandshakeSession;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Cluster\Peer\Session\PeerAfterHoldFrame;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\MembershipChange;
use Hilos\Cluster\Peer\Topic\MembershipPicture;
use Hilos\Cluster\Peer\Topic\MembershipVoting;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionBinding;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionPlan;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Session\PeerUploadStream;
use Generator;
use Hilos\Cluster\Peer\Topic\FreezeJsonReader;
use Hilos\Cluster\Peer\Topic\FreezeJsonReaderContainer;
use Hilos\Cluster\Peer\Topic\FreezeJsonScan;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Cluster\Peer\Topic\FreezeWireShape;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PeerPlacementTopicSession;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsChange;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsPicture;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Socket\JsonFrameCursor;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\Exception\SocketTlsHandshakeException;
use Hilos\Socket\SocketException;
use Hilos\Socket\Transport\SocketTransportInterface;
use Hilos\Socket\Transport\SocketWriteRetention;
use Hilos\Socket\Transport\TlsSocketTransport;
use Hilos\Utils\Logger;
use Random\RandomException;
use SplMinHeap;
use SplQueue;
use Throwable;
use WeakReference;

/**
 * One framed connection to a remote cluster node, either dialed or accepted.
 *
 * The dialing side opens the connection and sends {@see PeerHelloDTO} first; the
 * accepting side answers with {@see PeerWelcomeDTO}. A kept resume still needs a confirmation and
 * decision on this link. The dialing side checks the offer against its own state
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
    /** Maximum FIFO steps shared by frame handoffs, staged lines and skips in one writer portion. */
    private const int SESSION_FRAMES_PER_WRITE = 64;

    private const string VOTING_ORDER_KEY = 'membership:voting';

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

    /** Voting fact named by this link's accepted handshake candidate. */
    private ?MembershipVoting $remoteVoting = null;

    private bool $helloPending = false;
    private bool $helloStarted = false;

    /** First incoming hello awaiting the transport read's terminal check. */
    private ?PeerHelloDTO $helloToAccept = null;
    /** Exact generation for which the resume hello supplied an input observation. */
    private ?PeerNodeSession $heardHelloFor = null;

    /** The claim actually sent in hello, including on a previously unknown seed dial. */
    private ?PeerHandshakeSession $claimedSession = null;
    /** Handshake agreement awaiting activation. */
    private ?PeerSessionPlan $sessionPlan = null;
    /** Acceptor's old writer while the positive resume decision is in flight. */
    private ?self $resumeFallback = null;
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

    /** @var PeerHandshakeLimits Effective local transport ceilings advertised on this link */
    private readonly PeerHandshakeLimits $handshakeLimits;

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

    /** @var array<int, SplQueue<PeerOutboundSegment>> Link-local control behind exact numbered predecessors */
    private array $unconfirmedFences = [];
    /** @var SplMinHeap<int> Numbered boundaries in wire order, independent of when each group became blocked */
    private SplMinHeap $unconfirmedBoundaries;
    /** @var array<string, array{int, int}> Last linked segment and its boundary for each group */
    private array $unconfirmedTails = [];
    /** @var array<int, array<string, true>> Link-local keys to release with their physical bytes */
    private array $unconfirmedGroups = [];
    private int $materializedControlThrough = 0;
    /** @var ?SplQueue<PeerOutboundSegment> Queue holding the tail of a partially materialized frame */
    private ?SplQueue $continuation = null;
    /** Numbered ranges and mixed turns whose handoffs must precede any later eager handoff. */
    private int $deferredRanges = 0;
    /** Upload gets the next contested slot after RT took one. */
    private bool $preferUpload = false;

    private int $ordinaryOutboundBytes = 0;
    private int $pacedTapeBytes = 0;
    /** The tape contains only one freeze frame when set. */
    private bool $freezeTape = false;
    private bool $nodeReportTape = false;
    /** A short marked write retains the original tape until its final byte is acknowledged. */
    private int $tapeOffset = 0;
    /** A paid suffix can wait for its own socket allowance without being copied again. */
    private ?string $tapeSlice = null;
    private ?PeerOutboundSegment $unstartedNodeReport = null;

    private JsonFrameCursor $inputCursor;
    /** One freeze line extracted under the allowance and waiting for envelope decoding. */
    private ?string $freezeLine = null;
    /** @var ?Generator<int, int, mixed, string> A bounded line waiting to extract or join its original ranges */
    private ?Generator $lineExtraction = null;
    /** @var ?Generator<int, FreezeJsonScan|int> Complete framed report with a suspended diagnostic reader */
    private ?Generator $nodeReportRead = null;
    private ?int $nodeReportReadEpoch = null;
    /** @var ?SplQueue<array{string, int, int}> Scanned ranges of the unfinished line in their original transport buffers */
    private ?SplQueue $inputPrefixes = null;
    private int $inputPrefixBytes = 0;
    /** @var SplQueue<string> Read portions parked behind a reader or parser budget */
    private SplQueue $inputChunks;
    private int $queuedInputBytes = 0;
    /** Complete line parked at the session's read gate. */
    private ?string $deferredInputLine = null;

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
     * @throws EnvException When a socket buffer, JSON frame ceiling, or keepalive env value is missing or invalid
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
        $this->maxWriteBufferBytes = Hilos::$env->nodeMemoryCeilings()?->requireCluster()->linkWriteBufferMaxBytes
            ?? Hilos::$env[EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES]->int();
        $this->handshakeLimits = new PeerHandshakeLimits(
            $server->sessionResendWindowBytes(),
            $this->maxWriteBufferBytes,
            $this->jsonFrameMaxBytes(),
        );
        $this->lastHeardAt = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $link = WeakReference::create($this);
        $this->inputCursor = new JsonFrameCursor(
            PeerDTO::TYPE, PeerFreezePartDTO::MESSAGE_TYPE, static fn (int $bytes): ?int => $link->get()?->reserveFreezeScan($bytes),
            PeerProtectedModeNodeReportDTO::MESSAGE_TYPE,
            static fn (int $bytes) => $link->get()?->refundFreezeScan($bytes),
            reserveFromStart: true,
            retainUnmarked: true,
            reserveMarkedOperation: static fn (int $bytes): ?int => $link->get()?->reserveFreezeMarker($bytes),
        );
        $this->inputChunks = new SplQueue();
        $this->outboundSegments = new SplQueue();
        $this->replay = new SplQueue();
        $this->unguaranteed = new SplQueue();
        $this->unconfirmedBoundaries = new SplMinHeap();
        $this->control = new SplQueue();
        $this->uploads = new SplQueue();
    }

    /**
     * @param PeerDTO $frame Frame entering the session
     * @return ?PeerTopicName Topic of a snapshot or change, if this frame carries one
     */
    private static function topicOf(PeerDTO $frame): ?PeerTopicName
    {
        if ($frame instanceof PeerFreezePartDTO) {
            return PeerTopicName::Freeze;
        }

        return $frame instanceof PeerTopicSnapshotDTO || $frame instanceof PeerTopicChangeDTO ? $frame->topic : null;
    }

    /**
     * @param PeerDTO $frame Frame entering the session
     * @return list<string> Agents whose later operations must follow this frame
     */
    private static function agentIdsOf(PeerDTO $frame): array
    {
        if ($frame instanceof PeerVisitClaimDTO) {
            return [$frame->claim->agentId];
        }
        if ($frame instanceof PeerRequestOutcomeDTO) {
            return match (true) {
                $frame->reply !== null => self::agentIdsOf($frame->reply),
                $frame->afterAgent !== null => [$frame->afterAgent],
                default => [],
            };
        }
        $payload = match (true) {
            $frame instanceof PeerTopicSnapshotDTO => $frame->picture,
            $frame instanceof PeerTopicChangeDTO => $frame->change,
            default => null,
        };
        if ($payload instanceof HostedAgentsPicture) {
            return array_values(array_unique(array_merge(
                array_map('strval', array_keys($payload->entriesByOrderKey())),
                array_map('strval', array_keys($payload->failuresByAddress())),
            )));
        }
        if ($payload instanceof HostedAgentsChange) {
            $agentKey = $payload->agentKey();
            return $agentKey === null ? [] : [$agentKey];
        }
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
    public static function orderAgentId(string $agentType, ?string $agentIndex): string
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
     * Requests the opening hello after the dialed link is registered.
     * Queues it immediately when TLS is ready and the session claim can proceed.
     *
     * @throws RandomException When sending the opening frame encounters an entropy refusal
     */
    public function startHandshake(): void
    {
        if (!$this->dialer || $this->helloStarted || $this->shouldClose) {
            return;
        }

        $this->helloPending = true;
        $this->queueHelloWhenReady();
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
        // Keep credit-released ranges intact. The writer visits their local order boundaries
        // during its regular write portions, once the required positions reach the buffer.
        $eager = $this->unconfirmedBoundaries->isEmpty() || $last <= $this->unconfirmedBoundaries->top();
        $size = PeerSessionWire::spanBytes($first, $last, $ack, $payloadBytes);
        if (!$paced && $first < $last && $size > $this->maxWriteBufferBytes && $span !== null) {
            $start = $first;
            $before = 0;
            foreach (PeerSessionWire::oversizedFrames($span, $first, $last - $first + 1, $ack, $this->maxWriteBufferBytes) as $index => $bytes) {
                $seq = $first + $index;
                $wire = PeerSessionWire::spanBytes($seq, $seq, $ack, $bytes);
                $prefix = $span->prefixBytes($index);
                if ($start < $seq) {
                    $size = PeerSessionWire::spanBytes($start, $seq - 1, $ack, $prefix - $before);
                    $this->stageRange($session, $start, $seq - 1, $ack, $size, false, $eager);
                }
                $this->stageRange($session, $seq, $seq, $ack, $wire, true, $eager);
                $start = $seq + 1;
                $before = $prefix + $bytes;
            }
            if ($start > $last) {
                return;
            }
            $first = $start;
            $size = PeerSessionWire::spanBytes($first, $last, $ack, $payloadBytes - $before);
        }
        $this->stageRange($session, $first, $last, $ack, $size, $paced || ($first === $last && $size > $this->maxWriteBufferBytes), $eager);
    }

    /**
     * @param PeerSession $session Owner of the numbered payloads
     * @param int $first First offered position
     * @param int $last Last offered position
     * @param int $ack Reverse receipt captured at admission
     * @param int $size Exact wire bytes of this range
     * @param bool $paced Whether these bytes are covered by pacing
     * @param bool $eager Whether the call may invoke a handoff while staging the range
     * @throws InvalidArgumentException If a retained position cannot form an envelope
     * @throws PeerTransportException If the session produces an invalid receipt
     */
    private function stageRange(PeerSession $session, int $first, int $last, int $ack, int $size, bool $paced, bool $eager = true): void
    {
        $queue = $this->nodeSession === null ? $this->replay : $this->control;
        $frames = $last - $first + 1;
        $fits = $size <= $this->maxWriteBufferBytes - strlen($this->writeBuffer);
        if ($eager && $fits && $this->canHandOff($frames)) {
            while ($this->livenessTimer === null || $session->nextFreezeWireBytes($last, $ack) === null) {
                $frame = $session->takeNext($last, $ack);
                if ($frame === null) {
                    return;
                }
                $line = PeerSessionWire::line($frame);
                $size -= strlen($line) + 1;
                $first = $frame->sequence + 1;
                $this->queueOutbound($line, PeerWriteLane::Control, $paced, $queue, chargeNow: true, sequence: $frame->sequence);
            }
        }

        $range = new PeerSessionRange($last, $ack, $size);
        // An oversized frame can be handed once and copied in parts. A later receipt cannot revoke that handoff.
        if ($eager && $first === $last && $this->canHandOff(1)
            && ($this->livenessTimer === null || $range->nextFreezeWireBytes($session) === null)) {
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
     * @param PeerDTO $frame Frame to send through the selected session
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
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
     * @param ProtectedModeNodeReportWire $report Prepared unnumbered line with the regular diagnostic lane
     * @param Closure(): bool $current Whether the link and local facts still own the unopened line
     */
    public function sendProtectedModeNodeReport(ProtectedModeNodeReportWire $report, Closure $current): void
    {
        $this->queueSegment(new PeerOutboundSegment(
            '', $report->bytes, PeerWriteLane::Unguaranteed, false, nodeReport: $report, reportCurrent: $current,
        ));
    }

    /**
     * Reuses the fan-out's JSON, stamping the selected session's RT prefix before admission.
     *
     * @param PeerDTO $frame Frame the fan-out sends
     * @param string $frameJson The same frame packed, without the newline delimiter
     * @param bool $refused Set on a local refusal known before this call returns
     * @param ?Closure(PeerSession, int): void $positionAssigned Reports the numbered position of the frame
     * @param ?Closure(): bool $mayAdmit Local permission checked before admission
     * @param ?PeerPendingRequest $request Local request awaiting session numbering
     * @return PeerSendAdmission Disposition at return, with a pending or withdrawn turn counted as accepted
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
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
        $held = $this->nodeSession;
        $turn = PeerPackedFrame::pack($this->server, $held, $frame, $frameJson, $request);
        if ($turn === null) {
            return PeerSendAdmission::Refused;
        }
        if ($held === null) {
            $admission = $this->queueLinkLocal($turn, $mayAdmit);
        } elseif ($turn->slot !== null) {
            $admission = self::queueForSession($this->server, $held, $frame, $turn, $mayAdmit, $positionAssigned);
        } elseif (self::isConsensusFrame($frame) && $held->hasPendingBootstrapMembership()) {
            $held->writeBootstrapMembership(fn () => $this->queueLinkLocal($turn, $mayAdmit));
            $admission = PeerSendAdmission::Accepted;
        } else {
            $link = WeakReference::create($this);
            $admission = self::afterHostedPublication($this->server, $held, $frame, $turn, static fn (): PeerSendAdmission =>
                $link->get()?->queueLinkLocal($turn, $mayAdmit) ?? PeerSendAdmission::Refused);
        }
        $refused = $admission === PeerSendAdmission::Refused;
        return $admission;
    }

    /**
     * @internal
     * @param PeerPackedFrame $frame Packed link-local line whose session is served by this writer
     * @param ?Closure(): bool $mayAdmit Checks local permission at admission
     * @return PeerSendAdmission Disposition on this connection
     */
    public function queueLinkLocal(PeerPackedFrame $frame, ?Closure $mayAdmit): PeerSendAdmission
    {
        if ($this->shouldClose || $this->replaced || $this->sessionEnded()) {
            return PeerSendAdmission::Refused;
        }
        if ($mayAdmit !== null && !$mayAdmit()) {
            return $frame->request === null ? PeerSendAdmission::Accepted : PeerSendAdmission::Refused;
        }
        if ($this->shouldClose || $this->replaced || $this->sessionEnded()) {
            return PeerSendAdmission::Refused;
        }

        $session = $this->nodeSession?->link() === $this ? $this->nodeSession->session : null;
        $through = null;
        if ($session !== null && $frame->lane === PeerWriteLane::Unguaranteed) {
            foreach ($frame->groups as $group => $_) {
                $position = $session->pendingOrderPosition($group);
                $previous = $this->unconfirmedTails[$group][1] ?? null;
                if ($position !== 0 || $previous !== null) {
                    $through = max($through ?? 0, $position, $previous ?? 0);
                }
            }
        }
        if ($through !== null) {
            $this->queueOrderedUnconfirmed($through, $frame);
        } else {
            $this->queueOutbound($frame->json, $frame->lane, false);
        }
        if ($frame->slot instanceof PeerFrameReply) {
            $frame->slot->reportOffered();
        }
        return PeerSendAdmission::Accepted;
    }

    /**
     * A link-local line can fence later numbered control without taking a resumable position.
     *
     * @param int $through Last numbered predecessor of any group of this line
     * @param PeerPackedFrame $frame Unconfirmed control sharing a group with pending control
     */
    private function queueOrderedUnconfirmed(int $through, PeerPackedFrame $frame): void
    {
        $bytes = $frame->json . "\n";
        $segment = new PeerOutboundSegment($bytes, strlen($bytes), $frame->lane, false);
        $this->reserveSegment($segment);
        if (!isset($this->unconfirmedFences[$through])) {
            $this->unconfirmedBoundaries->insert($through);
            $this->unconfirmedFences[$through] = new SplQueue();
        }
        $this->unconfirmedFences[$through]->enqueue($segment);
        if ($this->readyUnconfirmedQueue() !== null || $this->ordinaryOutboundBytes > $this->maxWriteBufferBytes) {
            $this->markReady();
        }
        $this->unconfirmedGroups[$segment->endPosition] = $frame->groups;
        foreach ($frame->groups as $group => $_) {
            $this->unconfirmedTails[$group] = [$segment->endPosition, $through];
        }
    }

    /**
     * @param PeerServer $server Server that numbers a frame for a session without a writer
     * @param PeerNodeSession $held Exact recipient
     * @param PeerDTO $frame Payload supplying the topic
     * @param PeerPackedFrame $turn Packed frame with the selected session's RT prefix
     * @param ?Closure(): bool $mayAdmit Local permission checked before numbering
     * @param ?Closure(PeerSession, int): void $positionAssigned Receives the assigned position
     * @return PeerSendAdmission Disposition in the resend window
     * @throws RandomException When numbering or closing a failed writer encounters an entropy refusal
     */
    public static function queueForSession(
        PeerServer $server, PeerNodeSession $held, PeerDTO $frame, PeerPackedFrame $turn, ?Closure $mayAdmit, ?Closure $positionAssigned = null,
    ): PeerSendAdmission {
        if ($turn->slot instanceof PeerFrameReply) {
            $turn->slot->relayingActionTo($held);
        }
        return self::afterHostedPublication(
            $server, $held, $frame, $turn,
            self::needsPublicationScope($frame)
                ? static fn (): PeerSendAdmission => $server->membershipWrite($held, $turn, $positionAssigned, $mayAdmit)
                : static fn (): PeerSendAdmission => $server->admitToSession($held, $turn, $positionAssigned, $mayAdmit),
        );
    }

    /**
     * The local hosted topic can still owe an earlier fact a numbered position.
     * The packed frame keeps the RT mark it took when it was offered.
     *
     * @param PeerServer $server Owner of admission and its failure outcomes
     * @param PeerNodeSession $held Recipient generation
     * @param PeerDTO $frame Frame supplying the affected addresses and placement order
     * @param PeerPackedFrame $turn Payload whose after mark is already stamped
     * @param Closure(): PeerSendAdmission $write Admits the frame when its publication predecessors are positioned
     * @return PeerSendAdmission Immediate disposition or acceptance into the hosted publication order
     * @throws RandomException When the admission callback cannot obtain entropy
     */
    private static function afterHostedPublication(
        PeerServer $server, PeerNodeSession $held, PeerDTO $frame, PeerPackedFrame $turn, Closure $write,
    ): PeerSendAdmission {
        if (self::topicOf($frame) !== null) {
            return $write();
        }
        $keys = self::agentIdsOf($frame);
        $placement = $frame instanceof PeerPlaceAgentDTO || $frame instanceof PeerStopAgentDTO || $frame instanceof PeerAgentRestartDTO;
        if ($keys === [] && !$placement) {
            return $write();
        }

        $hosted = $held->placementTopic(PeerTopicName::HostedAgents);
        $position = $hosted?->requiredPositionFor($keys) ?? [0, 0];
        $admission = null;
        $returned = false;
        $unwritten = null;
        if ($turn->slot instanceof PeerFrameReply) {
            $reply = $turn->slot;
            $nodeId = $held->nodeId;
            $unwritten = static function () use ($server, $reply, $nodeId): void {
                if (!$server->peerOwnersRetired) {
                    $reply->reportUnwritten($nodeId, null);
                }
            };
        }
        $actionRefusal = $frame instanceof PeerSignalDTO && $frame->actionRefusalAllowed && $turn->request === null ? $unwritten : null;
        $windowCurrent = $frame instanceof PeerSignalDTO ? $frame->windowAdmissionCurrent : null;
        $afterWindowInput = null;
        if ($windowCurrent !== null) {
            $return = $frame->windowSubscribeReturn;
            $report = $return === null ? $unwritten : static function () use ($return, $unwritten): void {
                if ($return->ownsWindowSubscribeReturn()) {
                    $unwritten?->__invoke();
                }
            };
            $id = $held->holdWindowSubscribe(strlen($turn->json) + strlen("\n"),
                static fn (): PeerSendAdmission => $windowCurrent() ? $write() : PeerSendAdmission::Refused, $report,
            );
            if ($id === null) {
                return PeerSendAdmission::Refused;
            }
            $session = WeakReference::create($held);
            $return?->watchWindowSubscribe(static fn () => $session->get()?->withdrawWindowSubscribe($id));
            $unwritten = $actionRefusal = static function () use ($held, $id): void {
                $original = $held->takeWindowSubscribe($id);
                ($original[2] ?? null)?->__invoke();
            };
            $admit = static function () use ($held, $id, &$admission, &$returned): void {
                $original = $held->takeWindowSubscribe($id);
                if ($original !== null) {
                    $admission = $original[1]();
                    if ($returned && $admission === PeerSendAdmission::Refused) {
                        $original[2]?->__invoke();
                    }
                }
            };
            $afterWindowInput = $server->pendingFreezeWindowInputVisit($held);
        } else {
            $admit = static function () use ($server, $held, $turn, $write, $unwritten, $actionRefusal, &$admission, &$returned): void {
                $admission = $write();
                if ($returned && $admission === PeerSendAdmission::Refused) {
                    if ($turn->request !== null) {
                        $server->refuseRequestAdmission($held, $turn->request);
                    }
                    if ($actionRefusal !== null) {
                        $server->discardPeerData(static function () use ($actionRefusal): bool {
                            $actionRefusal();
                            return false;
                        });
                    } else {
                        $unwritten?->__invoke();
                    }
                }
            };
        }
        $held->writeAfterFreezePublication(
            static function () use ($hosted, $keys, $position, $admit, $placement, $unwritten): void {
                if ($hosted === null) {
                    $admit();
                    return;
                }
                $hosted->writeAfterPublication($keys, $position, $admit, $placement, $unwritten);
            },
            $placement || $turn->groups !== [] ? $keys : [],
            $placement,
            $actionRefusal,
            $afterWindowInput,
        );
        $returned = true;
        return $admission ?? PeerSendAdmission::Accepted;
    }

    /**
     * @param PeerDTO $frame Frame that may be a scoped topic publication
     * @return bool Whether a session close must report through the publishing owner
     */
    private static function needsPublicationScope(PeerDTO $frame): bool
    {
        $topic = self::topicOf($frame);
        return $topic === PeerTopicName::Membership || $topic === PeerTopicName::Freeze;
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
     * A pending hello can advance TLS even when there are no staged bytes.
     *
     * @throws InvalidArgumentException Never: freeze byte counts are nonnegative
     * @throws SocketException When transport writing fails
     * @throws SocketTlsHandshakeException When TLS refuses the handshake
     * @throws HilosException When a transport callback cannot complete
     * @throws ClusterException With the original RandomException when peer writing cannot obtain entropy
     */
    public function write(): void
    {
        if ($this->writing || $this->replaced || $this->sessionEnded()) {
            return;
        }
        $this->writing = true;
        try {
            if ($this->helloPending && $this->transport->needsHandshake()) {
                // While TLS is pending, the base read only advances the handshake.
                parent::read();
            }
            $this->queueHelloWhenReady();
            $this->writePortion();
        } catch (RandomException $failure) {
            throw new ClusterException('Could not obtain entropy while writing to the peer link', previous: $failure);
        } finally {
            $this->writing = false;
            $this->writeSteps = self::SESSION_FRAMES_PER_WRITE;
            $this->chargedSegments = [];
        }
    }

    /**
     * @throws InvalidArgumentException Never: freeze byte counts are nonnegative
     * @throws SocketException When transport writing fails
     * @throws HilosException When a transport callback cannot complete
     * @throws RandomException When resuming an outbound publication cannot obtain entropy
     */
    private function writePortion(): void
    {
        $topicSpaceBefore = $this->hasPlacementTopicWriteSpace();
        $revokedBytes = $this->fillOutboundBuffer();
        $beforeBytes = $this->pendingTransportBytes();
        if (($this->freezeTape || $this->nodeReportTape) && !$this->reserveTapeOffer($beforeBytes)) {
            if ($revokedBytes > 0) {
                $this->notifyTopicWriteProgress(true);
            }
            $this->markReady();
            return;
        }
        $unstarted = $this->unstartedNodeReport;
        if ($unstarted !== null && !($unstarted->reportCurrent)()) {
            $this->recordOutboundRemoval($beforeBytes);
            $this->writeBuffer = '';
            if ($this->continuation?->bottom() === $unstarted) {
                $this->continuation->dequeue();
                $this->continuation = null;
                $this->ordinaryOutboundBytes -= $unstarted->remainingBytes;
                $this->retireBytes($unstarted->endPosition, $unstarted->remainingBytes);
            }
            $this->nodeReportTape = false;
            $this->unstartedNodeReport = null;
            $this->notifyTopicWriteProgress(true);
            $this->markReady();
            return;
        }
        $closeWhenDrained = $this->closeWhenOutputDrained;
        $this->closeWhenOutputDrained = false;
        try {
            parent::write();
        } finally {
            if (!$this->shouldClose) {
                $written = $beforeBytes - $this->pendingTransportBytes();
                $this->recordOutboundRemoval($written);
                if ($written > 0
                    || ($this->transport instanceof SocketWriteRetention && $this->transport->pendingWriteBytes() > 0)) {
                    $this->unstartedNodeReport = null;
                }
                if ($this->writeBuffer === '') {
                    $this->freezeTape = false;
                    $this->nodeReportTape = false;
                }
                $this->notifyTopicWriteProgress($written > 0 || $revokedBytes > 0 || !$topicSpaceBefore);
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
                if ($this->writeBuffer !== '' || $this->hasEmptyUnconfirmedBoundary() || $this->nextQueue() !== null
                    || ($this->writeSteps === 0 && $this->nodeSession?->rtSyncStream?->hasWritableFrame())) {
                    $this->markReady();
                }
            }
        }
    }

    /** @param bool $placementProgress Whether a write or the queue accounting may have freed placement capacity */
    private function notifyTopicWriteProgress(bool $placementProgress): void
    {
        if ($this->nodeSession?->writer() === $this) {
            $this->nodeSession->session->wakeFreezePart();
            if ($placementProgress && $this->hasPlacementTopicWriteSpace()) {
                $this->nodeSession->placementTopicProgress();
            }
        }
    }

    /**
     * @param int $bytes Remaining bytes of the isolated tape
     * @return bool Whether both the offer and any shifted slice fit the current dispatch
     * @throws InvalidArgumentException Never: the offers are nonnegative
     */
    private function reserveTapeOffer(int $bytes): bool
    {
        $budget = $this->server->freezeTransportBudget();
        if ($budget === null) {
            return true;
        }
        if ($this->tapeOffset !== 0 && $this->tapeSlice === null) {
            if ($budget->takeExact($bytes) === null) {
                return false;
            }
            $this->tapeSlice = substr($this->writeBuffer, $this->tapeOffset);
        }
        return $budget->takeExact($bytes) !== null;
    }

    /** @return string The reserved suffix of the unchanged original tape */
    protected function bytesToWrite(): string
    {
        return $this->tapeSlice ?? ($this->tapeOffset === 0 ? $this->writeBuffer : substr($this->writeBuffer, $this->tapeOffset));
    }

    /** @return int Bytes still owed by the physical writer */
    protected function pendingTransportBytes(): int
    {
        return strlen($this->writeBuffer) - $this->tapeOffset;
    }

    /** @param int $written Bytes acknowledged at the marked or ordinary tape head */
    protected function consumeWrittenBytes(int $written): void
    {
        if (!$this->freezeTape && !$this->nodeReportTape) {
            parent::consumeWrittenBytes($written);
            return;
        }
        $this->tapeSlice = null;
        $this->tapeOffset += $written;
        if ($this->tapeOffset === strlen($this->writeBuffer)) {
            $this->writeBuffer = '';
            $this->tapeOffset = 0;
        }
    }

    /** @return bool Whether native or staged serialized bytes still need transport */
    public function hasPendingWrite(): bool
    {
        return !$this->outboundSegments->isEmpty() || !$this->replay->isEmpty() || !$this->unguaranteed->isEmpty()
            || !$this->control->isEmpty() || $this->hasEmptyUnconfirmedBoundary() || $this->readyUnconfirmedQueue() !== null
            || !$this->uploads->isEmpty() || $this->hasSessionUpload();
    }

    /** Reports the eligibility change before the server disposes of the socket. */
    public function markShouldClose(): void
    {
        if (!$this->shouldClose) {
            parent::markShouldClose();
            $this->resumeFallback = null;
            $this->releaseHelloObservation();
            $this->retireNodeReportRead();
            $this->server->onLinkMarkedClosing($this);
        }
    }

    /**
     * Withdraw the writer before closing its transport can reenter a numbered send.
     *
     * @throws HilosException When the socket close cannot report to its owner
     */
    public function close(): void
    {
        $this->markShouldClose();
        parent::close();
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

    /** @return ?MembershipVoting Candidate's voting fact, usable after this link acquires the session */
    public function remoteVoting(): ?MembershipVoting
    {
        return $this->remoteVoting;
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
        $this->releaseHelloObservation();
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
        $this->releaseHelloObservation();
        $this->retireNodeReportRead();
        $this->discardDeferredInput();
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

    /** @return bool Whether a queued hello still awaits its welcome */
    public function hasHelloInFlight(): bool
    {
        return $this->helloStarted && $this->awaitsWelcome();
    }

    /** @param string $nodeId Peer whose dial outcome may release this link's pending hello */
    public function wakePendingHelloTo(string $nodeId): void
    {
        if ($this->helloPending && !$this->shouldClose && !$this->transport->needsHandshake()
            && $this->server->dialedNodeId($this) === $nodeId) {
            $this->markReady();
        }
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

    /**
     * @param ?float $heardAt Original input time for a deferred hello, or null to use the latest input
     * @return float Monotonic seconds this transport falls silent at for that input
     */
    public function silenceDeadline(?float $heardAt = null): float
    {
        return ($heardAt ?? $this->lastHeardAt) + $this->linkTimeoutSec;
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
        $this->resumeFallback = null;
        $this->releaseHelloObservation();
        $this->retireNodeReportRead();
        $this->stopReading();
        $this->closeOnceWritten();
        $this->armLiveness();
    }

    /**
     * @internal Continue this candidate on its normal read ticket after the exact fallback becomes unusable.
     * @param self $closed Former writer marked for closing
     */
    public function wakeResumeAfter(self $closed): void
    {
        if ($this->resumeFallback === $closed) {
            $this->markReady();
        }
    }

    /**
     * A retired generation cannot accept more input while its sockets await their close portion.
     * A completed TLS read can queue the opening hello.
     *
     * @throws SocketException When the transport refuses input
     * @throws SocketTlsHandshakeException When TLS refuses the handshake
     * @throws HilosException When a protocol handler refuses a frame
     * @throws RandomException When activation or hello admission cannot obtain entropy
     */
    public function read(): void
    {
        if ($this->shouldClose || $this->sessionEnded()) {
            return;
        }
        if (!$this->activationHeld && $this->waitingActivation !== null) {
            $this->completeWaitingActivation();
        }
        if (!$this->isFreezeReadHeld() && !$this->isHostedSnapshotReadHeld()) {
            $helloWasPending = $this->helloToAccept !== null;
            parent::read();
            $this->acceptReadHello($helloWasPending);
            if ($this->resumeFallback?->shouldClose() && !$this->shouldClose && !$this->transport->isEndOfStream()) {
                try {
                    $this->completeOfferedResume();
                } catch (PeerTransportException $failure) {
                    $this->dropBadPeerFrame($failure);
                }
            }
            $this->queueHelloWhenReady();
        }
    }

    /** Wakes the original reader once the freeze cursor took the accepted part. */
    public function resumeFreezeRead(): void
    {
        $this->continueReadBuffer();
        $this->markReady();
    }

    /** @return bool Whether the exact session holds its next read behind parser work */
    private function isFreezeReadHeld(): bool
    {
        return $this->nodeSession !== null && $this->server->holdsFreezeRead($this->nodeSession);
    }

    /** @return bool Whether each positive transport read reaches the cursor in its own buffer */
    protected function keepsReadChunks(): bool
    {
        return true;
    }

    /** Wakes a released parser at its parked position before the next socket read. */
    public function resumeHostedSnapshot(): void
    {
        $this->continueReadBuffer();
        $this->markReady();
    }

    /** Drops input belonging to a reader that will no longer take positions on this session. */
    private function discardDeferredInput(): void
    {
        $this->deferredInputLine = null;
        $this->nodeSession?->placementTopic(PeerTopicName::HostedAgents)?->forgetSnapshotReader($this);
    }

    /** @return bool Whether the exact session has parked this reader behind hosted snapshot capacity */
    private function isHostedSnapshotReadHeld(): bool
    {
        return $this->nodeSession?->placementTopic(PeerTopicName::HostedAgents)?->holdsSnapshotReader($this) ?? false;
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
        return $this->deferredInputLine !== null || $this->freezeLine !== null
            || $this->queuedInputBytes !== 0 || $this->inputCursor->consumed < strlen($this->readBuffer);
    }

    /**
     * Dispatches a bounded portion of whole peer frames, closing on a bad frame. A replaced link parses nothing
     * more, not even the frames already in its buffer ({@see self::markReplaced()}).
     *
     * @throws SocketException If buffer size or JSON depth exceeds limits
     * @throws EnvException When socket JSON frame limit env value is missing or invalid
     * @throws PeerTransportException When a peer control frame arrives out of sequence
     * @throws InvalidArgumentException When the re-hydrate signal cannot be named
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws RandomException When peer activation cannot obtain entropy
     * @throws HilosException Whatever the project's own leadership duties raise when this node wins a term
     */
    protected function processReadBuffer(): void
    {
        if ($this->helloToAccept !== null) {
            return;
        }

        $bytesLeft = $this->readBufferSize;
        $chunksLeft = self::MAX_MESSAGES_PER_READ;
        $processed = 0;
        while ($this->hasBufferedInput()) {
            // Handling a frame can tear this link down mid-buffer. Once it is closing, stop
            // parsing the frames that followed in the same read, or a trailing gossip frame
            // would be mis-flagged as arriving before the (now-undone) handshake. A replacement that its
            // own hello or welcome has just held stops before the next frame, which stays in the buffer.
            if ($this->shouldClose || $this->closeWhenOutputDrained || $this->activationHeld || $this->sessionEnded()
                || $this->replaced || $this->gaveWay
                || $this->isFreezeReadHeld() || $this->isHostedSnapshotReadHeld()) {
                break;
            }

            $complete = $this->deferredInputLine !== null || $this->freezeLine !== null
                || $this->hasCompleteJsonMessage(
                    $this->readBuffer, $this->inputCursor, $this->queuedInputBytes + $this->inputPrefixBytes,
                );
            if ($this->deferredInputLine === null && $this->nodeReportReadEpoch === null
                && $this->inputCursor->markedType() === PeerProtectedModeNodeReportDTO::MESSAGE_TYPE
                && $this->server->freezeTransportBudget() !== null) {
                $this->nodeReportReadEpoch = $this->server->protectedModeReportEpoch();
            }
            if (!$complete) {
                if ($this->inputCursor->scanDeferred) {
                    $this->continueReadBuffer();
                    break;
                }
                if ($this->inputChunks->isEmpty()) {
                    break;
                }
                if ($chunksLeft === 0 || strlen($this->inputChunks->bottom()) > $bytesLeft) {
                    $this->continueReadBuffer();
                    break;
                }
                if (!$this->advanceInputChunk()) {
                    $this->continueReadBuffer();
                    break;
                }
                $bytesLeft -= strlen($this->readBuffer);
                --$chunksLeft;
                continue;
            }
            if ($processed === self::MAX_MESSAGES_PER_READ) {
                $this->continueReadBuffer();
                break;
            }
            if ($this->deferredInputLine !== null) {
                $message = $this->deferredInputLine;
                $this->deferredInputLine = null;
            } else {
                if ($this->inputCursor->markedType() === PeerProtectedModeNodeReportDTO::MESSAGE_TYPE
                    && (($budget = $this->server->freezeTransportBudget()) !== null || $this->nodeReportReadEpoch !== null)) {
                    if ($this->resumeFallback !== null) {
                        try {
                            $this->completeOfferedResume();
                        } catch (PeerTransportException $failure) {
                            $this->dropBadPeerFrame($failure);
                            return;
                        }
                        if ($this->shouldClose || $this->isFreezeReadHeld()) {
                            break;
                        }
                    }
                    if (!$this->advanceNodeReportRead($budget ?? new RtWorkBudget())) {
                        $this->continueReadBuffer();
                        break;
                    }
                    ++$processed;
                    continue;
                }
                if ($this->freezeLine !== null) {
                    if ($this->takeFreezeTransportBytes(strlen($this->freezeLine)) === null) {
                        $this->continueReadBuffer();
                        break;
                    }
                    $message = $this->freezeLine;
                    $this->freezeLine = null;
                } else {
                    if ($this->inputCursor->markedType() === PeerFreezePartDTO::MESSAGE_TYPE) {
                        $this->freezeLine = $this->takeInputLine(metered: true);
                        if ($this->freezeLine === null) {
                            $this->continueReadBuffer();
                            break;
                        }
                        continue;
                    }
                    $message = $this->takeInputLine(metered: false);
                }
            }
            ++$processed;
            $freezePart = false;
            $frame = null;
            try {
                $data = json_decode($message, true);
                if (!is_array($data)) {
                    throw new PeerTransportException('Peer frame is not a JSON object');
                }
                $freezePart = ($data[PeerDTO::TYPE] ?? null) === PeerFreezePartDTO::MESSAGE_TYPE;
                if (($data[PeerTopicSnapshotDTO::FIELD_TOPIC] ?? null) === PeerTopicName::Freeze->value
                    && in_array($data[PeerDTO::TYPE] ?? null, [PeerTopicSnapshotDTO::MESSAGE_TYPE, PeerTopicChangeDTO::MESSAGE_TYPE], true)) {
                    throw new PeerTransportException('Freeze publications require peer_freeze_part');
                }
                $frame = PeerDTO::fromWireData($data, $message, deferConnectionsIndex: true);
                $after = PeerSessionWire::afterOf($frame, $data);
                if ($this->resumeFallback !== null && !$frame instanceof PeerHandshakeDTO
                    && !$frame instanceof PeerResumeConfirmDTO && !$frame instanceof PeerResumeDecisionDTO) {
                    // This peer can only send session traffic here after taking the positive decision.
                    $this->completeOfferedResume();
                    if ($this->shouldClose) {
                        break;
                    }
                    if ($this->isFreezeReadHeld()) {
                        $this->deferredInputLine = $message;
                        break;
                    }
                }
                $bytes = strlen($message);
                if ($freezePart && $this->nodeSession?->writer() !== $this) {
                    throw new PeerTransportException('Freeze frame arrived outside its active node session');
                }
                $request = PeerRequestWire::envelopeOf($data);
                $envelope = $this->incomingEnvelope($frame, $data, $message);
                if (($request !== null || $frame instanceof PeerRequestOutcomeDTO
                    || $frame instanceof PeerRequestWorkingDTO || $frame instanceof PeerTopicResyncDTO)
                    && $envelope === null) {
                    throw new PeerTransportException('Peer requests, outcomes, working notices and topic resync require a numbered session');
                }
                $hosted = $this->hostedCoverReader($frame, $envelope, $after);
                if ($hosted !== null && !$hosted->hasStopCoverCapacity($bytes)) {
                    $this->deferredInputLine = $message;
                    $hosted->holdSnapshotReader($this, $bytes);
                    break;
                }
                if (PeerUploadStream::carries($frame)) {
                    if ($this->nodeSession === null || $this->nodeSession->writer() !== $this || $this->remoteIdentity === null) {
                        throw new PeerTransportException('Upload frame arrived outside its active node session');
                    }
                    $this->nodeSession->uploadStream()->receive($data, fn () => $this->handleFrame($frame));
                } elseif (array_key_exists(PeerUploadStream::FIELD_SEQUENCE, $data)
                    || array_key_exists(PeerUploadStream::FIELD_ACKNOWLEDGED, $data)) {
                    throw new PeerTransportException('Only upload frames may carry upload positions');
                } elseif ($envelope?->isAcknowledgementOnly()) {
                    $this->nodeSession->session->receive($envelope);
                } elseif (self::isConsensusFrame($frame) && $envelope === null && $this->nodeSession?->writer() === $this) {
                    $held = $this->nodeSession;
                    $held->acceptIncoming(new PeerAfterHoldFrame(
                        $bytes, null, [self::VOTING_ORDER_KEY => true],
                        function () use ($held, $frame): void {
                            if ($held->writer() === $this) {
                                $this->handleFrame($frame);
                            }
                        },
                    ));
                } elseif ($envelope !== null || $after !== null || $frame->frameDelivery()->orderGroups !== [] || self::topicOf($frame) !== null) {
                    $positions = $envelope === null ? null : [$envelope->sequence, $envelope->acknowledged];
                    $this->receiveControl($frame, $positions, $request, $after, $bytes);
                } elseif (($frame instanceof PeerHelloDTO) && !$this->dialer
                    && $this->candidateIdentity === null && $this->remoteIdentity === null) {
                    $this->helloToAccept = $frame;
                    break;
                } else {
                    $this->handleFrame($frame);
                }
            } catch (PeerTransportException $e) {
                if ($freezePart && $this->nodeSession?->writer() === $this) {
                    $this->server->rejectFreezeInput($this->nodeSession, $e);
                }
                if ($frame === null && is_array($data)) {
                    $this->recordUnreadableHandshake($data, $e);
                }
                $this->dropBadPeerFrame($e);
                return;
            }
        }
        if ($this->deferredInputLine !== null || $this->inputCursor->consumed === strlen($this->readBuffer)) {
            $this->inputCursor->compact($this->readBuffer);
        }
        $this->nodeSession?->session->flushAcknowledgement();
    }

    /**
     * A peer may time out its dial while its hello is already readable here. Let the bounded
     * transport read finish before that hello can replace the session's writer.
     *
     * @param bool $helloWasPending Whether this portion began with a parsed hello waiting for a transport probe
     * @throws InvalidArgumentException If the received position cannot form an acknowledgment
     * @throws RandomException When peer activation cannot obtain entropy
     * @throws HilosException When activation or liveness scheduling fails
     */
    private function acceptReadHello(bool $helloWasPending): void
    {
        if ($this->helloToAccept === null || $this->shouldClose) {
            return;
        }
        if ($this->readEnded || $this->transport->isEndOfStream()) {
            $this->markShouldClose();
            return;
        }
        if (!$helloWasPending && $this->helloToAccept->session !== null) {
            $this->observeReadHello($this->helloToAccept);
            if ($this->transport instanceof TlsSocketTransport) {
                // Draining decrypted bytes reenables native READ. Give the loop a poll to see a close behind them.
                $this->markReady();
                return;
            }
        }

        $hello = $this->helloToAccept;
        $this->helloToAccept = null;
        $awaitingResume = false;
        try {
            $this->onHello($hello);
            $awaitingResume = $this->candidateIdentity !== null && $this->sessionPlan?->resume === true;
        } catch (PeerTransportException $failure) {
            $this->dropBadPeerFrame($failure);
            return;
        } finally {
            if (!$awaitingResume) {
                $this->releaseHelloObservation();
            }
        }
        $this->nodeSession?->session->flushAcknowledgement();
        $this->continueReadBuffer();
    }

    /** @param PeerHelloDTO $hello First hello collected in the completed read portion */
    private function observeReadHello(PeerHelloDTO $hello): void
    {
        try {
            if ($this->helloLimitsRefusal($hello) === null) {
                $this->heardHelloFor = $this->server->observeResumeHello($this, $hello);
            }
        } catch (PeerTransportException) {
            // The hello handler reports the refusal after the transport's terminal check.
        }
    }

    /** Withdraws the exact attempt when it finishes or loses eligibility. */
    private function releaseHelloObservation(): void
    {
        if ($this->heardHelloFor?->pendingHelloReadTimes !== null) {
            unset($this->heardHelloFor->pendingHelloReadTimes[$this]);
        }
        $this->heardHelloFor = null;
    }

    /**
     * Remembers a hello or a welcome this node cannot read as a refused handshake; a frame of another protocol
     * version is one of them. The name in the frame counts only when the certificate gives it too.
     *
     * A readable frame is refused where it is judged ({@see self::onHello()}, {@see self::onWelcome()}). What else drops
     * a link there - a lost duplicate, a start already retired - says nothing about whether the node may come in.
     *
     * @param array<string, mixed> $data Payload of the frame that was not restored
     * @param PeerTransportException $failure Why it was not
     */
    private function recordUnreadableHandshake(array $data, PeerTransportException $failure): void
    {
        $certifiedName = $this->transport->verifiedPeerName();
        if ($certifiedName !== null && ($data[PeerHandshakeDTO::FIELD_NODE_ID] ?? null) === $certifiedName
            && $this->remoteIdentity === null && $this->candidateIdentity === null
            && in_array($data[PeerDTO::TYPE] ?? null, [PeerHelloDTO::MESSAGE_TYPE, PeerWelcomeDTO::MESSAGE_TYPE], true)) {
            $this->server->recordHandshakeRefusal($certifiedName, $failure->getMessage());
        }
    }

    /** @param PeerTransportException $failure Protocol failure on this link */
    private function dropBadPeerFrame(PeerTransportException $failure): void
    {
        Logger::warning("Peer link dropped: {$failure->getMessage()}");
        $this->droppedHere = true;
        $this->markShouldClose();
    }

    /**
     * @return bool Whether the next original input fragment became the active buffer
     * @throws InvalidArgumentException Never: switching a marked range has only a structural cost
     */
    private function advanceInputChunk(): bool
    {
        $budget = $this->inputCursor->scanNeedsReservation() && $this->inputCursor->consumed < strlen($this->readBuffer)
            ? $this->freezeScanBudget() : null;
        if ($budget !== null && $budget->takeExact() === null) {
            return false;
        }
        $range = $this->inputCursor->retainMarkedPrefix($this->readBuffer);
        if ($range !== null) {
            [$offset, $length] = $range;
            $this->inputPrefixes ??= new SplQueue();
            $this->inputPrefixes->enqueue([$this->readBuffer, $offset, $length]);
            $this->inputPrefixBytes += $length;
        }
        $this->readBuffer = $this->inputChunks->dequeue();
        $this->queuedInputBytes -= strlen($this->readBuffer);
        return true;
    }

    /**
     * @param bool $metered Whether this frame's copy and extraction share the freeze allowance
     * @return ?string One complete line, or null until it can be extracted
     * @throws InvalidArgumentException Never: the original ranges have nonnegative lengths
     */
    private function takeInputLine(bool $metered): ?string
    {
        if ($this->inputPrefixes === null) {
            return !$metered || $this->takeFreezeTransportBytes($this->inputCursor->completedRange()[1]) !== null
                ? $this->inputCursor->take($this->readBuffer) : null;
        }
        $this->lineExtraction ??= $this->extractInputRanges();
        while ($this->lineExtraction->valid()) {
            if ($metered && $this->takeFreezeTransportBytes($this->lineExtraction->current()) === null) {
                return null;
            }
            $this->lineExtraction->next();
        }
        $message = $this->lineExtraction->getReturn();
        $this->lineExtraction = null;
        if ($metered) {
            $this->retireInputPrefixes();
        } else {
            $this->inputPrefixes = null;
            $this->inputPrefixBytes = 0;
        }
        $this->inputCursor->skip();
        return $message;
    }

    /** @return Generator<int, int, mixed, string> Paid extraction of just this completed frame */
    private function extractInputRanges(): Generator
    {
        $parts = [];
        [$offset, $length] = $this->inputCursor->completedRange();
        $width = $length + $this->inputPrefixBytes;
        foreach ($this->inputPrefixes as [$buffer, $start, $size]) {
            yield $size;
            $parts[] = substr($buffer, $start, $size);
        }
        if ($length !== 0) {
            yield $length;
            $parts[] = substr($this->readBuffer, $offset, $length);
        }
        if (count($parts) === 1) {
            return $parts[0];
        }
        yield $width;
        return implode($parts);
    }

    /**
     * @param PeerDTO $frame Frame parsed from this link's input
     * @param ?array{int, int} $positions Numbered control positions, absent for unconfirmed control
     * @param ?PeerRequestWire $request Sender's request coordinates
     * @param ?int $after Required terminal RT prefix of this session
     * @param int $bytes Original line size for the bounded receive hold
     * @throws Throwable When the session cannot accept or dispatch the frame
     */
    private function receiveControl(
        PeerDTO $frame, ?array $positions, ?PeerRequestWire $request, ?int $after, int $bytes,
    ): void {
        $held = $this->nodeSession;
        if ($held === null || $this->remoteIdentity?->nodeId !== $held->nodeId) {
            throw new PeerTransportException('Control arrived outside its authenticated node session');
        }
        $topic = self::topicOf($frame instanceof PeerRequestOutcomeDTO && $frame->reply !== null ? $frame->reply : $frame);
        $admit = fn (?Closure $accepted) => $this->admitControl($held, $frame, $topic, $request, $after, $bytes, $accepted);
        if ($positions === null) {
            $admit(null);
        } else {
            $held->session->receivePosition($positions[0], $positions[1], $admit);
        }
    }

    /**
     * @param Generator<int, FreezeJsonScan|int> $read Suspended native parser
     * @param RtWorkBudget $budget Same dispatch as the framing cursor
     * @return bool Whether the parser completed this line
     * @throws InvalidArgumentException Never: scan reservations are nonnegative
     */
    private static function advanceInputReader(Generator $read, RtWorkBudget $budget): bool
    {
        while ($read->valid()) {
            $step = $read->current();
            $granted = FreezeJsonScan::reserve($budget, $step);
            if ($granted === null) {
                return false;
            }
            FreezeJsonScan::resume($read, $budget, $step, $granted);
        }
        return true;
    }

    /**
     * @param RtWorkBudget $budget Shared freeze read and verification allowance
     * @return bool Whether the full line may leave the input buffer
     * @throws EnvException When recognized authority cannot be read
     * @throws InvalidArgumentException Never: scan reservations are nonnegative
     */
    private function advanceNodeReportRead(RtWorkBudget $budget): bool
    {
        try {
            $epoch = $this->server->protectedModeReportEpoch();
            if ($this->nodeReportReadEpoch !== null && $this->nodeReportReadEpoch !== $epoch) {
                $this->retireNodeReportRead(framed: true);
                return true;
            }
            if ($this->nodeReportRead === null) {
                $this->nodeReportRead = $this->readNodeReport($epoch);
                $this->nodeReportReadEpoch = $epoch;
            }
            if (!self::advanceInputReader($this->nodeReportRead, $budget)) {
                return false;
            }
            $this->retireNodeReportRead();
        } catch (PeerTransportException $failure) {
            Logger::warning("Peer link dropped: {$failure->getMessage()}");
            $this->droppedHere = true;
            $this->markShouldClose();
        }
        $this->nodeReportRead = null;
        return true;
    }

    /** @param bool $framed Whether a complete line has reached the reader without starting its payload cursor */
    private function retireNodeReportRead(bool $framed = false): void
    {
        $this->nodeReportReadEpoch = null;
        if ($this->nodeReportRead === null && !$framed) {
            return;
        }
        $this->retireInputPrefixes();
        $this->nodeReportRead = null;
        $this->server->retireFreezeTransportBytes($this->readBuffer, $this->inputCursor->markedBytes($this->readBuffer));
        $this->inputCursor->skip();
    }

    /** Transfers scanned input to the budget owner without copying or walking its buffers. */
    private function retireInputPrefixes(): void
    {
        $prefixes = $this->inputPrefixes;
        if ($prefixes === null) {
            return;
        }
        $this->inputPrefixes = null;
        $this->inputPrefixBytes = 0;
        ($this->server->protectedModeReportRetirement())((static function () use ($prefixes): Generator {
            while (!$prefixes->isEmpty()) {
                yield from FreezePayloadRetirement::portions($prefixes->bottom()[2]);
                $prefixes->dequeue();
            }
        })());
    }

    /**
     * @param int $epoch Authority held while the original report was received
     * @return Generator<int, FreezeJsonScan|int> Paid decoding, validation and admission of the complete report
     * @throws PeerTransportException When the link or diagnostic report is invalid
     * @throws EnvException When recognized authority cannot be read
     */
    private function readNodeReport(int $epoch): Generator
    {
        yield 0;
        $this->requireHandshaked(PeerProtectedModeNodeReportDTO::MESSAGE_TYPE);
        $retire = $this->server->protectedModeReportRetirement();
        $reader = new FreezeJsonReader(new FreezeJsonReaderContainer(FreezeWireShape::NodeReport, true, $retire));
        try {
            yield from $this->feedInputRanges($reader);
            $report = $reader->finish();
            if (!$report instanceof PeerProtectedModeNodeReportDTO) {
                throw new PeerTransportException('Invalid diagnostic node report');
            }
            yield from $report->checkPendingSubset();
            yield from $this->server->acceptProtectedModeNodeReport($this, $report, $epoch);
        } finally {
            $retire($reader->retireString());
        }
    }

    /**
     * @param PeerNodeSession $held Authenticated generation on which the frame was read
     * @param PeerDTO $frame Validated control frame
     * @param ?PeerTopicName $topic Topic of the direct frame or its nested reply
     * @param ?PeerRequestWire $request Sender's request coordinates
     * @param ?int $after Required terminal RT prefix
     * @param int $bytes Original line size
     * @param ?Closure(): void $accepted Publishes the numbered receipt
     * @throws Throwable When the session cannot accept or dispatch the frame
     */
    private function admitControl(
        PeerNodeSession $held, PeerDTO $frame, ?PeerTopicName $topic, ?PeerRequestWire $request, ?int $after, int $bytes,
        ?Closure $accepted,
    ): void {
        if ($frame instanceof PeerFreezePartDTO) {
            if ($held->writer() === $this) {
                // The native reader finishes each part before admitting the next position.
                $accepted?->__invoke();
                $this->handleFrame($frame);
            }
            return;
        }
        if ($frame instanceof PeerSourceInterestAnsweredDTO && $frame->nodeId !== $held->nodeId) {
            $accepted?->__invoke();
            return;
        }

        $groups = self::incomingOrderGroups($frame, $topic, $held->nodeId);
        $hostedPublication = $topic === PeerTopicName::HostedAgents
            && ($frame instanceof PeerTopicSnapshotDTO || $frame instanceof PeerTopicChangeDTO);
        $hostedAgentGroups = $hostedPublication
            ? array_filter(
                $groups,
                static fn (string $key): bool => str_starts_with($key, PeerOrderGroup::Agent->value . ':'),
                ARRAY_FILTER_USE_KEY,
            ) : [];
        $hosted = null;
        if ($hostedPublication && $frame instanceof PeerTopicSnapshotDTO && $frame->picture instanceof HostedAgentsPicture) {
            $hosted = $held->placementTopic(PeerTopicName::HostedAgents);
            $groups += $held->heldHostedAgentGroups();
            $previousHosted = $hosted?->lastAppliedHostedPicture();
            if ($previousHosted !== null) {
                foreach (array_keys($previousHosted->entriesByOrderKey() + $previousHosted->failuresByAddress()) as $key) {
                    $groups[PeerOrderGroup::Agent->value . ':' . $key] = true;
                }
            }
        }
        if ($after === null && $groups === [] && $request === null
            && !$frame instanceof PeerRequestOutcomeDTO && !$frame instanceof PeerRequestWorkingDTO && !$frame instanceof PeerTopicResyncDTO) {
            $accepted?->__invoke();
            $this->handleFrame($frame);
            return;
        }

        $server = $this->server;
        $signal = $frame instanceof PeerSignalDTO && PeerRequestWire::confirmsSignal($frame->signal);
        $reply = $request !== null && (!$frame instanceof PeerSignalDTO || $signal) ? $server->newRequestReply($held, $request, $frame) : null;
        if ($frame instanceof PeerSignalDTO && !$server->acceptsSignalOrigin($held->nodeId, $frame)) {
            $accepted?->__invoke();
            if ($reply !== null) {
                $server->handleRequest($reply, fn (PeerRequestReply $original) => $server->onSignalReceived($this, $frame, $original), signal: true);
            }
            return;
        }
        $awaitCapacity = null;
        if ($hosted !== null) {
            $awaitCapacity = static fn (Closure $wake): bool =>
                $hosted->needsStopCover($frame->version) && $hosted->awaitStopCoverCapacity($bytes, $wake);
        } elseif ($topic === PeerTopicName::BrowserConnections
            && ($frame instanceof PeerTopicSnapshotDTO || $frame instanceof PeerTopicChangeDTO)) {
            $awaitCapacity = static fn (Closure $wake): bool => $server->awaitConnectionsAcceptance($held, $frame, $wake);
        }
        $groupSource = $frame instanceof PeerSignalDTO ? $server->witnessPeerGroupRequest($held, $frame) : null;
        $opening = $frame instanceof PeerSignalDTO ? $server->witnessPeerPageOpening($held, $frame, $bytes) : null;
        $directReply = $frame instanceof PeerSignalDTO ? $server->witnessDirectPageReply($held, $frame) : null;
        $held->acceptIncoming(new PeerAfterHoldFrame(
            $bytes,
            $after,
            $groups,
            static function (?PeerRequestReply $reply) use (
                $server, $held, $frame, $signal, $hosted, $bytes, $groupSource, $opening, $directReply,
            ): void {
                $picture = $frame instanceof PeerTopicSnapshotDTO ? $frame->picture : null;
                if ($picture instanceof HostedAgentsPicture && $hosted?->needsStopCover($frame->version)) {
                    $picture->prepareStopCover($hosted->prepareStopCover($bytes));
                }
                try {
                    $server->dispatchSessionControl($held, $frame, $reply, $signal, $bytes, $groupSource, $opening, $directReply);
                } finally {
                    if ($picture instanceof HostedAgentsPicture) {
                        $picture->discardPreparedStopCover();
                    }
                }
            },
            $reply,
            isPlacementRelease: $topic === PeerTopicName::Membership
                && ($frame instanceof PeerTopicSnapshotDTO || $frame instanceof PeerTopicChangeDTO)
                ? static fn (): bool => $server->placementReleaseTerm($held, $frame) !== null
                : null,
            awaitCapacity: $awaitCapacity,
            hostedAgentGroups: $hostedAgentGroups,
            groupSource: $groupSource,
        ), $accepted);
    }

    /**
     * @param PeerDTO $frame Frame whose effective delivery declares its groups
     * @param ?PeerTopicName $topic Topic when the frame advances a versioned copy
     * @param string $sender Node publishing placement commands on this session
     * @return array<string, true> Shared group keys and the topic's own version order
     */
    private static function incomingOrderGroups(PeerDTO $frame, ?PeerTopicName $topic, string $sender): array
    {
        $groups = $topic === null ? [] : [$topic->orderKey() => true];
        if (self::publishesActiveVoting($frame)) {
            $groups[self::VOTING_ORDER_KEY] = true;
        }
        foreach ($frame->frameDelivery()->orderGroups as $group) {
            match ($group) {
                PeerOrderGroup::Agent => self::addAgentOrderGroups($groups, $frame),
                PeerOrderGroup::Placement => $groups[$group->value . ':' . $sender] = true,
                PeerOrderGroup::ProtectedMode => $groups[$group->value] = true,
            };
        }
        return $groups;
    }

    /**
     * @param PeerDTO $frame Frame packed for this writer
     * @return bool Whether a link-local line depends on applied voting facts
     */
    private static function isConsensusFrame(PeerDTO $frame): bool
    {
        return $frame instanceof PeerRequestVoteDTO || $frame instanceof PeerVoteReplyDTO || $frame instanceof PeerHeartbeatDTO;
    }

    /**
     * @param PeerDTO $frame Numbered snapshot or change that may announce active voting
     * @return bool Whether election frames must follow this publication
     */
    private static function publishesActiveVoting(PeerDTO $frame): bool
    {
        $voting = match (true) {
            $frame instanceof PeerTopicSnapshotDTO && $frame->picture instanceof MembershipPicture => $frame->picture->voting,
            $frame instanceof PeerTopicChangeDTO && $frame->change instanceof MembershipChange => $frame->change->value,
            default => null,
        };
        return $voting instanceof MembershipVoting && $voting->state === MembershipVoting::STATE_ACTIVE;
    }

    /**
     * Unconfirmed consensus follows numbered active voting facts within the same writer.
     *
     * @param PeerDTO $frame Frame packed for this writer
     * @param list<string> $additionalAgentKeys Recipient-local agent addresses covered by the frame
     * @return array<string, true> The outbound keys that can contend across the two writer queues
     */
    public static function outgoingOrderGroups(PeerDTO $frame, array $additionalAgentKeys = []): array
    {
        if (self::isConsensusFrame($frame) || self::publishesActiveVoting($frame)) {
            return [self::VOTING_ORDER_KEY => true];
        }
        $groups = [];
        if (in_array(PeerOrderGroup::Agent, $frame->frameDelivery()->orderGroups, true)) {
            self::addAgentOrderGroups($groups, $frame, $additionalAgentKeys);
        }
        return $groups;
    }

    /**
     * @param array<string, true> $groups Group keys being collected for this frame
     * @param PeerDTO $frame Frame naming one or more agents
     * @param list<string> $additionalAgentKeys Recipient-local agent addresses covered by the frame
     */
    private static function addAgentOrderGroups(array &$groups, PeerDTO $frame, array $additionalAgentKeys = []): void
    {
        foreach (array_merge(self::agentIdsOf($frame), $additionalAgentKeys) as $agentId) {
            $groups[PeerOrderGroup::Agent->value . ':' . $agentId] = true;
        }
    }

    /**
     * @param FreezeJsonReader $reader Parser retaining the current grammar state
     * @return Generator<int, FreezeJsonScan|int> Decode the original ranges without moving the unread suffix
     * @throws PeerTransportException When the logical value cannot be decoded
     */
    private function feedInputRanges(FreezeJsonReader $reader): Generator
    {
        foreach ($this->inputPrefixes ?? [] as [$buffer, $start, $bytes]) {
            yield from $this->feedInputRange($reader, $buffer, $start, $bytes);
        }
        [$offset, $length] = $this->inputCursor->completedRange();
        yield from $this->feedInputRange($reader, $this->readBuffer, $offset, $length);
    }

    /**
     * @param FreezeJsonReader $reader Parser retaining the report's current grammar state
     * @param string $buffer Original transport buffer
     * @param int $offset Start of the report's range in this buffer
     * @param int $length Bytes of the report held in this buffer
     * @return Generator<int, FreezeJsonScan|int> Physical extraction followed by parsing of each slice
     * @throws PeerTransportException When the diagnostic value cannot be decoded
     */
    private function feedInputRange(FreezeJsonReader $reader, string $buffer, int $offset, int $length): Generator
    {
        while ($length > 0) {
            $size = min($length, PeerFreezePartDTO::MAX_PART_BYTES);
            yield $size;
            yield from $reader->feed(substr($buffer, $offset, $size));
            $offset += $size;
            $length -= $size;
        }
    }

    /**
     * @param int $remaining Bytes available after the marked type on the input cursor
     * @return ?int Next scan portion or null when the native dispatch has no room
     * @throws InvalidArgumentException Never: the scan has a nonnegative byte count
     */
    private function reserveFreezeScan(int $remaining): ?int
    {
        $bytes = min($remaining, PeerFreezePartDTO::MAX_PART_BYTES);
        $budget = $this->freezeScanBudget();
        return $budget === null ? $bytes : $budget->take($bytes);
    }

    /**
     * @param int $bytes Complete width of one marker operation on its original range
     * @return ?int Reserved width or null until another dispatch can fund it
     * @throws InvalidArgumentException Never: candidate token widths are nonnegative
     */
    private function reserveFreezeMarker(int $bytes): ?int
    {
        $budget = $this->freezeScanBudget();
        return $budget === null ? $bytes : $budget->takeExact($bytes);
    }

    /**
     * @param int $bytes Unvisited suffix after reaching the frame delimiter
     * @throws InvalidArgumentException Never: the refund stays within the last reservation
     */
    private function refundFreezeScan(int $bytes): void
    {
        $this->freezeScanBudget()?->refundUnusedBytes($bytes);
    }

    /**
     * @return ?RtWorkBudget Shared allowance when the scanner is on the native master
     * @throws InvalidArgumentException Never: the fixed allowances are nonnegative
     */
    private function freezeScanBudget(): ?RtWorkBudget
    {
        return ($this->remoteIdentity !== null && $this->livenessTimer !== null)
            || $this->inputCursor->markedType() === PeerProtectedModeNodeReportDTO::MESSAGE_TYPE
            ? $this->server->freezeTransportBudget() : null;
    }

    /**
     * @param int $bytes Size of one indivisible physical freeze operation
     * @return ?int Full reserved size or null when the native dispatch has no room
     * @throws InvalidArgumentException Never: wire sizes are nonnegative
     */
    private function takeFreezeTransportBytes(int $bytes): ?int
    {
        $budget = $this->livenessTimer === null ? null : $this->server->freezeTransportBudget();
        return $budget === null ? $bytes : $budget->takeExact($bytes);
    }

    /**
     * @param int $bytes Size of one diagnostic piece, or zero to transfer its buffer reference
     * @return bool Whether the physical operation fits this dispatch
     * @throws InvalidArgumentException Never: wire sizes are nonnegative
     */
    private function takeNodeReportBytes(int $bytes): bool
    {
        $budget = $this->server->freezeTransportBudget();
        return $budget === null || $budget->takeExact($bytes) !== null;
    }

    /**
     * @param PeerDTO $frame Validated next input
     * @param ?PeerSessionEnvelope $envelope Its numbered receipt
     * @param ?int $after Terminal RT prefix required by the snapshot
     * @return ?PeerPlacementTopicSession Observer that would retain this next snapshot as exact coverage
     */
    private function hostedCoverReader(PeerDTO $frame, ?PeerSessionEnvelope $envelope, ?int $after): ?PeerPlacementTopicSession
    {
        $held = $this->nodeSession;
        if (!$frame instanceof PeerTopicSnapshotDTO || $frame->topic !== PeerTopicName::HostedAgents
            || $held === null || $held->writer() !== $this || $envelope?->sequence !== $held->session->receivedThrough() + 1
            || !$held->canPauseForHostedCover($after)) {
            return null;
        }
        $topic = $held->placementTopic(PeerTopicName::HostedAgents);
        return $topic?->needsStopCover($frame->version) ? $topic : null;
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
            $ping = new PeerPingDTO();
            $this->sendEncodedFrame($ping->toJson(), $ping::delivery()->writeLane());
            $this->lastPingAt = $now;
        }
        $this->armLiveness();
    }

    /**
     * Notifies the server, which takes this link off the node's route ({@see PeerServer::onLinkClosed()}). The close
     * alone is no departure of the node: that comes with the end of the node's session. The RT stream is the session's
     * and is left as it is: its waits for answers and a snapshot it is reading go on on the session's next writer.
     * Only the end of the session gives them up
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
        $this->helloToAccept = null;
        $this->resumeFallback = null;
        $this->releaseHelloObservation();
        $this->waitingActivation = null;
        $this->nodeReportRead = null;
        $this->lineExtraction = null;
        $this->inputCursor->discardMarker();
        $this->retireInputPrefixes();
        if ($this->freezeLine !== null) {
            $this->server->retireFreezeTransportBytes($this->freezeLine);
            $this->freezeLine = null;
        }
        $parked = $this->inputCursor->markedBytes($this->readBuffer);
        if ($parked !== null) {
            $this->server->retireFreezeTransportBytes($this->readBuffer, $parked);
        }
        $this->discardDeferredInput();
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
     * @param int $bytes Complete numbered line, including its delimiter
     * @return bool Whether the writer can reserve the freeze line under its ordinary cap
     */
    public function hasFreezeWriteRoom(int $bytes): bool
    {
        return !$this->replaced && !$this->shouldClose && $this->replay->isEmpty()
            && $bytes <= $this->maxWriteBufferBytes - $this->outboundBackpressureBytes() - $this->pacedTapeBytes;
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
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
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
        $turn = PeerPackedFrame::pack($this->server, $held, $frame, $frameJson, $request);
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
     * @param int $sequence Position of a single eager numbered line, or zero for other segments
     */
    private function queueOutbound(
        string $frameJson, PeerWriteLane $lane, bool $budgeted, ?SplQueue $queue = null, bool $chargeNow = false, int $sequence = 0,
    ): void {
        $bytes = $frameJson . "\n";
        $this->queueSegment(new PeerOutboundSegment($bytes, strlen($bytes), $lane, $budgeted, sequence: $sequence), $queue, $chargeNow);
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

    /** @return bool Whether this writer has physical queue room for another optional control payload */
    public function hasPlacementTopicWriteSpace(): bool
    {
        return $this->ordinaryOutboundBytes < $this->maxWriteBufferBytes
            && count($this->outstanding) < self::SESSION_FRAMES_PER_WRITE && $this->deferredRanges === 0;
    }

    /** @return bool Whether a live RT part or answer can take the physical tape now */
    public function hasRtWriteSlot(): bool
    {
        return $this->writeSteps > 0 && !$this->shouldClose && !$this->replaced && !$this->sessionEnded()
            && $this->writeBuffer === '' && $this->outboundSegments->isEmpty()
            && $this->replay->isEmpty() && $this->unguaranteed->isEmpty() && $this->control->isEmpty()
            && !$this->hasEmptyUnconfirmedBoundary() && $this->readyUnconfirmedQueue() === null && $this->continuation === null
            && (!$this->preferUpload || ($this->uploads->isEmpty() && !$this->hasSessionUpload()));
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
        if ($segment->range !== null) {
            ++$this->deferredRanges;
        }
        $queue->enqueue($segment);
        // A lower lane may already be queued but waiting for the scheduled RT pass.
        if (($this->writeBuffer === '' && $queue->count() === 1) || $this->ordinaryOutboundBytes > $this->maxWriteBufferBytes) {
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
            $this->ordinaryOutboundBytes += $segment->remainingBytes;
        }
    }

    /** @return bool Whether a completed queue has reached the top of the boundary heap */
    private function hasEmptyUnconfirmedBoundary(): bool
    {
        return !$this->unconfirmedBoundaries->isEmpty() && $this->unconfirmedFences[$this->unconfirmedBoundaries->top()]->isEmpty();
    }

    /** @return ?SplQueue<PeerOutboundSegment> Link-local lines whose preceding numbered positions already took their place */
    private function readyUnconfirmedQueue(): ?SplQueue
    {
        if ($this->unconfirmedBoundaries->isEmpty() || $this->nodeSession?->link() !== $this) {
            return null;
        }
        $boundary = $this->unconfirmedBoundaries->top();
        $queue = $this->unconfirmedFences[$boundary];
        return !$queue->isEmpty() && ($boundary <= $this->materializedControlThrough || $this->nodeSession->session->hasReceipt($boundary))
            ? $queue : null;
    }

    /** @return ?SplQueue<PeerOutboundSegment> Next queue with a frame eligible for the tape */
    private function nextQueue(): ?SplQueue
    {
        if ($this->continuation !== null) {
            return $this->continuation;
        }
        if (!$this->unguaranteed->isEmpty()) {
            return $this->unguaranteed;
        }
        $linked = $this->readyUnconfirmedQueue();
        if ($linked !== null) {
            return $linked;
        }
        if (!$this->replay->isEmpty()) {
            return $this->replay;
        }
        if (!$this->control->isEmpty()) {
            return $this->control;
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
     * @return int Reserved bytes freed by discarding unopened diagnostic reports
     * @throws InvalidArgumentException If a retained position cannot form a numbered envelope
     */
    private function fillOutboundBuffer(): int
    {
        if ($this->writeBuffer !== '' || $this->shouldClose) {
            return 0;
        }
        $revokedBytes = 0;
        while (strlen($this->writeBuffer) < $this->maxWriteBufferBytes) {
            // A continuation can finish under a smaller boundary. A new line can reuse
            // its queue until a write portion removes the empty entry at the top.
            if ($this->continuation === null && $this->hasEmptyUnconfirmedBoundary()) {
                if ($this->writeSteps === 0) {
                    break;
                }
                --$this->writeSteps;
                unset($this->unconfirmedFences[$this->unconfirmedBoundaries->extract()]);
                continue;
            }
            $queue = $this->nextQueue();
            if ($queue === null) {
                break;
            }
            $segment = $queue->isEmpty() ? null : $queue->bottom();
            $charged = $segment !== null && isset($this->chargedSegments[$segment->endPosition]);
            if (!$charged && $this->writeSteps === 0) {
                break;
            }
            if ($segment !== null && $this->writeBuffer !== '' && ($segment->lane === PeerWriteLane::Data
                || ($segment->range !== null && $segment->remainingBytes > $this->maxWriteBufferBytes
                    && !$segment->range->needsFrame()))) {
                break;
            }
            $session = $this->nodeSession?->link() === $this ? $this->nodeSession->session : null;
            $reportBytes = $segment?->nextReportBytes();
            $freezeBytes = $reportBytes ?? ($this->livenessTimer === null ? null : $segment?->range?->nextFreezeWireBytes($session));
            $reserved = $freezeBytes === null || ($this->writeBuffer === '' && ($reportBytes === null
                ? $this->takeFreezeTransportBytes($freezeBytes) !== null : $this->takeNodeReportBytes($reportBytes)));
            if (!$reserved) {
                break;
            }
            if ($reportBytes !== null && !$segment->isPartialFrame() && !($segment->reportCurrent)()) {
                $queue->dequeue();
                $revokedBytes += $segment->remainingBytes;
                $this->ordinaryOutboundBytes -= $segment->remainingBytes;
                $this->retireBytes($segment->endPosition, $segment->remainingBytes);
                continue;
            }
            if ($reportBytes !== null && !$segment->isPartialFrame()) {
                $this->unstartedNodeReport = $segment;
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
            $room = $this->maxWriteBufferBytes - strlen($this->writeBuffer);
            $bytes = $segment->takeBytes($session, $room);
            $this->appendSpan($segment, $bytes, $segment->range?->skippedBytes ?? 0);
            $this->continuation = $segment->isPartialFrame() ? $queue : null;
            $this->materializedControlThrough = max($this->materializedControlThrough, $segment->range?->materializedThrough ?? 0);
            if ($segment->remainingBytes === 0) {
                $queue->dequeue();
                $this->materializedControlThrough = max($this->materializedControlThrough, $segment->sequence);
                if ($segment->range !== null) {
                    --$this->deferredRanges;
                }
                if (!$this->unconfirmedBoundaries->isEmpty()
                    && $this->unconfirmedFences[$this->unconfirmedBoundaries->top()] === $queue && $queue->isEmpty()) {
                    unset($this->unconfirmedFences[$this->unconfirmedBoundaries->extract()]);
                }
            }
            if ($freezeBytes !== null) {
                $this->freezeTape = $reportBytes === null;
                $this->nodeReportTape = $reportBytes !== null;
                break;
            }
            if ($segment->lane === PeerWriteLane::Data) {
                if ($queue === $this->uploads) {
                    $this->preferUpload = false;
                }
                break;
            }
        }

        return $revokedBytes;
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
        if ($segment->budgeted) {
            $this->pacedTapeBytes += $size;
        }
        $segment->remainingBytes -= $size + $skipped;
        $this->outboundSegments->enqueue(new PeerWriteSpan($segment->endPosition, $size, $skipped, $segment->budgeted));
    }

    /** @param int $bytes Bytes actually removed by the parent writer */
    private function recordOutboundRemoval(int $bytes): void
    {
        while (!$this->outboundSegments->isEmpty()) {
            $span = $this->outboundSegments->bottom();
            $removed = min($bytes, $span->remainingBytes);
            if ($span->budgeted) {
                $this->pacedTapeBytes -= $removed;
            }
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
            foreach ($this->unconfirmedGroups[$end] ?? [] as $group => $_) {
                if ($this->unconfirmedTails[$group][0] === $end) {
                    unset($this->unconfirmedTails[$group]);
                }
            }
            unset($this->outstanding[$end], $this->unconfirmedGroups[$end]);
        }
    }

    /** Detach all queues together once native TLS releases its prefix. Clean them on the server's ordinary budget. */
    private function discardOutbound(): void
    {
        if ($this->transport instanceof SocketWriteRetention && $this->transport->pendingWriteBytes() > 0) {
            return;
        }
        if ($this->freezeTape || $this->nodeReportTape) {
            $this->server->retireFreezeTransportBytes($this->writeBuffer);
            if ($this->tapeSlice !== null) {
                $this->server->retireFreezeTransportBytes($this->tapeSlice);
                $this->tapeSlice = null;
            }
            $this->freezeTape = false;
            $this->nodeReportTape = false;
        }
        $this->unstartedNodeReport = null;
        $this->writeBuffer = '';
        $this->tapeOffset = 0;
        $this->pacedTapeBytes = 0;
        if (!$this->hasPendingWrite() && $this->unconfirmedFences === []) {
            return;
        }
        $queues = [$this->outboundSegments, $this->replay, $this->unguaranteed, $this->control, $this->uploads];
        $pending = $this->unconfirmedFences;
        $boundaries = $this->unconfirmedBoundaries;
        $this->unconfirmedFences = [];
        $this->unconfirmedBoundaries = new SplMinHeap();
        $this->outboundSegments = new SplQueue();
        $this->replay = new SplQueue();
        $this->unguaranteed = new SplQueue();
        $this->control = new SplQueue();
        $this->uploads = new SplQueue();
        $this->continuation = null;
        $this->deferredRanges = 0;
        $this->ordinaryOutboundBytes = 0;
        $this->server->startPeerCleanup(function () use ($queues, &$pending, $boundaries): bool {
            $queue = array_find($queues, static fn (SplQueue $queue): bool => !$queue->isEmpty());
            $boundary = null;
            if ($queue === null) {
                if ($boundaries->isEmpty()) {
                    return false;
                }
                $boundary = $boundaries->top();
                $queue = $pending[$boundary];
            }
            if (!$queue->isEmpty()) {
                $segment = $queue->dequeue();
                $end = $segment->endPosition;
                $released = $segment->remainingBytes + ($segment instanceof PeerWriteSpan ? $segment->skipped : 0);
                unset($segment);
                $this->retireBytes($end, $released);
            }
            if ($boundary !== null && $queue->isEmpty()) {
                unset($pending[$boundary]);
                $boundaries->extract();
            }
            return $pending !== [] || array_any($queues, static fn (SplQueue $queue): bool => !$queue->isEmpty());
        });
    }

    /**
     * Routes a parsed frame to its handler.
     *
     * @param PeerDTO $frame Parsed peer frame that can dispatch on the connection
     * @throws PeerTransportException When the frame is out of sequence or of an unknown type
     * @throws RandomException When peer activation cannot obtain entropy
     * @throws ClusterException When the local leadership claim cannot be published
     */
    private function handleFrame(PeerDTO $frame): void
    {
        match (true) {
            $frame instanceof PeerHelloDTO => $this->onHello($frame),
            $frame instanceof PeerWelcomeDTO => $this->onWelcome($frame),
            $frame instanceof PeerResumeConfirmDTO => $this->onResumeConfirm($frame),
            $frame instanceof PeerResumeDecisionDTO => $this->onResumeDecision($frame),
            $frame instanceof PeerFreezePartDTO => $this->onFreezePart($frame),
            $frame instanceof PeerRequestVoteDTO => $this->onRequestVote($frame),
            $frame instanceof PeerVoteReplyDTO => $this->onVoteReply($frame),
            $frame instanceof PeerHeartbeatDTO => $this->onHeartbeat($frame),
            $frame instanceof PeerSignalDTO => $this->server->onSignalReceived($this, $frame),
            $frame instanceof PeerUploadReserveDTO, $frame instanceof PeerUploadGrantedDTO,
            $frame instanceof PeerUploadAcceptedDTO, $frame instanceof PeerUploadReleaseDTO => $this->onUploadControl($frame),
            $frame instanceof PeerRtSyncStreamDTO => $this->onRtSyncStream($frame),
            $frame instanceof PeerRtSnapshotQueryDTO => $this->onRtSnapshotQuery($frame),
            $frame instanceof PeerRtSnapshotRequestDTO => $this->onRtSnapshotRequest($frame),
            $frame instanceof PeerClientSignalDTO => $this->onClientSignal($frame),
            $frame instanceof PeerClientFanoutDTO => $this->onClientFanout($frame),
            $frame instanceof PeerHttpReplyDTO => $this->onHttpReply($frame),
            $frame instanceof PeerProtectedModeNodeReportDTO => $this->onProtectedModeNodeReport($frame),
            $frame instanceof PeerDbReHydrateDTO => $this->onDbReHydrate($frame),
            $frame instanceof PeerDbReHydratedDTO => $this->onDbReHydrated($frame),
            $frame instanceof PeerPingDTO => $this->onPing($frame),
            $frame instanceof PeerPongDTO => $this->onPong(),
            $frame instanceof PeerClockProbeDTO => $this->onClockProbe($frame),
            $frame instanceof PeerClockReplyDTO => $this->onClockReply($frame),
            default => throw new PeerTransportException('Unexpected peer frame type: ' . $frame->getType()),
        };
    }

    /**
     * Captures the live session claim when a TLS-ready dial can send hello.
     *
     * @throws RandomException When hello admission cannot obtain entropy
     */
    private function queueHelloWhenReady(): void
    {
        if (!$this->helloPending || $this->shouldClose || $this->socket === null || $this->sessionEnded()
            || $this->transport->needsHandshake() || $this->transport->isEndOfStream()) {
            return;
        }

        $nodeId = $this->server->dialedNodeId($this);
        if ($nodeId !== null && $this->server->shouldWaitToClaimSession($this, $nodeId)) {
            return;
        }

        $this->helloPending = false;
        $this->helloStarted = true;
        try {
            $this->claimedSession = $this->server->sessionClaimFor($nodeId);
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
            limits: $this->handshakeLimits,
            address: $entry->address,
            knownTerm: $this->server->localKnownTerm(),
            voting: $this->server->localVoting(),
            session: $this->claimedSession,
        ));
    }

    /**
     * Accepting side: checks the certificate, markers and byte limits before registering a candidate.
     * A kept fresh candidate activates behind its welcome. A kept resume waits for the dialer's confirmation.
     * A refused candidate closes once the welcome is written.
     *
     * @param PeerHelloDTO $hello Incoming hello frame
     * @throws PeerTransportException When a hello is unexpected, the certificate names a different node,
     *                                the peer's markers differ, or the refused welcome cannot name a session
     * @throws RandomException When peer activation cannot obtain entropy
     * @throws HilosException When activation or liveness scheduling fails
     */
    private function onHello(PeerHelloDTO $hello): void
    {
        $refusal = $this->helloLimitsRefusal($hello);
        if ($refusal !== null) {
            Logger::warning("Peer link refused: {$refusal}");
            $this->server->recordHandshakeRefusal($hello->nodeId, $refusal);
            $this->sendRejectedWelcome($hello);
            return;
        }

        $remote = NodeIdentity::of($hello->nodeId, $hello->name, $hello->role, $hello->capabilities, $hello->address);
        $this->remoteStart = $hello->start;
        try {
            $this->server->registerCandidate($this, $remote);
        } catch (PeerTransportException) {
            // A losing dial still learns which certified seed it reached.
            $this->sendRejectedWelcome($hello);
            return;
        }
        $this->candidateIdentity = $remote;
        $this->remoteKnownTerm = $hello->knownTerm;
        $this->remoteVoting = $hello->voting;
        $this->sessionPlan = $this->server->planAcceptedSession($hello->nodeId, $hello->start, $hello->session);
        $offer = $this->sessionPlan->resume
            ? $this->server->sessionClaimFor($hello->nodeId)
            : new PeerHandshakeSession($this->sessionPlan->id, 0);
        $keepNew = $this->server->shouldKeepCandidate($this, $remote->nodeId);
        $this->sendWelcome($offer, $keepNew);
        if (!$keepNew) {
            $this->discardAsDuplicate();
        } elseif (!$this->sessionPlan->resume) {
            $this->server->activateCandidate($this, $remote);
        }
    }

    /**
     * @param PeerHelloDTO $hello Incoming hello frame
     * @return ?string Directional limits refusal, or null when the hello passes the link checks
     * @throws PeerTransportException When the hello is unexpected or its certificate or markers differ
     */
    private function helloLimitsRefusal(PeerHelloDTO $hello): ?string
    {
        if ($this->dialer || $this->candidateIdentity !== null || $this->remoteIdentity !== null) {
            throw new PeerTransportException('Unexpected peer hello');
        }

        $this->requireCertifiedAs($hello->nodeId);
        $this->requireSameMarkers($hello);
        return $this->limitsRefusal($hello);
    }

    /**
     * Names a temporary session in the refused welcome, then drains the reply before closing.
     *
     * @param PeerHelloDTO $hello Certified hello this link refuses
     * @throws PeerTransportException When the temporary session offer is malformed
     */
    private function sendRejectedWelcome(PeerHelloDTO $hello): void
    {
        $fresh = $this->server->planAcceptedSession($hello->nodeId, $hello->start, null);
        $this->sendWelcome(new PeerHandshakeSession($fresh->id, 0), keepNew: false);
        $this->stopReading();
        $this->closeOnceWritten();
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
            limits: $this->handshakeLimits,
            keepNew: $keepNew,
            address: $entry->address,
            knownTerm: $this->server->localKnownTerm(),
            voting: $this->server->localVoting(),
            session: $offer,
        ));
    }

    /**
     * Dialing side: certifies the welcome and checks the byte limits before naming the seed.
     * A kept candidate that passes the local tie-break activates on a fresh offer or confirms a resume offer.
     *
     * @param PeerWelcomeDTO $welcome Incoming welcome frame
     * @throws PeerTransportException When a welcome is unexpected, the certificate names a different node,
     *                                the markers or limits are incompatible, or the session offer is invalid
     * @throws RandomException When peer activation cannot obtain entropy
     * @throws HilosException When activation or liveness scheduling fails
     */
    private function onWelcome(PeerWelcomeDTO $welcome): void
    {
        if (!$this->dialer || $this->welcomed || $this->remoteIdentity !== null) {
            throw new PeerTransportException('Unexpected peer welcome');
        }

        $this->requireCertifiedAs($welcome->nodeId);
        $this->requireSameMarkers($welcome);
        $refusal = $this->limitsRefusal($welcome);
        if ($refusal !== null) {
            $this->server->recordHandshakeRefusal($welcome->nodeId, $refusal);
            throw new PeerTransportException($refusal);
        }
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
        $this->remoteVoting = $welcome->voting;
        if ($this->server->candidateGivesWay($this, $remote->nodeId)) {
            $this->giveWay();
            return;
        }
        $this->server->registerCandidate($this, $remote);
        $this->candidateIdentity = $remote;
        if ($this->sessionPlan->resume) {
            if ($this->server->shouldKeepCandidate($this, $remote->nodeId)) {
                $this->sendFrame(new PeerResumeConfirmDTO($this->sessionPlan->id));
            } else {
                $this->discardAsDuplicate();
            }
            return;
        }
        $this->server->activateCandidate($this, $remote);
    }

    /**
     * @param PeerResumeConfirmDTO $confirm Dialer's acceptance of this link's offer
     * @throws PeerTransportException When the confirmation does not belong to the awaited resume
     * @throws HilosException When activation or liveness scheduling fails
     * @throws RandomException When decision admission or activation cannot obtain entropy
     */
    private function onResumeConfirm(PeerResumeConfirmDTO $confirm): void
    {
        if ($this->remoteIdentity !== null || ($this->resumeFallback !== null && $this->sessionPlan?->id === $confirm->sessionId)) {
            return;
        }
        $remote = $this->candidateIdentity;
        if ($this->dialer || $remote === null || $this->resumeFallback !== null
            || !$this->sessionPlan?->resume || $this->sessionPlan->id !== $confirm->sessionId) {
            throw new PeerTransportException('Unexpected peer resume confirmation');
        }

        $accepted = $this->server->shouldKeepCandidate($this, $remote->nodeId);
        if ($accepted) {
            $this->armLiveness(activating: true);
        }
        $this->sendFrame(new PeerResumeDecisionDTO($confirm->sessionId, $accepted));
        if (!$accepted) {
            $this->discardAsDuplicate();
            return;
        }
        // The decision is ahead of replay and all output admitted by activation. Keep the existing
        // writer until its close or traffic on this link establishes that it is safe to switch.
        $this->resumeFallback = $this->server->resumeFallbackFor($remote->nodeId);
        if ($this->resumeFallback === null) {
            $this->server->activateCandidate($this, $remote);
        }
    }

    /**
     * @param PeerResumeDecisionDTO $decision Acceptor's answer to this link's confirmation
     * @throws PeerTransportException When the decision does not belong to the awaited resume
     * @throws HilosException When activation or liveness scheduling fails
     * @throws RandomException When activation cannot obtain entropy
     */
    private function onResumeDecision(PeerResumeDecisionDTO $decision): void
    {
        if ($this->remoteIdentity !== null) {
            return;
        }
        $remote = $this->candidateIdentity;
        if (!$this->dialer || $remote === null || !$this->sessionPlan?->resume || $this->sessionPlan->id !== $decision->sessionId) {
            throw new PeerTransportException('Unexpected peer resume decision');
        }

        if ($decision->accepted) {
            $this->server->activateCandidate($this, $remote);
        } else {
            $this->discardAsDuplicate();
        }
    }

    /**
     * @throws PeerTransportException When the link lost the candidate slot before the hand-over
     * @throws HilosException When activation or liveness scheduling fails
     * @throws RandomException When activation cannot obtain entropy
     */
    private function completeOfferedResume(): void
    {
        $this->resumeFallback = null;
        $this->server->activateCandidate($this, $this->candidateIdentity);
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
        $this->retireNodeReportRead();
        $this->stopReading();
        $this->armLiveness();
    }

    /**
     * @param PeerFreezePartDTO $frame One numbered part from the authenticated peer
     * @throws PeerTransportException When the peer is not active
     * @throws HilosException When the session cannot accept or refuse the part
     * @throws RandomException When a peer callback encounters an entropy refusal
     */
    private function onFreezePart(PeerFreezePartDTO $frame): void
    {
        $this->requireHandshaked(PeerFreezePartDTO::MESSAGE_TYPE);
        $this->server->onFreezePartReceived($this, $frame);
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
        $this->server->onRequestVote($frame, $this);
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
        $this->server->onVoteReply($frame, $this);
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
        $this->server->onHeartbeat($frame, $this);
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
     * Both ends check the dialer's direction first so they name the same refusal.
     *
     * @param PeerHandshakeDTO $frame Handshake from the certified peer
     * @return ?string Directional diagnosis at this node, or null when both directions fit
     */
    private function limitsRefusal(PeerHandshakeDTO $frame): ?string
    {
        $localId = $this->localIdentity->nodeId;
        $refusal = $this->dialer
            ? self::directionalLimitsRefusal($localId, $this->handshakeLimits, $frame->nodeId, $frame->limits)
                ?? self::directionalLimitsRefusal($frame->nodeId, $frame->limits, $localId, $this->handshakeLimits)
            : self::directionalLimitsRefusal($frame->nodeId, $frame->limits, $localId, $this->handshakeLimits)
                ?? self::directionalLimitsRefusal($localId, $this->handshakeLimits, $frame->nodeId, $frame->limits);

        return $refusal === null ? null : "Incompatible peer limits at node {$localId}: {$refusal}";
    }

    /**
     * @param string $senderId Sending node
     * @param PeerHandshakeLimits $sender Sender's effective limits
     * @param string $receiverId Receiving node
     * @param PeerHandshakeLimits $receiver Receiver's effective limits
     * @return ?string Refusal of the direction, or null when the sender fits the receiver's ceiling
     */
    private static function directionalLimitsRefusal(
        string $senderId,
        PeerHandshakeLimits $sender,
        string $receiverId,
        PeerHandshakeLimits $receiver,
    ): ?string {
        $window = $sender->sessionResendWindowBytes;
        $buffer = $sender->linkWriteBufferMaxBytes;
        $ceiling = $receiver->jsonFrameMaxBytes;
        if ($window <= $ceiling && $buffer <= $ceiling - $window) {
            return null;
        }

        $frameKey = EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name;
        $required = $buffer <= PHP_INT_MAX - $window
            ? "raise {$frameKey} on {$receiverId} to at least " . ($window + $buffer) . ' bytes'
            : "the required {$frameKey} on {$receiverId} exceeds " . PHP_INT_MAX . ' bytes';

        return sprintf(
            '%s -> %s: %s=%d + %s=%d exceeds %s=%d bytes; %s',
            $senderId,
            $receiverId,
            EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name,
            $window,
            EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name,
            $buffer,
            $frameKey,
            $ceiling,
            $required,
        );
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
     * Judged after the certificate name, so the refusal names a node the transport vouched for, and the
     * server remembers it under that name. A hello can be judged twice, and the second refusal is the same.
     * The rule and the words of the refusal are {@see PeerMarkers::refusalFor()}'s.
     *
     * @param PeerHandshakeDTO $frame Handshake frame to check
     * @throws PeerTransportException When a kind either side names is missing on the other or carries another value
     */
    private function requireSameMarkers(PeerHandshakeDTO $frame): void
    {
        $refusal = $this->server->localMarkers()->refusalFor($frame->nodeId, $frame->markers);
        if ($refusal !== null) {
            $this->server->recordHandshakeRefusal($frame->nodeId, $refusal);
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
