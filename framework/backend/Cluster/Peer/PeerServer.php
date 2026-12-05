<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\Request\PeerRequests;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Request\PeerSignalDeadlines;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerPendingRequest;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\BaseDTO;
use Hilos\Core\Daemon\PeerPageRelease;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Router\Destination\RemoteAgentDestination;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Closure;
use Generator;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\Master\MasterFailureUnit;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Utils\ClientReadFailureLog;
use Hilos\Core\EventLoop\Exception\NativeEventUnavailableException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Cluster\Exception\PeerTransportException;

use Hilos\Cluster\AgentSignalMesh;
use Hilos\Cluster\ClientMesh;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\ClusterRegistry;
use Hilos\Cluster\Clock\ClusterClock;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\ConsensusInspection;
use Hilos\Cluster\Consensus\ConsensusMesh;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\LocalNodeAnnouncer;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerClientFanoutDTO;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerClockProbeDTO;
use Hilos\Cluster\Peer\DTO\PeerClockReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerCommandReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerConnectionDropDTO;
use Hilos\Cluster\Peer\DTO\PeerConnectionsDeltaDTO;
use Hilos\Cluster\Peer\DTO\PeerConnectionsSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerDbSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerDbReHydratedDTO;
use Hilos\Cluster\Peer\DTO\PeerDbReHydrateDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHandshakeSession;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerFrameOutcome;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionEnd;
use Hilos\Cluster\Peer\Session\PeerSessionOutcomes;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionPlan;
use Hilos\Cluster\Peer\Session\PeerSessionRemainder;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Cluster\Peer\Topic\MembershipTopic;
use Hilos\Cluster\Peer\DTO\PeerGroupLeaveAllDTO;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerHttpReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeEntry;
use Hilos\Cluster\Peer\DTO\PeerPageAccessReassessDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementReportDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementViewDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeCircleDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeDisableDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeEnableDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeLiftDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModePassDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeAdmitDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeProgressDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeSyncedDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeQuiesceDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeQuiescedDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeReadyDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeRefusedDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeRefreezeDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeSettledDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeVerifyDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeWindowDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestVoteDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\PeerRtClaimRefusedDTO;
use Hilos\Cluster\Peer\DTO\PeerRtClaimsDTO;
use Hilos\Cluster\Peer\DTO\PeerRtClaimsQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerRtReplicaOfferDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerSourceInterestAnsweredDTO;
use Hilos\Cluster\Peer\DTO\PeerSourceInterestDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerVoteReplyDTO;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\NodeCapacities;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Cluster\DbSyncMesh;
use Hilos\Cluster\RtClaimMesh;
use Hilos\Cluster\RtSyncMesh;
use Hilos\Cluster\RtSyncSink;
use Hilos\Cluster\PeerSessionInspector;
use Hilos\Cluster\SourceInterestMesh;
use Hilos\Cluster\Tls\ClusterTlsConfig;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Daemon\AgentRestartDoor;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\SignalHoldIndex;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException as SessionLogicException;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Cluster\Connections\ClusterAcceptKey;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Source\Interest\SourceReaderMap;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\DbReHydrateSignalData;
use Hilos\Core\Sync\DTO\SyncSignalDataInterface;
use Hilos\Core\Sync\DTO\RtSyncSignalDataInterface;
use Hilos\Database\ReHydrateBarrierSink;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Files\Upload\UploadMemoryMaster;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use Hilos\HilosException;
use Hilos\ProtectedMode\ClusterProtectedMode;
use Hilos\ProtectedMode\DaemonProtectedModeExecutor;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\ProtectedModeCoordinator;
use Hilos\ProtectedMode\ProtectedModeMesh;
use Hilos\ProtectedMode\ProtectedModeNodesCollector;
use Hilos\ProtectedMode\ProtectedModeQuiesceRoster;
use Hilos\ProtectedMode\ProtectedModeSyncScheduler;
use Hilos\ProtectedMode\VerifierCircleSnapshot;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\TruthSource\RtReplicaConfirmation;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\Runtime\Stream\RtSyncStreamSnapshot;
use Hilos\Socket\Client\ClientInterface;
use Hilos\Socket\Server\AbstractTlsServer;
use Hilos\Socket\SocketException;
use Hilos\Socket\Exception\SocketTlsHandshakeException;
use Hilos\Socket\Transport\TlsSocketTransport;
use Hilos\Socket\Transport\TlsContext;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Logger;
use LogicException;
use SplQueue;
use WeakReference;
use Random\RandomException;
use Throwable;
use WeakMap;

/**
 * Inter-daemon peer transport: accepts peer links and dials out to form the mesh.
 *
 * Runs beside the worker and command servers on the daemon master loop. It
 * accepts inbound peer links from other nodes and dials on readiness and each
 * target's own deadline to form direct links: the configured seeds to join an
 * existing cluster, and — driven by a {@see ConnectionPolicy}, full mesh by
 * default — every peer learned through gossip, so two nodes that only know each
 * other transitively still raise a direct link. Both directions become framed
 * {@see PeerLink} connections that exchange hello/welcome before gossip membership; the
 * accepting node decides on the hello which of two links to a peer is kept, and the welcome carries it.
 * A replacement moves no RT stream: the stream and the frames waiting behind its writes are the node
 * session's ({@see PeerNodeSession}), and its new writer carries them on from the same place; bytes still
 * queued on the old socket are dropped, and the session sends its numbered frames again on the new one
 * ({@see PeerLink::markReplaced()}).
 * Every socket operation here is non-blocking, so the master
 * loop is never stalled. The server owns the membership side effects: it merges
 * peer entries into the master registry and publishes first-hand membership so every
 * node's registry converges. Gossip carries membership only - which nodes exist,
 * their role, capabilities and address; whether a node is online is taken from
 * this node's own handshake and session with it and from nothing else (HIL-1059). Knowing a peer
 * (registry + gossip) stays separate from dialing one (the policy): a later
 * partial-mesh is a policy swap alone.
 *
 * On a clustered master the server also hosts the {@see ClusterCoordinator}: it
 * builds it at start, drives its tick each onTick, routes the consensus frames
 * (request-vote, vote-reply, heartbeat) into it, and serves as its
 * {@see ConsensusMesh} — the registry's liveness, which is this node's own sessions,
 * as the view of who is up, and the live links as an outbound channel. A slave
 * keeps no coordinator.
 *
 * Every link, accepted or dialed, is mutual TLS verified against the cluster's authorities, and
 * the name in the peer's certificate binds the hello/welcome handshake (HIL-1034).
 *
 * @extends AbstractTlsServer<PeerLink>
 */
final class PeerServer extends AbstractTlsServer implements
    LocalNodeAnnouncer,
    ConsensusMesh,
    PlacementMesh,
    ProtectedModeMesh,
    RtClaimMesh,
    RtSyncMesh,
    DbSyncMesh,
    SourceInterestMesh,
    ClientMesh,
    AgentSignalMesh,
    PeerSessionInspector
{
    /** @var float Seconds to wait before retrying a failed or dropped seed dial */
    private const float DIAL_RETRY_INTERVAL_SEC = 5.0;

    /** @var float Seconds a non-blocking connect may stay pending before it is abandoned */
    private const float CONNECT_TIMEOUT_SEC = 5.0;

    /** @var float Repair interval for full diagnostic reports, independent of browser subscriptions */
    private const float PROTECTED_MODE_NODE_REPORT_INTERVAL_SEC = 5.0;

    /** @var int Random bytes drawn for the local start */
    private const int START_BYTES = 8;

    /** Random bytes in a new session id minted by this acceptor. */
    private const int SESSION_ID_BYTES = 8;

    /** @var NodeIdentity Local node identity announced to peers */
    private NodeIdentity $localIdentity;

    private readonly MembershipTopic $membershipTopic;
    private ?MembershipLeadership $membershipLeadership = null;
    /** Exact recipient while the current topic frame takes its turn on this master's stack. */
    private ?PeerNodeSession $membershipRecipient = null;

    /**
     * One start per master process, which creates one peer server.
     * The certificate authenticates the node. The start only needs to avoid collisions between launches of that node.
     */
    private readonly string $localStart;

    /** @var list<PeerAddress> Seed peers to dial on join */
    private array $seeds;

    /** @var ClusterTlsConfig This node's certificate and the authorities it trusts, for both sides of a link */
    private ClusterTlsConfig $tls;

    private TlsContext $dialingContext;

    /** @var PeerMarkers What this node reads that every node must share, named on every handshake */
    private PeerMarkers $localMarkers;

    /** @var ConnectionPolicy Decides which known peers to dial a direct link to */
    private ConnectionPolicy $connectionPolicy;

    /** @var array<int, PeerDial> Per-seed dial state, indexed by seed list position */
    private array $seedDials = [];

    /** @var array<string, PeerDial> Dial-on-learn state for gossip-learned peers, keyed by node id */
    private array $peerDials = [];

    /** The master's existing base; dial handles and deadlines are private to this process. */
    private ?EventLoop $dialLoop = null;

    private ?ReadyWork $dialReconcileReady = null;

    /** @var array<string, ClusterNode> Initial or reload facts awaiting one bounded policy decision each */
    private array $pendingDialNodes = [];

    /** @var array<string, PeerLink> One application-frame route per remote node */
    private array $activeLinks = [];

    /** @var ?WeakMap<PeerLink, int> Exact accepted/dialed roster slots, private to this server */
    private ?WeakMap $peerSlots = null;

    /** @var ?SplQueue<Generator<int, void>> Broadcasts captured only during one synchronous announcement hook */
    private ?SplQueue $capturedBroadcasts = null;

    /** @var ?Closure(Closure(SignalDispatch): Generator<int, void>): void Existing master FIFO, absent for standalone servers */
    private ?Closure $sourceInterestDelivery = null;
    /** @var ?Closure(PeerConnectionsSnapshotDTO, Closure(): bool): void Local consumer of complete socket snapshots */
    private ?Closure $connectionsSnapshotSink = null;

    /** @var array<string, array<string, PeerPageRelease>> Navigation releases in admission order per receiving node */
    private array $pageReleases = [];

    /** @var array<string, array<string, string>> Socket key to delivery token and historical node */
    private array $pageReleaseNodes = [];

    /** @var array<string, true> Complete connection lists owed once that node's releases are received */
    private array $deferredConnectionSnapshots = [];
    /** @var ?Closure(RtSyncStreamChannel, ?SignalDispatch): void The master's pass each link's RT stream is pumped on; null pumps at once */
    private ?Closure $rtSyncStreamWake = null;
    /**
     * @var ?Closure(?int, string, list<string>, ?float, ?SignalDispatch): void The master's mark of rows a link's RT stream holds, given
     *      no writing worker - the writer is on the linked node; null marks them in this process alone
     */
    private ?Closure $rtSyncStreamHold = null;

    private ?string $deliveryNodeId = null;

    private ?PeerLink $deliveryLink = null;

    private ?int $deliverySlot = null;

    /** Generation captured with the addressed roster slot. */
    private ?PeerNodeSession $deliverySession = null;

    /** @var array<string, PeerLink> Certified links awaiting activation, one per remote node */
    private array $candidateLinks = [];

    /** @var array<string, PeerNodeSession> Sessions held by this master, indexed by certified node id */
    private array $sessions = [];

    /** @var array<string, array<string, scalar|null>> Last ended session's inspection row per peer */
    private array $endedPeerSessions = [];

    /** @var array<int, PeerNodeSession> Live generations in admission order, including disconnected peers */
    private array $sessionsBySlot = [];
    private int $sessionSequence = 0;
    private ?SignalHoldIndex $sessionIndex = null;

    private PeerCleanup $peerCleanup;
    private readonly PeerSessionOutcomes $sessionOutcomes;
    private readonly PeerRequests $requests;
    private readonly PeerSignalDeadlines $signalDeadlines;
    /** @var ?Closure(PeerDTO): ?Closure Installed by the master that owns the application waiters */
    private ?Closure $prepareRefusal = null;
    public private(set) bool $peerOwnersRetired = false;
    /** The outer manual tick owns the allowance through every observer on its stack. */
    private bool $inManualTick = false;

    /** @var array<string, PeerNodeSession> Physical bindings which may outlive session lookup after silence or overflow */
    private array $readerSessions = [];

    /** @var array<string, PeerLink> Latest agreed candidate waiting on the previous generation's close observers */
    private array $waitingForReaders = [];

    /** @var ?ClusterCoordinator Consensus coordinator, built at start for a master node; null for a slave */
    private ?ClusterCoordinator $coordinator = null;

    /** Exact scheduler owner; the facade leadership slot may be independently replaced. */
    private ?ClusterCoordinator $boundCoordinator = null;

    /** @var ?ClusterPlacement Agent-placement coordinator, built at start on any clustered node; null when no worker executor is registered */
    private ?ClusterPlacement $placement = null;

    /** Exact native owner, independent of the replaceable facade placement slot. */
    private ?ClusterPlacement $boundPlacement = null;

    /** @var ?ClusterClock Master-local clock exchanges, registered at peer startup */
    private ?ClusterClock $clock = null;

    /** @var ?AgentRestartDoor Master receiving peer restart requests */
    private ?AgentRestartDoor $agentRestartDoor = null;

    /** @var ?UploadMemoryMaster The sole master ledger, injected alongside worker/command transports */
    private ?UploadMemoryMaster $uploadMemory = null;

    /** @var ?ProtectedModeCoordinator Protected-mode freeze handler, registered by the leader-orchestration slice; null until then */
    private ?ProtectedModeCoordinator $protectedMode = null;

    /** @var array<string, PeerProtectedModeNodeReportDTO> Master-private inbox, discarded with each working link incarnation */
    private array $protectedModeNodeReports = [];

    /** @var array<string, PeerLink> Working link generations at the last diagnostic send, owned only by this server */
    private array $protectedModeReportLinks = [];

    /** @var ?PeerProtectedModeNodeReportDTO Last local transport snapshot; dies with this peer server */
    private ?PeerProtectedModeNodeReportDTO $lastProtectedModeNodeReport = null;

    /** @var ?float Last diagnostic send time in seconds, null before the first pass */
    private ?float $lastProtectedModeNodeReportAt = null;

    /** @var ?string Last recognized leader, used only to invalidate cached round authority */
    private ?string $protectedModeReportLeaderId = null;

    /** @var ?int Last inspected consensus term, used only to invalidate cached round authority */
    private ?int $protectedModeReportTerm = null;

    /** @var array<string, PeerLink> Connection on which each outstanding slave snapshot was requested */
    private array $protectedModeSyncLinks = [];

    /** @var array<string, string> Request ids paired with the connection above */
    private array $protectedModeSyncIds = [];

    /** @var ?PeerProtectedModeLiftDTO Last outgoing release, compared by identity while an occupied snapshot waits for its turn */
    private ?PeerProtectedModeLiftDTO $lastProtectedModeLift = null;

    /** @var ?PeerLink Current leader connection that supplied the slave's latest snapshot */
    private ?PeerLink $protectedModeSyncLeaderLink = null;

    /** @var ?string Latest incoming request id, tied to the leader connection */
    private ?string $protectedModeIncomingSyncId = null;

    /** @var ?ReHydrateBarrierSink Where node answers to a database re-hydrate announcement are credited */
    private ?ReHydrateBarrierSink $reHydrateBarrier = null;

    /** @var ?WeakMap<DbReHydrateSignalData, PeerNodeSession> Return sessions of local re-hydrate envelopes */
    private ?WeakMap $reHydrateReplySessions = null;

    /**
     * @var SourceReaderMap What RT collections each other node reads, as that node reported it.
     *
     * The node-level twin of the map the daemon master keeps for its workers, and the same class
     * because the two levels of one fan-out ask the same question. This is the half of it that
     * lives out here rather than in the daemon: the answer arrives on a link, and what it decides
     * is whether a frame is worth a hop ({@see broadcastToNodesHolding()}).
     */
    private SourceReaderMap $nodeReaderMap;

    /**
     * @var list<string> RT collections this node last told the mesh it reads.
     *
     * Kept so a peer that handshakes later hears it too. The announcement is a broadcast, so it
     * only ever reaches nodes already linked; a node that joins afterwards would otherwise know
     * nothing of this one's interest and would filter every frame away from it, and nothing would
     * ask again until the interest happened to change.
     */
    private array $announcedRtInterest = [];

    /**
     * @var int Number of the announcement {@see $announcedRtInterest} came with, zero before the first.
     *
     * A frame repeating the announcement on a later link carries it too: what the linked node answers
     * is the number, and the reader waits for the answer to the one that added a collection.
     */
    private int $announcedInterestNumber = 0;

    /**
     * @var list<string> DB collections this node last told the mesh it reads.
     *
     * Kept beside the runtime list above and for the same reason: a peer that handshakes later
     * would otherwise filter every database frame away from this node.
     */
    private array $announcedDbInterest = [];

    /**
     * @param string $host Host to bind the peer listener
     * @param int $port Port to bind the peer listener
     * @param NodeIdentity $localIdentity Local node identity to announce to peers
     * @param list<PeerAddress> $seeds Seed peers to dial on join (empty for a bootstrap node)
     * @param ClusterTlsConfig $tls This node's certificate and the authorities a peer certificate must be signed by
     * @param PeerMarkers $localMarkers This node's markers, named on every handshake and judged against the peer's
     * @param ?ConnectionPolicy $connectionPolicy Policy choosing which known peers to dial; full mesh when null
     * @param ?AgentRestartDoor $agentRestartDoor Master receiving peer restart requests
     * @param ?Closure(): int $requestNowMs UTC milliseconds for peer request deadlines
     */
    public function __construct(
        string $host,
        int $port,
        NodeIdentity $localIdentity,
        array $seeds,
        ClusterTlsConfig $tls,
        PeerMarkers $localMarkers,
        ?ConnectionPolicy $connectionPolicy = null,
        ?AgentRestartDoor $agentRestartDoor = null,
        private readonly ?Closure $requestNowMs = null,
    ) {
        parent::__construct($host, $port, $tls->certificateFile, $tls->trustFile);

        $this->localIdentity = $localIdentity;
        $server = WeakReference::create($this);
        $this->membershipTopic = new MembershipTopic(
            PeerNodeEntry::fromIdentity($localIdentity),
            static fn (PeerNodeSession $held): bool => $server->get()?->isCurrentMembershipSession($held) ?? false,
            static fn (PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, string $json): bool =>
                $server->get()?->sendMembershipFrame($held, $frame, $json) === PeerSendAdmission::Accepted,
        );
        $this->localStart = RandomHelper::hex(self::START_BYTES);
        $this->seeds = $seeds;
        $this->tls = $tls;
        $this->localMarkers = $localMarkers;
        $this->connectionPolicy = $connectionPolicy ?? new FullMeshConnectionPolicy();
        $this->agentRestartDoor = $agentRestartDoor;
        $this->nodeReaderMap = new SourceReaderMap();
        $this->peerCleanup = new PeerCleanup();
        $this->sessionOutcomes = new PeerSessionOutcomes();
        $this->requests = new PeerRequests();
        $this->signalDeadlines = new PeerSignalDeadlines($requestNowMs ?? TimeHelper::nowMs(...));
    }

    /** @param Closure(PeerSessionEnd, PeerFrameOutcome): void $listener Receives one unacknowledged position of its original generation */
    public function onSessionFrameOutcome(Closure $listener): void
    {
        $this->sessionOutcomes->listen($listener);
    }

    /** @param Closure(PeerDTO): ?Closure $prepare Captures the refusal owed if this numbered frame never reaches a writer */
    public function setPeerRefusalFactory(Closure $prepare): void
    {
        $this->prepareRefusal = $prepare;
    }

    /**
     * @param PeerDTO $frame Original frame at packing, before an RT turn can wait
     * @return string|PeerFrameReply|null Type and any waiter of a numbered frame, null for a link-local line
     */
    public function frameSlot(PeerDTO $frame): string|PeerFrameReply|null
    {
        if (!$frame->frameDelivery()->isNumbered()) {
            return null;
        }
        $refuse = $this->prepareRefusal === null ? null : ($this->prepareRefusal)($frame);
        return $refuse === null ? $frame->getType() : new PeerFrameReply($frame->getType(), $refuse);
    }

    /** @return PeerPlacementPrefix Packed ordered turn owned by this master */
    public function newPlacementPrefix(): PeerPlacementPrefix
    {
        return new PeerPlacementPrefix($this->peerCleanup);
    }

    /** @return PeerMixedTurn Single-use packed DTO list for one ordered query */
    public function newMixedTurn(): PeerMixedTurn
    {
        return new PeerMixedTurn($this->peerCleanup);
    }

    /** @param Closure(): bool $step One physical close or discard sharing this master's current allowance */
    public function startPeerCleanup(Closure $step): void
    {
        $failure = null;
        try {
            $this->peerCleanup->start($step);
        } catch (Throwable $raised) {
            $failure = $raised;
        }
        try {
            unset($step);
        } catch (Throwable $raised) {
            $failure ??= $raised;
        }
        if ($this->peerCleanup->terminal) {
            try {
                $this->uploadMemory?->settlePeerTransfers();
            } catch (Throwable $raised) {
                $failure ??= $raised;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @param Closure(): bool $step Releases one socket-owned entry and reports remaining work */
    public function continuePeerCleanup(Closure $step): void
    {
        $this->peerCleanup->schedule($step);
    }

    /** @param Closure(): bool $step Releases one unit of already owned socket data */
    public function discardPeerData(Closure $step): void
    {
        $this->peerCleanup->discard($step);
    }

    /**
     * Preloads both TLS roles before this server starts accepting or dialing.
     *
     * @throws EnvException When the TLS input budget is invalid
     * @throws NativeEventUnavailableException When the required native TLS API is unavailable
     */
    public function prepareTlsContexts(): void
    {
        parent::prepareTlsContexts();
        $this->dialingContext ??= TlsContext::dialing($this->tls->certificateFile, $this->tls->trustFile);
    }

    /**
     * @return array{peerSessions: list<array<string, scalar|null>>, endedPeerSessions: list<array<string, scalar|null>>} Command reply fields
     */
    public function inspectPeerSessions(): array
    {
        $liveSessions = [];
        foreach ($this->sessions as $held) {
            $liveSessions[] = self::peerSessionRow($held, null);
        }

        return [
            ClusterCommandConstants::FIELD_PEER_SESSIONS => $liveSessions,
            ClusterCommandConstants::FIELD_ENDED_PEER_SESSIONS => array_values($this->endedPeerSessions),
        ];
    }

    /**
     * @param string $nodeId Peer whose working link to mark for normal transport closure
     * @return ?string Session id, or null when there is no working link
     */
    public function cutPeerLink(string $nodeId): ?string
    {
        $held = $this->sessions[$nodeId] ?? null;
        $link = $held?->writer();
        if ($link === null) {
            return null;
        }

        $link->markShouldClose();
        return $held->id;
    }

    /**
     * Registers the local-node announcer and peer-session command port, and starts consensus on a master.
     *
     * A clustered master builds its {@see ClusterCoordinator} here and installs it as
     * the leadership seam, so election and quorum results begin flowing the moment
     * the listener is open. A slave installs its membership reader at the same point.
     *
     * @throws ClusterConfigurationException When the master consensus config is missing or invalid
     * @throws EnvException When a consensus or failover env value cannot be read
     * @throws EventLoopException When a native placement deadline cannot be armed
     */
    protected function onStart(): void
    {
        Hilos::$cluster?->registerLocalAnnouncer($this);
        Hilos::$cluster?->registerPeerSessionInspector($this);

        if ($this->localIdentity->role === NodeRole::Master && Hilos::$cluster !== null) {
            $this->coordinator = new ClusterCoordinator(
                ClusterConsensusConfig::fromEnv($this->localIdentity),
                $this,
                Hilos::$cluster->leadershipObserver(),
            );
            Hilos::$cluster->registerLeadership($this->coordinator);
            $this->bindConsensusEventLoop();
        } elseif ($this->localIdentity->role === NodeRole::Slave && Hilos::$cluster !== null) {
            $this->membershipLeadership = new MembershipLeadership();
            Hilos::$cluster->registerLeadership($this->membershipLeadership);
        }

        // Agent placement runs on every clustered node: a master issues placements and
        // tracks them, a data-plane node executes the ones it is handed. The worker server
        // registers itself as the executor before the loop, so it is available here.
        $executor = Hilos::$cluster?->placementExecutor();
        if ($executor !== null) {
            $this->placement = new ClusterPlacement(
                $this->localIdentity->nodeId,
                $this,
                $executor,
                Hilos::$cluster->placementObserver(),
                Hilos::$env[EnvConstants::CLUSTER_FAILOVER_GRACE_MS]->int(),
                Hilos::$env[EnvConstants::CLUSTER_SLAVE_WORK_GRACE_MS]->int(),
                Hilos::$env[EnvConstants::CLUSTER_PLACEMENT_ACK_TIMEOUT_MS]->int(),
                policy: Hilos::$cluster->placementPolicy(),
                restartSink: Hilos::$cluster->placementRestartSink(),
                peerCleanup: $this->peerCleanup,
            );
            Hilos::$cluster->registerPlacement($this->placement);
            $this->reconcilePlacementEventLoop();
            // The placement coordinator doubles as the router's read-only placement lookup, so
            // cross-node signal routing (HIL-180) can ask where a placed agent lives.
            Hilos::$cluster->registerWorkerPlacement($this->placement);
        }

        // Every clustered node builds one protected-mode coordinator: the leader orchestrates the
        // two-phase freeze, a follower reacts to it, and this server is its outbound peer port. It
        // routes the freeze frames here and drives its leader-side role from the daemon's leadership
        // hooks; a node that never mounted the runtime item simply writes nothing.
        if (Hilos::$cluster !== null) {
            $protectedMode = new ClusterProtectedMode(
                $this->localIdentity->nodeId,
                $this,
                new DaemonProtectedModeExecutor(),
            );
            $this->registerProtectedMode($protectedMode);
            // The same object fills both facade slots: it is what an initiator asks for a freeze
            // and what the daemon drives through its leadership transitions.
            Hilos::$cluster->registerProtectedMode($protectedMode);
            Hilos::$cluster->registerProtectedModeLeadership($protectedMode);

            $this->clock = new ClusterClock(function (): array {
                $links = [];
                foreach ($this->linkedNodeIds() as $nodeId) {
                    $link = $this->activeLinkToNode($nodeId);
                    if ($link !== null) {
                        $links[$nodeId] = $link;
                    }
                }
                return $links;
            });
            Hilos::$cluster->registerClock($this->clock);
        }

        Logger::info("Peer server listening as node {$this->localIdentity->nodeId}");
        $this->logDeclaredCapacity();
    }

    /**
     * Writes what capacity this node declares for placed work, or that it declares none and so
     * takes none (HIL-445, HIL-448) — the one place an operator sees which nodes carry work.
     */
    private function logDeclaredCapacity(): void
    {
        $capacities = NodeCapacities::fromTags($this->localIdentity->capabilities)->capacities();
        if ($capacities === []) {
            Logger::info("Node {$this->localIdentity->nodeId} declares no capacity: it accepts no placed work"
                . ' (CLUSTER_NODE_CAPABILITIES has no key=value)');
            return;
        }

        $declared = [];
        foreach ($capacities as $key => $capacity) {
            $declared[] = $key . '=' . (string)$capacity;
        }

        Logger::info("Node {$this->localIdentity->nodeId} declares capacity [" . implode(', ', $declared) . '] and accepts placed work');
    }

    /**
     * Creates the accepting side of an inbound peer link, over TLS that demands the peer's certificate.
     *
     * @param resource $socket Accepted peer socket
     * @return ClientInterface Peer link awaiting a hello
     * @throws EnvException When the socket read buffer env value is missing or invalid
     * @throws SocketTlsHandshakeException When the TLS server has not prepared its certificates
     */
    protected function onCreateClient($socket): ClientInterface
    {
        return new PeerLink($socket, $this, $this->localIdentity, dialer: false, transport: $this->createTransport($socket));
    }

    /**
     * Records membership before a handshake can make the link addressable. Roster slots
     * are never renumbered, and a removed slot cannot authorize a replacement connection.
     *
     * @param ClientInterface $client Newly appended accepted or dialed peer
     */
    protected function attachClient(ClientInterface $client): void
    {
        $slot = array_key_last($this->clients);
        if ($client instanceof PeerLink && $slot !== null && $this->clients[$slot] === $client) {
            $this->peerSlots ??= new WeakMap();
            $this->peerSlots[$client] = $slot;
        }
        parent::attachClient($client);
    }

    /**
     * Get server name for logging.
     *
     * @return string Server name
     */
    public function getServerName(): string
    {
        return 'Peer Server';
    }

    /**
     * Names this node's markers to the links it owns, which send them and judge the peer's by them.
     *
     * @return PeerMarkers Markers read once at the start of the daemon
     */
    public function localMarkers(): PeerMarkers
    {
        return $this->localMarkers;
    }

    /**
     * Reads the accepted name when a handshake is formed, including on links predating a reload.
     * Without a cluster registry, the server keeps the identity supplied at construction.
     *
     * @return string Current accepted local name, or the supplied name when the registry is unavailable
     */
    public function localNodeName(): string
    {
        $registry = $this->registry();
        if ($registry === null) {
            return $this->localIdentity->name;
        }

        return $this->onlineNodeById($registry, $this->localIdentity->nodeId)?->name ?? $this->localIdentity->name;
    }

    /** @return PeerNodeEntry Current first-hand record, with the accepted local name even on a pending link */
    public function localHandshakeEntry(): PeerNodeEntry
    {
        $entry = $this->membershipTopic->localEntry();
        $name = $this->localNodeName();
        $role = $this->localIdentity->role;
        if ($entry->name === $name && $entry->role === $role) {
            return $entry;
        }

        return new PeerNodeEntry($entry->nodeId, $name, $role, $entry->capabilities, $entry->address);
    }

    /** @return string Start announced by every handshake from this master process */
    public function localStart(): string
    {
        return $this->localStart;
    }

    /**
     * Reads the term when forming a hello or welcome.
     *
     * @return int Highest term known to local consensus, membership leadership or placement
     */
    public function localKnownTerm(): int
    {
        return max($this->coordinator?->term() ?? 0, $this->placement?->highestKnownTerm() ?? 0, $this->membershipLeadership?->term() ?? 0);
    }

    /**
     * Services legacy link timers, then only ready consensus work; dials have their own cues.
     *
     * The coordinator dispatches after the links are serviced so any request-vote,
     * vote-reply, or heartbeat that arrived this iteration is already folded in
     * before its ready role duty runs. Registry mutations have already updated quorum.
     *
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws HilosException When native consensus arming or the project's leadership/quorum duties fail
     */
    public function onTick(): void
    {
        $manual = $this->dialLoop === null;
        if (!$manual || $this->inManualTick) {
            $this->servicePeerTick($manual);
            return;
        }
        $this->inManualTick = true;
        try {
            $this->peerCleanup->beginTurn();
            $this->servicePeerTick($manual);
            if ($this->dialLoop === null) {
                $this->sessionOutcomes->advance();
                $this->requests->advance();
            }
        } finally {
            $this->inManualTick = false;
        }
    }

    /**
     * @param bool $manual Whether this tick also services the peer cleanup queue
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws HilosException When a link, consensus or placement duty fails
     */
    private function servicePeerTick(bool $manual): void
    {
        parent::onTick();
        if ($manual && $this->dialLoop === null) {
            $failure = $this->peerCleanup->runPortion(newTurn: false);
            if ($failure !== null) {
                throw $failure;
            }
        }

        $this->bindConsensusEventLoop();
        if ($this->coordinator !== null && $this->registry() === null) {
            $this->coordinator->noteMembershipChanged();
        }
        try {
            $this->coordinator?->dispatchReady();
        } catch (Throwable $failure) {
            $this->coordinator?->detachEventLoop();
            throw $failure;
        }
        try {
            $this->reconcilePlacementEventLoop();
            $this->placement?->dispatchReady();
        } catch (Throwable $failure) {
            $this->placement?->detachEventLoop();
            throw $failure;
        }
        $now = microtime(true);
        if ($this->protectedMode instanceof ProtectedModeSyncScheduler) {
            $this->protectedMode->dispatchSlaveSyncReady();
        }
        $this->tickProtectedModeNodeReports($now);
    }

    /**
     * Announces a planned graceful-leave before the transport begins shutting down.
     *
     * Publishes a membership departure so peers can tell an orderly departure
     * (announced) from a crash (silence) and skip the failover panic. A leaving leader
     * names its most-recently-heard follower as the successor, which campaigns at once
     * on receipt (raft TimeoutNow-style); the frame is fire-and-forget and the ordinary
     * HIL-339 election remains the fallback. Then defers to the base to stop accepting.
     *
     * The node is already leaving. A failed publication, including an entropy refusal, is logged before shutdown continues.
     */
    public function prepareShutdown(): void
    {
        $this->placement?->refusePlacementAskers();
        $successor = $this->coordinator?->amLeader() ? $this->pickDesignatedSuccessor() : null;
        try {
            $this->membershipTopic->publishLeaving($successor);
            Logger::info("Announced graceful leave for node {$this->localIdentity->nodeId}"
                . ($successor !== null ? " with designated successor {$successor}" : ''));
        } catch (ClusterException | RandomException $failure) {
            Logger::warning("Could not announce graceful leave: {$failure->getMessage()}");
        }

        parent::prepareShutdown();
        $this->closePeerWaits();
    }

    /**
     * Wait until everything handed to peers has been written before leaving.
     *
     * Browser closes reach remote agents as CONNECTION_CLOSE and a connection-index delta
     * after the links' write pass. Links remain open until master exit; a peer that stops
     * draining is bounded by the outbound cap or shutdown timeout (HIL-1207).
     *
     * @return bool True once peer writes and pending session outcomes have drained
     */
    public function isReadyToShutdown(): bool
    {
        foreach ($this->sessions as $held) {
            if ($held->leavingPosition !== null && $held->writer() !== null
                && ($held->leavingPosition === 0 || $held->session->admittedThrough() < $held->leavingPosition)) {
                return false;
            }
        }
        return !$this->requests->hasPending() && !$this->sessionOutcomes->hasPending()
            && !array_any($this->clients, static fn(PeerLink $link): bool => $link->hasPendingWrite());
    }

    /**
     * Picks the successor a leaving leader designates: the most-recently-heard online
     * master peer, excluding self.
     *
     * Naming the freshest peer makes it the most likely to be reachable and current.
     * Returns null when no other online master is known, leaving the ordinary election
     * as the sole path to a new leader.
     *
     * @return ?string Successor node id, or null when no online master peer is known
     */
    private function pickDesignatedSuccessor(): ?string
    {
        $registry = $this->registry();
        if ($registry === null) {
            return null;
        }

        $best = null;
        foreach ($registry->snapshot() as $node) {
            if (!$node->online || $node->role !== NodeRole::Master || $node->nodeId === $this->localIdentity->nodeId) {
                continue;
            }

            if ($best === null || $node->lastSeen > $best->lastSeen) {
                $best = $node;
            }
        }

        return $best?->nodeId;
    }

    /**
     * Detach and close every independently owned transport.
     *
     * The first owner failure reaches the caller unchanged after the other safe attempts.
     *
     * @throws SocketException When a transport cannot close
     * @throws HilosException When an owner fails to detach or release its peer state
     */
    public function stop(): void
    {
        $this->peerOwnersRetired = true;
        $this->sessionOutcomes->retire();
        $this->requests->retire();
        $this->signalDeadlines->bind(null);
        $this->preparingShutdown = true;
        $failure = null;
        $loop = $this->dialLoop;
        try {
            $this->closePeerWaits();
            $this->dialLoop = null;
        } catch (Throwable $raised) {
            $failure = $raised;
        }
        foreach ([$this->boundCoordinator, $this->boundPlacement] as $owner) {
            try {
                $owner?->detachEventLoop();
            } catch (Throwable $raised) {
                $failure ??= $raised;
            }
        }
        $this->boundCoordinator = null;
        $this->boundPlacement = null;
        $this->peerCleanup->bind(null);
        foreach ($this->getClients() as $client) {
            try {
                $this->dropClient($client);
            } catch (Throwable $raised) {
                $failure ??= $raised;
            }
        }
        try {
            if ($this->socket !== null) {
                $loop?->unregister($this->socket);
            }
            parent::closeListener();
        } catch (Throwable $raised) {
            $failure ??= $raised;
        }
        try {
            $this->finishPeerCleanup();
        } catch (Throwable $raised) {
            $failure ??= $raised;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Release the master's session and placement roots and settle physically removed outgoing transfers.
     * Every session ends its RT stream here, and nowhere else on the master's way out: the frames still
     * waiting behind the stream's writes are surrendered - no transport is left to carry them - and the
     * waits for its answers end ({@see PeerNodeSession::retire()}).
     *
     * @throws Throwable First failed release after independent cleanup steps have run
     */
    public function finishPeerCleanup(): void
    {
        $this->peerOwnersRetired = true;
        $this->sessionOutcomes->retire();
        $this->requests->retire();
        $this->signalDeadlines->retire();
        $failure = null;
        foreach ([$this->readerSessions, $this->sessions] as $sessions) {
            foreach ($sessions as $session) {
                $discard = $session->takeUnsentTurns();
                if ($discard !== null) {
                    $this->discardPeerData($discard);
                }
                try {
                    $session->retire();
                } catch (Throwable $raised) {
                    $failure ??= $raised;
                }
            }
        }
        $this->sessions = [];
        $this->sessionsBySlot = [];
        $this->sessionIndex = null;
        $this->readerSessions = [];
        $this->waitingForReaders = [];
        $this->candidateLinks = [];
        $this->activeLinks = [];
        $this->placement?->retireStopOrders(terminal: true);
        $settle = $this->uploadMemory === null ? null : $this->uploadMemory->settlePeerTransfers(...);
        try {
            $this->sessionOutcomes->finish();
            $this->peerCleanup->finish($settle);
        } finally {
            if ($failure !== null) {
                throw $failure;
            }
        }
    }

    /** Terminal entrance retirement also cancels dial watches before closing their raw sockets. */
    public function closeListener(): void
    {
        $this->peerOwnersRetired = true;
        $this->sessionOutcomes->retire();
        $this->requests->retire();
        $this->signalDeadlines->bind(null);
        $this->preparingShutdown = true;
        try {
            $this->closePeerWaits();
        } catch (Throwable $failure) {
            // The master's listener watch has already been removed.
        }
        try {
            parent::closeListener();
        } catch (Throwable $raised) {
            $failure ??= $raised;
        }
        if (isset($failure)) {
            throw $failure;
        }
    }

    /**
     * Binds dial work and disconnected sessions to the same base as accepted and promoted peer links.
     * Initial membership and seeds are reconciled once, never from the master tick.
     *
     * @param EventLoop $loop Master's existing event loop
     * @throws EventLoopException When a session or placement deadline cannot be armed
     * @throws EnvException When early placement-view authority configuration cannot be read
     */
    public function attachEventLoop(EventLoop $loop): void
    {
        if ($this->preparingShutdown) {
            return;
        }
        if ($this->dialLoop === $loop) {
            $this->bindConsensusEventLoop();
            $this->reconcilePlacementEventLoop();
            if ($this->protectedMode instanceof ProtectedModeSyncScheduler) {
                $this->protectedMode->attachSlaveSyncEventLoop($loop);
            }
            return;
        }

        $this->detachEventLoop();
        $this->dialLoop = $loop;
        $this->peerCleanup->bind($loop);
        $this->sessionOutcomes->bind($loop);
        $this->requests->bind($loop);
        $this->signalDeadlines->bind($loop);
        foreach ($this->sessions as $held) {
            $this->armDisconnectTimer($held);
        }
        $this->bindConsensusEventLoop();
        $this->reconcilePlacementEventLoop();
        if ($this->protectedMode instanceof ProtectedModeSyncScheduler) {
            $this->protectedMode->attachSlaveSyncEventLoop($loop);
        }
        $this->dialReconcileReady = $loop->createReadyWork($this->advanceDialReconcile(...));
        foreach ($this->seeds as $index => $seed) {
            $this->seedDials[$index] ??= new PeerDial($seed);
        }
        $this->reconcilePeerDials();
        foreach ($this->allDials() as $dial) {
            $this->bindDial($dial);
            if ($dial->connecting && $dial->socket !== null) {
                $this->watchConnectingDial($dial);
            }
            $dial->ready->markReady();
        }
    }

    /** Releases exact peer owners before base cleanup; established links retain their lifecycle. */
    public function detachEventLoop(): void
    {
        $this->releaseDisconnectTimers(keepDeadline: true);
        $this->sessionOutcomes->bind(null);
        $this->requests->bind(null);
        $this->signalDeadlines->bind(null);
        $this->boundCoordinator?->detachEventLoop();
        $this->boundCoordinator = null;
        $this->boundPlacement?->detachEventLoop();
        $this->boundPlacement = null;
        if ($this->protectedMode instanceof ProtectedModeSyncScheduler) {
            $this->protectedMode->detachSlaveSyncEventLoop();
        }
        $this->releaseDialWork();
        $this->peerCleanup->bind(null);
        $this->dialLoop = null;
    }

    /** @return bool Consensus duty to dispatch before the master waits */
    public function hasConsensusReadyWork(): bool
    {
        return $this->coordinator?->hasReadyWork() ?? false;
    }

    /** @return bool Placement work to dispatch before waiting; pending reports or future timers sleep */
    public function hasPlacementReadyWork(): bool
    {
        return $this->placement?->hasReadyWork() ?? false;
    }

    /**
     * Reconciles the exact current owner and early-view authority before guarded work or wait.
     * Shutdown drain keeps existing duties without binding a new owner or renewing its waits.
     *
     * @throws EventLoopException When an original placement deadline cannot be armed
     * @throws EnvException When early-view authority configuration cannot be read
     */
    public function reconcilePlacementEventLoop(): void
    {
        if (!$this->preparingShutdown && $this->dialLoop !== null) {
            if ($this->boundPlacement !== $this->placement) {
                $this->boundPlacement?->detachEventLoop();
                $this->boundPlacement = $this->placement;
            }
            $this->boundPlacement?->attachEventLoop($this->dialLoop);
        }
        $this->placement?->reconcileAuthority();
    }

    /** Reconciles the private current owner, including late creation and same-base replacement. */
    private function bindConsensusEventLoop(): void
    {
        if ($this->preparingShutdown || $this->dialLoop === null) {
            return;
        }
        if ($this->boundCoordinator !== $this->coordinator) {
            $this->boundCoordinator?->detachEventLoop();
            $this->boundCoordinator = $this->coordinator;
        }
        $this->boundCoordinator?->attachEventLoop($this->dialLoop);
    }

    /** @param bool $closeSockets Whether this is the end of the dial lifetime on its original base */
    private function releaseDialWork(bool $closeSockets = false): void
    {
        $this->dialReconcileReady?->close();
        $this->dialReconcileReady = null;
        $this->pendingDialNodes = [];
        $failure = null;
        foreach ($this->allDials() as $dial) {
            try {
                if ($closeSockets) {
                    $this->clearConnectingDial($dial);
                } else {
                    $this->cancelDialWait($dial);
                }
                $dial->ready?->close();
                $dial->ready = null;
            } catch (Throwable $raised) {
                $failure ??= $raised;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** Releases disconnected session timers and dial cues before closing pending sockets. */
    private function closePeerWaits(): void
    {
        $this->releaseDisconnectTimers(keepDeadline: false);
        $failure = null;
        try {
            $this->releaseDialWork(closeSockets: true);
        } catch (Throwable $raised) {
            $failure = $raised;
        }
        try {
            if ($this->protectedMode instanceof ProtectedModeSyncScheduler) {
                $this->protectedMode->detachSlaveSyncEventLoop();
            }
        } catch (Throwable $raised) {
            $failure ??= $raised;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @param PeerDial $dial Target whose coalesced owner portion is bound once */
    private function bindDial(PeerDial $dial): void
    {
        if ($this->preparingShutdown || $this->dialLoop === null || $dial->ready !== null) {
            return;
        }
        $dial->ready = $this->dialLoop->createReadyWork(fn() => $this->runDialReady($dial));
    }

    /**
     * Contains a target's failure while preserving the node-wide entropy refusal.
     *
     * @param PeerDial $dial Ready target, never the whole registry
     * @throws RandomException When the secure source refuses the peer handshake
     */
    private function runDialReady(PeerDial $dial): void
    {
        if ($this->preparingShutdown) {
            return;
        }
        try {
            $this->driveDial($dial, self::monotonicNow());
        } catch (RandomException $exception) {
            $this->discardFailedDial($dial);
            throw $exception;
        } catch (Throwable $exception) {
            ClientReadFailureLog::write(
                $this->getServerName(),
                ClientReadFailureLog::READER_EVENT_LOOP,
                $exception,
                hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND,
            );
            $this->reportContainedFailure(new ContainedFailure(
                MasterFailureUnit::CONNECTION,
                $this->getServerName() . ' ' . $dial->address->toString(),
                $exception,
            ));
            $this->discardFailedDial($dial);
        }
    }

    /** @param PeerDial $dial Failed target whose socket or promoted client still has one owner */
    private function discardFailedDial(PeerDial $dial): void
    {
        if ($dial->link !== null) {
            try {
                $this->dropClient($dial->link);
            } catch (Throwable) {
                // The original failure remains the one reported by the owner guard.
            }
            return;
        }
        $this->abortDial($dial, self::monotonicNow());
    }

    /** @return float Monotonic seconds used for process-local peer deadlines */
    private static function monotonicNow(): float
    {
        return hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }

    /**
     * Turns membership knowledge into dial intent for the mesh.
     *
     * Reads the master registry — the source of truth for who is in the cluster —
     * and, for every known node the {@see ConnectionPolicy} selects, lazily opens a
     * dial toward its advertised address keyed by node id. This is the single point
     * where knowing a peer becomes dialing it, so a partial-mesh topology is a
     * policy swap here and nothing else; the registry and gossip stay untouched.
     * The node id is stamped on the dial up front so an inbound link to the same
     * peer suppresses the outbound dial through {@see driveDial()}. A peer with no
     * advertised address is left to reach us inbound. When a known peer re-handshakes
     * on a changed address (a restart on a new port, a NAT/DHCP change), its dial is
     * refreshed in place through {@see refreshPeerDial()} so the stale endpoint is not
     * dialed forever.
     */
    private function reconcilePeerDials(): void
    {
        $registry = $this->registry();
        if ($registry === null) {
            return;
        }

        foreach ($registry->snapshot() as $node) {
            if ($this->dialReconcileReady === null) {
                // Isolated fixtures may inspect policy selection without opening a native loop.
                $this->reconcilePeerDial($node);
            } else {
                $this->pendingDialNodes[$node->nodeId] = $node;
            }
        }
        if ($this->pendingDialNodes !== []) {
            $this->dialReconcileReady->markReady();
        }
    }

    /** Consumes one initial/reload fact; newer direct facts remove their queued predecessor. */
    private function advanceDialReconcile(): void
    {
        $nodeId = key($this->pendingDialNodes);
        if ($nodeId === null || $this->preparingShutdown) {
            return;
        }
        $this->reconcilePeerDial($this->pendingDialNodes[$nodeId]);
        if ($this->pendingDialNodes !== []) {
            $this->dialReconcileReady?->markReady();
        }
    }

    /** @param ClusterNode $node Changed membership fact, or one entry of the initial snapshot */
    private function reconcilePeerDial(ClusterNode $node): void
    {
        unset($this->pendingDialNodes[$node->nodeId]);
        if ($this->preparingShutdown || $node->address === null) {
            return;
        }

        $dial = $this->peerDials[$node->nodeId] ?? null;
        if ($dial !== null) {
            if ($dial->address->toString() !== $node->address->toString()) {
                $this->refreshPeerDial($dial, $node->address);
            }
            return;
        }
        if (!$this->connectionPolicy->shouldDial($this->localIdentity, $node)) {
            return;
        }

        $dial = new PeerDial($node->address);
        $dial->remoteNodeId = $node->nodeId;
        $this->peerDials[$node->nodeId] = $dial;
        $this->bindDial($dial);
        $dial->ready?->markReady();
    }

    /**
     * Re-points an existing dial at a peer's new advertised address.
     *
     * An address change is not a failure: any in-flight connect to the old endpoint is
     * torn down and the backoff is cleared so the new address is dialed promptly, while
     * a live established link is left untouched — only its future re-dial target moves.
     *
     * @param PeerDial $dial Dial to re-point
     * @param PeerAddress $address New advertised address to dial
     */
    private function refreshPeerDial(PeerDial $dial, PeerAddress $address): void
    {
        $this->cancelDialWait($dial);
        $dial->address = $address;

        if ($dial->connecting && $dial->socket !== null) {
            socket_close($dial->socket);
            $dial->socket = null;
            $dial->connecting = false;
        }

        $dial->nextAttemptAt = 0.0;
        $dial->ready?->markReady();
    }

    /**
     * Returns every active dial, seed and dial-on-learn alike.
     *
     * @return list<PeerDial> All dials the server is driving
     */
    private function allDials(): array
    {
        return array_merge(array_values($this->seedDials), array_values($this->peerDials));
    }

    /**
     * Advances one target on a link fact, WRITE readiness, or its own deadline.
     *
     * @param PeerDial $dial Seed dial state
     * @param float $now Current monotonic seconds
     */
    private function driveDial(PeerDial $dial, float $now): void
    {
        if ($this->preparingShutdown) {
            return;
        }
        // Our own dialed link is still alive (handshaking or established): leave it be.
        // A link discarded by the duplicate collapse is marked to close, so it counts as dropped.
        if ($dial->link !== null) {
            if (in_array($dial->link, $this->clients, true) && !$dial->link->shouldClose()) {
                return;
            }
            // TLS came up but this attempt closed before welcome. The peer's log may clarify why.
            if ($dial->link->closedUnwelcomed() && !$dial->unwelcomedReported) {
                Logger::warning(
                    "Peer {$dial->address->host}:{$dial->address->port} closed before welcome; check the peer log",
                );
                $dial->unwelcomedReported = true;
            }
            // A working link that fell is dialed again in this pass: the node's session waits for a resume
            // only the link timeout from its last input, and a retry after the interval would come too late.
            $dial->nextAttemptAt = $dial->linkActivated ? $now : $now + self::DIAL_RETRY_INTERVAL_SEC;
            $dial->linkActivated = false;
            $dial->link = null;
        }

        // The peer at this seed already reaches us over another link (an inbound dial, or the
        // link that won a duplicate collapse): do not open a second connection to the same node.
        if ($dial->remoteNodeId !== null && $this->hasHandshakedLinkToNode($dial->remoteNodeId)) {
            $this->clearConnectingDial($dial);
            return;
        }

        if ($dial->connecting) {
            $this->completeConnectingDial($dial, $now);
            return;
        }

        // One handshake of this node's own to a node at a time. Two dials of this node to the same peer - a seed
        // and the node itself - woken together would both offer the session they hold, and each end would keep
        // the link it read last. This dial waits for the other one's outcome, which wakes it ({@see wakeNodeDials()}).
        if ($dial->remoteNodeId !== null && $this->hasDialInProgressTo($dial->remoteNodeId)) {
            return;
        }

        if ($now >= $dial->nextAttemptAt) {
            $this->beginDial($dial, $now);
        } else {
            $this->armDialDeadline($dial, $dial->nextAttemptAt);
        }
    }

    /**
     * Opens a non-blocking connect to a seed, promoting immediately if it lands.
     *
     * @param PeerDial $dial Seed dial state
     * @param float $now Current monotonic seconds
     */
    private function beginDial(PeerDial $dial, float $now): void
    {
        $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if ($socket === false) {
            $this->abortDial($dial, $now);
            return;
        }

        $this->cancelDialWait($dial);
        $dial->socket = $socket;
        socket_set_nonblock($socket);

        // The pending connect is completed only by WRITE readiness or its own deadline.
        // warning-suppressed: the result is the branch condition, socket_last_error is read below
        if (@socket_connect($socket, $dial->address->host, $dial->address->port)) {
            $this->promoteDial($dial, $socket, $now);
            return;
        }

        $error = socket_last_error($socket);
        if (in_array($error, [SOCKET_EINPROGRESS, SOCKET_EALREADY, SOCKET_EWOULDBLOCK, SOCKET_EINTR], true)) {
            socket_clear_error($socket);
            $dial->socket = $socket;
            $dial->connecting = true;
            $dial->connectStartedAt = $now;
            $this->watchConnectingDial($dial);
            $this->armDialDeadline($dial, $now + self::CONNECT_TIMEOUT_SEC);
            return;
        }

        $this->abortDial($dial, $now);
    }

    /**
     * Completes a ready connect under the target guard; a pending socket never self-queues.
     *
     * @param PeerDial $dial Seed dial state
     * @param float $now Current monotonic seconds
     */
    private function completeConnectingDial(PeerDial $dial, float $now): void
    {
        $socket = $dial->socket;
        if ($socket === null) {
            $dial->connecting = false;
            return;
        }

        if (($now - $dial->connectStartedAt) >= self::CONNECT_TIMEOUT_SEC) {
            $this->abortDial($dial, $now);
            return;
        }

        if (!$dial->connectReady) {
            $this->armDialDeadline($dial, $dial->connectStartedAt + self::CONNECT_TIMEOUT_SEC);
            return;
        }
        $dial->connectReady = false;

        // warning-suppressed: false and the socket errno are checked before interpreting SO_ERROR
        $error = @socket_get_option($socket, SOL_SOCKET, SO_ERROR);
        if ($error === false) {
            $error = socket_last_error($socket);
            if (!in_array($error, [SOCKET_EINTR, SOCKET_EAGAIN, SOCKET_EWOULDBLOCK], true)) {
                $this->abortDial($dial, $now);
                return;
            }
        }
        if (in_array($error, [SOCKET_EINTR, SOCKET_EAGAIN, SOCKET_EWOULDBLOCK, SOCKET_EINPROGRESS, SOCKET_EALREADY], true)) {
            socket_clear_error($socket);
            $this->watchConnectingDial($dial);
            return;
        }
        if ($error !== 0) {
            $this->abortDial($dial, $now);
            return;
        }

        $this->promoteDial($dial, $socket, $now);
    }

    /** @param PeerDial $dial Pending connect whose WRITE notification is consumed once */
    private function watchConnectingDial(PeerDial $dial): void
    {
        if ($this->preparingShutdown || $this->dialLoop === null || $dial->socket === null) {
            return;
        }
        $socket = $dial->socket;
        $generation = $dial->generation;
        $this->dialLoop->registerWrite($socket, function () use ($dial, $socket, $generation): void {
            if ($generation !== $dial->generation || $dial->socket !== $socket) {
                return;
            }
            $this->dialLoop->unregisterWrite($socket);
            $dial->connectReady = true;
            $dial->ready?->markReady();
        });
    }

    /**
     * @param PeerDial $dial Target waiting on one unchanged connect or retry deadline
     * @param float $deadline Absolute monotonic seconds
     */
    private function armDialDeadline(PeerDial $dial, float $deadline): void
    {
        if ($this->preparingShutdown || $this->dialLoop === null) {
            return;
        }
        $generation = $dial->generation;
        $dial->timer ??= $this->dialLoop->createTimer(function () use ($dial, $generation): void {
            if ($generation === $dial->generation) {
                $dial->ready?->markReady();
            }
        });
        $dial->timer->armAt($deadline);
    }

    /** @param PeerDial $dial Target whose old completion facts must not survive a transition */
    private function cancelDialWait(PeerDial $dial): void
    {
        ++$dial->generation;
        if ($dial->socket !== null) {
            $this->dialLoop?->unregisterWrite($dial->socket);
        }
        $dial->timer?->close();
        $dial->timer = null;
        $dial->ready?->cancel();
        $dial->connectReady = false;
    }

    /** @param PeerDial $dial Pending socket whose native ownership is released before close */
    private function clearConnectingDial(PeerDial $dial): void
    {
        $this->cancelDialWait($dial);
        if ($dial->socket !== null) {
            socket_close($dial->socket);
            $dial->socket = null;
        }
        $dial->connecting = false;
    }

    /**
     * Wraps a connected socket in a dialing peer link and starts the handshake.
     *
     * @param PeerDial $dial Seed dial state
     * @param resource|object $socket Connected socket
     * @param float $now Current monotonic seconds
     */
    private function promoteDial(PeerDial $dial, $socket, float $now): void
    {
        $this->cancelDialWait($dial);
        socket_set_nonblock($socket);

        try {
            $link = new PeerLink(
                $socket,
                $this,
                $this->localIdentity,
                dialer: true,
                transport: TlsSocketTransport::dialing($socket, $this->dialingContext),
            );
        } catch (EnvException $e) {
            Logger::error("Failed to open dialed peer link: {$e->getMessage()}");
            $this->abortDial($dial, $now);
            return;
        }

        $dial->socket = null;
        $dial->connecting = false;
        $dial->link = $link;
        $this->addClient($link);
        $this->attachClient($link);
        $link->startHandshake();
        Logger::info($dial->remoteNodeId !== null
            ? "Dialed peer {$dial->remoteNodeId}"
            : "Dialed seed {$dial->address->host}:{$dial->address->port}");
    }

    /**
     * Closes a failed connect socket and schedules a retry.
     *
     * @param PeerDial $dial Seed dial state
     * @param float $now Current monotonic seconds
     */
    private function abortDial(PeerDial $dial, float $now): void
    {
        $this->clearConnectingDial($dial);
        $dial->nextAttemptAt = $now + self::DIAL_RETRY_INTERVAL_SEC;
        if (!$this->preparingShutdown) {
            $this->armDialDeadline($dial, $dial->nextAttemptAt);
            // Another dial of this node to the same peer may be waiting for this attempt's outcome.
            if ($dial->remoteNodeId !== null) {
                $this->wakeNodeDials($dial->remoteNodeId);
            }
        }
    }

    /**
     * Registers the peer and adopts any higher term before placement handles the new link.
     *
     * @param PeerLink $link Link that just completed its handshake
     * @param NodeIdentity $remote Remote node identity learned from the handshake
     * @param bool $adoptKnownTerm False when replacing the writer of an offline peer whose session completed a hand-over
     * @throws PeerTransportException When the placement snapshot metadata is invalid
     * @throws EnvException When the leadership configuration is invalid
     * @throws HilosException When adopting a term or handling a quorum change fails
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function onHandshakeComplete(PeerLink $link, NodeIdentity $remote, bool $adoptKnownTerm = true): void
    {
        $held = $link->nodeSession();
        if ($held !== null && !$this->isCurrentMembershipSession($held, $link)) {
            return;
        }
        $this->activeLinks[$remote->nodeId] = $link;
        $this->wakeNodeDials($remote->nodeId);
        if ($this->protectedMode instanceof ProtectedModeSyncScheduler) {
            $this->protectedMode->noteSlaveSyncChanged();
            if ($held !== null && !$this->isCurrentMembershipSession($held, $link)) {
                return;
            }
        }
        $this->uploadMemory?->onPeerChanged();
        $this->completeHandshake($link, $remote, $held, $adoptKnownTerm);
    }

    /**
     * Completes membership registration and the hand-over for an installed link.
     * A live replacement can repair its link-bound reports even while registration is unavailable.
     *
     * @param PeerLink $link Installed link
     * @param NodeIdentity $remote Certified peer identity
     * @param ?PeerNodeSession $held Exact generation, or null for a direct handshake callback
     * @param bool $adoptKnownTerm Whether to take the peer's term before placement
     * @param bool $replacingWriter Whether a live writer was replaced in this session
     * @throws PeerTransportException When placement or protected mode has invalid snapshot metadata
     * @throws EnvException When the leadership configuration is invalid
     * @throws HilosException When term, membership or a join observer fails
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function completeHandshake(
        PeerLink $link,
        NodeIdentity $remote,
        ?PeerNodeSession $held,
        bool $adoptKnownTerm = true,
        bool $replacingWriter = false,
    ): void {
        if ($held !== null && !$this->isCurrentMembershipSession($held, $link)) {
            return;
        }
        $registry = $this->registry();
        if ($registry === null) {
            if ($replacingWriter) {
                $this->handOverPeerState($link, $remote, $held, full: false, replacingWriter: true);
            }
            return;
        }

        $now = microtime(true);
        $changed = $registry->merge($remote, true, $now);
        // Once accepted, membership and numbered placement belong to the live session across a writer cut.
        $online = $held === null ? null : $this->onlineNodeById($registry, $remote->nodeId);
        $canCompleteJoin = fn (): bool => $held === null || $this->isCurrentMembershipObservation($held, $registry, $online);
        if ($changed) {
            $this->coordinator?->noteMembershipChanged();
            if (!$canCompleteJoin()) {
                return;
            }
            $this->reconcilePeerDial(ClusterNode::fromIdentity($remote, true, $now));
            if (!$canCompleteJoin()) {
                return;
            }
        }

        // Take a higher term first so a leader below it steps down before it queries the peer (HIL-2368).
        if ($adoptKnownTerm) {
            $this->coordinator?->noteTermSeen($link->remoteKnownTerm(), $remote->nodeId);
        }

        if (!$canCompleteJoin()) {
            return;
        }

        // Put the authority query in the peer turn before a join callback can send placement commands.
        $this->placement?->onPeerHandshaked($remote->nodeId);

        if (!$canCompleteJoin()) {
            return;
        }

        if ($changed) {
            Logger::info("Peer joined: {$remote->nodeId} role={$remote->role->value}");
            $this->notifyJoined($remote, $now);
        }

        $this->handOverPeerState($link, $remote, $held, full: true, replacingWriter: $replacingWriter);
    }

    /**
     * Repairs a replacement's link-bound reports and, on a full handshake, hands over the RT state.
     * Only the full path can settle the exact session's database re-read.
     *
     * @param PeerLink $link Writer receiving the transfers
     * @param NodeIdentity $remote Certified peer identity
     * @param ?PeerNodeSession $held Exact generation, or null for a direct handshake callback
     * @param bool $full Whether registration and placement preceded the transfers
     * @param bool $replacingWriter Whether to refresh reports bound to the previous live writer
     * @throws PeerTransportException When the protected mode snapshot is invalid
     * @throws EnvException When the leadership or timeout configuration is invalid
     */
    private function handOverPeerState(PeerLink $link, NodeIdentity $remote, ?PeerNodeSession $held, bool $full, bool $replacingWriter): void
    {
        $isCurrent = fn (): bool => $held === null || $this->isCurrentMembershipSession($held, $link);
        if (!$isCurrent()) {
            return;
        }
        if (!$full) {
            Hilos::$cluster?->clientSignalSink()?->handOverConnections($remote->nodeId);
            if (!$isCurrent()) {
                return;
            }
        }
        if ($full && $remote->role === NodeRole::Slave) {
            $this->protectedMode?->onSlaveConnected($remote->nodeId);
            if (!$isCurrent()) {
                return;
            }
        }

        // A new peer needs the interest announced before it linked. A replacement needs the complete
        // pair even when both halves are empty, because the old writer's queued report loses its route.
        if ($replacingWriter || $this->announcedRtInterest !== [] || $this->announcedDbInterest !== []) {
            $link->sendFrame(new PeerSourceInterestDTO(
                $this->localIdentity->nodeId,
                $this->announcedRtInterest,
                $this->announcedDbInterest,
                $this->announcedInterestNumber,
            ));
            if (!$isCurrent()) {
                return;
            }
        }

        if ($full) {
            // Only the router row thaws here. Replicas stay marked until the owner's hand-over or another holder confirms them.
            Hilos::$cluster?->rtSyncSink()?->noteNodeReachable($remote->nodeId);
            if (!$isCurrent()) {
                return;
            }
            Hilos::$cluster?->rtSyncSink()?->handOverRtSnapshots($remote->nodeId);
            if (!$isCurrent()) {
                return;
            }
            // A holder can answer even when nobody owns the collection (HIL-823). Ask after interest and the owner's hand-over.
            Hilos::$cluster?->rtSyncSink()?->askRtSnapshotsFromNode($remote->nodeId);
            if (!$isCurrent()) {
                return;
            }
        }
        if ($replacingWriter && Hilos::$cluster?->rtClaimSink() !== null) {
            // Our RT hand-over reports our own claims. The peer must report its claims again on this writer.
            $link->sendFrame(new PeerRtClaimsQueryDTO());
            if (!$isCurrent()) {
                return;
            }
        }
        if (!$full) {
            if ($remote->role === NodeRole::Slave) {
                $this->protectedMode?->onSlaveConnected($remote->nodeId);
            }
            return;
        }
        // The peer needs the full socket set, including an empty set, before it can address clients here.
        Hilos::$cluster?->clientSignalSink()?->handOverConnections($remote->nodeId);
        if ($held !== null) {
            $this->reReadIfOwed($held, $link);
        }
    }

    /**
     * Records the peer's node id on the seed dial that owns this link, if any.
     *
     * Inbound links have no dial; for a dialed link this lets the seed recognise
     * the peer later and stop re-dialing it once it is reachable another way.
     *
     * @param PeerLink $link Link that just handshaked
     * @param string $nodeId Remote node id learned from the handshake
     */
    public function stampDialRemote(PeerLink $link, string $nodeId): void
    {
        $dial = $this->dialForLink($link);
        if ($dial !== null) {
            $dial->remoteNodeId = $nodeId;
            // The target took this node's handshake to the end: a series of closes before
            // welcome, if one was running, is over.
            $dial->unwelcomedReported = false;
        }
    }

    /**
     * @param PeerLink $link Dialing link about to send hello
     * @return ?string Known dial target or the transport's verified peer name
     */
    public function dialedNodeId(PeerLink $link): ?string
    {
        return $this->dialForLink($link)?->remoteNodeId ?? $link->certifiedPeerName();
    }

    /**
     * @param ?string $nodeId Certified or previously discovered dial target
     * @return ?PeerHandshakeSession Current receive position to advertise to the peer
     * @throws PeerTransportException If the stored identity or position is malformed
     */
    public function sessionClaimFor(?string $nodeId): ?PeerHandshakeSession
    {
        $held = $nodeId === null ? null : ($this->sessions[$nodeId] ?? null);
        return $held === null ? null : new PeerHandshakeSession($held->id, $held->session->receivedThrough());
    }

    /**
     * @param string $nodeId Certified caller
     * @param string $remoteStart Caller master start
     * @param ?PeerHandshakeSession $claim Session proposed by hello
     * @return PeerSessionPlan Candidate's offer awaiting activation
     */
    public function planAcceptedSession(string $nodeId, string $remoteStart, ?PeerHandshakeSession $claim): PeerSessionPlan
    {
        $held = $this->sessions[$nodeId] ?? null;
        if ($held !== null && $held->remoteStart === $remoteStart && $held->id === $claim?->id) {
            return PeerSessionPlan::resume($held->id, $claim->receivedThrough);
        }
        return PeerSessionPlan::fresh(RandomHelper::hex(self::SESSION_ID_BYTES));
    }

    /**
     * @param string $nodeId Certified acceptor
     * @param string $remoteStart Acceptor master start
     * @param PeerHandshakeSession $offer Session in welcome
     * @param ?PeerHandshakeSession $claimed Claim actually sent on this dial
     * @return PeerSessionPlan Candidate's agreement awaiting activation
     * @throws PeerTransportException If the offer reuses an ended session or claims an unknown position
     */
    public function planDialedSession(
        string $nodeId,
        string $remoteStart,
        PeerHandshakeSession $offer,
        ?PeerHandshakeSession $claimed,
    ): PeerSessionPlan {
        $held = $this->sessions[$nodeId] ?? null;
        if ($held?->id === $offer->id && $held->remoteStart === $remoteStart && $offer->receivedThrough <= $held->session->writtenThrough()) {
            return PeerSessionPlan::resume($held->id, $offer->receivedThrough);
        }
        if ($offer->receivedThrough === 0 && $offer->id !== $claimed?->id && $offer->id !== $held?->id) {
            return PeerSessionPlan::fresh($offer->id);
        }
        throw new PeerTransportException("Invalid peer session offer from {$nodeId}");
    }

    /**
     * Reserves the certified candidate slot before any application frame can be sent on it.
     *
     * @param PeerLink $link Candidate connection
     * @param NodeIdentity $remote Identity certified by the peer transport
     * @throws PeerTransportException When a preferred candidate is already in progress
     * @throws EventLoopException When the superseded candidate's silence deadline cannot be armed
     */
    public function registerCandidate(PeerLink $link, NodeIdentity $remote): void
    {
        if ($this->peerOwnersRetired) {
            throw new PeerTransportException('Cannot register a candidate after peer shutdown');
        }
        $existing = $this->candidateLinks[$remote->nodeId] ?? null;
        if ($existing !== null && $existing !== $link) {
            $dialedWins = PeerProtocol::dialedLinkWinsTieBreak($this->localIdentity->nodeId, $remote->nodeId);
            if ($existing->isDialer() === $dialedWins || $link->isDialer() !== $dialedWins) {
                throw new PeerTransportException("Peer candidate already in progress for {$remote->nodeId}");
            }
            if ($existing->isDialer() && $existing->certifiedPeerName() === $remote->nodeId) {
                $this->stampDialRemote($existing, $remote->nodeId);
            }
            $existing->discardAsDuplicate();
        }

        $this->candidateLinks[$remote->nodeId] = $link;
    }

    /** @param string $nodeId Remote node id */
    public function hasActiveLinkToNode(string $nodeId): bool
    {
        return $this->activeLinkToNode($nodeId) !== null;
    }

    /**
     * The accepting node's verdict on the hello: whether a candidate becomes the working link. The session plan
     * must still apply, and the candidate must not give way to the link that stands ({@see self::candidateGivesWay()}).
     * The dialing node applies the same rule to its own state on the welcome.
     *
     * @param PeerLink $link Candidate link
     * @param string $nodeId Remote node id
     * @return bool Whether the candidate should become active
     */
    public function shouldKeepCandidate(PeerLink $link, string $nodeId): bool
    {
        return $this->canApplySession($link, $nodeId) && !$this->candidateGivesWay($link, $nodeId);
    }

    /**
     * Judges the candidate against the links that stand to the same start of the peer - the working link and another
     * live candidate - and against this node's own dial. Against a link of the other dialer, the one dialed by the
     * smaller node id wins ({@see PeerProtocol::dialedLinkWinsTieBreak()}); a candidate dialed by the larger id also
     * gives way to a dial of this node's own to the peer in progress, dialed by the smaller id. Against a link of the
     * same dialer, the candidate wins only by resuming their session. A node keeps one handshake of its own to a peer
     * at a time ({@see self::driveDial()}), yet a seed whose peer is not known yet still dials beside it, and a dial
     * may start while the previous link's activation waits; such a second hello offers a fresh session in place of
     * the one the first link works for, and it is refused. A kept welcome on such a link, against the dialing node's
     * own working link, is taken: the accepting node would have refused it had it still held that link, so the link
     * is lost and the new session ends the old one. A link to an earlier start of the peer counts for nothing: that
     * process is gone, and the new start ends its session. The dialing node applies the accepting node's rule to its
     * own state, so the pair keeps the same link without a third round of frames.
     *
     * @param PeerLink $link Candidate link with its session plan
     * @param string $nodeId Remote node id
     * @return bool Whether the candidate gives way to the link that stands
     */
    public function candidateGivesWay(PeerLink $link, string $nodeId): bool
    {
        $dialedWins = PeerProtocol::dialedLinkWinsTieBreak($this->localIdentity->nodeId, $nodeId);
        $bySmaller = $link->isDialer() === $dialedWins;
        $resumes = $link->sessionPlan()?->resume === true;
        $working = $this->activeLinkToNode($nodeId);
        $candidate = $this->candidateLinks[$nodeId] ?? null;
        $liveCandidate = $candidate?->candidateIdentity() !== null && !$candidate->shouldClose() ? $candidate : null;
        foreach ([$working, $liveCandidate] as $standing) {
            if ($standing === null || $standing === $link || $standing->remoteStart() !== $link->remoteStart()) {
                continue;
            }
            $sameDialer = $standing->isDialer() === $link->isDialer();
            $lostByThePeer = $sameDialer && $link->isDialer() && $standing === $working;
            if ($sameDialer ? !$resumes && !$lostByThePeer : !$bySmaller) {
                return true;
            }
        }

        return !$bySmaller && $dialedWins && $this->hasDialInProgressTo($nodeId);
    }

    /**
     * A fresh session retires the old working and replaced links before the peer joins.
     * Cleanup failures are reported against the old link that raised them.
     * On same-session replacement the old link is marked replaced: it parses and writes nothing more, and the
     * session sends what it was to carry again on the new link ({@see self::finishActivation()}).
     *
     * @param PeerLink $link Candidate link
     * @param NodeIdentity $remote Certified remote identity
     * @throws PeerTransportException When this link lost its candidate slot
     * @throws EnvException When leadership configuration is invalid
     * @throws RandomException When a peer callback encounters a node-wide entropy refusal
     * @throws HilosException When a link, RT recovery or membership observer fails
     */
    public function activateCandidate(PeerLink $link, NodeIdentity $remote): void
    {
        if (($this->candidateLinks[$remote->nodeId] ?? null) !== $link) {
            throw new PeerTransportException("Peer candidate no longer current for {$remote->nodeId}");
        }

        if (!$this->canApplySession($link, $remote->nodeId)) {
            $link->dropForEndedSession();
            return;
        }
        $plan = $link->sessionPlan();
        if (!$plan->resume) {
            $previous = $this->readerSessions[$remote->nodeId] ?? null;
            $departing = $this->activeLinks[$remote->nodeId] ?? null;
            if ($previous !== null || $departing !== null || isset($this->waitingForReaders[$remote->nodeId])) {
                $link->holdActivation(fn () => $this->finishActivation($link, $remote, $plan));
                $alreadyClosing = isset($this->waitingForReaders[$remote->nodeId]);
                $this->waitingForReaders[$remote->nodeId] = $link;
                if ($alreadyClosing) {
                    return;
                }
                unset($this->readerSessions[$remote->nodeId]);
                $this->retirePreviousSession($link, $remote, $previous, $departing);
                return;
            }
        }
        $this->finishActivation($link, $remote, $plan);
    }

    /**
     * @param PeerLink $link Candidate after the previous generation's close observers
     * @param NodeIdentity $remote Certified remote identity
     * @param PeerSessionPlan $plan Agreement on this exact candidate
     * @throws PeerTransportException When a reported cursor is invalid
     * @throws EnvException When leadership configuration is invalid
     * @throws RandomException When a peer callback encounters an entropy refusal
     * @throws HilosException When a link, RT recovery or membership observer fails
     */
    private function finishActivation(PeerLink $link, NodeIdentity $remote, PeerSessionPlan $plan): void
    {
        if ($link->shouldClose() || !$this->canApplySession($link, $remote->nodeId)
            || (!$plan->resume && isset($this->sessions[$remote->nodeId]))) {
            $link->dropForEndedSession();
            return;
        }
        $start = $link->remoteStart();
        $old = $this->activeLinkToNode($remote->nodeId);
        $failure = null;
        try {
            $link->activate($remote);
            if (!$this->applySession($link, $remote->nodeId, $start, $plan)) {
                $link->dropForEndedSession();
                return;
            }
            $held = $link->nodeSession();
            if ($held === null || !$this->isCurrentMembershipSession($held, $link)) {
                return;
            }
            if (!$plan->resume) {
                $this->membershipTopic->subscribe($held);
                if (!$this->isCurrentMembershipSession($held, $link)) {
                    return;
                }
            }
            $entry = PeerNodeEntry::fromIdentity($remote);
            $this->membershipTopic->recordFirstHand($held, $entry);
            if (!$this->isCurrentMembershipSession($held, $link)) {
                return;
            }
            // A writer that takes the session after the node announced its leave brings the node back on it.
            $held->announcedLeave = false;
            if (($this->candidateLinks[$remote->nodeId] ?? null) === $link) {
                unset($this->candidateLinks[$remote->nodeId]);
            }
            $this->activeLinks[$remote->nodeId] = $link;
            $dial = $this->dialForLink($link);
            if ($dial !== null) {
                $dial->linkActivated = true;
            }
            // The side that dialed the winner switches last and closes the old link; the other side switched
            // first and waits for that close or its own silence deadline. Neither close is a departure.
            try {
                $old?->markReplaced(close: $link->isDialer());
            } catch (Throwable $raised) {
                $failure = $raised;
            }
            if (!$this->isCurrentMembershipSession($held, $link)) {
                return;
            }
            $this->wakeNodeDials($remote->nodeId);
            if ($this->protectedMode instanceof ProtectedModeSyncScheduler) {
                $this->protectedMode->noteSlaveSyncChanged();
                if (!$this->isCurrentMembershipSession($held, $link)) {
                    return;
                }
            }
            unset($this->protectedModeNodeReports[$remote->nodeId]);
            if ($old !== null) {
                $this->reconcilePeerDial(ClusterNode::fromIdentity($remote, true, microtime(true)));
                if (!$this->isCurrentMembershipSession($held, $link)) {
                    return;
                }
            }
            $this->uploadMemory?->onPeerChanged();
            if ($old === null) {
                $this->completeHandshake($link, $remote, $held);
                return;
            }

            Logger::info("Replaced duplicate peer link to {$remote->nodeId}");
            // An online row can belong to an earlier generation. The first full hand-over belongs to this session.
            if ($held->owesDbReRead()) {
                $this->completeHandshake($link, $remote, $held, replacingWriter: true);
                return;
            }

            $registry = $this->registry();
            if ($registry !== null && $this->onlineNodeById($registry, $remote->nodeId) === null) {
                $this->completeHandshake($link, $remote, $held, adoptKnownTerm: false, replacingWriter: true);
                return;
            }
            $this->mergeEntry($held, $entry, $link);
            $this->handOverPeerState($link, $remote, $held, full: false, replacingWriter: true);
        } finally {
            if ($failure !== null) {
                throw $failure;
            }
        }
    }

    /**
     * The session owes one database re-read. An interrupted hand-over leaves it for the next writer within
     * the session window. Once it is taken, a resumed session replays its outstanding numbered peer_db_sync frames.
     *
     * @param PeerNodeSession $held Session that acquired the writer before the hand-overs
     * @param PeerLink $link Writer whose handshake hand-overs just completed
     */
    private function reReadIfOwed(PeerNodeSession $held, PeerLink $link): void
    {
        if ($this->isCurrentMembershipSession($held, $link) && $held->takeOwedDbReRead()) {
            Hilos::$cluster?->dbSyncSink()?->reReadOnNewSession($held->nodeId);
        }
    }

    /**
     * @param PeerLink $link Candidate awaiting the decision on the hello
     * @param string $nodeId Certified peer on the candidate
     * @return bool Whether the plan still names a live session and a possible receive position
     */
    private function canApplySession(PeerLink $link, string $nodeId): bool
    {
        $plan = $link->sessionPlan();
        if ($this->peerOwnersRetired || $plan === null || $link->remoteStart() === null || ($this->candidateLinks[$nodeId] ?? null) !== $link) {
            return false;
        }
        $held = $this->sessionForAdmission($nodeId);
        if (!$plan->resume) {
            return $held?->id !== $plan->id;
        }
        return $held !== null && $held->id === $plan->id && $held->remoteStart === $link->remoteStart()
            && $plan->peerReceivedThrough <= $held->session->writtenThrough();
    }

    /**
     * Installs the sole writer and puts outstanding frames before any new bootstrap or later work. A fresh
     * session brings a new RT stream with it, opened on its first use; a resumed one keeps the stream it
     * has, which sends its unanswered parts again among the frames replayed and goes on
     * ({@see PeerNodeSession::attachTo()}).
     *
     * @param PeerLink $link Activated link
     * @param string $nodeId Certified node
     * @param string $start Certified remote start
     * @param PeerSessionPlan $plan Revalidated handshake agreement
     * @return bool Whether this link acquired the writer
     * @throws PeerTransportException If a reported position exceeds the handed prefix
     * @throws InvalidArgumentException If a buffered position cannot form a numbered envelope
     */
    private function applySession(PeerLink $link, string $nodeId, string $start, PeerSessionPlan $plan): bool
    {
        $held = $this->sessions[$nodeId] ?? null;
        if ($plan->resume) {
            $previouslyWritten = $held->session->writtenThrough();
            if (!$held->attachTo($link, $plan->peerReceivedThrough)) {
                return false;
            }
            $replay = $previouslyWritten - $held->session->counters()->acknowledged;
            Logger::info("Peer session to {$nodeId} resumed with {$replay} frames to replay");
            return true;
        }
        $slot = ++$this->sessionSequence;
        $session = new PeerNodeSession($this, $nodeId, $plan->id, $start,
            fn (PeerNodeSession $ended, PeerSessionEndReason $reason, PeerSessionRemainder $leftover) =>
                $this->onSessionEnded($slot, $ended, $reason, $leftover),
            $this->peerCleanup,
        );
        $this->sessionsBySlot[$slot] = $session;
        ($this->sessionIndex ??= new SignalHoldIndex())->add($slot);
        $this->sessions[$nodeId] = $session;
        $this->readerSessions[$nodeId] = $session;
        return $session->attachTo($link, 0);
    }

    /**
     * @param PeerNodeSession $held Session whose last writer supplied the absolute deadline
     * @throws EventLoopException When the disconnected session deadline cannot be armed
     */
    private function armDisconnectTimer(PeerNodeSession $held): void
    {
        if ($held->disconnectDeadline === null || $this->dialLoop === null) {
            return;
        }
        $generation = $held->disconnectGeneration;
        $held->disconnectTimer = $this->dialLoop->createTimer(fn () => $this->expireSession($held, $generation, self::monotonicNow()));
        $held->disconnectTimer->armAt($held->disconnectDeadline);
    }

    /**
     * @param PeerNodeSession $held Generation that lost its writer
     * @param int $generation Exact disconnect and loop binding that armed this check
     * @param float $now Current monotonic seconds
     * @throws EventLoopException When an early wake cannot restore the pending deadline
     */
    private function expireSession(PeerNodeSession $held, int $generation, float $now): void
    {
        if ($this->preparingShutdown || $this->peerOwnersRetired || ($this->sessions[$held->nodeId] ?? null) !== $held
            || $held->link() !== null || $held->disconnectGeneration !== $generation || $held->disconnectDeadline === null) {
            return;
        }
        if ($this->sessionForAdmission($held->nodeId, $now) !== null) {
            $held->disconnectTimer?->armAt($held->disconnectDeadline);
        }
    }

    /**
     * A ready candidate or sender can run ahead of the disconnect timer in the master's FIFO. Whoever finds the
     * window run out first - one of them, or the timer - ends the session here, and none of them ended it by
     * intent. The deadline is taken again first: a link of the node's start number whose last input came no later
     * than the deadline armed moves it further, and the window stays open; a link heard after that deadline keeps
     * nothing alive ({@see self::sessionSilenceDeadline()}). A session whose node announced its own leave ends as a
     * leave, any other as silence. As at any end of a session, the waits for its stream's answers are not told on
     * that caller's stack, and neither their failure nor a failure of the node's departure is the caller's
     * ({@see self::onSessionEnded()}): only an entropy refusal and a failed close of the session's stream reach it.
     *
     * @param string $nodeId Certified peer
     * @param ?float $now Monotonic time already sampled by the timer
     * @return ?PeerNodeSession Current generation while its disconnect window is open
     */
    private function sessionForAdmission(string $nodeId, ?float $now = null): ?PeerNodeSession
    {
        $held = $this->sessions[$nodeId] ?? null;
        if ($held?->disconnectDeadline === null) {
            return $held;
        }
        $now ??= self::monotonicNow();
        if ($now >= $held->disconnectDeadline) {
            $held->disconnectDeadline = $this->sessionSilenceDeadline($held, $held->disconnectDeadline, $held->disconnectDeadline);
        }
        if ($now >= $held->disconnectDeadline) {
            $held->session->end($held->silenceEndReason());
            return null;
        }
        return $held;
    }

    /**
     * Takes the waits for the answers of an ending session's RT stream out of the session and hands them to the
     * master's cleanup pass. A session ends on many stacks, and most of them are not its own: a send that
     * overflowed the resend buffer, a sender, a fan-out or a candidate's decision on the hello that found the disconnect
     * window run out, the window's timer, the read that retires the previous session of a restarted node, the
     * close of a silent link. The facts behind the waits are a placement's: one of them told there would run in
     * the middle of that send, fan-out or read, and its failure would leave through a call that neither declares
     * it nor can answer for it. So no end tells them itself. On the pass the waits are told in the order they
     * were asked, behind the end of the session; a failure is contained and reported as a failed cleanup of the
     * session's connection is ({@see self::reportSessionEndFailure()}), and only an entropy refusal, which is the
     * node's, goes on. A master past its last pass has no later one to hand them to: there they are told at once,
     * contained and reported the same way, and never dropped.
     *
     * @param PeerNodeSession $ended Session whose end is being taken, its stream not yet closed
     * @throws RandomException When a wait told at once on a master past its last pass cannot obtain entropy
     */
    private function endAnswerWaitsOnCleanup(PeerNodeSession $ended): void
    {
        $waits = $ended->takeRtAnswerWaits();
        if ($waits === null) {
            return;
        }
        // Not schedule(): a terminal cleanup drops what is scheduled, and a wait is owed its end even then.
        $this->peerCleanup->discard(function () use ($ended, $waits): bool {
            try {
                $waits();
            } catch (RandomException $fatal) {
                throw $fatal;
            } catch (Throwable $raised) {
                $this->reportSessionEndFailure($ended, $raised);
            }
            return false;
        });
    }

    /** @param bool $keepDeadline Whether these sessions will be rebound after loop detach */
    private function releaseDisconnectTimers(bool $keepDeadline): void
    {
        foreach ($this->sessions as $held) {
            if ($held->disconnectDeadline !== null) {
                $held->releaseDisconnectTimer($keepDeadline);
            }
        }
    }

    /**
     * @param PeerNodeSession $held Session whose counters to capture
     * @param ?PeerSessionEndReason $reason End reason, or null for a live session
     * @return array<string, scalar|null> Session row for the command reply
     */
    private static function peerSessionRow(PeerNodeSession $held, ?PeerSessionEndReason $reason): array
    {
        $counters = $held->session->counters();

        return [
            ClusterCommandConstants::FIELD_NODE_ID => $held->nodeId,
            ClusterCommandConstants::FIELD_SESSION_ID => $held->id,
            ClusterCommandConstants::FIELD_SESSION_LINKED => $reason === null && $held->link() !== null,
            ClusterCommandConstants::FIELD_SESSION_LINK_LOSSES => $held->writerLosses,
            ClusterCommandConstants::FIELD_SESSION_SENT => $counters->sent,
            ClusterCommandConstants::FIELD_SESSION_ACKNOWLEDGED => $counters->acknowledged,
            ClusterCommandConstants::FIELD_SESSION_RESENT => $counters->resent,
            ClusterCommandConstants::FIELD_SESSION_DUPLICATES_DROPPED => $counters->duplicatesDropped,
            ClusterCommandConstants::FIELD_SESSION_END_REASON => $reason?->value,
        ];
    }

    /**
     * The one place a session's RT stream ends outside the master's own exit. The frames still waiting
     * for their turn behind the stream's writes are surrendered in portions, beside the outcomes of the
     * numbered frames the session kept: no writer of this session will carry them. The waits for the
     * stream's answers leave the stream for the master's cleanup pass, whoever ended the session and
     * why: none of them is told on that caller's stack, and what one raises is reported there and is
     * never that caller's ({@see self::endAnswerWaitsOnCleanup()}). Then the stream is closed - a
     * snapshot it was still reading is lost, and the staging of it cancels what it staged
     * ({@see PeerNodeSession::closeRtSyncStream()}). What the stream had not delivered is repaired by
     * what follows the end: the node's copies are marked stale as it departs, and the next session hands
     * the snapshots over. A close of the stream that raises does not keep the rest of the end from running; that
     * failure reaches whoever ended the session once cleanup finishes. During admission of a membership frame,
     * the server reports its exact recipient's close failure as a session end. An entropy refusal reaches the caller.
     *
     * Last, with the session itself put away, the node departs ({@see self::departNode()}): whatever the
     * reason, the end of the session is the one verdict on the node. The departure runs here, before the
     * caller goes on, but it is the owner's and never the caller's: a failure of a departure observer is
     * contained and reported as the end of the session ({@see self::reportSessionEndFailure()}), so a timer,
     * a sender or a reader that ended the session carries on; an entropy refusal goes on at once. A master
     * past its last pass departs nobody: what it still ends there is its own disposal, not the node's
     * leave.
     *
     * @param int $slot Local generation slot assigned once at the fresh handshake
     * @param PeerNodeSession $ended Session that relinquished its resend buffer
     * @param PeerSessionEndReason $reason First reason for its end
     * @param PeerSessionRemainder $leftover Unacknowledged payloads in sequence order
     * @throws RandomException When stream cleanup or a departure observer encounters an entropy refusal
     * @throws HilosException When a membership wake fails or a stream close fails outside its membership admission
     */
    private function onSessionEnded(int $slot, PeerNodeSession $ended, PeerSessionEndReason $reason, PeerSessionRemainder $leftover): void
    {
        $leaderId = !$this->peerCleanup->terminal && $this->prepareRefusal !== null && count($leftover) > 0
            ? $this->leaderAtSessionEnd() : null;
        $this->membershipTopic->markStale($ended);
        $this->membershipTopic->publisher->unsubscribe($ended);
        $failure = null;
        try {
            $this->refreshMembershipLeadership();
        } catch (Throwable $raised) {
            $failure = $raised;
        }
        $this->endedPeerSessions[$ended->nodeId] = self::peerSessionRow($ended, $reason);
        $ended->releaseDisconnectTimer();
        $this->requests->end($ended, $leftover->writtenThrough);
        $ended->releaseDeferredReplies();
        unset($this->sessionsBySlot[$slot]);
        $this->sessionIndex?->remove($slot);
        if (($this->sessions[$ended->nodeId] ?? null) === $ended) {
            unset($this->sessions[$ended->nodeId]);
        }
        $this->reHydrateBarrier?->endReHydratePeerSession($ended, $reason);
        if ($this->peerCleanup->terminal) {
            // A writer's final offer can return after retiring its master. Only physical disposal survives.
            $leftover->discard();
        } else {
            $end = new PeerSessionEnd($ended->nodeId, $ended->id, $reason);
            $this->sessionOutcomes->enqueue($leftover->releaseOutcomes($end, $leaderId));
        }
        $unsent = $ended->takeUnsentTurns();
        if ($unsent !== null) {
            $this->discardPeerData($unsent);
        }
        try {
            $this->endAnswerWaitsOnCleanup($ended);
        } catch (RandomException $fatal) {
            $failure = $fatal;
        } catch (Throwable $raised) {
            $failure ??= $raised;
        }
        $closeFailure = null;
        try {
            $ended->closeRtSyncStream();
        } catch (RandomException $fatal) {
            $failure = $fatal;
        } catch (Throwable $raised) {
            if ($this->membershipRecipient === $ended) {
                $closeFailure = $raised;
            } else {
                $failure ??= $raised;
            }
        }
        if (($this->readerSessions[$ended->nodeId] ?? null) === $ended) {
            if ($ended->boundLink() === null) {
                unset($this->readerSessions[$ended->nodeId]);
            } else {
                $this->continuePeerCleanup(fn () => $this->closeEndedBinding($ended));
            }
        }
        $link = $ended->link();
        if ($link !== null) {
            $ended->detachFrom($link);
            if (!$link->shouldClose()) {
                $link->dropForEndedSession();
            }
        }
        if (!$this->peerCleanup->terminal) {
            try {
                $this->departNode($ended, $reason);
            } catch (RandomException $fatal) {
                throw $fatal;
            } catch (Throwable $raised) {
                $this->reportSessionEndFailure($ended, $raised);
            }
        }
        if ($closeFailure !== null && !$failure instanceof RandomException) {
            $this->reportSessionEndFailure($ended, $closeFailure);
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @return ?string Known leader captured before this generation's membership copy goes stale */
    private function leaderAtSessionEnd(): ?string
    {
        try {
            $placement = Hilos::$cluster?->placement();
            return $placement !== null ? $placement->knownLeaderId() : Hilos::$cluster?->leadership()->leaderId();
        } catch (EnvException $failure) {
            Logger::warning("Could not read the leader at peer session end: {$failure->getMessage()}");
            return null;
        }
    }

    /**
     * @param PeerNodeSession $ended Generation still owning its next binding
     * @return bool Whether this owner has another binding to close
     * @throws Throwable Close or reporting failure after scheduling the remaining bindings
     */
    private function closeEndedBinding(PeerNodeSession $ended): bool
    {
        $source = $ended->boundLink();
        if ($source === null || ($this->readerSessions[$ended->nodeId] ?? null) !== $ended) {
            return false;
        }
        $source->releaseSessionBinding();
        try {
            try {
                $this->dropClient($source);
            } catch (RandomException $fatal) {
                throw $fatal;
            } catch (Throwable $raised) {
                $this->reportRestartCleanupFailure($source, $raised);
            }
        } catch (Throwable $failure) {
            if ($ended->boundLink() !== null) {
                $this->continuePeerCleanup(fn () => $this->closeEndedBinding($ended));
            }
            throw $failure;
        }
        return $ended->boundLink() !== null;
    }

    /**
     * Ends the old session before the candidate's own begins, and the node departs with that end
     * ({@see self::onSessionEnded()}): a new start number ends it as a new start, a fresh agreement on the same start as
     * the peer's end. The journal reads the restart, the leave with its reason, then the join. Physical close of the
     * old links can continue between master turns.
     *
     * @param PeerLink $candidate Candidate waiting for the old observers
     * @param NodeIdentity $remote Certified peer
     * @param ?PeerNodeSession $previous Generation being retired
     * @param ?PeerLink $old Last working route, including a close in progress
     * @throws HilosException When activation or an observer fails
     * @throws RandomException When an observer cannot obtain entropy
     */
    private function retirePreviousSession(PeerLink $candidate, NodeIdentity $remote, ?PeerNodeSession $previous, ?PeerLink $old): void
    {
        $report = null;
        $fatal = null;
        $inline = true;
        $finish = function (PeerLink $source, Closure $step) use (&$report, &$fatal, &$inline, $candidate): void {
            try {
                $step();
            } catch (RandomException $refusal) {
                $candidate->dropForEndedSession();
                if (!$inline) {
                    throw $refusal;
                }
                $fatal ??= $refusal;
            } catch (Throwable $raised) {
                $report ??= fn () => $this->reportRestartCleanupFailure($source, $raised);
            }
        };
        $restarted = $previous !== null && $previous->remoteStart !== $candidate->remoteStart();
        if ($restarted) {
            Logger::info("Peer restarted: {$remote->nodeId}");
        }
        if ($previous !== null) {
            $source = $old ?? $previous->boundLink() ?? $candidate;
            $finish($source, fn () => $previous->session->end($restarted ? PeerSessionEndReason::NewStart : PeerSessionEndReason::PeerEnded));
        }
        $complete = function () use ($candidate, $remote, &$report, &$inline): void {
            try {
                $report?->__invoke();
            } finally {
                $waiting = $this->waitingForReaders[$remote->nodeId] ?? null;
                unset($this->waitingForReaders[$remote->nodeId]);
            }
            if ($waiting !== null && !$waiting->shouldClose()) {
                $waiting->releaseActivation($inline && $waiting === $candidate);
            }
        };
        try {
            $this->peerCleanup->start(fn () => $this->closePreviousBinding($previous, $finish, $complete));
        } finally {
            $inline = false;
            if ($fatal !== null) {
                // Later close steps still own their cursor. This read owns the known failure.
                $failure = $fatal;
                $fatal = null;
                throw $failure;
            }
        }
    }

    /**
     * @param ?PeerNodeSession $previous Generation whose remaining bindings precede activation
     * @param Closure(PeerLink, Closure): void $finish Observes failure on the original candidate
     * @param Closure(): void $complete Releases the current waiting candidate after the last binding
     * @return bool Whether another binding remains
     * @throws Throwable First fatal close failure in this dispatch
     */
    private function closePreviousBinding(?PeerNodeSession $previous, Closure $finish, Closure $complete): bool
    {
        $client = $previous?->boundLink();
        if ($client !== null) {
            $client->releaseSessionBinding();
            try {
                $finish($client, fn () => $this->dropClient($client));
            } catch (Throwable $failure) {
                $this->continuePeerCleanup(fn () => $this->closePreviousBinding($previous, $finish, $complete));
                throw $failure;
            }
            if ($previous->boundLink() !== null) {
                return true;
            }
        }
        $complete();
        return false;
    }

    /**
     * A warning can wake the summary timer. Report a failed wake directly so the
     * project still receives the original connection failure.
     *
     * @param PeerLink $source Old link whose departure or close failed
     * @param Throwable $failure First contained cleanup failure
     */
    private function reportRestartCleanupFailure(PeerLink $source, Throwable $failure): void
    {
        $this->reportPeerCleanupFailure(
            "restart cleanup of peer link {$this->peerSlots[$source]}",
            ClientReadFailureLog::connectionAddress($this->getServerName(), $source),
            $failure,
        );
    }

    /**
     * Reports the session's failed answer wait, departure observer or membership recipient's stream close
     * through the same sink as a failed restart cleanup. The failure is named by the session's node and addressed
     * as any peer connection of this server is.
     *
     * @param PeerNodeSession $ended Session whose cleanup raised
     * @param Throwable $failure Failure of its wait, membership recipient's stream close or departure observer
     */
    private function reportSessionEndFailure(PeerNodeSession $ended, Throwable $failure): void
    {
        $this->reportPeerCleanupFailure("end of peer session to {$ended->nodeId}", $this->getServerName(), $failure);
    }

    /**
     * @param string $reader What was being cleaned up, for the journal line
     * @param string $address Address of the connection the failure belongs to
     * @param Throwable $failure First contained cleanup failure
     */
    private function reportPeerCleanupFailure(string $reader, string $address, Throwable $failure): void
    {
        try {
            ClientReadFailureLog::write(
                $this->getServerName(),
                $reader,
                $failure,
                hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND,
            );
        } catch (Throwable $logFailure) {
            Logger::error("Failed to log {$reader}: {$logFailure->getMessage()}");
        }
        $this->reportContainedFailure(new ContainedFailure(MasterFailureUnit::CONNECTION, $address, $failure));
    }

    /**
     * @param PeerLink $link Link carrying the owner's numbered snapshot
     * @param PeerTopicSnapshotDTO $frame Complete picture at the start of this session
     * @throws HilosException When applying or publishing membership fails
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function onTopicSnapshotReceived(PeerLink $link, PeerTopicSnapshotDTO $frame): void
    {
        $held = $link->nodeSession();
        if ($held === null || $link->remoteIdentity()?->nodeId !== $held->nodeId) {
            return;
        }
        $copy = $this->membershipTopic->copyFor($held);
        if ($copy === null) {
            return;
        }
        $copy->applySnapshot($held, $frame);
        $this->refreshMembershipLeadership();
        foreach ($frame->picture->nodes as $entry) {
            $this->acceptMembershipEntry($held, $entry);
        }
        if ($frame->picture->leadership !== null) {
            $this->applyPlacementClaim($held, $frame->picture->leadership);
        }
    }

    /**
     * @param PeerLink $link Link carrying the owner's numbered change
     * @param PeerTopicChangeDTO $frame One membership fact at its next version
     * @throws HilosException When applying or publishing membership fails
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function onTopicChangeReceived(PeerLink $link, PeerTopicChangeDTO $frame): void
    {
        $held = $link->nodeSession();
        if ($held === null || $link->remoteIdentity()?->nodeId !== $held->nodeId) {
            return;
        }
        $copy = $this->membershipTopic->copyFor($held);
        if ($copy === null || !$copy->fresh) {
            return;
        }
        $value = $copy->applyChange($held, $frame)?->value;
        if ($value !== null || !$copy->fresh) {
            $this->refreshMembershipLeadership();
        }
        if ($value instanceof PeerNodeEntry) {
            $this->acceptMembershipEntry($held, $value);
        } elseif ($value instanceof MembershipLeadershipClaim) {
            $this->applyPlacementClaim($held, $value);
        } elseif ($value instanceof MembershipLeaving) {
            $this->onNodeLeaving($held, $value->successor);
        }
    }

    /**
     * Wakes placement and freeze synchronization when a slave learns or loses authority.
     * @throws EnvException When placement cannot read the cluster leadership configuration
     */
    private function refreshMembershipLeadership(): void
    {
        if ($this->membershipLeadership?->refresh($this->membershipTopic->freshMasterClaims($this->sessions)) && !$this->peerOwnersRetired) {
            $this->placement?->onMembershipLeadershipChanged();
            if ($this->protectedMode instanceof ProtectedModeSyncScheduler) {
                $this->protectedMode->noteSlaveSyncChanged();
            }
        }
    }

    /**
     * @param PeerNodeSession $held Owner of the picture
     * @param PeerNodeEntry $entry Node described by the owner
     * @throws HilosException When applying or publishing membership fails
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function acceptMembershipEntry(PeerNodeSession $held, PeerNodeEntry $entry): void
    {
        $this->membershipTopic->recordFirstHand($held, $entry);
        if ($this->isCurrentMembershipSession($held)) {
            $this->mergeEntry($held, $entry);
        }
    }

    /**
     * @param PeerNodeSession $held Owner of a membership picture
     * @param ?PeerLink $writer Exact writer to check while activating a link
     * @return bool Whether the exact generation still participates, including across a writer cut
     */
    private function isCurrentMembershipSession(PeerNodeSession $held, ?PeerLink $writer = null): bool
    {
        return !$this->peerOwnersRetired && ($this->sessions[$held->nodeId] ?? null) === $held
            && $held->session->endReason() === null && ($writer === null || $held->writer() === $writer);
    }

    /**
     * @param PeerNodeSession $held Generation that supplied its own membership
     * @param ClusterRegistry $registry Registry that accepted the observation
     * @param ?ClusterNode $online Online row just after the merge
     * @return bool Whether both the generation and its accepted online observation are still current
     */
    private function isCurrentMembershipObservation(PeerNodeSession $held, ClusterRegistry $registry, ?ClusterNode $online): bool
    {
        return $this->isCurrentMembershipSession($held) && $this->onlineNodeById($registry, $held->nodeId) === $online;
    }

    /**
     * @param PeerNodeSession $held Exact recipient chosen by the publisher
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Snapshot or change to admit behind earlier RT writes
     * @param string $json Wire payload shared by all recipients of this version
     * @return PeerSendAdmission Disposition of the publication, refused if the accepted frame lost its session
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws Throwable When the transport callback fails independently of the recipient's stream close
     */
    private function sendMembershipFrame(PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, string $json): PeerSendAdmission
    {
        if (!$this->isCurrentMembershipSession($held)) {
            return PeerSendAdmission::Refused;
        }
        $assigned = null;
        if ($frame instanceof PeerTopicChangeDTO && $frame->change->value instanceof MembershipLeaving) {
            $held->leavingPosition = 0;
            $assigned = static function (PeerSession $session, int $position) use ($held): void {
                $held->leavingPosition = $position;
            };
        }
        $admission = $this->sendPackedToSession($held, $frame, $json, positionAssigned: $assigned);
        return $admission === PeerSendAdmission::Accepted && !$this->isCurrentMembershipSession($held) ? PeerSendAdmission::Refused : $admission;
    }

    /**
     * @internal Binds a stream-close report to the topic recipient only while its frame takes a position.
     * @param PeerNodeSession $held Exact recipient, including between writers
     * @param Closure(): void $write Admits the frame through the writer available at execution
     * @return Closure(): void Admission with the previous recipient restored on return or failure
     */
    public function membershipWrite(PeerNodeSession $held, Closure $write): Closure
    {
        return function () use ($held, $write): void {
            $previous = $this->membershipRecipient;
            $this->membershipRecipient = $held;
            try {
                $write();
            } finally {
                $this->membershipRecipient = $previous;
            }
        };
    }

    /**
     * Routes a received request-vote to the consensus coordinator, if one runs.
     *
     * A no-op on a slave (no coordinator) or before the coordinator is built; the
     * coordinator answers by sending a vote-reply back through this server's mesh.
     *
     * @param PeerRequestVoteDTO $frame Received request-vote frame
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws ClusterException When the local leadership claim cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function onRequestVote(PeerRequestVoteDTO $frame): void
    {
        $this->coordinator?->onRequestVote($frame);
    }

    /**
     * Routes a received vote-reply to the consensus coordinator, if one runs.
     *
     * @param PeerVoteReplyDTO $frame Received vote-reply frame
     * @throws HilosException Whatever the project's own leadership duties raise when this node wins a term
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function onVoteReply(PeerVoteReplyDTO $frame): void
    {
        $this->coordinator?->onVoteReply($frame);
    }

    /**
     * Routes a received heartbeat to the consensus coordinator, if one runs.
     *
     * @param PeerHeartbeatDTO $frame Received heartbeat frame
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws ClusterException When the local leadership claim cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function onHeartbeat(PeerHeartbeatDTO $frame): void
    {
        $this->coordinator?->onHeartbeat($frame);
    }

    /**
     * Reacts to a peer's announced graceful-leave.
     *
     * Marks the leaving node offline ahead of its link closing — a planned departure,
     * so membership converges at once rather than waiting for the node's session to end. Nothing
     * is fanned out: the leaving node sends this frame to every peer itself, so each peer
     * hears the leave from the node and not from a neighbour (HIL-1059). When this node is
     * the designated successor, triggers an immediate election so leadership transfers
     * without the election-timeout wait; the other followers keep waiting theirs, avoiding
     * a split vote. The ordinary HIL-339 election (driven by the fast path at the end of
     * the node's session) remains the fallback.
     *
     * The node's session lives on, marked as left by the node itself: the frames that follow
     * this one - closed tabs, connection deltas (HIL-1207) - are still read. Its writer's close
     * then ends it at once, with no wait for a return ({@see PeerSessionEndReason::Left}).
     *
     * @param PeerNodeSession $held Owner that announced its departure
     * @param ?string $successor Master designated to campaign immediately
     * @throws InvalidFormatException When a pending page recovery address is malformed
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws HilosException When the observed membership changes quorum and its duties fail
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function onNodeLeaving(PeerNodeSession $held, ?string $successor): void
    {
        $held->announcedLeave = true;
        $registry = $this->registry();
        if ($registry !== null) {
            $leaving = $this->onlineNodeById($registry, $held->nodeId);
            $now = microtime(true);
            if ($leaving !== null && $registry->markOffline($held->nodeId, $now)) {
                $this->coordinator?->noteMembershipChanged();
                $identity = NodeIdentity::of($leaving->nodeId, $leaving->name, $leaving->role, $leaving->capabilities, $leaving->address);
                $this->reconcilePeerDial(ClusterNode::fromIdentity($identity, false, $now));
                $this->wakeNodeDials($held->nodeId);
                $this->notifyLeft($identity, $now);
            }
        }

        if ($successor === $this->localIdentity->nodeId && $this->isCurrentMembershipSession($held)) {
            $this->coordinator?->triggerDesignatedElection();
        }
    }

    /**
     * Routes a received place-agent request to the placement coordinator to launch locally.
     *
     * A no-op before the coordinator is built; the coordinator answers the requesting
     * leader with a status frame through this server's mesh.
     *
     * @param PeerLink $link Link the request arrived on
     * @param PeerPlaceAgentDTO $frame Received place-agent frame
     * @throws InvalidFormatException When an abandoned start has an invalid stop completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When the existing executor cannot arm an abandoned start stop deadline
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function onPlaceAgentReceived(PeerLink $link, PeerPlaceAgentDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->placement?->onPlaceAgent($from, $frame);
        }
    }

    /**
     * Routes a received stop-agent request to the placement coordinator to stop locally.
     *
     * @param PeerLink $link Link the request arrived on
     * @param PeerStopAgentDTO $frame Received stop-agent frame
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function onStopAgentReceived(PeerLink $link, PeerStopAgentDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->placement?->onStopAgent($from, $frame);
        }
    }

    /**
     * Routes a received agent-status reply to the placement coordinator to track.
     *
     * @param PeerLink $link Link the reply arrived on
     * @param PeerAgentStatusDTO $frame Received agent-status frame
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function onAgentStatusReceived(PeerLink $link, PeerAgentStatusDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->placement?->onAgentStatus($from, $frame);
        }
    }

    /**
     * Routes a received placement query to the placement coordinator to answer.
     *
     * @param PeerLink $link Link the query arrived on
     * @param PeerPlacementQueryDTO $frame Received query
     * @throws PeerTransportException When the placement snapshot metadata is invalid
     */
    public function onPlacementQueryReceived(PeerLink $link, PeerPlacementQueryDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->placement?->onPlacementQuery($from, $frame);
        }
    }

    /**
     * @param PeerNodeSession $held Session whose master supplied the claim
     * @param MembershipLeadershipClaim $claim Authority in its accepted snapshot or change
     * @throws EventLoopException When a native placement deadline cannot be armed
     */
    private function applyPlacementClaim(PeerNodeSession $held, MembershipLeadershipClaim $claim): void
    {
        if ($held->identity?->role !== NodeRole::Master || !$this->isCurrentMembershipSession($held)) {
            return;
        }
        if ($claim->leads) {
            if ($this->membershipLeadership !== null) {
                $this->placement?->onPlacingLeaderReturn($held->nodeId, $claim->term);
            }
            return;
        }
        $this->placement?->onPlacementRelease($held->nodeId, self::monotonicNow());
        if ($this->protectedMode instanceof ProtectedModeSyncScheduler) {
            $this->protectedMode->noteSlaveSyncChanged();
        }
    }

    /**
     * Routes a received placement request to the placement coordinator for the leader to place.
     *
     * @param PeerLink $link Link the request arrived on
     * @param PeerPlacementRequestDTO $frame Received placement-request frame
     * @param PeerRequestReply $reply Answer on the requesting session
     * @throws Throwable When placement leaves the request handler with an unhandled failure
     */
    public function onPlacementRequestReceived(PeerLink $link, PeerPlacementRequestDTO $frame, PeerRequestReply $reply): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($this->preparingShutdown || $this->placement === null || $from === null) {
            $reply->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        $this->placement->onPlacementRequest($from, $frame, $reply);
    }

    /**
     * Hands an authenticated peer restart request to this node's master.
     *
     * @param PeerLink $link Link the frame arrived on
     * @param PeerAgentRestartDTO $frame Received restart request
     * @throws EnvException When the leader id cannot be read
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function onAgentRestartReceived(PeerLink $link, PeerAgentRestartDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from === null) {
            return;
        }
        if ($frame->inPlace && $from !== $this->placement?->knownLeaderId()) {
            Logger::warning("Dropping in-place agent restart from non-leader node '{$from}'");
            return;
        }
        $this->agentRestartDoor?->requestPeerAgentRestart($frame);
    }

    /**
     * Routes a received placement report to the placement coordinator to rebuild its view.
     *
     * @param PeerLink $link Link the report arrived on
     * @param PeerPlacementReportDTO $frame Received placement-report frame
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the restart reply cannot read the runtime roster
     */
    public function onPlacementReportReceived(PeerLink $link, PeerPlacementReportDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->placement?->onPlacementReport($from, $frame);
        }
    }

    /**
     * Routes a received placement view to the placement coordinator to answer lookups from.
     *
     * @param PeerLink $link Link the view arrived on
     * @param PeerPlacementViewDTO $frame Received placement-view frame
     * @throws EnvException When placement source confirmation cannot read cluster mode
     * @throws PeerTransportException When the placement snapshot metadata is invalid
     */
    public function onPlacementViewReceived(PeerLink $link, PeerPlacementViewDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->placement?->onPlacementView($from, $frame);
        }
    }

    /**
     * Routes a received claim report to the local claim sink for the leader to judge.
     *
     * The report names the authenticated sender. A queued report keeps that exact route
     * through copy removal and claim folding. A successor asks for a fresh report.
     *
     * @param PeerLink $link Link the report arrived on
     * @param PeerRtClaimsDTO $frame Received RT-claims frame
     */
    public function onRtClaimsReceived(PeerLink $link, PeerRtClaimsDTO $frame): void
    {
        $nodeId = $link->remoteIdentity()?->nodeId;
        if ($nodeId === null || $nodeId !== $frame->nodeId || ($this->activeLinks[$nodeId] ?? null) !== $link) {
            return;
        }
        $route = $this->nodeRouteGuard($nodeId);
        $owner = WeakReference::create($this);
        Hilos::$cluster?->rtClaimSink()?->applyRemoteRtClaims(
            $nodeId, $frame->claims,
            sourceCurrent: static fn(): bool => $route() && $owner->get()?->nodeHasLeftTheMesh($nodeId) === false,
        );
    }

    /**
     * Routes a received claim query to the local claim sink so this node reports what it owns.
     *
     * @param PeerLink $link Link the query arrived on
     */
    public function onRtClaimsQueryReceived(PeerLink $link): void
    {
        $askerNodeId = $link->remoteIdentity()?->nodeId;
        if ($askerNodeId !== null) {
            Hilos::$cluster?->rtClaimSink()?->reportRtClaims($askerNodeId);
        }
    }

    /**
     * @param PeerLink $link Link the probe arrived on
     * @param PeerClockProbeDTO $frame Incoming correlated question
     */
    public function onClockProbeReceived(PeerLink $link, PeerClockProbeDTO $frame): void
    {
        if ($link->remoteIdentity()?->nodeId !== null && $this->clock !== null) {
            $link->sendFrame($this->clock->answer($frame));
        }
    }

    /**
     * @param PeerLink $link Link the reply arrived on
     * @param PeerClockReplyDTO $frame Incoming peer clock reading
     */
    public function onClockReplyReceived(PeerLink $link, PeerClockReplyDTO $frame): void
    {
        if ($link->remoteIdentity()?->nodeId !== null) {
            $this->clock?->onReply($link, $frame);
        }
    }

    /**
     * Routes a received claim refusal to the local claim sink for this node to act on.
     *
     * @param PeerLink $link Link the verdict arrived on
     * @param PeerRtClaimRefusedDTO $frame Received RT-claim-refused frame
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    public function onRtClaimRefusedReceived(PeerLink $link, PeerRtClaimRefusedDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null && $this->placement?->acceptsLeaderCommand($from, $frame->authorityTerm) === true) {
            Hilos::$cluster?->rtClaimSink()?->applyRtClaimRefusal($frame);
        }
    }

    /**
     * Registers the node-local protected-mode handler the freeze frames route to.
     *
     * The leader-orchestration slice builds the handler and installs it here; until it does, the
     * seam stays null and the arriving frames route to a no-op, exactly like the placement seam
     * before a worker executor is registered.
     *
     * @param ProtectedModeCoordinator $coordinator Handler for the protected-mode freeze frames
     */
    public function registerProtectedMode(ProtectedModeCoordinator $coordinator): void
    {
        if ($this->protectedMode !== $coordinator && $this->protectedMode instanceof ProtectedModeSyncScheduler) {
            $this->protectedMode->detachSlaveSyncEventLoop();
        }
        $this->protectedMode = $coordinator;
        if (!$this->preparingShutdown && $this->dialLoop !== null && $coordinator instanceof ProtectedModeSyncScheduler) {
            $coordinator->attachSlaveSyncEventLoop($this->dialLoop);
        }
    }

    /** @return bool Finite slave-sync work that the master must dispatch before waiting */
    public function hasProtectedModeSyncReadyWork(): bool
    {
        return $this->protectedMode instanceof ProtectedModeSyncScheduler && $this->protectedMode->hasSlaveSyncReadyWork();
    }

    /**
     * Candidate and replaced links cannot contribute diagnostics or membership.
     * Publication follows the link/consensus pass, so it uses that pass's recognized leader.
     *
     * @param PeerLink $link Authenticated sender link
     * @param PeerProtectedModeNodeReportDTO $frame Full diagnostic snapshot
     * @throws EnvException When the consensus configuration is invalid
     * @throws PeerTransportException When invalidating a malformed cached snapshot
     */
    public function onProtectedModeNodeReportReceived(PeerLink $link, PeerProtectedModeNodeReportDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($this->localIdentity->role !== NodeRole::Master || $from === null || $this->activeLinkToNode($from) !== $link) {
            return;
        }

        $this->refreshProtectedModeReportAuthority();
        $this->protectedModeNodeReports[$from] = $frame;
    }

    /**
     * Routes a received protected-mode enable request to the local handler for the leader to act on.
     *
     * A no-op before the handler is registered; the envelope is unwrapped so the domain handler
     * receives the contract payload, never the wire frame.
     *
     * @param PeerLink $link Link the request arrived on
     * @param PeerProtectedModeEnableDTO $frame Received protected-mode enable frame
     * @throws PeerTransportException When the coordinator cannot build its cluster descriptor
     * @throws EnvException When the cluster-enabled flag value is invalid during initiator placement lookup
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function onProtectedModeEnableReceived(PeerLink $link, PeerProtectedModeEnableDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->protectedMode?->onEnable($from, $frame->data);
        }
    }

    /**
     * Routes a received protected-mode ready confirmation to the local handler for the initiator to act on.
     *
     * @param PeerLink $link Link the confirmation arrived on
     * @param PeerProtectedModeReadyDTO $frame Received protected-mode ready frame
     * @throws EnvException When the cluster-enabled flag value is invalid during leader lookup
     */
    public function onProtectedModeReadyReceived(PeerLink $link, PeerProtectedModeReadyDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->protectedMode?->onReady($from);
        }
    }

    /**
     * Routes a received protected-mode refused confirmation to the local handler for the initiator to act on.
     *
     * @param PeerLink $link Link the refusal arrived on
     * @param PeerProtectedModeRefusedDTO $frame Received protected-mode refused frame
     */
    public function onProtectedModeRefusedReceived(PeerLink $link, PeerProtectedModeRefusedDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->protectedMode?->onRefused($from, $frame->reason);
        }
    }

    /**
     * Routes a received protected-mode disable request to the local handler for the leader to act on.
     *
     * @param PeerLink $link Link the request arrived on
     * @param PeerProtectedModeDisableDTO $frame Received protected-mode disable frame
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     */
    public function onProtectedModeDisableReceived(PeerLink $link, PeerProtectedModeDisableDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->protectedMode?->onDisable($from, $frame->initiatorAgentType, $frame->initiatorAgentIndex);
        }
    }

    /**
     * Routes a received protected-mode quiesce order to the local handler for this follower to freeze.
     *
     * A no-op before the handler is registered; the envelope is unwrapped so the domain handler
     * receives the freeze descriptor, never the wire frame.
     *
     * @param PeerLink $link Link the order arrived on
     * @param PeerProtectedModeQuiesceDTO $frame Received protected-mode quiesce frame
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EnvException When the cluster-enabled flag value is invalid during leader lookup
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function onProtectedModeQuiesceReceived(PeerLink $link, PeerProtectedModeQuiesceDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->protectedMode?->onQuiesce($from, $frame->data);
        }
    }

    /**
     * Unwraps the direct verification-window order for this follower's coordinator.
     * A no-op before the handler is registered.
     *
     * @param PeerLink $link Link the order arrived on
     * @param PeerProtectedModeWindowDTO $frame Received protected-mode window frame
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EnvException When the cluster-enabled flag value is invalid during leader lookup
     */
    public function onProtectedModeWindowReceived(PeerLink $link, PeerProtectedModeWindowDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->protectedMode?->onWindow($from, $frame->data);
        }
    }

    /**
     * Routes a received protected-mode quiesced report to the local handler for the leader to track.
     *
     * @param PeerLink $link Link the report arrived on
     * @param PeerProtectedModeQuiescedDTO $frame Received protected-mode quiesced frame
     * @throws EnvException When the cluster-enabled flag value is invalid during initiator placement lookup
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     */
    public function onProtectedModeQuiescedReceived(PeerLink $link, PeerProtectedModeQuiescedDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->protectedMode?->onQuiesced($from);
        }
    }

    /**
     * Routes the leader's word that every node has quiesced to the local handler for this follower.
     *
     * @param PeerLink $link Link the frame arrived on
     * @param PeerProtectedModeSettledDTO $frame Received protected-mode settled frame
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EnvException When the cluster-enabled flag value is invalid during leader lookup
     */
    public function onProtectedModeSettledReceived(PeerLink $link, PeerProtectedModeSettledDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->protectedMode?->onSettled($from);
        }
    }

    /**
     * Registers where node answers to a database re-hydrate announcement are credited.
     *
     * @param ReHydrateBarrierSink $sink Daemon-side owner of the open barrier
     */
    public function registerReHydrateBarrier(ReHydrateBarrierSink $sink): void
    {
        $this->reHydrateBarrier = $sink;
    }

    /**
     * Routes a received database re-hydrate announcement into this node's own re-read.
     *
     * Queues the fact onto the local router, exactly as an announcement from one of this node's
     * own workers would arrive: the daemon then fans it out to its workers, re-reads its own
     * collections and opens a local barrier over the two. What is different is the address - the
     * verdict of that barrier goes back to the node that announced the swap, as one answer for
     * this whole node.
     *
     * @param PeerLink $link Link the announcement arrived on
     * @param PeerDbReHydrateDTO $frame Received database re-hydrate frame
     * @throws InvalidArgumentException When the re-hydrate signal cannot be named
     */
    public function onDbReHydrateReceived(PeerLink $link, PeerDbReHydrateDTO $frame): void
    {
        $peer = $link->nodeSession();
        if ($peer === null) {
            return;
        }

        $announcement = new DbReHydrateSignalData(agentId: null, replyToNodeId: $peer->nodeId, replyToRound: $frame->round);
        $this->reHydrateReplySessions ??= new WeakMap();
        $this->reHydrateReplySessions[$announcement] = $peer;
        Hilos::$sr->queueSignal(
            signalSource: new SignalSource(SignalSource::DB),
            signalType: new SignalType(SignalTypeConstants::DB_REHYDRATE),
            signalName: new SignalName(SignalConstants::DB_REHYDRATE),
            signalData: $announcement,
        );
    }

    /**
     * @param DbReHydrateSignalData $announcement Original local envelope queued by this server
     * @return ?PeerNodeSession Session that asked for this answer, surviving link cuts
     */
    public function reHydrateReplySession(DbReHydrateSignalData $announcement): ?PeerNodeSession
    {
        return $this->reHydrateReplySessions[$announcement] ?? null;
    }

    /**
     * Credits one node's answer to the barrier this node is holding open.
     *
     * The node answers for itself and its workers at once, so its own problem lines travel with a
     * negative answer and are quoted whole: the operator has to learn which process on which node
     * did not come back, and only that node knows its own roster.
     *
     * Who answered is decided by the link, not by the payload, like every other frame here: a
     * name a node writes about itself is a claim, and crediting it would let one node close
     * another's slot - after which the barrier reports complete for a node that never re-read.
     * The payload still names its sender, so a frame that disagrees with its own link is refused
     * rather than quietly re-addressed.
     *
     * @param PeerLink $link Link the report arrived on
     * @param PeerDbReHydratedDTO $frame Received database re-hydrated frame
     */
    public function onDbReHydratedReceived(PeerLink $link, PeerDbReHydratedDTO $frame): void
    {
        $peer = $link->nodeSession();
        if ($peer === null || $peer->nodeId !== $frame->nodeId) {
            return;
        }

        $this->reHydrateBarrier?->ackReHydratePeer(
            $frame->round,
            $peer,
            $frame->ok,
            $frame->problems === [] ? null : implode('; ', $frame->problems),
        );
    }

    /**
     * Routes a received protected-mode lift order to the local handler for this follower to release.
     *
     * @param PeerLink $link Link the order arrived on
     * @param PeerProtectedModeLiftDTO $frame Received protected-mode lift frame
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EnvException When the cluster-enabled flag value is invalid during leader lookup
     */
    public function onProtectedModeLiftReceived(PeerLink $link, PeerProtectedModeLiftDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->protectedMode?->onLift($from);
        }
    }

    /**
     * Routes a received protected-mode verify frame to the local handler.
     *
     * The frame travels both ways, so the handler is the one that decides whether this node is
     * the leader being asked or a follower being told.
     *
     * @param PeerLink $link Link the frame arrived on
     * @param PeerProtectedModeVerifyDTO $frame Received protected-mode verify frame
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EnvException When the cluster-enabled flag value is invalid during leader lookup
     */
    public function onProtectedModeVerifyReceived(PeerLink $link, PeerProtectedModeVerifyDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->protectedMode?->onVerify($from, $frame->initiatorAgentType, $frame->initiatorAgentIndex);
        }
    }

    /**
     * Routes a received protected-mode progress frame to the local handler.
     *
     * One direction only, so there is no half to decide between: the mark travels from the node
     * running the operation to the leader that watches over it.
     *
     * @param PeerLink $link Link the frame arrived on
     * @param PeerProtectedModeProgressDTO $frame Received protected-mode progress frame
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     */
    public function onProtectedModeProgressReceived(PeerLink $link, PeerProtectedModeProgressDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->protectedMode?->onProgress($from, $frame->initiatorAgentType, $frame->initiatorAgentIndex);
        }
    }

    /**
     * Routes a received protected-mode pass frame to the local handler.
     *
     * @param PeerLink $link Link the frame arrived on
     * @param PeerProtectedModePassDTO $frame Received protected-mode pass frame
     * @throws EnvException When the cluster-enabled flag value is invalid during leader lookup
     */
    public function onProtectedModePassReceived(PeerLink $link, PeerProtectedModePassDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->protectedMode?->onPass($from, $frame->initiatorAgentType, $frame->initiatorAgentIndex, $frame->passHash);
        }
    }

    /**
     * @param PeerLink $link Link the admission arrived on
     * @param PeerProtectedModeAdmitDTO $frame Code admission for one verifier session
     * @throws EnvException When leader lookup is unavailable
     */
    public function onProtectedModeAdmitReceived(PeerLink $link, PeerProtectedModeAdmitDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->protectedMode?->onAdmit($from, $frame->passHash, $frame->sessionTokenHash);
        }
    }

    /**
     * Routes a received protected-mode circle frame to the local handler.
     *
     * @param PeerLink $link Link the frame arrived on
     * @param PeerProtectedModeCircleDTO $frame Received protected-mode circle frame
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EnvException When the cluster-enabled flag value is invalid during leader lookup
     */
    public function onProtectedModeCircleReceived(PeerLink $link, PeerProtectedModeCircleDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->protectedMode?->onCircle($from, $frame->initiatorAgentType, $frame->initiatorAgentIndex, $frame->snapshot);
        }
    }

    /**
     * Routes a received protected-mode refreeze frame to the local handler.
     *
     * Arrives on the leader only, from the initiator's node: the leader closes the window by
     * running the quiesce round again, and sends no follower this frame (HIL-1128).
     *
     * @param PeerLink $link Link the frame arrived on
     * @param PeerProtectedModeRefreezeDTO $frame Received protected-mode refreeze frame
     * @throws PeerTransportException When the coordinator cannot build its cluster descriptor
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function onProtectedModeRefreezeReceived(PeerLink $link, PeerProtectedModeRefreezeDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($from !== null) {
            $this->protectedMode?->onRefreeze($from, $frame->initiatorAgentType, $frame->initiatorAgentIndex);
        }
    }

    /**
     * Selects the authenticated working peers of either role for a freeze or DB re-hydrate barrier.
     *
     * Membership alone does not establish a working route. The existing link inventory excludes
     * candidates, replaced links and connections marked to close, and never includes self.
     *
     * @return list<string> Linked master and slave node ids excluding the local node
     */
    public function followerNodeIds(): array
    {
        return $this->linkedNodeIds();
    }

    /**
     * Entries retain exact route identities; a caller still checks current membership per visit.
     *
     * @return array<string, PeerLink> Original node-to-link map, captured without walking connections
     */
    public function activeLinkSnapshot(): array
    {
        return $this->activeLinks;
    }

    /**
     * @param PeerNodeSession $peer Selected participant of a database replacement round
     * @return ?PeerLink Current route of the same session, including after a redial
     */
    public function activeReHydrateLink(PeerNodeSession $peer): ?PeerLink
    {
        $link = $this->activeLinkToNode($peer->nodeId);
        return $link !== null && $peer->link() === $link ? $link : null;
    }

    /** @return list<string> Working authenticated slaves only */
    public function slaveNodeIds(): array
    {
        return array_values(array_filter($this->linkedNodeIds(),
            fn(string $nodeId): bool => $this->activeLinkToNode($nodeId)?->remoteIdentity()?->role === NodeRole::Slave));
    }

    /**
     * @param string $nodeId Slave destination
     * @param PeerProtectedModeSyncDTO $snapshot State requested on this connection
     * @throws EnvException When the leadership configuration is invalid
     */
    public function sendProtectedModeSync(string $nodeId, PeerProtectedModeSyncDTO $snapshot): void
    {
        $link = $this->activeLinkToNode($nodeId);
        if ($this->leaderNodeId() !== $this->localIdentity->nodeId || $link?->remoteIdentity()?->role !== NodeRole::Slave) {
            return;
        }
        $term = $this->coordinator?->term();
        $syncId = $snapshot->syncId;
        $this->protectedModeSyncLinks[$nodeId] = $link;
        $this->protectedModeSyncIds[$nodeId] = $syncId;
        $lastLift = $this->lastProtectedModeLift;
        // Where this server carries the freeze row, admission must still agree with the requested target.
        $hasSource = Hilos::$rt?->hilosProtectedModeRuntime !== null;
        $phase = $hasSource ? $snapshot->phase : null;
        $freezeId = $hasSource ? $snapshot->payload?->freezeId : null;
        $occupied = $snapshot->payload !== null;
        $link->sendPackedFrame($snapshot, $snapshot->toJson(), mayAdmit: fn (): bool =>
            $this->leaderNodeId() === $this->localIdentity->nodeId && $this->coordinator?->term() === $term
            && $this->activeLinkToNode($nodeId) === $link && $link->nodeSession()?->writer() === $link
            && $this->protectedModeSyncLinks[$nodeId] === $link && $this->protectedModeSyncIds[$nodeId] === $syncId
            && (!$occupied || $this->lastProtectedModeLift === $lastLift)
            && Hilos::$rt?->hilosProtectedModeRuntime?->phase === $phase
            && Hilos::$rt?->hilosProtectedModeRuntime?->freezeId === $freezeId);
    }

    /**
     * @param string $leaderNodeId Leader whose local effects are being continued
     * @param string $syncId Pending request id
     * @return bool Whether the original authenticated connection remains current
     * @throws EnvException When the leadership configuration is invalid
     */
    public function isProtectedModeSyncCurrent(string $leaderNodeId, string $syncId): bool
    {
        $link = $this->activeLinkToNode($leaderNodeId);
        return $this->localIdentity->role === NodeRole::Slave && $leaderNodeId === $this->leaderNodeId()
            && $link !== null && $link === $this->protectedModeSyncLeaderLink && $syncId === $this->protectedModeIncomingSyncId;
    }

    /**
     * @param string $leaderNodeId Leader whose request finished locally
     * @param string $syncId Applied request id
     * @param string $phase Applied phase
     * @throws EnvException When the leadership configuration is invalid
     * @throws PeerTransportException When the acknowledgement is invalid
     */
    public function sendProtectedModeSynced(string $leaderNodeId, string $syncId, string $phase): void
    {
        $link = $this->activeLinkToNode($leaderNodeId);
        if ($this->localIdentity->role !== NodeRole::Slave || $leaderNodeId !== $this->leaderNodeId()
            || $link === null || $link !== $this->protectedModeSyncLeaderLink || $syncId !== $this->protectedModeIncomingSyncId) {
            return;
        }
        $link->sendFrame(new PeerProtectedModeSyncedDTO($syncId, $phase));
    }

    /**
     * @param PeerLink $link Authenticated installed connection
     * @param PeerProtectedModeSyncDTO $frame Leader snapshot
     * @throws EnvException When the leadership or timeout configuration is invalid
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master is not the truth source
     * @throws PeerTransportException When an acknowledgement cannot be built
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function onProtectedModeSyncReceived(PeerLink $link, PeerProtectedModeSyncDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($this->localIdentity->role !== NodeRole::Slave || $from === null || $from !== $this->leaderNodeId()
            || $link->remoteIdentity()?->role !== NodeRole::Master || $this->activeLinkToNode($from) !== $link) {
            return;
        }
        $this->protectedModeSyncLeaderLink = $link;
        $this->protectedModeIncomingSyncId = $frame->syncId;
        $this->protectedMode?->onSync($from, $frame);
    }

    /**
     * @param PeerLink $link Expected slave's installed connection
     * @param PeerProtectedModeSyncedDTO $frame Snapshot acknowledgement
     * @throws EnvException When leadership or initiator placement is invalid
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master is not the truth source
     * @throws PeerTransportException When the current snapshot cannot be built
     */
    public function onProtectedModeSyncedReceived(PeerLink $link, PeerProtectedModeSyncedDTO $frame): void
    {
        $from = $link->remoteIdentity()?->nodeId;
        if ($this->localIdentity->role !== NodeRole::Master || $from === null
            || $this->leaderNodeId() !== $this->localIdentity->nodeId || $link->remoteIdentity()?->role !== NodeRole::Slave
            || $this->activeLinkToNode($from) !== $link || ($this->protectedModeSyncLinks[$from] ?? null) !== $link
            || ($this->protectedModeSyncIds[$from] ?? null) !== $frame->syncId) {
            return;
        }
        $this->protectedMode?->onSynced($from, $frame);
    }

    /**
     * Returns the node id of the current cluster leader for an initiator to address its request.
     *
     * Masters use consensus. A slave addresses the leader from membership while its working link exists.
     *
     * @return ?string Leader node id, or null when leadership is unknown or the cluster is absent
     * @throws EnvException When the cluster-enabled flag value is invalid
     */
    public function leaderNodeId(): ?string
    {
        if ($this->localIdentity->role === NodeRole::Master) {
            return Hilos::$cluster?->leadership()->leaderId();
        }

        $leaderNodeId = $this->placement?->knownLeaderId();

        return $leaderNodeId !== null && $this->hasActiveLinkToNode($leaderNodeId) ? $leaderNodeId : null;
    }

    /**
     * Finds the current host of the initiator through the signal router's placement source.
     *
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @return AgentLocation Current placement of the initiator
     * @throws EnvException When the cluster-enabled flag value is invalid
     */
    public function locateAgent(string $agentType, ?int $agentIndex): AgentLocation
    {
        return Hilos::$cluster?->workerPlacement()?->locate(
            $agentType,
            $agentIndex === null ? null : (string)$agentIndex,
        ) ?? AgentLocation::unknown();
    }

    /**
     * Forwards this initiator node's freeze request to the leader over the peer channel.
     *
     * @param string $leaderNodeId Node id of the current leader
     * @param ProtectedModeEnableSignalData $data Initiator identity and the operation the freeze protects
     */
    public function sendEnable(string $leaderNodeId, ProtectedModeEnableSignalData $data): void
    {
        $this->sendToNode($leaderNodeId, new PeerProtectedModeEnableDTO($data));
    }

    /**
     * Forwards this initiator node's release request to the leader over the peer channel.
     *
     * @param string $leaderNodeId Node id of the current leader
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     */
    public function sendDisable(string $leaderNodeId, string $agentType, ?int $agentIndex): void
    {
        $this->sendToNode($leaderNodeId, new PeerProtectedModeDisableDTO($agentType, $agentIndex));
    }

    /**
     * Broadcasts the freeze order to every follower node.
     *
     * @param ProtectedModeQuiesceData $data Operation and initiator identity the freeze protects
     * @throws PeerTransportException When the descriptor has no barrier generation
     */
    public function broadcastQuiesce(ProtectedModeQuiesceData $data): void
    {
        $this->broadcastToAllPeers(new PeerProtectedModeQuiesceDTO($data));
    }

    /**
     * Opens a direct verification window on every follower node without stopping agents.
     *
     * @param ProtectedModeQuiesceData $data Operation and initiator identity the window protects
     * @throws PeerTransportException When the descriptor has no barrier generation
     */
    public function broadcastWindow(ProtectedModeQuiesceData $data): void
    {
        $this->broadcastToAllPeers(new PeerProtectedModeWindowDTO($data));
    }

    /**
     * Signals the initiator that every node has quiesced and its operation may proceed.
     *
     * @param string $nodeId Node where the initiator agent currently runs
     */
    public function sendReady(string $nodeId): void
    {
        $this->sendToNode($nodeId, new PeerProtectedModeReadyDTO());
    }

    /**
     * Signals the initiator that protected mode was refused and cannot be entered.
     *
     * @param string $initiatorNodeId Node id that hosts the initiator agent
     * @param string $reason Human-readable operator-facing refusal reason
     */
    public function sendRefused(string $initiatorNodeId, string $reason): void
    {
        $this->sendToNode($initiatorNodeId, new PeerProtectedModeRefusedDTO($reason));
    }

    /**
     * Broadcasts the database re-hydrate announcement to every other linked node.
     *
     * Sent by the node whose agent replaced the database, whether master or slave. All nodes hold
     * the same database and each answers for itself and its workers, so the announcement needs
     * no relay through the leader.
     *
     * The number is this node's own and travels as an opaque token: the receivers do not order
     * themselves by it and never compare it with a number of their own, they only return it, so
     * that an answer to a superseded announcement is not credited here (HIL-694).
     *
     * @param int $round Number this node opened its own round under
     */
    public function broadcastDbReHydrate(int $round): void
    {
        $this->broadcastToAllPeers(new PeerDbReHydrateDTO($round));
    }

    /**
     * Reports this node's whole re-hydrate verdict back to the node that announced the swap.
     *
     * @param string $announcerNodeId Node that sent the announcement
     * @param int $round Number that node is waiting under, as its announcement carried it
     * @param bool $ok Whether every process on this node re-read successfully
     * @param list<string> $problems This node's own problem lines, empty when it came back whole
     * @param ?PeerNodeSession $peer Original requester generation when answering a received announcement
     */
    public function sendDbReHydrated(string $announcerNodeId, int $round, bool $ok, array $problems, ?PeerNodeSession $peer = null): void
    {
        $frame = new PeerDbReHydratedDTO($this->localIdentity->nodeId, $round, $ok, $problems);
        if ($peer === null) {
            $this->sendToNode($announcerNodeId, $frame);
            return;
        }
        if (($this->sessions[$peer->nodeId] ?? null) !== $peer || $peer->session->endReason() !== null) {
            return;
        }
        $link = $this->activeReHydrateLink($peer);
        if ($link !== null) {
            $link->sendFrame($frame);
            return;
        }

        // This numbered control reply keeps its place in the requester's session during a cut.
        $json = $frame->toJson();
        if ($json === BaseDTO::JSON_ENCODING_FAILURE) {
            Logger::warning("Peer send refused: JSON encoding failed in the {$frame->getType()} turn");
            return;
        }
        try {
            $peer->session->send($json, $this->frameSlot($frame));
        } catch (InvalidArgumentException | SessionLogicException $failure) {
            Logger::warning("Peer session write refused: {$failure->getMessage()}");
        }
    }

    /**
     * Broadcasts the release order to every follower node.
     */
    public function broadcastLift(): void
    {
        // A direct window broadcasts before its runtime row becomes inactive. Credit can arrive inside the broadcast.
        $this->lastProtectedModeLift = new PeerProtectedModeLiftDTO();
        $this->broadcastToAllPeers($this->lastProtectedModeLift);
    }

    /**
     * Forwards this initiator node's request to open the verification window to the leader.
     *
     * @param string $leaderNodeId Node id of the current leader
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     */
    public function sendVerify(string $leaderNodeId, string $agentType, ?int $agentIndex): void
    {
        $this->sendToNode($leaderNodeId, new PeerProtectedModeVerifyDTO($agentType, $agentIndex));
    }

    /**
     * Broadcasts the verification window to every follower node.
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     */
    public function broadcastVerify(string $agentType, ?int $agentIndex): void
    {
        $this->broadcastToAllPeers(new PeerProtectedModeVerifyDTO($agentType, $agentIndex));
    }

    /**
     * Forwards this initiator node's progress mark to the leader over the peer channel.
     *
     * No broadcast twin, unlike the verification frames: only the leader reads the mark.
     *
     * @param string $leaderNodeId Node id of the current leader
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     */
    public function sendProgress(string $leaderNodeId, string $agentType, ?int $agentIndex): void
    {
        $this->sendToNode($leaderNodeId, new PeerProtectedModeProgressDTO($agentType, $agentIndex));
    }

    /**
     * Forwards this initiator node's minted pass to the leader over the peer channel.
     *
     * @param string $leaderNodeId Node id of the current leader
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @param string $passHash SHA-256 of the minted pass
     */
    public function sendPass(string $leaderNodeId, string $agentType, ?int $agentIndex, string $passHash): void
    {
        $this->sendToNode($leaderNodeId, new PeerProtectedModePassDTO($agentType, $agentIndex, $passHash));
    }

    /**
     * Broadcasts one minted pass to every follower node.
     *
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @param string $passHash SHA-256 of the minted pass
     */
    public function broadcastPass(string $agentType, ?int $agentIndex, string $passHash): void
    {
        $this->broadcastToAllPeers(new PeerProtectedModePassDTO($agentType, $agentIndex, $passHash));
    }

    /**
     * @param string $leaderNodeId Node id of the leader
     * @param string $passHash Hash of the presented pass
     * @param string $sessionTokenHash Hash of the verifier session
     */
    public function sendAdmit(string $leaderNodeId, string $passHash, string $sessionTokenHash): void
    {
        $this->sendToNode($leaderNodeId, new PeerProtectedModeAdmitDTO($passHash, $sessionTokenHash));
    }

    /**
     * @param string $passHash Hash of the presented pass
     * @param string $sessionTokenHash Hash of the verifier session
     */
    public function broadcastAdmit(string $passHash, string $sessionTokenHash): void
    {
        $this->broadcastToAllPeers(new PeerProtectedModeAdmitDTO($passHash, $sessionTokenHash));
    }

    /**
     * Forwards the circle photographed on this initiator node to the leader over the peer channel.
     *
     * @param string $leaderNodeId Node id of the current leader
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @param VerifierCircleSnapshot $snapshot The circle as this node photographed it
     */
    public function sendCircle(string $leaderNodeId, string $agentType, ?int $agentIndex, VerifierCircleSnapshot $snapshot): void
    {
        $this->sendToNode($leaderNodeId, new PeerProtectedModeCircleDTO($agentType, $agentIndex, $snapshot));
    }

    /**
     * Broadcasts the photographed circle to every follower node.
     *
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @param VerifierCircleSnapshot $snapshot The circle as the initiator's node photographed it
     */
    public function broadcastCircle(string $agentType, ?int $agentIndex, VerifierCircleSnapshot $snapshot): void
    {
        $this->broadcastToAllPeers(new PeerProtectedModeCircleDTO($agentType, $agentIndex, $snapshot));
    }

    /**
     * Forwards this initiator node's request to close back out of the window to the leader.
     *
     * @param string $leaderNodeId Node id of the current leader
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     */
    public function sendRefreeze(string $leaderNodeId, string $agentType, ?int $agentIndex): void
    {
        $this->sendToNode($leaderNodeId, new PeerProtectedModeRefreezeDTO($agentType, $agentIndex));
    }

    /**
     * Reports this follower's quiesced state back to the leader that ordered the freeze.
     *
     * @param string $leaderNodeId Node id of the leader that ordered the freeze
     */
    public function sendQuiesced(string $leaderNodeId): void
    {
        $this->sendToNode($leaderNodeId, new PeerProtectedModeQuiescedDTO());
    }

    /**
     * Tells every follower node that every node has stopped its roster, so each writes active.
     *
     * Sent at the end of every quiesce round, before the ready (HIL-1128).
     */
    public function broadcastSettled(): void
    {
        $this->broadcastToAllPeers(new PeerProtectedModeSettledDTO());
    }

    /**
     * Takes a closed working link off its node's route. The close is no departure of the node: the node is judged by its
     * session. A session that lost its writer waits for the node to return, until no link of the node's start number has
     * heard it within the link timeout ({@see self::sessionSilenceDeadline()}); membership, reader interest, the RT copies
     * of its rows and the quorum stay as they were meanwhile, and only the end of the session departs the node
     * ({@see self::onSessionEnded()}). A node that announced its own leave is not waited for: the close of its writer ends
     * its session at once ({@see PeerSessionEndReason::Left}). A master preparing to stop waits for no session: it arms no
     * deadline, and its own closes end none. Candidate and replaced-link closes leave the session as it is.
     *
     * @param PeerLink $link Link that closed
     * @throws RandomException When the end of a leaving node's session meets an entropy refusal in a departure observer
     * @throws HilosException When the disconnect deadline, upload accounting, or the end of a leaving node's session fails
     */
    public function onLinkClosed(PeerLink $link): void
    {
        $failure = null;
        try {
            $dial = $this->dialForLink($link);
            $dial?->ready?->markReady();
            // A seed's link knows its peer by the certificate before the welcome names it: the node's other dial
            // waits for this link while it awaits the welcome ({@see hasDialInProgressTo()}).
            $nodeId = $link->remoteIdentity()?->nodeId ?? ($link->isDialer() ? $this->dialedNodeId($link) : null);
            if ($nodeId !== null) {
                $this->wakeNodeDials($nodeId);
            }
        } catch (Throwable $raised) {
            $failure = $raised;
        }
        try {
            $this->uploadMemory?->onPeerClosed($link);
        } catch (Throwable $raised) {
            $failure ??= $raised;
        }
        if ($this->peerCleanup->terminal) {
            try {
                $this->uploadMemory?->settlePeerTransfers();
            } catch (Throwable $raised) {
                $failure ??= $raised;
            }
        }
        $this->clock?->onLinkClosed($link);
        foreach ($this->candidateLinks as $nodeId => $candidate) {
            if ($candidate === $link) {
                unset($this->candidateLinks[$nodeId]);
            }
        }

        // An upload interruption or session-end callback can close or replace the route.
        $remote = $link->remoteIdentity();
        if ($remote !== null) {
            $held = $this->sessions[$remote->nodeId] ?? null;
            if ($held?->link() === $link) {
                $held->detachFrom($link);
                if (!$this->preparingShutdown && !$this->peerOwnersRetired && $held->session->endReason() === null) {
                    try {
                        if ($held->announcedLeave) {
                            $held->session->end(PeerSessionEndReason::Left);
                        } else {
                            $held->disconnectDeadline = $this->sessionSilenceDeadline($held, $link->silenceDeadline());
                            $this->armDisconnectTimer($held);
                            Logger::info("Peer link to {$remote->nodeId} cut; session waits until it resumes or "
                                . sprintf('%.1f', $held->disconnectDeadline - self::monotonicNow()) . 's pass');
                        }
                    } catch (Throwable $raised) {
                        $failure ??= $raised;
                    }
                }
            }
            $readers = $this->readerSessions[$remote->nodeId] ?? null;
            if ($readers !== null && $readers->session->endReason() !== null && $readers->boundLink() === null) {
                unset($this->readerSessions[$remote->nodeId]);
            }
            if (($this->activeLinks[$remote->nodeId] ?? null) === $link) {
                $this->dropRoute($remote->nodeId);
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * The moment a session left without its writer runs out: the latest input from its node on any link of the session's
     * start number - the writer that closed, the links still bound to the session, the candidate - plus the link timeout,
     * which is the latest moment one of them falls silent ({@see PeerLink::silenceDeadline()}). A link of another start
     * number is another run of the node and keeps nothing of this session alive. The closing writer counts too, as the
     * floor: one that closed on its own silence has its own deadline behind it, so the moment is still ahead only while
     * another link of that start has heard the node within the timeout ({@see PeerLink::onClose()}). When the moment comes
     * it is taken again over the links still open, with the deadline armed as the floor: a link whose last input came no
     * later than that deadline moves the end further ({@see self::sessionForAdmission()}). A link heard after it keeps
     * nothing alive: the window had run out by then, whatever that link had heard before.
     *
     * @internal Public for the one writer that closes ({@see PeerLink::onClose()}).
     *
     * @param PeerNodeSession $held Session without a writer
     * @param float $floor Moment the session cannot end before: the closing writer's own, or the deadline already armed
     * @param ?float $heardBy Latest input that still counts - the deadline armed - or null for any input so far
     * @return float Monotonic seconds the session ends at unless a writer attaches first
     */
    public function sessionSilenceDeadline(PeerNodeSession $held, float $floor, ?float $heardBy = null): float
    {
        $deadline = $floor;
        foreach ([$this->candidateLinks[$held->nodeId] ?? null, ...$held->boundLinks()] as $link) {
            if ($link?->remoteStart() === $held->remoteStart && ($heardBy === null || $link->lastHeardAt() <= $heardBy)) {
                $deadline = max($deadline, $link->silenceDeadline());
            }
        }

        return $deadline;
    }

    /**
     * Takes the node's working link off the route: frames to the node no longer go out on it. This alone is no
     * departure of the node ({@see self::departNode()}).
     *
     * @param string $nodeId Node whose working link closed or whose session ended
     */
    private function dropRoute(string $nodeId): void
    {
        unset($this->activeLinks[$nodeId]);
        unset($this->protectedModeNodeReports[$nodeId]);
        if ($this->protectedMode instanceof ProtectedModeSyncScheduler) {
            $this->protectedMode->noteSlaveSyncChanged();
        }
    }

    /**
     * The node's session ended, and the node departs with it: once per session, whatever the reason. A working link of
     * that session still on the route - a resend buffer that overflowed, a session ended under a live link - leaves the
     * route here. The node is the one its writers last certified ({@see PeerNodeSession::$identity}); a session no writer
     * ever took has no node to depart. A node that already announced its own leave is offline, and the membership
     * observers are not told twice; its RT copies going stale and the fast path of the election still follow.
     *
     * @param PeerNodeSession $ended Session that ended, already taken off the books
     * @param PeerSessionEndReason $reason Why it ended
     * @throws RandomException When a departure observer encounters an entropy refusal
     * @throws HilosException When RT recovery or a membership or quorum observer fails
     */
    private function departNode(PeerNodeSession $ended, PeerSessionEndReason $reason): void
    {
        if (($this->activeLinks[$ended->nodeId] ?? null)?->nodeSession() === $ended) {
            $this->dropRoute($ended->nodeId);
        }
        $remote = $ended->identity;
        $registry = $this->registry();
        if ($remote === null || $registry === null) {
            return;
        }

        $now = microtime(true);
        Logger::info("Peer left: {$remote->nodeId} ({$reason->value})");

        // Each observer is owed the departure even if an earlier observer could not finish its own work.
        $failure = null;
        $notify = static function (Closure $step) use (&$failure): void {
            try {
                $step();
            } catch (RandomException $fatal) {
                throw $fatal;
            } catch (Throwable $raised) {
                $failure ??= $raised;
            }
        };
        // The node's session is over, so its RT deltas stop arriving here and the copies this node
        // holds of its rows stop being current (HIL-711). Told outside the branch below on purpose:
        // that one is silent when the node was already marked offline by its own graceful leave, and
        // the end of a session under a node believed offline is precisely the case where replication
        // has just stopped and nothing else would say so.
        $notify(static fn () => Hilos::$cluster?->rtSyncSink()?->noteNodeUnreachable($remote->nodeId, $now));

        if ($registry->markOffline($remote->nodeId, $now)) {
            $notify(fn () => $this->coordinator?->noteMembershipChanged());
            $notify(fn () => $this->reconcilePeerDial(ClusterNode::fromIdentity($remote, false, $now)));
            $notify(fn () => $this->notifyLeft($remote, $now));
        }

        // Fast-path leader-loss: the end of the node's session marks it offline at once, so
        // a follower can react then instead of waiting out the election timeout.
        $notify(fn () => $this->coordinator?->noteNodeOffline($remote->nodeId));
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Reports a node coming online to the membership observer.
     *
     * The registry already merged the record; this only fans the transition out to
     * the daemon's {@see DaemonManager::onNodeJoined} hook via
     * the cluster context. A no-op when the context is absent (non-daemon process).
     *
     * @param NodeIdentity $identity Node that came online
     * @param float $now Microtime of the transition
     */
    private function notifyJoined(NodeIdentity $identity, float $now): void
    {
        Hilos::$cluster?->notifyNodeJoined(ClusterNode::fromIdentity($identity, true, $now));
    }

    /**
     * Reports a node going offline to the membership observer.
     *
     * The registry already marked the node offline; this only fans the transition
     * out to the daemon's {@see DaemonManager::onNodeLeft} hook
     * via the cluster context. A no-op when the context is absent.
     *
     * @param NodeIdentity $identity Node that went offline
     * @param float $now Microtime of the transition
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    private function notifyLeft(NodeIdentity $identity, float $now): void
    {
        // A departure withdraws collection interest even when the session can still resume.
        // The peer announces what it reads again on its next handshake.
        $this->nodeReaderMap->release($identity->nodeId);

        Hilos::$cluster?->notifyNodeLeft(ClusterNode::fromIdentity($identity, false, $now));
    }

    /**
     * A neighbour can introduce a node offline. While our own session with that node lives,
     * only its own word can change its membership, including between writers (HIL-746, HIL-1059).
     *
     * @param PeerNodeSession $source Owner that supplied the entry
     * @param PeerNodeEntry $entry Received node entry
     * @param ?PeerLink $writer Exact writer when merging a live replacement's handshake
     * @throws HilosException When the observed membership changes quorum and its duties fail
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function mergeEntry(PeerNodeSession $source, PeerNodeEntry $entry, ?PeerLink $writer = null): void
    {
        $registry = $this->registry();
        $direct = $this->sessions[$entry->nodeId] ?? null;
        if ($registry === null || $entry->nodeId === $this->localIdentity->nodeId
            || ($writer !== null && !$this->isCurrentMembershipSession($source, $writer))
            || ($direct !== null && $direct !== $source && $this->isCurrentMembershipSession($direct))) {
            return;
        }
        $now = microtime(true);
        $identity = $entry->toIdentity();
        if (!$registry->mergeMembership($identity, $now)) {
            return;
        }

        $online = $writer === null ? null : $this->onlineNodeById($registry, $identity->nodeId);
        $canNotify = fn (): bool => $writer === null || $this->isCurrentMembershipObservation($source, $registry, $online);
        $this->coordinator?->noteMembershipChanged();
        if (!$canNotify()) {
            return;
        }
        $this->reconcilePeerDial(ClusterNode::fromIdentity($identity, $registry->isOnline($identity->nodeId), $now));
        if (!$canNotify()) {
            return;
        }
        $this->wakeNodeDials($identity->nodeId);
        if ($this->onlineNodeById($registry, $entry->nodeId) !== null) {
            $this->notifyJoined($identity, $now);
        }
    }

    /**
     * Re-announces the local node's current registry record to every peer.
     *
     * Invoked by the control-plane reload after the local role, capabilities, or
     * address were refreshed: it reads the freshly-merged local record from the
     * master registry and publishes the change to every membership recipient. A no-op when the registry or the local record is absent.
     *
     * @throws HilosException When the observed membership changes quorum and its duties fail
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function announceLocalNode(): void
    {
        $registry = $this->registry();
        if ($registry === null) {
            return;
        }

        $this->coordinator?->noteMembershipChanged();
        $this->reconcilePeerDials();
        foreach ($registry->snapshot() as $node) {
            if ($node->nodeId === $this->localIdentity->nodeId) {
                $this->membershipTopic->recordLocal(PeerNodeEntry::fromNode($node));
                return;
            }
        }
    }

    /**
     * Returns the online master-role node ids from the registry, including self.
     *
     * Backs the coordinator's quorum check. Online means this node's own session with the
     * node has not ended; a neighbour's word about a master does not count (HIL-1059). A registry
     * hiccup yields an empty set, which the coordinator reads as no quorum — the safe,
     * leadership-dropping side.
     *
     * @return list<string> Online master node ids
     */
    public function onlineMasterIds(): array
    {
        $registry = $this->registry();
        if ($registry === null) {
            return [];
        }

        $ids = [];
        foreach ($registry->snapshot() as $node) {
            if ($node->online && $node->role === NodeRole::Master) {
                $ids[] = $node->nodeId;
            }
        }

        return $ids;
    }

    /**
     * @param int $term Local coordinator's current term
     * @param bool $leads Leadership claim for the membership picture
     * @throws ClusterException When the local leadership claim cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function publishLeadership(int $term, bool $leads): void
    {
        $this->membershipTopic->publishLeadership($term, $leads);
    }

    /**
     * Sends a consensus frame to every handshaked master peer.
     *
     * @param PeerDTO $frame Consensus frame to broadcast
     */
    public function broadcastToMasters(PeerDTO $frame): void
    {
        $this->fanOutFrame(
            $frame,
            static fn(NodeIdentity $node): bool => $node->role === NodeRole::Master,
        );
    }

    /** @param UploadMemoryMaster $master Existing node-wide upload owner */
    public function setUploadMemoryMaster(UploadMemoryMaster $master): void
    {
        $this->uploadMemory = $master;
        $master->setPeerServer($this, $this->localIdentity->nodeId);
    }

    /**
     * @param string $nodeId Receiver identity captured by ordered acquisition
     * @return ?PeerLink Current real incarnation, or null while unlinked
     */
    public function uploadLinkToNode(string $nodeId): ?PeerLink
    {
        return $this->activeLinkToNode($nodeId);
    }

    /**
     * @param PeerLink $link Actual handshaked incarnation
     * @param PeerDTO $frame Upload control metadata
     * @throws PeerTransportException When upload budgeting is unavailable or the request is invalid
     * @throws HilosException When the owning master cannot reconcile its ledger
     */
    public function onUploadControlReceived(PeerLink $link, PeerDTO $frame): void
    {
        if ($this->uploadMemory === null) {
            throw new PeerTransportException('Peer upload control has no master ledger');
        }
        $this->uploadMemory->onPeerControl($link, $frame);
    }

    /** @param PeerDTO $frame Control frame for every peer, including slaves */
    private function broadcastToAllPeers(PeerDTO $frame): void
    {
        $this->fanOutFrame($frame);
    }

    /**
     * Sends a consensus frame through the addressed peer transport.
     *
     * @param string $nodeId Target master node id
     * @param PeerDTO $frame Consensus frame to send
     */
    public function sendToMaster(string $nodeId, PeerDTO $frame): void
    {
        $this->sendToNode($nodeId, $frame);
    }

    /**
     * @param string $nodeId Destination of this request
     * @param PeerDTO $frame Request payload
     * @param Closure(PeerRequestOutcome): void $onOutcome Called once on a later master turn
     * @param ?Closure(): bool $mayAdmit Permission checked when this request can enter its session
     */
    public function request(string $nodeId, PeerDTO $frame, Closure $onOutcome, ?Closure $mayAdmit = null): void
    {
        $session = $this->sessionForAdmission($nodeId);
        $request = $this->requests->open($session, $onOutcome);
        if ($session === null) {
            return;
        }
        try {
            if ($frame instanceof PeerPlacementRequestDTO
                || ($frame instanceof PeerSignalDTO && $frame->uploadReservation === null && PeerRequestWire::confirmsSignal($frame->signal))) {
                $deadline = $this->requestTimeMs() + ($frame->frameDelivery()->requestDeadlineMs ?? PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS);
                $line = new PeerRequestWire($request->id, $deadline)->line($frame);
                if ($this->sendNodeFrame($nodeId, $frame, $line, $mayAdmit, $request)) {
                    return;
                }
            }
        } catch (PeerTransportException $failure) {
            Logger::warning("Peer request packing failed: {$failure->getMessage()}");
        }
        $this->refuseRequestAdmission($session, $request);
    }

    /**
     * @internal
     * @param PeerNodeSession $session Exact destination of the refused write turn
     * @param PeerPendingRequest $request Request that could not enter that session
     */
    public function refuseRequestAdmission(PeerNodeSession $session, PeerPendingRequest $request): void
    {
        $this->requests->settle($session, $request->id, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
    }

    /** @return int Current UTC milliseconds on this node */
    private function requestTimeMs(): int
    {
        return $this->requestNowMs === null ? TimeHelper::nowMs() : ($this->requestNowMs)();
    }

    /**
     * @param PeerNodeSession $session Exact generation to which the outcome belongs
     * @param PeerRequestWire $wire Sender's request coordinates
     * @param Closure(PeerRequestReply): void $handle Subsystem handler after validation of the handshake and payload
     * @param bool $signal Whether the recipient owns the deadline through the first worker byte
     */
    public function receiveRequest(PeerNodeSession $session, PeerRequestWire $wire, Closure $handle, bool $signal = false): void
    {
        $nodeId = $session->nodeId;
        $original = WeakReference::create($session);
        $send = function (PeerRequestOutcome $outcome) use ($nodeId, $original, $wire): void {
            $held = $this->sessionForAdmission($nodeId);
            if ($held !== null && $held === $original->get() && !$this->peerOwnersRetired) {
                $frame = new PeerRequestOutcomeDTO($wire->requestId, $outcome->outcome, $outcome->reason, $outcome->reply, $outcome->until);
                $this->sendPackedToSession($held, $frame, $frame->toJson());
            }
        };
        if ($this->requestTimeMs() >= $wire->deadlineAtMs) {
            $send(new PeerRequestOutcome(DeliveryOutcome::Expired));
            return;
        }
        $reply = new PeerRequestReply($send, $session->deferredReplies);
        try {
            if ($signal) {
                $reply->watchSignal($this->signalDeadlines, $wire->deadlineAtMs);
            }
            if (!$reply->withdrawSignalIfDue()) {
                $handle($reply);
            }
        } catch (Throwable $failure) {
            Logger::warning("Peer request handler failed: {$failure->getMessage()}");
            $reply->handlerFailed();
            return;
        }
        $reply->returned();
    }

    /**
     * @param PeerNodeSession $session Generation on which the outcome arrived
     * @param PeerRequestOutcomeDTO $frame Recipient decision for one outstanding request
     */
    public function receiveRequestOutcome(PeerNodeSession $session, PeerRequestOutcomeDTO $frame): void
    {
        $this->requests->settle($session, $frame->requestId, new PeerRequestOutcome($frame->outcome, $frame->reason, $frame->reply, $frame->until));
    }

    /**
     * Sends to the active route or admits numbered control to the addressed generation.
     *
     * Unlike {@see sendToMaster()}, placement addresses any node — a data-plane slave
     * hosts placed agents — so no role filter applies.
     *
     * @param string $nodeId Target node id
     * @param PeerDTO $frame Placement frame to send
     * @param ?Closure(): bool $mayAdmit Local permission checked at the frame's admission turn
     * @return bool True when transport accepted the main frame, queued its RT turn, or skipped it at the caller's request
     */
    public function sendToNode(string $nodeId, PeerDTO $frame, ?Closure $mayAdmit = null): bool
    {
        return $this->sendNodeFrame($nodeId, $frame, null, $mayAdmit);
    }

    /**
     * @param string $nodeId Addressed peer
     * @param PeerDTO $frame Payload whose order governs the send
     * @param ?string $json Payload with request coordinates, or null to encode the frame after route selection
     * @param ?Closure(): bool $mayAdmit Local permission checked at the frame's admission turn
     * @param ?PeerPendingRequest $request Local request awaiting a handoff position
     * @return bool Whether the addressed generation accepted the frame
     */
    private function sendNodeFrame(
        string $nodeId, PeerDTO $frame, ?string $json, ?Closure $mayAdmit = null, ?PeerPendingRequest $request = null,
    ): bool {
        $link = $this->activeLinkToNode($nodeId);
        if ($link === null) {
            $held = $this->sessions[$nodeId] ?? null;
            if ($this->peerOwnersRetired || $held === null || ($this->deliveryNodeId === $nodeId && $this->deliverySession !== $held)
                || !$frame->frameDelivery()->isNumbered()) {
                return false;
            }
            return $this->sendPackedToSession($held, $frame, $json ?? $frame->toJson(), $mayAdmit, $request) !== PeerSendAdmission::Refused;
        }
        return $link->sendPackedFrame($frame, $json ?? $frame->toJson(), mayAdmit: $mayAdmit, request: $request) !== PeerSendAdmission::Refused;
    }

    /**
     * @param PeerNodeSession $held Exact generation receiving the frame
     * @param PeerDTO $frame Main frame determining RT order and session numbering
     * @param string $json Main frame encoded by the sender
     * @param ?Closure(): bool $mayAdmit Local permission checked by the writer, or as the frame takes its position without one
     * @param ?PeerPendingRequest $request Request waiting for its numbered position
     * @param ?Closure(PeerSession, int): void $positionAssigned Receives the numbered position after the RT turn
     * @return PeerSendAdmission Disposition of the frame on the current writer, in the resend buffer or in its turn behind RT writes
     */
    private function sendPackedToSession(
        PeerNodeSession $held, PeerDTO $frame, string $json, ?Closure $mayAdmit = null, ?PeerPendingRequest $request = null,
        ?Closure $positionAssigned = null,
    ): PeerSendAdmission {
        $writer = $held->writer();
        if ($writer !== null) {
            return $writer->sendPackedFrame($frame, $json, positionAssigned: $positionAssigned, mayAdmit: $mayAdmit, request: $request);
        }
        $turn = PeerPackedTurn::pack($this, $frame, $json, $request);
        if ($turn === null) {
            return PeerSendAdmission::Refused;
        }
        return PeerLink::queueForSession($this, $held, $frame, $turn, $mayAdmit, $positionAssigned);
    }

    /**
     * @internal Numbers one packed turn into a session that has no writer now, for its next connection to
     *     carry. A link-local turn is refused: it needs a working link.
     *
     * @param PeerNodeSession $held Exact generation receiving the turn
     * @param PeerPackedTurn $turn Packed prefix and main frame
     * @param ?Closure(PeerSession, int): void $positionAssigned Reports the numbered position of the frame
     * @param ?Closure(): bool $mayAdmit Local permission checked before numbering
     * @return PeerSendAdmission Disposition of the main frame in the resend buffer
     */
    public function admitToSession(PeerNodeSession $held, PeerPackedTurn $turn, ?Closure $positionAssigned, ?Closure $mayAdmit): PeerSendAdmission
    {
        if ($mayAdmit !== null && !$mayAdmit()) {
            return $turn->request === null ? PeerSendAdmission::Accepted : PeerSendAdmission::Refused;
        }
        try {
            if ($this->peerOwnersRetired || $this->sessionForAdmission($held->nodeId) !== $held) {
                return PeerSendAdmission::Refused;
            }
            $position = $held->session->nextPosition();
            $admission = $turn->sendTo($held->session);
            if ($positionAssigned !== null && $admission === PeerSendAdmission::Accepted) {
                $positionAssigned($held->session, $position);
            }
            return $admission;
        } catch (InvalidArgumentException | SessionLogicException $failure) {
            Logger::warning("Peer session write refused: {$failure->getMessage()}");
            return PeerSendAdmission::Refused;
        }
    }

    /**
     * Forwards one resolved signal to an agent on another node over the peer channel.
     *
     * The router already resolved the final target on this node; this wraps it in a
     * {@see PeerSignalDTO} stamped with the local node as origin and hands it to the target
     * through the addressed transport. A budgeted upload needs its active link and reservation.
     *
     * @param string $targetNodeId Id of the node hosting the target agent
     * @param string $agentType Resolved target agent type
     * @param ?string $agentIndex Resolved target agent index, or null for a singleton agent
     * @param SignalDTO $signal Signal to deliver on the target node
     * @param bool $placementRecoveryRelay Whether this frame has already crossed to an earlier placement
     * @param ?Closure(PeerRequestOutcome): void $onOutcome Receives the confirmed signal's final outcome
     * @param ?Closure(): bool $mayAdmit Local permission for the numbered signal at its admission turn
     * @return bool True when the transport took responsibility for the request, or accepted or skipped an ordinary send
     */
    public function sendSignalToNode(
        string $targetNodeId,
        string $agentType,
        ?string $agentIndex,
        SignalDTO $signal,
        bool $placementRecoveryRelay = false,
        ?Closure $onOutcome = null,
        ?Closure $mayAdmit = null,
    ): bool
    {
        if ($signal->data instanceof WebSocketFrameBinarySignalDTO && $this->uploadMemory?->isBudgeted($signal->data)) {
            if ($placementRecoveryRelay) {
                return false;
            }
            $link = $this->activeLinkToNode($targetNodeId);
            if ($link === null) {
                return false;
            }
            try {
                $this->uploadMemory->sendPeerSignal($link, $agentType, $agentIndex, $signal);
            } catch (HilosException $e) {
                Logger::warning('Budgeted upload peer delivery refused: ' . $e->getMessage());
                return false;
            }
            return true;
        }

        $frame = new PeerSignalDTO(
            $this->localIdentity->nodeId,
            $targetNodeId,
            $agentType,
            $agentIndex,
            $signal,
            placementRecoveryRelay: $placementRecoveryRelay,
        );
        if ($onOutcome !== null && PeerRequestWire::confirmsSignal($signal)) {
            $this->request($targetNodeId, $frame, $onOutcome, $mayAdmit);
            return true;
        }
        return $this->sendToNode($targetNodeId, $frame, $mayAdmit);
    }

    /**
     * Delivers a received cross-node signal to the resolved agent on this node.
     *
     * Verifies the frame is addressed to this node, then hands the already-resolved target
     * straight to the local delivery sink with its relay and link-bound upload state.
     * A confirmed request keeps its original session's reply until local delivery settles.
     *
     * @param PeerLink $link Link the signal arrived on
     * @param PeerSignalDTO $frame Received signal-forward frame
     * @param ?PeerRequestReply $peerReply Answer owed by a confirmed delivery on this session
     */
    public function onSignalReceived(PeerLink $link, PeerSignalDTO $frame, ?PeerRequestReply $peerReply = null): void
    {
        if ($frame->targetNodeId !== $this->localIdentity->nodeId) {
            $peerReply?->refuse(DeliveryRefusalReason::NoAgent);
            Logger::warning(
                "Dropping peer signal addressed to node '{$frame->targetNodeId}' received on node '{$this->localIdentity->nodeId}'",
            );
            return;
        }

        try {
            if ($frame->uploadReservation !== null) {
                if ($link->remoteIdentity()?->nodeId !== $frame->originNodeId || $this->uploadMemory === null) {
                    throw new PeerTransportException('Budgeted peer upload has no matching link identity or master ledger');
                }
                if ($this->uploadMemory->acceptPeerSignal($link, $frame) === null) {
                    return;
                }
            }
            $signal = $frame->signal;
            if ($signal->data instanceof WebSocketPageSubscribeSignalDTO && PageHandoffIdentity::fromMeta($signal->meta) !== null) {
                $origin = $link->remoteIdentity()?->nodeId;
                $acceptKey = $signal->data->acceptKey;
                if ($origin === null || $origin !== $frame->originNodeId
                    || (isset($signal->meta[PageHandoffIdentity::META_PROOF])
                        && $origin !== (ClusterAcceptKey::nodeOf($acceptKey) ?? Hilos::$cluster?->clientLocation()?->nodeFor($acceptKey)))) {
                    return;
                }
                $meta = $signal->meta;
                unset($meta[PageHandoffIdentity::META_RELAY_FROM], $meta[PageHandoffIdentity::META_REPLY_NODE]);
                if ($frame->placementRecoveryRelay) {
                    $meta[PageHandoffIdentity::META_RELAY_FROM] = $origin;
                } else {
                    unset($meta[PageHandoffIdentity::META_RELAY_LEADER], $meta[PageHandoffIdentity::META_RELAY_TERM],
                        $meta[PageHandoffIdentity::META_RELAY_SEQUENCE]);
                }
                $signal = new SignalDTO($signal->signalSource, $signal->signalType, $signal->signalName, $signal->data, $meta);
            }
            $sink = Hilos::$cluster?->agentSignalSink();
            if ($sink === null) {
                $peerReply?->refuse(DeliveryRefusalReason::NoAgent);
                Logger::warning("Dropping peer signal for agent '{$frame->agentType}': no local agent signal sink registered");
                return;
            }
            $sink->deliverSignalToAgent(
                $frame->agentType,
                $frame->agentIndex,
                $signal,
                $frame->placementRecoveryRelay,
                $frame->uploadReservation !== null,
                $peerReply,
            );
            $peerReply?->defer();
        } catch (Throwable $e) {
            $peerReply?->handlerFailed();
            Logger::warning("Failed to deliver peer signal to agent '{$frame->agentType}': {$e->getMessage()}");
        }
    }

    /**
     * Announces one RT sync fact written on this node to every other node of the mesh.
     *
     * Implements {@see RtSyncMesh}. A fact about an RT collection concerns every node alike, so
     * there is nobody to address:
     * the fact goes to the RT stream of every live node session whose node reads the collection, and
     * each receiver applies it to its read-only copy. The stream is the session's, so a fact taken
     * while a link is being replaced goes on the link that replaced it. A node that departed
     * reads nothing until it announces its interest again, and is re-offered the whole collection
     * when it does; durability is out of scope (HIL-183).
     *
     * @param string $signalType RT sync signal type being announced
     * @param SignalDTO $signal RT sync signal the other nodes apply
     * @param bool $partialOwner Whether this node holds only part of the right over the collection
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    public function broadcastRtSync(string $signalType, SignalDTO $signal, bool $partialOwner = false, ?SignalDispatch $origin = null): void
    {
        $data = $signal->data;
        if (!$data instanceof RtSyncSignalDataInterface || $signal->signalType->getType() !== $signalType) {
            // The daemon announces RT sync facts only; anything else has no operation to stream.
            Logger::warning("Not announcing '{$signalType}' on the RT stream: it carries no RT sync fact of that type");

            return;
        }
        $nodeId = $this->localIdentity->nodeId;
        $delivery = $this->walkRtSyncFanout(
            ($this->sessionIndex ??= new SignalHoldIndex())->candidates(),
            $data,
            $partialOwner,
            fn (string $reader): bool => $this->nodeReaderMap->holds($reader, SourceChange::KIND_RT, $data->collectionKey),
            $nodeId,
            $origin,
        );
        if ($this->capturedBroadcasts !== null) {
            $this->capturedBroadcasts->enqueue($delivery);

            return;
        }
        foreach ($delivery as $_) {
        }
    }

    /**
     * Hands one operation to the RT stream of every live node session whose node reads its collection.
     *
     * @param Generator<int, int> $slots Original generation slots, each assigned once
     * @param RtSyncSignalDataInterface $data RT sync carrier, shared by every stream that takes it
     * @param bool $partialOwner Whether this node holds only part of the right over the collection
     * @param callable(string): bool $reaches Whether the operation reaches the given node
     * @param string $nodeId This node, the origin every receiver checks against its session
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @return Generator<int, void> One session per step after the initial yield
     */
    private function walkRtSyncFanout(
        Generator $slots,
        RtSyncSignalDataInterface $data,
        bool $partialOwner,
        callable $reaches,
        string $nodeId,
        ?SignalDispatch $origin = null,
    ): Generator {
        yield;
        foreach ($slots as $slot) {
            $held = $this->sessionsBySlot[$slot] ?? null;
            if (!$this->peerOwnersRetired && $held !== null && ($this->sessions[$held->nodeId] ?? null) === $held && $reaches($held->nodeId)) {
                $held->rtSyncStream()->send($data, $nodeId, $partialOwner, $origin);
            }
            unset($held);
            yield;
        }
    }

    /**
     * Tells every peer which RT collections this node reads, replacing what it said before.
     *
     * Implements {@see SourceInterestMesh}. Called off the daemon loop, which is where the union
     * of what this node's workers read is known
     * ({@see AgentManagerDaemon::consumeChangedReaderInterest()}).
     *
     * The list is remembered as well as sent, because a broadcast only reaches the nodes linked
     * right now and a peer joining later would otherwise never hear it ({@see onHandshakeComplete()}).
     * Its number goes with it; the nodes linked now are the ones whose answers to it the copies of
     * the collections it adds wait for.
     *
     * @param list<string> $rtCollections RT collections the processes of this node read
     * @param list<string> $dbCollections DB collections the processes of this node read
     * @param int $announcement Number of the announcement
     * @return list<string> Nodes the announcement is written to
     */
    public function announceSourceInterest(array $rtCollections, array $dbCollections, int $announcement): array
    {
        $this->announcedRtInterest = $rtCollections;
        $this->announcedDbInterest = $dbCollections;
        $this->announcedInterestNumber = $announcement;
        $this->broadcastToNodes(
            new PeerSourceInterestDTO($this->localIdentity->nodeId, $rtCollections, $dbCollections, $announcement),
        );

        return $this->linkedNodeIds();
    }

    /**
     * Implements {@see SourceInterestMesh}: the lists announced last go out again under the new number,
     * which the nodes linked later are told as well ({@see onHandshakeComplete()}).
     *
     * @param int $announcement Number of the announcement
     * @return list<string> Nodes the announcement is written to
     */
    public function reannounceSourceInterest(int $announcement): array
    {
        return $this->announceSourceInterest($this->announcedRtInterest, $this->announcedDbInterest, $announcement);
    }

    /**
     * Records what another node reads, and offers it whatever this node owns of the new keys.
     *
     * The frame carries the whole of what that node reads, so it replaces its entry rather than
     * adding to it: a key it no longer names is a key it stopped reading, and merging would keep
     * sending frames for it until the node died.
     *
     * A collection that is new for that node is one it holds no copy of, so a delta would land on
     * nothing - which is why the hand-over runs here as well as off the handshake. It is a
     * top-up and not a condition of anything: the reader's own master decides when the reader may
     * read, out of the replica it already holds.
     *
     * The node id is taken from the frame rather than from the link for the reason the RT sync
     * frames do it: what a node says about itself is what the rest of the mesh keys its map by,
     * and reading it off the link would key this one differently from everybody else's.
     *
     * @param PeerLink $link Link the interest arrived on
     * @param PeerSourceInterestDTO $frame Received reader-interest frame
     */
    public function onSourceInterestReceived(PeerLink $link, PeerSourceInterestDTO $frame): void
    {
        if ($this->sourceInterestDelivery !== null) {
            ($this->sourceInterestDelivery)($this->sourceInterestFrameDelivery($link, $frame));
            return;
        }
        $this->applySourceInterest($frame);
    }

    /**
     * Strikes the linked node off what this node's copies wait for, once it answered an announcement
     * of what this node reads. The frame is read here behind the writes the node streamed before it
     * ({@see PeerLink::readsBehindRtWrites()}), so the snapshots it answers for are ahead of it. An
     * answer naming another node than the link's is refused: a node answers for itself alone.
     *
     * @param PeerLink $link Link the answer arrived on
     * @param PeerSourceInterestAnsweredDTO $frame Received answer
     */
    public function onSourceInterestAnsweredReceived(PeerLink $link, PeerSourceInterestAnsweredDTO $frame): void
    {
        $linkedNodeId = $link->remoteIdentity()?->nodeId;
        if ($frame->nodeId !== $linkedNodeId) {
            Logger::warning("Refusing an answer to this node's interest naming node '{$frame->nodeId}' on the link of '{$linkedNodeId}'");

            return;
        }
        Hilos::$cluster?->rtSyncSink()?->noteSourceInterestAnswered($frame->nodeId, $frame->announcement);
    }

    /**
     * Answers one node's announcement of what it reads, in its turn behind every write and snapshot
     * this node streamed to it before ({@see PeerLink::readsBehindRtWrites()}). A node no longer
     * linked is skipped: its next link repeats the announcement, and that one is answered.
     *
     * Implements {@see RtSyncMesh}.
     *
     * @param string $nodeId Node whose announcement is answered
     * @param int $announcement Number of the announcement
     */
    public function sendSourceInterestAnswered(string $nodeId, int $announcement): void
    {
        $this->activeLinkToNode($nodeId)?->sendFrame(new PeerSourceInterestAnsweredDTO($this->localIdentity->nodeId, $announcement));
    }

    /**
     * Asks a node for one more snapshot of an RT collection through its live session, whichever link
     * writes for it now ({@see PeerNodeSession::requestRtSnapshotAgain()}).
     *
     * @param string $nodeId Node asked
     * @param string $collectionKey Collection whose snapshot was canceled
     * @param bool $byLiveChange Whether a live change of the snapshot's area here canceled it
     * @return bool Whether another snapshot of the collection is asked for and still to come; false with no live session
     */
    public function requestRtSnapshotAgain(string $nodeId, string $collectionKey, bool $byLiveChange): bool
    {
        return ($this->sessions[$nodeId] ?? null)?->requestRtSnapshotAgain($collectionKey, $byLiveChange) ?? false;
    }

    /** @param Closure(Closure(SignalDispatch): Generator<int, void>): void $deliver Exact master's existing guarded source FIFO */
    public function setSourceInterestDelivery(Closure $deliver): void
    {
        $this->sourceInterestDelivery = $deliver;
    }

    /** @param Closure(Closure(SignalDispatch): Generator<int, void>): void $deliver Original binding; an old owner cannot remove its replacement */
    public function removeSourceInterestDelivery(Closure $deliver): void
    {
        if ($this->sourceInterestDelivery === $deliver) {
            $this->sourceInterestDelivery = null;
        }
    }

    /**
     * Applies an operation a linked node streamed to this node's copy of the collection.
     *
     * The operation is applied only as the linked node's own: one naming any other node is
     * refused, so a node cannot speak for a third. Then it goes to the local apply port and stops
     * there - the owner already announced it to everyone, which is the whole echo defense: one
     * hop, no hop counters. The port answers the stream once the operation is applied and its
     * delivery to this node's workers queued ({@see RtSyncStreamSettle}); an unregistered port,
     * a refusal or a failing apply answers it refused, so a bad frame cannot end the daemon loop.
     *
     * The node is the one of the session whose stream read the operation, not of a link: the apply
     * confirms the rows as of the receipt taken when the final part arrived
     * ({@see self::rtSyncReceipt()}), and a link closed since then changes neither - the operation is
     * applied as that node's, and a loss the receipt noted freezes what the operation writes.
     *
     * A snapshot of the node's area of a collection arrives at its head, with no receipt yet, and is
     * checked against the session's node the same way; the port hands its staging back, and the
     * stream advances it as the snapshot's rows arrive ({@see RtSyncSink::stageRemoteRtSnapshot()}).
     * Its publication lifts the holds of the collection's rows in the session that read it, and its
     * cancellation asks the node for another through that session
     * ({@see PeerNodeSession::requestRtSnapshotAgain()}) - while that session is still the node's live
     * one. A snapshot read whole goes on to its answer past the end of its session, and by then the node
     * may have another: the rows that one holds were refused after this snapshot was cut, so it lifts
     * none of them and asks that session for nothing.
     *
     * An operation of a collection this node no longer says it reads is answered applied and not
     * applied: the linked node streamed it before it learned of that, and this node's copy of the
     * collection is being dropped ({@see RtSyncSink::stageRemoteRtSnapshot()} reads a snapshot of it
     * out the same way). The collections no snapshot hands over are applied as before, and so is
     * everything before this node's first announcement.
     *
     * @param string $linkedNodeId Node of the session whose stream read the operation
     * @param RtSyncStreamOperation|RtSyncStreamSnapshot $operation Operation read from its parts, or a snapshot at its head
     * @param Closure(bool, ?SignalDispatch): void $settled The stream's answer
     * @param ?RtReplicaConfirmation $receipt Taken when the final part arrived, or null to take it at the apply
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @param ?PeerNodeSession $reader Session whose stream read the operation, or null when none did: a snapshot
     *        then lifts no hold and asks for no other
     * @return ?Generator<int, RtWork, int, void> The snapshot's staging, or null when answered here
     */
    public function onRtSyncStreamReceived(
        string $linkedNodeId,
        RtSyncStreamOperation|RtSyncStreamSnapshot $operation,
        Closure $settled,
        ?RtReplicaConfirmation $receipt = null,
        ?SignalDispatch $origin = null,
        ?PeerNodeSession $reader = null,
    ): ?Generator {
        if ($operation->originNodeId !== $linkedNodeId) {
            Logger::warning("Refusing a streamed RT write naming node '{$operation->originNodeId}' in the session of '{$linkedNodeId}'");
            $settled(false, $origin);

            return null;
        }
        $sink = Hilos::$cluster?->rtSyncSink();
        if ($sink === null) {
            Logger::warning("Dropping peer RT sync from node '{$linkedNodeId}': no local RT sync sink registered");
            $settled(false, $origin);

            return null;
        }
        if ($operation instanceof RtSyncStreamOperation && $this->announcedInterestNumber > 0
            && !in_array($operation->collectionKey, $this->announcedRtInterest, true)
            && DaemonManager::isHandedOverInSnapshot($operation->collectionKey)) {
            $settled(true, $origin);

            return null;
        }
        if ($operation instanceof RtSyncStreamSnapshot) {
            $collectionKey = $operation->collectionKey;
            $server = WeakReference::create($this);
            $read = $reader === null ? null : WeakReference::create($reader);
            // The session that read the snapshot, while it is still the live session of its node.
            $live = static function () use ($server, $read, $linkedNodeId): ?PeerNodeSession {
                $session = $read?->get();

                return $session !== null && ($server->get()?->sessions[$linkedNodeId] ?? null) === $session ? $session : null;
            };

            return $sink->stageRemoteRtSnapshot(
                $linkedNodeId,
                $operation,
                $settled,
                static function () use ($live, $collectionKey, $origin): void {
                    $live()?->recoverRtSyncStream($collectionKey, $origin);
                },
                static fn (bool $byLiveChange): bool => $live()?->requestRtSnapshotAgain($collectionKey, $byLiveChange) ?? false,
                $origin,
            );
        }

        try {
            $data = $operation->signalData();
            RtSyncStreamSettle::await($data, $settled);
            $sink->applyRemoteRtSync($linkedNodeId, $operation->signalType, $operation->signal($data), $operation->partialOwner, $receipt, $origin);
        } catch (Throwable $e) {
            Logger::warning("Failed to apply peer RT sync from node '{$linkedNodeId}': {$e->getMessage()}");
        }

        return null;
    }

    /**
     * The receipt of an operation whose final part arrives from a node now, for its apply to confirm
     * the rows as of this moment ({@see RtSyncSink::captureRtSyncReceipt()}). Taken by the node of the
     * session, so the link the part came on closing afterwards does not change it.
     *
     * @param string $nodeId Node of the session whose stream took the final part
     * @return ?RtReplicaConfirmation Receipt, or null without a local sink
     */
    public function rtSyncReceipt(string $nodeId): ?RtReplicaConfirmation
    {
        return Hilos::$cluster?->rtSyncSink()?->captureRtSyncReceipt($nodeId);
    }

    /**
     * @param ?Closure(RtSyncStreamChannel, ?SignalDispatch): void $wake The master's pass each session's RT stream is pumped on
     */
    public function setRtSyncStreamWake(?Closure $wake): void
    {
        $this->rtSyncStreamWake = $wake;
    }

    /** @return ?Closure(RtSyncStreamChannel, ?SignalDispatch): void The master's pass a session's RT stream is pumped on; null pumps at once */
    public function rtSyncStreamWake(): ?Closure
    {
        return $this->rtSyncStreamWake;
    }

    /**
     * @param ?Closure(?int, string, list<string>, ?float, ?SignalDispatch): void $hold The master's mark of rows each session's RT
     *        stream holds, given the writing worker - none on a peer session
     */
    public function setRtSyncStreamHold(?Closure $hold): void
    {
        $this->rtSyncStreamHold = $hold;
    }

    /**
     * @return ?Closure(?int, string, list<string>, ?float, ?SignalDispatch): void The master's mark of rows a session's RT stream holds;
     *         null marks them in the master's process alone
     */
    public function rtSyncStreamHold(): ?Closure
    {
        return $this->rtSyncStreamHold;
    }

    /**
     * Announces one DB sync fact written on this node to every other node of the mesh.
     *
     * Implements {@see DbSyncMesh}. The twin of {@see broadcastRtSync()}, and addressed by the
     * same map for a reason of its own: the row lives in the database all the nodes share, so
     * nobody is owed a copy of it - but a node holding none of that collection has nothing to
     * apply the fact into, and its own announced interest is how it says so (HIL-750). A live
     * session that passes the filter keeps the fact across a cut. A departure clears interest,
     * so collection-specific facts skip that peer until it announces the collection again.
     *
     * @param string $signalType DB sync signal type being announced
     * @param SignalDTO $signal DB sync signal the other nodes apply
     * @param ?string $collectionKey Collection the fact belongs to, or null when it names none
     */
    public function broadcastDbSync(string $signalType, SignalDTO $signal, ?string $collectionKey = null): void
    {
        $frame = new PeerDbSyncDTO($this->localIdentity->nodeId, $signalType, $signal);
        if ($collectionKey === null) {
            // Nothing to match an interest against, so the old address stands: everybody. The
            // same fallback the runtime twin keeps, and for the same reason - replicating too
            // widely is the side of the mistake a receiver can still recover from.
            $this->broadcastToNodes($frame);

            return;
        }

        $this->broadcastToNodesHolding($frame, SourceChange::KIND_DB, $collectionKey);
    }

    /**
     * Applies a received DB replica to the rows this node holds.
     *
     * Hands the frame to the local apply port and stops there, exactly as
     * {@see onRtSyncStreamReceived()} does: the writing node already announced the fact to everyone,
     * so passing it on would be an echo. An unregistered sink or a failing apply is dropped and
     * logged, so a bad frame cannot end the daemon loop.
     *
     * @param PeerLink $link Link the replica arrived on
     * @param PeerDbSyncDTO $frame Received DB sync frame
     */
    public function onDbSyncReceived(PeerLink $link, PeerDbSyncDTO $frame): void
    {
        $sink = Hilos::$cluster?->dbSyncSink();
        if ($sink === null) {
            Logger::warning(
                "Dropping peer DB sync from node '{$frame->originNodeId}': no local DB sync sink registered",
            );
            return;
        }

        try {
            $sink->applyRemoteDbSync($frame->originNodeId, $frame->signalType, $frame->signal);
        } catch (Throwable $e) {
            Logger::warning("Failed to apply peer DB sync from node '{$frame->originNodeId}': {$e->getMessage()}");
        }
    }

    /**
     * Hands one area this node owns of an RT collection to a node that reads it, as a snapshot cut
     * into the RT stream of the session with that node: begun on one link, it goes on from the same
     * place on the link that replaces it.
     *
     * Implements {@see RtSyncMesh}. Addressed rather than broadcast: only the joining node, or
     * the one whose copy lost its base, is behind on this collection, and the others would be
     * told to replace a copy that is already current. A node that is not linked is silently
     * skipped — it cannot be behind on anything it is not connected for, and it will be offered
     * the collection when it does join.
     *
     * A node that does not read the collection is skipped for a different reason, and it is the
     * one that makes the addressing whole (HIL-717): a copy sent there would be the last thing
     * that node ever heard about it, since the deltas after it go only to readers. A copy nobody
     * maintains is worse than none - it stays exactly as current as the second it arrived, and
     * whatever reads it later would be served that. The reader this node has yet to hear from is
     * not lost by this: a node announces its interest as its handshake completes and again
     * whenever it moves, and either announcement asks for the hand-over again.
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
    ): void
    {
        $held = $this->sessions[$nodeId] ?? null;
        if ($held === null || !isset($this->activeLinks[$nodeId]) || !$this->nodeReaderMap->holds($nodeId, SourceChange::KIND_RT, $collectionKey)) {
            return;
        }

        $held->rtSyncStream()->sendSnapshot($collectionKey, $scope, $this->localIdentity->nodeId, $partialOwner, origin: $origin);
    }

    /**
     * Asks one node for the collections this node holds nothing of.
     *
     * Implements {@see RtSyncMesh}. Addressed at the peer whose handshake just completed, and
     * sent after this node's interest and its own hand-over: the answer is filtered by the same
     * reader map {@see streamRtSnapshotToNode()} consults, and a request that overtook the
     * interest frame would reach a holder that has never heard this node reads the collection.
     *
     * An empty list is not a frame. It would say nothing a holder could act on — it does not
     * know what this node is missing — and read generously it would ask for the whole runtime
     * of every peer.
     *
     * @param string $nodeId Node being asked
     * @param list<string> $collectionKeys RT collections this node holds nothing of
     */
    public function sendRtSnapshotQueryToNode(string $nodeId, array $collectionKeys): void
    {
        if ($collectionKeys === []) {
            return;
        }

        $this->sendToNode($nodeId, new PeerRtSnapshotQueryDTO($this->localIdentity->nodeId, $collectionKeys));
    }

    /**
     * Asks every linked node for the collections this node holds nothing of.
     *
     * Implements {@see RtSyncMesh}. Through {@see broadcastToNodes()} and deliberately not
     * through {@see broadcastToNodesHolding()}, although a filter by collection looks like the
     * closer fit here: what is wanted is a holder, and a holder need not be a reader. A node
     * that writes a collection without reading it is an ordinary member of this mesh, and the
     * precise question would drop the very peer most likely to be able to answer.
     *
     * @param list<string> $collectionKeys RT collections this node holds nothing of
     */
    public function broadcastRtSnapshotQuery(array $collectionKeys): void
    {
        if ($collectionKeys === []) {
            return;
        }

        $this->broadcastToNodes(new PeerRtSnapshotQueryDTO($this->localIdentity->nodeId, $collectionKeys));
    }

    /**
     * Offers a node that asked the rows of one collection, as written by one node.
     *
     * Implements {@see RtSyncMesh}. The only send of this class that carries RT state this node
     * does not own, and the guard that makes it safe is the same one the owner-driven hand-over
     * uses: the asker must be on record as reading the collection, or the copy would arrive
     * where no delta ever follows it and stay as current as the second it landed.
     *
     * A null origin is this node's own rows, and signing them here is the same thing every other
     * frame this class sends does: the local id lives on the transport, and the daemon above it
     * has no name of its own to give.
     *
     * @param string $nodeId Node that asked for the collection
     * @param ?string $originNodeId Node that wrote these rows, or null when this node wrote them
     * @param string $collectionKey RT collection the rows belong to
     * @param array<string, array<string, mixed>> $rows Rows by state id, as this node holds them
     */
    public function sendRtReplicaOfferToNode(
        string $nodeId,
        ?string $originNodeId,
        string $collectionKey,
        array $rows,
    ): void {
        if ($rows === [] || !$this->nodeReaderMap->holds($nodeId, SourceChange::KIND_RT, $collectionKey)) {
            return;
        }

        $this->sendToNode($nodeId, new PeerRtReplicaOfferDTO(
            $originNodeId ?? $this->localIdentity->nodeId,
            $collectionKey,
            $rows,
        ));
    }

    /**
     * Announces everything this node's agents own of the RT state to every linked peer.
     *
     * Implements {@see RtClaimMesh}. Every peer receives the report, including during an
     * election when the sender may still be waiting for the leader's membership claim.
     * The peer that leads folds it into its map.
     *
     * This node is told first, and without a frame: a leader has no link to itself, and its own
     * agents would otherwise be the one thing its map never held. The fold ignores the call on a
     * node that does not lead, so it is safe wherever this runs.
     *
     * Each link writes the report in its turn behind this node's writes streamed there before it
     * ({@see PeerLink::readsBehindRtWrites()}), and the leader folds it behind its read of them: a claim
     * the report no longer carries is dropped there, and another node's claim to the same rows then
     * stands - so the report never reaches the leader ahead of the last write the dropped claim made.
     *
     * @param list<PeerRtClaimEntry> $claims What each agent of this node owns
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    public function announceRtClaims(array $claims, ?SignalDispatch $origin = null): void
    {
        Hilos::$cluster?->rtClaimSink()?->applyRemoteRtClaims($this->localIdentity->nodeId, $claims, $origin);
        $this->broadcastToNodes(new PeerRtClaimsDTO($this->localIdentity->nodeId, $claims));
    }

    /**
     * Tells one node everything this node's agents own, because that link has just appeared.
     *
     * Implements {@see RtClaimMesh}. The narrow form of {@see announceRtClaims()}: the cue names
     * one peer, so only that peer is short of this report.
     *
     * @param string $nodeId Node to tell
     * @param list<PeerRtClaimEntry> $claims What each agent of this node owns
     */
    public function sendRtClaimsToNode(string $nodeId, array $claims): void
    {
        if ($nodeId === $this->localIdentity->nodeId) {
            Hilos::$cluster?->rtClaimSink()?->applyRemoteRtClaims($this->localIdentity->nodeId, $claims);

            return;
        }

        $this->sendToNode($nodeId, new PeerRtClaimsDTO($this->localIdentity->nodeId, $claims));
    }

    /**
     * Asks every handshaked peer what its agents own of the RT state.
     *
     * Implements {@see RtClaimMesh}. Broadcast where the other two claim frames are addressed,
     * on the same terms {@see PeerPlacementQueryDTO} is: a fresh leader has no map to address
     * anything from, and rebuilding it is exactly what this asks for.
     */
    public function broadcastRtClaimsQuery(): void
    {
        $this->broadcastToNodes(new PeerRtClaimsQueryDTO());
    }

    /**
     * Tells one node that a claim its agent made is refused in favour of another node's.
     *
     * Implements {@see RtClaimMesh}. Sent to the losing node alone: the holder is working
     * correctly and has nothing to be told, and a node with no link right now re-reports the
     * claim on the link that comes back, which is judged again.
     *
     * @param string $nodeId Node whose claim lost
     * @param PeerRtClaimRefusedDTO $refusal What was claimed, by which agent, and who holds it
     */
    public function sendRtClaimRefused(string $nodeId, PeerRtClaimRefusedDTO $refusal): void
    {
        if ($nodeId === $this->localIdentity->nodeId) {
            // The leader can lose to a follower like anybody else - it reports last as readily as
            // first - and there is no link to itself for the verdict to travel over.
            Hilos::$cluster?->rtClaimSink()?->applyRtClaimRefusal($refusal);

            return;
        }

        $this->sendToNode($nodeId, $refusal);
    }

    /**
     * Routes a linked node's request for one more snapshot of a collection to the local sink, so
     * this node cuts its areas of the collection into the stream of the link to it.
     *
     * The asker is read off the frame, the way {@see onRtSnapshotQueryReceived()} reads it: the
     * snapshot is addressed through the reader map, which is keyed by what a node calls itself. A
     * request naming another node than the link's is refused: a node asks for its own copy alone,
     * and the snapshots go into the stream of the node it names.
     *
     * @param PeerLink $link Link the request arrived on
     * @param PeerRtSnapshotRequestDTO $frame Received RT-snapshot-request frame
     */
    public function onRtSnapshotRequestReceived(PeerLink $link, PeerRtSnapshotRequestDTO $frame): void
    {
        $linkedNodeId = $link->remoteIdentity()?->nodeId;
        if ($frame->nodeId !== $linkedNodeId) {
            Logger::warning("Refusing a request for an RT snapshot naming node '{$frame->nodeId}' on the link of '{$linkedNodeId}'");

            return;
        }
        $sink = Hilos::$cluster?->rtSyncSink();
        if ($sink === null) {
            Logger::warning("Dropping peer RT snapshot request from node '{$frame->nodeId}': no local RT sync sink registered");

            return;
        }

        try {
            $sink->answerRtSnapshotRequest($frame->nodeId, $frame->collectionKey);
        } catch (Throwable $e) {
            Logger::warning("Failed to answer peer RT snapshot request from node '{$frame->nodeId}': {$e->getMessage()}");
        }
    }

    /**
     * Routes a received request for a collection to the local sink so this node answers it.
     *
     * The asker is read off the frame rather than off the link, the way {@see onRtSyncStreamReceived()}
     * reads the origin: what a node calls itself is what the reader map is keyed by, and the
     * answer is addressed through that map.
     *
     * @param PeerLink $link Link the request arrived on
     * @param PeerRtSnapshotQueryDTO $frame Received RT-snapshot-query frame
     */
    public function onRtSnapshotQueryReceived(PeerLink $link, PeerRtSnapshotQueryDTO $frame): void
    {
        $sink = Hilos::$cluster?->rtSyncSink();
        if ($sink === null) {
            Logger::warning(
                "Dropping peer RT snapshot query from node '{$frame->nodeId}': no local RT sync sink registered",
            );
            return;
        }

        try {
            $sink->answerRtSnapshotQuery($frame->nodeId, $frame->collectionKeys);
        } catch (Throwable $e) {
            Logger::warning(
                "Failed to answer peer RT snapshot query from node '{$frame->nodeId}': {$e->getMessage()}",
            );
        }
    }

    /**
     * Tops this node's copy of a collection up with the rows a holder offered.
     *
     * The receiving twin of {@see sendRtReplicaOfferToNode()}, and it stops here exactly as
     * {@see onRtSyncStreamReceived()} does: what arrives is applied and never announced on.
     *
     * @param PeerLink $link Link the offer arrived on
     * @param PeerRtReplicaOfferDTO $frame Received RT-replica-offer frame
     */
    public function onRtReplicaOfferReceived(PeerLink $link, PeerRtReplicaOfferDTO $frame): void
    {
        $sink = Hilos::$cluster?->rtSyncSink();
        if ($sink === null) {
            Logger::warning(
                "Dropping peer RT replica offer from node '{$frame->originNodeId}': no local RT sync sink registered",
            );
            return;
        }

        try {
            $sink->applyRemoteRtReplicaOffer($frame->originNodeId, $frame->collectionKey, $frame->rows);
        } catch (Throwable $e) {
            Logger::warning(
                "Failed to apply peer RT replica offer from node '{$frame->originNodeId}': {$e->getMessage()}",
            );
        }
    }

    /**
     * Delivers one signal to a browser attached to another node.
     *
     * The browser address names one node. Its session can hold the signal between connections.
     *
     * @param string $nodeId Id of the node holding the connection
     * @param string $acceptKey Accept key of the connection to deliver to
     * @param SignalDTO $signal Signal to deliver on that node
     * @param ?string $pageRecoveryDeliveryId Original socket token for terminal page recovery
     * @return bool True when the peer transport accepted the frame
     * @throws PeerTransportException When the recovery metadata is invalid for the signal
     */
    public function sendSignalToClientNode(
        string $nodeId, string $acceptKey, SignalDTO $signal, ?string $pageRecoveryDeliveryId = null,
    ): bool {
        return $this->sendToNode($nodeId, new PeerClientSignalDTO(
            $this->localIdentity->nodeId,
            $nodeId,
            $acceptKey,
            $signal,
            $pageRecoveryDeliveryId,
        ));
    }

    /**
     * Delivers a received cross-node signal to the browser attached to this node.
     *
     * Verifies the frame is addressed to this node, then hands the already-resolved accept key
     * straight to the local delivery sink — no re-routing, which structurally rules out a
     * forward loop or a second fan-out. A mismatched target, an unregistered sink, or a failing
     * write is dropped and logged, keeping a bad forward from tearing down the daemon loop.
     *
     * @param PeerLink $link Link the signal arrived on
     * @param PeerClientSignalDTO $frame Received client signal-forward frame
     */
    public function onClientSignalReceived(PeerLink $link, PeerClientSignalDTO $frame): void
    {
        if ($frame->targetNodeId !== $this->localIdentity->nodeId) {
            Logger::warning(
                "Dropping peer client signal addressed to node '{$frame->targetNodeId}'"
                . " received on node '{$this->localIdentity->nodeId}'",
            );
            return;
        }

        $sink = Hilos::$cluster?->clientSignalSink();
        if ($sink === null) {
            Logger::warning(
                "Dropping peer client signal for '{$frame->acceptKey}': no local client signal sink registered",
            );
            return;
        }

        try {
            $signal = $frame->signal;
            if (($signal->meta[PageHandoffIdentity::META_PROOF] ?? null) === PageHandoffIdentity::PROBE) {
                if ($link->remoteIdentity()?->nodeId !== $frame->originNodeId) {
                    return;
                }
                $signal = new SignalDTO(
                    $signal->signalSource, $signal->signalType, $signal->signalName, $signal->data,
                    [...$signal->meta, PageHandoffIdentity::META_REPLY_NODE => $frame->originNodeId],
                );
            }
            $sink->deliverSignalToClient($frame->acceptKey, $signal, $frame->pageRecoveryDeliveryId);
        } catch (Throwable $e) {
            Logger::warning("Failed to deliver peer client signal to '{$frame->acceptKey}': {$e->getMessage()}");
        }
    }

    /**
     * Carries an agent's HTTP reply to the node holding the parked connection.
     *
     * The origin session can hold the reply during a cut. The parked connection has its own deadline.
     *
     * @param string $nodeId Id of the node holding the parked connection
     * @param SignalDTO $signal HTTP_REPLY signal to write on that node
     * @return bool True when the peer transport accepted the frame
     */
    public function sendHttpReplyToNode(string $nodeId, SignalDTO $signal): bool
    {
        return $this->sendToNode($nodeId, new PeerHttpReplyDTO($this->localIdentity->nodeId, $nodeId, $signal));
    }

    /**
     * @param string $nodeId Node holding the console connection
     * @param SignalDTO $signal COMMAND_REPLY signal to write there
     * @return bool True when the peer transport accepted the reply or queued its RT turn
     */
    public function sendCommandReplyToNode(string $nodeId, SignalDTO $signal): bool
    {
        return $this->sendToNode($nodeId, new PeerCommandReplyDTO($this->localIdentity->nodeId, $nodeId, $signal));
    }

    /**
     * Writes a received cross-node HTTP reply to the connection this node parked for it.
     *
     * Verifies the frame is addressed to this node, then hands the reply straight to the local
     * sink - no re-routing, as for a client signal. A mismatched target, an unregistered sink,
     * or a failing write is dropped and logged, keeping a bad forward from tearing down the
     * daemon loop.
     *
     * @param PeerLink $link Link the reply arrived on
     * @param PeerHttpReplyDTO $frame Received HTTP reply-forward frame
     */
    public function onHttpReplyReceived(PeerLink $link, PeerHttpReplyDTO $frame): void
    {
        if ($frame->targetNodeId !== $this->localIdentity->nodeId) {
            Logger::warning(
                "Dropping peer HTTP reply addressed to node '{$frame->targetNodeId}'"
                . " received on node '{$this->localIdentity->nodeId}'",
            );
            return;
        }

        $sink = Hilos::$cluster?->clientSignalSink();
        if ($sink === null) {
            Logger::warning("Dropping peer HTTP reply from node '{$frame->originNodeId}': no local client signal sink registered");
            return;
        }

        try {
            $sink->deliverHttpReply($frame->signal);
        } catch (Throwable $e) {
            Logger::warning("Failed to deliver peer HTTP reply from node '{$frame->originNodeId}': {$e->getMessage()}");
        }
    }

    /**
     * Writes a cross-node command reply straight to the asking node's held connection.
     *
     * @param PeerLink $link Link the reply arrived on
     * @param PeerCommandReplyDTO $frame Received command reply frame
     */
    public function onCommandReplyReceived(PeerLink $link, PeerCommandReplyDTO $frame): void
    {
        if ($frame->targetNodeId !== $this->localIdentity->nodeId) {
            Logger::warning(
                "Dropping peer command reply addressed to node '{$frame->targetNodeId}'"
                . " received on node '{$this->localIdentity->nodeId}'",
            );
            return;
        }

        $sink = Hilos::$cluster?->clientSignalSink();
        if ($sink === null) {
            Logger::warning("Dropping peer command reply from node '{$frame->originNodeId}': no local client signal sink registered");
            return;
        }

        try {
            $sink->deliverCommandReply($frame->signal);
        } catch (Throwable $e) {
            Logger::warning("Failed to deliver peer command reply from node '{$frame->originNodeId}': {$e->getMessage()}");
        }
    }

    /**
     * Asks every other node to fan one signal out to the browsers it holds.
     *
     * Implements {@see ClientMesh}. The unaddressed twin of {@see sendSignalToClientNode()},
     * and unaddressed by necessity rather than by convenience: only the node a browser hangs
     * on can say whether it is subscribed, so the frame names the signal and leaves the
     * resolving to each receiver. Best-effort like every other broadcast here — a node that is
     * not linked misses it, and a fan-out has no backlog to catch up from.
     *
     * @param SignalDTO $signal Signal every node expands against its own subscription registry
     */
    public function broadcastClientFanout(SignalDTO $signal): void
    {
        $this->broadcastToNodes(new PeerClientFanoutDTO($this->localIdentity->nodeId, $signal));
    }

    /**
     * Captures recipients when the master dispatcher opens the browser fan-out.
     *
     * @param SignalDTO $signal Original browser fan-out
     * @return Generator<int, void> Effect-free initial yield, then one recipient visit per step
     */
    public function clientFanoutDelivery(SignalDTO $signal): Generator
    {
        return $this->fanoutDelivery(new PeerClientFanoutDTO($this->localIdentity->nodeId, $signal));
    }

    /**
     * Runs the existing announcement hook once, capturing its broadcasts at their
     * original call sites. It neither drives the event loop nor changes any peer wire frame.
     *
     * @param Closure(): void $announce Existing master announcement hook
     * @return Generator<int, void> Captured broadcasts in their original FIFO, one candidate visit per step
     */
    public function captureBroadcastDelivery(Closure $announce): Generator
    {
        $previous = $this->capturedBroadcasts;
        $captured = new SplQueue();
        $this->capturedBroadcasts = $captured;
        try {
            $announce();
        } finally {
            $this->capturedBroadcasts = $previous;
        }

        return $this->walkCapturedBroadcasts($captured);
    }

    /**
     * Resolves the exact original roster slot before invoking the existing send door once.
     * A missing or replaced slot permits numbered control to use only the captured node session.
     *
     * @param string $nodeId Addressed node
     * @param Closure(): void $deliver Existing addressed delivery and its outcome handling
     * @return Generator<int, void> Constant-time membership preparation and one scoped delivery attempt
     */
    public function addressedDelivery(string $nodeId, Closure $deliver): Generator
    {
        $link = $this->activeLinks[$nodeId] ?? null;
        $slot = $link === null ? null : ($this->peerSlots[$link] ?? null);
        return $this->walkAddressedDelivery($nodeId, $link, $slot, $this->sessions[$nodeId] ?? null, $deliver);
    }

    /**
     * Captures a route before a retained source build. The predicate owns neither the server
     * nor the link, and a route that was absent, replaced or detached cannot become valid later.
     *
     * @param string $nodeId Original addressed node
     * @return Closure(): bool Whether that exact transport slot still answers for the node
     */
    public function nodeRouteGuard(string $nodeId): Closure
    {
        $server = WeakReference::create($this);
        $link = $this->activeLinks[$nodeId] ?? null;
        $slot = $link === null ? null : ($this->peerSlots[$link] ?? null);
        $link = $link === null ? null : WeakReference::create($link);
        return static function () use ($server, $link, $slot, $nodeId): bool {
            $owner = $server->get();
            $original = $link?->get();
            return $owner !== null && $original !== null && $slot !== null
                && $owner->isCurrentClient($slot, $original) && ($owner->activeLinks[$nodeId] ?? null) === $original;
        };
    }

    /**
     * Captures the node's session before a retained hand-over of RT areas. What the hand-over sends
     * goes into the session's RT stream and keeps its turn there through a change of link, so the
     * guard holds across a replacement, unlike {@see self::nodeRouteGuard()}. It fails for good once
     * that session ended or stood without a writer - at the moment it is asked, or at any moment since
     * the capture ({@see PeerNodeSession::$writerLosses}): a session that resumes later is handed
     * everything over on its handshake, and the rest of this hand-over would only follow it out of turn.
     * A node with no working link at the capture is never valid.
     *
     * @param string $nodeId Original addressed node
     * @return Closure(): bool Whether that exact session has carried the hand-over without a break so far
     */
    public function nodeSessionGuard(string $nodeId): Closure
    {
        $server = WeakReference::create($this);
        $held = isset($this->activeLinks[$nodeId]) ? ($this->sessions[$nodeId] ?? null) : null;
        $broken = $held === null;
        $losses = $held?->writerLosses;
        $held = $held === null ? null : WeakReference::create($held);
        return static function () use ($server, $held, $losses, $nodeId, &$broken): bool {
            if (!$broken) {
                $original = $held?->get();
                $broken = $original === null || $original->writer() === null || $original->writerLosses !== $losses
                    || ($server->get()?->sessions[$nodeId] ?? null) !== $original;
            }
            return !$broken;
        };
    }

    /**
     * Asks all other masters to close sibling sockets of a rotated session.
     *
     * @param list<string> $acceptKeys Sibling keys not held by this master
     */
    public function broadcastConnectionDrop(array $acceptKeys): void
    {
        $this->broadcastToMasters(new PeerConnectionDropDTO($this->localIdentity->nodeId, $acceptKeys));
    }

    /**
     * Delivers a sibling-drop request to this master's connection sink without forwarding it.
     *
     * @param PeerLink $link Link the request arrived on
     * @param PeerConnectionDropDTO $frame Received connection-drop frame
     */
    public function onConnectionDropReceived(PeerLink $link, PeerConnectionDropDTO $frame): void
    {
        $sink = Hilos::$cluster?->clientSignalSink();
        if ($sink === null) {
            Logger::warning(
                "Dropping peer connection drop from node '{$frame->originNodeId}':"
                . ' no local client signal sink registered',
            );
            return;
        }

        try {
            $sink->dropConnectionsForNode($frame->originNodeId, $frame->acceptKeys);
        } catch (Throwable $e) {
            Logger::warning(
                "Failed to drop peer connections from node '{$frame->originNodeId}': {$e->getMessage()}",
            );
        }
    }

    /**
     * Broadcasts a page access re-decision announcement to every other node, on each link behind
     * the RT writes this node streamed there before it ({@see PeerLink::sendPackedFrame()}).
     *
     * @param SignalDTO $signal By-user or by-connection announcement
     */
    public function broadcastPageAccessReassess(SignalDTO $signal): void
    {
        $this->broadcastToNodes(new PeerPageAccessReassessDTO($this->localIdentity->nodeId, $signal));
    }

    /**
     * Gives a received page access re-decision to the local daemon without forwarding it.
     *
     * @param PeerLink $link Link the announcement arrived on
     * @param PeerPageAccessReassessDTO $frame Received re-decision frame
     */
    public function onPageAccessReassessReceived(PeerLink $link, PeerPageAccessReassessDTO $frame): void
    {
        $sink = Hilos::$cluster?->clientSignalSink();
        if ($sink === null) {
            Logger::warning(
                "Dropping peer page access re-decision from node '{$frame->originNodeId}':"
                . ' no local client signal sink registered',
            );
            return;
        }

        try {
            $sink->deliverPageAccessReassess($frame->originNodeId, $frame->signal);
        } catch (Throwable $e) {
            Logger::warning(
                "Failed to deliver peer page access re-decision from node '{$frame->originNodeId}': {$e->getMessage()}",
            );
        }
    }

    /**
     * Asks every other node to drop every group membership of connections whose person changed.
     *
     * Implements {@see ClientMesh}. Sent to slaves too: the membership is written on the master
     * of the node whose agent admitted the join, and that may be any node (HIL-1284).
     *
     * @param list<string> $acceptKeys Connections leaving every group
     */
    public function broadcastGroupLeaveAll(array $acceptKeys): void
    {
        $this->broadcastToNodes(new PeerGroupLeaveAllDTO($this->localIdentity->nodeId, $acceptKeys));
    }

    /**
     * Gives a received group leave-all to the local daemon without forwarding it.
     *
     * @param PeerLink $link Link the announcement arrived on
     * @param PeerGroupLeaveAllDTO $frame Received leave-all frame
     */
    public function onGroupLeaveAllReceived(PeerLink $link, PeerGroupLeaveAllDTO $frame): void
    {
        $sink = Hilos::$cluster?->clientSignalSink();
        if ($sink === null) {
            Logger::warning(
                "Dropping peer group leave-all from node '{$frame->originNodeId}':"
                . ' no local client signal sink registered',
            );
            return;
        }

        try {
            $sink->deliverGroupLeaveAll($frame->originNodeId, $frame->acceptKeys);
        } catch (Throwable $e) {
            Logger::warning(
                "Failed to deliver peer group leave-all from node '{$frame->originNodeId}': {$e->getMessage()}",
            );
        }
    }

    /**
     * Fans a received cross-node job out to the browsers attached to this node.
     *
     * Hands the signal to the local delivery sink, which resolves it against this node's own
     * subscription registry — the one thing the sending node could not do — and writes to
     * whoever comes out. It stops here: passing it on is what the sending node already did for
     * everyone, and not doing it is the whole echo defense, the same one-hop rule
     * {@see onRtSyncStreamReceived()} stands on. An unregistered sink or a failing expansion is
     * dropped and logged, so a bad frame cannot end the daemon loop.
     *
     * @param PeerLink $link Link the fan-out arrived on
     * @param PeerClientFanoutDTO $frame Received client fan-out frame
     */
    public function onClientFanoutReceived(PeerLink $link, PeerClientFanoutDTO $frame): void
    {
        $sink = Hilos::$cluster?->clientSignalSink();
        if ($sink === null) {
            Logger::warning(
                "Dropping peer client fanout from node '{$frame->originNodeId}':"
                . " no local client signal sink registered",
            );
            return;
        }

        try {
            $sink->deliverFanoutToClients($frame->originNodeId, $frame->signal);
        } catch (Throwable $e) {
            Logger::warning(
                "Failed to fan out peer client signal from node '{$frame->originNodeId}': {$e->getMessage()}",
            );
        }
    }

    /**
     * Hands one node the whole set of browser connections this node holds.
     *
     * Implements {@see ClientMesh}. Addressed rather than broadcast for the same reason
     * {@see streamRtSnapshotToNode()} is: only the node on the other end of the new link is
     * behind on this set, and the others have been kept current by the deltas. A node that is
     * not linked is silently skipped — it will be handed the set when it links.
     *
     * @param string $nodeId Node that just linked and is being handed the set
     * @param list<string> $acceptKeys Every accept key this node holds right now
     */
    public function sendConnectionsSnapshotToNode(string $nodeId, array $acceptKeys): void
    {
        if ($acceptKeys !== [] && isset($this->pageReleases[$nodeId])) {
            $this->deferredConnectionSnapshots[$nodeId] = true;
            $this->advancePageReleases($nodeId);
            return;
        }
        unset($this->deferredConnectionSnapshots[$nodeId]);
        $this->sendToNode($nodeId, new PeerConnectionsSnapshotDTO($this->localIdentity->nodeId, $acceptKeys));
    }

    /**
     * Keeps a departed page's exact release across link and session changes while its socket lives.
     *
     * @param RemoteAgentDestination $destination Actual recipient of the subscription
     * @param SignalDTO $release Existing page unsubscribe with the original socket delivery token
     * @param string $acceptKey Original socket, even after it subscribes to another page
     * @param string $deliveryId Original subscription's token
     */
    public function releasePageBeforeConnectionsSnapshot(
        RemoteAgentDestination $destination, SignalDTO $release, string $acceptKey, string $deliveryId,
    ): void {
        $nodeId = $destination->nodeId;
        $this->pageReleases[$nodeId][$deliveryId] ??= new PeerPageRelease(new PeerSignalDTO(
            $this->localIdentity->nodeId, $nodeId, $destination->agentType, $destination->agentIndex, $release,
        ), $acceptKey);
        $this->pageReleaseNodes[$acceptKey][$deliveryId] = $nodeId;
        $this->advancePageReleases($nodeId);
    }

    /** @param ?PeerNodeSession $reader Session that just processed a read pass, including its receipts */
    public function advancePageReleasesAfterReceipt(?PeerNodeSession $reader): void
    {
        if ($reader !== null && isset($this->pageReleases[$reader->nodeId]) && ($this->sessions[$reader->nodeId] ?? null) === $reader) {
            $this->advancePageReleases($reader->nodeId);
        }
    }

    /**
     * An admission or a first write can still end without a receipt. A resumed session replays
     * its own position; a fresh session starts with the same exact release.
     *
     * @param string $nodeId Node receiving the releases and its own copy of this node's socket set
     */
    private function advancePageReleases(string $nodeId): void
    {
        $link = $this->activeLinkToNode($nodeId);
        if ($this->peerOwnersRetired || $link === null) {
            return;
        }
        $deliveryId = isset($this->pageReleases[$nodeId]) ? array_key_first($this->pageReleases[$nodeId]) : null;
        if ($deliveryId === null) {
            if (isset($this->deferredConnectionSnapshots[$nodeId])) {
                unset($this->deferredConnectionSnapshots[$nodeId]);
                $connections = Hilos::$cluster?->clientConnections();
                if ($connections !== null) {
                    $this->sendConnectionsSnapshotToNode($nodeId, $connections->announcedLocalKeys());
                }
            }
            return;
        }

        $release = $this->pageReleases[$nodeId][$deliveryId];
        $session = $release->session?->get();
        if ($release->position !== null && $session?->hasReceipt($release->position) === true) {
            $this->forgetPageRelease($nodeId, $deliveryId, $release->acceptKey);
            $this->continuePeerCleanup(function () use ($nodeId): bool {
                $this->advancePageReleases($nodeId);
                return false;
            });
            return;
        }
        $activeSession = $link->nodeSession()?->session;
        if ($activeSession === null || $session === $activeSession
            || ($session === null && $release->writer?->get() === $link)) {
            return;
        }
        $release->writer = WeakReference::create($link);
        $release->session = null;
        $release->position = null;
        $writer = $release->writer;
        $link->sendPackedFrame($release->frame, $release->frame->toJson(), positionAssigned:
            static function (PeerSession $session, int $position) use ($release, $writer): void {
                if ($release->writer === $writer) {
                    $release->session = WeakReference::create($session);
                    $release->position = $position;
                }
            },
        );
    }

    /**
     * @param string $nodeId Historical serving node
     * @param string $deliveryId Exact completed or abandoned release
     * @param string $acceptKey Original socket key
     */
    private function forgetPageRelease(string $nodeId, string $deliveryId, string $acceptKey): void
    {
        unset($this->pageReleases[$nodeId][$deliveryId], $this->pageReleaseNodes[$acceptKey][$deliveryId]);
        if ($this->pageReleases[$nodeId] === []) {
            unset($this->pageReleases[$nodeId]);
        }
        if ($this->pageReleaseNodes[$acceptKey] === []) {
            unset($this->pageReleaseNodes[$acceptKey]);
        }
    }

    /**
     * @param list<string> $closed Sockets already absent from the daemon's announced set
     * @return Generator<int, void> One socket visit or exact release per step
     */
    private function forgetClosedPageReleases(array $closed): Generator
    {
        foreach ($closed as $acceptKey) {
            yield;
            while (isset($this->pageReleaseNodes[$acceptKey])) {
                $deliveryId = array_key_first($this->pageReleaseNodes[$acceptKey]);
                $nodeId = $this->pageReleaseNodes[$acceptKey][$deliveryId];
                $this->forgetPageRelease($nodeId, $deliveryId, $acceptKey);
                $this->advancePageReleases($nodeId);
                yield;
            }
        }
    }

    /** @param Closure(PeerConnectionsSnapshotDTO, Closure(): bool): void $sink Local delivery of an accepted snapshot */
    public function setConnectionsSnapshotSink(Closure $sink): void
    {
        $this->connectionsSnapshotSink = $sink;
    }

    /**
     * Announces which browser connections this node has gained and lost to every other node.
     *
     * Implements {@see ClientMesh}. Broadcast because any node may be the one whose agent
     * answers one of these browsers, and best-effort in the same sense as
     * {@see broadcastRtSync()}: a node that is not linked right now misses the delta and is
     * handed the whole set the moment it links.
     *
     * @param list<string> $opened Accept keys this node has gained since its last announcement
     * @param list<string> $closed Accept keys this node has lost since its last announcement
     */
    public function broadcastConnectionsDelta(array $opened, array $closed): void
    {
        $this->broadcastToNodes(new PeerConnectionsDeltaDTO($this->localIdentity->nodeId, $opened, $closed));
        if ($closed !== [] && $this->pageReleaseNodes !== []) {
            $work = $this->forgetClosedPageReleases($closed);
            $this->continuePeerCleanup(static function () use ($work): bool {
                $work->next();
                return $work->valid();
            });
        }
    }

    /**
     * Rebuilds this node's index of the browser connections another node holds.
     *
     * Stops here like every other received frame: the announcing node told everyone itself,
     * and passing it on is the echo this mesh was built to structurally rule out. A missing
     * index means the daemon has not registered one yet, which off-cluster it never does.
     *
     * @param PeerLink $link Link the snapshot arrived on
     * @param PeerConnectionsSnapshotDTO $frame Received connection-snapshot frame
     */
    public function onConnectionsSnapshotReceived(PeerLink $link, PeerConnectionsSnapshotDTO $frame): void
    {
        $connections = Hilos::$cluster?->clientConnections();
        if ($connections === null) {
            Logger::warning(
                "Dropping peer connections snapshot from node '{$frame->nodeId}': no local connection index registered",
            );
            return;
        }

        $connections->applySnapshot($frame->nodeId, $frame->acceptKeys);
        if ($this->connectionsSnapshotSink !== null && $link->remoteIdentity()?->nodeId === $frame->nodeId
            && $this->activeLinkToNode($frame->nodeId) === $link) {
            ($this->connectionsSnapshotSink)($frame, $this->nodeRouteGuard($frame->nodeId));
        }
    }

    /**
     * Applies another node's report of the browser connections it has gained and lost.
     *
     * @param PeerLink $link Link the delta arrived on
     * @param PeerConnectionsDeltaDTO $frame Received connection-delta frame
     */
    public function onConnectionsDeltaReceived(PeerLink $link, PeerConnectionsDeltaDTO $frame): void
    {
        $connections = Hilos::$cluster?->clientConnections();
        if ($connections === null) {
            Logger::warning(
                "Dropping peer connections delta from node '{$frame->nodeId}': no local connection index registered",
            );
            return;
        }

        $connections->applyDelta($frame->nodeId, $frame->opened, $frame->closed);
    }

    /**
     * Delivers a placement frame to every handshaked peer, master or slave alike.
     *
     * Backs the leader-change rebuild query, which every node must answer.
     *
     * @param PeerDTO $frame Placement frame to broadcast
     */
    public function broadcastToNodes(PeerDTO $frame): void
    {
        $this->fanOutFrame($frame);
    }

    /**
     * Delivers a frame about one collection only to the peers that said they read it.
     *
     * The addressed form of {@see broadcastToNodes()}, and the reason the two are separate rather
     * than one method with an optional key: membership decides who gets a placement frame, while
     * interest decides who gets a replica, and a frame sent by the wrong question either wakes a
     * node that has no use for it or never reaches one that does.
     *
     * A node absent from the map reads nothing of this kind and is skipped, which is the same
     * answer the map gives for a node that has not spoken yet. That silence is not a gap: a node
     * announces its interest as its handshake completes and again whenever it moves, and until it
     * has, it holds no copy for a delta to land on anyway.
     *
     * @param PeerDTO $frame Frame to deliver
     * @param string $kind Source kind of the collection, KIND_DB or KIND_RT of {@see SourceChange}
     * @param string $collectionKey Collection the frame is about
     */
    public function broadcastToNodesHolding(PeerDTO $frame, string $kind, string $collectionKey): void
    {
        $this->fanOutFrame($frame, fn(NodeIdentity $node): bool => $this->nodeReaderMap->holds($node->nodeId, $kind, $collectionKey));
    }

    /**
     * Captures this broadcast at its call site. A captured announcement drains its broadcasts
     * in call order; a direct caller drains this one before returning.
     *
     * @param PeerDTO $frame Frame to fan out
     * @param ?callable(NodeIdentity): bool $reaches Recipient filter, absent for all peers
     */
    private function fanOutFrame(PeerDTO $frame, ?callable $reaches = null): void
    {
        $delivery = $this->fanoutDelivery($frame, $reaches);
        if ($this->capturedBroadcasts !== null) {
            $this->capturedBroadcasts->enqueue($delivery);
            return;
        }
        foreach ($delivery as $_) {
        }
    }

    /**
     * @param PeerDTO $frame Shared broadcast frame
     * @param ?callable(NodeIdentity): bool $reaches Recipient filter, absent for all peers
     * @return Generator<int, void> Finite walk bounded at this call, before the first yield
     */
    private function fanoutDelivery(PeerDTO $frame, ?callable $reaches = null): Generator
    {
        if ($frame->frameDelivery()->isNumbered()) {
            return $this->walkSessionFanout(($this->sessionIndex ??= new SignalHoldIndex())->candidates(), $frame, $reaches);
        }
        return $this->walkFanoutFrame(
            $this->clientCandidates(),
            $frame,
            static fn(PeerLink $link): bool => $reaches === null || $reaches($link->remoteIdentity()),
        );
    }

    /**
     * @param SplQueue<Generator<int, void>> $broadcasts Walks captured by one announcement hook
     * @return Generator<int, void> Original broadcast order, including filtered visits
     */
    private function walkCapturedBroadcasts(SplQueue $broadcasts): Generator
    {
        yield;
        while (!$broadcasts->isEmpty()) {
            $delivery = $broadcasts->dequeue();
            yield from $delivery;
            unset($delivery);
        }
    }

    /**
     * Reader interest cannot overtake a partial source answer. The cursor owns the frame,
     * never its server or link; a new transport cannot inherit the original report.
     *
     * @param PeerLink $link Original inbound transport
     * @param PeerSourceInterestDTO $frame Complete original interest report
     * @return Closure(SignalDispatch): Generator<int, void> Private preparation by name, then one complete guarded report application
     */
    private function sourceInterestFrameDelivery(PeerLink $link, PeerSourceInterestDTO $frame): Closure
    {
        $server = WeakReference::create($this);
        $slot = $this->peerSlots[$link] ?? null;
        $nodeId = $link->remoteIdentity()?->nodeId;
        $binding = $this->sourceInterestDelivery === null ? null : WeakReference::create($this->sourceInterestDelivery);
        $link = WeakReference::create($link);
        $isCurrent = static function () use ($server, $slot, $nodeId, $link, $binding): bool {
            $owner = $server->get();
            $original = $link->get();
            return $owner !== null && $original !== null && $slot !== null && $nodeId !== null
                && $binding?->get() !== null && $owner->sourceInterestDelivery === $binding->get()
                && $owner->isCurrentClient($slot, $original)
                && ($owner->activeLinks[$nodeId] ?? null) === $original;
        };
        $map = WeakReference::create($this->nodeReaderMap);
        return static function (SignalDispatch $dispatch) use ($map, $frame, $isCurrent, $server): Generator {
            yield;
            if (!$isCurrent() || $map->get() === null) {
                return;
            }
            $delivery = $map->get()->noteReportDelivery($frame->nodeId, $frame->rtCollections, $frame->dbCollections, $isCurrent);
            $added = yield from $delivery;
            $owner = $server->get();
            if ($isCurrent() && $owner !== null) {
                Hilos::$cluster?->rtSyncSink()?->answerSourceInterest(
                    $frame->nodeId,
                    $added[SourceChange::KIND_RT],
                    $frame->announcement,
                    $dispatch,
                );
            }
            yield;
        };
    }

    /**
     * DB interest changes filtering alone; new RT interest also hands the new collections over, and
     * the announcement is answered behind that hand-over.
     *
     * @param PeerSourceInterestDTO $frame Complete reader-interest values in original source order
     */
    private function applySourceInterest(PeerSourceInterestDTO $frame): void
    {
        $this->nodeReaderMap->note($frame->nodeId, SourceChange::KIND_DB, $frame->dbCollections);
        $added = $this->nodeReaderMap->note($frame->nodeId, SourceChange::KIND_RT, $frame->rtCollections);
        Hilos::$cluster?->rtSyncSink()?->answerSourceInterest($frame->nodeId, $added, $frame->announcement);
    }

    /**
     * @param string $nodeId Addressed node
     * @param ?PeerLink $link Original route, absent when the lookup began without a route
     * @param ?int $slot Exact original roster slot, absent without an attached route
     * @param ?PeerNodeSession $session Generation present at capture
     * @param Closure(): void $deliver Existing send door
     * @return Generator<int, void> One membership check and one attempt, including the missing-route case
     */
    private function walkAddressedDelivery(string $nodeId, ?PeerLink $link, ?int $slot, ?PeerNodeSession $session, Closure $deliver): Generator
    {
        yield;
        $present = $link !== null && $slot !== null && $this->isCurrentClient($slot, $link)
            && ($this->activeLinks[$nodeId] ?? null) === $link;
        yield;
        $this->invokeAddressedDelivery($nodeId, $present ? $link : null, $present ? $slot : null, $session, $deliver);
    }

    /**
     * @param string $nodeId Addressed node
     * @param ?PeerLink $link Exact original live route, or null after absence/replacement
     * @param ?int $slot Original roster slot, or null without a route
     * @param ?PeerNodeSession $session Generation eligible for numbered fallback
     * @param Closure(): void $deliver Existing send door, executed once without a second roster scan
     */
    private function invokeAddressedDelivery(string $nodeId, ?PeerLink $link, ?int $slot, ?PeerNodeSession $session, Closure $deliver): void
    {
        $previousNode = $this->deliveryNodeId;
        $previousLink = $this->deliveryLink;
        $previousSlot = $this->deliverySlot;
        $previousSession = $this->deliverySession;
        $this->deliveryNodeId = $nodeId;
        $this->deliveryLink = $link;
        $this->deliverySlot = $slot;
        $this->deliverySession = $session;
        try {
            $deliver();
        } finally {
            $this->deliveryNodeId = $previousNode;
            $this->deliveryLink = $previousLink;
            $this->deliverySlot = $previousSlot;
            $this->deliverySession = $previousSession;
        }
    }

    /**
     * The roster cursor checks the original slot in O(1); the active map checks route identity.
     * No per-recipient in_array scan through activeLinkToNode is needed in this walk.
     *
     * @param Generator<int, ?PeerLink> $clients Original peer roster, including stale slots
     * @param PeerDTO $frame Shared broadcast frame
     * @param callable(PeerLink): bool $reaches Existing broadcast filter
     * @return Generator<int, void> One physical visit after the effect-free initial yield
     */
    private function walkFanoutFrame(Generator $clients, PeerDTO $frame, callable $reaches): Generator
    {
        $encoded = null;
        yield;
        foreach ($clients as $client) {
            $nodeId = $client?->remoteIdentity()?->nodeId;
            if ($nodeId !== null && ($this->activeLinks[$nodeId] ?? null) === $client && $reaches($client)) {
                $encoded ??= $frame->toJson();
                // The link chooses its turn as for a frame of its own: one the node acts on trusting the
                // writes streamed there before it goes behind them.
                $client->sendPackedFrame($frame, $encoded);
            }
            yield;
        }
    }

    /**
     * @param Generator<int, int> $slots Original generation slots, each assigned once
     * @param PeerDTO $frame Shared numbered frame
     * @param ?callable(NodeIdentity): bool $reaches Recipient filter evaluated at the visit
     * @return Generator<int, void> One session visit per step after the initial yield
     */
    private function walkSessionFanout(Generator $slots, PeerDTO $frame, ?callable $reaches): Generator
    {
        $encoded = null;
        yield;
        foreach ($slots as $slot) {
            $held = $this->sessionsBySlot[$slot] ?? null;
            $node = $held?->identity;
            if (!$this->peerOwnersRetired && $node !== null && ($this->sessions[$node->nodeId] ?? null) === $held
                && ($reaches === null || $reaches($node))) {
                $encoded ??= $frame->toJson();
                $this->sendPackedToSession($held, $frame, $encoded);
            }
            unset($held);
            yield;
        }
    }

    /**
     * Returns the advertised capabilities of an online node from the registry, or null
     * when the node is unknown or offline.
     *
     * @param string $nodeId Node id to look up
     * @return ?list<string> Advertised capability tags, or null when unknown or offline
     */
    public function nodeCapabilities(string $nodeId): ?array
    {
        $registry = $this->registry();
        if ($registry === null) {
            return null;
        }

        foreach ($registry->snapshot() as $node) {
            if ($node->nodeId === $nodeId && $node->online) {
                return $node->capabilities;
            }
        }

        return null;
    }

    /**
     * Returns the ids of every currently-online node, including the local node.
     *
     * Reads the master registry so failover can scan the online set for a capable host. Online
     * means this node's own session with the node has not ended (HIL-1059), so a node whose link
     * is cut stays in the set while the session waits for it. A registry hiccup yields an empty
     * set — the safe side, which simply degrades a re-placement to unplaced rather than risking a
     * bad target.
     *
     * @return list<string> Online node ids
     */
    public function onlineNodeIds(): array
    {
        $registry = $this->registry();
        if ($registry === null) {
            return [];
        }

        $ids = [];
        foreach ($registry->snapshot() as $node) {
            if ($node->online) {
                $ids[] = $node->nodeId;
            }
        }

        return $ids;
    }

    /**
     * Tells $then once every live node session - whose RT stream {@see self::walkRtSyncFanout()} hands
     * the node its operations on - answered the RT operations up to the revision captured when its
     * wait is registered. Later operations do not extend that boundary. A cut or a replacement of a
     * session's link does not end its wait: the stream goes on on the next link, and its answers come
     * there. The end of a session ends its wait, and so does the master's exit.
     * At once without a session. No timer: each session's own end bounds its wait. Ready callbacks all
     * run before their first failure reaches the caller of this door or the read of an answer. A wait a
     * session's end ended is told on the master's cleanup pass, and what it raises is reported there
     * instead of reaching whoever ended the session ({@see self::onSessionEnded()}).
     *
     * @param Closure(): void $then Told the RT writes are answered
     */
    public function afterRtWritesAnswered(Closure $then): void
    {
        $waiting = count($this->sessions);
        if ($waiting === 0) {
            $then();

            return;
        }
        foreach ($this->sessions as $held) {
            $held->afterRtWritesAnswered(static function () use (&$waiting, $then): void {
                if (--$waiting === 0) {
                    $then();
                }
            });
        }
    }

    /**
     * Returns the ids of the nodes this one currently holds a handshaked link to.
     *
     * The question an addressed frame asks: where will it arrive right now. Membership does not
     * answer it either way: a node whose link was cut stays online while its session waits, and a
     * node whose leave frame has arrived is offline while its link is still up - so an addressed
     * frame asks the links. The local node is never among them: a node holds no link to itself.
     *
     * @return list<string> Node ids behind a handshaked link, each named once
     */
    public function linkedNodeIds(): array
    {
        $ids = [];
        foreach ($this->activeLinks as $nodeId => $link) {
            if ($this->activeLinkToNode($nodeId) === $link) {
                $ids[] = $nodeId;
            }
        }

        return $ids;
    }

    /**
     * Reports whether membership knows this node and currently has it down.
     *
     * The threshold is "known AND offline" rather than "not among the online ones", and the two
     * part company on the node the leader has not heard of YET: reading that as departure would
     * throw away a claim nobody would restate until ownership next changed. A node that LEFT is
     * not absent from the registry — it keeps its row and turns offline in it (HIL-337) — so the
     * leader has something to tell the two apart by. "Known AND offline" also covers a node heard
     * of only from a neighbour and not yet seen (HIL-1059), and that is no departure either - but
     * it never reaches this question: the claim report travels over the sender's own link
     * ({@see announceRtClaims()}), and by that link's handshake the sender is already online here.
     *
     * An unavailable registry answers false, which judges the report the way it was judged before
     * this question existed. A registry hiccup turning into a silent loss of claims would be a
     * worse failure than the one this guards.
     *
     * @param string $nodeId Node id to look up
     * @return bool True only when membership holds the node and marks it offline
     */
    public function nodeHasLeftTheMesh(string $nodeId): bool
    {
        $registry = $this->registry();
        if ($registry === null) {
            return false;
        }

        foreach ($registry->snapshot() as $node) {
            if ($node->nodeId === $nodeId) {
                return !$node->online;
            }
        }

        return false;
    }

    /**
     * Finds the seed dial that owns a link, or null for an inbound link.
     *
     * @param PeerLink $link Link to match
     * @return ?PeerDial Owning dial, or null when the link was accepted
     */
    private function dialForLink(PeerLink $link): ?PeerDial
    {
        foreach ($this->allDials() as $dial) {
            if ($dial->link === $link) {
                return $dial;
            }
        }

        return null;
    }

    /**
     * A dial is this node's own until it is welcomed: still connecting to a known target, or a dialed link whose
     * target is known - a dial to a known node, or the name in the peer's certificate on a seed.
     *
     * @param string $nodeId Remote node id
     * @return bool Whether this node is dialing the peer
     */
    private function hasDialInProgressTo(string $nodeId): bool
    {
        foreach ($this->allDials() as $dial) {
            if ($dial->connecting && $dial->remoteNodeId === $nodeId) {
                return true;
            }
        }
        foreach ($this->getClients() as $client) {
            if ($client instanceof PeerLink && $client->awaitsWelcome() && $this->dialedNodeId($client) === $nodeId) {
                return true;
            }
        }

        return false;
    }

    /** @param string $nodeId Peer whose link, dial attempt or membership fact changed */
    private function wakeNodeDials(string $nodeId): void
    {
        ($this->peerDials[$nodeId] ?? null)?->ready?->markReady();
        foreach ($this->seedDials as $dial) {
            if ($dial->remoteNodeId === $nodeId) {
                $dial->ready?->markReady();
            }
        }
    }

    /**
     * Returns the sole working link, excluding closing connections and the links it replaced.
     *
     * @param string $nodeId Remote node id
     * @return ?PeerLink Working link or null
     */
    private function activeLinkToNode(string $nodeId): ?PeerLink
    {
        if ($this->deliveryNodeId === $nodeId) {
            return $this->deliveryLink !== null && $this->deliverySlot !== null
                && $this->isCurrentClient($this->deliverySlot, $this->deliveryLink)
                && ($this->activeLinks[$nodeId] ?? null) === $this->deliveryLink ? $this->deliveryLink : null;
        }
        $link = $this->activeLinks[$nodeId] ?? null;
        $slot = $link === null ? null : ($this->peerSlots[$link] ?? null);
        if ($link === null || $slot === null || !$this->isCurrentClient($slot, $link)) {
            return null;
        }

        return $link;
    }

    /**
     * Reports whether a working link currently reaches the given node.
     *
     * @param string $nodeId Remote node id
     * @return bool True when the node has a working route
     */
    private function hasHandshakedLinkToNode(string $nodeId): bool
    {
        return $this->hasActiveLinkToNode($nodeId);
    }

    /**
     * Finds an online node in the registry by id, or null when absent or offline.
     *
     * @param ClusterRegistry $registry Master registry
     * @param string $nodeId Node id to look up
     * @return ?ClusterNode Online node record, or null
     */
    private function onlineNodeById(ClusterRegistry $registry, string $nodeId): ?ClusterNode
    {
        foreach ($registry->snapshot() as $node) {
            if ($node->nodeId === $nodeId && $node->online) {
                return $node;
            }
        }

        return null;
    }

    /**
     * Queues diagnostics independently of agents and subscribers; null RT means no runtime state.
     *
     * @param float $now Current tick observation in seconds
     * @throws EnvException When the consensus configuration is invalid
     * @throws PeerTransportException When the local snapshot is malformed
     * @throws InvalidFormatException When the projected rows violate the RT contract
     * @throws RtActionsCollectionNameNullException When the runtime action lacks its collection name
     * @throws RtTruthSourceWriteNotAllowedException When this process does not own the local row
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     */
    private function tickProtectedModeNodeReports(float $now): void
    {
        $this->refreshProtectedModeReportAuthority();
        $leadership = Hilos::$cluster?->leadership();
        $participants = null;
        $pending = null;
        if ($leadership?->amLeader() && $this->protectedMode instanceof ProtectedModeQuiesceRoster) {
            $participants = $this->protectedMode->quiesceNodeIds();
            $pending = $participants !== null ? $this->protectedMode->pendingNodeIds() : null;
        }
        $report = new PeerProtectedModeNodeReportDTO(
            Hilos::$rt?->hilosProtectedModeRuntime?->phase,
            $this->protectedModeReportTerm,
            $participants,
            $pending,
            $participants !== null ? Hilos::$rt?->hilosProtectedModeRuntime?->initiatorNodeId : null,
        );
        $links = [];
        foreach ($this->activeLinks as $nodeId => $link) {
            if ($this->activeLinkToNode($nodeId) === $link) {
                $links[$nodeId] = $link;
            }
        }
        ksort($links, SORT_STRING);
        $this->protectedModeNodeReports = array_intersect_key($this->protectedModeNodeReports, $links);
        if ($this->lastProtectedModeNodeReport != $report || $this->protectedModeReportLinks !== $links
            || $this->lastProtectedModeNodeReportAt === null
            || $now - $this->lastProtectedModeNodeReportAt >= self::PROTECTED_MODE_NODE_REPORT_INTERVAL_SEC
        ) {
            $this->broadcastToMasters($report);
            $this->lastProtectedModeNodeReport = $report;
            $this->lastProtectedModeNodeReportAt = $now;
            $this->protectedModeReportLinks = $links;
        }

        if ($this->localIdentity->role !== NodeRole::Master || Hilos::$rt?->hilosProtectedModeRuntime === null) {
            return;
        }
        $registry = $this->registry();
        if ($registry === null) {
            return;
        }
        $nodeIds = [];
        foreach ($registry->snapshot() as $node) {
            $nodeIds[] = $node->nodeId;
        }
        $nodes = ProtectedModeNodesCollector::project(
            $nodeIds,
            [...array_keys($links), $this->localIdentity->nodeId],
            [...$this->protectedModeNodeReports, $this->localIdentity->nodeId => $report],
            $this->protectedModeReportLeaderId,
            $this->protectedModeReportTerm,
        );
        if (Hilos::$rt->hilosProtectedModeRuntime->maintenanceNodes !== $nodes) {
            Hilos::$rt->hilosProtectedModeRuntime->actions->updateMaintenanceNodes($nodes);
        }
    }

    /**
     * A changed leader/term cannot revive an earlier roster, even if the same leader returns.
     * The independent phase fact survives until its link changes or its sender reports again.
     *
     * @throws EnvException When the consensus configuration is invalid
     * @throws PeerTransportException When invalidating a malformed cached snapshot
     */
    private function refreshProtectedModeReportAuthority(): void
    {
        $leadership = Hilos::$cluster?->leadership();
        $leaderId = $leadership?->leaderId();
        $term = $leadership instanceof ConsensusInspection ? $leadership->term() : null;
        if ($leaderId === $this->protectedModeReportLeaderId && $term === $this->protectedModeReportTerm) {
            return;
        }
        foreach ($this->protectedModeNodeReports as $nodeId => $report) {
            $this->protectedModeNodeReports[$nodeId] = new PeerProtectedModeNodeReportDTO($report->phase, $report->term, null, null, null);
        }
        $this->protectedModeReportLeaderId = $leaderId;
        $this->protectedModeReportTerm = $term;
    }

    /**
     * Returns the master cluster registry, or null when it is unavailable.
     *
     * A registry hiccup must not tear down the daemon loop, so any failure is
     * logged and swallowed rather than propagated.
     *
     * @return ?ClusterRegistry Master registry, or null on failure
     */
    private function registry(): ?ClusterRegistry
    {
        try {
            return Hilos::$cluster?->registry();
        } catch (Throwable $e) {
            Logger::warning("Cluster registry unavailable: {$e->getMessage()}");
            return null;
        }
    }
}
